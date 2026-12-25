<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\Shop;
use App\Models\ShopMembership;
use App\Models\User;
use App\Models\VistaConnection;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class InternalWarehouseBridgeTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/v1/internal-warehouse';
    private const SECRET = 'vos_aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const PASS = 'TestingPassword123!';
    private User $owner;
    private Shop $shop;
    private int $connectionId;

    protected function setUp(): void
    {
        parent::setUp();
        config(['vista.enabled' => true, 'vista.base_url' => 'http://127.0.0.1:8200', 'vista.client_secret' => str_repeat('s', 48)]);
        Http::preventStrayRequests();

        $this->owner = User::factory()->create(['password' => self::PASS]);
        $this->shop = Shop::factory()->active()->create();
        $m = ShopMembership::create(['shop_id' => $this->shop->id, 'user_id' => $this->owner->id, 'role_id' => Role::where('name', 'owner')->value('id')]);
        app(TenantContext::class)->set($m);
        try {
            $this->connectionId = VistaConnection::create([
                'provider' => config('vista.base_url'), 'subject' => '41', 'store_id' => '12', 'store_name' => 'Test Vista Shop',
                'user_id' => $this->owner->id, 'access_token' => self::SECRET, 'access_mode' => 'vista360', 'expires_at' => now()->addDay(), 'status' => 'connected',
            ])->id;
        } finally {
            app(TenantContext::class)->clear();
        }
        $this->login($this->owner);
    }

    private function login(User $user): void
    {
        Auth::forgetGuards();
        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => self::PASS])->assertOk();
        Auth::forgetGuards();
    }

    private function operator(array $permissions): User
    {
        $user = User::factory()->create(['password' => self::PASS]);
        $role = Role::create(['name' => 'operator_test_irw_'.Str::random(8)]);
        ShopMembership::create(['shop_id' => $this->shop->id, 'user_id' => $user->id, 'role_id' => $role->id, 'permission_overrides' => array_fill_keys($permissions, true)]);
        $this->login($user);
        return $user;
    }

    private function sourceAccess(array $overrides = []): array
    {
        return ['data' => array_merge(['eligible' => true, 'seller_id' => '41', 'store_id' => '12', 'currency' => 'EUR'], $overrides)];
    }

    private function sourceOrder(array $overrides = []): array
    {
        return array_merge([
            'id' => 72, 'seller_id' => 41, 'store_id' => 12, 'order_number' => 'WH-TEST', 'status' => 'delivered', 'payment_status' => 'paid',
            'currency' => 'EUR', 'subtotal' => '48.00', 'shipping_fee' => '3.00', 'total' => '51.00',
            'items' => [['id' => 81, 'warehouse_product_id' => 7, 'quantity' => 2, 'product_name' => 'Frame', 'sku' => 'WH-TEST', 'unit_price' => '24.00']],
        ], $overrides);
    }

    public function test_owner_has_explicit_permissions_and_only_server_side_grant_reaches_source(): void
    {
        Http::fake(function (Request $r) {
            $this->assertSame(['Bearer '.self::SECRET], $r->header('Authorization'));
            $path = parse_url($r->url(), PHP_URL_PATH);
            return match ($path) {
                '/api/optical/warehouse/access' => Http::response($this->sourceAccess()),
                '/api/optical/warehouse/products' => Http::response(['data' => ['products' => ['data' => [['id' => 7, 'price' => '24.00']], 'total' => 1], 'categories' => [], 'cart_count' => 0]]),
                '/api/optical/warehouse/products/7' => Http::response(['data' => ['id' => 7, 'price' => '24.00']]),
                '/api/optical/warehouse/cart', '/api/optical/warehouse/cart/items', '/api/optical/warehouse/cart/items/9' => Http::response(['data' => ['items' => [], 'total' => '0.00', 'currency' => 'EUR']]),
                '/api/optical/warehouse/quote' => Http::response(['data' => ['quote_fingerprint' => str_repeat('a', 64), 'wallet_available' => '100.00']]),
                '/api/optical/warehouse/orders' => Http::response(['data' => ['data' => [$this->sourceOrder()], 'total' => 1]]),
                '/api/optical/warehouse/orders/72' => Http::response(['data' => $this->sourceOrder()]),
                default => Http::response([], 404),
            };
        });

        $this->getJson(self::BASE.'/access')->assertOk()->assertJsonPath('data.eligible', true)->assertJsonPath('data.can_purchase', true)->assertJsonPath('data.can_receive', true)->assertDontSee(self::SECRET)->assertHeader('Cache-Control', 'no-store, private');
        $this->getJson(self::BASE.'/products?search=Frame&per_page=12')->assertOk()->assertJsonPath('data.products.data.0.price', '24.00');
        $this->getJson(self::BASE.'/products/7')->assertOk()->assertJsonPath('data.id', 7);
        $this->getJson(self::BASE.'/cart')->assertOk();
        $this->postJson(self::BASE.'/cart/items', ['warehouse_product_id' => 7, 'quantity' => 2])->assertOk();
        $this->putJson(self::BASE.'/cart/items/9', ['quantity' => 1])->assertOk();
        $this->deleteJson(self::BASE.'/cart/items/9')->assertOk();
        $this->getJson(self::BASE.'/quote')->assertOk()->assertJsonPath('data.wallet_available', '100.00');
        $this->getJson(self::BASE.'/orders')->assertOk()->assertJsonPath('data.data.0.received_quantity', 0)->assertJsonPath('data.data.0.outstanding_quantity', 2);
        $this->getJson(self::BASE.'/orders/72')->assertOk()->assertJsonPath('data.outstanding_quantity', 2);
        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && str_ends_with($r->url(), 'cart/items/9') && $r['quantity'] === 1);
        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), 'cart/items/9'));
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseCount('purchase_orders', 0);
    }

    public function test_noneligible_and_ordinary_grants_are_never_accepted_even_with_owner_permission(): void
    {
        Http::fake(['*/warehouse/*' => Http::response(['code' => 'internal_warehouse_subscription_required'], 403)]);
        $this->getJson(self::BASE.'/access')->assertOk()->assertJsonPath('data.eligible', false)->assertJsonPath('data.reason', 'subscription_required');
        $this->getJson(self::BASE.'/products')->assertForbidden()->assertJsonPath('code', 'internal_warehouse_subscription_required');
        DB::table('vista_connections')->where('id', $this->connectionId)->update(['access_mode' => 'integration']);
        $this->getJson(self::BASE.'/access')->assertOk()->assertJsonPath('data.eligible', false);
        $this->getJson(self::BASE.'/products')->assertForbidden();
        Http::assertSentCount(2);
        DB::table('vista_connections')->where('id', $this->connectionId)->update(['access_mode' => 'vista360', 'expires_at' => now()->subMinute()]);
        $this->getJson(self::BASE.'/access')->assertOk()->assertJsonPath('data.reason', 'reconnect_required');
        $this->getJson(self::BASE.'/orders/72')->assertForbidden();
        Http::assertSentCount(2);
    }

    public function test_delegation_requires_explicit_permission_and_financial_cost_no_platform_mirror(): void
    {
        $this->operator(['internal_warehouse.read', 'internal_warehouse.purchase']);
        Http::fake(['*/warehouse/*' => Http::response($this->sourceAccess())]);
        $this->getJson(self::BASE.'/access')->assertOk()->assertJsonPath('data.reason', 'permission_required');
        $this->getJson(self::BASE.'/products')->assertForbidden();
        $this->getJson(self::BASE.'/cart')->assertForbidden();
        Http::assertNothingSent();

        $this->operator(['internal_warehouse.read', 'financial.cost', 'internal_warehouse.receive', 'products.read', 'stock.read', 'stock.write', 'suppliers.read', 'procurement.read', 'procurement.write', 'procurement.receive']);
        $this->getJson(self::BASE.'/access')->assertOk()->assertJsonPath('data.eligible', true)->assertJsonPath('data.can_purchase', false)->assertJsonPath('data.can_receive', true);
        $this->getJson(self::BASE.'/cart')->assertForbidden();
        $this->postJson(self::BASE.'/checkout', ['idempotency_key' => (string) Str::uuid(), 'quote_fingerprint' => str_repeat('b', 64)])->assertForbidden();
        $this->assertDatabaseCount('internal_warehouse_checkouts', 0);
        $this->getJson('/api/v1/admin/shops/'.$this->shop->id.'/workspace/internal-warehouse/access')->assertNotFound();
    }

    public function test_rejects_wrong_tenant_and_bad_provider_order_identity(): void
    {
        Http::fake(['*/warehouse/orders/72' => Http::response(['data' => $this->sourceOrder(['store_id' => 99])])]);
        $this->getJson(self::BASE.'/orders/72')->assertStatus(503)->assertJsonPath('code', 'warehouse_invalid_response')->assertDontSee('WH-TEST');
        $this->getJson(self::BASE.'/orders/72?shop_id=999')->assertForbidden();
        $foreign = User::factory()->create(['password' => self::PASS]);
        $otherShop = Shop::factory()->active()->create();
        ShopMembership::create(['shop_id' => $otherShop->id, 'user_id' => $foreign->id, 'role_id' => Role::where('name', 'owner')->value('id')]);
        $this->login($foreign);
        $this->getJson(self::BASE.'/access')->assertOk()->assertJsonPath('data.eligible', false);
        $this->getJson(self::BASE.'/orders/72')->assertForbidden();
        Http::assertSentCount(1);
    }

    public function test_checkout_unknown_response_reconciles_same_key_and_never_posts_twice(): void
    {
        $key = strtolower((string) Str::uuid());
        $quote = str_repeat('b', 64);
        $posted = 0;
        $remoteKey = null;
        Http::fake(function (Request $r) use (&$posted, &$remoteKey, $quote) {
            $path = parse_url($r->url(), PHP_URL_PATH);
            if (str_ends_with($path, '/access')) {
                return Http::response($this->sourceAccess());
            }
            if ($r->method() === 'POST' && str_ends_with($path, '/checkout')) {
                ++$posted;
                $remoteKey = $r['idempotency_key'];
                $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $remoteKey);
                $this->assertSame($quote, $r['quote_fingerprint']);
                $this->assertCount(2, $r->data());
                // Provider committed, then response was lost upstream.
                return Http::response([], 503);
            }
            if ($r->method() === 'GET' && str_contains($path, '/checkout/')) {
                $this->assertSame($remoteKey, basename($path));
                return Http::response(['data' => ['state' => 'committed', 'order' => $this->sourceOrder()]]);
            }
            return Http::response([], 404);
        });
        $payload = ['idempotency_key' => $key, 'quote_fingerprint' => $quote];
        $this->postJson(self::BASE.'/checkout', $payload + ['shipping_address' => ['name' => 'Injected']])->assertUnprocessable();
        $this->assertDatabaseCount('internal_warehouse_checkouts', 0);
        $this->postJson(self::BASE.'/checkout', $payload)->assertStatus(503);
        $this->assertSame(1, $posted);
        $this->assertDatabaseHas('internal_warehouse_checkouts', ['client_key' => $key, 'quote_fingerprint' => $quote, 'state' => 'pending']);
        $this->getJson(self::BASE.'/access')->assertOk()->assertJsonPath('data.pending_checkout_key', $key)->assertJsonPath('data.pending_can_retry', true);
        $this->postJson(self::BASE.'/checkout', ['idempotency_key' => (string) Str::uuid(), 'quote_fingerprint' => $quote])->assertConflict()->assertJsonPath('code', 'warehouse_checkout_pending');
        $this->postJson(self::BASE.'/cart/items', ['warehouse_product_id' => 7, 'quantity' => 1])->assertConflict();
        $this->getJson(self::BASE.'/checkout/'.$key)->assertOk()->assertJsonPath('data.state', 'committed')->assertJsonPath('data.order.id', 72);
        $this->postJson(self::BASE.'/checkout', $payload)->assertOk()->assertJsonPath('data.id', 72);
        $this->postJson(self::BASE.'/checkout', ['idempotency_key' => $key, 'quote_fingerprint' => str_repeat('c', 64)])->assertConflict()->assertJsonPath('code', 'warehouse_checkout_key_conflict');
        $this->assertSame(1, $posted);
        $this->assertDatabaseCount('internal_warehouse_checkouts', 1);
        $this->assertDatabaseHas('internal_warehouse_checkouts', ['client_key' => $key, 'state' => 'committed', 'remote_order_id' => 72]);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseCount('purchase_orders', 0);
        $this->assertDatabaseHas('audit_events', ['action' => 'internal_warehouse.checkout_committed', 'actor_id' => $this->owner->id]);
    }

    public function test_only_original_operator_can_retry_unknown_intent_and_quote_rejection_releases_it(): void
    {
        $key = strtolower((string) Str::uuid());
        $quote = str_repeat('d', 64);
        $count = 0;
        Http::fake(function (Request $r) use (&$count) {
            $path = parse_url($r->url(), PHP_URL_PATH);
            if (str_ends_with($path, '/access')) {
                return Http::response($this->sourceAccess());
            }
            if ($r->method() === 'POST' && str_ends_with($path, '/checkout')) {
                ++$count;
                return $count === 1 ? Http::response([], 503) : Http::response(['code' => 'warehouse_quote_changed'], 409);
            }
            if (str_contains($path, '/checkout/')) {
                return Http::response(['data' => ['state' => 'not_found', 'order' => null]]);
            }
            return Http::response([], 404);
        });
        $payload = ['idempotency_key' => $key, 'quote_fingerprint' => $quote];
        $this->postJson(self::BASE.'/checkout', $payload)->assertStatus(503);
        $this->getJson(self::BASE.'/checkout/'.$key)->assertOk()->assertJsonPath('data.state', 'pending')->assertJsonPath('data.can_retry', true);
        $this->operator(['internal_warehouse.read', 'internal_warehouse.purchase', 'financial.cost']);
        $this->getJson(self::BASE.'/access')->assertOk()->assertJsonPath('data.pending_can_retry', false);
        $this->postJson(self::BASE.'/checkout', $payload)->assertConflict()->assertJsonPath('code', 'warehouse_checkout_pending');
        $this->assertSame(1, $count);
        $this->login($this->owner);
        $this->postJson(self::BASE.'/checkout', $payload)->assertConflict()->assertJsonPath('code', 'warehouse_quote_changed');
        $this->getJson(self::BASE.'/checkout/'.$key)->assertOk()->assertJsonPath('data.state', 'failed')->assertJsonPath('data.can_retry', false);
        $this->getJson(self::BASE.'/access')->assertOk()->assertJsonPath('data.pending_checkout_key', null);
        $this->assertSame(2, $count);
    }

    public function test_provider_key_collision_is_definitively_failed_and_a_new_key_can_purchase(): void
    {
        $key = strtolower((string) Str::uuid());
        $newKey = strtolower((string) Str::uuid());
        $quote = str_repeat('e', 64);
        $posts = [];
        Http::fake(function (Request $r) use (&$posts) {
            $path = parse_url($r->url(), PHP_URL_PATH);
            if (str_ends_with($path, '/access')) {
                return Http::response($this->sourceAccess());
            }
            if ($r->method() === 'POST' && str_ends_with($path, '/checkout')) {
                $posts[] = $r['idempotency_key'];
                return count($posts) === 1
                    ? Http::response(['code' => 'warehouse_key_conflict', 'message' => 'Provider details not for CRM.'], 409)
                    : Http::response(['data' => $this->sourceOrder()], 201);
            }
            if (str_contains($path, '/checkout/')) {
                return Http::response(['data' => ['state' => 'not_found', 'order' => null]]);
            }
            return Http::response([], 404);
        });

        $this->postJson(self::BASE.'/checkout', ['idempotency_key' => $key, 'quote_fingerprint' => $quote])
            ->assertConflict()->assertJsonPath('code', 'warehouse_checkout_key_conflict')->assertDontSee('Provider details not for CRM.');
        $this->assertDatabaseHas('internal_warehouse_checkouts', [
            'client_key' => $key, 'state' => 'failed', 'error_code' => 'warehouse_checkout_key_conflict', 'remote_order_id' => null,
        ]);
        $this->getJson(self::BASE.'/checkout/'.$key)->assertOk()->assertJsonPath('data.state', 'failed')->assertJsonPath('data.can_retry', false);
        $this->getJson(self::BASE.'/access')->assertOk()->assertJsonPath('data.pending_checkout_key', null);
        $this->postJson(self::BASE.'/checkout', ['idempotency_key' => $newKey, 'quote_fingerprint' => $quote])->assertOk()->assertJsonPath('data.id', 72);
        $this->assertCount(2, $posts);
        $this->assertNotSame($posts[0], $posts[1]);
        $this->assertDatabaseHas('internal_warehouse_checkouts', ['client_key' => $newKey, 'state' => 'committed', 'remote_order_id' => 72]);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_provider_404_validation_and_unavailable_errors_are_safe(): void
    {
        Http::fake([
            '*/warehouse/products/7' => Http::response(['message' => 'Foreign product ID 987654'], 404),
            '*/warehouse/cart/items' => Http::response(['errors' => ['quantity' => ['Hidden product name SECRET']]], 422),
            '*/warehouse/products' => Http::response(['message' => 'Database exception SECRET', 'data' => ['access_token' => 'SECRET']], 500),
            '*/warehouse/access' => Http::response(['message' => 'Database exception SECRET'], 503),
        ]);
        $this->getJson(self::BASE.'/products/7')->assertNotFound()->assertJsonPath('code', 'warehouse_not_found')->assertDontSee('987654');
        $this->postJson(self::BASE.'/cart/items', ['warehouse_product_id' => 7, 'quantity' => 9])
            ->assertUnprocessable()->assertJsonPath('code', 'warehouse_stock_unavailable')->assertDontSee('SECRET');
        $this->getJson(self::BASE.'/products')->assertStatus(503)->assertJsonPath('code', 'warehouse_provider_unavailable')->assertDontSee('SECRET');
        $this->getJson(self::BASE.'/access')->assertOk()->assertJsonPath('data.eligible', false)->assertJsonPath('data.reason', 'provider_unavailable')->assertDontSee('SECRET');
    }

}
