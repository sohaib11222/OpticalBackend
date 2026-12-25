<?php

namespace Tests\Feature;

use App\Models\{Role,Shop,ShopMembership,User,VistaConnection};
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Auth,DB,Http};
use Illuminate\Support\Str;
use Tests\TestCase;

final class InternalWarehouseReceivingTest extends TestCase
{
    use RefreshDatabase;
    private User $owner;
    private Shop $shop;
    private int $supplier;
    private int $location;
    private int $product;
    private int $wrong;
    private array $order;
    private string $url='/api/v1/internal-warehouse/orders/91/receiving';

    private function uuid(): string { return (string)Str::uuid(); }

    protected function setUp(): void
    {
        parent::setUp();
        config(['vista.enabled'=>true,'vista.base_url'=>'http://127.0.0.1:8200','vista.client_secret'=>str_repeat('s',48),'vista.redirect_uri'=>config('optical.shop_url').'/auth/vista/callback']);
        Http::preventStrayRequests();
        $this->shop=Shop::create(['name'=>'Receipt test shop']); $this->shop->status='active';$this->shop->save();
        $this->owner=User::factory()->create(['password'=>'TestingPassword123!']);
        $member=ShopMembership::create(['shop_id'=>$this->shop->id,'user_id'=>$this->owner->id,'role_id'=>Role::where('name','owner')->value('id'),'status'=>'active']);
        $this->login($this->owner);
        $settings=$this->getJson('/api/v1/shop/settings')->assertOk()->json('data.shop');
        $this->patchJson('/api/v1/shop/settings',['name'=>'Receipt test shop','currency'=>'EUR','stock_location'=>'Main warehouse','settings_version'=>$settings['settings_version'],'notification_preferences'=>['stock'=>true,'orders'=>true,'imports'=>true,'agenda'=>true]])->assertOk();
        $category=$this->postJson('/api/v1/product-categories',['name'=>'Frames','status'=>'active'])->assertCreated()->json('data.id');
        $data=['name'=>'Test Acetate Frame','sku'=>'WH-RECEIVE-1','brand'=>'Test Maker','model'=>'Sample Frame','color'=>'Black','warehouse_category'=>'optical_frames','warehouse_attributes'=>['frame_size'=>'52','bridge_size'=>'18','temple_length'=>'145'],'category_id'=>$category,'price'=>'45.00','cost'=>'5.00','low_stock_threshold'=>0,'initial_quantity'=>0,'creation_key'=>$this->uuid()];
        $this->product=$this->postJson('/api/v1/products',$data)->assertCreated()->json('data.id');
        $this->wrong=$this->postJson('/api/v1/products',array_replace($data,['sku'=>'WRONG-FRAME','color'=>'Blue','creation_key'=>$this->uuid()]))->assertCreated()->json('data.id');
        $this->supplier=$this->postJson('/api/v1/suppliers',['code'=>'VISTA-TEST','name'=>'Actual test supplier','kind'=>'supplier','active'=>true])->assertCreated()->json('data.id');
        $this->location=$this->getJson('/api/v1/stock-locations')->assertOk()->json('data.0.id');
        app(TenantContext::class)->set($member->fresh(['role','shop','user']));
        VistaConnection::create(['provider'=>'http://127.0.0.1:8200','subject'=>'41','store_id'=>'12','store_name'=>'Vista test seller','user_id'=>$this->owner->id,'access_token'=>'vos_'.str_repeat('a',64),'expires_at'=>now()->addDay(),'status'=>'connected','access_mode'=>'vista360']);
        app(TenantContext::class)->clear();
        $this->order=[
            'id'=>91,'order_number'=>'WH-TEST-91','seller_id'=>41,'store_id'=>12,'status'=>'delivered','payment_status'=>'paid','currency'=>'EUR',
            'subtotal'=>'36.00','shipping_fee'=>'2.50','total'=>'38.50','paid_at'=>now()->subDay()->toIso8601String(),'delivered_at'=>now()->toIso8601String(),
            'items'=>[['id'=>991,'warehouse_product_id'=>101,'sku'=>'WH-RECEIVE-1','product_name'=>'Acetate test frame','quantity'=>3,'unit_price'=>'12.00','line_total'=>'36.00',
                'product_snapshot'=>['category'=>['id'=>1,'name'=>'Eyeglasses','type'=>'eyeglasses'],'color'=>'Black','lens_size'=>'52mm','bridge_size'=>'18mm','temple_size'=>'145mm','details'=>[],'description'=>'Frame test','image_url'=>null]]],
        ];
        Http::fake(function($r) {
            if (str_ends_with($r->url(),'/subscription')) return Http::response(['data'=>[
                'active'=>true,'status'=>'active','subscription_id'=>'receipt-test','plan'=>['slug'=>'pro','name'=>'Pro'],
                'features'=>['crm.access','crm.products','crm.stock','crm.orders','crm.vista_publish','crm.internal_warehouse','crm.reports'],
                'starts_at'=>now()->subDay()->toIso8601String(),'expires_at'=>now()->addMonth()->toIso8601String(),'entitlement_version'=>1,
            ]]);
            if (str_ends_with($r->url(),'/warehouse/access')) return Http::response(['data'=>['eligible'=>true,'seller_id'=>41,'store_id'=>12,'currency'=>'EUR']]);
            if (str_ends_with($r->url(),'/warehouse/orders/91')) return Http::response(['data'=>$this->order]);
            if (str_ends_with(parse_url($r->url(),PHP_URL_PATH),'/warehouse/orders')) return Http::response(['data'=>['data'=>[$this->order],'total'=>1,'current_page'=>1,'last_page'=>1]]);
            return Http::response(['message'=>'not found'],404);
        });
    }
    private function login(User $user): void
    {
        Auth::forgetGuards();$this->postJson('/api/v1/auth/login',['email'=>$user->email,'password'=>'TestingPassword123!'])->assertOk();Auth::forgetGuards();
    }
    private function payload(int $quantity=1): array
    {
        return ['creation_key'=>$this->uuid(),'supplier_id'=>$this->supplier,'location_id'=>$this->location,'received_on'=>now()->toDateString(),
            'physical_confirmed'=>true,'evidence_reference'=>'Verified physical delivery '.Str::random(8),'lines'=>[[
                'order_item_id'=>991,'product_id'=>$this->product,'quantity'=>$quantity,'identity_confirmed'=>true,
                'unit_cost'=>'11.00','vat_basis_points'=>2200,
            ]]];
    }

