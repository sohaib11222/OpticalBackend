<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\Shop;
use App\Models\ShopMembership;
use App\Models\User;
use App\Services\Operations\BusinessDocumentRegister;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class BusinessDocumentRegisterTest extends TestCase
{
    use RefreshDatabase;
    private Shop $shop;
    private User $owner;
    private const URL='/api/v1/administration/business-documents';
    private const TYPES='/api/v1/administration/business-document-types';

    protected function setUp(): void
    {
        parent::setUp();
        $this->shop=$this->shop();
        $this->owner=$this->user($this->shop);
        $this->login($this->owner);
    }

    private function shop(): Shop
    {
        $shop=new Shop(['name'=>'Document test','timezone'=>'Europe/Rome']);
        $shop->status='active'; $shop->currency='EUR'; $shop->save();
        return $shop;
    }

    private function user(Shop $shop, ?array $permissions=null): User
    {
        $user=User::factory()->create(['password'=>'TestingPassword123!']);
        $role=$permissions===null?Role::where('name','owner')->firstOrFail():Role::create(['name'=>'operator_doc_'.Str::random(8)]);
        ShopMembership::create(['shop_id'=>$shop->id,'user_id'=>$user->id,'role_id'=>$role->id,'permission_overrides'=>$permissions===null?null:array_fill_keys($permissions,true)]);
        return $user;
    }

    private function login(User $user): void
    {
        Auth::forgetGuards();
        $this->postJson('/api/v1/auth/login',['email'=>$user->email,'password'=>'TestingPassword123!'])->assertOk();
        Auth::forgetGuards();
    }

    private function payload(string $type='internal_document',string $number='DOC-1'): array
    {
        return ['type'=>$type,'number'=>$number,'document_on'=>'2026-12-22','counterparty'=>'Example','notes'=>'Record only','amount'=>'12.34'];
    }

    public function test_all_record_types_and_duplicate_guard_are_metadata_only(): void
    {
        foreach (BusinessDocumentRegister::TYPES as $type) {
            if ($type==='receiving_report') {
                $this->postJson(self::URL,$this->payload($type))->assertUnprocessable();
                continue;
            }
            $this->postJson(self::URL,$this->payload($type))->assertCreated()->assertJsonPath('data.status','registered')->assertJsonPath('data.amount','12.34');
        }
        $this->postJson(self::URL,$this->payload('internal_document','doc - 1'))->assertUnprocessable();
        $this->postJson(self::URL,array_replace($this->payload(),['document_on'=>'2027-01-01']))->assertCreated();
        $this->getJson(self::URL.'?type=internal_document&q=DOC')->assertOk()->assertJsonCount(2,'data');
        foreach(['fiscal_documents','orders','payment_entries','stock_movements','cash_movements'] as $table) $this->assertDatabaseCount($table,0);
        $this->assertDatabaseCount('business_documents',13);
    }

    public function test_templates_have_typed_values_version_snapshots_and_permissions(): void
    {
        $templates=$this->getJson(self::TYPES)->assertOk()->assertJsonCount(3,'data')->json('data');
        $this->assertFalse($templates[2]['active']);
        $base=$this->payload()+['template_id'=>$templates[0]['id']];
        $this->postJson(self::URL,$base)->assertUnprocessable();
        $values=['reference'=>'REF','record_date'=>'2026-12-22','description'=>'Note'];
        $doc=$this->postJson(self::URL,$base+['template_values'=>$values])->assertCreated()->assertJsonPath('data.template.version',1)->json('data');
        $this->postJson(self::URL,array_replace($base,['template_id'=>$templates[2]['id'],'number'=>'CM1','template_values'=>$values]))->assertUnprocessable();
        $this->postJson(self::URL,array_replace($base,['number'=>'BAD1','template_values'=>array_replace($values,['record_date'=>'not date'])]))->assertUnprocessable();
        $edit=['label'=>'Updated label','label_it'=>'Documento 1','active'=>false,'fields'=>[],'version'=>1];
        $url=self::TYPES.'/'.$templates[0]['id'];
        $this->patchJson($url,$edit)->assertOk()->assertJsonPath('data.version',2);
        $this->patchJson($url,$edit)->assertConflict();
        $this->getJson(self::URL.'/'.$doc['id'])->assertOk()->assertJsonPath('data.template.version',1)->assertJsonPath('data.template.label','Internal document 1');
        $this->patchJson(self::URL.'/'.$doc['id'],$base+['template_values'=>$values,'version'=>1])->assertOk()->assertJsonPath('data.version',2);
        $this->patchJson(self::URL.'/'.$doc['id'],$base+['template_values'=>$values,'version'=>1])->assertConflict();
        $this->login($this->user($this->shop,['financial.accounting','accounting.read','accounting.write']));
        $this->patchJson($url,array_replace($edit,['version'=>2]))->assertForbidden();
    }

    public function test_real_source_validation_and_tenant_permissions(): void
    {
        $f=$this->postJson('/api/v1/administration/fiscal-documents',['document_type'=>'invoice','amount'=>'15.00','payload'=>['lines'=>[['description'=>'Synthetic sale','amount'=>'15.00']]]])->assertCreated()->json('data');
        $this->getJson(self::URL.'/sources?type=retail_invoice&source_type=fiscal_document')->assertOk()->assertJsonPath('data.0.id',$f['id']);
        $data=array_replace($this->payload('retail_invoice'),['amount'=>'15.00','source_type'=>'fiscal_document','source_id'=>$f['id']]);
        $this->postJson(self::URL,array_replace($data,['type'=>'professional_receipt']))->assertNotFound();
        $this->postJson(self::URL,array_replace($data,['amount'=>'16.00']))->assertUnprocessable();
        $doc=$this->postJson(self::URL,$data)->assertCreated()->assertJsonPath('data.source.id',$f['id'])->json('data');
        $this->assertDatabaseCount('fiscal_documents',1);
        $this->assertDatabaseHas('fiscal_documents',['id'=>$f['id'],'status'=>'draft']);
        $this->assertDatabaseCount('stock_movements',0);
        $this->assertDatabaseCount('cash_movements',0);
        $this->assertDatabaseCount('payment_entries',0);
        $this->login($this->user($this->shop,['financial.accounting','accounting.read']));
        $this->getJson(self::URL.'?type=retail_invoice')->assertForbidden();
        $this->getJson(self::URL)->assertOk()->assertJsonCount(0,'data');
        $this->getJson(self::URL.'/'.$doc['id'])->assertNotFound();
        $this->postJson(self::URL,$this->payload())->assertForbidden();
        $this->login($this->user($this->shop,['accounting.read','accounting.write']));
        $this->getJson(self::URL)->assertForbidden();
        $this->login($this->user($this->shop()));
        $this->getJson(self::URL.'/'.$doc['id'])->assertNotFound();
        $this->getJson(self::URL.'/sources?type=retail_invoice')->assertOk()->assertJsonCount(0,'data');
        $this->postJson(self::URL,$data)->assertNotFound();
    }

    public function test_receiving_report_links_real_receipt_without_moving_stock(): void
    {
        $cat=$this->postJson('/api/v1/product-categories',['name'=>'Test','status'=>'active'])->assertCreated()->json('data.id');
        $product=$this->postJson('/api/v1/products',['name'=>'Test product','sku'=>'DOC-SKU','brand'=>'Test','model'=>'Test','color'=>'Black','low_stock_threshold'=>1,'category_id'=>$cat,'price'=>'20.00','cost'=>'8.00','initial_quantity'=>3,'creation_key'=>(string)Str::uuid()])->assertCreated()->json('data.id');
        $receipt=DB::table('stock_movements')->where('product_id',$product)->where('quantity_delta','>',0)->first();
        $this->assertNotNull($receipt);
        $count=DB::table('stock_movements')->count();
        $this->getJson(self::URL.'/sources?type=receiving_report&source_type=stock_movement')->assertOk()->assertJsonPath('data.0.id',$receipt->id);
        $payload=array_replace($this->payload('receiving_report'),['amount'=>null,'source_type'=>'stock_movement','source_id'=>$receipt->id]);
        $this->postJson(self::URL,$payload)->assertCreated()->assertJsonPath('data.source.id',$receipt->id);
        $this->assertDatabaseCount('stock_movements',$count);
    }

    public function test_payment_and_quotation_source_links_do_not_post_duplicate_ledger_entries(): void
    {
        $customer=$this->postJson('/api/v1/customers',['first_name'=>'Sample','last_name'=>'Customer','creation_key'=>(string)Str::uuid()])->assertCreated()->json('data.id');
        $receivable=$this->postJson('/api/v1/receivables',['customer_id'=>$customer,'reference'=>'TEST-RECEIVABLE','amount'=>'100.00','due_on'=>'2026-12-31','creation_key'=>(string)Str::uuid()])->assertCreated()->json('data');
        $this->postJson('/api/v1/receivables/'.$receivable['id'].'/payments',['version'=>$receivable['version'],'amount'=>'25.00','method'=>'cash','paid_on'=>'2026-12-22','creation_key'=>(string)Str::uuid()])->assertOk();
        $payment=DB::table('payment_entries')->where('receivable_id',$receivable['id'])->first();
        $this->assertNotNull($payment);
        $this->getJson(self::URL.'/sources?type=payment_receipt')->assertOk()->assertJsonPath('data.0.id',$payment->id)->assertJsonPath('data.0.amount','25.00');
        $this->postJson(self::URL,array_replace($this->payload('payment_receipt'),['amount'=>null,'source_type'=>'payment','source_id'=>$payment->id]))->assertCreated()->assertJsonPath('data.amount','25.00');
        $this->assertDatabaseCount('payment_entries',1);

        $category=$this->postJson('/api/v1/product-categories',['name'=>'Quote category','status'=>'active'])->assertCreated()->json('data.id');
        $product=$this->postJson('/api/v1/products',['name'=>'Quote product','sku'=>'DOC-Q','brand'=>'Test','model'=>'Test','color'=>'Black','low_stock_threshold'=>1,'category_id'=>$category,'price'=>'20.00','cost'=>'8.00','initial_quantity'=>3,'creation_key'=>(string)Str::uuid()])->assertCreated()->json('data.id');
        DB::table('products')->where('id',$product)->update(['status'=>'active']);
        $quote=$this->postJson('/api/v1/orders',['customer_id'=>$customer,'items'=>[['product_id'=>$product,'quantity'=>1]],'creation_key'=>(string)Str::uuid()])->assertCreated()->json('data');
        $this->getJson(self::URL.'/sources?type=quotation')->assertOk()->assertJsonPath('data.0.id',$quote['id']);
        $payload=array_replace($this->payload('quotation'),['amount'=>null,'source_type'=>'order','source_id'=>$quote['id']]);
        $doc=$this->postJson(self::URL,$payload)->assertCreated()->assertJsonPath('data.amount','20.00')->assertJsonPath('data.source.quantity',1)->json('data');
        $this->assertDatabaseCount('orders',1);
        $this->assertDatabaseHas('orders',['id'=>$quote['id'],'status'=>'draft']);
        // A later edit of the draft order cannot alter the registered historical amount.
        DB::table('orders')->where('id',$quote['id'])->update(['total_minor'=>3000]);
        $this->getJson(self::URL.'/'.$doc['id'])->assertOk()->assertJsonPath('data.amount','20.00')->assertJsonPath('data.source.amount','20.00');
        $this->patchJson(self::URL.'/'.$doc['id'],array_replace($payload,['amount'=>'20.00','version'=>1]))->assertOk()->assertJsonPath('data.amount','20.00');
    }

    public function test_structured_register_uses_exact_line_totals_and_immutable_master_snapshot(): void
    {
        $supplier=$this->postJson('/api/v1/suppliers',['code'=>'BD-S','name'=>'Supplier snapshot','kind'=>'supplier','vat_number'=>'REAL-ENTRY','tax_code'=>'FISCAL-ID','address'=>'Via Example','active'=>true])->assertCreated()->json('data.id');
        $body=array_replace($this->payload('internal_document','STRUCT-1'),['amount'=>null,'details'=>[
            'company'=>['name'=>'Actual company','address'=>'Via Roma 1','vat_number'=>'ACTUAL-ID'],
            'party'=>['type'=>'supplier','id'=>$supplier,'name'=>'Client supplied wrong name'],
            'lines'=>[['reference'=>'F-001','description'=>'Frames','quantity'=>3,'unit_price'=>'10.05','vat_basis_points'=>2200],['description'=>'Accessory','quantity'=>1,'unit_price'=>'1.02','vat_basis_points'=>400]],
            'payment'=>['method'=>'bank_transfer','terms'=>'30 days','due_on'=>'2027-01-21'],
        ]]);
        $doc=$this->postJson(self::URL,$body)->assertCreated()->assertJsonPath('data.amount','37.84')
            ->assertJsonPath('data.details.totals.net','31.17')->assertJsonPath('data.details.totals.vat','6.67')
            ->assertJsonPath('data.details.party.name','Supplier snapshot')->assertJsonPath('data.details.party.vat_number','REAL-ENTRY')
            ->assertJsonPath('data.details.payment.due_on','2027-01-21')->json('data');
        DB::table('suppliers')->where('id',$supplier)->update(['name'=>'Renamed supplier']);
        $this->patchJson(self::URL.'/'.$doc['id'],$body+['version'=>1])->assertOk()->assertJsonPath('data.details.party.name','Supplier snapshot')->assertJsonPath('data.version',2);
        $this->patchJson(self::URL.'/'.$doc['id'],$body+['version'=>1])->assertConflict();
        $this->postJson(self::URL,array_replace($body,['number'=>'STRUCT-BAD','amount'=>'999.00']))->assertUnprocessable();
        $bad=$body; $bad['number']='STRUCT-BAD';$bad['details']['lines'][0]['vat_basis_points']=null;
        $this->postJson(self::URL,$bad)->assertUnprocessable();
        foreach(['orders','stock_movements','fiscal_documents','payment_entries','cash_movements','payables'] as $table) $this->assertDatabaseCount($table,0);
        $this->login($this->user($this->shop,['financial.accounting','accounting.read','accounting.write']));
        $this->getJson(self::URL.'/'.$doc['id'])->assertOk()->assertJsonPath('data.amount',null)->assertJsonPath('data.details.party',null)
            ->assertJsonMissingPath('data.details.lines.0.unit_price')->assertJsonMissingPath('data.details.totals');
        $this->getJson(self::URL.'?q=Supplier%20snapshot')->assertOk()->assertJsonCount(0,'data');
        $this->patchJson(self::URL.'/'.$doc['id'],array_replace($body,['version'=>2,'details'=>['company'=>['name'=>'Updated issuer']],'amount'=>null]))->assertOk()->assertJsonPath('data.version',3)->assertJsonPath('data.details.party',null);
        $this->assertDatabaseHas('business_documents',['id'=>$doc['id'],'amount_minor'=>3784]);
        $this->postJson(self::URL,array_replace($body,['number'=>'STRUCT-DENIED','details'=>array_replace($body['details'],['party'=>['type'=>'none']])]))->assertForbidden();
        $this->login($this->user($this->shop()));
        $this->postJson(self::URL,array_replace($body,['number'=>'STRUCT-OTHER']))->assertNotFound();
    }

    public function test_linked_source_rejects_manual_lines_and_preserves_snapshot(): void
    {
        $f=$this->postJson('/api/v1/administration/fiscal-documents',['document_type'=>'invoice','amount'=>'15.00','payload'=>['lines'=>[['description'=>'Original line','amount'=>'15.00']]]])->assertCreated()->json('data');
        $data=array_replace($this->payload('retail_invoice','STRUCT-LINK'),['amount'=>null,'source_type'=>'fiscal_document','source_id'=>$f['id'],'details'=>['company'=>['name'=>'Actual company']]]);
        $tampered=$data;$tampered['details']['lines']=[['description'=>'Fake row','quantity'=>1,'unit_price'=>'1.00','vat_basis_points'=>0]];
        $this->postJson(self::URL,$tampered)->assertUnprocessable();
        $doc=$this->postJson(self::URL,$data)->assertCreated()->assertJsonPath('data.amount','15.00')
            ->assertJsonPath('data.details.source_derived',true)->assertJsonPath('data.details.lines.0.description','Original line')->assertJsonPath('data.details.lines.0.source_amount','15.00')->json('data');
        DB::table('fiscal_documents')->where('id',$f['id'])->update(['payload'=>json_encode(['lines'=>[['description'=>'New draft line','amount'=>'15.00']]])]);
        $this->patchJson(self::URL.'/'.$doc['id'],$data+['version'=>1])->assertOk()->assertJsonPath('data.details.lines.0.description','Original line');
        $this->getJson(self::URL.'/'.$doc['id'])->assertOk()->assertJsonPath('data.details.lines.0.description','Original line');
        $this->assertDatabaseCount('fiscal_documents',1);
        $this->assertDatabaseCount('stock_movements',0);
    }

    public function test_attachment_scope_scan_status_and_file_permissions(): void
    {
        $file=['shop_id'=>$this->shop->id,'storage_key'=>'doc-a.pdf','filename'=>'doc-a.pdf','mime'=>'application/pdf','size'=>5,'title'=>'Business document','category'=>'document','scan_status'=>'pending'];
        $fileId=DB::table('private_files')->insertGetId($file);
        $other=DB::table('private_files')->insertGetId(array_replace($file,['shop_id'=>$this->shop()->id,'storage_key'=>'doc-b.pdf','scan_status'=>'clean']));
        $payload=$this->payload()+['attachment_id'=>$fileId];
        $this->postJson(self::URL,$payload)->assertUnprocessable();
        $this->postJson(self::URL,array_replace($payload,['attachment_id'=>$other]))->assertNotFound();
        DB::table('private_files')->where('id',$fileId)->update(['scan_status'=>'clean']);
        $doc=$this->postJson(self::URL,$payload)->assertCreated()->assertJsonPath('data.attachment.id',$fileId)->json('data');
        $this->login($this->user($this->shop,['financial.accounting','accounting.read','accounting.write']));
        $this->getJson(self::URL.'/'.$doc['id'])->assertOk()->assertJsonPath('data.attachment',null)->assertJsonPath('data.attachment_id',null);
        $this->patchJson(self::URL.'/'.$doc['id'],$this->payload()+['version'=>1])->assertOk()->assertJsonPath('data.attachment',null);
        $this->assertDatabaseHas('business_documents',['id'=>$doc['id'],'attachment_id'=>$fileId]);
        $this->postJson(self::URL,array_replace($payload,['number'=>'DOC-2']))->assertForbidden();
    }
}

