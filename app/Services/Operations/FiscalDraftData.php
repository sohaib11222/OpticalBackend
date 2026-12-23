<?php

namespace App\Services\Operations;

use App\Models\Customer;
use App\Models\FiscalDocument;
use App\Models\Order;
use App\Models\Receivable;
use App\Models\Shop;
use App\Services\Commerce\Money;
use App\Tenancy\TenantContext;
use Illuminate\Validation\ValidationException;

/** Internal fiscal draft editor. Does not post inventory, receivables, payments or
 * fiscal submissions. Existing orders and receivables are immutable source
 * snapshots, not accounting instructions. */
final class FiscalDraftData
{
    public const KINDS = [
        'retail_invoice' => 'invoice', 'wholesale_invoice' => 'invoice',
        'sales_credit_note' => 'credit_note', 'professional_receipt' => 'receipt',
    ];

    public static function identityRules(string $path): array
    {
        $rules = [$path => 'nullable|array:name,address_line1,address_line2,city,postal_code,country,vat_number,fiscal_code,pec,recipient_code'];
        foreach (['name'=>160,'address_line1'=>250,'address_line2'=>250,'city'=>120,'postal_code'=>20,'country'=>100,'vat_number'=>50,'fiscal_code'=>50,'pec'=>254,'recipient_code'=>20] as $field => $length) {
            $rules[$path.'.'.$field] = 'nullable|string|max:'.$length;
        }
        return $rules;
    }

    public static function rules(): array
    {
        return [
            'payload.editor' => 'nullable|array:kind,document_on,issuer_vat_number,issuer_fiscal_code,counterparty_input,payment_method,payment_terms,due_on',
            'payload.editor.kind' => 'required_with:payload.editor|in:retail_invoice,wholesale_invoice,sales_credit_note,professional_receipt',
            'payload.editor.document_on' => 'required_with:payload.editor|date_format:Y-m-d',
            'payload.editor.issuer_vat_number' => 'nullable|string|max:50',
            'payload.editor.issuer_fiscal_code' => 'nullable|string|max:50',
            ...self::identityRules('payload.editor.counterparty_input'),
            'payload.editor.payment_method' => 'nullable|in:cash,card,bank_transfer,direct_debit,bank_collection,cash_on_delivery,cheque,other,not_applicable',
            'payload.editor.payment_terms' => 'nullable|string|max:500',
            'payload.editor.due_on' => 'nullable|date_format:Y-m-d',
            'payload.lines.*.quantity' => 'sometimes|integer|min:1|max:1000000',
            'payload.lines.*.unit_net' => 'sometimes|string|max:24',
            'payload.lines.*.vat_basis_points' => 'sometimes|integer|min:0|max:10000',
        ];
    }

