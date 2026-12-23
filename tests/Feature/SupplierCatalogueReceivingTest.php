<?php

namespace Tests\Feature;

use App\Models\{Role,Shop,ShopMembership,User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Auth,DB};
use Illuminate\Support\Str;
use Tests\TestCase;

class SupplierCatalogueReceivingTest extends TestCase
{
    use RefreshDatabase;
    private string $url='/api/v1/administration/supplier-deliveries';
    private User $owner;
    private int $shopId;
    private int $supplier;
    private int $location;
    private int $category;
    private int $import;
    private function key(): string { return (string)Str::uuid(); }

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner=User::factory()->create(['password'=>'TestingPassword123!']);
        $shop=Shop::create(['name'=>'Catalogue receiving']);$shop->status='active';$shop->save();$this->shopId=$shop->id;
        ShopMembership::create(['shop_id'=>$shop->id,'user_id'=>$this->owner->id,'role_id'=>Role::where('name','owner')->value('id')]);
        $this->login($this->owner);
        $settings=$this->getJson('/api/v1/shop/settings')->json('data.shop');
        $this->patchJson('/api/v1/shop/settings',['name'=>'Catalogue receiving','currency'=>'EUR','stock_location'=>'Main','settings_version'=>$settings['settings_version'],'notification_preferences'=>['stock'=>true,'orders'=>true,'imports'=>true,'agenda'=>true]])->assertOk();
        $this->category=$this->postJson('/api/v1/product-categories',['name'=>'Frames','status'=>'active'])->assertCreated()->json('data.id');
        $this->supplier=$this->postJson('/api/v1/suppliers',['code'=>'SUP','name'=>'Supplier','kind'=>'supplier','active'=>true])->assertCreated()->json('data.id');
        $this->location=$this->getJson('/api/v1/stock-locations')->assertOk()->json('data.0.id');
        $this->import=DB::table('supplier_catalogue_imports')->insertGetId([
            'shop_id'=>$this->shopId,'supplier_id'=>$this->supplier,'filename'=>'synthetic.zip','hash'=>str_repeat('a',64),'source_date'=>'2026-01-01','profile_version'=>1,'status'=>'committed','counts'=>'{}','groups'=>'{}','brands'=>'{}','issues'=>'[]','sample'=>'[]','created_by'=>$this->owner->id,'committed_by'=>$this->owner->id,'committed_at'=>now(),'created_at'=>now(),'updated_at'=>now(),
        ]);
    }
    private function login(User $u): void { Auth::forgetGuards();$this->postJson('/api/v1/auth/login',['email'=>$u->email,'password'=>'TestingPassword123!'])->assertOk();Auth::forgetGuards(); }
    private function warehouse(): User
    {
        $u=User::factory()->create(['password'=>'TestingPassword123!']);
        ShopMembership::create(['shop_id'=>$this->shopId,'user_id'=>$u->id,'role_id'=>Role::where('name','operator_warehouse')->value('id')]);
        return $u;
    }
    private function item(array $override=[]): int
    {
        return DB::table('supplier_catalogue_items')->insertGetId(array_replace([
            'shop_id'=>$this->shopId,'supplier_id'=>$this->supplier,'source_key'=>'SRC-123','barcode'=>'4006381333931','name'=>'Verified brand Model 49 blue','brand'=>'Verified brand','model'=>'Model','color'=>'blue','source_group'=>'F','brand_code'=>'123','size_code'=>'49','colour_description'=>'Blue','frame_size'=>'49','bridge_size'=>'17','temple_length'=>'140','category_id'=>$this->category,'warehouse_category'=>'optical_frames','warehouse_attributes'=>json_encode(['frame_size'=>'49','bridge_size'=>'17','temple_length'=>'140']),'raw_fields'=>'{}','price_a_raw'=>'00000500','price_b_raw'=>'00002000','cost_minor'=>500,'retail_price_minor'=>2000,'currency'=>'EUR','price_decimals'=>2,'vat_basis_points'=>2200,'active'=>true,'version'=>1,'source_date'=>'2026-01-01','content_hash'=>str_repeat('b',64),'last_import_id'=>$this->import,'created_at'=>now(),'updated_at'=>now(),
        ],$override));
    }
    private function draft(int $item,string $number='DDT-1',array $fields=[]): array
    {
        return ['supplier_id'=>$this->supplier,'number'=>$number,'document_date'=>'2026-01-01','received_on'=>'2026-01-02','location_id'=>$this->location,'creation_key'=>$this->key(),'lines'=>[array_replace(['catalogue_item_id'=>$item,'catalogue_version'=>1,'quantity'=>3,'lot_number'=>'CATALOGUE-LOT'],$fields)]];
    }
    private function confirm(array $d,?array $payload=null)
    {
        return $this->postJson($this->url.'/'.$d['id'].'/confirm',$payload??['version'=>$d['version'],'creation_key'=>$this->key()]);
    }

    public function test_catalogue_only_scan_and_draft_do_not_create_product_and_receipt_posts_once_even_as_warehouse_operator(): void
    {
        $item=$this->item();
        $side=$this->postJson('/api/v1/stock-locations',['code'=>'SIDE','name'=>'Side warehouse','location_type'=>'warehouse','is_default'=>false,'active'=>true])->assertCreated()->json('data.id');
        $warehouse=$this->warehouse();$this->login($warehouse);
        $this->getJson($this->url.'/options?supplier_id='.$this->supplier.'&search=04006381333931&location_id='.$this->location)->assertOk()
            ->assertJsonPath('data.catalogue_items.0.id',$item)->assertJsonPath('data.catalogue_items.0.resolution','new')
            ->assertJsonPath('data.catalogue_items.0.on_hand',0)->assertJsonPath('data.catalogue_items.0.stock_minimum',null)
            ->assertJsonPath('data.catalogue_items.0.stock_maximum',null)
            ->assertJsonPath('data.catalogue_items.0.requires_cost',false)->assertJsonMissingPath('data.catalogue_items.0.cost_minor')
            ->assertJsonMissingPath('data.catalogue_items.0.retail_price_minor')->assertJsonMissingPath('data.catalogue_items.0.vat_basis_points');
        $this->assertDatabaseCount('products',0);
        $draftPayload=$this->draft($item);
        $draft=$this->postJson($this->url,$draftPayload)->assertCreated()->assertJsonPath('data.lines.0.product_id',null)
            ->assertJsonPath('data.lines.0.catalogue_item_id',$item)->assertJsonPath('data.lines.0.catalogue_snapshot.barcode','4006381333931')
            ->assertJsonMissingPath('data.lines.0.unit_cost_minor')->assertJsonMissingPath('data.lines.0.catalogue_snapshot.cost_minor')->json('data');
        $this->postJson($this->url,$draftPayload)->assertCreated()->assertJsonPath('data.id',$draft['id']);
        $this->assertDatabaseCount('products',0);$this->assertDatabaseCount('stock_balances',0);$this->assertDatabaseCount('stock_movements',0);
        $key=['version'=>$draft['version'],'creation_key'=>$this->key()];
        $receipt=$this->confirm($draft,$key)->assertOk()->assertJsonPath('data.status','confirmed')->assertJsonMissingPath('data.lines.0.unit_cost_minor')->json('data');
        $product=$receipt['lines'][0]['product_id'];
        $this->assertIsInt($product);
        $this->confirm($draft,$key)->assertOk()->assertJsonPath('data.lines.0.product_id',$product);
        $this->assertDatabaseCount('products',1);$this->assertDatabaseCount('stock_movements',1);
        $this->assertDatabaseHas('products',['id'=>$product,'barcode'=>'4006381333931','cost_minor'=>500,'average_cost_minor'=>500,'price_minor'=>2000,'warehouse_category'=>'optical_frames']);
        $this->assertDatabaseHas('supplier_catalogue_items',['id'=>$item,'product_id'=>$product,'version'=>1]);
        $this->assertDatabaseHas('stock_balances',['product_id'=>$product,'on_hand'=>3]);
        $this->assertDatabaseHas('stock_movements',['product_id'=>$product,'kind'=>'purchase_receipt','actor_id'=>$warehouse->id,'quantity_delta'=>3,'subject_type'=>'supplier_delivery']);
        $this->assertDatabaseHas('supplier_price_list_items',['product_id'=>$product,'supplier_catalogue_item_id'=>$item,'cost_minor'=>500]);
        $this->getJson($this->url.'/options?supplier_id='.$this->supplier.'&search=SRC-123&location_id='.$this->location)->assertOk()
            ->assertJsonPath('data.catalogue_items.0.resolution','existing')->assertJsonPath('data.catalogue_items.0.product_id',$product)
            ->assertJsonPath('data.catalogue_items.0.on_hand',3)->assertJsonPath('data.catalogue_items.0.stock_minimum',0)
            ->assertJsonMissingPath('data.catalogue_items.0.cost_minor');
        $this->getJson($this->url.'/options?supplier_id='.$this->supplier.'&search=4006381333931&location_id='.$side)->assertOk()
            ->assertJsonPath('data.catalogue_items.0.on_hand',0)->assertJsonPath('data.products.0.on_hand',0);
        $this->getJson($this->url.'/options?supplier_id='.$this->supplier.'&search=4006381333931')->assertOk()
            ->assertJsonPath('data.catalogue_items.0.on_hand',3)->assertJsonPath('data.products.0.on_hand',3);
        $later=$this->postJson($this->url,$this->draft($item,'DDT-2',['lot_number'=>'CATALOGUE-LOT-2']))->assertCreated()->json('data');
        $this->confirm($later)->assertOk()->assertJsonPath('data.lines.0.product_id',$product);
        $this->assertDatabaseCount('products',1);$this->assertDatabaseCount('stock_movements',2);
        $this->assertDatabaseHas('stock_balances',['product_id'=>$product,'on_hand'=>6]);
    }

    public function test_unmapped_prices_require_explicit_authorized_values_and_verified_retail_does_not_change_profile(): void
    {
        $item=$this->item(['cost_minor'=>null,'retail_price_minor'=>null,'currency'=>null,'price_decimals'=>null,'vat_basis_points'=>null]);
        $this->login($this->warehouse());
        $this->getJson($this->url.'/options?supplier_id='.$this->supplier.'&search=4006381333931')->assertOk()->assertJsonPath('data.catalogue_items.0.requires_cost',true)->assertJsonPath('data.catalogue_items.0.requires_vat',true);
        $this->postJson($this->url,$this->draft($item))->assertUnprocessable();
        $this->postJson($this->url,$this->draft($item,'FORBIDDEN',['unit_cost'=>'0','vat_basis_points'=>0]))->assertForbidden();
        $this->login($this->owner);
        $draft=$this->postJson($this->url,$this->draft($item,'DDT-VERIFIED',['unit_cost'=>'4.25','vat_basis_points'=>2200]))->assertCreated()->assertJsonPath('data.net_minor',1275)->json('data');
        $this->confirm($draft)->assertUnprocessable();
        $this->assertDatabaseCount('products',0);$this->assertDatabaseCount('stock_movements',0);
        $verified=$this->draft($item,'DDT-VERIFIED',['unit_cost'=>'4.25','vat_basis_points'=>2200,'retail_price'=>'18.00','id'=>$draft['lines'][0]['id']]);
        unset($verified['creation_key']);
        $verified['version']=$draft['version'];
        $fresh=$this->putJson($this->url.'/'.$draft['id'],$verified)->assertOk()->assertJsonPath('data.lines.0.verified_retail_price_minor',1800)->assertJsonPath('data.lines.0.catalogue_snapshot.requires_retail',false)->json('data');
        $receipt=$this->confirm($fresh)->assertOk()->json('data');
        $this->assertDatabaseHas('products',['id'=>$receipt['lines'][0]['product_id'],'status'=>'draft','price_minor'=>1800,'cost_minor'=>425]);
        $this->assertDatabaseHas('stock_balances',['product_id'=>$receipt['lines'][0]['product_id'],'on_hand'=>3]);
        $this->assertDatabaseCount('supplier_price_list_items',0);
        $this->assertDatabaseHas('supplier_catalogue_items',['id'=>$item,'retail_price_minor'=>null,'cost_minor'=>null]);
    }

    public function test_stale_wrong_supplier_and_po_bypass_fail_without_stock_or_product_side_effects(): void
    {
        $item=$this->item();
        $other=$this->postJson('/api/v1/suppliers',['code'=>'OTHER','name'=>'Other supplier','kind'=>'supplier','active'=>true])->assertCreated()->json('data.id');
        $this->getJson($this->url.'/options?supplier_id='.$other.'&search=4006381333931')->assertOk()->assertJsonCount(0,'data.catalogue_items');
        $this->postJson($this->url,array_replace($this->draft($item),['supplier_id'=>$other]))->assertNotFound();
        $draft=$this->postJson($this->url,$this->draft($item))->assertCreated()->json('data');
        DB::table('supplier_catalogue_items')->where('id',$item)->update(['version'=>2,'cost_minor'=>600]);
        $this->confirm($draft)->assertConflict();
        $this->assertDatabaseCount('products',0);$this->assertDatabaseCount('stock_movements',0);
        $p=$this->postJson('/api/v1/products',['name'=>'PO item','sku'=>'PO-ITEM','brand'=>'Sample','model'=>'Base','color'=>'Clear','category_id'=>$this->category,'price'=>'20.00','cost'=>'5.00','low_stock_threshold'=>0,'initial_quantity'=>0,'creation_key'=>$this->key()])->assertCreated()->json('data.id');
        $po=$this->postJson('/api/v1/purchase-orders',['supplier_id'=>$this->supplier,'location_id'=>$this->location,'creation_key'=>$this->key(),'items'=>[['product_id'=>$p,'quantity'=>10,'unit_cost'=>'5.50']]])->assertCreated()->json('data');
        $po=$this->postJson('/api/v1/purchase-orders/'.$po['id'].'/transition',['action'=>'order','version'=>$po['version']])->assertOk()->json('data');
        $payload=$this->draft($item,'NO-PO-BYPASS',['catalogue_version'=>2,'product_id'=>$p,'purchase_order_item_id'=>$po['items'][0]['id']]);
        $payload['purchase_order_id']=$po['id'];
        $this->postJson($this->url,$payload)->assertUnprocessable();
        $this->assertDatabaseCount('products',1);$this->assertDatabaseCount('stock_movements',0);
    }

    public function test_preexisting_gtin_reuses_local_identity_and_preserves_local_sale_price_and_po_limits(): void
    {
        $item=$this->item();
        $p=$this->postJson('/api/v1/products',['name'=>'Existing shop frame','sku'=>'SHOP-FRAME','barcode'=>'04006381333931','brand'=>'Shop brand','model'=>'Shop model','color'=>'Blue','category_id'=>$this->category,'warehouse_category'=>'optical_frames','price'=>'29.99','cost'=>'8.00','low_stock_threshold'=>0,'initial_quantity'=>2,'creation_key'=>$this->key()])->assertCreated()->json('data.id');
        $this->getJson($this->url.'/options?supplier_id='.$this->supplier.'&search=4006381333931')->assertOk()->assertJsonPath('data.catalogue_items.0.resolution','existing')->assertJsonPath('data.catalogue_items.0.product_id',$p);
        $po=$this->postJson('/api/v1/purchase-orders',['supplier_id'=>$this->supplier,'location_id'=>$this->location,'creation_key'=>$this->key(),'items'=>[['product_id'=>$p,'quantity'=>5,'unit_cost'=>'7.00','vat_basis_points'=>2200]]])->assertCreated()->json('data');
        $po=$this->postJson('/api/v1/purchase-orders/'.$po['id'].'/transition',['action'=>'order','version'=>$po['version']])->assertOk()->json('data');
        $payload=$this->draft($item,'PO-DDT',['purchase_order_item_id'=>$po['items'][0]['id'],'quantity'=>6]);
        $payload['purchase_order_id']=$po['id'];
        $this->postJson($this->url,$payload)->assertUnprocessable();
        $payload['lines'][0]['quantity']=3;
        $draft=$this->postJson($this->url,$payload)->assertCreated()->assertJsonPath('data.lines.0.product_id',$p)->assertJsonPath('data.net_minor',2100)->json('data');
        $this->confirm($draft)->assertOk()->assertJsonPath('data.lines.0.product_id',$p);
        $this->assertDatabaseCount('products',1);
        $this->assertDatabaseHas('products',['id'=>$p,'price_minor'=>2999,'cost_minor'=>700]);
        $this->assertDatabaseHas('stock_balances',['product_id'=>$p,'on_hand'=>5]);
        $this->assertDatabaseHas('purchase_order_items',['id'=>$po['items'][0]['id'],'received_quantity'=>3]);
        $this->assertDatabaseHas('supplier_catalogue_items',['id'=>$item,'product_id'=>$p]);
        $this->assertDatabaseHas('stock_movements',['product_id'=>$p,'kind'=>'purchase_receipt','quantity_delta'=>3]);

        $foreign=Shop::create(['name'=>'Unrelated shop']);$foreign->status='active';$foreign->save();
        $u=User::factory()->create(['password'=>'TestingPassword123!']);
        ShopMembership::create(['shop_id'=>$foreign->id,'user_id'=>$u->id,'role_id'=>Role::where('name','owner')->value('id')]);
        $this->login($u);
        $settings=$this->getJson('/api/v1/shop/settings')->json('data.shop');
        $this->patchJson('/api/v1/shop/settings',['name'=>'Unrelated shop','currency'=>'EUR','stock_location'=>'Main','settings_version'=>$settings['settings_version'],'notification_preferences'=>['stock'=>true,'orders'=>true,'imports'=>true,'agenda'=>true]])->assertOk();
        $foreignSupplier=$this->postJson('/api/v1/suppliers',['code'=>'OT','name'=>'Other','kind'=>'supplier','active'=>true])->assertCreated()->json('data.id');
        $this->getJson($this->url.'/options?supplier_id='.$foreignSupplier.'&search=4006381333931')->assertOk()->assertJsonCount(0,'data.catalogue_items')->assertJsonCount(0,'data.products');
        $foreignLocation=$this->getJson('/api/v1/stock-locations')->assertOk()->json('data.0.id');
        $this->postJson($this->url,array_replace($this->draft($item,'OTHER'),['supplier_id'=>$foreignSupplier,'location_id'=>$foreignLocation]))->assertNotFound();
    }

}
