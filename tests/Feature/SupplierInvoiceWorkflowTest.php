<?php
namespace Tests\Feature;

use App\Models\{Role,Shop,ShopMembership,User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Auth,DB};
use Illuminate\Support\Str;
use Tests\TestCase;

class SupplierInvoiceWorkflowTest extends TestCase
{
    use RefreshDatabase;
    private int $supplier;
    private int $shopId;
    private string $base='/api/v1/administration/';
    private function key():string{return (string)Str::uuid();}
    protected function setUp():void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026,12,22)->startOfDay());
        $u=User::factory()->create(['password'=>'TestingPassword123!']);$s=Shop::create(['name'=>'Supplier finance test']);
        $s->status='active';$s->currency='EUR';$s->save();$this->shopId=$s->id;
        ShopMembership::create(['shop_id'=>$s->id,'user_id'=>$u->id,'role_id'=>Role::where('name','owner')->value('id')]);$this->login($u);
        $this->supplier=$this->postJson('/api/v1/suppliers',['code'=>'SUP','name'=>'Supplier','kind'=>'supplier','active'=>true])->assertCreated()->json('data.id');
    }
    private function login(User $u):void { Auth::forgetGuards();$this->postJson('/api/v1/auth/login',['email'=>$u->email,'password'=>'TestingPassword123!'])->assertOk();Auth::forgetGuards(); }
    private function payload(string $number='F-01',array $deliveries=[]):array
    {
        return ['supplier_id'=>$this->supplier,'number'=>$number,'invoice_date'=>'2026-12-01','received_on'=>'2026-12-03','delivery_ids'=>$deliveries,
            'vat_rows'=>[['description'=>'Goods','net_minor'=>10000,'vat_basis_points'=>2200]],
            'installments'=>[['due_on'=>'2026-12-10','amount_minor'=>6100,'method'=>'cash_on_delivery'],['due_on'=>'2027-01-20','amount_minor'=>6100,'method'=>'bank_transfer']],
            'creation_key'=>$this->key()];
    }
    private function confirmed(array $p):array
    {
        $d=$this->postJson($this->base.'supplier-invoices',$p)->assertCreated()->assertJsonPath('data.status','draft')->json('data');
        return $this->postJson($this->base.'supplier-invoices/'.$d['id'].'/confirm',['version'=>$d['version'],'creation_key'=>$this->key()])->assertOk()->assertJsonPath('data.status','confirmed')->json('data');
    }
    private function delivery():array
    {
        $settings=$this->getJson('/api/v1/shop/settings')->json('data.shop');
        $this->patchJson('/api/v1/shop/settings',['name'=>'Supplier finance test','currency'=>'EUR','stock_location'=>'Main warehouse','settings_version'=>$settings['settings_version'],'notification_preferences'=>['stock'=>true,'orders'=>true,'imports'=>true,'agenda'=>true]])->assertOk();
        $category=$this->postJson('/api/v1/product-categories',['name'=>'Frames','status'=>'active'])->assertCreated()->json('data.id');
        $product=$this->postJson('/api/v1/products',['name'=>'Frame','sku'=>'SUP-1','brand'=>'Sample','model'=>'Frame','color'=>'Blue','category_id'=>$category,'price'=>'200.00','cost'=>'100.00','low_stock_threshold'=>0,'initial_quantity'=>0,'creation_key'=>$this->key()])->assertCreated()->json('data.id');
        $location=$this->getJson('/api/v1/stock-locations')->assertOk()->json('data.0.id');
        $d=$this->postJson($this->base.'supplier-deliveries',['supplier_id'=>$this->supplier,'number'=>'DDT-01','document_date'=>'2026-11-30','received_on'=>'2026-11-30','location_id'=>$location,'creation_key'=>$this->key(),'lines'=>[['product_id'=>$product,'quantity'=>1,'unit_cost'=>'100.00','vat_basis_points'=>2200]]])->assertCreated()->json('data');
        return $this->postJson($this->base.'supplier-deliveries/'.$d['id'].'/confirm',['version'=>$d['version'],'creation_key'=>$this->key()])->assertOk()->json('data');
    }
    public function test_delivery_cod_invoice_installments_cash_and_reversals_use_one_canonical_ledger():void
    {
        $ddt=$this->delivery();$stock=DB::table('stock_movements')->count();
        $advancePayload=['delivery_id'=>$ddt['id'],'amount_minor'=>2500,'method'=>'cash_on_delivery','settlement_channel'=>'cash','paid_on'=>'2026-11-30','reference'=>'COD-01','creation_key'=>$this->key()];
        $advance=$this->postJson($this->base.'supplier-advances',$advancePayload)->assertCreated()->assertJsonPath('data.available_minor',2500)->json('data');
        $this->postJson($this->base.'supplier-advances',$advancePayload)->assertCreated()->assertJsonPath('data.id',$advance['id']);
        $this->assertDatabaseCount('cash_movements',1);
        $options=$this->getJson($this->base.'supplier-invoice-options?supplier_id='.$this->supplier)->assertOk()->assertJsonPath('data.deliveries.0.vat_rows.0.gross_minor',12200);
        $p=$this->payload('F-01',[$ddt['id']]);$draft=$this->postJson($this->base.'supplier-invoices',$p)->assertCreated()->json('data');
        $this->postJson($this->base.'supplier-invoices',$p)->assertCreated()->assertJsonPath('data.id',$draft['id']);
        $this->assertDatabaseCount('payables',0);
        $confirm=['version'=>$draft['version'],'creation_key'=>$this->key()];
        $url=$this->base.'supplier-invoices/'.$draft['id'];
        $inv=$this->postJson($url.'/confirm',$confirm)->assertOk()->assertJsonPath('data.gross_minor',12200)->assertJsonPath('data.paid_minor',2500)->assertJsonPath('data.balance_minor',9700)->json('data');
        $this->postJson($url.'/confirm',$confirm)->assertOk()->assertJsonPath('data.balance_minor',9700);
        $this->assertDatabaseCount('payables',1);$this->assertDatabaseCount('cash_movements',1);
        $this->assertSame($stock,DB::table('stock_movements')->count());
        $this->getJson($this->base.'supplier-advances/'.$advance['id'])->assertOk()->assertJsonPath('data.available_minor',0);
        $this->postJson($this->base.'supplier-invoices',$this->payload('F-02',[$ddt['id']]))->assertConflict();
        $payable=$this->getJson($this->base.'payables/'.$inv['payable_id'])->assertOk()->assertJsonPath('data.invoice_number','F-01')->assertJsonPath('data.summary.balance_minor',9700)->json('data');
        $this->postJson($this->base.'payables/'.$inv['payable_id'].'/payments',['version'=>$payable['version'],'creation_key'=>$this->key(),'amount'=>'1.00','method'=>'cash','paid_on'=>'2026-12-20'])->assertConflict();
        $this->postJson($this->base.'payables',['supplier_id'=>$this->supplier,'reference'=>'Duplicate','invoice_number'=>'F-01','amount'=>'122.00','due_on'=>'2026-12-30','creation_key'=>$this->key()])->assertConflict();
        // Metadata correction never mutates the payment/stock ledger.
        $inv=$this->putJson($url,['version'=>$inv['version'],'number'=>'F-01-C','notes'=>'Correct reference'])->assertOk()->assertJsonPath('data.number','F-01-C')->json('data');
        $first=$inv['installments'][0];$second=$inv['installments'][1];
        $this->assertSame(2500,$first['paid_minor']);
        $schedule=$this->base.'supplier-schedule/'.$first['id'];
        $payment=['version'=>$first['version'],'creation_key'=>$this->key(),'amount_minor'=>3600,'method'=>'cash_on_delivery','settlement_channel'=>'cash','paid_on'=>'2026-12-20','reference'=>'COD-remainder'];
        $r=$this->postJson($schedule.'/payments',$payment)->assertCreated()->assertJsonPath('data.status','paid')->json('data');
        $this->postJson($schedule.'/payments',$payment)->assertCreated()->assertJsonPath('data.paid_minor',6100);
        $this->assertDatabaseCount('cash_movements',2);
        $inv=$this->getJson($url)->json('data');
        $settle=['version'=>$inv['version'],'creation_key'=>$this->key(),'paid_on'=>'2026-12-21','reference'=>'BANK-final'];
        $inv=$this->postJson($url.'/settle',$settle)->assertOk()->assertJsonPath('data.balance_minor',0)->json('data');
        $this->postJson($url.'/settle',$settle)->assertOk()->assertJsonPath('data.balance_minor',0);
        $this->assertDatabaseCount('cash_movements',3);
        $reverse=['version'=>$inv['version'],'creation_key'=>$this->key(),'paid_on'=>'2026-12-22','reason'=>'Correction to quick settlement'];
        $inv=$this->postJson($url.'/settle/reverse',$reverse)->assertOk()->assertJsonPath('data.balance_minor',6100)->json('data');
        $this->postJson($url.'/settle/reverse',$reverse)->assertOk()->assertJsonPath('data.balance_minor',6100);
        $this->assertDatabaseCount('cash_movements',4);
        $this->assertDatabaseHas('cash_movements',['direction'=>'in','amount_minor'=>6100,'method'=>'bank_transfer']);
        $manual=collect($inv['installments'][0]['entries'])->firstWhere('source_kind','direct');
        $r=$this->postJson($schedule.'/payments/'.$manual['id'].'/reverse',['version'=>$inv['installments'][0]['version'],'creation_key'=>$this->key(),'paid_on'=>'2026-12-22','reason'=>'Reverse manual'])->assertOk()->assertJsonPath('data.paid_minor',2500)->json('data');
        $this->assertDatabaseCount('cash_movements',5);
        $cod=collect($r['entries'])->firstWhere('source_kind','advance');
        $this->postJson($schedule.'/payments/'.$cod['id'].'/reverse',['version'=>$r['version'],'creation_key'=>$this->key(),'paid_on'=>'2026-12-22','reason'=>'Release advance allocation'])->assertOk()->assertJsonPath('data.paid_minor',0);
        $this->assertDatabaseCount('cash_movements',5);
        $this->getJson($this->base.'supplier-advances/'.$advance['id'])->assertOk()->assertJsonPath('data.available_minor',2500);
        $this->getJson($this->base.'payables/'.$inv['payable_id'])->assertOk()->assertJsonPath('data.summary.balance_minor',12200);
        $this->assertSame($stock,DB::table('stock_movements')->count());
    }

    public function test_credit_note_and_quick_mixed_settlement_are_exact_and_no_extra_cash():void
    {
        $inv=$this->confirmed($this->payload());$url=$this->base.'supplier-invoices/'.$inv['id'];$s=$inv['installments'][0];
        $credit=$this->postJson($this->base.'purchase-credit-notes',['supplier_id'=>$this->supplier,'invoice_id'=>$inv['id'],'number'=>'NC-1','credit_date'=>'2026-12-15','vat_rows'=>[['net_minor'=>1000,'vat_basis_points'=>0]],'creation_key'=>$this->key()])->assertCreated()->assertJsonPath('data.available_minor',1000)->json('data');
        $creditUrl=$this->base.'purchase-credit-notes/'.$credit['id'];
        $ap=['version'=>$credit['version'],'installment_id'=>$s['id'],'installment_version'=>$s['version'],'amount_minor'=>1000,'creation_key'=>$this->key()];
        $credit=$this->postJson($creditUrl.'/apply',$ap)->assertOk()->assertJsonPath('data.available_minor',0)->json('data');
        $this->postJson($creditUrl.'/apply',$ap)->assertOk()->assertJsonPath('data.available_minor',0);
        $this->assertDatabaseCount('cash_movements',0);
        $this->getJson($this->base.'supplier-schedule?status=overdue&invoice_id='.$inv['id'])->assertOk()->assertJsonPath('data.0.paid_minor',1000);
        $inv=$this->getJson($url)->json('data');
        $inv=$this->postJson($url.'/settle',['version'=>$inv['version'],'creation_key'=>$this->key(),'paid_on'=>'2026-12-22','settlement_channel'=>'cash'])->assertOk()->assertJsonPath('data.balance_minor',0)->json('data');
        $this->assertDatabaseCount('cash_movements',2);
        $this->assertDatabaseHas('cash_movements',['direction'=>'out','amount_minor'=>5100,'method'=>'cash']);
        $this->assertDatabaseHas('cash_movements',['direction'=>'out','amount_minor'=>6100,'method'=>'bank_transfer']);
        $this->getJson($this->base.'supplier-schedule?status=paid&invoice_id='.$inv['id'])->assertOk()->assertJsonCount(2,'data');
        $inv=$this->postJson($url.'/settle/reverse',['version'=>$inv['version'],'creation_key'=>$this->key(),'paid_on'=>'2026-12-22','reason'=>'Reverse quick only'])->assertOk()->assertJsonPath('data.paid_minor',1000)->json('data');
        $this->assertDatabaseCount('cash_movements',4);
        $entry=$inv['installments'][0]['entries'][0];
        $this->postJson($this->base.'supplier-schedule/'.$s['id'].'/payments/'.$entry['id'].'/reverse',['version'=>$inv['installments'][0]['version'],'creation_key'=>$this->key(),'paid_on'=>'2026-12-22','reason'=>'Release credit allocation'])->assertOk()->assertJsonPath('data.paid_minor',0);
        $this->assertDatabaseCount('cash_movements',4);
        $credit=$this->getJson($creditUrl)->assertOk()->assertJsonPath('data.available_minor',1000)->json('data');
        $this->postJson($creditUrl.'/reverse',['version'=>$credit['version'],'creation_key'=>$this->key(),'reason'=>'Supplier cancelled credit note'])->assertOk()->assertJsonPath('data.status','reversed')->assertJsonPath('data.available_minor',0);
    }

    public function test_defaults_validation_year_uniqueness_and_tenant_permissions():void
    {
        $default=$this->base.'supplier-payment-defaults/'.$this->supplier;
        $this->putJson($default,['method'=>'cheque','days'=>[30,45,60],'basis'=>'end_of_month'])->assertOk()->assertJsonPath('data.days',[30,45,60]);
        $this->putJson($default,['method'=>'riba','days'=>[60,30],'basis'=>'invoice_date','version'=>1])->assertUnprocessable();
        $this->putJson($default,['method'=>'riba','days'=>[30,60],'basis'=>'invoice_date','version'=>1])->assertOk()->assertJsonPath('data.version',2);
        $invalid=$this->payload('INVALID');$invalid['installments'][1]['amount_minor']=6099;
        $this->postJson($this->base.'supplier-invoices',$invalid)->assertUnprocessable();
        $inv=$this->confirmed($this->payload('SAME-NUMBER'));
        $old=$this->payload('SAME-NUMBER');$this->postJson($this->base.'supplier-invoices',$old)->assertConflict();
        $new=$this->payload('SAME-NUMBER');$new['invoice_date']='2027-01-01';$new['received_on']='2027-01-02';
        $this->confirmed($new);
        $this->assertDatabaseCount('payables',2);
        $s=$inv['installments'][0];
        $this->postJson($this->base.'supplier-schedule/'.$s['id'].'/payments',['version'=>$s['version'],'creation_key'=>$this->key(),'amount_minor'=>6101,'method'=>'cheque','paid_on'=>'2026-12-22'])->assertUnprocessable();
        $this->assertDatabaseCount('cash_movements',0);
        $warehouse=User::factory()->create(['password'=>'TestingPassword123!']);
        ShopMembership::create(['shop_id'=>$this->shopId,'user_id'=>$warehouse->id,'role_id'=>Role::where('name','operator_warehouse')->value('id')]);$this->login($warehouse);
        $this->getJson($this->base.'supplier-invoice-options')->assertForbidden();
        $otherUser=User::factory()->create(['password'=>'TestingPassword123!']);$otherShop=Shop::create(['name'=>'Other']);$otherShop->status='active';$otherShop->currency='EUR';$otherShop->save();
        ShopMembership::create(['shop_id'=>$otherShop->id,'user_id'=>$otherUser->id,'role_id'=>Role::where('name','owner')->value('id')]);$this->login($otherUser);
        $this->getJson($this->base.'supplier-invoices/'.$inv['id'])->assertNotFound();
        $this->getJson($this->base.'supplier-schedule/'.$s['id'])->assertNotFound();
        $this->getJson($this->base.'supplier-schedule')->assertOk()->assertJsonCount(0,'data');
    }

    public function test_document_line_details_reconcile_and_preserve_delivery_and_party_snapshots():void
    {
        $ddt=$this->delivery();
        $this->assertSame('Supplier finance test',$ddt['document_identity']['company']['name']);
        $this->assertSame('Supplier',$ddt['document_identity']['supplier']['name']);
        $source=$ddt['lines'][0]['id'];
        DB::table('products')->where('id',$ddt['lines'][0]['product_id'])->update(['warehouse_category'=>'optical_frames']);
        $this->getJson($this->base.'supplier-deliveries/options?warehouse_category=optical_frames&search=SUP-1')->assertOk()->assertJsonPath('data.products.0.id',$ddt['lines'][0]['product_id']);
        $this->getJson($this->base.'supplier-deliveries/options?warehouse_category=sunglasses&search=SUP-1')->assertOk()->assertJsonCount(0,'data.products');
        $stock=DB::table('stock_movements')->count();
        $this->getJson($this->base.'supplier-invoice-options?supplier_id='.$this->supplier)
            ->assertOk()->assertJsonPath('data.deliveries.0.lines.0.id',$source)->assertJsonPath('data.deliveries.0.quantity',1);
        $p=$this->payload('DETAIL-01',[$ddt['id']]);
        $p['company_identity']=['vat_number'=>'IT00123456789','tax_code'=>''];
        $p['document_lines']=[['description'=>'Actual invoice frame','quantity'=>2,'unit_net_minor'=>5000,'vat_basis_points'=>2200,'source_delivery_line_id'=>$source]];
        $bad=$p;$bad['creation_key']=$this->key();$bad['document_lines'][0]['unit_net_minor']=4999;
        $this->postJson($this->base.'supplier-invoices',$bad)->assertUnprocessable();
        $bad=$p;$bad['creation_key']=$this->key();$bad['delivery_ids']=[];
        $this->postJson($this->base.'supplier-invoices',$bad)->assertUnprocessable();
        $draft=$this->postJson($this->base.'supplier-invoices',$p)->assertCreated()
            ->assertJsonPath('data.document_lines.0.received_quantity',1)
            ->assertJsonPath('data.document_lines.0.quantity',2)
            ->assertJsonPath('data.document_lines.0.gross_minor',12200)
            ->assertJsonPath('data.document_identity.company.vat_number','IT00123456789')
            ->assertJsonPath('data.document_identity.supplier.name','Supplier')->json('data');
        $this->assertDatabaseCount('payables',0);
        DB::table('suppliers')->where('id',$this->supplier)->update(['name'=>'Supplier renamed']);
        $confirmed=$this->postJson($this->base.'supplier-invoices/'.$draft['id'].'/confirm',['version'=>$draft['version'],'creation_key'=>$this->key()])->assertOk()
            ->assertJsonPath('data.document_identity.supplier.name','Supplier')->assertJsonPath('data.gross_minor',12200)->json('data');
        $this->assertSame($stock,DB::table('stock_movements')->count());
        $this->assertDatabaseCount('payables',1);
        $this->putJson($this->base.'supplier-invoices/'.$draft['id'],['version'=>$confirmed['version'],'document_lines'=>$p['document_lines']])->assertUnprocessable();
        $credit=['supplier_id'=>$this->supplier,'invoice_id'=>$confirmed['id'],'number'=>'C-DETAIL','credit_date'=>'2026-12-22','vat_rows'=>[['net_minor'=>1000,'vat_basis_points'=>2200]],'document_lines'=>[['description'=>'Credit for one item','quantity'=>1,'unit_net_minor'=>1000,'vat_basis_points'=>2200]],'creation_key'=>$this->key()];
        $bad=$credit;$bad['creation_key']=$this->key();$bad['document_lines'][0]['quantity']=2;
        $this->postJson($this->base.'purchase-credit-notes',$bad)->assertUnprocessable();
        $c=$this->postJson($this->base.'purchase-credit-notes',$credit)->assertCreated()
            ->assertJsonPath('data.document_lines.0.gross_minor',1220)->assertJsonPath('data.allocated_minor',0)
            ->assertJsonPath('data.document_identity.supplier.name','Supplier renamed')->json('data');
        $url=$this->base.'purchase-credit-notes/'.$c['id'];
        $this->putJson($url,['version'=>$c['version'],'document_lines'=>[]])->assertUnprocessable();
        $this->putJson($url,['version'=>$c['version'],'notes'=>'Actual reference'])->assertOk()->assertJsonPath('data.notes','Actual reference')->assertJsonPath('data.gross_minor',1220);
        $this->putJson($url,['version'=>$c['version'],'notes'=>'Stale'])->assertConflict();
        $this->assertSame($stock,DB::table('stock_movements')->count());
        $this->assertDatabaseCount('cash_movements',0);
        $this->assertDatabaseCount('payables',1);
    }
    public function test_verified_discount_is_exact_optional_and_does_not_repost_stock():void
    {
        $ddt=$this->delivery();$stock=DB::table('stock_movements')->count();
        $url=$this->base.'supplier-invoices';
        $p=$this->payload('DISCOUNT-01',[$ddt['id']]);
        $p['document_lines']=[['description'=>'Verified discounted frame','quantity'=>2,'list_unit_net_minor'=>5556,'discount_basis_points'=>1000,'unit_net_minor'=>5000,'vat_basis_points'=>2200,'source_delivery_line_id'=>$ddt['lines'][0]['id']]];
        // The wrong metadata must fail even when the actual net and VAT rows agree.
        $bad=$p;$bad['creation_key']=$this->key();$bad['document_lines'][0]['discount_basis_points']=999;
        $this->postJson($url,$bad)->assertUnprocessable();
        $bad=$p;$bad['creation_key']=$this->key();unset($bad['document_lines'][0]['discount_basis_points']);
        $this->postJson($url,$bad)->assertUnprocessable();
        $bad=$p;$bad['creation_key']=$this->key();$bad['document_lines'][0]['discount_basis_points']=10001;
        $this->postJson($url,$bad)->assertUnprocessable();
        $this->assertDatabaseCount('supplier_invoices',0);
        $this->assertDatabaseCount('payables',0);
        $draft=$this->postJson($url,$p)->assertCreated()->assertJsonPath('data.document_lines.0.list_unit_net_minor',5556)
            ->assertJsonPath('data.document_lines.0.discount_basis_points',1000)->assertJsonPath('data.document_lines.0.unit_net_minor',5000)
            ->assertJsonPath('data.document_lines.0.net_minor',10000)->assertJsonPath('data.document_lines.0.gross_minor',12200)->json('data');
        $this->postJson($url,$p)->assertCreated()->assertJsonPath('data.id',$draft['id']);
        $u=$p;unset($u['creation_key'],$u['document_lines']);$u['notes']='Metadata edit without changing discount';$u['version']=$draft['version'];
        $draft=$this->putJson($url.'/'.$draft['id'],$u)->assertOk()->assertJsonPath('data.document_lines.0.discount_basis_points',1000)->json('data');
        $receipt=$this->postJson($url.'/'.$draft['id'].'/confirm',['version'=>$draft['version'],'creation_key'=>$this->key()])->assertOk()
            ->assertJsonPath('data.document_lines.0.list_unit_net_minor',5556)->assertJsonPath('data.gross_minor',12200)->assertJsonPath('data.balance_minor',12200)->json('data');
        $this->getJson($url.'/'.$receipt['id'])->assertOk()->assertJsonPath('data.document_lines.0.discount_basis_points',1000);
        $this->putJson($url.'/'.$receipt['id'],['version'=>$receipt['version'],'document_lines'=>$p['document_lines']])->assertUnprocessable();
        $this->assertSame($stock,DB::table('stock_movements')->count());
        $this->assertDatabaseCount('payables',1);$this->assertDatabaseCount('cash_movements',0);
        // Historical and manual records without list metadata retain their original net-unit semantics.
        $legacy=$this->payload('NO-DISCOUNT');$legacy['document_lines']=[['description'=>'Actual unit net only','quantity'=>2,'unit_net_minor'=>5000,'vat_basis_points'=>2200]];
        $this->postJson($url,$legacy)->assertCreated()->assertJsonMissingPath('data.document_lines.0.list_unit_net_minor')->assertJsonMissingPath('data.document_lines.0.discount_basis_points');
        $this->assertSame($stock,DB::table('stock_movements')->count());
    }

}
