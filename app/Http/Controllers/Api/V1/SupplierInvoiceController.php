<?php
namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\AccessCatalog;
use App\Services\Commerce\SupplierDocumentIdentity;
use App\Services\FinancialVisibility;
use App\Services\Operations\Access;
use App\Services\Operations\SupplierInvoiceWorkflow as Workflow;
use App\Tenancy\AdminShopMembership;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class SupplierInvoiceController extends Controller
{
    private function access(?string $action=null): void
    {
        FinancialVisibility::require(FinancialVisibility::ACCOUNTING);
        FinancialVisibility::require(FinancialVisibility::COST);
        Access::require('accounting.read');
        if($action===null)return;
        Access::require('accounting.write');
        $membership=app(TenantContext::class)->membership();
        if($membership->can('accounting.'.$action))return;
        $legacy=AccessCatalog::ROUTE_LEGACY_FALLBACK['accounting.'.$action]??[];
        if(!($membership instanceof AdminShopMembership)){
            abort_if(str_starts_with($membership->role->name,'operator_') || array_key_exists('accounting.'.$action,$membership->permission_overrides??[]),403,'This action is not included in your permissions.');
        }
        abort_unless(collect($legacy)->contains(fn($key)=>$membership->can($key)),403,'This action is not included in your permissions.');
    }
    private function method(): array{return ['required',Rule::in(Workflow::METHODS)];}
    private function termRules(string $prefix=''): array
    {
        return [$prefix.'method'=>$this->method(),$prefix.'days'=>'required|array|min:1|max:36',$prefix.'days.*'=>'required|integer|min:0|max:1095|distinct',
            $prefix.'basis'=>'required|in:invoice_date,end_of_month'];
    }
    private function vatRules(): array{return ['vat_rows'=>'required|array|min:1|max:300','vat_rows.*.description'=>'nullable|string|max:500','vat_rows.*.net_minor'=>'required|integer|min:0|max:9000000000000','vat_rows.*.vat_basis_points'=>'required|integer|min:0|max:10000'];}
    private function detailRules(bool $allowDelivery=true):array
    {
        return [...SupplierDocumentIdentity::rules(),
            'document_lines'=>'sometimes|nullable|array|min:1|max:300',
            'document_lines.*'=>'array:description,quantity,unit_net_minor,vat_basis_points,source_delivery_line_id'.($allowDelivery?',list_unit_net_minor,discount_basis_points':''),
            'document_lines.*.description'=>'required|string|max:500',
            'document_lines.*.quantity'=>'required|integer|min:1|max:1000000',
            'document_lines.*.unit_net_minor'=>'required|integer|min:0|max:9000000000000',
            'document_lines.*.list_unit_net_minor'=>$allowDelivery?'sometimes|integer|min:0|max:9000000000000':'prohibited',
            'document_lines.*.discount_basis_points'=>$allowDelivery?'sometimes|integer|min:0|max:10000':'prohibited',
            'document_lines.*.vat_basis_points'=>'required|integer|min:0|max:10000',
            'document_lines.*.source_delivery_line_id'=>$allowDelivery?'nullable|integer|min:1|distinct':'prohibited'];
    }
    private function invoiceRules(bool $update=false): array
    {
        return ['supplier_id'=>'required|integer|min:1','number'=>'required|string|max:100','invoice_date'=>'required|date_format:Y-m-d','received_on'=>'nullable|date_format:Y-m-d',
            'delivery_ids'=>'present|array|max:300','delivery_ids.*'=>'required|integer|min:1|distinct',
            ...$this->vatRules(),...$this->detailRules(),'installments'=>'required|array|min:1|max:36','installments.*.due_on'=>'required|date_format:Y-m-d',
            'installments.*.amount_minor'=>'required|integer|min:1|max:9000000000000','installments.*.method'=>$this->method(),
            'payment_terms'=>'nullable|array:method,days,basis','payment_terms.method'=>['required_with:payment_terms',Rule::in(Workflow::METHODS)],
            'payment_terms.days'=>'required_with:payment_terms|array|min:1|max:36','payment_terms.days.*'=>'required|integer|min:0|max:1095|distinct',
            'payment_terms.basis'=>'required_with:payment_terms|in:invoice_date,end_of_month','notes'=>'nullable|string|max:4000',
            'source_document_id'=>'nullable|integer|min:1','creation_key'=>$update?'prohibited':'required|uuid','version'=>$update?'required|integer|min:1':'prohibited'];
    }
    private function opRules():array{return ['version'=>'required|integer|min:1','creation_key'=>'required|uuid'];}
    private function paymentRules(bool $amount=true):array
    {
        return [...$this->opRules(),'paid_on'=>'required|date_format:Y-m-d|before_or_equal:'.now(app(TenantContext::class)->membership()->shop->timezone)->toDateString(),'reference'=>'nullable|string|max:150',
            'method'=>$amount?$this->method():['nullable',Rule::in(Workflow::METHODS)],'settlement_channel'=>['nullable',Rule::in(Workflow::CHANNELS)],
            ...($amount?['amount_minor'=>'required|integer|min:1|max:9000000000000','quick_settlement'=>'nullable|boolean']:[])];
    }
    private function reversalRules():array{return [...$this->opRules(),'paid_on'=>'required|date_format:Y-m-d|before_or_equal:'.now(app(TenantContext::class)->membership()->shop->timezone)->toDateString(),'reason'=>'required|string|min:3|max:2000'];}
    private function filters(Request $r,array $statuses,array $extra=[]):array
    {
        return $r->validate(['supplier_id'=>'nullable|integer|min:1','status'=>['nullable',Rule::in($statuses)],'query'=>'nullable|string|max:100',
            'from'=>'nullable|date_format:Y-m-d','to'=>'nullable|date_format:Y-m-d|after_or_equal:from','page'=>'nullable|integer|min:1',...$extra]);
    }
    public function options(Request $r,Workflow $w){$this->access();$d=$r->validate(['supplier_id'=>'nullable|integer|min:1']);return ['data'=>$w->options($d['supplier_id']??null)];}
    public function invoices(Request $r,Workflow $w){$this->access();return $w->invoices($this->filters($r,['draft','confirmed','open','partial','paid','overdue']));}
    public function invoice(Workflow $w,int $id){$this->access();return ['data'=>$w->invoice($id)];}
    public function createInvoice(Request $r,Workflow $w){$this->access('create');return response()->json(['data'=>$w->invoice($w->saveInvoice($r->validate($this->invoiceRules()),$r->user()->id))],201);}
    public function updateInvoice(Request $r,Workflow $w,int $id){
        $this->access('edit');$row=$w->find('supplier_invoices',$id);
        if($row->status==='confirmed'){
            abort_if(array_diff(array_keys($r->all()),['version','number','notes','source_document_id']),422,'Only reference, notes and attachment may change after confirmation.');
            $data=$r->validate(['version'=>'required|integer|min:1','number'=>'sometimes|required|string|max:100','notes'=>'sometimes|nullable|string|max:4000','source_document_id'=>'sometimes|nullable|integer|min:1']);
        }else $data=$r->validate($this->invoiceRules(true));
        return ['data'=>$w->invoice($w->saveInvoice($data,$r->user()->id,$id))];
    }
    public function confirm(Request $r,Workflow $w,int $id){$this->access('post');return ['data'=>$w->invoice($w->confirm($id,$r->validate($this->opRules()),$r->user()->id))];}
    public function settle(Request $r,Workflow $w,int $id){$this->access('post');return ['data'=>$w->invoice($w->settle($id,$r->validate($this->paymentRules(false)),$r->user()->id))];}
    public function reverseQuick(Request $r,Workflow $w,int $id){$this->access('post');return ['data'=>$w->invoice($w->reverseQuick($id,$r->validate($this->reversalRules()),$r->user()->id))];}
    public function schedule(Request $r,Workflow $w){$this->access();return $w->schedule($this->filters($r,['open','partial','paid','overdue'],['method'=>['nullable',Rule::in(Workflow::METHODS)],'invoice_id'=>'nullable|integer|min:1']));}
    public function installment(Workflow $w,int $id){$this->access();return ['data'=>$w->installment($id)];}
    public function payment(Request $r,Workflow $w,int $id){$this->access('post');return response()->json(['data'=>$w->installment($w->payment($id,$r->validate($this->paymentRules()),$r->user()->id))],201);}
    public function reversePayment(Request $r,Workflow $w,int $id,int $entry){$this->access('post');return ['data'=>$w->installment($w->reversePayment($id,$entry,$r->validate($this->reversalRules()),$r->user()->id))];}
    public function defaults(Workflow $w,int $supplier){$this->access();return ['data'=>$w->defaults($supplier)];}
    public function saveDefaults(Request $r,Workflow $w,int $supplier){$this->access('edit');return ['data'=>$w->saveDefaults($supplier,$r->validate([...$this->termRules(),'version'=>'nullable|integer|min:1']),$r->user()->id)];}
    public function advances(Request $r,Workflow $w){$this->access();return $w->advances($this->filters($r,['available','reversed'],['delivery_id'=>'nullable|integer|min:1']));}
    public function advance(Workflow $w,int $id){$this->access();return ['data'=>$w->advance($id)];}
    public function createAdvance(Request $r,Workflow $w){$this->access('post');$rules=$this->paymentRules();unset($rules['version'],$rules['quick_settlement']);
        return response()->json(['data'=>$w->advance($w->createAdvance($r->validate([...$rules,'delivery_id'=>'required|integer|min:1']),$r->user()->id))],201);}
    private function allocationRules():array{return [...$this->opRules(),'installment_id'=>'required|integer|min:1','installment_version'=>'nullable|integer|min:1','amount_minor'=>'required|integer|min:1|max:9000000000000','applied_on'=>'nullable|date_format:Y-m-d|before_or_equal:'.now(app(TenantContext::class)->membership()->shop->timezone)->toDateString()];}
    public function applyAdvance(Request $r,Workflow $w,int $id){$this->access('post');return ['data'=>$w->advance($w->applyAdvance($id,$r->validate($this->allocationRules()),$r->user()->id))];}
    public function reverseAdvance(Request $r,Workflow $w,int $id){$this->access('post');return ['data'=>$w->advance($w->reverseAdvance($id,$r->validate($this->reversalRules()),$r->user()->id))];}
    public function credits(Request $r,Workflow $w){$this->access();return $w->credits($this->filters($r,['available','reversed']));}
    public function credit(Workflow $w,int $id){$this->access();return ['data'=>$w->credit($id)];}
    public function createCredit(Request $r,Workflow $w){$this->access('create');$d=$r->validate(['supplier_id'=>'required|integer|min:1','invoice_id'=>'nullable|integer|min:1','number'=>'required|string|max:100',
        'credit_date'=>'required|date_format:Y-m-d','notes'=>'nullable|string|max:4000','source_document_id'=>'nullable|integer|min:1','creation_key'=>'required|uuid',...$this->vatRules(),...$this->detailRules(false)]);
        return response()->json(['data'=>$w->credit($w->createCredit($d,$r->user()->id))],201);}
    public function updateCredit(Request $r,Workflow $w,int $id){
        $this->access('edit');
        abort_if(array_diff(array_keys($r->all()),['version','notes','source_document_id']),422,'Only credit reference notes and attachment may be edited after registration.');
        $d=$r->validate(['version'=>'required|integer|min:1','notes'=>'sometimes|nullable|string|max:4000','source_document_id'=>'sometimes|nullable|integer|min:1']);
        return ['data'=>$w->credit($w->updateCredit($id,$d,$r->user()->id))];
    }
    public function applyCredit(Request $r,Workflow $w,int $id){$this->access('post');return ['data'=>$w->credit($w->applyCredit($id,$r->validate($this->allocationRules()),$r->user()->id))];}
    public function reverseCredit(Request $r,Workflow $w,int $id){$this->access('post');return ['data'=>$w->credit($w->reverseCredit($id,$r->validate([...$this->opRules(),'reason'=>'required|string|min:3|max:2000']),$r->user()->id))];}
}