    private static function clean(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    public static function issuer(Shop $shop, array $editor = []): array
    {
        return ['name'=>$shop->name,'address_line1'=>$shop->address_line1,'address_line2'=>$shop->address_line2,
            'city'=>$shop->city,'postal_code'=>$shop->postal_code,'country'=>$shop->country,
            'vat_number'=>self::clean($editor['issuer_vat_number'] ?? null),
            'fiscal_code'=>self::clean($editor['issuer_fiscal_code'] ?? null)];
    }

    public static function customer(Customer $customer): array
    {
        return [
            'id'=>$customer->id,
            'name'=>$customer->billing_name ?: trim($customer->first_name.' '.$customer->last_name),
            'address_line1'=>$customer->billing_street_address ?: $customer->street_address,
            'city'=>$customer->billing_city ?: $customer->city, 'postal_code'=>$customer->billing_postal_code ?: $customer->postal_code,
            'country'=>$customer->billing_country_code ?: $customer->residence_country_code,
            'vat_number'=>$customer->billing_vat_number, 'fiscal_code'=>$customer->billing_fiscal_code ?: $customer->fiscal_code,
            'pec'=>$customer->billing_pec,'recipient_code'=>$customer->billing_recipient_code,
        ];
    }

    public static function order(Order $order): array
    {
        Access::require('orders.read');
        Access::require('customers.read');
        $items = $order->items()->orderBy('id')->get(['id','name','sku','quantity','unit_price_minor','total_minor']);
        $payment = null;
        if (Access::can('payments.read')) {
            $r = Receivable::where('order_id',$order->id)->where('customer_id',$order->customer_id)->first();
            if ($r) {
                // Actual posted methods may include multiple payment entries. Do
                // not claim an unrecorded planned method.
                $entries = $r->entries()->where('kind','payment')->get(['id','method']);
                $reversed = $r->entries()->where('kind','reversal')->pluck('reverses_id')->all();
                $methods = $entries->reject(fn ($entry)=>in_array($entry->id,$reversed))->pluck('method')->unique()->values()->all();
                $payment = ['receivable_id'=>$r->id,'due_on'=>$r->due_on?->format('Y-m-d'),'status'=>$r->status,'methods'=>$methods,
                    'amount_minor'=>$r->amount_minor,'currency'=>$r->currency,'price_decimals'=>$r->price_decimals];
            }
        }
        return ['id'=>$order->id,'number'=>$order->number,'status'=>$order->status,'customer_id'=>$order->customer_id,
            'currency'=>$order->currency,'price_decimals'=>$order->price_decimals,'subtotal_minor'=>$order->subtotal_minor,
            'discount_minor'=>$order->discount_minor,'total_minor'=>$order->total_minor,
            'lines'=>$items->map(fn ($item)=>['id'=>$item->id,'description'=>$item->name.' / '.$item->sku,'quantity'=>$item->quantity,
                'unit_minor'=>$item->unit_price_minor,'gross_minor'=>$item->total_minor])->all(),
            'payment'=>$payment];
    }

    public static function options(array $data): array
    {
        $shop=app(TenantContext::class)->membership()->shop;
        $customers=[]; $orders=[]; $selectedCustomer=null; $selectedOrder=null;
        if (Access::can('customers.read')) {
            $q=Customer::where('status','active');
            if (!empty($data['customer_search'])) {
                $term='%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower(trim($data['customer_search']))).'%';
                $q->where(fn($q)=>$q->whereRaw("LOWER(first_name) LIKE ? ESCAPE '!'",[$term])->orWhereRaw("LOWER(last_name) LIKE ? ESCAPE '!'",[$term])->orWhereRaw("LOWER(billing_name) LIKE ? ESCAPE '!'",[$term]));
            }
            $customers=$q->orderBy('last_name')->orderBy('id')->limit(50)->get(['id','first_name','last_name','billing_name'])->map(fn($c)=>['id'=>$c->id,'name'=>$c->billing_name ?: trim($c->first_name.' '.$c->last_name)])->all();
        }
        if (!empty($data['customer_id'])) { Access::require('customers.read'); $selectedCustomer=self::customer(Customer::findOrFail($data['customer_id'])); }
        if (Access::can('orders.read') && Access::can('customers.read')) {
            $q=Order::whereIn('status',['confirmed','fulfilled','reversed']);
            if (!empty($data['customer_id'])) $q->where('customer_id',$data['customer_id']);
            if (!empty($data['order_search'])) {
                $term='%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], strtoupper(trim($data['order_search']))).'%';
                $q->whereRaw("UPPER(number) LIKE ? ESCAPE '!'",[$term]);
            }
            $orders=$q->orderByDesc('id')->limit(50)->get(['id','number','status','customer_id'])->toArray();
        }
        if (!empty($data['order_id'])) {
            Access::require('orders.read'); Access::require('customers.read');
            $order=Order::findOrFail($data['order_id']);
            abort_unless(in_array($order->status,['confirmed','fulfilled','reversed']),422,'Choose a confirmed, fulfilled or reversed order.');
            abort_if(!empty($data['customer_id']) && $order->customer_id!==(int)$data['customer_id'],422,'The selected order belongs to a different customer.');
            $selectedOrder=self::order($order);
            $selectedCustomer=self::customer(Customer::findOrFail($order->customer_id));
        }
        return ['issuer'=>self::issuer($shop),'currency'=>$shop->currency,'price_decimals'=>Money::precision($shop->currency),
            'customers'=>$customers,'orders'=>$orders,'customer'=>$selectedCustomer,'order'=>$selectedOrder];
    }

    public static function normalize(array $data, Shop $shop, FiscalDocument $document): array
    {
        $editor=$data['payload']['editor'];
        abort_unless(self::KINDS[$editor['kind']] === $data['document_type'],422,'The document kind and canonical type must match.');
        Access::require('fiscal.read');
        $order=null; $customer=null; $payment=null; $currency=$shop->currency;
        $customerId=$data['customer_id'] ?? null;
        if (!empty($data['order_id'])) {
            Access::require('orders.read'); Access::require('customers.read');
            $record=Order::lockForUpdate()->findOrFail($data['order_id']);
            $credit=$data['document_type']==='credit_note';
            abort_unless(in_array($record->status, $credit ? ['reversed'] : ['confirmed','fulfilled']),422,
                $credit ? 'A source-linked sales credit requires a reversed order. Use an unlinked internal credit for other cases.' : 'Choose a confirmed or fulfilled order.');
            abort_if($customerId && (int)$customerId !== $record->customer_id,422,'The selected order belongs to a different customer.');
            $customerId=$record->customer_id;
            $query=FiscalDocument::where('order_id',$record->id)->where('document_type',$data['document_type'])->whereNotIn('status',['void','rejected']);
            if ($document->exists) $query->where('id','!=',$document->id);
            abort_if($query->exists(),409,'A document of this type already exists for the selected order. Open the existing document.');
            $order=self::order($record);
            $currency=$order['currency'];
            $payment=$order['payment'];
            // Source amounts derive only from the historic sale. Orders do not
            // store VAT at transaction time; retain unknown VAT explicitly.
            $lines=array_map(fn($line)=>['description'=>$line['description'],'quantity'=>$line['quantity'],
                'source_order_item_id'=>$line['id'],'unit_source'=>Money::decimal($line['unit_minor'],$order['price_decimals']),
                'unit_net'=>null,'vat_basis_points'=>null,'net_minor'=>null,'vat_minor'=>null,'gross_minor'=>$line['gross_minor'],
                'amount'=>Money::decimal($line['gross_minor'],$order['price_decimals'])],$order['lines']);
            $total=$order['total_minor']; $net=null; $vat=null; $discount=$order['discount_minor'];
            abort_if(!empty($editor['payment_method']) || !empty($editor['payment_terms']) || !empty($editor['due_on']),422,'Linked payment details come from the source only.');
        } else {
            $lines=[]; $total=0; $net=0; $vat=0; $discount=0;
            foreach ($data['payload']['lines'] ?? [] as $idx=>$line) {
                if (!isset($line['quantity'],$line['unit_net'],$line['vat_basis_points'])) {
                    throw ValidationException::withMessages(['payload.lines.'.$idx=>'Quantity, net unit amount and VAT rate are required.']);
                }
                $quantity=(int)$line['quantity']; $unit=Money::parse($line['unit_net'],$currency,'payload.lines.'.$idx.'.unit_net');
                abort_if($quantity<1 || $unit > intdiv(Money::MAX_AMOUNT,$quantity),422,'Document amount exceeds the supported limit.');
                $rowNet=$unit*$quantity;
                $rate=(int)$line['vat_basis_points'];
                $rowVat=intdiv($rowNet*$rate+5000,10000);
                $gross=$rowNet+$rowVat; $total+=$gross; $net+=$rowNet; $vat+=$rowVat;
                abort_if($total>Money::MAX_AMOUNT,422,'Document amount exceeds the supported limit.');
                abort_if(trim($line['description'])==='',422,'Line descriptions are required.');
                if (isset($line['amount'])) abort_unless(Money::parse($line['amount'],$currency,'payload.lines.'.$idx.'.amount')===$gross,422,'Line gross does not match quantity, price and VAT.');
                $lines[]=['description'=>trim($line['description']),'quantity'=>$quantity,'unit_net'=>Money::decimal($unit,Money::precision($currency)),
                    'vat_basis_points'=>$rate,'net_minor'=>$rowNet,'vat_minor'=>$rowVat,'gross_minor'=>$gross,'amount'=>Money::decimal($gross,Money::precision($currency))];
            }
            abort_if(!$lines,422,'At least one document line is required.');
            $payment=['method'=>$editor['payment_method'] ?? null,'terms'=>self::clean($editor['payment_terms'] ?? null),'due_on'=>$editor['due_on'] ?? null];
        }
        if ($customerId) { Access::require('customers.read'); $customer=self::customer(Customer::findOrFail($customerId)); }
        else {
            $customer=array_map(self::clean(...),$editor['counterparty_input'] ?? []);
            abort_if(empty($customer['name']),422,'Select a customer or enter the actual company/counterparty name.');
        }
        $amount=Money::parse($data['amount'],$currency,'amount');
        abort_unless($amount===$total,422,'Document gross does not match the authoritative total.');
        $meta=['schema'=>1,'kind'=>$editor['kind'],'document_on'=>$editor['document_on'],'issuer'=>self::issuer($shop,$editor),'counterparty'=>$customer,
            'source_order'=>$order ? ['id'=>$order['id'],'number'=>$order['number'],'status'=>$order['status'],'subtotal_minor'=>$order['subtotal_minor'],'discount_minor'=>$order['discount_minor'],'total_minor'=>$order['total_minor']] : null,
            'payment'=>$payment,'net_minor'=>$net,'vat_minor'=>$vat,'discount_minor'=>$discount,'gross_minor'=>$total];
        return ['customer_id'=>$customerId,'order_id'=>$data['order_id'] ?? null,'currency'=>$currency,'price_decimals'=>Money::precision($currency),
            'amount_minor'=>$total,'payload'=>['lines'=>$lines,'editor'=>$meta]];
    }

    public static function requireSourceRights(FiscalDocument $document): void
    {
        if ($document->customer_id) Access::require('customers.read');
        if ($document->order_id) { Access::require('orders.read'); Access::require('customers.read'); }
    }

    /** Do not expand source visibility merely by viewing the fiscal register. */
    public static function projection(FiscalDocument $document): array
    {
        $data=$document->toArray();
        $payload=$data['payload'] ?? [];
        if ($document->customer_id && !Access::can('customers.read')) {
            unset($data['customer_id'],$data['customer']);
            if (isset($payload['editor'])) $payload['editor']['counterparty']=null;
        }
        if ($document->order_id && (!Access::can('orders.read') || !Access::can('customers.read'))) {
            unset($data['order_id'],$data['order']);
            $payload['lines']=[];
            if (isset($payload['editor'])) { $payload['editor']['source_order']=null; $payload['editor']['source_restricted']=true; $payload['editor']['payment']=null; }
        }
        if ($document->order_id && !Access::can('payments.read') && isset($payload['editor'])) $payload['editor']['payment']=null;
        if ($document->customer_id && !Access::can('customers.read') && isset($payload['editor'])) $payload['editor']['source_restricted']=true;
        $data['payload']=$payload;
        return $data;
    }
}
