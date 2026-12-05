<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\CatalogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProductController extends Controller
{
    public function __construct(private readonly CatalogService $catalog)
    {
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
}