    public function test_exact_receiving_partial_replay_and_existing_ledger_without_duplicate_debt():void
    {
        $this->getJson($this->url)->assertOk()->assertJsonPath('data.eligible',true)->assertJsonPath('data.lines.0.outstanding',3)->assertJsonPath('data.lines.0.candidates.0.id',$this->product);
        $this->assertDatabaseCount('stock_movements',0);
        $d=$this->payload(2);$d['document_number']='REAL-DDT-1';$d['document_date']=now()->toDateString();
        $first=$this->postJson($this->url,$d)->assertCreated()->assertJsonPath('data.source_type','supplier_delivery')->assertJsonPath('data.quantity_total',2)->json('data');
        $this->postJson($this->url,$d)->assertOk()->assertJsonPath('data.id',$first['id']);
        $changed=$d;$changed['lines'][0]['quantity']=1;$this->postJson($this->url,$changed)->assertConflict();
        $newKey=$d;$newKey['creation_key']=$this->uuid();$newKey['lines'][0]['quantity']=1;
        $this->postJson($this->url,$newKey)->assertConflict();
        $this->getJson($this->url)->assertOk()->assertJsonPath('data.lines.0.received',2)->assertJsonPath('data.lines.0.outstanding',1)->assertJsonPath('data.lines.0.mapping_status','mapped');
        $this->getJson('/api/v1/internal-warehouse/orders/91')->assertOk()->assertJsonPath('data.received_quantity',2)->assertJsonPath('data.outstanding_quantity',1);
        $this->getJson('/api/v1/internal-warehouse/orders')->assertOk()->assertJsonPath('data.data.0.received_quantity',2)->assertJsonPath('data.data.0.outstanding_quantity',1);
        $this->postJson($this->url,$this->payload(2))->assertUnprocessable();
        $this->assertDatabaseHas('stock_balances',['product_id'=>$this->product,'on_hand'=>2,'reserved'=>0]);
        $second=$this->postJson($this->url,$this->payload())->assertCreated()->assertJsonPath('data.source_type','purchase_order')->assertJsonPath('data.quantity_total',1)->json('data');
        $this->getJson($this->url)->assertOk()->assertJsonPath('data.eligible',false)->assertJsonPath('data.lines.0.received',3)->assertJsonPath('data.lines.0.outstanding',0);
        $this->assertDatabaseCount('vista_warehouse_receipts',2);
        $this->assertDatabaseCount('vista_warehouse_receipt_lines',2);
        $this->assertDatabaseCount('vista_warehouse_product_links',1);
        $this->assertDatabaseCount('stock_movements',2);
        $this->assertDatabaseCount('payables',0);
        $this->assertDatabaseCount('supplier_invoices',0);
        $this->assertDatabaseCount('cash_movements',0);
        $this->assertDatabaseHas('stock_balances',['product_id'=>$this->product,'on_hand'=>3]);
        $this->assertDatabaseHas('products',['id'=>$this->product,'price_minor'=>4500,'cost_minor'=>1100,'average_cost_minor'=>1100,'status'=>'draft']);
        $this->getJson('/api/v1/internal-warehouse/receipts')->assertOk()->assertJsonPath('total',2);
        $this->getJson('/api/v1/internal-warehouse/receipts/'.$first['id'])->assertOk()->assertJsonPath('data.lines.0.quantity',2)->assertJsonPath('data.lines.0.unit_cost_minor',1100);
        $delivery=$this->getJson('/api/v1/administration/supplier-deliveries/'.$first['source_id'])->assertOk()->assertJsonPath('data.billing_status','paid_externally')->json('data');
        $this->getJson('/api/v1/administration/supplier-deliveries?billing_status=to_invoice')->assertOk()->assertJsonPath('total',0);
        $this->getJson('/api/v1/administration/supplier-deliveries?billing_status=paid_externally')->assertOk()->assertJsonPath('total',1);
        $this->getJson('/api/v1/administration/supplier-invoice-options')->assertOk()->assertJsonPath('data.deliveries',[]);
        $this->postJson('/api/v1/administration/supplier-advances',['delivery_id'=>$first['source_id'],'amount_minor'=>500,'paid_on'=>now()->toDateString(),'method'=>'cash_on_delivery','settlement_channel'=>'cash','reference'=>'Duplicate test','creation_key'=>$this->uuid()])->assertConflict();
        $this->postJson('/api/v1/administration/supplier-invoices',['supplier_id'=>$this->supplier,'number'=>'DUP-VW','invoice_date'=>now()->toDateString(),'delivery_ids'=>[$first['source_id']],'vat_rows'=>[['net_minor'=>2200,'vat_basis_points'=>2200]],'installments'=>[['due_on'=>now()->addMonth()->toDateString(),'amount_minor'=>2684,'method'=>'bank_transfer']],'creation_key'=>$this->uuid()])->assertConflict();
        $this->postJson('/api/v1/administration/payables',['supplier_id'=>$this->supplier,'purchase_order_id'=>$second['source_id'],'reference'=>'Vista paid duplicate','amount'=>'11.00','due_on'=>now()->addMonth()->toDateString(),'creation_key'=>$this->uuid()])->assertConflict();
        $this->postJson('/api/v1/administration/supplier-deliveries/'.$first['source_id'].'/correct',['version'=>$delivery['version'],'creation_key'=>$this->uuid(),'reason'=>'Physical return confirmed; separate external settlement','items'=>[['id'=>$delivery['lines'][0]['id'],'quantity'=>1]]])->assertOk();
        $this->getJson($this->url)->assertOk()->assertJsonPath('data.lines.0.received',3)->assertJsonPath('data.lines.0.returned',1)->assertJsonPath('data.lines.0.outstanding',0);
        $this->getJson('/api/v1/internal-warehouse/receipts/'.$first['id'])->assertOk()->assertJsonPath('data.returned_quantity_total',1)->assertJsonPath('data.status','corrected');
        $this->assertDatabaseHas('stock_balances',['product_id'=>$this->product,'on_hand'=>2]);
    }

