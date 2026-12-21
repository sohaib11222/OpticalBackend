<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\Shop;
use App\Models\ShopMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class WarehouseStockTest extends TestCase
{
    use RefreshDatabase;

    private function login(string $email, string $role = 'owner', ?int $shopId = null): ShopMembership
    {
        Auth::forgetGuards();
        $user = User::factory()->create(['email' => $email, 'password' => 'TestingPassword123!']);
        if (! $shopId) {
            $shop = new Shop(['name' => $email, 'timezone' => 'Europe/Rome']);
            $shop->status = 'active';
            $shop->currency = 'EUR';
            $shop->save();
            $shopId = $shop->id;
        }
        $membership = ShopMembership::create(['shop_id' => $shopId, 'user_id' => $user->id, 'role_id' => Role::where('name', $role)->value('id')]);
        $this->postJson('/api/v1/auth/login', ['email' => $email, 'password' => 'TestingPassword123!'])->assertOk();
        Auth::forgetGuards();

        return $membership;
    }

    private function product(): array
    {
        $category = $this->postJson('/api/v1/product-categories', ['name' => 'Stock tests', 'status' => 'active'])->assertCreated()->json('data.id');

        return $this->postJson('/api/v1/products', ['category_id' => $category, 'name' => 'Frame Stock Tester', 'sku' => 'STK-007',
            'brand' => 'Test', 'model' => 'Model 7', 'color' => 'Blue', 'price' => '10.00', 'cost' => '2.00',
            'initial_quantity' => 5, 'low_stock_threshold' => 1, 'max_stock_threshold' => 10, 'creation_key' => (string) Str::uuid()])
            ->assertCreated()->json('data');
    }

    public function test_warehouse_shows_incoming_before_location_has_balance_and_after_partial_receipt(): void
    {
        $m = $this->login('warehouse@example.test');
        $product = $this->product();
        $supplier = $this->postJson('/api/v1/suppliers', ['code' => 'TEST', 'name' => 'Test supplier', 'kind' => 'supplier', 'active' => true])->assertCreated()->json('data');
        $dest = $this->postJson('/api/v1/stock-locations', ['code' => 'SIDE', 'name' => 'Side location', 'location_type' => 'warehouse', 'is_default' => false, 'active' => true])->assertCreated()->json('data.id');
        $po = $this->postJson('/api/v1/purchase-orders', ['supplier_id' => $supplier['id'], 'location_id' => $dest, 'creation_key' => (string) Str::uuid(),
            'items' => [['product_id' => $product['id'], 'quantity' => 8, 'unit_cost' => '2.00']]])->assertCreated()->json('data');
        $url = '/api/v1/warehouse/balances?location_id='.$dest.'&category_id='.$product['category_id'].'&search=STK-007';
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'data');
        $po = $this->postJson('/api/v1/purchase-orders/'.$po['id'].'/transition', ['action' => 'order', 'version' => $po['version']])->assertOk()->json('data');
        $this->getJson($url)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.incoming', 8)
            ->assertJsonPath('data.0.version', 0)->assertJsonPath('data.0.available', 0)->assertJsonPath('data.0.product.max_stock_threshold', 10)
            ->assertJsonMissingPath('data.0.product.cost_minor');
        $this->assertDatabaseMissing('stock_balances', ['shop_id' => $m->shop_id, 'location_id' => $dest, 'product_id' => $product['id']]);
        $this->postJson('/api/v1/purchase-orders/'.$po['id'].'/receive', ['version' => $po['version'], 'creation_key' => (string) Str::uuid(),
            'items' => [['id' => $po['items'][0]['id'], 'quantity' => 3]]])->assertOk();
        $response = $this->getJson($url)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.incoming', 5)->assertJsonPath('data.0.available', 3);
        $this->assertNotNull($response->json('data.0.last_purchase_at'));
        $this->getJson('/api/v1/warehouse/stock-filters')->assertOk()->assertJsonFragment(['id' => $dest, 'name' => 'Side location', 'active' => true]);
    }
    public function test_store_ledger_outgoing_deduplicates_and_keeps_actor_snapshot(): void
    {
        $m = $this->login('warehouse-operator@example.test');
        $m->update(['operator_first_name' => 'Original', 'operator_last_name' => 'Operator']);
        $product = $this->product();
        $url = '/api/v1/products/'.$product['id'].'/movements';
        $record = ['kind' => 'adjustment', 'quantity' => -2, 'reason' => 'Damaged stock', 'location_id' => $product['balance']['location_id'], 'version' => $product['balance']['version'], 'creation_key' => (string) Str::uuid()];
        $moveId = $this->postJson($url, $record)->assertCreated()->assertJsonPath('data.on_hand_after', 3)->json('data.id');
        $this->postJson($url, $record)->assertCreated()->assertJsonPath('data.id', $moveId);
        $m->update(['operator_first_name' => 'Changed']);
        $this->getJson('/api/v1/warehouse/movements?outgoing=1&operator=Original')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.actor_name', 'Original Operator')->assertJsonPath('data.0.quantity_delta', -2)
            ->assertJsonPath('data.0.reason', 'Damaged stock')->assertJsonPath('data.0.product.sku', 'STK-007')
            ->assertJsonMissingPath('data.0.request_key');
        $this->getJson('/api/v1/warehouse/movements?operator=Changed')->assertOk()->assertJsonCount(0, 'data');
        $this->login('warehouse-other@example.test');
        $this->getJson('/api/v1/warehouse/movements')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/warehouse/balances')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_date_range_counts_stock_backed_sales_net_of_units_put_back_in_stock(): void
    {
        $m = $this->login('warehouse-dates@example.test');
        $product = $this->product();
        $template = ['shop_id' => $m->shop_id, 'product_id' => $product['id'], 'location_id' => $product['balance']['location_id'],
            'reserved_delta' => 0, 'on_hand_after' => 3, 'reserved_after' => 0, 'request_hash' => str_repeat('0', 64), 'reason' => 'Timestamp fixture', 'actor_id' => $m->user_id];
        DB::table('stock_movements')->insert([
            $template + ['kind' => 'fulfilment', 'quantity_delta' => -4, 'request_key' => 'date:inside', 'created_at' => '2026-03-28 23:15:00'],
            $template + ['kind' => 'sale_reversal', 'quantity_delta' => 1, 'request_key' => 'date:return', 'created_at' => '2026-03-29 20:30:00'],
            $template + ['kind' => 'fulfilment', 'quantity_delta' => -2, 'request_key' => 'date:outside', 'created_at' => '2026-03-29 22:01:00'],
        ]);
        $this->getJson('/api/v1/warehouse/balances?from=2026-03-29&to=2026-03-29')->assertOk()->assertJsonPath('data.0.net_sold', 3)
            ->assertJsonPath('data.0.last_sale_at', '2026-03-29T22:01:00.000000Z');
        $this->getJson('/api/v1/warehouse/movements?from=2026-03-29&to=2026-03-29')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/warehouse/balances?from=2026-03-29')->assertUnprocessable();
    }
}
