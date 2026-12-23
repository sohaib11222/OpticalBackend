<?php
namespace Tests\Feature;

use App\Models\{Role,Shop,ShopMembership,User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Auth,DB};
use Illuminate\Support\Str;
use Tests\TestCase;

class SupplierDeliveryWorkflowTest extends TestCase
{
    use RefreshDatabase;
    private string $url='/api/v1/administration/supplier-deliveries';
    private User $owner;
    private int $shopId;
    private int $supplier;
    private int $location;
    private int $product;
    private function key(): string { return (string)Str::uuid(); }
    protected function setUp(): void
    {
        parent::setUp();
        $this->owner=User::factory()->create(['password'=>'TestingPassword123!']);
        $shop=Shop::create(['name'=>'DDT test']); $shop->status='active'; $shop->save(); $this->shopId=$shop->id;
        ShopMembership::create(['shop_id'=>$shop->id,'user_id'=>$this->owner->id,'role_id'=>Role::where('name','owner')->value('id')]);
        $this->login($this->owner);
        $settings=$this->getJson('/api/v1/shop/settings')->json('data.shop');
        $this->patchJson('/api/v1/shop/settings',['name'=>'DDT test','currency'=>'EUR','stock_location'=>'Main warehouse','settings_version'=>$settings['settings_version'],'notification_preferences'=>['stock'=>true,'orders'=>true,'imports'=>true,'agenda'=>true]])->assertOk();
        $category=$this->postJson('/api/v1/product-categories',['name'=>'Lenses','status'=>'active'])->assertCreated()->json('data.id');
        $this->product=$this->postJson('/api/v1/products',['name'=>'DDT Lens','sku'=>'DDT-LENS','brand'=>'Sample','model'=>'Monthly','color'=>'Clear','category_id'=>$category,'price'=>'20.00','cost'=>'5.00','low_stock_threshold'=>0,'initial_quantity'=>0,'creation_key'=>$this->key()])->assertCreated()->json('data.id');
        $this->supplier=$this->postJson('/api/v1/suppliers',['code'=>'SUP','name'=>'Supplier','kind'=>'supplier','active'=>true])->assertCreated()->json('data.id');
        $this->location=$this->getJson('/api/v1/stock-locations')->assertOk()->json('data.0.id');
    }
    private function login(User $u):void { Auth::forgetGuards(); $this->postJson('/api/v1/auth/login',['email'=>$u->email,'password'=>'TestingPassword123!'])->assertOk(); Auth::forgetGuards(); }
    private function draft(string $number='DDT-1'): array
    {
        return ['supplier_id'=>$this->supplier,'number'=>$number,'document_date'=>'2026-01-01','received_on'=>'2026-01-02','location_id'=>$this->location,'creation_key'=>$this->key(),'notes'=>'Test receiving','lines'=>[['product_id'=>$this->product,'quantity'=>3,'lot_number'=>'LOT-A','expires_on'=>'2028-01-01','unit_cost'=>'5.00','vat_basis_points'=>2200],['product_id'=>$this->product,'quantity'=>2,'lot_number'=>'LOT-B','expires_on'=>'2028-02-01','unit_cost'=>'6.00','vat_basis_points'=>2200]]];
    }
    public function test_direct_receipt_multiple_lots_retries_correction_and_tenant_permissions():void
    {
        $draft=$this->draft();
        $delivery=$this->postJson($this->url,$draft)->assertCreated()->assertJsonPath('data.status','draft')->assertJsonPath('data.net_minor',2700)->assertJsonPath('data.vat_minor',594)->json('data');
        $this->assertDatabaseCount('stock_movements',0);
        $this->postJson($this->url,$draft)->assertCreated()->assertJsonPath('data.id',$delivery['id']);
        $this->postJson($this->url,$this->draft(' ddt-1 '))->assertUnprocessable();
        $confirm=['version'=>$delivery['version'],'creation_key'=>$this->key()];
        $id=$delivery['id'];
        $delivery=$this->postJson($this->url.'/'.$id.'/confirm',$confirm)->assertOk()->assertJsonPath('data.status','confirmed')->json('data');
        $this->postJson($this->url.'/'.$id.'/confirm',$confirm)->assertOk();
        $this->postJson($this->url.'/'.$id.'/confirm',array_replace($confirm,['creation_key'=>$this->key()]))->assertConflict();
        $this->assertDatabaseCount('stock_movements',2);
        $this->assertDatabaseHas('stock_balances',['product_id'=>$this->product,'on_hand'=>5]);
        $this->assertDatabaseHas('inventory_batches',['lot_number'=>'LOT-A','quantity_on_hand'=>3]);
        $this->assertDatabaseHas('inventory_batches',['lot_number'=>'LOT-B','quantity_on_hand'=>2]);
        $this->putJson($this->url.'/'.$id,['version'=>$delivery['version'],'number'=>'Other'])->assertUnprocessable();
        $delivery=$this->putJson($this->url.'/'.$id,['version'=>$delivery['version'],'notes'=>'Metadata only'])->assertOk()->assertJsonPath('data.notes','Metadata only')->json('data');
        $correction=['version'=>$delivery['version'],'creation_key'=>$this->key(),'reason'=>'Damaged stock','items'=>[['id'=>$delivery['lines'][0]['id'],'quantity'=>1]]];
        $this->postJson($this->url.'/'.$id.'/correct',$correction)->assertOk()->assertJsonPath('data.status','corrected')->assertJsonPath('data.lines.0.returned_quantity',1)->assertJsonPath('data.net_minor',2200);
        $this->postJson($this->url.'/'.$id.'/correct',$correction)->assertOk();
        $this->assertDatabaseCount('stock_movements',3);
        $this->assertDatabaseHas('stock_balances',['product_id'=>$this->product,'on_hand'=>4]);
        $this->getJson($this->url.'?billing_status=to_invoice')->assertOk()->assertJsonPath('summary.confirmed_quantity',4)->assertJsonPath('summary.to_invoice_count',1)->assertJsonPath('summary.estimated_to_invoice_minor',2684);
        $this->getJson($this->url.'/options?search=DDT-LENS')->assertOk()->assertJsonPath('data.products.0.id',$this->product);
        // Exercise the true finance workflow, then verify a later physical return
        // preserves the real invoice, allocated COD advance and cash outflow.
        $advance=$this->postJson('/api/v1/administration/supplier-advances',['delivery_id'=>$id,'amount_minor'=>500,'paid_on'=>'2026-01-02','method'=>'cash_on_delivery','settlement_channel'=>'cash','reference'=>'COD-1','creation_key'=>$this->key()])->assertCreated()->json('data.id');
        $invoiceData=$this->postJson('/api/v1/administration/supplier-invoices',['supplier_id'=>$this->supplier,'number'=>'INV-1','invoice_date'=>'2026-01-03','delivery_ids'=>[$id],'vat_rows'=>[['net_minor'=>2200,'vat_basis_points'=>2200]],'installments'=>[['due_on'=>'2026-02-03','amount_minor'=>2684,'method'=>'bank_transfer']],'creation_key'=>$this->key()])->assertCreated()->json('data');
        $invoice=$invoiceData['id'];
        $this->postJson('/api/v1/administration/supplier-invoices/'.$invoice.'/confirm',['version'=>$invoiceData['version'],'creation_key'=>$this->key()])->assertOk();
        $delivery=$this->getJson($this->url.'/'.$id)->assertOk()->assertJsonPath('data.invoice_id',$invoice)->assertJsonPath('data.advance_allocated_minor',500)->json('data');
        $this->postJson($this->url.'/'.$id.'/correct',['version'=>$delivery['version'],'creation_key'=>$this->key(),'reason'=>'Physical goods returned; separate credit review','items'=>[['id'=>$delivery['lines'][0]['id'],'quantity'=>2],['id'=>$delivery['lines'][1]['id'],'quantity'=>2]]])->assertOk()->assertJsonPath('data.status','reversed')->assertJsonPath('data.invoice_id',$invoice)->assertJsonPath('data.billing_status','billed');
        $this->assertDatabaseHas('supplier_invoices',['id'=>$invoice,'gross_minor'=>2684]);
        $this->assertDatabaseHas('supplier_advances',['id'=>$advance,'amount_minor'=>500,'allocated_minor'=>500]);
        $this->assertDatabaseCount('cash_movements',1);
        $this->assertDatabaseHas('stock_balances',['product_id'=>$this->product,'on_hand'=>0]);
        $this->getJson($this->url.'?billing_status=billed')->assertOk()->assertJsonPath('summary.billed_count',1)->assertJsonPath('data.0.status','reversed');
        $warehouse=User::factory()->create(['password'=>'TestingPassword123!']);
        ShopMembership::create(['shop_id'=>$this->shopId,'user_id'=>$warehouse->id,'role_id'=>Role::where('name','operator_warehouse')->value('id')]);
        $this->login($warehouse);
        $this->getJson($this->url.'/'.$id)->assertOk()->assertJsonMissingPath('data.net_minor')->assertJsonMissingPath('data.lines.0.unit_cost_minor')->assertJsonMissingPath('data.invoice_id');
        $this->postJson($this->url,$this->draft('NO-COST'))->assertForbidden();
        $this->postJson($this->url.'/'.$id.'/correct',$correction)->assertForbidden();
        $other=Shop::create(['name'=>'Other']); $other->status='active';$other->save();
        $otherUser=User::factory()->create(['password'=>'TestingPassword123!']);
        ShopMembership::create(['shop_id'=>$other->id,'user_id'=>$otherUser->id,'role_id'=>Role::where('name','owner')->value('id')]);
        $this->login($otherUser);
        $this->getJson($this->url.'/'.$id)->assertNotFound();
    }
    public function test_numbered_po_receipt_links_to_one_delivery_ledger_and_retries():void
    {
        $po=$this->postJson('/api/v1/purchase-orders',['supplier_id'=>$this->supplier,'location_id'=>$this->location,'creation_key'=>$this->key(),'items'=>[['product_id'=>$this->product,'quantity'=>10,'unit_cost'=>'5.50']]])->assertCreated()->json('data');
        $po=$this->postJson('/api/v1/purchase-orders/'.$po['id'].'/transition',['action'=>'order','version'=>$po['version']])->assertOk()->json('data');
        $rec=['version'=>$po['version'],'creation_key'=>$this->key(),'ddt'=>['number'=>'PO-DDT','document_date'=>'2026-01-01','received_on'=>'2026-01-02'],'items'=>[['id'=>$po['items'][0]['id'],'quantity'=>4,'lot_number'=>'PO-LOT']]];
        $url='/api/v1/purchase-orders/'.$po['id'].'/receive';
        $this->postJson($url,$rec)->assertOk()->assertJsonPath('data.items.0.received_quantity',4);
        $this->postJson($url,$rec)->assertOk()->assertJsonPath('data.items.0.received_quantity',4);
        $legacy=$rec; unset($legacy['ddt']);
        $this->postJson($url,$legacy)->assertOk()->assertJsonPath('data.items.0.received_quantity',4);
        $this->assertDatabaseCount('stock_movements',1);
        $this->assertDatabaseHas('supplier_deliveries',['purchase_order_id'=>$po['id'],'status'=>'confirmed','number'=>'PO-DDT']);
        $this->assertDatabaseHas('stock_balances',['product_id'=>$this->product,'on_hand'=>4]);
        $po=$this->getJson('/api/v1/purchase-orders/'.$po['id'])->assertOk()->json('data');
        $draft=$this->draft('DDT-SELECTED');
        $draft['purchase_order_id']=$po['id'];
        $draft['lines']=[['product_id'=>$this->product,'purchase_order_item_id'=>$po['items'][0]['id'],'quantity'=>3,'lot_number'=>'PO-SELECTED']];
        $selected=$this->postJson($this->url,$draft)->assertCreated()->json('data');
        $this->postJson($this->url.'/'.$selected['id'].'/confirm',['version'=>$selected['version'],'creation_key'=>$rec['creation_key']])->assertConflict();
        $rec2=['version'=>$po['version'],'creation_key'=>$this->key(),'delivery_id'=>$selected['id'],'delivery_version'=>$selected['version'],'items'=>[['id'=>$po['items'][0]['id'],'quantity'=>3,'lot_number'=>'PO-SELECTED']]];
        $this->postJson($url,$rec2)->assertOk()->assertJsonPath('data.items.0.received_quantity',7);
        $this->postJson($url,$rec2)->assertOk()->assertJsonPath('data.items.0.received_quantity',7);
        $this->assertDatabaseCount('stock_movements',2);
        $this->assertDatabaseHas('stock_balances',['product_id'=>$this->product,'on_hand'=>7]);
    }