    public function test_reject_invalid_identity_unpaid_order_unverified_cost_vat_and_excess(): void
    {
        $d=$this->payload();$this->order['status']='shipped';
        $this->getJson($this->url)->assertOk()->assertJsonPath('data.eligible',false);
        $this->postJson($this->url,$d)->assertUnprocessable();
        $this->order['status']='delivered';$this->order['payment_status']='refunded';
        $this->postJson($this->url,$d)->assertUnprocessable();$this->order['payment_status']='paid';
        $wrong=$d;$wrong['lines'][0]['product_id']=$this->wrong;$wrong['lines'][0]['identity_reference']='Verified physical label';
        $this->postJson($this->url,$wrong)->assertUnprocessable();
        $unknown=$d;unset($unknown['lines'][0]['unit_cost']);$this->postJson($this->url,$unknown)->assertUnprocessable();
        $unknown=$d;$unknown['document_number']='REAL-DDT-2';$unknown['document_date']=now()->toDateString();unset($unknown['lines'][0]['vat_basis_points']);
        $this->postJson($this->url,$unknown)->assertUnprocessable();
        $out=$d;$out['lines'][0]['quantity']=4;$this->postJson($this->url,$out)->assertUnprocessable();
        $this->order['items'][0]['product_snapshot']['category']=null;
        $this->postJson($this->url,$d)->assertUnprocessable();
        $this->assertDatabaseCount('vista_warehouse_product_links',0);
        $this->assertDatabaseCount('vista_warehouse_receipts',0);
        $this->assertDatabaseCount('stock_movements',0);
        $this->assertDatabaseCount('purchase_orders',0);
        $this->assertDatabaseCount('supplier_deliveries',0);
    }

