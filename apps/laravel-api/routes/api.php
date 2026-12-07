<?php

use App\Http\Controllers\Api\AdminEmailController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\CheckoutController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\ProductController;
use App\Http\Controllers\Api\SetupController;
use App\Http\Controllers\Api\TrackingController;
use App\Http\Controllers\Api\UploadController;
use App\Http\Controllers\Api\VendorController;
use Illuminate\Support\Facades\Route;

Route::get('/auth', [AuthController::class, 'session']);
Route::post('/auth', [AuthController::class, 'handle']);

Route::get('/products', [ProductController::class, 'index']);
Route::post('/products', [ProductController::class, 'store']);
Route::get('/products/{id}', [ProductController::class, 'show']);
Route::match(['patch', 'put', 'post'], '/products/{id}', [ProductController::class, 'update']);
Route::delete('/products/{id}', [ProductController::class, 'destroy']);

Route::get('/categories', [CategoryController::class, 'index']);

Route::post('/checkout', [CheckoutController::class, 'store']);

Route::get('/orders', [OrderController::class, 'index']);
Route::post('/orders', [OrderController::class, 'store']);

Route::get('/tracking/{ref}', [TrackingController::class, 'show']);

Route::post('/vendor/register', [VendorController::class, 'register']);
Route::get('/vendor/dashboard', [VendorController::class, 'dashboard']);
Route::post('/vendor/profile', [VendorController::class, 'updateProfile']);
Route::post('/vendor/payouts', [VendorController::class, 'requestPayout']);
Route::match(['patch', 'post'], '/vendor/orders/{orderNumber}', [VendorController::class, 'updateOrderStatus']);

Route::post('/upload', [UploadController::class, 'store']);

Route::get('/admin/email', [AdminEmailController::class, 'status']);
Route::post('/admin/email', [AdminEmailController::class, 'action']);

Route::get('/setup', [SetupController::class, 'status']);
Route::post('/setup', [SetupController::class, 'run']);
