<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\CatalogService;
use App\Services\EmailService;
use App\Services\OrderService;
use App\Services\SecurityService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CheckoutController extends Controller
{
    public function __construct(
        private readonly SecurityService $security,
        private readonly CatalogService $catalog,
        private readonly OrderService $orders,
        private readonly EmailService $emailService,
    ) {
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
            $payload = $request->all();

            $customer = $payload['customer'] ?? null;
            if (!is_array($customer)) {
                return response()->json(['success' => false, 'message' => 'Customer delivery information is required.'], 400);
            }

            $cleanEmail = strtolower(trim((string) ($customer['email'] ?? $session['email'] ?? '')));
            if (!$this->security->validateEmail($cleanEmail)) {
                return response()->json(['success' => false, 'message' => 'Please provide a valid delivery contact email address.'], 400);
            }

            $cleanName = $this->security->sanitizeString($customer['name'] ?? '');
            if (strlen($cleanName) < 2 || strlen($cleanName) > 100) {
                return response()->json(['success' => false, 'message' => 'Recipient name must be between 2 and 100 characters.'], 400);
            }

            $cleanPhone = $this->security->sanitizeString($customer['phone'] ?? '');
            if (!$this->security->validatePhone($cleanPhone)) {
                return response()->json(['success' => false, 'message' => 'Please provide a valid recipient phone number.'], 400);
            }

            $cleanState = $this->security->sanitizeString($customer['state'] ?? '');
            if (strlen($cleanState) < 2 || strlen($cleanState) > 50) {
                return response()->json(['success' => false, 'message' => 'Valid delivery state is required.'], 400);
            }

            $cleanAddress = $this->security->sanitizeString($customer['address'] ?? '');
            if (strlen($cleanAddress) < 5 || strlen($cleanAddress) > 255) {
                return response()->json(['success' => false, 'message' => 'Please provide a complete delivery street address (minimum 5 characters).'], 400);
            }

            $cleanLga = $this->security->sanitizeString($customer['lga'] ?? '');

            $rawItems = $payload['items'] ?? null;
            if (!is_array($rawItems) || count($rawItems) === 0) {
                return response()->json(['success' => false, 'message' => 'Your shopping cart is empty.'], 400);
            }
            if (count($rawItems) > 50) {
                return response()->json(['success' => false, 'message' => 'Maximum 50 items allowed per order.'], 400);
            }

            $verifiedItems = [];
            $verifiedSubtotalNgn = 0;

            foreach ($rawItems as $it) {
                if (!is_array($it) || empty($it['id']) || !is_string($it['id'])) {
                    return response()->json(['success' => false, 'message' => 'Cart contains an item with missing product ID.'], 400);
                }

                $qty = (int) floor((float) ($it['quantity'] ?? 0));
                if ($qty < 1 || $qty > 100) {
                    $label = $it['name'] ?? $it['id'];
                    return response()->json([
                        'success' => false,
                        'message' => "Invalid quantity for item {$label}. Quantity must be between 1 and 100.",
                    ], 400);
                }

                $canonicalPriceNgn = null;
                $canonicalTitle = $this->security->sanitizeString($it['name'] ?? 'Verified Product');
                $canonicalSeller = $this->security->sanitizeString($it['seller'] ?? 'Manga Verified Partner');
                $canonicalImage = $it['image'] ?? null;

                $dbProduct = $this->catalog->getDbProductById($it['id']);
                if (!empty($dbProduct['product']) && ($dbProduct['product']['priceNgn'] ?? 0) > 0) {
                    $canonicalPriceNgn = (int) $dbProduct['product']['priceNgn'];
                    $canonicalTitle = (string) $dbProduct['product']['title'];
                    $canonicalSeller = (string) $dbProduct['product']['storeName'];
                    $canonicalImage = $dbProduct['product']['image'];
                }

                if ($canonicalPriceNgn === null || $canonicalPriceNgn <= 0) {
                    if (isset($it['priceNgn']) && is_numeric($it['priceNgn']) && (float) $it['priceNgn'] >= 100) {
                        $canonicalPriceNgn = (int) round((float) $it['priceNgn']);
                    } else {
                        $label = $it['name'] ?? $it['id'];
                        return response()->json([
                            'success' => false,
                            'message' => "Product \"{$label}\" is no longer available or invalid price.",
                        ], 400);
                    }
                }

                $verifiedSubtotalNgn += ($canonicalPriceNgn * $qty);
                $verifiedItems[] = [
                    'id' => $it['id'],
                    'name' => $canonicalTitle,
                    'seller' => $canonicalSeller,
                    'priceNgn' => $canonicalPriceNgn,
                    'priceUsd' => (int) round($canonicalPriceNgn / 1400),
                    'quantity' => $qty,
                    'image' => $canonicalImage,
                ];
            }

            $deliveryType = ($payload['deliveryType'] ?? 'doorstep') === 'pickup' ? 'pickup' : 'doorstep';
            $deliveryFee = $deliveryType === 'doorstep' ? 2500 : 0;
            $verifiedTotalNgn = $verifiedSubtotalNgn + $deliveryFee;
            $verifiedTotalUsd = (int) round($verifiedTotalNgn / 1400);

            $safePaymentMethod = $this->security->sanitizeString($payload['paymentMethod'] ?? 'Paystack Escrow Card');
            $defaultRef = 'PSK-' . strtoupper(base_convert((string) ((int) (microtime(true) * 1000)), 10, 36));
            $safePaymentRef = $this->security->sanitizeString($payload['paymentRef'] ?? $defaultRef);

            $result = $this->orders->createDbOrder([
                'buyerId' => $session['userId'] ?? ($payload['buyerId'] ?? null),
                'buyerEmail' => $cleanEmail,
                'items' => $verifiedItems,
                'customer' => [
                    'name' => $cleanName,
                    'phone' => $cleanPhone,
                    'address' => trim("{$cleanAddress}, {$cleanLga}"),
                    'city' => $cleanLga !== '' ? $cleanLga : 'Kaduna',
                    'state' => $cleanState,
                ],
                'deliveryType' => $deliveryType,
                'paymentMethod' => $safePaymentMethod,
                'paymentRef' => $safePaymentRef,
                'totals' => [
                    'subtotalNgn' => $verifiedSubtotalNgn,
                    'deliveryFeeNgn' => $deliveryFee,
                    'discountNgn' => 0,
                    'totalNgn' => $verifiedTotalNgn,
                    'totalUsd' => $verifiedTotalUsd,
                ],
            ]);

            try {
                $this->emailService->sendOrderConfirmationEmail([
                    'orderNumber' => $result['orderNumber'],
                    'customerName' => $cleanName,
                    'customerEmail' => $cleanEmail,
                    'items' => array_map(fn ($i) => [
                        'title' => $i['name'],
                        'quantity' => $i['quantity'],
                        'price' => $i['priceNgn'],
                    ], $verifiedItems),
                    'totalAmount' => $verifiedTotalNgn,
                    'deliveryAddress' => "{$cleanAddress}, {$cleanLga}, {$cleanState}",
                    'isKadunaSameDay' => str_contains(strtolower($cleanState), 'kaduna'),
                ]);
            } catch (\Throwable) {
            }

            return response()->json([
                'success' => true,
                'orderNumber' => $result['orderNumber'],
                'orderId' => $result['orderId'],
                'status' => $result['status'],
                'currency' => $result['currency'],
                'paymentRef' => $result['paymentRef'],
                'placedAt' => $result['placedAt'],
                'message' => 'Order verified and securely registered.',
                'totals' => [
                    'subtotalNgn' => $verifiedSubtotalNgn,
                    'deliveryFeeNgn' => $deliveryFee,
                    'totalNgn' => $verifiedTotalNgn,
                    'totalUsd' => $verifiedTotalUsd,
                ],
                'source' => $result['source'],
            ]);
        } catch (\Throwable) {
            return response()->json([
                'success' => false,
                'message' => 'Unable to process checkout. Please verify order details and try again.',
            ], 500);
        }
    }
}