    public function test_different_key_same_evidence_and_changed_source_identity_are_blocked():void
    {
        $p=$this->payload();$this->postJson($this->url,$p)->assertCreated();
        $p['creation_key']=$this->uuid();$this->postJson($this->url,$p)->assertConflict();
        $this->order['items'][0]['product_snapshot']['color']='Brown';
        $this->postJson($this->url,$this->payload())->assertConflict();
        $this->assertDatabaseCount('vista_warehouse_receipts',1);
        $this->assertDatabaseCount('stock_movements',1);
    }

    public function test_zero_accepted_discrepancy_stays_outstanding_and_has_no_stock_or_money_effect():void
    {
        $url='/api/v1/internal-warehouse/orders/91/discrepancies';
        $issue=['creation_key'=>$this->uuid(),'order_item_id'=>991,'kind'=>'damaged','quantity'=>3,'note'=>'Boxes visibly crushed. Goods held, do not post stock.'];
        $id=$this->postJson($url,$issue)->assertCreated()->assertJsonPath('data.status','recorded_for_review')->json('data.id');
        $this->postJson($url,$issue)->assertCreated()->assertJsonPath('data.id',$id);
        $this->postJson($url,array_replace($issue,['quantity'=>2]))->assertConflict();
        $this->postJson($url,array_replace($issue,['creation_key'=>$this->uuid(),'quantity'=>4]))->assertUnprocessable();
        $this->getJson($this->url)->assertOk()->assertJsonPath('data.discrepancies.0.id',$id)->assertJsonPath('data.lines.0.received',0)->assertJsonPath('data.lines.0.outstanding',3);
        $this->assertDatabaseCount('vista_warehouse_receipt_issues',1);
        $this->assertDatabaseCount('vista_warehouse_receipts',0);
        $this->assertDatabaseCount('stock_movements',0);
        $this->assertDatabaseCount('payables',0);
        $this->assertDatabaseCount('cash_movements',0);
    }

