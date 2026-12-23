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

class StockEntryWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private string $url = '/api/v1/warehouse/stock-entries';
    private Shop $shop;
    private User $owner;
    private int $location;
    private array $frame;
    private array $lens;
    private int $supplier;

    private function key(): string { return (string) Str::uuid(); }

    private function login(User $user): void
    {
        Auth::forgetGuards();
        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'TestingPassword123!'])->assertOk();
        Auth::forgetGuards();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create(['password' => 'TestingPassword123!']);
        $this->shop = Shop::create(['name' => 'Manual stock test', 'timezone' => 'Europe/Rome']);
        $this->shop->status = 'active';
        $this->shop->currency = 'EUR';
        $this->shop->save();
        ShopMembership::create(['shop_id' => $this->shop->id, 'user_id' => $this->owner->id, 'role_id' => Role::where('name', 'owner')->value('id')]);
        $this->login($this->owner);
        $category = $this->postJson('/api/v1/product-categories', ['name' => 'Catalog', 'status' => 'active'])->assertCreated()->json('data.id');
        $common = ['brand' => 'Demo', 'model' => 'Test', 'color' => 'Blue', 'category_id' => $category, 'price' => '20.00', 'cost' => '7.00', 'description' => 'Stock fixture', 'low_stock_threshold' => 0, 'initial_quantity' => 0];
        $this->frame = $this->postJson('/api/v1/products', $common + ['name' => 'Manual blue frame', 'sku' => 'FRAME-SE', 'warehouse_category' => 'optical_frames', 'warehouse_attributes' => ['frame_size' => '52'], 'creation_key' => $this->key()])->assertCreated()->json('data');
        $this->lens = $this->postJson('/api/v1/products', $common + ['name' => 'Manual trial lens', 'sku' => 'LENS-SE', 'warehouse_category' => 'contact_lenses', 'warehouse_attributes' => ['sphere' => '-1.00'], 'creation_key' => $this->key()])->assertCreated()->json('data');
        $this->supplier = $this->postJson('/api/v1/suppliers', ['code' => 'SUP-SE', 'name' => 'Goods supplier', 'kind' => 'supplier', 'active' => true])->assertCreated()->json('data.id');
        $this->location = $this->getJson('/api/v1/stock-locations')->assertOk()->json('data.0.id');
    }

    private function draft(?string $number = null, ?array $lines = null): array
    {
        return ['number' => $number, 'entry_date' => '2026-01-02', 'location_id' => $this->location, 'reason' => 'Internal opening stock',
            'notes' => 'Verified physical count', 'creation_key' => $this->key(),
            'lines' => $lines ?? [['product_id' => $this->frame['id'], 'quantity' => 4, 'description' => 'Blue frame'], ['product_id' => $this->lens['id'], 'quantity' => 2]]];
    }

    private function balance(int $product): int
    {
        return (int) DB::table('stock_balances')->where('shop_id', $this->shop->id)->where('product_id', $product)->where('location_id', $this->location)->value('on_hand');
    }

    private function confirm(array $draft): array
    {
        $entry = $this->postJson($this->url, $draft)->assertCreated()->json('data');
        return $this->postJson($this->url.'/'.$entry['id'].'/confirm', ['version' => $entry['version'], 'creation_key' => $this->key()])->assertOk()->json('data');
    }

    public function test_draft_edit_atomic_confirmation_idempotency_and_grouped_correction(): void
    {
        $draft = $this->draft('SE-A');
        $entry = $this->postJson($this->url, $draft)->assertCreated()->assertJsonPath('data.status', 'draft')->assertJsonPath('data.quantity_total', 6)
            ->assertJsonPath('data.lines.0.on_hand', 0)->assertJsonPath('data.lines.0.warehouse_category', 'optical_frames')->json('data');
        $id = $entry['id'];
        $this->postJson($this->url, $draft)->assertCreated()->assertJsonPath('data.id', $id);
        $this->postJson($this->url, array_replace($draft, ['reason' => 'Different reason']))->assertConflict();
        $this->postJson($this->url, $this->draft(' se-a '))->assertUnprocessable();
        $this->assertDatabaseCount('stock_movements', 0);
        $edit = $draft;
        unset($edit['creation_key']);
        $edit['version'] = $entry['version'];
        $edit['lines'][0]['quantity'] = 5;
        $entry = $this->patchJson($this->url.'/'.$id, $edit)->assertOk()->assertJsonPath('data.quantity_total', 7)->json('data');
        $this->patchJson($this->url.'/'.$id, $edit)->assertConflict();
        $this->assertDatabaseCount('stock_movements', 0);
        $confirm = ['version' => $entry['version'], 'creation_key' => $this->key()];
        $entry = $this->postJson($this->url.'/'.$id.'/confirm', $confirm)->assertOk()->assertJsonPath('data.status', 'confirmed')->assertJsonPath('data.lines.0.on_hand', 5)->json('data');
        $this->postJson($this->url.'/'.$id.'/confirm', $confirm)->assertOk();
        $this->postJson($this->url.'/'.$id.'/confirm', array_replace($confirm, ['creation_key' => $this->key()]))->assertConflict();
        $this->assertDatabaseCount('stock_movements', 2);
        $this->assertNotEmpty($entry['confirmed_operator_name']);
        $this->assertNotEmpty($entry['stock_movements'][0]['actor_name']);
        $this->assertDatabaseCount('inventory_batches', 0);
        $this->assertDatabaseCount('cash_movements', 0);
        $this->assertDatabaseCount('payables', 0);
        $this->assertDatabaseHas('products', ['id' => $this->frame['id'], 'cost_minor' => 700]);
        $this->assertEquals(5, $this->balance($this->frame['id']));
        $this->assertEquals(2, $this->balance($this->lens['id']));
        $this->patchJson($this->url.'/'.$id, array_replace($edit, ['version' => $entry['version']]))->assertUnprocessable();
        $this->postJson('/api/v1/stock-movements/'.$entry['lines'][0]['stock_movement_id'].'/reverse', ['version' => DB::table('stock_balances')->where('product_id', $this->frame['id'])->value('version'), 'creation_key' => $this->key(), 'reason' => 'Bypass entry'])->assertUnprocessable();
        $correction = ['version' => $entry['version'], 'creation_key' => $this->key(), 'reason' => 'Count overage', 'items' => [['id' => $entry['lines'][0]['id'], 'quantity' => 2]]];
        $entry = $this->postJson($this->url.'/'.$id.'/correct', $correction)->assertOk()->assertJsonPath('data.status', 'corrected')->assertJsonPath('data.lines.0.returned_quantity', 2)->json('data');
        $this->postJson($this->url.'/'.$id.'/correct', $correction)->assertOk();
        $this->postJson($this->url.'/'.$id.'/correct', array_replace($correction, ['reason' => 'Different correction']))->assertConflict();
        $this->assertDatabaseCount('stock_movements', 3);
        $this->assertNotEmpty($entry['corrections'][0]['actor_name']);
        $this->assertEquals(3, $this->balance($this->frame['id']));
        $this->postJson($this->url.'/'.$id.'/correct', ['version' => $entry['version'], 'creation_key' => $this->key(), 'reason' => 'Final correction', 'items' => [['id' => $entry['lines'][0]['id'], 'quantity' => 3], ['id' => $entry['lines'][1]['id'], 'quantity' => 2]]])
            ->assertOk()->assertJsonPath('data.status', 'reversed')->assertJsonCount(2, 'data.corrections');
        $this->assertEquals(0, $this->balance($this->frame['id']));
        $this->assertEquals(0, $this->balance($this->lens['id']));
        $this->assertDatabaseCount('stock_movements', 5);
        $this->assertDatabaseHas('audit_events', ['shop_id' => $this->shop->id, 'action' => 'stock_entry.corrected', 'subject_id' => $id, 'actor_id' => $this->owner->id]);
        $this->getJson($this->url.'?warehouse_category=optical_frames&search=FRAME-SE')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.source', 'manual')->assertJsonPath('data.0.returned_quantity_total', 7);
    }

    public function test_batch_provenance_and_unified_sources(): void
    {
        $product = $this->frame['id'];
        $entry = $this->confirm($this->draft(null, [['product_id' => $product, 'quantity' => 3]]));
        $po = $this->postJson('/api/v1/purchase-orders', ['supplier_id' => $this->supplier, 'location_id' => $this->location, 'creation_key' => $this->key(), 'items' => [['product_id' => $product, 'quantity' => 2, 'unit_cost' => '5.00']]])->assertCreated()->json('data');
        $po = $this->postJson('/api/v1/purchase-orders/'.$po['id'].'/transition', ['action' => 'order', 'version' => $po['version']])->assertOk()->json('data');
        $this->postJson('/api/v1/purchase-orders/'.$po['id'].'/receive', ['version' => $po['version'], 'creation_key' => $this->key(), 'items' => [['id' => $po['items'][0]['id'], 'quantity' => 2, 'lot_number' => 'LEGACY-SE']]])->assertOk();

        $ddt = $this->postJson('/api/v1/administration/supplier-deliveries', ['supplier_id' => $this->supplier, 'location_id' => $this->location, 'number' => 'DDT-SE',
            'document_date' => '2026-01-01', 'received_on' => '2026-01-02', 'creation_key' => $this->key(), 'lines' => [['product_id' => $product, 'quantity' => 5, 'lot_number' => 'DDT-SE-LOT']]])->assertCreated()->json('data');
        $this->postJson('/api/v1/administration/supplier-deliveries/'.$ddt['id'].'/confirm', ['version' => $ddt['version'], 'creation_key' => $this->key()])->assertOk();
        $this->assertEquals(10, $this->balance($product));
        $register = $this->getJson($this->url)->assertOk()->assertJsonCount(3, 'data')->json('data');
        foreach ($register as $row) $this->assertNotEmpty($row['operator_name']);
        $this->getJson($this->url.'?source=supplier_ddt&warehouse_category=optical_frames&search=DDT-SE')->assertOk()->assertJsonCount(1,'data')->assertJsonPath('data.0.quantity_total',5);
        $this->getJson($this->url.'?source=purchase_order')->assertOk()->assertJsonCount(1,'data')->assertJsonPath('data.0.quantity_total',2);
        $this->getJson($this->url.'/options?search='.$this->lens['internal_code'].'&warehouse_category=contact_lenses')->assertOk()->assertJsonPath('data.exact_match_count',1)->assertJsonPath('data.products.0.id',$this->lens['id'])->assertJsonMissingPath('data.products.0.cost_minor');
        $balance = (int) DB::table('stock_balances')->where('product_id', $product)->where('location_id', $this->location)->value('version');
        $this->postJson('/api/v1/products/'.$product.'/movements', ['kind' => 'adjustment', 'quantity' => -2, 'reason' => 'Existing outgoing stock', 'version' => $balance, 'location_id' => $this->location, 'creation_key' => $this->key()])->assertCreated();
        $this->getJson($this->url.'/'.$entry['id'])->assertOk()->assertJsonPath('data.lines.0.correctable_quantity',1);
        // Synthetic reservation fixture: reserved units cannot be treated as available unbatched stock.
        DB::table('stock_balances')->where('shop_id',$this->shop->id)->where('product_id',$product)->where('location_id',$this->location)->update(['reserved'=>1]);
        $this->getJson($this->url.'/'.$entry['id'])->assertOk()->assertJsonPath('data.lines.0.correctable_quantity',0);
        DB::table('stock_balances')->where('shop_id',$this->shop->id)->where('product_id',$product)->where('location_id',$this->location)->update(['reserved'=>0]);
        $correction = ['version' => $entry['version'], 'creation_key' => $this->key(), 'reason' => 'Correct unbatched stock', 'items' => [['id' => $entry['lines'][0]['id'], 'quantity' => 2]]];
        $this->postJson($this->url.'/'.$entry['id'].'/correct', $correction)->assertUnprocessable();
        $this->assertEquals(8, $this->balance($product));
        $correction['items'][0]['quantity'] = 1;
        $this->postJson($this->url.'/'.$entry['id'].'/correct', $correction)->assertOk();
        $this->assertEquals(7, $this->balance($product));
        $this->assertDatabaseHas('inventory_batches', ['lot_number'=>'DDT-SE-LOT', 'quantity_on_hand'=>5]);
        $this->assertDatabaseHas('inventory_batches', ['lot_number'=>'LEGACY-SE', 'quantity_on_hand'=>2]);
        $this->assertDatabaseCount('cash_movements',0);
    }

    public function test_permissions_tenant_isolation_and_atomic_failure(): void
    {
        $entry = $this->postJson($this->url, $this->draft())->assertCreated()->json('data');
        DB::table('products')->where('id', $this->lens['id'])->update(['status'=>'archived']);
        $this->postJson($this->url.'/'.$entry['id'].'/confirm', ['version'=>$entry['version'],'creation_key'=>$this->key()])->assertNotFound();
        $this->assertDatabaseCount('stock_movements',0);
        $this->assertEquals(0, $this->balance($this->frame['id']));
        $this->getJson($this->url.'/'.$entry['id'])->assertOk()->assertJsonPath('data.status','draft');
        $sales=User::factory()->create(['password'=>'TestingPassword123!']);
        ShopMembership::create(['shop_id'=>$this->shop->id, 'user_id'=>$sales->id, 'role_id'=>Role::where('name','operator_sales')->value('id')]);
        $this->login($sales);
        $this->getJson($this->url)->assertOk();
        $this->getJson($this->url.'?source=supplier_ddt')->assertForbidden();
        $this->postJson($this->url,$this->draft())->assertForbidden();
        $this->postJson($this->url.'/'.$entry['id'].'/confirm',['version'=>$entry['version'],'creation_key'=>$this->key()])->assertForbidden();
        $warehouse=User::factory()->create(['password'=>'TestingPassword123!']);
        ShopMembership::create(['shop_id'=>$this->shop->id,'user_id'=>$warehouse->id,'role_id'=>Role::where('name','operator_warehouse')->value('id')]);
        $this->login($warehouse);
        $this->getJson($this->url.'/options?search=FRAME-SE')->assertOk()->assertJsonMissingPath('data.products.0.cost_minor')->assertJsonMissingPath('data.products.0.price_minor');
        $this->confirm($this->draft(null,[['product_id'=>$this->frame['id'],'quantity'=>1]]));
        $other=Shop::create(['name'=>'Other']); $other->status='active'; $other->save();
        $otherUser=User::factory()->create(['password'=>'TestingPassword123!']);
        ShopMembership::create(['shop_id'=>$other->id,'user_id'=>$otherUser->id,'role_id'=>Role::where('name','owner')->value('id')]);
        $this->login($otherUser);
        $this->getJson($this->url)->assertOk()->assertJsonCount(0,'data');
        $this->getJson($this->url.'/'.$entry['id'])->assertNotFound();
        $this->postJson($this->url.'/'.$entry['id'].'/confirm',['version'=>$entry['version'],'creation_key'=>$this->key()])->assertNotFound();
    }
}
