<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\CatalogService;
use Illuminate\Http\JsonResponse;

class CategoryController extends Controller
{
    public function __construct(private readonly CatalogService $catalog)
    {
    }

    public function index(): JsonResponse
    {
        try {
            return response()->json([
                'success' => true,
                'categories' => $this->catalog->getDbCategories(),
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => true,
                'categories' => [
                    ['id' => '1', 'slug' => 'computing', 'name' => 'Phones & Computing', 'icon' => 'fa-laptop', 'count' => 8],
                    ['id' => '2', 'slug' => 'electronics', 'name' => 'Electronics & Audio', 'icon' => 'fa-headphones', 'count' => 6],
                    ['id' => '3', 'slug' => 'fashion', 'name' => 'Fashion & Streetwear', 'icon' => 'fa-shirt', 'count' => 5],
                    ['id' => '4', 'slug' => 'home', 'name' => 'Home & Appliances', 'icon' => 'fa-couch', 'count' => 4],
                    ['id' => '5', 'slug' => 'digital', 'name' => 'Software & Digital Assets', 'icon' => 'fa-code', 'count' => 3],
                ],
                'fallback' => true,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
