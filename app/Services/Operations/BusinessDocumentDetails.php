<?php

namespace App\Services\Operations;

use App\Models\BusinessDocument;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Receivable;
use App\Models\Shop;
use App\Models\Supplier;
use App\Services\Commerce\Money;
use App\Services\FinancialVisibility;
use Illuminate\Validation\ValidationException;

/** Registration snapshots are descriptors only, never transaction instructions. */
final class BusinessDocumentDetails
{
    public const SALE_TYPES = ['retail_invoice','wholesale_invoice','sales_credit_note','quotation','payment_receipt','professional_receipt'];

    public static function canPrice(string $type): bool
    {
        return in_array($type, self::SALE_TYPES, true) || FinancialVisibility::can(FinancialVisibility::COST);
    }

    public static function canParty(?string $type): bool
    {
        return match ($type) {
            'customer' => Access::can('customers.read'),
            'supplier' => Access::can('suppliers.read'),
            default => true,
        };
    }

    private static function address(array $parts): ?string
    {
        $value=implode(', ',array_filter(array_map(fn($v)=>trim((string)$v),$parts)));
        return $value===''?null:mb_substr($value,0,1000);
    }

    public static function company(Shop $shop): array
    {
        return ['name'=>$shop->name,'address'=>self::address([$shop->address_line1,$shop->address_line2,$shop->postal_code,$shop->city,$shop->country]),'vat_number'=>null,'fiscal_code'=>null];
    }

    private static function party(array $party): ?array
    {
        $type=$party['type']; $id=$party['id']??null;
        if ($type==='none') {
            abort_if($id,422,'No counterparty was selected.');
            return null;
        }
        abort_unless(self::canParty($type),403,'Counterparty is not included in your permissions.');
        if ($type==='customer') {
            abort_unless($id,422,'Select a customer.');
            $c=Customer::findOrFail($id);
            return ['type'=>$type,'id'=>$c->id,'name'=>$c->billing_name ?: trim($c->first_name.' '.$c->last_name),
                'address'=>self::address([$c->billing_street_address ?: $c->street_address,$c->billing_postal_code ?: $c->postal_code,$c->billing_city ?: $c->city,$c->billing_country_code ?: $c->residence_country_code]),
                'vat_number'=>$c->billing_vat_number,'fiscal_code'=>$c->billing_fiscal_code ?: $c->fiscal_code];
        }
        if ($type==='supplier') {
            abort_unless($id,422,'Select a supplier.');
            $s=Supplier::findOrFail($id);
            abort_unless($s->kind==='supplier',422,'Select a supplier record.');
            return ['type'=>$type,'id'=>$s->id,'name'=>$s->name,'address'=>mb_substr((string)$s->address,0,1000) ?: null,'vat_number'=>$s->vat_number,'fiscal_code'=>$s->tax_code];
        }
        abort_if($id,422,'An external identity cannot contain a master record ID.');
        abort_unless(trim($party['name']??'')!=='',422,'Enter the external counterparty name.');
        return ['type'=>'external','id'=>null,'name'=>trim($party['name']),'address'=>$party['address']??null,
            'vat_number'=>$party['vat_number']??null,'fiscal_code'=>$party['fiscal_code']??null];
    }

    private static function fiscalIdentity(array $identity): array
    {
        return ['name'=>$identity['name']??null,'address'=>self::address([$identity['address_line1']??null,$identity['address_line2']??null,$identity['postal_code']??null,$identity['city']??null,$identity['country']??null]),'vat_number'=>$identity['vat_number']??null,'fiscal_code'=>$identity['fiscal_code']??null];
    }

    private static function actualParty(string $type, $source): ?array
    {
        if ($type==='fiscal_document' && is_array($identity=$source->payload['editor']['counterparty']??null) && self::canParty('customer')) {
            return ['type'=>'customer','id'=>$source->customer_id, ...self::fiscalIdentity($identity)];
        }
        $customerId=match($type){
            'order','fiscal_document'=>$source->customer_id,
            'payment'=>Receivable::find($source->receivable_id)?->customer_id,
            default=>null,
        };
        if ($customerId && self::canParty('customer')) return self::party(['type'=>'customer','id'=>$customerId]);
        if ($type==='purchase_order' && $source->supplier_id && self::canParty('supplier')) return self::party(['type'=>'supplier','id'=>$source->supplier_id]);
        return null;
    }

    private static function amountOrNull($amount, string $currency): ?string
    {
        if (!is_string($amount) && !is_numeric($amount)) return null;
        try { return Money::decimal(Money::parse((string)$amount,$currency),Money::precision($currency)); }
        catch (ValidationException) { return null; }
    }

