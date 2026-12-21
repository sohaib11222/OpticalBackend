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

class OperatorFinancialAccessTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Shop $shop;

    private int $category;

    private int $product;

    private int $supplier;

    private int $location;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create(['password' => 'TestingPassword123!']);
        $this->shop = new Shop(['name' => 'Test operator finance', 'timezone' => 'Europe/Rome']);
        $this->shop->status = 'active';
        $this->shop->currency = 'EUR';
        $this->shop->save();

        ShopMembership::create(['shop_id' => $this->shop->id, 'user_id' => $this->owner->id, 'role_id' => Role::where('name', 'owner')->value('id')]);
        $this->login($this->owner);
        $this->category = $this->postJson('/api/v1/product-categories', ['name' => 'Frames', 'status' => 'active'])->assertCreated()->json('data.id');
        $this->product = $this->postJson('/api/v1/products', $this->productFields() + ['cost' => '50.00', 'initial_quantity' => 10, 'creation_key' => (string) Str::uuid()])->assertCreated()->assertJsonPath('data.cost_minor', 5000)->json('data.id');
        $this->supplier = $this->postJson('/api/v1/suppliers', ['code' => 'ROSE', 'name' => 'Rose Supplier', 'kind' => 'supplier', 'payment_terms' => '30 days', 'active' => true])->assertCreated()->json('data.id');
        $this->location = $this->getJson('/api/v1/stock-locations')->assertOk()->json('data.0.id');
        DB::table('products')->where('id', $this->product)->update(['status' => 'active', 'average_cost_minor' => 5500]);
    }

    private function productFields(): array
    {
        return ['name' => 'Blue Test Frame', 'sku' => 'PERMISSIONS-FRAME', 'brand' => 'Sample', 'model' => 'Frame', 'color' => 'Blue', 'description' => 'Test frame', 'category_id' => $this->category, 'price' => '120.00', 'low_stock_threshold' => 2];
    }

    private function login(User $user): void
    {
        Auth::forgetGuards();
        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'TestingPassword123!'])->assertOk();
        Auth::forgetGuards();
    }

    private function operator(array $permissions): void
    {
        $operator = User::factory()->create(['password' => 'TestingPassword123!']);
        $role = Role::create(['name' => 'operator_test_financial_'.Str::random(6)]);
        ShopMembership::create(['shop_id' => $this->shop->id, 'user_id' => $operator->id, 'role_id' => $role->id, 'permission_overrides' => array_fill_keys($permissions, true)]);
        $this->login($operator);
    }

    private function purchaseFields(): array
    {
        return ['supplier_id' => $this->supplier, 'location_id' => $this->location, 'creation_key' => (string) Str::uuid(),
            'items' => [['product_id' => $this->product, 'quantity' => 10, 'unit_cost' => '52.00']]];
    }

    public function test_restricted_operator_does_not_see_costs_in_lists_relations_or_mutation_responses(): void
    {
        $supplier = '/api/v1/suppliers/'.$this->supplier.'/price-list';
        $this->postJson($supplier, ['product_id' => $this->product, 'cost' => '52.00', 'active' => true])->assertCreated();
        $po = $this->postJson('/api/v1/purchase-orders', $this->purchaseFields())->assertCreated()->assertJsonPath('data.items.0.unit_cost_minor', 5200)->json('data');
        $poUrl = '/api/v1/purchase-orders/'.$po['id'];
        $po = $this->postJson($poUrl.'/transition', ['action' => 'order', 'version' => $po['version']])->assertOk()->json('data');

        $this->operator(['products.read', 'products.write', 'products.edit', 'suppliers.read', 'stock.read', 'stock.write', 'procurement.read', 'procurement.write', 'procurement.edit', 'procurement.receive']);
        $this->getJson('/api/v1/products')->assertOk()->assertJsonPath('data.0.price_minor', 12000)->assertJsonMissingPath('data.0.cost_minor')->assertJsonMissingPath('data.0.average_cost_minor');
        $this->getJson('/api/v1/products/'.$this->product)->assertOk()->assertJsonMissingPath('data.cost_minor');
        $this->getJson('/api/v1/inventory')->assertOk()->assertJsonMissingPath('data.0.product.cost_minor')->assertJsonMissingPath('data.0.product.average_cost_minor');
        $this->getJson('/api/v1/suppliers')->assertOk()->assertJsonMissingPath('data.0.payment_terms');
        $this->getJson($supplier)->assertForbidden();
        $this->postJson('/api/v1/purchase-orders', $this->purchaseFields())->assertForbidden();
        $this->getJson($poUrl)->assertOk()->assertJsonMissingPath('data.invoice_status')->assertJsonMissingPath('data.items.0.unit_cost_minor')->assertJsonMissingPath('data.items.0.product.cost_minor');
        $this->postJson($poUrl.'/transition', ['action' => 'verify_invoice', 'version' => $po['version'], 'invoice_number' => 'TEST-1'])->assertForbidden();
        $this->postJson($poUrl.'/receive', ['version' => $po['version'], 'creation_key' => (string) Str::uuid(), 'items' => [['id' => $po['items'][0]['id'], 'quantity' => 2, 'lot_number' => 'TEST-LOT']]])
            ->assertOk()->assertJsonPath('data.items.0.received_quantity', 2)->assertJsonMissingPath('data.items.0.unit_cost_minor');
        $this->patchJson('/api/v1/products/'.$this->product, $this->productFields() + ['version' => 1, 'cost' => '0'])->assertForbidden();
        $version = $this->getJson('/api/v1/products/'.$this->product)->assertOk()->json('data.version');
        $this->patchJson('/api/v1/products/'.$this->product, $this->productFields() + ['version' => $version])->assertOk()->assertJsonMissingPath('data.cost_minor');
        $this->assertDatabaseHas('products', ['id' => $this->product, 'cost_minor' => 5200]);
    }

    public function test_sales_amounts_are_available_without_turnover_and_financial_outputs_require_dataset_permissions(): void
    {
        $customer = $this->postJson('/api/v1/customers', ['first_name' => 'Test', 'last_name' => 'Customer', 'creation_key' => (string) Str::uuid()])->assertCreated()->json('data.id');
        $o = $this->postJson('/api/v1/orders', ['customer_id' => $customer, 'items' => [['product_id' => $this->product, 'quantity' => 1]], 'creation_key' => (string) Str::uuid()])->assertCreated()->json('data');
        $path = '/api/v1/orders/'.$o['id'];
        $o = $this->postJson($path.'/confirm', ['version' => $o['version'], 'creation_key' => (string) Str::uuid()])->assertOk()->json('data');
        $this->postJson($path.'/fulfil', ['version' => $o['version'], 'creation_key' => (string) Str::uuid()])->assertOk();
        $day = now('Europe/Rome')->toDateString();
        $query = "?from=$day&to=$day";
        $base = ['reports.read', 'reports.export', 'reports.advanced', 'orders.read', 'orders.print', 'orders.export', 'accounting.read', 'accounting.export'];
        $this->operator($base);

        $this->getJson($path)->assertOk()->assertJsonPath('data.total_minor', 12000)->assertJsonPath('data.items.0.unit_price_minor', 12000)->assertJsonMissingPath('data.items.0.unit_cost_minor');
        $this->getJson('/api/v1/dashboard'.$query)->assertOk()->assertJsonPath('summary', [])->assertJsonPath('daily', [])
            ->assertJsonPath('recent_orders.0.total_minor', 12000)->assertJsonMissingPath('counts.active_customers');
        $this->getJson('/api/v1/reports/sales'.$query)->assertForbidden();
        $this->getJson('/api/v1/reports/sales/export'.$query)->assertForbidden();
        $this->getJson('/api/v1/administration/cash-movements')->assertForbidden();
        $this->getJson('/api/v1/administration/accountant-export'.$query)->assertForbidden();
        $this->getJson('/api/v1/reports/analytics'.$query)->assertOk()->assertJsonPath('products.0.units', 1)
            ->assertJsonPath('summary', [])->assertJsonPath('staff', [])->assertJsonMissingPath('products.0.revenue_minor');
        $ordersCsv = $this->get('/api/v1/record-output/orders?purpose=export')->assertOk()->getContent();
        $this->assertStringNotContainsString('total_minor', $ordersCsv);
        $print = $this->getJson('/api/v1/record-output/orders?purpose=print&record_id='.$o['id'])->assertOk()->json();
        $this->assertContains('EUR 120.00', $print['rows'][0]);

        $this->operator([...$base, 'financial.turnover', 'financial.margin']);
        $this->getJson('/api/v1/reports/sales'.$query)->assertOk()->assertJsonPath('summary.0.net_minor', 12000);
        $this->getJson('/api/v1/reports/analytics'.$query)->assertOk()->assertJsonPath('products.0.revenue_minor', 12000)
            ->assertJsonMissingPath('products.0.cost_minor')->assertJsonMissingPath('products.0.profit_margin_minor');

        $this->operator([...$base, 'financial.turnover', 'financial.margin', 'financial.cost', 'financial.accounting']);
        $this->getJson('/api/v1/administration/cash-movements')->assertOk();
        $this->getJson('/api/v1/reports/analytics'.$query)->assertOk()
            ->assertJsonPath('products.0.cost_minor', 5500)->assertJsonPath('products.0.profit_margin_minor', 6500);
    }
}

