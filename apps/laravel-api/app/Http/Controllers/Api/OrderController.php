<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\OrderService;
use App\Services\SecurityService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OrderController extends Controller
{
    public function __construct(
        private readonly SecurityService $security,
        private readonly OrderService $orders,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        try {
            $session = $this->security->getSessionFromRequest($request);
            if (!$session) {
                return response()->json([
                    'success' => false,
                    'message' => 'Authentication required. Please sign in to access your order history.',
                ], 401);
            }

            $requestedEmail = strtolower(trim((string) ($request->query('email') ?: $session['email'])));
            $isOwner = $session['email'] === $requestedEmail;
            $isAdmin = ($session['role'] ?? '') === 'ADMIN';

            if (!$isOwner && !$isAdmin) {
                return response()->json([
                    'success' => false,
                    'message' => 'Access denied: You are only authorized to access your own account records.',
                ], 403);
            }

            $list = $this->orders->getDbOrdersByEmail($requestedEmail);

            return response()->json([
                'success' => true,
                'orders' => $list,
                'count' => count($list),
                'source' => 'database_postgres',
            ]);
        } catch (\Throwable) {
            return response()->json(['success' => false, 'message' => 'Failed to retrieve orders.'], 500);
        }
    }

    public function store(Request $request): JsonResponse
    {
        try {
            if (!$this->security->verifyCsrf($request)) {
                return response()->json(['success' => false, 'message' => 'Invalid or missing CSRF token.'], 403);
            }

            $session = $this->security->getSessionFromRequest($request);
            $body = $request->all();
            $buyerEmail = strtolower(trim((string) ($body['buyerEmail'] ?? $session['email'] ?? '')));

            if (!$this->security->validateEmail($buyerEmail)) {
                return response()->json(['success' => false, 'message' => 'Valid buyer email is required.'], 400);
            }

            if ($session && ($session['role'] ?? '') !== 'ADMIN' && $session['email'] !== $buyerEmail) {
                return response()->json(['success' => false, 'message' => 'Authenticated user mismatch.'], 403);
            }

            $body['buyerEmail'] = $buyerEmail;
            $body['buyerId'] = $session['userId'] ?? ($body['buyerId'] ?? null);

            $result = $this->orders->createDbOrder($body);

            return response()->json([
                'success' => true,
                'order' => $result,
            ]);
        } catch (\Throwable) {
            return response()->json(['success' => false, 'message' => 'Failed to create order.'], 500);
        }
    }
}
