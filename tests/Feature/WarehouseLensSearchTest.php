<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\Shop;
use App\Models\ShopMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class WarehouseLensSearchTest extends TestCase
{
    use RefreshDatabase;

    private const PATH = '/api/v1/warehouse/lenses/search';

    private Shop $shop;
    private int $category;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->shop = new Shop(['name' => 'Lens search sample']);
        $this->shop->forceFill(['status' => 'active', 'currency' => 'EUR', 'timezone' => 'Europe/Rome'])->save();
        $this->login();
        $this->category = $this->postJson('/api/v1/product-categories', ['name' => 'Lenses', 'status' => 'active'])
            ->assertCreated()->json('data.id');
    }

    private function login(?array $permissions = null): void
    {
        Auth::forgetGuards();
        $user = User::factory()->create(['password' => 'TestingPassword123!']);
        $role = Role::where('name', $permissions === null ? 'owner' : 'operator_cashier')->firstOrFail();
        ShopMembership::create(['role_id' => $role->id, 'user_id' => $user->id, 'shop_id' => $this->shop->id, 'permission_overrides' => $permissions]);
        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'TestingPassword123!'])->assertOk();
        Auth::forgetGuards();
    }

    private function lens(string $sku, string $category, array $attributes, int $quantity = 0, bool $active = true): int
    {
        $result = $this->postJson('/api/v1/products', [
            'sku' => $sku, 'name' => $sku, 'brand' => 'Demo', 'model' => 'Variant', 'color' => 'Clear',
            'category_id' => $this->category, 'price' => '19.95', 'cost' => '8.00', 'low_stock_threshold' => 0,
            'initial_quantity' => $quantity, 'creation_key' => (string) Str::uuid(),
            'warehouse_category' => $category, 'warehouse_attributes' => $attributes,
        ])->assertCreated()->json('data.id');
        if ($active) DB::table('products')->where('id', $result)->update(['status' => 'active']);
        return $result;
    }

    private function catalogue(int $product, string $code, array $more = []): void
    {
        $supplier = $this->postJson('/api/v1/suppliers', [
            'code' => $code, 'name' => $code, 'kind' => 'supplier', 'active' => $more['supplier_active'] ?? true,
        ])->assertCreated()->json('data.id');
        unset($more['supplier_active']);
        DB::table('supplier_price_list_items')->insert($more + [
            'shop_id' => $this->shop->id, 'supplier_id' => $supplier, 'product_id' => $product,
            'cost_minor' => 800, 'currency' => 'EUR', 'price_decimals' => 2, 'active' => true,
        ]);
    }

    public function test_ophthalmic_search_uses_stored_zero_and_only_ignores_missing_variant_axis(): void
    {
        $attributes = ['sphere' => '-2.50', 'cylinder' => '0.00', 'refractive_index' => '1.60', 'lens_type' => 'Monofocale'];
        $first = $this->lens('AX-01', 'ophthalmic_lenses', $attributes, 8);
        $second = $this->lens('AX-02', 'ophthalmic_lenses', $attributes + ['axis' => '45'], 3);
        $this->lens('AX-03', 'ophthalmic_lenses', $attributes + ['axis' => '90'], 4);
        $this->lens('AX-04', 'ophthalmic_lenses', array_diff_key($attributes, ['cylinder' => true]), 5);
        $this->lens('AX-05', 'ophthalmic_lenses', $attributes, 5, false);
        DB::table('stock_balances')->where('product_id', $first)->update(['reserved' => 2]);
        $this->postJson(self::PATH, ['category' => 'ophthalmic_lenses', 'sphere' => '-2.5', 'axis' => '45', 'cylinder' => '0', 'refractive_index' => '1.6', 'lens_type' => 'single_vision'])
            ->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.id', $first)
            ->assertJsonPath('data.0.available', 6)->assertJsonPath('data.1.id', $second)
            ->assertJsonMissingPath('data.0.cost_minor')->assertJsonMissingPath('data.0.supplier_catalogue_listing');
        $this->postJson(self::PATH, ['category' => 'ophthalmic_lenses', 'axis' => '181'])->assertUnprocessable();
        $this->postJson(self::PATH, ['category' => 'ophthalmic_lenses', 'base_curve' => '8.7'])->assertUnprocessable();
    }

    public function test_contact_lens_exact_axis_pack_and_explicit_orderable_state(): void
    {
        $attributes = ['sphere' => '-2.50', 'cylinder' => '-0.75', 'axis' => '180', 'base_curve' => '8.70',
            'diameter' => '14.5', 'lenses_per_box' => '6', 'replacement_frequency' => 'Mensile', 'geometry' => 'Torica'];
        $inStock = $this->lens('LAC-01', 'contact_lenses', $attributes, 8);
        $canOrder = $this->lens('LAC-02', 'contact_lenses', $attributes);
        $expired = $this->lens('LAC-03', 'contact_lenses', $attributes);
        $inactive = $this->lens('LAC-04', 'contact_lenses', $attributes);
        $this->lens('LAC-05', 'contact_lenses', ['axis' => '90'] + $attributes, 5);
        $this->lens('LAC-06', 'contact_lenses', ['lenses_per_box' => '30'] + $attributes, 5);
        $this->catalogue($canOrder, 'SUP-ORDER');
        $this->catalogue($expired, 'SUP-EXPIRED', ['valid_until' => '2000-01-01']);
        $this->catalogue($inactive, 'SUP-INACTIVE', ['supplier_active' => false]);
        $query = ['category' => 'contact_lenses', 'geometry' => 'toric', 'replacement_frequency' => 'monthly',
            'axis' => '180', 'sphere' => '-2.5', 'lenses_per_box' => '6', 'base_curve' => '8.7'];
        $this->postJson(self::PATH, $query)->assertOk()->assertJsonCount(4, 'data')->assertJsonPath('data.0.id', $inStock)
            ->assertJsonPath('data.0.availability', 'in_stock')->assertJsonPath('data.1.id', $canOrder)
            ->assertJsonPath('data.1.availability', 'orderable')->assertJsonPath('data.2.availability', 'out_of_stock')
            ->assertJsonPath('data.3.availability', 'out_of_stock');
        $this->login(['products.read' => true, 'stock.read' => true, 'optical.read' => false]);
        $this->postJson(self::PATH, $query)->assertOk()->assertJsonCount(4, 'data');
        $this->getJson('/api/v1/customers/999999/optical')->assertForbidden();
        $this->login(['products.read' => true, 'stock.read' => false]);
        $this->postJson(self::PATH, $query)->assertForbidden();
        $this->shop = new Shop(['name' => 'Unrelated tenant']);
        $this->shop->forceFill(['status' => 'active', 'currency' => 'EUR'])->save();
        $this->login();
        $this->postJson(self::PATH, $query)->assertOk()->assertJsonCount(0, 'data');
    }
}
