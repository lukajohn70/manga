<?php

namespace Tests\Feature;

use App\Services\SecurityService;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class StorefrontApiTest extends TestCase
{
    public function test_auth_session_unauthenticated_and_admin_login_flow(): void
    {
        $this->getJson('/api/auth')
            ->assertOk()
            ->assertJson(['authenticated' => false, 'user' => null]);

        // Cross-origin without CSRF fails
        $this->postJson('/api/auth', ['action' => 'login', 'email' => 'a@b.com', 'password' => '12'])
            ->assertStatus(403);

        // Same-origin admin login via fallback admin store succeeds
        $loginRes = $this->withHeaders([
            'Origin' => 'http://localhost',
            'Host' => 'localhost',
        ])->postJson('/api/auth', [
            'action' => 'admin-login',
            'email' => 'lukajohn70@gmail.com',
            'password' => '12',
        ]);

        $loginRes->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('user.role', 'ADMIN')
            ->assertJsonPath('user.email', 'lukajohn70@gmail.com');

        $token = $loginRes->json('token');
        $this->assertNotEmpty($token);

        // Session check via Bearer token
        $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->getJson('/api/auth')
            ->assertOk()
            ->assertJsonPath('authenticated', true)
            ->assertJsonPath('user.role', 'ADMIN');
    }

    public function test_categories_and_products_endpoints(): void
    {
        $this->getJson('/api/categories')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(5, 'categories');

        $this->getJson('/api/products')
            ->assertOk()
            ->assertJsonStructure(['items', 'total', 'source']);

        $this->getJson('/api/products/non-existent-id')
            ->assertStatus(404)
            ->assertJsonPath('success', false);
    }

    public function test_orders_requires_authentication_and_enforces_isolation(): void
    {
        $this->getJson('/api/orders')
            ->assertStatus(401)
            ->assertJsonPath('success', false);

        $security = new SecurityService();
        $buyerToken = $security->createSessionToken([
            'id' => 'usr-1',
            'email' => 'buyer1@example.com',
            'role' => 'BUYER',
            'name' => 'Buyer One',
        ]);

        // Buyer trying to access another buyer's orders is blocked
        $this->withHeaders(['Authorization' => "Bearer {$buyerToken}"])
            ->getJson('/api/orders?email=other@example.com')
            ->assertStatus(403);

        // Buyer accessing own orders is allowed
        $this->withHeaders(['Authorization' => "Bearer {$buyerToken}"])
            ->getJson('/api/orders?email=buyer1@example.com')
            ->assertOk()
            ->assertJsonPath('success', true);
    }

    public function test_checkout_validates_payload_and_computes_totals(): void
    {
        $res = $this->withHeaders([
            'Origin' => 'http://localhost',
            'Host' => 'localhost',
        ])->postJson('/api/checkout', [
            'customer' => [
                'name' => 'Amina Bello',
                'email' => 'amina@example.com',
                'phone' => '+2348012345678',
                'state' => 'Kaduna',
                'lga' => 'Kaduna North',
                'address' => '14 Ahmadu Bello Way',
            ],
            'deliveryType' => 'doorstep',
            'items' => [
                [
                    'id' => 'prod-1',
                    'name' => 'Wireless Headphones',
                    'priceNgn' => 45000,
                    'quantity' => 2,
                ],
            ],
        ]);

        $res->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('totals.subtotalNgn', 90000)
            ->assertJsonPath('totals.deliveryFeeNgn', 2500)
            ->assertJsonPath('totals.totalNgn', 92500);
    }

    public function test_tracking_validation_and_not_found(): void
    {
        $this->getJson('/api/tracking/ab')
            ->assertStatus(400);

        $this->getJson('/api/tracking/MNG-2026-999999')
            ->assertStatus(404)
            ->assertJsonPath('success', false);
    }

    public function test_upload_rejects_disguised_file_and_accepts_valid_png(): void
    {
        $fakePng = UploadedFile::fake()->createWithContent('bad.png', 'PLAIN_TEXT_DISGUISED_AS_PNG_PAYLOAD');
        $this->withHeaders([
            'Origin' => 'http://localhost',
            'Host' => 'localhost',
        ])->post('/api/upload', ['file' => $fakePng])
            ->assertStatus(400)
            ->assertJsonPath('success', false);

        $realPng = UploadedFile::fake()->createWithContent('ok.png', "\x89PNG\r\n\x1a\n" . str_repeat("\x00", 32));
        $this->withHeaders([
            'Origin' => 'http://localhost',
            'Host' => 'localhost',
        ])->post('/api/upload', ['file' => $realPng])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('mimeType', 'image/png');
    }

    public function test_admin_email_and_setup_require_admin_role(): void
    {
        $this->getJson('/api/admin/email')->assertStatus(403);
        $this->getJson('/api/setup')->assertStatus(403);

        $security = new SecurityService();
        $adminToken = $security->createSessionToken([
            'id' => 'adm-1',
            'email' => 'lukajohn70@gmail.com',
            'role' => 'ADMIN',
            'name' => 'Luka John',
        ]);

        $this->withHeaders(['Authorization' => "Bearer {$adminToken}"])
            ->getJson('/api/admin/email')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('service', 'Manga Mailing System');

        $this->withHeaders([
            'Authorization' => "Bearer {$adminToken}",
            'Origin' => 'http://localhost',
            'Host' => 'localhost',
        ])->postJson('/api/admin/email', [
            'action' => 'test-email',
            'recipient' => 'buyer@example.com',
        ])->assertOk()->assertJsonPath('success', true);
    }

    public function test_vendor_registration_buyer_registration_and_orders_persist_in_database(): void
    {
        $headers = [
            'Origin' => 'http://localhost',
            'Host' => 'localhost',
        ];

        // 1. Register a new vendor store with password
        $vendorRes = $this->withHeaders($headers)->postJson('/api/vendor/register', [
            'businessName' => 'Kaduna Audio Hub',
            'ownerName' => 'Ibrahim Aliyu',
            'email' => 'ibrahim@kadunahub.ng',
            'phone' => '+2348031234567',
            'password' => 'StrongPass123!',
            'city' => 'Kaduna',
            'category' => 'Electronics & Audio',
        ]);

        $vendorRes->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('businessName', 'Kaduna Audio Hub');

        // 2. Merchant login succeeds against DB
        $mLogin = $this->withHeaders($headers)->postJson('/api/auth', [
            'action' => 'merchant-login',
            'email' => 'ibrahim@kadunahub.ng',
            'password' => 'StrongPass123!',
        ]);
        $mLogin->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('user.role', 'VENDOR');

        // 3. Duplicate unauthenticated vendor registration for existing email returns 401
        $dupRes = $this->withHeaders($headers)->postJson('/api/vendor/register', [
            'businessName' => 'Another Store',
            'ownerName' => 'Ibrahim Aliyu',
            'email' => 'ibrahim@kadunahub.ng',
            'phone' => '+2348031234567',
            'password' => 'StrongPass123!',
        ]);
        $dupRes->assertStatus(401)->assertJsonPath('success', false);

        // 4. Checkout creates persistent order + shipment, retrievable via tracking & orders
        $checkoutRes = $this->withHeaders($headers)->postJson('/api/checkout', [
            'customer' => [
                'name' => 'Amina Bello',
                'email' => 'amina.db@example.com',
                'phone' => '+2348012345678',
                'state' => 'Kaduna',
                'lga' => 'Kaduna North',
                'address' => '14 Ahmadu Bello Way',
            ],
            'deliveryType' => 'doorstep',
            'items' => [
                [
                    'id' => 'prod-1',
                    'name' => 'Wireless Headphones',
                    'priceNgn' => 45000,
                    'quantity' => 1,
                ],
            ],
        ]);
        $checkoutRes->assertOk()->assertJsonPath('success', true);
        $orderNumber = $checkoutRes->json('orderNumber');

        $this->getJson("/api/tracking/{$orderNumber}")
            ->assertOk()
            ->assertJsonPath('data.orderNumber', $orderNumber);

        // 5. Setup diagnostics reports active DB engine & table counts
        $security = new SecurityService();
        $adminToken = $security->createSessionToken([
            'id' => 'adm-1',
            'email' => 'lukajohn70@gmail.com',
            'role' => 'ADMIN',
            'name' => 'Luka John',
        ]);
        $setupRes = $this->withHeaders(['Authorization' => "Bearer {$adminToken}"])
            ->getJson('/api/setup');
        $setupRes->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('connected', true);
        $this->assertSame(1, $setupRes->json('tableCounts')['vendor.vendors'] ?? null);
    }

    public function test_product_creation_requires_merchant_or_admin_and_persists(): void
    {
        $headers = [
            'Origin' => 'http://localhost',
            'Host' => 'localhost',
        ];

        $this->withHeaders($headers)->postJson('/api/products', [
            'title' => 'Unauthenticated Item',
            'priceNgn' => 10000,
        ])->assertStatus(401);

        $security = new SecurityService();
        $buyerToken = $security->createSessionToken([
            'id' => 'buyer-9',
            'email' => 'buyer9@example.com',
            'role' => 'BUYER',
            'name' => 'Buyer Nine',
        ]);

        $this->withHeaders(array_merge($headers, [
            'Authorization' => "Bearer {$buyerToken}",
        ]))->postJson('/api/products', [
            'title' => 'Forbidden Buyer Item',
            'priceNgn' => 10000,
        ])->assertStatus(403);

        $regRes = $this->withHeaders($headers)->postJson('/api/vendor/register', [
            'businessName' => 'Kaduna Audio Hub',
            'ownerName' => 'Ibrahim Aliyu',
            'email' => 'ibrahim.catalog@kadunahub.ng',
            'phone' => '+2348031234567',
            'password' => 'StrongPass123!',
        ]);
        $regRes->assertOk();

        $mLogin = $this->withHeaders($headers)->postJson('/api/auth', [
            'action' => 'merchant-login',
            'email' => 'ibrahim.catalog@kadunahub.ng',
            'password' => 'StrongPass123!',
        ]);
        $mLogin->assertOk();
        $merchantToken = $mLogin->json('token');

        // Strict single-portal sign-in isolation: merchant cannot sign in via buyer login, admin cannot use merchant/buyer login
        $this->withHeaders($headers)->postJson('/api/auth', [
            'action' => 'login',
            'email' => 'ibrahim.catalog@kadunahub.ng',
            'password' => 'StrongPass123!',
        ])->assertStatus(403)->assertJsonPath('roleMismatch', true);

        $this->withHeaders($headers)->postJson('/api/auth', [
            'action' => 'merchant-login',
            'email' => 'lukajohn70@gmail.com',
            'password' => '12',
        ])->assertStatus(403)->assertJsonPath('roleMismatch', true);

        $createRes = $this->withHeaders(array_merge($headers, [
            'Authorization' => "Bearer {$merchantToken}",
        ]))->postJson('/api/products', [
            'title' => 'Kaduna Studio Wireless Headset',
            'brand' => 'Kaduna Sound',
            'category' => 'electronics',
            'priceNgn' => 45000,
            'oldPriceNgn' => 55000,
            'stockLeft' => 12,
            'description' => 'Active noise cancelling studio headset.',
        ]);
        $createRes->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('product.title', 'Kaduna Studio Wireless Headset')
            ->assertJsonPath('product.storeName', 'Kaduna Audio Hub');

        $productId = $createRes->json('product.id');
        $this->getJson('/api/products')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('items.0.id', $productId);

        $this->getJson("/api/products/{$productId}")
            ->assertOk()
            ->assertJsonPath('product.stockLeft', 12);

        // Seller Central dashboard, profile/bank update, inline stock update, and product deletion
        $this->withHeaders(['Authorization' => "Bearer {$merchantToken}"])
            ->getJson('/api/vendor/dashboard')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('kpis.activeProductsCount', 1);

        $this->withHeaders(array_merge($headers, [
            'Authorization' => "Bearer {$merchantToken}",
        ]))->postJson('/api/vendor/profile', [
            'businessName' => 'Kaduna Audio Hub',
            'ownerName' => 'Ibrahim Aliyu',
            'bankName' => 'Guaranty Trust Bank (GTBank)',
            'accountNumber' => '0123456789',
            'accountName' => 'Kaduna Audio Hub Ltd',
        ])->assertOk()->assertJsonPath('success', true);

        $this->withHeaders(array_merge($headers, [
            'Authorization' => "Bearer {$merchantToken}",
        ]))->patchJson("/api/products/{$productId}", [
            'stockLeft' => 7,
        ])->assertOk()->assertJsonPath('success', true);

        $this->getJson("/api/products/{$productId}")
            ->assertOk()
            ->assertJsonPath('product.stockLeft', 7);

        $this->withHeaders(array_merge($headers, [
            'Authorization' => "Bearer {$merchantToken}",
        ]))->deleteJson("/api/products/{$productId}")
            ->assertOk()
            ->assertJsonPath('success', true);
    }
}