    private static function sourceLines(string $type, $source, string $currency, int $digits): array
    {
        $lines=[];
        if ($type==='order') {
            foreach ($source->items()->get() as $item) {
                $lines[]=['reference'=>$item->sku,'description'=>$item->name,'quantity'=>$item->quantity,
                    'unit_price'=>Money::decimal($item->unit_price_minor,$digits),'vat_basis_points'=>null,'net'=>null,'vat'=>null,'gross'=>null,
                    'source_amount'=>Money::decimal($item->total_minor,$digits)];
            }
        } elseif ($type==='fiscal_document') {
            foreach (($source->payload['lines']??[]) as $line) {
                if (!is_array($line) || !is_string($line['description']??null)) continue;
                $lines[]=['reference'=>null,'description'=>$line['description'],'quantity'=>isset($line['quantity']) && is_int($line['quantity'])?$line['quantity']:null,
                    'unit_price'=>self::amountOrNull($line['unit_net']??$line['unit_source']??$line['unit_price']??null,$currency),
                    'vat_basis_points'=>isset($line['vat_basis_points']) && is_int($line['vat_basis_points'])?$line['vat_basis_points']:null,
                    'net'=>isset($line['net_minor']) && is_int($line['net_minor']) ? Money::decimal($line['net_minor'],$digits) : null,
                    'vat'=>isset($line['vat_minor']) && is_int($line['vat_minor']) ? Money::decimal($line['vat_minor'],$digits) : null,
                    'gross'=>isset($line['gross_minor']) && is_int($line['gross_minor']) ? Money::decimal($line['gross_minor'],$digits) : null,
                    'source_amount'=>self::amountOrNull($line['amount']??null,$currency)];
            }
        } elseif ($type==='stock_movement') {
            $product=Access::can('products.read') ? Product::find($source->product_id):null;
            $lines[]=['reference'=>$product?->sku,'description'=>$product?->name ?? ('Movement #'.$source->id),'quantity'=>abs($source->quantity_delta)];
        } elseif (in_array($type,['stock_transfer','purchase_order'],true)) {
            foreach ($source->items()->get() as $item) {
                $quantity=$type==='purchase_order'?(int)$item->received_quantity:(int)$item->quantity;
                if (!$quantity) continue;
                $product=Access::can('products.read') ? Product::find($item->product_id):null;
                $lines[]=['reference'=>$product?->sku,'description'=>$product?->name ?? ('Line #'.$item->id),'quantity'=>$quantity];
                // Supplier prices are never necessary to register a stock source.
            }
        }
        return $lines;
    }

    private static function sourcePayment(string $type,$source): ?array
    {
        if ($type==='fiscal_document' && Access::can('payments.read') && is_array($snapshot=$source->payload['editor']['payment']??null)) {
            return ['method'=>$snapshot['method']??(isset($snapshot['methods'])?implode(', ',$snapshot['methods']):null),'terms'=>$snapshot['terms']??null,'due_on'=>$snapshot['due_on']??null];
        }
        if ($type==='payment') {
            $receivable=Receivable::find($source->receivable_id);
            return ['method'=>$source->method,'terms'=>null,'due_on'=>$receivable?->due_on?->toDateString(),'paid_on'=>$source->paid_on?->toDateString()];
        }
        if (Access::can('payments.read') && ($orderId=($type==='order'?$source->id:($type==='fiscal_document'?$source->order_id:null)))) {
            // Multiple obligations cannot be summarized as a fabricated due date.
            $rows=Receivable::where('order_id',$orderId)->limit(2)->get();
            if ($rows->count()===1) return ['method'=>null,'terms'=>null,'due_on'=>$rows[0]->due_on?->toDateString()];
        }
        return null;
    }

    private static function manualLines(array $rows,string $currency,int $digits): array
    {
        $out=[]; $net=$vat=$gross=0; $priced=0;
        foreach ($rows as $i=>$row) {
            $qty=(int)$row['quantity'];
            $description=trim($row['description']);
            abort_if($description==='',422,'Enter a description for each document row.');
            $line=['reference'=>$row['reference']??null,'description'=>$description,'quantity'=>$qty,'unit_price'=>null,'vat_basis_points'=>null,'net'=>null,'vat'=>null,'gross'=>null,'source_amount'=>null];
            if (($row['unit_price']??null)!==null) {
                abort_unless(array_key_exists('vat_basis_points',$row) && $row['vat_basis_points']!==null,422,'Specify the actual VAT rate for a priced row (zero is valid).');
                $bp=(int)$row['vat_basis_points'];
                $unit=Money::parse($row['unit_price'],$currency,'details.lines.'.$i.'.unit_price');
                abort_if($unit>intdiv(Money::MAX_AMOUNT,$qty),422,'Document row amount exceeds the supported limit.');
                $n=$unit*$qty;
                $v=intdiv($n*$bp+5000,10000);
                $g=$n+$v;
                abort_if($g>Money::MAX_AMOUNT || $gross>Money::MAX_AMOUNT-$g,422,'Document amount exceeds the supported limit.');
                $net+=$n; $vat+=$v; $gross+=$g; ++$priced;
                $line=array_replace($line,['unit_price'=>Money::decimal($unit,$digits),'vat_basis_points'=>$bp,
                    'net'=>Money::decimal($n,$digits),'vat'=>Money::decimal($v,$digits),'gross'=>Money::decimal($g,$digits)]);
            } else abort_if(($row['vat_basis_points']??null)!==null,422,'VAT requires a recorded price.');
            $out[]=$line;
        }
        abort_if($priced>0 && $priced!==count($rows),422,'Enter prices for all rows, or leave all rows unpriced.');
        return [$out,$priced ? ['net'=>Money::decimal($net,$digits),'vat'=>Money::decimal($vat,$digits),'gross'=>Money::decimal($gross,$digits)] : null,$priced ? $gross : null];
    }

