<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\OrderService;
use App\Services\SecurityService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TrackingController extends Controller
{
    public function __construct(
        private readonly SecurityService $security,
        private readonly OrderService $orders,
    ) {
    }

    public function show(Request $request, string $ref): JsonResponse
    {
        try {
            $cleanRef = $this->security->sanitizeString(urldecode($ref));
            $len = strlen($cleanRef);

            if ($len < 3 || $len > 64) {
                return response()->json([
                    'success' => false,
                    'message' => 'Invalid order tracking reference format.',
                ], 400);
            }

            $session = $this->security->getSessionFromRequest($request);
            $dbOrder = $this->orders->getDbOrderByRef($cleanRef);

            if ($dbOrder) {
                $buyerEmail = strtolower((string) ($dbOrder['buyerEmail'] ?? ''));
                $isOwner = $session && (
                    ($buyerEmail !== '' && strtolower((string) ($session['email'] ?? '')) === $buyerEmail) ||
                    (($session['role'] ?? '') === 'ADMIN')
                );

                $safeData = $dbOrder;
                unset($safeData['buyerEmail']);

                if (!$isOwner) {
                    $safeData['address'] = [
                        'city' => $dbOrder['address']['city'] ?? 'Kaduna',
                        'state' => $dbOrder['address']['state'] ?? 'Kaduna State',
                        'country' => 'Nigeria',
                    ];
                }

                return response()->json([
                    'success' => true,
                    'data' => $safeData,
                    'source' => $dbOrder['source'],
                ]);
            }

            return response()->json([
                'success' => false,
                'message' => 'No shipment found matching reference ' . $cleanRef,
                'data' => null,
            ], 404);
        } catch (\Throwable) {
            return response()->json([
                'success' => false,
                'message' => 'Error looking up tracking details',
                'data' => null,
            ], 500);
        }
    }
}