    public function test_declared_quantity_discrepancy_must_be_authorized_reasoned_and_idempotent():void
    {
        $payload=$this->draft('DDT-DISCREPANCY');
        $payload['declared_quantity']=2;
        $payload['lines'][0]['quantity']=4;
        $this->postJson($this->url,array_replace($payload,['declared_quantity'=>-1]))->assertUnprocessable();
        $this->postJson($this->url,array_replace($payload,['discrepancy_reason'=>'Unverified']))->assertUnprocessable();
        $draft=$this->postJson($this->url,$payload)->assertCreated()->assertJsonPath('data.declared_quantity',2)
            ->assertJsonPath('data.quantity_total',6)->assertJsonPath('data.discrepancy_reason',null)->json('data');
        $this->assertDatabaseCount('stock_movements',0);
        $this->assertDatabaseHas('stock_balances',['product_id'=>$this->product,'on_hand'=>0]);
        $edit=$payload; unset($edit['creation_key'],$edit['declared_quantity']); $edit['version']=$draft['version'];
        $draft=$this->putJson($this->url.'/'.$draft['id'],$edit)->assertOk()->assertJsonPath('data.declared_quantity',2)->json('data');
        $id=$draft['id']; $confirm=['version'=>$draft['version'],'creation_key'=>$this->key()];
        $this->postJson($this->url.'/'.$id.'/confirm',$confirm)->assertUnprocessable();
        $this->postJson($this->url.'/'.$id.'/confirm',$confirm+['discrepancy_reason'=>'  '])->assertUnprocessable();
        $this->postJson($this->url.'/'.$id.'/confirm',array_replace($confirm,['version'=>$draft['version']-1,'discrepancy_reason'=>'Six pieces counted']))->assertConflict();
        $this->assertDatabaseCount('stock_movements',0);
        $u=User::factory()->create(['password'=>'TestingPassword123!']);
        ShopMembership::create(['shop_id'=>$this->shopId,'user_id'=>$u->id,'role_id'=>Role::where('name','operator_warehouse')->value('id'),'permission_overrides'=>['procurement.receive'=>false]]);
        $this->login($u);
        $this->postJson($this->url.'/'.$id.'/confirm',$confirm+['discrepancy_reason'=>'Six pieces counted'])->assertForbidden();
        $this->assertDatabaseCount('stock_movements',0);
        $warehouse=User::factory()->create(['password'=>'TestingPassword123!']);
        ShopMembership::create(['shop_id'=>$this->shopId,'user_id'=>$warehouse->id,'role_id'=>Role::where('name','operator_warehouse')->value('id')]);
        $this->login($warehouse);
        $confirmed=$this->postJson($this->url.'/'.$id.'/confirm',$confirm+['discrepancy_reason'=>'Six pieces counted against printed two'])->assertOk()
            ->assertJsonPath('data.status','confirmed')->assertJsonPath('data.confirmed_by',$warehouse->id)->assertJsonPath('data.declared_quantity',2)
            ->assertJsonPath('data.quantity_total',6)->assertJsonPath('data.discrepancy_reason','Six pieces counted against printed two')->json('data');
        $this->postJson($this->url.'/'.$id.'/confirm',$confirm+['discrepancy_reason'=>'Six pieces counted against printed two'])->assertOk();
        $this->postJson($this->url.'/'.$id.'/confirm',$confirm+['discrepancy_reason'=>'Different explanation'])->assertConflict();
        $this->postJson($this->url.'/'.$id.'/confirm',$confirm)->assertConflict();
        $this->assertDatabaseCount('stock_movements',2);
        $this->assertDatabaseHas('stock_balances',['product_id'=>$this->product,'on_hand'=>6]);
        $this->assertDatabaseHas('audit_events',['shop_id'=>$this->shopId,'action'=>'supplier_delivery.discrepancy_confirmed','subject_id'=>$id,'actor_id'=>$warehouse->id]);
        $this->assertSame(1,DB::table('audit_events')->where('shop_id',$this->shopId)->where('subject_type','supplier_delivery')->where('subject_id',$id)->where('action','supplier_delivery.discrepancy_confirmed')->count());
        $this->putJson($this->url.'/'.$id,['version'=>$confirmed['version'],'declared_quantity'=>6])->assertUnprocessable();
        $this->putJson($this->url.'/'.$id,['version'=>$confirmed['version'],'discrepancy_reason'=>'Another explanation'])->assertUnprocessable();
        $this->getJson($this->url.'/'.$id)->assertOk()->assertJsonPath('data.discrepancy_reason','Six pieces counted against printed two');
        $this->getJson($this->url.'/options?search=DDT-LENS&location_id='.$this->location)->assertOk()
            ->assertJsonPath('data.products.0.on_hand',6)->assertJsonPath('data.products.0.stock_minimum',0)
            ->assertJsonMissingPath('data.products.0.cost_minor')->assertJsonMissingPath('data.products.0.average_cost_minor');
        $this->getJson($this->url.'/options?search=DDT-LENS&location_id=999999')->assertNotFound();
        $reader=User::factory()->create(['password'=>'TestingPassword123!']);
        ShopMembership::create(['shop_id'=>$this->shopId,'user_id'=>$reader->id,'role_id'=>Role::where('name','operator_warehouse')->value('id'),'permission_overrides'=>['stock.read'=>false]]);
        $this->login($reader);
        $this->getJson($this->url.'/options?search=DDT-LENS')->assertOk()->assertJsonMissingPath('data.products.0.on_hand')
            ->assertJsonMissingPath('data.products.0.stock_minimum')->assertJsonMissingPath('data.products.0.low_stock_threshold');
    }

