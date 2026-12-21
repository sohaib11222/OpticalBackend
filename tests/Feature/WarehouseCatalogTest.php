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

class WarehouseCatalogTest extends TestCase
{
    use RefreshDatabase;

    private const GTIN = '0012345678905';

    private int $shopId;

    private int $category;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $shop = new Shop(['name' => 'Warehouse sample']);
        $shop->forceFill(['status' => 'active', 'currency' => 'EUR'])->save();
        $this->shopId = $shop->id;
        $this->login(['role_id' => Role::where('name', 'owner')->value('id')]);
        $this->category = $this->postJson('/api/v1/product-categories', ['name' => 'Store-specific classification', 'status' => 'active'])->assertCreated()->json('data.id');
    }

    private function login(array $membership): void
    {
        Auth::forgetGuards();
        $user = User::factory()->create(['password' => 'TestingPassword123!']);
        ShopMembership::create($membership + ['shop_id' => $this->shopId, 'user_id' => $user->id]);
        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'TestingPassword123!'])->assertOk();
        Auth::forgetGuards();
    }

    private function fields(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'Reference product', 'brand' => 'Example', 'model' => 'Model', 'color' => 'Clear',
            'category_id' => $this->category, 'price' => '100.00', 'low_stock_threshold' => 2,
        ];
    }

    private function createFields(array $overrides = []): array
    {
        return $this->fields($overrides) + ['initial_quantity' => 0, 'creation_key' => (string) Str::uuid()];
    }

    public function test_legacy_products_warehouse_filter_internal_codes_and_retry_are_compatible(): void
    {
        $legacy = $this->postJson('/api/v1/products', $this->createFields([
            'barcode' => 'Legacy Supplier Bar 1', 'optical_attributes' => ['old_setting' => 'retained'],
        ]))->assertCreated()->json('data');
        $this->patchJson('/api/v1/products/'.$legacy['id'], $this->fields([
            'version' => 1, 'warehouse_category' => 'optical_frames', 'warehouse_attributes' => ['frame_size' => '52'],
            'barcode' => $legacy['barcode'],
        ]))->assertOk()->assertJsonPath('data.optical_attributes.old_setting', 'retained')
            ->assertJsonPath('data.barcode', $legacy['barcode'])->assertJsonPath('data.internal_barcode', null);

        $d = $this->createFields(['warehouse_category' => 'contact_lenses', 'warehouse_attributes' => ['sphere' => '-3.25', 'lenses_per_box' => '30'], 'max_stock_threshold' => 30]);
        $product = $this->postJson('/api/v1/products', $d)->assertCreated()->assertJsonPath('data.barcode', null)
            ->assertJsonPath('data.warehouse_attributes.sphere', '-3.25')->assertJsonPath('data.max_stock_threshold', 30)->json('data');
        $this->assertStringStartsWith('PRD-', $product['internal_code']);
        $this->assertStringStartsWith('WH-', $product['internal_barcode']);
        $this->assertNotSame($product['internal_code'], $product['sku']);
        $this->postJson('/api/v1/products', $d)->assertOk()->assertJsonPath('data.internal_barcode', $product['internal_barcode']);
        $this->getJson('/api/v1/products?warehouse_category=contact_lenses')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $product['id']);
        $this->getJson('/api/v1/products?search='.$product['internal_barcode'])->assertOk()->assertJsonPath('data.0.id', $product['id']);
        $this->patchJson('/api/v1/products/'.$product['id'], $this->fields(['barcode' => self::GTIN, 'version' => 1]))->assertOk()
            ->assertJsonPath('data.barcode', self::GTIN)->assertJsonPath('data.internal_barcode', $product['internal_barcode'])
            ->assertJsonPath('data.warehouse_attributes.sphere', '-3.25');
        $this->postJson('/api/v1/products', $this->createFields(['warehouse_category' => 'sunglasses', 'barcode' => self::GTIN]))->assertUnprocessable();
        $this->postJson('/api/v1/products', $this->createFields(['warehouse_category' => 'sunglasses', 'barcode' => '0'.self::GTIN]))->assertUnprocessable();
        $this->postJson('/api/v1/products', $this->createFields(['warehouse_category' => 'sunglasses', 'barcode' => '0012345678904']))->assertUnprocessable();
        $this->postJson('/api/v1/products', $this->createFields(['warehouse_category' => 'sunglasses', 'max_stock_threshold' => 1]))->assertUnprocessable();
    }

    public function test_typed_specs_distinguish_sellable_variants_but_reject_equivalent_powers(): void
    {
        $base = $this->postJson('/api/v1/products', $this->createFields(['warehouse_category' => 'ophthalmic_lenses']))
            ->assertCreated()->json('data');
        $this->postJson('/api/v1/products', $this->createFields(['parent_product_id' => $base['id'], 'warehouse_attributes' => ['base_curve' => '8.5']]))->assertUnprocessable();
        $this->postJson('/api/v1/products', $this->createFields(['parent_product_id' => $base['id'], 'warehouse_category' => 'contact_lenses']))->assertUnprocessable();
        $this->postJson('/api/v1/products', $this->createFields(['parent_product_id' => $base['id'], 'warehouse_attributes' => ['axis' => '360']]))->assertUnprocessable();
        $this->postJson('/api/v1/products', $this->createFields(['parent_product_id' => $base['id'], 'warehouse_attributes' => ['sphere' => '-2.00']]))->assertCreated()
            ->assertJsonPath('data.warehouse_category', 'ophthalmic_lenses');
        $this->postJson('/api/v1/products', $this->createFields(['parent_product_id' => $base['id'], 'warehouse_attributes' => ['sphere' => '-2.0']]))->assertUnprocessable();
        $this->postJson('/api/v1/products', $this->createFields(['parent_product_id' => $base['id'], 'warehouse_attributes' => ['sphere' => '-2.25']]))->assertCreated();
    }

    public function test_only_clean_photos_for_the_same_product_can_be_designated(): void
    {
        $first = $this->postJson('/api/v1/products', $this->createFields())->assertCreated()->json('data');
        $second = $this->postJson('/api/v1/products', $this->createFields())->assertCreated()->json('data');
        $photo = fn ($product, $state) => DB::table('product_images')->insertGetId([
            'shop_id' => $this->shopId, 'product_id' => $product['id'], 'storage_key' => (string) Str::uuid(),
            'filename' => 'synthetic.png', 'mime' => 'image/png', 'size' => 1, 'sha256' => str_repeat('0', 64),
            'upload_key' => (string) Str::uuid(), 'scan_status' => $state,
            'uploaded_by' => DB::table('shop_memberships')->where('shop_id', $this->shopId)->value('user_id'),
        ]);
        $front = $photo($first, 'clean');
        $side = $photo($first, 'clean');
        $pending = $photo($first, 'pending');
        $foreign = $photo($second, 'clean');
        $url = '/api/v1/products/'.$first['id'];
        $this->patchJson($url, $this->fields(['version' => 1, 'front_image_id' => $pending]))->assertUnprocessable();
        $this->patchJson($url, $this->fields(['version' => 1, 'front_image_id' => $foreign]))->assertUnprocessable();
        $this->patchJson($url, $this->fields(['version' => 1, 'front_image_id' => $front, 'side_image_id' => $front]))->assertUnprocessable();
        $this->patchJson($url, $this->fields(['version' => 1, 'front_image_id' => $front, 'side_image_id' => $side]))->assertOk()
            ->assertJsonPath('data.front_image_id', $front)->assertJsonPath('data.side_image_id', $side);
        $this->patchJson($url, $this->fields(['version' => 2, 'front_image_id' => null]))->assertOk()
            ->assertJsonPath('data.front_image_id', null)->assertJsonPath('data.side_image_id', $side);
    }

    public function test_backfill_keeps_legacy_barcode_when_generating_other_internal_codes(): void
    {
        $blank = $this->postJson('/api/v1/products', $this->createFields())->assertCreated()->json('data');
        DB::table('products')->where('id', $blank['id'])->update(['internal_code' => null, 'internal_barcode' => null]);
        $legacy = $this->postJson('/api/v1/products', $this->createFields(['barcode' => strtolower($blank['internal_barcode'])]))->assertCreated()->json('data');
        DB::table('products')->where('id', $legacy['id'])->update(['internal_code' => null]);
        $migration = require database_path('migrations/2026_12_21_000022_add_warehouse_product_fields.php');
        $migration->up();
        $migration->up();
        $this->getJson('/api/v1/products/'.$blank['id'])->assertOk()->assertJsonPath('data.internal_code', $blank['internal_code'])
            ->assertJsonPath('data.internal_barcode', $blank['internal_barcode'].'-1');
        $this->getJson('/api/v1/products/'.$legacy['id'])->assertOk()->assertJsonPath('data.barcode', $legacy['barcode'])
            ->assertJsonPath('data.internal_barcode', null);
    }

    public function test_reference_pricing_does_not_replace_retail_and_respects_operator_finance_permissions(): void
    {
        $supplier = $this->postJson('/api/v1/suppliers', ['code' => 'WH', 'name' => 'Warehouse supplier', 'kind' => 'supplier', 'active' => true])->assertCreated()->json('data.id');
        $product = $this->postJson('/api/v1/products', $this->createFields([
            'warehouse_category' => 'other_products', 'supplier_id' => $supplier, 'cost' => '50.00',
            'vat_rate' => '22', 'sale_price' => '86.15', 'minimum_selling_price' => '70.50',
        ]))->assertCreated()->assertJsonPath('data.price_minor', 10000)->assertJsonPath('data.sale_price_minor', 8615)
            ->assertJsonPath('data.minimum_selling_price_minor', 7050)->assertJsonPath('data.vat_rate', '22.00')->json('data');
        $this->postJson('/api/v1/suppliers/'.$supplier.'/price-list', ['product_id' => $product['id'], 'cost' => '55.00', 'active' => true])->assertCreated();
        $this->getJson('/api/v1/products/'.$product['id'])->assertOk()->assertJsonPath('data.supplier_list_price_minor', 5500)
            ->assertJsonPath('data.markup_percent', 100)->assertJsonPath('data.profit_margin_percent', 50);
        $role = Role::create(['name' => 'operator_warehouse_test_no_finance']);
        $this->login(['role_id' => $role->id, 'permission_overrides' => [
            'products.read' => true, 'products.write' => true, 'products.edit' => true, 'financial.margin' => true, 'financial.cost' => false,
        ]]);
        $this->getJson('/api/v1/products/'.$product['id'])->assertOk()->assertJsonPath('data.sale_price_minor', 8615)
            ->assertJsonMissingPath('data.minimum_selling_price_minor')->assertJsonMissingPath('data.supplier_list_price_minor')
            ->assertJsonMissingPath('data.cost_minor')->assertJsonMissingPath('data.markup_percent')->assertJsonMissingPath('data.profit_margin_percent');
        $this->patchJson('/api/v1/products/'.$product['id'], $this->fields(['version' => 1, 'minimum_selling_price' => '1.00']))->assertForbidden();
        $this->patchJson('/api/v1/products/'.$product['id'], $this->fields(['version' => 1]))->assertOk()->assertJsonMissingPath('data.minimum_selling_price_minor');
        $this->assertSame(7050, DB::table('products')->where('id', $product['id'])->value('minimum_selling_price_minor'));
    }
}
