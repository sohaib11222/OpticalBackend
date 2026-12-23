<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\Shop;
use App\Models\ShopMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Tests\TestCase;

class ProcurementWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private int $category;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create(['email' => 'procurement@example.test', 'password' => 'TestingPassword123!']);
        $shop = new Shop(['name' => 'Procurement Optical']);
        $shop->status = 'active';
        $shop->save();
        ShopMembership::create(['shop_id' => $shop->id, 'user_id' => $this->owner->id, 'role_id' => Role::where('name', 'owner')->value('id')]);
        $this->postJson('/api/v1/auth/login', ['email' => $this->owner->email, 'password' => 'TestingPassword123!'])->assertOk();
        $settings = $this->getJson('/api/v1/shop/settings')->json('data.shop');
        $this->patchJson('/api/v1/shop/settings', ['name' => 'Procurement Optical', 'currency' => 'EUR', 'stock_location' => 'Main warehouse', 'settings_version' => $settings['settings_version'], 'notification_preferences' => ['stock' => true, 'orders' => true, 'imports' => true, 'agenda' => true]])->assertOk();
        $this->category = $this->postJson('/api/v1/product-categories', ['name' => 'Contact lenses', 'status' => 'active'])->assertCreated()->json('data.id');
    }

    private function product(): array
    {
        return $this->postJson('/api/v1/products', ['name' => 'Monthly contact lens', 'sku' => 'CL-001', 'barcode' => '805000000001', 'brand' => 'Reference', 'product_line' => 'Monthly', 'model' => 'Comfort', 'color' => 'Clear', 'material' => 'Silicone hydrogel', 'optical_attributes' => ['diameter' => '14.2', 'base_curve' => '8.6'], 'tags' => ['contact-lens'], 'description' => 'Monthly replacement optical contact lens.', 'category_id' => $this->category, 'price' => '35.00', 'cost' => '10.00', 'low_stock_threshold' => 3, 'initial_quantity' => 0, 'creation_key' => (string) Str::uuid()])->assertCreated()->assertJsonPath('data.barcode', '805000000001')->assertJsonPath('data.optical_attributes.diameter', '14.2')->assertJsonPath('data.cost_minor', 1000)->json('data');
    }

    public function test_supplier_purchase_receipt_batch_return_and_transfer_are_tenant_scoped_and_idempotent(): void
    {
        $product = $this->product();
        $supplier = $this->postJson('/api/v1/suppliers', ['code' => 'LENSCO', 'name' => 'Lens Co.', 'kind' => 'supplier', 'payment_terms' => '30 days', 'active' => true])->assertCreated()->json('data');
        $this->postJson('/api/v1/suppliers/'.$supplier['id'].'/price-list', ['product_id' => $product['id'], 'supplier_sku' => 'LC-MONTHLY', 'cost' => '11.50', 'active' => true])->assertCreated()->assertJsonPath('data.cost_minor', 1150);
        $default = $this->getJson('/api/v1/stock-locations')->assertOk()->json('data.0');
        $receiving = $this->postJson('/api/v1/stock-locations', ['code' => 'RECEIVING', 'name' => 'Receiving warehouse', 'location_type' => 'warehouse', 'is_default' => false, 'active' => true])->assertCreated()->json('data');
        $purchaseKey = (string) Str::uuid();
        $po = $this->postJson('/api/v1/purchase-orders', ['supplier_id' => $supplier['id'], 'location_id' => $receiving['id'], 'expected_on' => now()->addWeek()->toDateString(), 'creation_key' => $purchaseKey, 'items' => [['product_id' => $product['id'], 'quantity' => 10, 'unit_cost' => '11.50']]])->assertCreated()->assertJsonPath('data.status', 'draft')->json('data');
        $po = $this->postJson('/api/v1/purchase-orders/'.$po['id'].'/transition', ['action' => 'order', 'version' => $po['version']])->assertOk()->assertJsonPath('data.status', 'ordered')->json('data');
        $file = ['shop_id' => ShopMembership::where('user_id', $this->owner->id)->value('shop_id'), 'storage_key' => 'demo.pdf', 'filename' => 'demo.pdf', 'mime' => 'application/pdf', 'size' => 5, 'title' => 'Supplier delivery note', 'category' => 'supplier_receipt', 'scan_status' => 'pending'];
        $fileId = DB::table('private_files')->insertGetId($file);
        $other = new Shop(['name' => 'Unrelated Optical']);
        $other->status = 'active';
        $other->save();
        $otherId = DB::table('private_files')->insertGetId(array_replace($file, ['shop_id' => $other->id, 'storage_key' => 'other.pdf', 'scan_status' => 'clean']));
        $this->getJson('/api/v1/purchase-orders?receivable=1')->assertOk()->assertJsonPath('data.0.id', $po['id']);
        $receipt = ['source_document_id' => $fileId, 'version' => $po['version'], 'creation_key' => (string) Str::uuid(), 'items' => [['id' => $po['items'][0]['id'], 'quantity' => 6, 'lot_number' => 'LOT-DEC-01', 'expires_on' => now()->addYear()->toDateString()]]];
        $receiptUrl = '/api/v1/purchase-orders/'.$po['id'].'/receive';
        $this->postJson($receiptUrl, $receipt)->assertUnprocessable();
        $this->assertDatabaseCount('stock_movements', 0);
        DB::table('private_files')->where('id', $fileId)->update(['scan_status' => 'clean']);
        $this->postJson($receiptUrl, array_replace($receipt, ['source_document_id' => $otherId]))->assertNotFound();
        $po = $this->postJson($receiptUrl, $receipt)->assertOk()->assertJsonPath('data.status', 'partially_received')->json('data');
        $original = $receipt;
        $receipt['items'][0]['lot_number'] = 'CONFLICT';
        $this->postJson($receiptUrl, $receipt)->assertConflict();
        $receipt = $original;
        $this->assertDatabaseHas('stock_movements', ['quantity_delta' => 6, 'reason' => 'Purchase order '.$po['number'].' · Supplier document #'.$fileId.' · Lot LOT-DEC-01 · Expiry '.now()->addYear()->toDateString()]);
        $this->postJson('/api/v1/purchase-orders/'.$po['id'].'/receive', $receipt)->assertOk()->assertJsonPath('data.items.0.received_quantity', 6);
        $batch = $this->getJson('/api/v1/inventory/batches?product_id='.$product['id'])->assertOk()->assertJsonPath('data.0.lot_number', 'LOT-DEC-01')->json('data.0');
        $po = $this->postJson('/api/v1/purchase-orders/'.$po['id'].'/return', ['version' => $po['version'], 'creation_key' => (string) Str::uuid(), 'reason' => 'Damaged sealed package', 'items' => [['id' => $po['items'][0]['id'], 'batch_id' => $batch['id'], 'quantity' => 1]]])->assertOk()->assertJsonPath('data.items.0.returned_quantity', 1)->json('data');
        $transfer = $this->postJson('/api/v1/stock-transfers', ['from_location_id' => $receiving['id'], 'to_location_id' => $default['id'], 'creation_key' => (string) Str::uuid(), 'items' => [['product_id' => $product['id'], 'quantity' => 3]]])->assertCreated()->json('data');
        $transfer = $this->postJson('/api/v1/stock-transfers/'.$transfer['id'].'/transition', ['action' => 'dispatch', 'version' => $transfer['version']])->assertOk()->assertJsonPath('data.status', 'in_transit')->json('data');
        $this->postJson('/api/v1/stock-transfers/'.$transfer['id'].'/transition', ['action' => 'receive', 'version' => $transfer['version']])->assertOk()->assertJsonPath('data.status', 'received');
        $this->getJson('/api/v1/stock-transfers?id='.$transfer['id'])->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id',$transfer['id']);
        $balances = $this->getJson('/api/v1/inventory?product_id='.$product['id'])->assertOk()->json('data');
        $this->assertSame(2, collect($balances)->where('location_id', $receiving['id'])->value('on_hand'));
        $this->assertSame(3, collect($balances)->where('location_id', $default['id'])->value('on_hand'));
        $this->assertDatabaseCount('stock_movements', 4); // receipt, return, transfer out and transfer in

        // Ordinary file and receiving permissions must not expose supplier purchase prices.
        $operator = User::factory()->create(['password' => 'TestingPassword123!']);
        ShopMembership::create(['shop_id' => $file['shop_id'], 'user_id' => $operator->id, 'role_id' => Role::where('name', 'operator_warehouse')->value('id'), 'permission_overrides' => ['files.read' => true, 'files.write' => true]]);
        Auth::forgetGuards();
        $this->postJson('/api/v1/auth/login', ['email' => $operator->email, 'password' => 'TestingPassword123!'])->assertOk();
        Auth::forgetGuards();
        $this->getJson('/api/v1/documents')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/documents/'.$fileId)->assertForbidden();
        $this->getJson('/api/v1/documents/'.$fileId.'/preview')->assertForbidden();
        $this->getJson('/api/v1/private-files/'.$fileId)->assertForbidden();
        $this->postJson($receiptUrl, $original)->assertForbidden();
    }
    public function test_purchase_order_document_draft_edit_preserves_number_inventory_payables_and_permissions(): void
    {
        $product=$this->product();
        $supplier=$this->postJson('/api/v1/suppliers',['code'=>'DOCSUP','name'=>'Document supplier','kind'=>'supplier','vat_number'=>'IT12345678901','address'=>'Via Test 1','active'=>true])->assertCreated()->json('data');
        $location=$this->getJson('/api/v1/stock-locations')->assertOk()->json('data.0');
        $data=['supplier_id'=>$supplier['id'],'location_id'=>$location['id'],'document_on'=>'2026-12-23',
            'expected_on'=>'2026-12-28','company_identity'=>['vat_number'=>'IT98765432109','tax_code'=>null],
            'payment_method'=>'bank_transfer','payment_terms'=>'30 days','payment_due_on'=>'2027-01-22','notes'=>'Synthetic draft',
            'creation_key'=>(string)Str::uuid(),'items'=>[['product_id'=>$product['id'],'quantity'=>3,'unit_cost'=>'10.25','description'=>'Three lenses','vat_basis_points'=>2200]]];
        $po=$this->postJson('/api/v1/purchase-orders',$data)->assertCreated()
            ->assertJsonPath('data.status','draft')->assertJsonPath('data.document_on','2026-12-23')
            ->assertJsonPath('data.company_snapshot.vat_number','IT98765432109')
            ->assertJsonPath('data.supplier_snapshot.vat_number','IT12345678901')
            ->assertJsonPath('data.net_minor',3075)->assertJsonPath('data.vat_minor',677)
            ->assertJsonPath('data.gross_minor',3752)->assertJsonPath('data.payment_due_on','2027-01-22')->json('data');
        $url='/api/v1/purchase-orders/'.$po['id'];
        $this->postJson('/api/v1/purchase-orders',$data)->assertCreated()->assertJsonPath('data.id',$po['id']);
        $edit=$data;unset($edit['creation_key']);$edit['version']=$po['version'];$edit['items'][0]['quantity']=4;$edit['items'][0]['description']='Four lenses';
        $edited=$this->patchJson($url,$edit)->assertOk()->assertJsonPath('data.number',$po['number'])->assertJsonPath('data.status','draft')
            ->assertJsonPath('data.items.0.id',$po['items'][0]['id'])->assertJsonPath('data.items.0.description','Four lenses')
            ->assertJsonPath('data.net_minor',4100)->assertJsonPath('data.vat_minor',902)->assertJsonPath('data.gross_minor',5002)->json('data');
        $this->patchJson($url,$edit)->assertConflict();
        $this->assertDatabaseCount('stock_movements',0);
        $this->assertDatabaseCount('payables',0);
        $this->assertDatabaseCount('cash_movements',0);
        $this->assertDatabaseHas('audit_events',['action'=>'purchase_order.updated','subject_id'=>$po['id']]);
        $edit['version']=$edited['version'];
        $bad=$edit;$bad['payment_due_on']='2026-12-22';
        $this->patchJson($url,$bad)->assertUnprocessable();
        $posted=$this->postJson($url.'/transition',['action'=>'order','version'=>$edited['version']])->assertOk()->json('data');
        $edit['version']=$posted['version'];
        $this->patchJson($url,$edit)->assertConflict();

        $shopId=ShopMembership::where('user_id',$this->owner->id)->value('shop_id');
        $operator=User::factory()->create(['password'=>'TestingPassword123!']);
        ShopMembership::create(['shop_id'=>$shopId,'user_id'=>$operator->id,'role_id'=>Role::where('name','operator_warehouse')->value('id'),
            'permission_overrides'=>['procurement.read'=>true,'procurement.write'=>true,'procurement.edit'=>true,'financial.cost'=>false,'financial.accounting'=>false]]);
        Auth::forgetGuards();$this->postJson('/api/v1/auth/login',['email'=>$operator->email,'password'=>'TestingPassword123!'])->assertOk();
        Auth::forgetGuards();
        $this->getJson($url)->assertOk()->assertJsonMissingPath('data.gross_minor')->assertJsonMissingPath('data.items.0.net_minor')->assertJsonMissingPath('data.payment_due_on');
        $this->patchJson($url,$edit)->assertForbidden();
        $other=User::factory()->create(['password'=>'TestingPassword123!']);
        $otherShop=new Shop(['name'=>'Other shop']);$otherShop->status='active';$otherShop->save();
        ShopMembership::create(['shop_id'=>$otherShop->id,'user_id'=>$other->id,'role_id'=>Role::where('name','owner')->value('id')]);
        Auth::forgetGuards();$this->postJson('/api/v1/auth/login',['email'=>$other->email,'password'=>'TestingPassword123!'])->assertOk();
        Auth::forgetGuards();
        $this->getJson($url)->assertNotFound();
        $this->patchJson($url,$edit)->assertNotFound();
    }

}