    public function test_matching_or_legacy_declared_pieces_and_po_link_keep_existing_posting_safeguards():void
    {
        $draft=$this->postJson($this->url,$this->draft('MATCH')+['declared_quantity'=>5])->assertCreated()->json('data');
        $confirm=['version'=>$draft['version'],'creation_key'=>$this->key()];
        $this->postJson($this->url.'/'.$draft['id'].'/confirm',$confirm+['discrepancy_reason'=>'Not a discrepancy'])->assertUnprocessable();
        $this->postJson($this->url.'/'.$draft['id'].'/confirm',$confirm)->assertOk()->assertJsonPath('data.discrepancy_reason',null);
        $po=$this->postJson('/api/v1/purchase-orders',['supplier_id'=>$this->supplier,'location_id'=>$this->location,'creation_key'=>$this->key(),'items'=>[['product_id'=>$this->product,'quantity'=>10,'unit_cost'=>'5.50']]])->assertCreated()->json('data');
        $po=$this->postJson('/api/v1/purchase-orders/'.$po['id'].'/transition',['action'=>'order','version'=>$po['version']])->assertOk()->json('data');
        $data=$this->draft('PO-COUNT');
        $data['purchase_order_id']=$po['id']; $data['declared_quantity']=2;
        $data['lines']=[['product_id'=>$this->product,'purchase_order_item_id'=>$po['items'][0]['id'],'quantity'=>6,'lot_number'=>'PO-MISMATCH']];
        $delivery=$this->postJson($this->url,$data)->assertCreated()->json('data');
        $poReceipt=['version'=>$po['version'],'creation_key'=>$this->key(),'delivery_id'=>$delivery['id'],'delivery_version'=>$delivery['version'],'items'=>[['id'=>$po['items'][0]['id'],'quantity'=>6,'lot_number'=>'PO-MISMATCH']]];
        $this->postJson('/api/v1/purchase-orders/'.$po['id'].'/receive',$poReceipt)->assertUnprocessable();
        $this->assertDatabaseCount('stock_movements',2);
        $this->postJson($this->url.'/'.$delivery['id'].'/confirm',['version'=>$delivery['version'],'creation_key'=>$this->key(),'discrepancy_reason'=>'Counted six items'])->assertOk();
        $this->assertDatabaseCount('stock_movements',3);
        $this->assertDatabaseHas('stock_balances',['product_id'=>$this->product,'on_hand'=>11]);
        $this->getJson('/api/v1/purchase-orders/'.$po['id'])->assertOk()->assertJsonPath('data.items.0.received_quantity',6);
    }