    public function test_contact_lens_receipt_needs_actual_traceability_and_verification_of_unknown_powers():void
    {
        $category=$this->postJson('/api/v1/product-categories',['name'=>'Contact lens packs','status'=>'active'])->assertCreated()->json('data.id');
        $local=$this->postJson('/api/v1/products',[
            'name'=>'Monthly test contact pack','sku'=>'LENS-PACK-1','brand'=>'Maker','model'=>'Monthly Test','color'=>'Clear','material'=>'Hydrogel',
            'warehouse_category'=>'contact_lenses','warehouse_attributes'=>['base_curve'=>'8.6','diameter'=>'14.2','lenses_per_box'=>'6','sphere'=>'-1.25','replacement_frequency'=>'Monthly'],
            'category_id'=>$category,'price'=>'30.00','cost'=>'8.00','low_stock_threshold'=>0,'initial_quantity'=>0,'creation_key'=>$this->uuid(),
        ])->assertCreated()->json('data.id');
        $this->order['items'][0]=[
            'id'=>991,'warehouse_product_id'=>101,'sku'=>'LENS-PACK-1','product_name'=>'Monthly test contact pack','quantity'=>3,'unit_price'=>'12.00','line_total'=>'36.00',
            'product_snapshot'=>['category'=>['id'=>2,'name'=>'Contact lenses','type'=>'contact_lenses'],'details'=>[
                'brand'=>'Maker','material'=>'Hydrogel','replacement_frequency'=>'Monthly','pack_size'=>'6 lenses','base_curve'=>'8.60','diameter'=>'14.20','water_content'=>'55%',
            ],'description'=>'No prescription fields in source'],
        ];
        $p=$this->payload();$p['lines'][0]['product_id']=$local;
        $this->postJson($this->url,$p)->assertUnprocessable();
        $p['lines'][0]['identity_reference']='Physically verified same pack from label and purchase evidence, including power.';
        $this->postJson($this->url,$p)->assertUnprocessable();
        $p['lines'][0]['lot_number']='PHYSICAL-LOT-A';$p['lines'][0]['expires_on']=now()->addYear()->toDateString();
        $result=$this->postJson($this->url,$p)->assertCreated()->assertJsonPath('data.lines.0.lot_number','PHYSICAL-LOT-A')->assertJsonPath('data.lines.0.expires_on',$p['lines'][0]['expires_on'])->json('data');
        $next=$p;$next['creation_key']=$this->uuid();$next['evidence_reference']='Another physical delivery package';
        $this->postJson($this->url,$next)->assertUnprocessable();
        $this->assertDatabaseHas('inventory_batches',['lot_number'=>'PHYSICAL-LOT-A','quantity_on_hand'=>1,'product_id'=>$local]);
        $this->assertDatabaseCount('vista_warehouse_receipts',1);
        $this->assertDatabaseCount('stock_movements',1);
        $this->assertDatabaseHas('products',['id'=>$local,'price_minor'=>3000]);
    }

    public function test_receipt_permission_and_cross_shop_source_isolation():void
    {
        $id=$this->postJson($this->url,$this->payload())->assertCreated()->json('data.id');
        $this->order['seller_id']=42;
        $this->getJson($this->url)->assertStatus(503);
        $this->order['seller_id']=41;
        $user=User::factory()->create(['password'=>'TestingPassword123!']);
        ShopMembership::create(['shop_id'=>$this->shop->id,'user_id'=>$user->id,'role_id'=>Role::where('name','operator_cashier')->value('id'),'status'=>'active']);
        $this->postJson('/api/v1/auth/logout')->assertNoContent();$this->login($user);
        $this->getJson('/api/v1/internal-warehouse/receipts/'.$id)->assertForbidden();
        $this->postJson($this->url,$this->payload())->assertForbidden();
        $this->postJson('/api/v1/auth/logout')->assertNoContent();
        $other=Shop::create(['name'=>'Other shop']);$other->status='active';$other->save();
        $otherUser=User::factory()->create(['password'=>'TestingPassword123!']);
        ShopMembership::create(['shop_id'=>$other->id,'user_id'=>$otherUser->id,'role_id'=>Role::where('name','owner')->value('id'),'status'=>'active']);
        $this->login($otherUser);
        $this->getJson('/api/v1/internal-warehouse/receipts/'.$id)->assertForbidden();
        $this->assertDatabaseCount('vista_warehouse_receipts',1);
    }
}
