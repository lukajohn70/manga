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
                    mp.gallery,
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
                    mp.gallery,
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
                $galleryRaw = is_string($row['gallery'] ?? null) ? json_decode($row['gallery'], true) : ($row['gallery'] ?? []);
                $gallery = (is_array($galleryRaw) && count($galleryRaw) > 0) ? array_values($galleryRaw) : [$image];
                $attrs = is_string($row['attributes'] ?? null) ? (json_decode($row['attributes'], true) ?: []) : [];
                $type = ($attrs['type'] ?? null) === 'digital' || ($row['category_slug'] ?? '') === 'digital' ? 'digital' : 'physical';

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
                        'gallery' => $gallery,
                        'storeName' => $offer['vendor_name'] ?? 'Verified Merchant',
                        'vendorTier' => $offer['vendor_tier'] ?? 'tier_1',
                        'vendorRating' => 4.9,
                        'vendorLocation' => 'Kaduna Hub',
                        'rating' => (float) ($row['rating'] ?? 5.0) ?: 5.0,
                        'reviewsCount' => (int) ($row['reviews_count'] ?? 0),
                        'type' => $type,
                        'stockLeft' => $stockLeft,
                        'deliveryEstimate' => $type === 'digital' ? 'Instant Digital Download / License Key' : 'Manga Express • Tomorrow',
                        'warranty' => '1 Year Warranty',
                        'hook' => (string) $row['title'],
                        'scannableBenefits' => $attrs['highlights'] ?? [],
                        'narrativeStory' => $row['description'] ?: '',
                        'specs' => $attrs['specs'] ?? [],
                        'boxContents' => $attrs['boxContents'] ?? [],
                        'isPreorder' => !empty($attrs['isPreorder']),
                        'preorderNote' => $attrs['preorderNote'] ?? null,
                        'trustShipping' => [
                            'warrantyDuration' => '1 Year Official Warranty',
                            'returnPolicy' => '7-Day Return Guarantee',
                            'kadunaSameDay' => true,
                            'nationwideDelivery' => '24-48h Delivery',
                            'sellerAccredited' => true,
                            'escrowProtected' => true,
                        ],
                        'faq' => [],
                        'highlights' => $attrs['highlights'] ?? [],
                        'variants' => $attrs['variants'] ?? [],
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
            $gallery = array_values(array_unique(array_filter(is_array($input['gallery'] ?? null) ? $input['gallery'] : [])));
            $imageUrl = trim((string) ($input['imageUrl'] ?? ''));
            if ($imageUrl !== '' && !in_array($imageUrl, $gallery, true)) {
                array_unshift($gallery, $imageUrl);
            } elseif ($imageUrl === '' && count($gallery) > 0) {
                $imageUrl = (string) $gallery[0];
            }

            $productType = (($input['type'] ?? '') === 'digital' || $categoryRow['slug'] === 'digital') ? 'digital' : 'physical';
            $attributes = [
                'category' => $categoryRow['slug'],
                'type' => $productType,
                'highlights' => array_values(array_filter(is_array($input['highlights'] ?? null) ? $input['highlights'] : [])),
                'specs' => array_values(array_filter(is_array($input['specs'] ?? null) ? $input['specs'] : [])),
                'boxContents' => array_values(array_filter(is_array($input['boxContents'] ?? null) ? $input['boxContents'] : [])),
                'isPreorder' => !empty($input['isPreorder']),
                'preorderNote' => !empty($input['isPreorder']) ? (string) ($input['preorderNote'] ?? 'Ships on release date') : null,
                'variants' => is_array($input['variants'] ?? null) ? $input['variants'] : [],
            ];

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
                json_encode($gallery),
                json_encode($attributes),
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
                json_encode($attributes['variants'] ?: ['edition' => 'Standard']),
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

    public function getVendorProducts(string $vendorId): array
    {
        try {
            $this->schema->ensureDatabaseReady();
            $pdo = $this->schema->getPdo();
            $mpTbl = $this->schema->table('catalog.master_products');
            $catTbl = $this->schema->table('catalog.categories');
            $varTbl = $this->schema->table('catalog.variants');
            $offerTbl = $this->schema->table('offers.offers');
            $stockTbl = $this->schema->table('inventory.stock_levels');

            $sql = "
                SELECT
                    mp.id, mp.title, mp.brand_name, mp.description, mp.image_url, mp.gallery, mp.attributes, mp.status, mp.created_at,
                    c.slug as category_slug, c.name as category_name,
                    var.id as variant_id, var.sku_canonical,
                    o.id as offer_id, o.price_minor, o.compare_at_minor
                FROM {$offerTbl} o
                JOIN {$varTbl} var ON var.id = o.variant_id
                JOIN {$mpTbl} mp ON mp.id = var.master_product_id
                JOIN {$catTbl} c ON c.id = mp.category_id
                WHERE o.vendor_id = ?
                ORDER BY mp.created_at DESC
            ";
            $stmt = $pdo->prepare($sql);
            $stmt->execute([$vendorId]);
            $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];

            $variantIds = array_values(array_unique(array_filter(array_map(fn ($r) => (string) ($r['variant_id'] ?? ''), $rows))));
            $stockByVar = [];
            if (count($variantIds) > 0) {
                $placeholders = implode(',', array_fill(0, count($variantIds), '?'));
                $sStmt = $pdo->prepare("SELECT variant_id, SUM(on_hand - reserved) as stock_left FROM {$stockTbl} WHERE variant_id IN ({$placeholders}) GROUP BY variant_id");
                $sStmt->execute($variantIds);
                foreach ($sStmt->fetchAll(\PDO::FETCH_ASSOC) as $sr) {
                    $stockByVar[(string) $sr['variant_id']] = max(0, (int) $sr['stock_left']);
                }
            }

            return array_map(function ($r) use ($stockByVar) {
                $priceNgn = !empty($r['price_minor']) ? (int) round(((float) $r['price_minor']) / 100) : 0;
                $oldPriceNgn = !empty($r['compare_at_minor']) ? (int) round(((float) $r['compare_at_minor']) / 100) : null;
                $attrs = is_string($r['attributes'] ?? null) ? (json_decode($r['attributes'], true) ?: []) : [];
                $gallery = is_string($r['gallery'] ?? null) ? (json_decode($r['gallery'], true) ?: []) : [];
                $type = ($attrs['type'] ?? null) === 'digital' || ($r['category_slug'] ?? '') === 'digital' ? 'digital' : 'physical';

                return [
                    'id' => (string) $r['id'],
                    'sku' => (string) ($r['sku_canonical'] ?: ('SKU-' . substr((string) $r['id'], 0, 8))),
                    'title' => (string) $r['title'],
                    'brand' => $r['brand_name'] ?: 'Generic',
                    'description' => $r['description'] ?: '',
                    'category' => $r['category_slug'] ?: 'computing',
                    'categoryName' => $r['category_name'] ?: 'General Products',
                    'type' => $type,
                    'priceNgn' => $priceNgn,
                    'oldPriceNgn' => $oldPriceNgn,
                    'stockLeft' => $stockByVar[(string) ($r['variant_id'] ?? '')] ?? 25,
                    'image' => $r['image_url'] ?: 'https://images.unsplash.com/photo-1505740420928-5e560c06d30e?auto=format&fit=crop&w=900&q=85',
                    'gallery' => is_array($gallery) ? $gallery : [],
                    'highlights' => $attrs['highlights'] ?? [],
                    'specs' => $attrs['specs'] ?? [],
                    'boxContents' => $attrs['boxContents'] ?? [],
                    'isPreorder' => !empty($attrs['isPreorder']),
                    'preorderNote' => $attrs['preorderNote'] ?? null,
                    'variants' => $attrs['variants'] ?? [],
                    'status' => $r['status'] ?: 'published',
                ];
            }, $rows);
        } catch (\Throwable) {
            return [];
        }
    }

    public function updateDbProduct(string $id, array $input, array $session): array
    {
        try {
            $this->schema->ensureDatabaseReady();
            $pdo = $this->schema->getPdo();
            $mpTbl = $this->schema->table('catalog.master_products');
            $varTbl = $this->schema->table('catalog.variants');
            $offerTbl = $this->schema->table('offers.offers');
            $stockTbl = $this->schema->table('inventory.stock_levels');
            $vendorTbl = $this->schema->table('vendor.vendors');
            $catTbl = $this->schema->table('catalog.categories');

            $stmt = $pdo->prepare("
                SELECT mp.id, mp.attributes, var.id as variant_id, o.id as offer_id, o.vendor_id, v.user_id
                FROM {$mpTbl} mp
                JOIN {$varTbl} var ON var.master_product_id = mp.id
                JOIN {$offerTbl} o ON o.variant_id = var.id
                JOIN {$vendorTbl} v ON v.id = o.vendor_id
                WHERE mp.id = ?
                LIMIT 1
            ");
            $stmt->execute([$id]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            if (!$row) {
                return ['success' => false, 'status' => 404, 'message' => 'Product not found.'];
            }

            $role = strtoupper((string) ($session['role'] ?? ''));
            if ($role !== 'ADMIN' && (string) ($row['user_id'] ?? '') !== (string) ($session['userId'] ?? '')) {
                return ['success' => false, 'status' => 403, 'message' => 'Access denied: You can only update your own store products.'];
            }

            $pdo->beginTransaction();
            try {
                if (array_key_exists('stockLeft', $input)) {
                    $newStock = max(0, (int) $input['stockLeft']);
                    $uStock = $pdo->prepare("UPDATE {$stockTbl} SET on_hand = ?, reserved = 0, updated_at = ? WHERE variant_id = ?");
                    $uStock->execute([$newStock, gmdate('Y-m-d H:i:s'), $row['variant_id']]);
                    if ($uStock->rowCount() === 0) {
                        $pdo->prepare("INSERT INTO {$stockTbl} (id, variant_id, on_hand, reserved, updated_at) VALUES (?, ?, ?, 0, ?)")
                            ->execute([SecurityService::generateUuidV4(), $row['variant_id'], $newStock, gmdate('Y-m-d H:i:s')]);
                    }
                }

                if (isset($input['priceNgn']) && (float) $input['priceNgn'] > 0) {
                    $priceMinor = (int) round(((float) $input['priceNgn']) * 100);
                    $compareMinor = !empty($input['oldPriceNgn'])
                        ? (int) round(((float) $input['oldPriceNgn']) * 100)
                        : (int) round($priceMinor * 1.2);
                    $pdo->prepare("UPDATE {$offerTbl} SET price_minor = ?, compare_at_minor = ? WHERE id = ?")
                        ->execute([$priceMinor, $compareMinor, $row['offer_id']]);
                }

                if (!empty($input['title'])) {
                    $catIdSql = '';
                    $params = [
                        $input['title'],
                        $input['brand'] ?? 'Generic',
                        $input['description'] ?? '',
                    ];
                    if (!empty($input['category'])) {
                        $cStmt = $pdo->prepare("SELECT id, slug FROM {$catTbl} WHERE LOWER(slug) = LOWER(?) LIMIT 1");
                        $cStmt->execute([$input['category']]);
                        if ($catRow = $cStmt->fetch(\PDO::FETCH_ASSOC)) {
                            $catIdSql = ', category_id = ?';
                            $params[] = $catRow['id'];
                        }
                    }

                    $attrs = is_string($row['attributes'] ?? null) ? (json_decode($row['attributes'], true) ?: []) : [];
                    if (isset($input['type'])) $attrs['type'] = $input['type'] === 'digital' ? 'digital' : 'physical';
                    if (isset($input['highlights'])) $attrs['highlights'] = array_values(array_filter((array) $input['highlights']));
                    if (isset($input['specs'])) $attrs['specs'] = array_values(array_filter((array) $input['specs']));
                    if (isset($input['boxContents'])) $attrs['boxContents'] = array_values(array_filter((array) $input['boxContents']));
                    if (array_key_exists('isPreorder', $input)) {
                        $attrs['isPreorder'] = !empty($input['isPreorder']);
                        $attrs['preorderNote'] = !empty($input['isPreorder']) ? (string) ($input['preorderNote'] ?? 'Ships on release date') : null;
                    }
                    if (isset($input['variants'])) $attrs['variants'] = (array) $input['variants'];

                    $imgSql = '';
                    if (array_key_exists('imageUrl', $input) || array_key_exists('gallery', $input)) {
                        $gallery = array_values(array_unique(array_filter((array) ($input['gallery'] ?? []))));
                        $img = trim((string) ($input['imageUrl'] ?? ''));
                        if ($img !== '' && !in_array($img, $gallery, true)) {
                            array_unshift($gallery, $img);
                        } elseif ($img === '' && count($gallery) > 0) {
                            $img = (string) $gallery[0];
                        }
                        $imgSql = ', image_url = ?, gallery = ?';
                        $params[] = $img !== '' ? $img : null;
                        $params[] = json_encode($gallery);
                    }

                    $params[] = json_encode($attrs);
                    $params[] = $id;
                    $pdo->prepare("UPDATE {$mpTbl} SET title = ?, brand_name = ?, description = ? {$catIdSql} {$imgSql}, attributes = ? WHERE id = ?")
                        ->execute($params);
                }

                $pdo->commit();
                return ['success' => true, 'message' => 'Product updated successfully.'];
            } catch (\Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                return ['success' => false, 'status' => 500, 'message' => 'Failed to update product: ' . $e->getMessage()];
            }
        } catch (\Throwable $e) {
            return ['success' => false, 'status' => 500, 'message' => $e->getMessage()];
        }
    }

    public function deleteDbProduct(string $id, array $session): array
    {
        try {
            $this->schema->ensureDatabaseReady();
            $pdo = $this->schema->getPdo();
            $mpTbl = $this->schema->table('catalog.master_products');
            $varTbl = $this->schema->table('catalog.variants');
            $offerTbl = $this->schema->table('offers.offers');
            $stockTbl = $this->schema->table('inventory.stock_levels');
            $vendorTbl = $this->schema->table('vendor.vendors');

            $stmt = $pdo->prepare("
                SELECT mp.id, var.id as variant_id, o.id as offer_id, v.user_id
                FROM {$mpTbl} mp
                JOIN {$varTbl} var ON var.master_product_id = mp.id
                JOIN {$offerTbl} o ON o.variant_id = var.id
                JOIN {$vendorTbl} v ON v.id = o.vendor_id
                WHERE mp.id = ?
                LIMIT 1
            ");
            $stmt->execute([$id]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            if (!$row) {
                return ['success' => false, 'status' => 404, 'message' => 'Product not found.'];
            }

            $role = strtoupper((string) ($session['role'] ?? ''));
            if ($role !== 'ADMIN' && (string) ($row['user_id'] ?? '') !== (string) ($session['userId'] ?? '')) {
                return ['success' => false, 'status' => 403, 'message' => 'Access denied: You can only delete your own store products.'];
            }

            $pdo->beginTransaction();
            try {
                $pdo->prepare("DELETE FROM {$stockTbl} WHERE variant_id = ?")->execute([$row['variant_id']]);
                $pdo->prepare("DELETE FROM {$offerTbl} WHERE id = ?")->execute([$row['offer_id']]);
                $pdo->prepare("DELETE FROM {$varTbl} WHERE id = ?")->execute([$row['variant_id']]);
                $pdo->prepare("DELETE FROM {$mpTbl} WHERE id = ?")->execute([$id]);
                $pdo->commit();
                return ['success' => true, 'message' => 'Product removed from catalog.'];
            } catch (\Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                return ['success' => false, 'status' => 500, 'message' => 'Failed to delete product: ' . $e->getMessage()];
            }
        } catch (\Throwable $e) {
            return ['success' => false, 'status' => 500, 'message' => $e->getMessage()];
        }
    }
}
