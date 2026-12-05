<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class CatalogService
{
    public function __construct(private readonly DatabaseSchemaService $schema)
    {
    }

    private function mapRowToProduct(array $row): array
    {
        $priceNgn = !empty($row['price_minor']) ? (int) round(((float) $row['price_minor']) / 100) : 50000;
        $compareAtNgn = !empty($row['compare_at_minor'])
            ? (int) round(((float) $row['compare_at_minor']) / 100)
            : (int) round($priceNgn * 1.25);
        $priceUsd = (int) round($priceNgn / 1400);
        $oldPriceUsd = (int) round($compareAtNgn / 1400);

        $isDigital = ($row['category_slug'] ?? '') === 'digital';

        return [
            'id' => (string) $row['id'],
            'title' => (string) $row['title'],
            'brand' => $row['brand_name'] ?: 'Generic',
            'category' => $row['category_slug'] ?: 'computing',
            'categoryName' => $row['category_name'] ?: 'General Products',
            'priceNgn' => $priceNgn,
            'oldPriceNgn' => $compareAtNgn,
            'priceUsd' => $priceUsd,
            'oldPriceUsd' => $oldPriceUsd,
            'image' => $row['image_url'] ?: 'https://images.unsplash.com/photo-1505740420928-5e560c06d30e?auto=format&fit=crop&w=900&q=85',
            'rating' => (float) ($row['rating'] ?? 4.9) ?: 4.9,
            'reviewsCount' => (int) ($row['reviews_count'] ?? 120) ?: 120,
            'storeName' => $row['vendor_name'] ?: 'Official Store',
            'type' => $isDigital ? 'digital' : 'physical',
            'deliveryEstimate' => $isDigital
                ? 'Instant Digital Download / License Key'
                : 'Manga Express • Tomorrow (Kaduna/Lagos)',
            'offerId' => $row['offer_id'] ?? null,
            'stockLeft' => (int) ($row['stock_left'] ?? 25) ?: 25,
        ];
    }

    public function getDbProducts(array $options = []): array
    {
        try {
            $this->schema->ensureDatabaseReady();
            $pdo = DB::connection('pgsql')->getPdo();

            $whereConditions = ["mp.status = 'published'"];
            $params = [];

            $category = (string) ($options['category'] ?? '');
            if ($category !== '' && $category !== 'all' && $category !== 'flash') {
                $whereConditions[] = 'c.slug = ?';
                $params[] = $category;
            }

            $q = trim((string) ($options['q'] ?? ''));
            if ($q !== '') {
                $whereConditions[] = '(mp.title ILIKE ? OR mp.description ILIKE ? OR mp.brand_name ILIKE ? OR v.business_name ILIKE ?)';
                $like = '%' . $q . '%';
                $params[] = $like;
                $params[] = $like;
                $params[] = $like;
                $params[] = $like;
            }

            $whereSql = implode(' AND ', $whereConditions);
            $limit = max(1, (int) ($options['limit'] ?? 50));
            $offset = max(0, (int) ($options['offset'] ?? 0));

            $sql = "
                SELECT
                    mp.id,
                    mp.title,
                    mp.brand_name,
                    mp.description,
                    mp.image_url,
                    mp.rating,
                    mp.reviews_count,
                    mp.attributes,
                    c.slug as category_slug,
                    c.name as category_name,
                    o.id as offer_id,
                    o.price_minor,
                    o.compare_at_minor,
                    o.currency,
                    v.business_name as vendor_name,
                    COALESCE((
                        SELECT SUM(on_hand - reserved)
                        FROM inventory.stock_levels sl
                        WHERE sl.variant_id = var.id
                    ), 25) as stock_left
                FROM catalog.master_products mp
                JOIN catalog.categories c ON c.id = mp.category_id
                LEFT JOIN LATERAL (
                    SELECT id FROM catalog.variants WHERE master_product_id = mp.id LIMIT 1
                ) var ON true
                LEFT JOIN LATERAL (
                    SELECT id, vendor_id, price_minor, compare_at_minor, currency
                    FROM offers.offers
                    WHERE variant_id = var.id AND status = 'active'
                    ORDER BY price_minor ASC LIMIT 1
                ) o ON true
                LEFT JOIN vendor.vendors v ON v.id = o.vendor_id
                WHERE {$whereSql}
                ORDER BY mp.created_at DESC
                LIMIT ? OFFSET ?
            ";

            $params[] = $limit;
            $params[] = $offset;

            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];
            $items = array_map(fn ($r) => $this->mapRowToProduct($r), $rows);

            return [
                'items' => $items,
                'total' => count($items),
                'source' => 'database_postgres',
            ];
        } catch (\Throwable) {
            return [
                'items' => [],
                'total' => 0,
                'source' => 'fallback_resilient',
            ];
        }
    }

    public function getDbProductById(string $id): array
    {
        try {
            $this->schema->ensureDatabaseReady();
            $pdo = DB::connection('pgsql')->getPdo();

            $sql = "
                SELECT
                    mp.id,
                    mp.title,
                    mp.brand_name,
                    mp.description,
                    mp.image_url,
                    mp.rating,
                    mp.reviews_count,
                    mp.attributes,
                    c.slug as category_slug,
                    c.name as category_name,
                    o.id as offer_id,
                    o.price_minor,
                    o.compare_at_minor,
                    o.currency,
                    v.id as vendor_id,
                    v.business_name as vendor_name,
                    v.tier as vendor_tier,
                    v.rating as vendor_rating
                FROM catalog.master_products mp
                JOIN catalog.categories c ON c.id = mp.category_id
                LEFT JOIN LATERAL (
                    SELECT id FROM catalog.variants WHERE master_product_id = mp.id LIMIT 1
                ) var ON true
                LEFT JOIN LATERAL (
                    SELECT id, vendor_id, price_minor, compare_at_minor, currency
                    FROM offers.offers
                    WHERE variant_id = var.id AND status = 'active'
                    ORDER BY price_minor ASC LIMIT 1
                ) o ON true
                LEFT JOIN vendor.vendors v ON v.id = o.vendor_id
                WHERE mp.id::text = ? OR mp.title ILIKE ?
                LIMIT 1
            ";

            $stmt = $pdo->prepare($sql);
            $stmt->execute([$id, $id]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);

            if ($row) {
                $priceNgn = !empty($row['price_minor']) ? (int) round(((float) $row['price_minor']) / 100) : 0;
                $compareAtNgn = !empty($row['compare_at_minor']) ? (int) round(((float) $row['compare_at_minor']) / 100) : null;
                $image = $row['image_url'] ?: 'https://images.unsplash.com/photo-1505740420928-5e560c06d30e?auto=format&fit=crop&w=900&q=85';

                return [
                    'product' => [
                        'id' => (string) $row['id'],
                        'sku' => 'SKU-' . substr((string) $row['id'], 0, 8),
                        'title' => (string) $row['title'],
                        'brand' => $row['brand_name'] ?: 'Generic',
                        'description' => $row['description'] ?: '',
                        'category' => $row['category_slug'] ?: 'computing',
                        'categoryName' => $row['category_name'] ?: 'General Products',
                        'priceNgn' => $priceNgn,
                        'oldPriceNgn' => $compareAtNgn,
                        'priceUsd' => (int) round($priceNgn / 1400),
                        'oldPriceUsd' => $compareAtNgn !== null ? (int) round($compareAtNgn / 1400) : null,
                        'image' => $image,
                        'gallery' => [$image],
                        'storeName' => $row['vendor_name'] ?: 'Verified Merchant',
                        'vendorTier' => $row['vendor_tier'] ?: 'tier_1',
                        'vendorRating' => 4.9,
                        'vendorLocation' => 'Kaduna Hub',
                        'rating' => (float) ($row['rating'] ?? 5.0) ?: 5.0,
                        'reviewsCount' => (int) ($row['reviews_count'] ?? 0),
                        'type' => ($row['category_slug'] ?? '') === 'digital' ? 'digital' : 'physical',
                        'stockLeft' => 25,
                        'deliveryEstimate' => 'Manga Express • Tomorrow',
                        'warranty' => '1 Year Warranty',
                        'hook' => (string) $row['title'],
                        'scannableBenefits' => [],
                        'narrativeStory' => $row['description'] ?: '',
                        'specs' => [],
                        'boxContents' => [],
                        'trustShipping' => [
                            'warrantyDuration' => '1 Year Official Warranty',
                            'returnPolicy' => '7-Day Return Guarantee',
                            'kadunaSameDay' => true,
                            'nationwideDelivery' => '24-48h Delivery',
                            'sellerAccredited' => true,
                            'escrowProtected' => true,
                        ],
                        'faq' => [],
                        'highlights' => [],
                        'variants' => [],
                    ],
                    'source' => 'database_postgres',
                ];
            }

            return ['product' => null, 'source' => 'database_postgres'];
        } catch (\Throwable) {
            return ['product' => null, 'source' => 'fallback_resilient'];
        }
    }

    public function getDbCategories(): array
    {
        try {
            $this->schema->ensureDatabaseReady();
            $pdo = DB::connection('pgsql')->getPdo();

            $sql = "
                SELECT
                    c.id,
                    c.slug,
                    c.name,
                    c.icon_url,
                    COUNT(mp.id) as product_count
                FROM catalog.categories c
                LEFT JOIN catalog.master_products mp ON mp.category_id = c.id AND mp.status = 'published'
                GROUP BY c.id, c.slug, c.name, c.icon_url
                ORDER BY c.name ASC
            ";

            $rows = $pdo->query($sql)->fetchAll(\PDO::FETCH_ASSOC);
            if ($rows && count($rows) > 0) {
                return array_map(fn ($r) => [
                    'id' => (string) $r['id'],
                    'slug' => (string) $r['slug'],
                    'name' => (string) $r['name'],
                    'icon' => $r['icon_url'] ?: 'fa-tag',
                    'count' => (int) ($r['product_count'] ?? 0),
                ], $rows);
            }
        } catch (\Throwable) {
        }

        return [
            ['id' => '1', 'slug' => 'computing', 'name' => 'Phones & Computing', 'icon' => 'fa-laptop', 'count' => 8],
            ['id' => '2', 'slug' => 'electronics', 'name' => 'Electronics & Audio', 'icon' => 'fa-headphones', 'count' => 6],
            ['id' => '3', 'slug' => 'fashion', 'name' => 'Fashion & Streetwear', 'icon' => 'fa-shirt', 'count' => 5],
            ['id' => '4', 'slug' => 'home', 'name' => 'Home & Appliances', 'icon' => 'fa-couch', 'count' => 4],
            ['id' => '5', 'slug' => 'digital', 'name' => 'Software & Digital Assets', 'icon' => 'fa-code', 'count' => 3],
        ];
    }
}