    public function test_receipt_dates_follow_shop_calendar_at_midnight():void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2027-01-10 23:30:00','UTC'));
        try {
            DB::table('shops')->where('id',$this->shopId)->update(['timezone'=>'Europe/Rome']);
            $this->login($this->owner);
            $draft=$this->draft('MIDNIGHT-DDT');
            $draft['document_date']='2027-01-11';
            $draft['received_on']='2027-01-11';
            $delivery=$this->postJson($this->url,$draft)->assertCreated()->json('data');
            $this->postJson($this->url,array_replace($draft,['number'=>'FUTURE','creation_key'=>$this->key(),'received_on'=>'2027-01-12']))->assertUnprocessable();
            $po=$this->postJson('/api/v1/purchase-orders',['supplier_id'=>$this->supplier,'location_id'=>$this->location,'creation_key'=>$this->key(),'items'=>[['product_id'=>$this->product,'quantity'=>2,'unit_cost'=>'5.00']]])->assertCreated()->json('data');
            $po=$this->postJson('/api/v1/purchase-orders/'.$po['id'].'/transition',['action'=>'order','version'=>$po['version']])->assertOk()->json('data');
            $receipt=['version'=>$po['version'],'creation_key'=>$this->key(),'ddt'=>['number'=>'MIDNIGHT-PO','document_date'=>'2027-01-11','received_on'=>'2027-01-11'],'items'=>[['id'=>$po['items'][0]['id'],'quantity'=>1,'lot_number'=>'MIDNIGHT-LOT']]];
            $this->postJson('/api/v1/purchase-orders/'.$po['id'].'/receive',$receipt)->assertOk()->assertJsonPath('data.items.0.received_quantity',1);
            $this->assertSame('2027-01-11',substr((string)DB::table('supplier_deliveries')->where('shop_id',$this->shopId)->where('number','MIDNIGHT-PO')->value('received_on'),0,10));
            $this->assertSame('2027-01-11',substr((string)$delivery['received_on'],0,10));
        } finally { $this->travelBack(); }
    }
}