    /** Return [details, optional authoritative manual gross minor]. */
    public static function build(Shop $shop,BusinessDocument $doc,array $data,$source,string $currency,int $digits): array
    {
        if (!array_key_exists('details',$data)) {
            // Do not rewrite legacy snapshots when an old client edits metadata.
            $old=$doc->document_details;
            return [$old, isset($old['totals']['gross']) && !$source ? Money::parse($old['totals']['gross'],$currency,'amount') : null];
        }
        $input=$data['details']; $old=$doc->document_details;
        $company=$old['company']??self::company($shop);
        if (isset($input['company'])) $company=array_replace($company,$input['company']);
        abort_unless(trim((string)$company['name'])!=='',422,'Company name is required.');
        $sourceType=$data['source_type']??null;
        if ($source) {
            abort_if(!empty($input['lines']) || !empty(array_filter($input['payment']??[])) || !empty($input['party']),422,'Linked source details are read-only. Edit the original operation.');
            // A pre-existing source snapshot may describe a previous version of the source.
            // Do not invent historical line data after registration.
            $details=$doc->source_id ? ($old??['lines'=>[],'party'=>null,'payment'=>null,'totals'=>null,'source_derived'=>true]) :
                ['lines'=>self::sourceLines($sourceType,$source,$currency,$digits),'party'=>self::actualParty($sourceType,$source),
                 'payment'=>self::sourcePayment($sourceType,$source),'totals'=>null,'source_derived'=>true];
            if ($sourceType==='fiscal_document' && !$doc->source_id && is_array($issuer=$source->payload['editor']['issuer']??null) && trim((string)($issuer['name']??''))!=='') {
                $company=self::fiscalIdentity($issuer);
                $details['company_from_source']=true;
            }
            if (($old['company_from_source']??false) && isset($old['company'])) $company=$old['company'];
            $details['company']=$company;
            return [$details,null];
        }
        $party=$old['party']??null;
        if (array_key_exists('party',$input)) {
            if ($party && !self::canParty($party['type'])) abort(403,'Counterparty details are not included in your permissions.');
            $proposed=$input['party'];
            // Preserve the original master snapshot when editing other fields.
            if (!$party || $party['type']!==$proposed['type'] || (int)($party['id']??0)!==(int)($proposed['id']??0) || $party['type']==='external')
                $party=self::party($proposed);
        }
        $lines=$old['lines']??[]; $totals=$old['totals']??null;
        $gross=$totals?Money::parse($totals['gross'],$currency,'amount'):null;
        if (array_key_exists('lines',$input)) {
            if (!self::canPrice($data['type'])) {
                abort_if($totals || collect($input['lines'])->contains(fn($line)=>($line['unit_price']??null)!==null || ($line['vat_basis_points']??null)!==null),403,'Document prices are not included in your permissions.');
            }
            [$lines,$totals,$gross]=self::manualLines($input['lines'],$currency,$digits);
        }
        return [['company'=>$company,'party'=>$party,'lines'=>$lines,'totals'=>$totals,'payment'=>$input['payment']??$old['payment']??null,'source_derived'=>false],$gross];
    }

    public static function visible(?array $details,string $type): ?array
    {
        if (!$details) return null;
        if (!self::canParty($details['party']['type']??null)) { $details['party']=null; $details['party_restricted']=true; }
        if (!self::canPrice($type)) {
            if (!empty($details['totals'])) $details['lines_read_only']=true;
            unset($details['totals']);
            foreach ($details['lines']??[] as $i=>$line) foreach (['unit_price','vat_basis_points','net','vat','gross','source_amount'] as $field) unset($details['lines'][$i][$field]);
        }
        // Related receivable/payment snapshots remain permission protected.
        if (($details['source_derived']??false) && !Access::can('payments.read')) $details['payment']=null;
        return $details;
    }
}
