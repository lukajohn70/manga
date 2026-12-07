<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\CatalogService;
use App\Services\SecurityService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProductController extends Controller
{
    public function __construct(
        private readonly CatalogService $catalog,
        private readonly SecurityService $security,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        try {
            $typeParam = $request->query('type');
            $type = ($typeParam === 'digital' || $typeParam === 'physical') ? $typeParam : null;

            $result = $this->catalog->getDbProducts([
                'q' => (string) $request->query('q', ''),
                'category' => (string) $request->query('category', ''),
                'type' => $type,
                'limit' => (int) $request->query('limit', 50),
                'offset' => (int) $request->query('offset', 0),
            ]);

            return response()->json($result);
        } catch (\Throwable $e) {
            $fallback = $this->catalog->getDbProducts([]);
            $fallback['source'] = 'fallback_resilient';
            $fallback['error'] = $e->getMessage();
            return response()->json($fallback);
        }
    }

    public function show(string $id): JsonResponse
    {
        try {
            $result = $this->catalog->getDbProductById($id);
            if (!empty($result['product'])) {
                return response()->json([
                    'success' => true,
                    'product' => $result['product'],
                    'source' => $result['source'],
                ]);
            }

            return response()->json([
                'success' => false,
                'message' => 'Product not found',
                'product' => null,
            ], 404);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'product' => null,
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function store(Request $request): JsonResponse
    {
        try {
            if (!$this->security->verifyCsrf($request)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Invalid or missing CSRF token / cross-origin request rejected.',
                ], 403);
            }

            $session = $this->security->getSessionFromRequest($request);
            if (!$session) {
                return response()->json([
                    'success' => false,
                    'message' => 'Authentication required. Please sign in to add products.',
                ], 401);
            }

            $role = strtoupper((string) ($session['role'] ?? ''));
            if ($role !== 'VENDOR' && $role !== 'ADMIN') {
                return response()->json([
                    'success' => false,
                    'message' => 'Access denied: Merchant or Administrator account required to publish products.',
                ], 403);
            }

            $body = $request->all();
            $title = $this->security->sanitizeString($body['title'] ?? '');
            if (strlen($title) < 2 || strlen($title) > 200) {
                return response()->json([
                    'success' => false,
                    'message' => 'Product title must be between 2 and 200 characters.',
                ], 400);
            }

            $priceNgn = (float) ($body['priceNgn'] ?? 0);
            if (!is_finite($priceNgn) || $priceNgn <= 0) {
                return response()->json([
                    'success' => false,
                    'message' => 'Please enter a valid price in Naira greater than 0.',
                ], 400);
            }

            $oldPriceRaw = $body['oldPriceNgn'] ?? null;
            $oldPriceNgn = ($oldPriceRaw !== null && $oldPriceRaw !== '' && (float) $oldPriceRaw > $priceNgn)
                ? (float) $oldPriceRaw
                : null;

            $stockLeft = max(0, (int) ($body['stockLeft'] ?? 25));
            $brand = $this->security->sanitizeString($body['brand'] ?? 'Generic');
            if ($brand === '') {
                $brand = 'Generic';
            }
            $description = trim(strip_tags((string) ($body['description'] ?? '')));
            if ($description === '') {
                $description = "{$title} — Verified authentic product sold on Manga Marketsquare.";
            }

            $category = strtolower(trim((string) ($body['category'] ?? 'computing')));
            $rawImage = trim((string) ($body['imageUrl'] ?? $body['image'] ?? ''));
            $imageUrl = '';
            if ($rawImage !== '' && (
                str_starts_with($rawImage, 'https://') ||
                str_starts_with($rawImage, 'http://') ||
                str_starts_with($rawImage, '/uploads/') ||
                str_starts_with($rawImage, '/images/')
            )) {
                $imageUrl = $rawImage;
            }

            $gallery = array_values(array_filter(array_map(function ($url) {
                $u = trim((string) $url);
                return (str_starts_with($u, 'https://') || str_starts_with($u, 'http://') || str_starts_with($u, '/uploads/') || str_starts_with($u, '/images/')) ? $u : '';
            }, is_array($body['gallery'] ?? null) ? $body['gallery'] : [])));

            $highlights = array_values(array_filter(array_map(
                fn ($h) => $this->security->sanitizeString((string) $h),
                is_array($body['highlights'] ?? null) ? $body['highlights'] : []
            )));
            $specs = array_values(array_filter(array_map(function ($s) {
                if (!is_array($s)) {
                    return null;
                }
                $k = $this->security->sanitizeString((string) ($s['label'] ?? ''));
                $v = $this->security->sanitizeString((string) ($s['value'] ?? ''));
                return ($k !== '' && $v !== '') ? ['label' => $k, 'value' => $v] : null;
            }, is_array($body['specs'] ?? null) ? $body['specs'] : [])));
            $boxContents = array_values(array_filter(array_map(
                fn ($b) => $this->security->sanitizeString((string) $b),
                is_array($body['boxContents'] ?? null) ? $body['boxContents'] : []
            )));

            $created = $this->catalog->createDbProduct([
                'title' => $title,
                'brand' => $brand,
                'description' => $description,
                'category' => $category,
                'type' => (($body['type'] ?? '') === 'digital') ? 'digital' : 'physical',
                'priceNgn' => $priceNgn,
                'oldPriceNgn' => $oldPriceNgn,
                'stockLeft' => $stockLeft,
                'imageUrl' => $imageUrl,
                'gallery' => $gallery,
                'highlights' => $highlights,
                'specs' => $specs,
                'boxContents' => $boxContents,
                'isPreorder' => !empty($body['isPreorder']),
                'preorderNote' => $this->security->sanitizeString((string) ($body['preorderNote'] ?? '')),
                'variants' => is_array($body['variants'] ?? null) ? $body['variants'] : [],
            ], $session);

            if (empty($created['success'])) {
                return response()->json([
                    'success' => false,
                    'message' => $created['message'] ?? 'Failed to publish product.',
                ], $created['status'] ?? 500);
            }

            return response()->json([
                'success' => true,
                'product' => $created['product'],
                'message' => 'Product published to the Manga Marketplace!',
            ], 201);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to create product.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function update(Request $request, string $id): JsonResponse
    {
        try {
            if (!$this->security->verifyCsrf($request)) {
                return response()->json(['success' => false, 'message' => 'Invalid CSRF token.'], 403);
            }
            $session = $this->security->getSessionFromRequest($request);
            if (!$session) {
                return response()->json(['success' => false, 'message' => 'Authentication required.'], 401);
            }
            if (!in_array(strtoupper((string) ($session['role'] ?? '')), ['VENDOR', 'ADMIN'], true)) {
                return response()->json(['success' => false, 'message' => 'Merchant or Admin role required.'], 403);
            }

            $body = $request->all();
            $payload = [];
            if (array_key_exists('stockLeft', $body)) {
                $payload['stockLeft'] = max(0, (int) $body['stockLeft']);
            }
            if (isset($body['priceNgn']) && (float) $body['priceNgn'] > 0) {
                $payload['priceNgn'] = (float) $body['priceNgn'];
                $payload['oldPriceNgn'] = isset($body['oldPriceNgn']) && $body['oldPriceNgn'] !== '' ? (float) $body['oldPriceNgn'] : null;
            }
            if (!empty($body['title'])) {
                $payload['title'] = $this->security->sanitizeString((string) $body['title']);
                $payload['brand'] = $this->security->sanitizeString((string) ($body['brand'] ?? 'Generic')) ?: 'Generic';
                $payload['category'] = strtolower(trim((string) ($body['category'] ?? 'computing')));
                $payload['description'] = trim(strip_tags((string) ($body['description'] ?? '')));
                if (isset($body['type'])) $payload['type'] = $body['type'] === 'digital' ? 'digital' : 'physical';
                if (isset($body['imageUrl'])) $payload['imageUrl'] = trim((string) $body['imageUrl']);
                if (isset($body['gallery']) && is_array($body['gallery'])) $payload['gallery'] = $body['gallery'];
                if (isset($body['highlights']) && is_array($body['highlights'])) $payload['highlights'] = $body['highlights'];
                if (isset($body['specs']) && is_array($body['specs'])) $payload['specs'] = $body['specs'];
                if (isset($body['boxContents']) && is_array($body['boxContents'])) $payload['boxContents'] = $body['boxContents'];
                if (array_key_exists('isPreorder', $body)) {
                    $payload['isPreorder'] = !empty($body['isPreorder']);
                    $payload['preorderNote'] = $this->security->sanitizeString((string) ($body['preorderNote'] ?? ''));
                }
                if (isset($body['variants']) && is_array($body['variants'])) $payload['variants'] = $body['variants'];
            }

            $res = $this->catalog->updateDbProduct($id, $payload, $session);
            return response()->json($res, $res['success'] ? 200 : ($res['status'] ?? 400));
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        try {
            if (!$this->security->verifyCsrf($request)) {
                return response()->json(['success' => false, 'message' => 'Invalid CSRF token.'], 403);
            }
            $session = $this->security->getSessionFromRequest($request);
            if (!$session) {
                return response()->json(['success' => false, 'message' => 'Authentication required.'], 401);
            }
            if (!in_array(strtoupper((string) ($session['role'] ?? '')), ['VENDOR', 'ADMIN'], true)) {
                return response()->json(['success' => false, 'message' => 'Merchant or Admin role required.'], 403);
            }

            $res = $this->catalog->deleteDbProduct($id, $session);
            return response()->json($res, $res['success'] ? 200 : ($res['status'] ?? 400));
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }
}
