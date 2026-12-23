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

class StructuredFiscalDraftTest extends TestCase
{
    use RefreshDatabase;
    private const URL='/api/v1/administration/fiscal-documents';
    private Shop $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->shop=new Shop(['name'=>'Synthetic issuer','timezone'=>'Europe/Rome','address_line1'=>'Via Demo 1','city'=>'Roma']);
        $this->shop->status='active'; $this->shop->currency='EUR'; $this->shop->save();
        $this->login($this->user($this->shop,'owner'));
    }

    private function user(Shop $shop,string $role,array $overrides=[]): User
    {
        $user=User::factory()->create(['email'=>Str::uuid().'@example.test','password'=>'TestingPassword123!']);
        ShopMembership::create(['shop_id'=>$shop->id,'user_id'=>$user->id,'role_id'=>Role::where('name',$role)->value('id'),'permission_overrides'=>$overrides ?: null]);
        return $user;
    }

    private function login(User $user): void
    {
        Auth::forgetGuards();
        $this->postJson('/api/v1/auth/login',['email'=>$user->email,'password'=>'TestingPassword123!'])->assertOk();
        Auth::forgetGuards();
    }

    private function payload(): array
    {
        return ['document_type'=>'invoice','amount'=>'3.68','creation_key'=>(string)Str::uuid(),'payload'=>[
            'editor'=>['kind'=>'wholesale_invoice','document_on'=>'2026-12-22','issuer_vat_number'=>'IT-actual-test',
                'counterparty_input'=>['name'=>'Synthetic buyer','address_line1'=>'Via Demo 2'],
                'payment_method'=>'bank_transfer','payment_terms'=>'30 days','due_on'=>'2027-01-21'],
            'lines'=>[['description'=>'Demo line','quantity'=>3,'unit_net'=>'1.01','vat_basis_points'=>2150,'amount'=>'3.68']],
        ]];
    }

    public function test_structured_draft_calculates_exact_vat_and_retries_without_side_effects(): void
    {
        $payload=$this->payload();
        $draft=$this->postJson(self::URL,$payload)->assertCreated()
            ->assertJsonPath('data.amount_minor',368)->assertJsonPath('data.payload.editor.net_minor',303)
            ->assertJsonPath('data.payload.editor.vat_minor',65)->assertJsonPath('data.payload.editor.issuer.name','Synthetic issuer')
            ->assertJsonPath('data.payload.editor.issuer.vat_number','IT-actual-test')->assertJsonPath('data.payload.editor.counterparty.name','Synthetic buyer')
            ->assertJsonPath('data.payload.editor.payment.due_on','2027-01-21')->json('data');
        $this->postJson(self::URL,$payload)->assertCreated()->assertJsonPath('data.id',$draft['id']);
        $this->postJson(self::URL,array_replace($payload,['amount'=>'3.69']))->assertConflict();
        $this->getJson(self::URL.'?kind=wholesale_invoice')->assertOk()->assertJsonCount(1,'data');
        $this->getJson(self::URL.'?kind=retail_invoice')->assertOk()->assertJsonCount(0,'data');
        $invalid=$this->payload(); $invalid['amount']='3.69'; $this->postJson(self::URL,$invalid)->assertUnprocessable();
        $invalid=$this->payload(); $invalid['payload']['lines'][0]['amount']='3.69'; $this->postJson(self::URL,$invalid)->assertUnprocessable();
        unset($payload['creation_key']); $payload['version']=1; $payload['payload']['lines'][0]['description']='Updated description';
        $this->patchJson(self::URL.'/'.$draft['id'],$payload)->assertOk()->assertJsonPath('data.version',2);
        $this->patchJson(self::URL.'/'.$draft['id'],$payload)->assertConflict();
        $this->patchJson(self::URL.'/'.$draft['id'],['version'=>2,'document_type'=>'invoice','amount'=>'3.68','payload'=>['lines'=>[['description'=>'Downgrade','amount'=>'3.68']]]])->assertUnprocessable();
        $this->postJson(self::URL.'/'.$draft['id'].'/finalize',['version'=>2])->assertOk()->assertJsonPath('data.status','ready');
        $this->patchJson(self::URL.'/'.$draft['id'],array_replace($payload,['version'=>3]))->assertConflict();
        $this->postJson(self::URL.'/'.$draft['id'].'/submit')->assertConflict();
        $this->assertDatabaseCount('fiscal_documents',1);
        foreach (['stock_movements','receivables','payables','cash_movements','payment_entries','orders'] as $table) $this->assertDatabaseCount($table,0);
    }

    public function test_order_source_totals_and_payment_context_are_read_only_and_tenant_scoped(): void
    {
        $customer=$this->postJson('/api/v1/customers',['first_name'=>'Order','last_name'=>'Buyer','creation_key'=>(string)Str::uuid()])->assertCreated()->json('data.id');
        $other=$this->postJson('/api/v1/customers',['first_name'=>'Other','last_name'=>'Buyer','creation_key'=>(string)Str::uuid()])->assertCreated()->json('data.id');
        $order=$this->postJson('/api/v1/orders',['customer_id'=>$customer,'items'=>[['line_type'=>'service','name'=>'Consultation','unit_price'=>'11.10','quantity'=>2]],'discount_percent'=>'10','creation_key'=>(string)Str::uuid()])->assertCreated()->json('data');
        $order=$this->postJson('/api/v1/orders/'.$order['id'].'/confirm',['version'=>$order['version'],'creation_key'=>(string)Str::uuid()])->assertOk()->json('data');
        $payment=$this->postJson('/api/v1/receivables',['customer_id'=>$customer,'order_id'=>$order['id'],'reference'=>'Source invoice','due_on'=>'2027-01-01','creation_key'=>(string)Str::uuid()])->assertCreated()->json('data');
        $this->getJson('/api/v1/administration/fiscal-document-options?order_id='.$order['id'])->assertOk()
            ->assertJsonPath('data.order.total_minor',1998)->assertJsonPath('data.order.discount_minor',222)->assertJsonPath('data.order.payment.receivable_id',$payment['id'])
            ->assertJsonPath('data.customer.id',$customer);
        $p=['document_type'=>'invoice','order_id'=>$order['id'],'customer_id'=>$customer,'amount'=>'19.98','creation_key'=>(string)Str::uuid(),'payload'=>['editor'=>['kind'=>'retail_invoice','document_on'=>'2026-12-22']]];
        $this->postJson(self::URL,array_replace($p,['amount'=>'22.20']))->assertUnprocessable();
        $this->postJson(self::URL,array_replace($p,['customer_id'=>$other]))->assertUnprocessable();
        $bad=$p; $bad['payload']['editor']['due_on']='2027-01-02'; $this->postJson(self::URL,$bad)->assertUnprocessable();
        $draft=$this->postJson(self::URL,$p)->assertCreated()->assertJsonPath('data.payload.editor.discount_minor',222)
            ->assertJsonPath('data.payload.editor.vat_minor',null)->assertJsonPath('data.payload.lines.0.quantity',2)
            ->assertJsonPath('data.payload.lines.0.vat_basis_points',null)->assertJsonPath('data.payload.editor.payment.due_on','2027-01-01')->json('data');
        $this->postJson(self::URL,array_replace($p,['creation_key'=>(string)Str::uuid()]))->assertConflict();
        $this->assertDatabaseCount('receivables',1); $this->assertDatabaseCount('cash_movements',0); $this->assertDatabaseCount('payment_entries',0);
        $this->login($this->user($this->shop,'operator_accounting',['customers.read'=>false,'orders.read'=>false,'payments.read'=>false]));
        $this->getJson('/api/v1/administration/fiscal-document-options?order_id='.$order['id'])->assertForbidden();
        $this->getJson(self::URL.'?id='.$draft['id'])->assertOk()->assertJsonPath('data.0.payload.editor.source_restricted',true)->assertJsonPath('data.0.payload.editor.counterparty',null)->assertJsonCount(0,'data.0.payload.lines');
        $this->postJson(self::URL.'/'.$draft['id'].'/finalize',['version'=>1])->assertForbidden();
        $otherShop=new Shop(['name'=>'Other shop']);$otherShop->status='active';$otherShop->currency='EUR';$otherShop->save();
        $this->login($this->user($otherShop,'owner'));
        $this->getJson('/api/v1/administration/fiscal-document-options?order_id='.$order['id'])->assertNotFound();
        $this->getJson(self::URL.'?id='.$draft['id'])->assertOk()->assertJsonCount(0,'data');
    }
}
