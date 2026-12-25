<?php
namespace App\Services\Operations;

use App\Models\Payable;
use App\Models\PayablePaymentEntry;
use App\Models\PrivateFile;
use App\Models\Shop;
use App\Models\Supplier;
use App\Services\Audit;
use App\Services\Commerce\Money;
use App\Services\Commerce\ShopLock;
use App\Services\Commerce\SupplierDocumentIdentity;
use App\Services\FinancialVisibility;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class SupplierInvoiceWorkflow
{
    public const METHODS = ['rid_sdd','riba','bank_transfer','cash_on_delivery','cash','card','cheque','other'];
    public const CHANNELS = ['cash','card','bank_transfer','other'];

    public function shopId(): int { return app(TenantContext::class)->id(); }
    public function q(string $table) { return DB::table($table)->where('shop_id', $this->shopId()); }
    public function find(string $table, int $id, bool $lock = false): object
    {
        $q = $this->q($table)->where('id', $id);
        if ($lock) $q->lockForUpdate();
        $row = $q->first();
        abort_unless($row, 404, 'Record not found.');
        return $row;
    }
    private function insert(string $table, array $fields): int
    {
        return DB::table($table)->insertGetId(['shop_id'=>$this->shopId(), ...$fields]);
    }
    private function update(string $table, int $id, array $fields): void
    {
        $this->q($table)->where('id',$id)->update($fields);
    }
    private function version(object $row, int $version): void
    {
        abort_unless((int)$row->version === $version, 409, 'Record changed. Refresh before continuing.');
    }
    private function hash(array $data): string
    {
        return hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
    }
    private function operation(string $action, array $data, int $actor, callable $work): int
    {
        return DB::transaction(function () use ($action,$data,$actor,$work) {
            $shop = ShopLock::acquire();
            $key = $data['creation_key'];
            $hash = $this->hash($data);
            if ($old = $this->q('supplier_finance_operations')->where('creation_key',$key)->first()) {
                abort_unless($old->action === $action && hash_equals($old->request_hash,$hash),409,'Request key was used with different details.');
                return (int)$old->subject_id;
            }
            $id = $work($shop);
            $this->insert('supplier_finance_operations',['creation_key'=>$key,'action'=>$action,'subject_id'=>$id,'request_hash'=>$hash,'created_at'=>now()]);
            Audit::record('supplier_finance.'.$action,$shop->id,$actor,'supplier_finance',$id);
            return $id;
        },3);
    }
    private function supplier(int $id, bool $active = false): array
    {
        $q=Supplier::query()->whereKey($id);
        if ($active) $q->where('active',true);
        return $q->firstOrFail(['id','code','name','address','vat_number','tax_code'])->toArray();
    }
    private function validateAttachment(?int $id): void
    {
        if (!$id) return;
        Access::require('files.read');
        FinancialVisibility::require(FinancialVisibility::COST);
        $f=PrivateFile::query()->findOrFail($id);
        abort_unless($f->category === PrivateFile::SUPPLIER_RECEIPT && $f->scan_status === 'clean' && !$f->archived_at
            && !$f->customer_id && !$f->optical_record_id && in_array($f->mime,['application/pdf','image/jpeg','image/png'],true),422,'Select a clean supplier document.');
    }
    private function amount(int $n): int
    {
        abort_unless($n>0 && $n<=Money::MAX_AMOUNT,422,'Amount must be positive and within the supported limit.');
        return $n;
    }
    private function vat(array $rows): array
    {
        $net=$vat=0; $out=[];
        foreach ($rows as $r) {
            $n=(int)$r['net_minor']; $bp=(int)$r['vat_basis_points'];
            abort_unless($n>=0 && $n<=Money::MAX_AMOUNT && $bp>=0 && $bp<=10000,422,'Invalid VAT row.');
            $v=intdiv($n*$bp+5000,10000);
            $out[]=['description'=>trim($r['description']??''),'net_minor'=>$n,'vat_basis_points'=>$bp,'vat_minor'=>$v,'gross_minor'=>$n+$v];
            $net+=$n; $vat+=$v;
            abort_if($net+$vat>Money::MAX_AMOUNT,422,'Invoice amount exceeds the supported limit.');
        }
        $gross=$this->amount($net+$vat);
        return ['vat_rows'=>json_encode($out,JSON_THROW_ON_ERROR),'net_minor'=>$net,'vat_minor'=>$vat,'gross_minor'=>$gross];
    }
    private function details(?array $lines,array $totals,array $deliveryIds=[],?int $supplierId=null):?array
    {
        if($lines===null)return null;
        $actual=[];$expected=[];$out=[];$aggregate=0;
        foreach(json_decode($totals['vat_rows'],true,512,JSON_THROW_ON_ERROR) as $v){
            $rate=(int)$v['vat_basis_points'];
            $expected[$rate]=[($expected[$rate][0]??0)+(int)$v['net_minor'],($expected[$rate][1]??0)+(int)$v['vat_minor']];
        }
        foreach($lines as $line){
            $qty=(int)$line['quantity'];$unit=(int)$line['unit_net_minor'];$rate=(int)$line['vat_basis_points'];
            abort_if($qty<1 || $unit<0 || $unit>intdiv(Money::MAX_AMOUNT,$qty) || $rate<0 || $rate>10000,422,'Invalid item line quantity, price or VAT.');
            $desc=trim($line['description']);abort_if($desc==='',422,'Enter a description for every document line.');
            $net=$qty*$unit;$tax=intdiv($net*$rate+5000,10000);$aggregate+=$net+$tax;
            abort_if($aggregate>Money::MAX_AMOUNT,422,'Document line amounts exceed the supported limit.');
            $entry=['description'=>$desc,'quantity'=>$qty,'unit_net_minor'=>$unit,'vat_basis_points'=>$rate,'net_minor'=>$net,'vat_minor'=>$tax,'gross_minor'=>$net+$tax];
            // Optional, explicitly verified invoice discount metadata; preserve the existing actual-unit net and VAT ledger.
            // Round once per unit, then multiply by the invoiced quantity. Never infer this list price from a DDT/catalogue.
            $hasList=array_key_exists('list_unit_net_minor',$line);$hasDiscount=array_key_exists('discount_basis_points',$line);
            abort_if($hasList!==$hasDiscount,422,'Enter both the verified list unit net and discount percentage, or omit both.');
            if($hasList){
                $list=(int)$line['list_unit_net_minor'];$discount=(int)$line['discount_basis_points'];
                abort_if($line['list_unit_net_minor']===null || $line['discount_basis_points']===null || $list<0 || $list>Money::MAX_AMOUNT || $discount<0 || $discount>10000,422,'Invalid verified list price or discount percentage.');
                $actualUnit=intdiv($list*(10000-$discount)+5000,10000);
                abort_unless($actualUnit===$unit,422,'Discounted list price must match the actual unit net exactly (rounded per unit).');
                $entry+=['list_unit_net_minor'=>$list,'discount_basis_points'=>$discount];
            }
            $source=$line['source_delivery_line_id']??null;
            if($source){
                $l=$this->q('supplier_delivery_lines')->where('id',$source)->whereIn('delivery_id',$deliveryIds)->first();
                abort_unless($l && $supplierId && $this->q('supplier_deliveries')->where('id',$l->delivery_id)->where('supplier_id',$supplierId)->exists(),422,'Item source must belong to a selected delivery from this supplier.');
                $entry+=[
                    'source_delivery_line_id'=>(int)$l->id,'source_delivery_id'=>(int)$l->delivery_id,'product_id'=>(int)$l->product_id,
                    'product_name'=>$l->product_name,'product_sku'=>$l->product_sku,
                    'received_quantity'=>(int)$l->quantity-(int)$l->returned_quantity,
                ];
            }
            $actual[$rate]=[($actual[$rate][0]??0)+$net,($actual[$rate][1]??0)+$tax];$out[]=$entry;
        }
        ksort($expected);ksort($actual);
        abort_unless($expected===$actual,422,'Document item lines must match the actual invoice VAT breakdown exactly, by rate and minor unit.');
        return $out;
    }
    private function identity(Shop $shop,int $supplier,array $data,?object $old=null):array
    {
        $previous=$old && $old->document_identity?json_decode($old->document_identity,true,512,JSON_THROW_ON_ERROR):null;
        return SupplierDocumentIdentity::capture($shop,Supplier::query()->findOrFail($supplier),$data['company_identity']??null,$previous);
    }
    private function terms(?array $terms): ?array
    {
        if (!$terms) return null;
        $days=array_map('intval',$terms['days']);
        abort_unless(count($days)>0 && count($days)<=36 && min($days)>=0 && max($days)<=1095 && $days===array_values(array_unique($days)),422,'Enter a valid payment day sequence.');
        $sorted=$days; sort($sorted);
        abort_unless($sorted===$days,422,'Payment days must be strictly increasing.');
        return ['method'=>$terms['method'],'days'=>$days,'basis'=>$terms['basis']];
    }
    private function plan(array $rows,int $gross): array
    {
        $sum=0;$out=[];$last='';
        foreach ($rows as $index=>$r) {
            $amount=$this->amount((int)$r['amount_minor']); $date=$r['due_on'];
            abort_if($last!=='' && $last >= $date,422,'Installment due dates must be strictly increasing.');
            $last=$date; $sum+=$amount;
            $out[]=['installment_number'=>$index+1,'due_on'=>$date,'amount_minor'=>$amount,'method'=>$r['method']];
        }
        abort_unless($sum===$gross,422,'Installments must exactly equal the document gross total.');
        return $out;
    }
    private function delivery(int $id,int $supplier,?int $invoice=null): object
    {
        $d=$this->find('supplier_deliveries',$id,true);
        abort_if($this->q('vista_warehouse_receipts')->where('source_type','supplier_delivery')->where('source_id',$id)->exists(),409,'This Vista Warehouse delivery was paid through Seller Wallet. Do not create a second payable; reconcile the external settlement separately.');
        abort_unless((int)$d->supplier_id===$supplier && in_array($d->status,['confirmed','corrected'],true),422,'Delivery is not eligible for this supplier invoice.');
        $linked=$this->q('supplier_invoice_deliveries')->where('delivery_id',$id)->first();
        abort_if($linked && (int)$linked->invoice_id!==$invoice,409,'Delivery is already invoiced.');
        return $d;
    }
    private function normalized(string $number): string { return mb_strtoupper(trim($number)); }
    private function invoiceFields(array $data,Shop $shop,?int $id): array
    {
        $supplier=(int)$data['supplier_id'];$this->supplier($supplier,true);
        $old=$id?$this->find('supplier_invoices',$id):null;
        $source=array_key_exists('source_document_id',$data)?$data['source_document_id']:($old?->source_document_id??null);
        if(array_key_exists('source_document_id',$data) && ($id || $source)){Access::require('files.read');$this->validateAttachment($source?(int)$source:null);}
        $number=trim($data['number']);$norm=$this->normalized($number);$year=(int)substr($data['invoice_date'],0,4);
        abort_if($number==='',422,'Invoice number is required.');
        abort_if($this->q('supplier_invoices')->where('supplier_id',$supplier)->where('document_year',$year)->where('number_normalized',$norm)->when($id,fn($q)=>$q->where('id','!=',$id))->exists(),409,'Duplicate invoice number for this supplier and year.');
        abort_if(Payable::query()->where('supplier_id',$supplier)->whereRaw('UPPER(TRIM(invoice_number)) = ?',[$norm])->exists(),409,'This invoice already has a legacy payable.');
        $deliveryIds=array_values(array_map('intval',$data['delivery_ids']??[]));
        abort_unless(count($deliveryIds)===count(array_unique($deliveryIds)),422,'Each delivery may only be listed once.');
        foreach ($deliveryIds as $deliveryId) {
            $d=$this->delivery($deliveryId,$supplier,$id);
            abort_unless($d->currency===$shop->currency,422,'Delivery currency differs from invoice currency.');
        }
        $totals=$this->vat($data['vat_rows']);
        $lineInput=array_key_exists('document_lines',$data)?$data['document_lines']:($old && $old->document_lines?json_decode($old->document_lines,true,512,JSON_THROW_ON_ERROR):null);
        $lines=$this->details($lineInput,$totals,$deliveryIds,$supplier);
        $plan=$this->plan($data['installments'],$totals['gross_minor']);
        $terms=$this->terms($data['payment_terms']??null);
        return ['document_identity'=>json_encode($this->identity($shop,$supplier,$data,$old),JSON_THROW_ON_ERROR),'document_lines'=>$lines===null?null:json_encode($lines,JSON_THROW_ON_ERROR),'supplier_id'=>$supplier,'number'=>$number,'number_normalized'=>$norm,'document_year'=>$year,
            'invoice_date'=>$data['invoice_date'],'received_on'=>$data['received_on']??null,'delivery_ids'=>json_encode($deliveryIds),
            ...$totals,'installment_plan'=>json_encode($plan),'payment_terms'=>$terms?json_encode($terms):null,'currency'=>$shop->currency,
            'price_decimals'=>Money::precision($shop->currency),'notes'=>$data['notes']??null,'source_document_id'=>$source];
    }
    public function saveInvoice(array $data,int $actor,?int $id=null): int
    {
        if(!$id) return $this->operation('invoice.create',$data,$actor,function(Shop $shop)use($data,$actor){
            return $this->insert('supplier_invoices',[...$this->invoiceFields($data,$shop,null),'status'=>'draft','version'=>1,'created_by'=>$actor,'created_at'=>now(),'updated_at'=>now()]);
        });
        return DB::transaction(function()use($data,$actor,$id){
            $shop=ShopLock::acquire();$row=$this->find('supplier_invoices',$id,true);$this->version($row,(int)$data['version']);
            if($row->status==='confirmed'){
                abort_if(array_diff(array_keys($data),['version','number','notes','source_document_id']),422,'Only invoice reference, notes and attachment may change after confirmation.');
                $fields=array_intersect_key($data,array_flip(['number','notes','source_document_id']));
                if(array_key_exists('source_document_id',$fields)){Access::require('files.read');$this->validateAttachment($fields['source_document_id']);}
                if(array_key_exists('number',$fields)){
                    $fields['number']=trim($fields['number']);$norm=$this->normalized($fields['number']);
                    abort_if($norm==='',422,'Invoice number is required.');
                    abort_if($this->q('supplier_invoices')->where('supplier_id',$row->supplier_id)->where('document_year',$row->document_year)->where('number_normalized',$norm)->where('id','!=',$id)->exists(),409,'Duplicate supplier invoice number.');
                    abort_if(Payable::query()->where('supplier_id',$row->supplier_id)->whereRaw('UPPER(TRIM(invoice_number)) = ?',[$norm])->exists(),409,'This invoice already has a legacy payable.');
                    $fields['number_normalized']=$norm;
                    $payable=Payable::query()->lockForUpdate()->findOrFail($row->payable_id);
                    $payable->reference='Supplier invoice '.$fields['number'];$payable->version++;$payable->save();
                }
                $this->update('supplier_invoices',$id,[...$fields,'version'=>$row->version+1,'updated_at'=>now()]);
            }else{
                $this->update('supplier_invoices',$id,[...$this->invoiceFields($data,$shop,$id),'version'=>$row->version+1,'updated_at'=>now()]);
            }
            Audit::record('supplier_invoice.updated',$shop->id,$actor,'supplier_invoice',$id);
            return $id;
        },3);
    }
    private function rows(string $table,string $key,int $id): array
    {
        return $this->q($table)->where($key,$id)->orderBy('id')->get()->map(fn($r)=>(array)$r)->all();
    }
    private function publicDelivery(object $r): array
    {
        $out=array_intersect_key((array)$r,array_flip(['id','supplier_id','number','document_date','received_on','status','net_minor','vat_minor','gross_minor','currency','price_decimals']));
        $lines=$this->q('supplier_delivery_lines')->where('delivery_id',$r->id)->orderBy('id')->get();
        $out['lines']=$lines->map(fn($l)=>['id'=>(int)$l->id,'product_id'=>(int)$l->product_id,'product_name'=>$l->product_name,'product_sku'=>$l->product_sku,'description'=>$l->description?:$l->product_name,'quantity'=>(int)$l->quantity,'returned_quantity'=>(int)$l->returned_quantity,'received_quantity'=>(int)$l->quantity-(int)$l->returned_quantity,'unit_net_minor'=>(int)$l->unit_cost_minor,'vat_basis_points'=>(int)$l->vat_basis_points])->values()->all();
        $out['quantity']=array_sum(array_column($out['lines'],'received_quantity'));
        $out['vat_rows']=$lines->filter(fn($l)=>$l->quantity>$l->returned_quantity)->map(function($l){
            $net=(int)$l->unit_cost_minor*((int)$l->quantity-(int)$l->returned_quantity);$vat=intdiv($net*(int)$l->vat_basis_points+5000,10000);
            return ['description'=>$l->description?:$l->product_name,'net_minor'=>$net,'vat_basis_points'=>(int)$l->vat_basis_points,'vat_minor'=>$vat,'gross_minor'=>$net+$vat];
        })->values()->all();
        return $out;
    }
    public function invoice(int $id): array
    {
        $r=$this->find('supplier_invoices',$id);$data=(array)$r;
        unset($data['number_normalized'],$data['shop_id']);
        foreach(['delivery_ids','vat_rows','installment_plan','payment_terms','document_identity','document_lines'] as $f)$data[$f]=$r->$f===null?null:json_decode($r->$f,true,512,JSON_THROW_ON_ERROR);
        $data['supplier']=$this->supplier((int)$r->supplier_id);$data['company_current']=SupplierDocumentIdentity::company(app(TenantContext::class)->membership()->shop);
        $ids=$data['delivery_ids'];
        $data['deliveries']=$ids?$this->q('supplier_deliveries')->whereIn('id',$ids)->get()->map(fn($d)=>$this->publicDelivery($d))->all():[];
        $installments=$this->q('supplier_invoice_installments')->where('invoice_id',$id)->orderBy('installment_number')->get();
        $data['installments']=$r->status==='confirmed'?$installments->map(fn($s)=>$this->installment((int)$s->id))->all():$data['installment_plan'];
        $data['paid_minor']=(int)$installments->sum('paid_minor');$data['balance_minor']=(int)$r->gross_minor-$data['paid_minor'];
        $data['payment_status']=$r->status==='draft'?'draft':($data['balance_minor']===0?'paid':($installments->contains(fn($s)=>$this->status($s)==='overdue')?'overdue':($data['paid_minor']>0?'partial':'open')));
        $data['can_reverse_quick_settlement']=$this->q('supplier_invoice_settlements')->where('invoice_id',$id)->where('status','posted')->exists();
        if(!Access::can('files.read'))$data['source_document_id']=null;
        return $data;
    }
    public function invoices(array $filters): array
    {
        $q=$this->q('supplier_invoices')->when($filters['supplier_id']??null,fn($q,$v)=>$q->where('supplier_id',$v))
            ->when(in_array($filters['status']??null,['draft','confirmed'],true),fn($q)=>$q->where('status',$filters['status']))
            ->when($filters['query']??null,fn($q,$v)=>$q->where(fn($nested)=>$nested->where('number','like','%'.$v.'%')->orWhereIn('supplier_id',Supplier::query()->where('name','like','%'.$v.'%')->select('id'))))
            ->when($filters['from']??null,fn($q,$v)=>$q->whereDate('invoice_date','>=',$v))
            ->when($filters['to']??null,fn($q,$v)=>$q->whereDate('invoice_date','<=',$v));
        $status=$filters['status']??null;
        $overdue=$this->q('supplier_invoice_installments')->whereColumn('paid_minor','<','amount_minor')->whereDate('due_on','<',$this->today())->select('invoice_id');
        if($status==='overdue')$q->whereIn('id',$overdue);
        if(in_array($status,['open','partial','paid'],true)){
            $amounts=$this->q('supplier_invoice_installments')->select('invoice_id')->groupBy('invoice_id');
            match($status){'open'=>$amounts->havingRaw('SUM(paid_minor) = 0'),'partial'=>$amounts->havingRaw('SUM(paid_minor) > 0 AND SUM(paid_minor) < SUM(amount_minor)'),'paid'=>$amounts->havingRaw('SUM(paid_minor) = SUM(amount_minor)')};
            $q->whereIn('id',$amounts);if($status!=='paid')$q->whereNotIn('id',$overdue);
        }
        return $q->orderByDesc('invoice_date')->orderByDesc('id')->paginate(30)->through(fn($r)=>$this->invoice((int)$r->id))->toArray();
    }
    public function confirm(int $id,array $data,int $actor): int
    {
        return $this->operation('invoice.confirm.'.$id,$data,$actor,function(Shop $shop)use($id,$data,$actor){
            $r=$this->find('supplier_invoices',$id,true);$this->version($r,(int)$data['version']);
            abort_unless($r->status==='draft',409,'Invoice is already confirmed.');
            abort_unless($r->currency===$shop->currency,409,'Shop currency changed since this draft.');
            $this->supplier((int)$r->supplier_id);
            $this->validateAttachment($r->source_document_id?(int)$r->source_document_id:null);
            abort_if(Payable::query()->where('supplier_id',$r->supplier_id)->whereRaw('UPPER(TRIM(invoice_number)) = ?',[$r->number_normalized])->exists(),409,'This invoice already has a legacy payable.');
            $deliveryIds=json_decode($r->delivery_ids,true,512,JSON_THROW_ON_ERROR);
            foreach($deliveryIds as $deliveryId)$this->delivery((int)$deliveryId,(int)$r->supplier_id);
            if($r->document_lines){
                $saved=json_decode($r->document_lines,true,512,JSON_THROW_ON_ERROR);
                $checked=$this->details($saved,['vat_rows'=>$r->vat_rows],$deliveryIds,(int)$r->supplier_id);
                abort_unless($checked===$saved,409,'Linked delivery quantities changed. Review and save the invoice draft before confirming.');
            }
            $plan=json_decode($r->installment_plan,true,512,JSON_THROW_ON_ERROR);
            $payable=Payable::create(['supplier_id'=>$r->supplier_id,'purchase_order_id'=>null,'reference'=>'Supplier invoice '.$r->number,
                'invoice_number'=>null,'currency'=>$r->currency,'price_decimals'=>$r->price_decimals,'amount_minor'=>$r->gross_minor,
                'due_on'=>$plan[0]['due_on'],'status'=>'open','notes'=>$r->notes,'version'=>1,'creation_key'=>(string)Str::uuid(),
                'creation_hash'=>$this->hash(['supplier_invoice_id'=>$id,'gross_minor'=>$r->gross_minor]),'created_by'=>$actor]);
            $this->update('supplier_invoices',$id,['status'=>'confirmed','payable_id'=>$payable->id,'confirmed_by'=>$actor,'confirmed_at'=>now(),'version'=>$r->version+1,'updated_at'=>now()]);
            foreach($deliveryIds as $deliveryId)$this->insert('supplier_invoice_deliveries',['invoice_id'=>$id,'delivery_id'=>$deliveryId]);
            $ids=[];
            foreach($plan as $row)$ids[]=$this->insert('supplier_invoice_installments',['invoice_id'=>$id,...$row,'paid_minor'=>0,'version'=>1,'created_at'=>now(),'updated_at'=>now()]);
            // Prior COD is already money out. Linking the invoice applies that
            // money to exact outstanding installments without recording cash again.
            foreach($this->q('supplier_advances')->whereIn('delivery_id',$deliveryIds)->where('status','available')->orderBy('paid_on')->orderBy('id')->lockForUpdate()->get() as $advance){
                foreach($ids as $installmentId){
                    $available=(int)$advance->amount_minor-(int)$advance->allocated_minor;
                    if($available<=0)break;
                    $installment=$this->find('supplier_invoice_installments',$installmentId,true);
                    $amount=min($available,(int)$installment->amount_minor-(int)$installment->paid_minor);
                    if($amount<=0)continue;
                    $this->allocateEntry($shop,$installment,$amount,$advance->method,$advance->paid_on,$advance->reference,null,$actor,'advance',(int)$advance->id,null,null);
                    $advance->allocated_minor+=(int)$amount;
                }
            }
            return $id;
        });
    }

    private function today(): string {return now(app(TenantContext::class)->membership()->shop->timezone)->toDateString();}
    private function status(object $s): string
    {
        if((int)$s->paid_minor===(int)$s->amount_minor)return 'paid';
        if($s->due_on<$this->today())return 'overdue';
        return (int)$s->paid_minor>0?'partial':'open';
    }
    public function installment(int $id): array
    {
        $s=$this->find('supplier_invoice_installments',$id);$i=$this->find('supplier_invoices',(int)$s->invoice_id);
        $data=(array)$s;unset($data['shop_id']);
        $entries=[];
        foreach($this->q('supplier_settlement_allocations')->where('installment_id',$id)->orderBy('id')->get() as $a){
            $entry=PayablePaymentEntry::with('actor:id,name')->findOrFail($a->payable_entry_id);
            $e=$entry->toArray();unset($e['shop_id']);
            $e['source_kind']=$a->kind==='reversal' ? ($a->advance_id?'advance':($a->credit_id?'credit':'direct')) : $a->kind;
            $e['quick_settlement']=$a->quick_batch_id!==null;$e['settlement_channel']=$a->settlement_channel;
            $e['reversed']=$this->q('supplier_settlement_allocations')->where('reverses_id',$a->id)->exists();
            $entries[]=$e;
        }
        return [...$data,'payable_id'=>$i->payable_id,'supplier_id'=>$i->supplier_id,'supplier'=>$this->supplier((int)$i->supplier_id),
            'invoice_number'=>$i->number,'invoice_date'=>$i->invoice_date,'currency'=>$i->currency,'price_decimals'=>$i->price_decimals,
            'balance_minor'=>(int)$s->amount_minor-(int)$s->paid_minor,'status'=>$this->status($s),'entries'=>$entries];
    }
    public function schedule(array $filters): array
    {
        $q=$this->q('supplier_invoice_installments')->whereIn('invoice_id',$this->q('supplier_invoices')->where('status','confirmed')
            ->when($filters['supplier_id']??null,fn($q,$v)=>$q->where('supplier_id',$v))
            ->when($filters['query']??null,fn($q,$v)=>$q->where('number','like','%'.$v.'%'))->select('id'))
            ->when($filters['invoice_id']??null,fn($q,$v)=>$q->where('invoice_id',$v))
            ->when($filters['from']??null,fn($q,$v)=>$q->whereDate('due_on','>=',$v))
            ->when($filters['to']??null,fn($q,$v)=>$q->whereDate('due_on','<=',$v))
            ->when($filters['method']??null,fn($q,$v)=>$q->where('method',$v));
        $today=$this->today();
        match($filters['status']??null){
            'paid'=>$q->whereColumn('paid_minor','amount_minor'),
            'open'=>$q->where('paid_minor',0)->whereDate('due_on','>=',$today),
            'partial'=>$q->where('paid_minor','>',0)->whereColumn('paid_minor','<','amount_minor')->whereDate('due_on','>=',$today),
            'overdue'=>$q->whereColumn('paid_minor','<','amount_minor')->whereDate('due_on','<',$today),
            default=>null
        };
        return $q->orderBy('due_on')->orderBy('id')->paginate(50)->through(fn($r)=>$this->installment((int)$r->id))->toArray();
    }
    private function channel(string $method,?string $requested): ?string
    {
        if($method==='cash_on_delivery'){
            abort_unless(in_array($requested,self::CHANNELS,true),422,'Select the actual COD settlement channel.');
            return $requested;
        }
        return match($method){'cash'=>'cash','card'=>'card','other'=>'other',default=>'bank_transfer'};
    }
    private function currency(Shop $shop,object $record): void
    {
        abort_unless($shop->currency===$record->currency,409,'Shop currency no longer matches the posted document.');
    }
    private function cash(Shop $shop,array $data,int $actor): int
    {
        return app(FinancialAdministration::class)->cash($shop,[...$data,'creation_key'=>(string)Str::uuid()],$actor)->id;
    }
    private function bumpSettlement(object $s, int $delta, Payable $payable,object $invoice): void
    {
        $new=(int)$s->paid_minor+$delta;
        abort_unless($new>=0 && $new<=(int)$s->amount_minor,422,'Settlement exceeds the outstanding installment.');
        $this->update('supplier_invoice_installments',(int)$s->id,['paid_minor'=>$new,'version'=>$s->version+1,'updated_at'=>now()]);
        $payable->version++;$payable->save();
        $this->update('supplier_invoices',(int)$invoice->id,['version'=>$invoice->version+1,'updated_at'=>now()]);
    }

    /** Canonical payable entries are the only outstanding-balance ledger. */
    private function allocateEntry(Shop $shop,object $s,int $amount,string $method,string $paidOn,?string $reference,?string $channel,int $actor,string $kind='direct',?int $advance=null,?int $credit=null,?int $batch=null): int
    {
        $amount=$this->amount($amount);$i=$this->find('supplier_invoices',(int)$s->invoice_id,true);$this->currency($shop,$i);
        abort_unless($i->status==='confirmed',409,'Confirm the invoice first.');
        abort_if($amount>(int)$s->amount_minor-(int)$s->paid_minor,422,'Payment exceeds the outstanding installment.');
        $payable=Payable::query()->lockForUpdate()->findOrFail($i->payable_id);
        abort_if($amount>app(FinancialAdministration::class)->payableSummary($payable)['balance_minor'],422,'Payment exceeds the canonical payable balance.');
        if($advance){
            $a=$this->find('supplier_advances',$advance,true);
            abort_unless($a->status==='available' && (int)$a->supplier_id===(int)$i->supplier_id &&
                $this->q('supplier_invoice_deliveries')->where('invoice_id',$i->id)->where('delivery_id',$a->delivery_id)->exists(),422,'Advance must belong to a delivery linked to this invoice.');
            abort_if($amount>(int)$a->amount_minor-(int)$a->allocated_minor,422,'Advance has insufficient unallocated balance.');
            $this->update('supplier_advances',$advance,['allocated_minor'=>$a->allocated_minor+$amount,'version'=>$a->version+1,'updated_at'=>now()]);
            $channel=$a->settlement_channel;
        }
        if($credit){
            $c=$this->find('purchase_credit_notes',$credit,true);
            abort_unless($c->status==='available'&&(int)$c->supplier_id===(int)$i->supplier_id&&(!$c->invoice_id||(int)$c->invoice_id===(int)$i->id),422,'Credit does not belong to this supplier invoice.');
            abort_if($amount>(int)$c->gross_minor-(int)$c->allocated_minor,422,'Credit has insufficient unallocated balance.');
            $this->update('purchase_credit_notes',$credit,['allocated_minor'=>$c->allocated_minor+$amount,'version'=>$c->version+1,'updated_at'=>now()]);
        }
        if($kind==='direct')$channel=$this->channel($method,$channel);
        $entry=PayablePaymentEntry::create(['payable_id'=>$payable->id,'kind'=>'payment','method'=>$method,'amount_minor'=>$amount,'paid_on'=>$paidOn,
            'reference'=>$reference,'creation_key'=>(string)Str::uuid(),'creation_hash'=>$this->hash(['installment'=>$s->id,'amount'=>$amount,'source'=>$kind]),'actor_id'=>$actor]);
        $this->insert('supplier_settlement_allocations',['installment_id'=>$s->id,'payable_entry_id'=>$entry->id,'advance_id'=>$advance,'credit_id'=>$credit,'quick_batch_id'=>$batch,
            'kind'=>$kind,'amount_minor'=>$amount,'settlement_channel'=>$channel,'created_at'=>now()]);
        if($kind==='direct')$this->cash($shop,['kind'=>'supplier_payment','direction'=>'out','method'=>$channel,'amount_minor'=>$amount,'occurred_on'=>$paidOn,
            'reference'=>$reference,'reason'=>'Supplier invoice '.$i->number.' installment '.$s->installment_number,'source_type'=>'payable_payment_entry','source_id'=>$entry->id],$actor);
        $this->bumpSettlement($s,$amount,$payable,$i);
        Audit::record('payable.payment_recorded',$shop->id,$actor,'payable_payment_entry',$entry->id);
        return $entry->id;
    }
    public function payment(int $id,array $data,int $actor): int
    {
        return $this->operation('installment.payment.'.$id,$data,$actor,function(Shop $shop)use($id,$data,$actor){
            $s=$this->find('supplier_invoice_installments',$id,true);$this->version($s,(int)$data['version']);
            $batch=null;
            if($data['quick_settlement']??false){
                abort_unless((int)$data['amount_minor']===(int)$s->amount_minor-(int)$s->paid_minor,422,'Quick settlement must pay the full remaining rate.');
                $batch=$this->insert('supplier_invoice_settlements',['invoice_id'=>$s->invoice_id,'status'=>'posted','paid_on'=>$data['paid_on'],'created_by'=>$actor,'created_at'=>now(),'updated_at'=>now()]);
            }
            $this->allocateEntry($shop,$s,(int)$data['amount_minor'],$data['method'],$data['paid_on'],$data['reference']??null,$data['settlement_channel']??null,$actor,'direct',null,null,$batch);
            return $id;
        });
    }
    private function reverseEntry(Shop $shop,object $s,int $entryId,array $data,int $actor): void
    {
        $i=$this->find('supplier_invoices',(int)$s->invoice_id,true);$this->currency($shop,$i);
        $allocation=$this->q('supplier_settlement_allocations')->where('installment_id',$s->id)->where('payable_entry_id',$entryId)->lockForUpdate()->first();
        abort_unless($allocation && $allocation->kind!=='reversal',404,'Payment entry not found.');
        abort_if($this->q('supplier_settlement_allocations')->where('reverses_id',$allocation->id)->exists(),409,'Payment was already reversed.');
        $old=PayablePaymentEntry::query()->findOrFail($entryId);
        abort_unless($old->kind==='payment',409,'Only a payment can be reversed.');
        abort_if($data['paid_on']<$old->paid_on->toDateString(),422,'Correction date must not be before payment.');
        $payable=Payable::query()->lockForUpdate()->findOrFail($i->payable_id);$amount=(int)$allocation->amount_minor;
        $entry=PayablePaymentEntry::create(['payable_id'=>$payable->id,'kind'=>'reversal','method'=>$old->method,'amount_minor'=>$amount,
            'paid_on'=>$data['paid_on'],'reference'=>$old->reference,'reason'=>$data['reason'],'reverses_id'=>$old->id,
            'creation_key'=>(string)Str::uuid(),'creation_hash'=>$this->hash(['reverse'=>$old->id,'amount'=>$amount]),'actor_id'=>$actor]);
        $this->insert('supplier_settlement_allocations',['installment_id'=>$s->id,'payable_entry_id'=>$entry->id,'advance_id'=>$allocation->advance_id,
            'credit_id'=>$allocation->credit_id,'quick_batch_id'=>$allocation->quick_batch_id,'reverses_id'=>$allocation->id,'kind'=>'reversal',
            'amount_minor'=>$amount,'settlement_channel'=>$allocation->settlement_channel,'created_at'=>now()]);
        if($allocation->advance_id){
            $a=$this->find('supplier_advances',(int)$allocation->advance_id,true);
            abort_unless($a->allocated_minor >= $amount,409,'Advance allocation ledger mismatch.');
            $this->update('supplier_advances',(int)$a->id,['allocated_minor'=>$a->allocated_minor-$amount,'version'=>$a->version+1,'updated_at'=>now()]);
        }elseif($allocation->credit_id){
            $c=$this->find('purchase_credit_notes',(int)$allocation->credit_id,true);
            abort_unless($c->allocated_minor >= $amount,409,'Credit allocation ledger mismatch.');
            $this->update('purchase_credit_notes',(int)$c->id,['allocated_minor'=>$c->allocated_minor-$amount,'version'=>$c->version+1,'updated_at'=>now()]);
        }else{
            $this->cash($shop,['kind'=>'supplier_payment_reversal','direction'=>'in','method'=>$allocation->settlement_channel,'amount_minor'=>$amount,
                'occurred_on'=>$data['paid_on'],'reference'=>$old->reference,'reason'=>$data['reason'],'source_type'=>'payable_payment_entry','source_id'=>$entry->id],$actor);
        }
        $this->bumpSettlement($s,-$amount,$payable,$i);
        Audit::record('payable.payment_reversed',$shop->id,$actor,'payable_payment_entry',$entry->id);
    }
    public function reversePayment(int $id,int $entry,array $data,int $actor): int
    {
        return $this->operation('payment.reverse.'.$entry,$data+['installment_id'=>$id],$actor,function(Shop $shop)use($id,$entry,$data,$actor){
            $s=$this->find('supplier_invoice_installments',$id,true);$this->version($s,(int)$data['version']);
            $this->reverseEntry($shop,$s,$entry,$data,$actor);return $id;
        });
    }
    public function settle(int $id,array $data,int $actor): int
    {
        return $this->operation('invoice.settle.'.$id,$data,$actor,function(Shop $shop)use($id,$data,$actor){
            $i=$this->find('supplier_invoices',$id,true);$this->version($i,(int)$data['version']);
            abort_unless($i->status==='confirmed',409,'Confirm the invoice first.');
            $rows=$this->q('supplier_invoice_installments')->where('invoice_id',$id)->whereColumn('paid_minor','<','amount_minor')->orderBy('installment_number')->lockForUpdate()->get();
            abort_if($rows->isEmpty(),409,'Invoice has no outstanding amount.');
            $batch=$this->insert('supplier_invoice_settlements',['invoice_id'=>$id,'status'=>'posted','paid_on'=>$data['paid_on'],'created_by'=>$actor,'created_at'=>now(),'updated_at'=>now()]);
            foreach($rows as $s)$this->allocateEntry($shop,$s,(int)$s->amount_minor-(int)$s->paid_minor,$data['method']??$s->method,$data['paid_on'],$data['reference']??null,$data['settlement_channel']??null,$actor,'direct',null,null,$batch);
            return $id;
        });
    }
    public function reverseQuick(int $id,array $data,int $actor): int
    {
        return $this->operation('invoice.unsettle.'.$id,$data,$actor,function(Shop $shop)use($id,$data,$actor){
            $i=$this->find('supplier_invoices',$id,true);$this->version($i,(int)$data['version']);
            $batch=$this->q('supplier_invoice_settlements')->where('invoice_id',$id)->where('status','posted')->orderByDesc('id')->lockForUpdate()->first();
            abort_unless($batch,409,'No quick settlement is available to reverse.');
            foreach($this->q('supplier_settlement_allocations')->where('quick_batch_id',$batch->id)->where('kind','direct')->orderBy('id')->get() as $a){
                if($this->q('supplier_settlement_allocations')->where('reverses_id',$a->id)->exists())continue;
                $s=$this->find('supplier_invoice_installments',(int)$a->installment_id,true);
                $this->reverseEntry($shop,$s,(int)$a->payable_entry_id,$data,$actor);
            }
            $this->update('supplier_invoice_settlements',(int)$batch->id,['status'=>'reversed','updated_at'=>now()]);return $id;
        });
    }

    public function advance(int $id): array
    {
        $r=$this->find('supplier_advances',$id);$d=(array)$r;unset($d['shop_id']);
        return [...$d,'company_current'=>SupplierDocumentIdentity::company(app(TenantContext::class)->membership()->shop),'available_minor'=>$r->status==='reversed'?0:(int)$r->amount_minor-(int)$r->allocated_minor,'supplier'=>$this->supplier((int)$r->supplier_id),
            'delivery'=>$this->publicDelivery($this->find('supplier_deliveries',(int)$r->delivery_id))];
    }
    public function advances(array $filters): array
    {
        return $this->q('supplier_advances')->when($filters['supplier_id']??null,fn($q,$v)=>$q->where('supplier_id',$v))
            ->when($filters['delivery_id']??null,fn($q,$v)=>$q->where('delivery_id',$v))
            ->when($filters['status']??null,fn($q,$v)=>$q->where('status',$v))->orderByDesc('id')->paginate(30)->through(fn($r)=>$this->advance((int)$r->id))->toArray();
    }
    public function createAdvance(array $data,int $actor): int
    {
        return $this->operation('advance.create',$data,$actor,function(Shop $shop)use($data,$actor){
            $d=$this->find('supplier_deliveries',(int)$data['delivery_id'],true);$this->currency($shop,$d);
            abort_if($this->q('vista_warehouse_receipts')->where('source_type','supplier_delivery')->where('source_id',$d->id)->exists(),409,'This Vista Warehouse delivery is already paid externally. Do not record a second advance.');
            abort_unless(in_array($d->status,['confirmed','corrected'],true),422,'Confirm the delivery before recording the advance.');
            abort_if($this->q('supplier_invoice_deliveries')->where('delivery_id',$d->id)->exists(),409,'Delivery is already invoiced; record its installment payment instead.');
            $amount=$this->amount((int)$data['amount_minor']);$method=$data['method'];$channel=$this->channel($method,$data['settlement_channel']??null);
            $id=$this->insert('supplier_advances',['supplier_id'=>$d->supplier_id,'delivery_id'=>$d->id,'currency'=>$d->currency,'price_decimals'=>$d->price_decimals,
                'amount_minor'=>$amount,'allocated_minor'=>0,'paid_on'=>$data['paid_on'],'method'=>$method,'settlement_channel'=>$channel,
                'reference'=>$data['reference']??null,'status'=>'available','version'=>1,'created_by'=>$actor,'created_at'=>now(),'updated_at'=>now()]);
            $cash=$this->cash($shop,['kind'=>'supplier_advance','direction'=>'out','method'=>$channel,'amount_minor'=>$amount,'occurred_on'=>$data['paid_on'],
                'reference'=>$data['reference']??null,'reason'=>'Supplier advance on DDT '.$d->number,'source_type'=>'supplier_advance','source_id'=>$id],$actor);
            $this->update('supplier_advances',$id,['cash_movement_id'=>$cash]);return $id;
        });
    }
    public function applyAdvance(int $id,array $data,int $actor): int
    {
        return $this->operation('advance.allocate.'.$id,$data,$actor,function(Shop $shop)use($id,$data,$actor){
            $a=$this->find('supplier_advances',$id,true);$this->version($a,(int)$data['version']);$this->currency($shop,$a);
            $s=$this->find('supplier_invoice_installments',(int)$data['installment_id'],true);
            if(isset($data['installment_version']))$this->version($s,(int)$data['installment_version']);
            $this->allocateEntry($shop,$s,(int)$data['amount_minor'],$a->method,$a->paid_on,$a->reference,null,$actor,'advance',$id);
            return $id;
        });
    }
    public function reverseAdvance(int $id,array $data,int $actor): int
    {
        return $this->operation('advance.reverse.'.$id,$data,$actor,function(Shop $shop)use($id,$data,$actor){
            $a=$this->find('supplier_advances',$id,true);$this->version($a,(int)$data['version']);$this->currency($shop,$a);
            abort_unless($a->status==='available'&&(int)$a->allocated_minor===0,409,'Reverse all invoice allocations before reversing this advance.');
            abort_if($data['paid_on']<$a->paid_on,422,'Correction date must not be before payment.');
            $cash=$this->cash($shop,['kind'=>'supplier_advance_reversal','direction'=>'in','method'=>$a->settlement_channel,'amount_minor'=>$a->amount_minor,
                'occurred_on'=>$data['paid_on'],'reference'=>$a->reference,'reason'=>$data['reason'],'source_type'=>'supplier_advance','source_id'=>$id],$actor);
            $this->update('supplier_advances',$id,['status'=>'reversed','reversed_cash_movement_id'=>$cash,'version'=>$a->version+1,'updated_at'=>now()]);return $id;
        });
    }

    public function credit(int $id): array
    {
        $r=$this->find('purchase_credit_notes',$id);$d=(array)$r;unset($d['shop_id'],$d['number_normalized']);
        foreach(['vat_rows','document_identity','document_lines'] as $f)$d[$f]=$r->$f===null?null:json_decode($r->$f,true,512,JSON_THROW_ON_ERROR);
        if(!Access::can('files.read'))$d['source_document_id']=null;
        return [...$d,'available_minor'=>$r->status==='reversed'?0:(int)$r->gross_minor-(int)$r->allocated_minor,'supplier'=>$this->supplier((int)$r->supplier_id),'application_status'=>$r->status==='reversed'?'reversed':($r->allocated_minor===$r->gross_minor?'applied':($r->allocated_minor>0?'partial':'available'))];
    }
    public function credits(array $filters): array
    {
        return $this->q('purchase_credit_notes')->when($filters['supplier_id']??null,fn($q,$v)=>$q->where('supplier_id',$v))
            ->when($filters['status']??null,fn($q,$v)=>$q->where('status',$v))->when($filters['query']??null,fn($q,$v)=>$q->where('number','like','%'.$v.'%'))->when($filters['from']??null,fn($q,$v)=>$q->whereDate('credit_date','>=',$v))->when($filters['to']??null,fn($q,$v)=>$q->whereDate('credit_date','<=',$v))->orderByDesc('credit_date')->orderByDesc('id')->paginate(30)->through(fn($r)=>$this->credit((int)$r->id))->toArray();
    }
    public function createCredit(array $data,int $actor): int
    {
        return $this->operation('credit.create',$data,$actor,function(Shop $shop)use($data,$actor){
            $supplier=(int)$data['supplier_id'];$this->supplier($supplier);$this->validateAttachment($data['source_document_id']??null);
            $invoiceId=$data['invoice_id']??null;
            if($invoiceId){
                $i=$this->find('supplier_invoices',(int)$invoiceId,true);
                abort_unless($i->status==='confirmed'&&(int)$i->supplier_id===$supplier,422,'Choose a confirmed invoice from the same supplier.');
                $this->currency($shop,$i);
            }
            $number=trim($data['number']);$norm=$this->normalized($number);$year=(int)substr($data['credit_date'],0,4);
            abort_if($norm==='',422,'Credit note number is required.');
            abort_if($this->q('purchase_credit_notes')->where('supplier_id',$supplier)->where('document_year',$year)->where('number_normalized',$norm)->exists(),409,'Duplicate supplier credit note for this year.');
            $totals=$this->vat($data['vat_rows']);$lines=$this->details($data['document_lines']??null,$totals);
            return $this->insert('purchase_credit_notes',['document_identity'=>json_encode($this->identity($shop,$supplier,$data),JSON_THROW_ON_ERROR),'document_lines'=>$lines===null?null:json_encode($lines,JSON_THROW_ON_ERROR),'supplier_id'=>$supplier,'invoice_id'=>$invoiceId,'number'=>$number,'number_normalized'=>$norm,'document_year'=>$year,
                'credit_date'=>$data['credit_date'],...$totals,'currency'=>$shop->currency,'price_decimals'=>Money::precision($shop->currency),'allocated_minor'=>0,
                'status'=>'available','notes'=>$data['notes']??null,'source_document_id'=>$data['source_document_id']??null,'version'=>1,'created_by'=>$actor,'created_at'=>now(),'updated_at'=>now()]);
        });
    }
    public function updateCredit(int $id,array $data,int $actor): int
    {
        return DB::transaction(function()use($id,$data,$actor){
            $shop=ShopLock::acquire();$r=$this->find('purchase_credit_notes',$id,true);$this->version($r,(int)$data['version']);
            abort_unless($r->status==='available',409,'Reversed credit notes are locked.');
            $fields=array_intersect_key($data,array_flip(['notes','source_document_id']));
            if(array_key_exists('source_document_id',$fields)){
                Access::require('files.read');
                $this->validateAttachment($fields['source_document_id']);
            }
            $this->update('purchase_credit_notes',$id,[...$fields,'version'=>$r->version+1,'updated_at'=>now()]);
            Audit::record('supplier_credit.metadata_updated',$shop->id,$actor,'purchase_credit_note',$id);
            return $id;
        },3);
    }
    public function applyCredit(int $id,array $data,int $actor): int
    {
        return $this->operation('credit.allocate.'.$id,$data,$actor,function(Shop $shop)use($id,$data,$actor){
            $c=$this->find('purchase_credit_notes',$id,true);$this->version($c,(int)$data['version']);$this->currency($shop,$c);
            $s=$this->find('supplier_invoice_installments',(int)$data['installment_id'],true);
            if(isset($data['installment_version']))$this->version($s,(int)$data['installment_version']);
            abort_if(($data['applied_on']??$this->today())<$c->credit_date,422,'Credit cannot be allocated before its date.');
            $this->allocateEntry($shop,$s,(int)$data['amount_minor'],'credit_note',$data['applied_on']??$this->today(),$c->number,null,$actor,'credit',null,$id);
            return $id;
        });
    }
    public function reverseCredit(int $id,array $data,int $actor): int
    {
        return $this->operation('credit.reverse.'.$id,$data,$actor,function(Shop $shop)use($id,$data,$actor){
            $c=$this->find('purchase_credit_notes',$id,true);$this->version($c,(int)$data['version']);
            abort_unless($c->status==='available' && (int)$c->allocated_minor===0,409,'Reverse credit allocations first.');
            $this->update('purchase_credit_notes',$id,['status'=>'reversed','reversal_reason'=>$data['reason'],'reversed_by'=>$actor,'reversed_at'=>now(),'version'=>$c->version+1,'updated_at'=>now()]);return $id;
        });
    }
    public function defaults(int $supplier): ?array
    {
        $this->supplier($supplier);
        $r=$this->q('supplier_payment_defaults')->where('supplier_id',$supplier)->first();
        if(!$r)return null;
        $out=(array)$r;unset($out['shop_id']);$out['days']=json_decode($r->days,true);return $out;
    }
    public function saveDefaults(int $supplier,array $data,int $actor): array
    {
        return DB::transaction(function()use($supplier,$data,$actor){
            $shop=ShopLock::acquire();$this->supplier($supplier,true);$terms=$this->terms($data);
            $old=$this->q('supplier_payment_defaults')->where('supplier_id',$supplier)->lockForUpdate()->first();
            $fields=['method'=>$terms['method'],'days'=>json_encode($terms['days']),'basis'=>$terms['basis'],'updated_at'=>now()];
            if($old){
                $this->version($old,(int)($data['version']??0));
                $this->update('supplier_payment_defaults',(int)$old->id,[...$fields,'version'=>$old->version+1]);
            }else{
                $this->insert('supplier_payment_defaults',['supplier_id'=>$supplier,...$fields,'version'=>1,'created_at'=>now()]);
            }
            Audit::record('supplier_payment_defaults.saved',$shop->id,$actor,'supplier',$supplier);return $this->defaults($supplier);
        },3);
    }
    public function options(?int $supplier): array
    {
        if($supplier)$this->supplier($supplier);
        $shop=app(TenantContext::class)->membership()->shop;
        $deliveries=$this->q('supplier_deliveries')->whereIn('status',['confirmed','corrected'])
            ->whereNotIn('id',$this->q('supplier_invoice_deliveries')->select('delivery_id'))
            ->whereNotIn('id',$this->q('vista_warehouse_receipts')->where('source_type','supplier_delivery')->select('source_id'))
            ->when($supplier,fn($q,$v)=>$q->where('supplier_id',$v))->orderByDesc('document_date')->limit(500)->get();
        $advanceRows=$this->q('supplier_advances')->where('status','available')->whereColumn('allocated_minor','<','amount_minor')
            ->when($supplier,fn($q,$v)=>$q->where('supplier_id',$v))->orderBy('paid_on')->limit(500)->get();
        return ['company'=>SupplierDocumentIdentity::company($shop),'suppliers'=>Supplier::query()->where('active',true)->orderBy('name')->get(['id','code','name','address','vat_number','tax_code']),
            'deliveries'=>$deliveries->map(fn($r)=>$this->publicDelivery($r))->all(),'advances'=>$advanceRows->map(fn($r)=>$this->advance((int)$r->id))->all(),
            'currency'=>$shop->currency,'price_decimals'=>Money::precision($shop->currency),'defaults'=>$supplier?$this->defaults($supplier):null,
            'attachments'=>Access::can('files.read')?PrivateFile::query()->where('category',PrivateFile::SUPPLIER_RECEIPT)->where('scan_status','clean')->whereNull('archived_at')->whereNull('customer_id')->whereNull('optical_record_id')->whereIn('mime',['application/pdf','image/jpeg','image/png'])->orderByDesc('id')->limit(300)->get(['id','title','filename','mime']):[]];
    }
}
