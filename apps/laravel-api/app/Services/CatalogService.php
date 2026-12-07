<?php

namespace App\Services;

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
            $pdo = $this->schema->getPdo();
            $mpTbl = $this->schema->table('catalog.master_products');
            $catTbl = $this->schema->table('catalog.categories');
            $varTbl = $this->schema->table('catalog.variants');
            $offerTbl = $this->schema->table('offers.offers');
            $vendorTbl = $this->schema->table('vendor.vendors');
            $stockTbl = $this->schema->table('inventory.stock_levels');

            $whereConditions = ["mp.status = 'published'"];
            $params = [];

            $category = (string) ($options['category'] ?? '');
            if ($category !== '' && $category !== 'all' && $category !== 'flash') {
                $whereConditions[] = 'c.slug = ?';
                $params[] = $category;
            }

            $q = trim((string) ($options['q'] ?? ''));
            if ($q !== '') {
                $whereConditions[] = '(LOWER(mp.title) LIKE LOWER(?) OR LOWER(mp.description) LIKE LOWER(?) OR LOWER(COALESCE(mp.brand_name, \'\')) LIKE LOWER(?))';
                $like = '%' . $q . '%';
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
                    c.name as category_name
                FROM {$mpTbl} mp
                JOIN {$catTbl} c ON c.id = mp.category_id
                WHERE {$whereSql}
                ORDER BY mp.created_at DESC
                LIMIT {$limit} OFFSET {$offset}
            ";

            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];

            if (count($rows) > 0) {
                $ids = array_map(fn ($r) => (string) $r['id'], $rows);
                $placeholders = implode(',', array_fill(0, count($ids), '?'));

                $offerSql = "
                    SELECT
                        var.master_product_id,
                        var.id as variant_id,
                        o.id as offer_id,
                        o.price_minor,
                        o.compare_at_minor,
                        o.currency,
                        v.business_name as vendor_name
                    FROM {$varTbl} var
                    LEFT JOIN {$offerTbl} o ON o.variant_id = var.id AND o.status = 'active'
                    LEFT JOIN {$vendorTbl} v ON v.id = o.vendor_id
                    WHERE var.master_product_id IN ({$placeholders})
                    ORDER BY o.price_minor ASC
                ";
                $oStmt = $pdo->prepare($offerSql);
                $oStmt->execute($ids);
                $offerRows = $oStmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];

                $bestByProduct = [];
                $variantIds = [];
                foreach ($offerRows as $or) {
                    $mpId = (string) $or['master_product_id'];
                    if (!isset($bestByProduct[$mpId])) {
                        $bestByProduct[$mpId] = $or;
                    }
                    if (!empty($or['variant_id'])) {
                        $variantIds[] = (string) $or['variant_id'];
                    }
                }

                $stockByVariant = [];
                if (count($variantIds) > 0) {
                    $variantIds = array_values(array_unique($variantIds));
                    $vPlaceholders = implode(',', array_fill(0, count($variantIds), '?'));
                    try {
                        $sStmt = $pdo->prepare("
                            SELECT variant_id, SUM(on_hand - reserved) as stock_left
                            FROM {$stockTbl}
                            WHERE variant_id IN ({$vPlaceholders})
                            GROUP BY variant_id
                        ");
                        $sStmt->execute($variantIds);
                        foreach ($sStmt->fetchAll(\PDO::FETCH_ASSOC) as $sr) {
                            $stockByVariant[(string) $sr['variant_id']] = (int) $sr['stock_left'];
                        }
                    } catch (\Throwable) {
                    }
                }

                foreach ($rows as &$r) {
                    $best = $bestByProduct[(string) $r['id']] ?? [];
                    $r['offer_id'] = $best['offer_id'] ?? null;
                    $r['price_minor'] = $best['price_minor'] ?? null;
                    $r['compare_at_minor'] = $best['compare_at_minor'] ?? null;
                    $r['currency'] = $best['currency'] ?? 'NGN';
                    $r['vendor_name'] = $best['vendor_name'] ?? 'Official Store';
                    $vId = (string) ($best['variant_id'] ?? '');
                    $r['stock_left'] = $vId !== '' && isset($stockByVariant[$vId]) ? $stockByVariant[$vId] : 25;
                }
                unset($r);
            }

            $items = array_map(fn ($r) => $this->mapRowToProduct($r), $rows);

            return [
                'items' => $items,
                'total' => count($items),
                'source' => 'database_' . $this->schema->getDriver(),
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
            $pdo = $this->schema->getPdo();
            $driver = $this->schema->getDriver();
            $mpTbl = $this->schema->table('catalog.master_products');
            $catTbl = $this->schema->table('catalog.categories');
            $varTbl = $this->schema->table('catalog.variants');
            $offerTbl = $this->schema->table('offers.offers');
            $vendorTbl = $this->schema->table('vendor.vendors');

            $idExpr = $driver === 'pgsql' ? 'mp.id::text = ?' : 'mp.id = ?';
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
                    c.name as category_name
                FROM {$mpTbl} mp
                JOIN {$catTbl} c ON c.id = mp.category_id
                WHERE {$idExpr} OR LOWER(mp.title) = LOWER(?)
                LIMIT 1
            ";

            $stmt = $pdo->prepare($sql);
            $stmt->execute([$id, $id]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);

            if ($row) {
                $offerStmt = $pdo->prepare("
                    SELECT
                        var.id as variant_id,
                        o.id as offer_id,
                        o.price_minor,
                        o.compare_at_minor,
                        o.currency,
                        v.id as vendor_id,
                        v.business_name as vendor_name,
                        v.tier as vendor_tier,
                        v.rating as vendor_rating
                    FROM {$varTbl} var
                    LEFT JOIN {$offerTbl} o ON o.variant_id = var.id AND o.status = 'active'
                    LEFT JOIN {$vendorTbl} v ON v.id = o.vendor_id
                    WHERE var.master_product_id = ?
                    ORDER BY o.price_minor ASC
                    LIMIT 1
                ");
                $offerStmt->execute([$row['id']]);
                $offer = $offerStmt->fetch(\PDO::FETCH_ASSOC) ?: [];

                $stockLeft = 25;
                if (!empty($offer['variant_id'])) {
                    try {
                        $stockTbl = $this->schema->table('inventory.stock_levels');
                        $sStmt = $pdo->prepare("SELECT SUM(on_hand - reserved) as stock_left FROM {$stockTbl} WHERE variant_id = ?");
                        $sStmt->execute([$offer['variant_id']]);
                        $sRow = $sStmt->fetch(\PDO::FETCH_ASSOC);
                        if ($sRow && $sRow['stock_left'] !== null) {
                            $stockLeft = max(0, (int) $sRow['stock_left']);
                        }
                    } catch (\Throwable) {
                    }
                }

                $priceNgn = !empty($offer['price_minor']) ? (int) round(((float) $offer['price_minor']) / 100) : 0;
                $compareAtNgn = !empty($offer['compare_at_minor']) ? (int) round(((float) $offer['compare_at_minor']) / 100) : null;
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
                        'storeName' => $offer['vendor_name'] ?? 'Verified Merchant',
                        'vendorTier' => $offer['vendor_tier'] ?? 'tier_1',
                        'vendorRating' => 4.9,
                        'vendorLocation' => 'Kaduna Hub',
                        'rating' => (float) ($row['rating'] ?? 5.0) ?: 5.0,
                        'reviewsCount' => (int) ($row['reviews_count'] ?? 0),
                        'type' => ($row['category_slug'] ?? '') === 'digital' ? 'digital' : 'physical',
                        'stockLeft' => $stockLeft,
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
                    'source' => 'database_' . $driver,
                ];
            }

            return ['product' => null, 'source' => 'database_' . $driver];
        } catch (\Throwable) {
            return ['product' => null, 'source' => 'fallback_resilient'];
        }
    }

    public function getDbCategories(): array
    {
        try {
            $this->schema->ensureDatabaseReady();
            $pdo = $this->schema->getPdo();
            $catTbl = $this->schema->table('catalog.categories');
            $mpTbl = $this->schema->table('catalog.master_products');

            $sql = "
                SELECT
                    c.id,
                    c.slug,
                    c.name,
                    c.icon_url,
                    COUNT(mp.id) as product_count
                FROM {$catTbl} c
                LEFT JOIN {$mpTbl} mp ON mp.category_id = c.id AND mp.status = 'published'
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

    public function createDbProduct(array $input, array $session): array
    {
        $conn = $this->schema->checkDatabaseConnection();
        if (empty($conn['connected'])) {
            return [
                'success' => false,
                'status' => 503,
                'message' => $conn['error'] ?? 'Database connection unavailable.',
            ];
        }

        $this->schema->ensureDatabaseReady();
        $pdo = $this->schema->getPdo();

        $catTbl = $this->schema->table('catalog.categories');
        $vendorTbl = $this->schema->table('vendor.vendors');
        $mpTbl = $this->schema->table('catalog.master_products');
        $varTbl = $this->schema->table('catalog.variants');
        $offerTbl = $this->schema->table('offers.offers');
        $stockTbl = $this->schema->table('inventory.stock_levels');

        $catInput = strtolower(trim((string) ($input['category'] ?? 'computing')));
        $catStmt = $pdo->prepare("SELECT id, slug, name FROM {$catTbl} WHERE LOWER(slug) = LOWER(?) OR LOWER(name) = LOWER(?) LIMIT 1");
        $catStmt->execute([$catInput, $catInput]);
        $categoryRow = $catStmt->fetch(\PDO::FETCH_ASSOC);

        if (!$categoryRow) {
            $fallbackCat = $pdo->query("SELECT id, slug, name FROM {$catTbl} ORDER BY slug ASC LIMIT 1");
            $categoryRow = $fallbackCat ? $fallbackCat->fetch(\PDO::FETCH_ASSOC) : null;
        }
        if (!$categoryRow) {
            return ['success' => false, 'status' => 400, 'message' => 'No product categories found in database.'];
        }

        $userId = (string) ($session['userId'] ?? '');
        $role = strtoupper((string) ($session['role'] ?? 'VENDOR'));

        $pdo->beginTransaction();
        try {
            $vendorRow = null;
            if ($userId !== '') {
                $vStmt = $pdo->prepare("SELECT id, business_name FROM {$vendorTbl} WHERE user_id = ? LIMIT 1");
                $vStmt->execute([$userId]);
                $vendorRow = $vStmt->fetch(\PDO::FETCH_ASSOC);
            }

            if (!$vendorRow) {
                $vendorId = SecurityService::generateUuidV4();
                $businessName = $role === 'ADMIN'
                    ? 'Manga Official Store'
                    : (trim((string) ($session['name'] ?? '')) !== '' ? trim((string) $session['name']) . ' Store' : 'Manga Verified Merchant');
                $vIns = $pdo->prepare("
                    INSERT INTO {$vendorTbl} (id, user_id, business_name, legal_entity_type, tier, status, rating, created_at)
                    VALUES (?, ?, ?, 'Verified Partner', 'tier_1', 'active', 4.95, ?)
                ");
                $vIns->execute([
                    $vendorId,
                    strlen($userId) === 36 ? $userId : null,
                    $businessName,
                    gmdate('Y-m-d H:i:s'),
                ]);
                $vendorRow = ['id' => $vendorId, 'business_name' => $businessName];
            }

            $productId = SecurityService::generateUuidV4();
            $variantId = SecurityService::generateUuidV4();
            $offerId = SecurityService::generateUuidV4();
            $stockId = SecurityService::generateUuidV4();
            $sku = 'MNG-' . strtoupper(bin2hex(random_bytes(4)));

            $priceMinor = (int) round(((float) $input['priceNgn']) * 100);
            $compareAtMinor = !empty($input['oldPriceNgn'])
                ? (int) round(((float) $input['oldPriceNgn']) * 100)
                : (int) round($priceMinor * 1.2);
            $stockLeft = max(0, (int) ($input['stockLeft'] ?? 25));
            $nowSql = gmdate('Y-m-d H:i:s');
            $imageUrl = (string) ($input['imageUrl'] ?? '');

            $mpStmt = $pdo->prepare("
                INSERT INTO {$mpTbl} (
                    id, brand_name, title, description, category_id, status,
                    image_url, gallery, rating, reviews_count, attributes, created_at
                ) VALUES (?, ?, ?, ?, ?, 'published', ?, ?, 5.00, 1, ?, ?)
            ");
            $mpStmt->execute([
                $productId,
                $input['brand'],
                $input['title'],
                $input['description'],
                $categoryRow['id'],
                $imageUrl !== '' ? $imageUrl : null,
                json_encode($imageUrl !== '' ? [$imageUrl] : []),
                json_encode(['category' => $categoryRow['slug']]),
                $nowSql,
            ]);

            $varStmt = $pdo->prepare("
                INSERT INTO {$varTbl} (id, master_product_id, sku_canonical, option_values, weight_g, dims_mm)
                VALUES (?, ?, ?, ?, 500, ?)
            ");
            $varStmt->execute([
                $variantId,
                $productId,
                $sku,
                json_encode(['edition' => 'Standard']),
                json_encode(['l' => 200, 'w' => 150, 'h' => 80]),
            ]);

            $offerStmt = $pdo->prepare("
                INSERT INTO {$offerTbl} (id, vendor_id, variant_id, `condition`, price_minor, compare_at_minor, currency, status)
                VALUES (?, ?, ?, 'new', ?, ?, 'NGN', 'active')
            ");
            $offerStmt->execute([
                $offerId,
                $vendorRow['id'],
                $variantId,
                $priceMinor,
                $compareAtMinor,
            ]);

            $stockStmt = $pdo->prepare("
                INSERT INTO {$stockTbl} (id, variant_id, on_hand, reserved, updated_at)
                VALUES (?, ?, ?, 0, ?)
            ");
            $stockStmt->execute([
                $stockId,
                $variantId,
                $stockLeft,
                $nowSql,
            ]);

            $pdo->commit();

            return [
                'success' => true,
                'product' => $this->mapRowToProduct([
                    'id' => $productId,
                    'title' => $input['title'],
                    'brand_name' => $input['brand'],
                    'category_slug' => $categoryRow['slug'],
                    'category_name' => $categoryRow['name'],
                    'price_minor' => $priceMinor,
                    'compare_at_minor' => $compareAtMinor,
                    'image_url' => $imageUrl !== '' ? $imageUrl : null,
                    'rating' => 5.0,
                    'reviews_count' => 1,
                    'vendor_name' => $vendorRow['business_name'],
                    'offer_id' => $offerId,
                    'stock_left' => $stockLeft,
                ]),
            ];
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return [
                'success' => false,
                'status' => 500,
                'message' => 'Failed to create product: ' . $e->getMessage(),
            ];
        }
    }
}
