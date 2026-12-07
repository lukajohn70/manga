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

            $created = $this->catalog->createDbProduct([
                'title' => $title,
                'brand' => $brand,
                'description' => $description,
                'category' => $category,
                'priceNgn' => $priceNgn,
                'oldPriceNgn' => $oldPriceNgn,
                'stockLeft' => $stockLeft,
                'imageUrl' => $imageUrl,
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
}
