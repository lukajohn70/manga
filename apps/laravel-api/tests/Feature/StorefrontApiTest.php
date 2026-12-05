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
        $fakePng = UploadedFile::fake()->createWithContent('bad.png', '<?php echo 1; ?>');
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
}
