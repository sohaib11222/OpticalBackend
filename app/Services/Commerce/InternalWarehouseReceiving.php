<?php

namespace App\Services\Commerce;

use App\Models\{Product,StockLocation,StockMovement,Supplier,SupplierDelivery,PurchaseOrder,VistaConnection};
use App\Services\Audit;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Vista owns payment, catalogue and central stock. Local receipt confirmation
 * alone changes shop stock, through the existing canonical procurement ledger.
 */
final class InternalWarehouseReceiving
{
    private function table(string $name)
    {
        return DB::table($name)->where($name.'.shop_id', app(TenantContext::class)->id());
    }

    private function receipts(VistaConnection $connection)
    {
        return $this->table('vista_warehouse_receipts')->where('vista_connection_id',$connection->id);
    }

    private function links(VistaConnection $connection)
    {
        return $this->table('vista_warehouse_product_links')->where('vista_connection_id',$connection->id);
    }

    private function invalid(string $field,string $message): never
    {
        throw ValidationException::withMessages([$field=>$message]);
    }

    private function hash(array $value): string
    {
        return hash('sha256',json_encode($value,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
    }

    private function normalize(mixed $value): string
    {
        return is_scalar($value) ? mb_strtolower(trim(preg_replace('/\s+/u',' ',(string)$value))) : '';
    }

    private function measure(mixed $value): string
    {
        $s=$this->normalize($value);
        if (preg_match('/^([0-9]+(?:[.,][0-9]+)?)\s*(?:mm|ml|pcs|lenses|pieces)?$/D',$s,$m)) {
            return rtrim(rtrim(number_format((float)str_replace(',','.',$m[1]),3,'.',''),'0'),'.');
        }
        return $s;
    }

    private function sourceIdentity(array $item): array
    {
        $s=$item['product_snapshot'] ?? [];
        if (!is_array($s)) $s=[];
        $details=is_array($s['details']??null)?$s['details']:[];
        $type=(string)data_get($s,'category.type','');
        $facts=[
            'color'=>$this->normalize($s['color']??null),
            'frame_size'=>$this->measure($s['lens_size']??null),
            'bridge_size'=>$this->measure($s['bridge_size']??null),
            'temple_length'=>$this->measure($s['temple_size']??null),
            'brand'=>$this->normalize($details['brand']??$s['brand']??null),
            'material'=>$this->normalize($details['material']??$s['material']??null),
            'model'=>$this->normalize($details['model']??$s['model']??null),
            'base_curve'=>$this->measure($details['base_curve']??null),
            'diameter'=>$this->measure($details['diameter']??null),
            'replacement_frequency'=>$this->normalize($details['replacement_frequency']??null),
            'lenses_per_box'=>$type==='contact_lenses'?$this->measure($details['pack_size']??null):'',
            'volume'=>$this->measure($details['volume_ml']??null),
        ];
        // Any non-representable source details are retained as identity evidence,
        // not guessed into a local optical field (e.g. water content or solution type).
        $extra=[];
        foreach ($details as $key=>$value) {
            if (!in_array($key,['brand','material','model','base_curve','diameter','replacement_frequency','pack_size','volume_ml','expiry_date'],true) && $this->normalize($value)!=='') $extra[$key]=$this->normalize($value);
        }
        if ($type==='contact_lens_solutions' && $this->normalize($details['pack_size']??null)!=='') $facts['pack_size']=$this->measure($details['pack_size']);
        ksort($extra);
        return [
            'sku'=>$this->normalize($item['sku']??null),
            'name'=>$this->normalize($item['product_name']??null),
            'category_type'=>$type,
            'facts'=>array_filter($facts,fn($v)=>$v!==''),
            'extra'=>$extra,
        ];
    }

    private function localIdentity(Product $product): array
    {
        $attrs=$product->warehouse_attributes ?? [];
        $facts=[];
        foreach (['frame_size','bridge_size','temple_length','base_curve','diameter','lenses_per_box','volume','pack_size'] as $key) $facts[$key]=$this->measure($attrs[$key]??null);
        foreach (['brand','model','color','material'] as $key) $facts[$key]=$this->normalize($product->$key);
        $facts['replacement_frequency']=$this->normalize($attrs['replacement_frequency']??null);
        $other=WarehouseProduct::variationIdentity($attrs);
        foreach ($other as $key=>&$value) $value=$this->normalize($value);
        unset($value);
        return ['sku'=>$this->normalize($product->sku),'category'=>$product->warehouse_category,'facts'=>$facts,'variant_identity'=>$other,'barcode'=>$product->barcode];
    }

    /** Match explicit, known source facts. Do not infer prescription or unknown specifications. */
    private function compare(array $source,Product $product,?string $reference=null): ?string
    {
        $local=$this->localIdentity($product);
        $categories=match($source['category_type']) {
            'eyeglasses'=>['optical_frames','sunglasses'],
            'contact_lenses'=>['contact_lenses'],
            'contact_lens_solutions'=>['contact_lens_solutions'],
            default=>[],
        };
        if (!in_array($local['category'],$categories,true)) return 'Local product must have the corresponding verified warehouse category.';
        if ($product->status==='archived') return 'Archived products cannot receive new stock.';
        foreach ($source['facts'] as $key=>$value) {
            if (($local['facts'][$key]??'')!==$value) {
                return 'Source and local product differ or lack a verified value for '.str_replace('_',' ',$key).'. Correct the product identity before receiving.';
            }
        }
        $needReference=$source['sku']!==$local['sku'] || $source['extra']!==[];
        // Vista does not carry lens powers. A seller must explicitly verify any
        // local prescription/variant fields not present on the purchase snapshot.
        foreach ($local['variant_identity'] as $key=>$value) {
            if ($value!=='' && !array_key_exists($key,$source['facts'])) $needReference=true;
        }
        if ($needReference && mb_strlen(trim($reference??''))<3) return 'Record how the differing or unsupported product specifications were verified against the actual goods.';
        return null;
    }

    private function sourceItems(VistaConnection $connection,array $order,int $orderId): array
    {
        // Defend the service boundary even when another controller or test
        // supplies data: no browser-supplied order identifiers or ownership.
        abort_unless((int)($order['id']??0)===$orderId &&
            (string)($order['store_id']??'')===(string)$connection->store_id &&
            (string)($order['seller_id']??'')===(string)$connection->subject,404,'Warehouse order not found.');
        abort_unless(($order['currency']??null)==='EUR' && is_string($order['order_number']??null) &&
            mb_strlen($order['order_number'])<=100 && trim($order['order_number'])!=='' && is_array($order['items']??null),502,'Vista returned incomplete warehouse order details.');
        $items=[];
        foreach ($order['items'] as $item) {
            abort_unless(is_array($item) && filter_var($item['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) &&
                filter_var($item['quantity']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>1000000]]) &&
                is_string($item['sku']??null) && mb_strlen($item['sku'])<=150 && trim($item['sku'])!=='',502,'Vista returned an invalid warehouse order item.');
            $id=(int)$item['id'];
            abort_if(isset($items[$id]),502,'Vista returned duplicate warehouse order lines.');
            $items[$id]=$item;
        }
        abort_if($items===[],502,'Vista returned an empty warehouse order.');
        return $items;
    }

    private function eligibility(array $order): ?string
    {
        if (($order['payment_status']??null)!=='paid' || ($order['status']??null)!=='delivered') return 'Receive only orders paid and marked delivered by Vista.';
        if (app(TenantContext::class)->membership()->shop->currency!=='EUR') return 'Vista wholesale orders require an EUR shop. Currency conversion is not inferred.';
        return null;
    }

    private function lineProjection()
    {
        $shop=app(TenantContext::class)->id();
        return DB::table('vista_warehouse_receipt_lines as line')
            ->join('vista_warehouse_receipts as receipt',fn($q)=>$q->on('receipt.id','=','line.receipt_id')->on('receipt.shop_id','=','line.shop_id'))
            ->leftJoin('supplier_delivery_lines as ddt',fn($q)=>$q->on('ddt.id','=','line.source_line_id')->on('ddt.shop_id','=','line.shop_id')->where('receipt.source_type','=','supplier_delivery'))
            ->leftJoin('purchase_order_items as poi',fn($q)=>$q->on('poi.id','=','line.source_line_id')->on('poi.shop_id','=','line.shop_id')->where('receipt.source_type','=','purchase_order'))
            ->where('receipt.shop_id',$shop);
    }

    private function progress(VistaConnection $connection,int $orderId): array
    {
        $rows=$this->lineProjection()->where('receipt.vista_connection_id',$connection->id)->where('receipt.order_id',$orderId)
            ->select('line.order_item_id','line.warehouse_product_id','line.product_id')
            ->selectRaw('SUM(line.quantity) AS received, SUM(COALESCE(ddt.returned_quantity,poi.returned_quantity,0)) AS returned')
            ->groupBy('line.order_item_id','line.warehouse_product_id','line.product_id')->get();
        $out=[];
        foreach ($rows as $line) {
            $key=(int)$line->order_item_id;
            abort_if(isset($out[$key]),409,'Source receipt identity is inconsistent. Reconcile manually.');
            $out[$key]=['received'=>(int)$line->received,'returned'=>(int)$line->returned,'warehouse_product_id'=>(int)$line->warehouse_product_id,'product_id'=>(int)$line->product_id];
        }
        return $out;
    }

    private function returned(object $line): int
    {
        $table=$line->source_type==='supplier_delivery'?'supplier_delivery_lines':'purchase_order_items';
        return (int)$this->table($table)->where('id',$line->source_line_id)->value('returned_quantity');
    }

    public function review(VistaConnection $connection,array $order,int $orderId): array
    {
        $items=$this->sourceItems($connection,$order,$orderId);
        $reason=$this->eligibility($order);
        $progress=$this->progress($connection,$orderId);
        $lines=[];
        foreach ($items as $id=>$item) {
            $identity=$this->sourceIdentity($item);
            $remoteId=(int)($item['warehouse_product_id']??0);
            $link=$remoteId>0?$this->links($connection)->where('warehouse_product_id',$remoteId)->first():null;
            $linked=$link?Product::find($link->product_id):null;
            $candidateQuery=Product::whereRaw('LOWER(sku) = ?',[$identity['sku']])->where('status','!=','archived');
            $candidates=$candidateQuery->limit(10)->get();
            if ($linked && !$candidates->contains('id',$linked->id)) $candidates->prepend($linked);
            $matchReason=$remoteId<=0?'Vista did not retain an immutable product identifier. Review with the supplier before receiving.':null;
            if ($identity['category_type']==='' || !in_array($identity['category_type'],['eyeglasses','contact_lenses','contact_lens_solutions'],true)) $matchReason='Source category is missing or unsupported.';
            if ($link && !$matchReason) {
                if (!$linked || $link->source_identity_hash!==$this->hash($identity)) $matchReason='Previously mapped source identity changed. Review the original order and product before proceeding.';
                elseif ($link->local_identity_hash!==$this->hash($this->localIdentity($linked))) $matchReason='Local identity changed. Explicitly review the same product.';
                else $matchReason=$this->compare($identity,$linked,$link->identity_reference);
            }
            $received=$progress[$id]['received']??0;
            if ($received>(int)$item['quantity']) $reason='Source order quantity changed after receipt. Reconcile manually.';
            if ($received && ($progress[$id]['warehouse_product_id']??0)!==$remoteId) $reason='Source line identity changed after receipt. Reconcile manually.';
            $lines[]=[
                'order_item_id'=>$id,'warehouse_product_id'=>$remoteId?:null,'sku'=>$item['sku'],
                'product_name'=>$item['product_name']??$item['sku'],'ordered'=>(int)$item['quantity'],
                'received'=>$received,'returned'=>$progress[$id]['returned']??0,'outstanding'=>max(0,(int)$item['quantity']-$received),
                'mapped_product_id'=>$linked?->id,
                'mapping_status'=>$matchReason?'review_required':($link?'mapped':($candidates->isNotEmpty()?'candidate':'review_required')),
                'mapping_reason'=>$matchReason,
                'candidates'=>$candidates->map(fn(Product $p)=>$p->only(['id','name','sku','barcode','warehouse_category','brand','model','color','material','warehouse_attributes','status']))->values(),
                'snapshot'=>$item['product_snapshot']??null,
                'unit_price'=>$item['unit_price']??null,
            ];
        }
        if (!$reason && !collect($lines)->contains(fn($line)=>$line['outstanding']>0)) $reason='All ordered quantities have already been received.';
        return [
            'order_id'=>$orderId,'order_number'=>$order['order_number'],'eligible'=>$reason===null,'reason'=>$reason,'lines'=>$lines,
            'suppliers'=>Supplier::where('kind','supplier')->where('active',true)->orderBy('name')->get(['id','name','code','vat_number','tax_code','address']),
            'locations'=>StockLocation::where('active',true)->orderByDesc('is_default')->orderBy('name')->get(['id','name','is_default']),
            'discrepancies'=>$this->issues($connection,$orderId),
            'existing_receipts'=>$this->receipts($connection)->where('order_id',$orderId)->orderByDesc('id')->limit(100)->get()->map(fn($receipt)=>$this->summary($receipt)),
        ];
    }

    private function issues(VistaConnection $connection,int $orderId): array
    {
        return $this->table('vista_warehouse_receipt_issues')->where('vista_connection_id',$connection->id)->where('order_id',$orderId)
            ->orderByDesc('id')->get(['id','order_item_id','source_sku','kind','quantity','note','operator_name','created_at'])->map(fn($row)=>[
                ...((array)$row),'id'=>(int)$row->id,'order_item_id'=>(int)$row->order_item_id,'quantity'=>(int)$row->quantity,'status'=>'recorded_for_review',
            ])->all();
    }

    public function recordIssue(VistaConnection $connection,array $order,int $orderId,array $d,int $actor): array
    {
        $items=$this->sourceItems($connection,$order,$orderId);
        return DB::transaction(function()use($connection,$order,$orderId,$d,$actor,$items){
            $shop=ShopLock::acquire();
            $itemId=(int)$d['order_item_id'];
            $qty=(int)$d['quantity'];
            $note=trim($d['note']);
            $key=strtolower($d['creation_key']);
            $hash=$this->hash([$orderId,$itemId,$d['kind'],$qty,$note]);
            if ($old=$this->table('vista_warehouse_receipt_issues')->where('creation_key',$key)->first()) {
                abort_unless((int)$old->vista_connection_id===(int)$connection->id && hash_equals($old->request_hash,$hash),409,'This discrepancy key was already used with different details.');
                return collect($this->issues($connection,$orderId))->firstWhere('id',(int)$old->id);
            }
            if ($reason=$this->eligibility($order)) $this->invalid('order',$reason);
            $item=$items[$itemId]??null;
            abort_unless($item && $qty>0 && mb_strlen($note)>=3,422,'Choose a source line and record the actual issue.');
            $received=$this->progress($connection,$orderId)[$itemId]['received']??0;
            abort_if(in_array($d['kind'],['short','damaged'],true) && $qty>(int)$item['quantity']-$received,422,'Issue quantity exceeds unreceived goods. Correct or return previously received goods through the local receipt ledger.');
            $id=DB::table('vista_warehouse_receipt_issues')->insertGetId([
                'shop_id'=>$shop->id,'vista_connection_id'=>$connection->id,'order_id'=>$orderId,'order_item_id'=>$itemId,
                'source_sku'=>$item['sku'],'kind'=>$d['kind'],'quantity'=>$qty,'note'=>$note,'creation_key'=>$key,'request_hash'=>$hash,
                'actor_id'=>$actor,'operator_name'=>app(TenantContext::class)->membership()->operatorName(),'created_at'=>now(),'updated_at'=>now(),
            ]);
            Audit::record('vista_warehouse.discrepancy_recorded',$shop->id,$actor,'vista_warehouse_receipt_issue',$id);
            return collect($this->issues($connection,$orderId))->firstWhere('id',$id);
        },3);
    }

    private function requestHash(int $orderId,array $d): string
    {
        unset($d['creation_key']);
        // Key ordering and JSON numeric encoding are not part of the commercial
        // operation. Canonicalize values supplied by validated request rules.
        foreach ($d['lines'] as &$line) {
            foreach (['order_item_id','product_id','quantity','vat_basis_points'] as $key) if (isset($line[$key])) $line[$key]=(int)$line[$key];
            $line['identity_confirmed']=true;
            ksort($line);
        }
        unset($line);
        usort($d['lines'],fn($a,$b)=>$a['order_item_id']<=>$b['order_item_id']);
        foreach (['supplier_id','location_id','declared_quantity'] as $key) if (isset($d[$key])) $d[$key]=(int)$d[$key];
        $d['physical_confirmed']=true;
        ksort($d);
        return $this->hash([$orderId,$d]);
    }

    private function existing(VistaConnection $connection,int $orderId,array $d): ?object
    {
        $saved=$this->table('vista_warehouse_receipts')->where('creation_key',strtolower($d['creation_key']))->first();
        if (!$saved) return null;
        abort_unless((int)$saved->vista_connection_id===(int)$connection->id &&
            (int)$saved->order_id===$orderId && hash_equals($saved->request_hash,$this->requestHash($orderId,$d)),409,'Receipt key has already been used with different details.');
        return $saved;
    }

    public function replay(VistaConnection $connection,int $orderId,array $d): ?array
    {
        $saved=$this->existing($connection,$orderId,$d);
        return $saved?$this->detail($connection,(int)$saved->id):null;
    }

    private function matchProduct(VistaConnection $connection,array $item,array $line,int $actor): Product
    {
        $remoteId=(int)($item['warehouse_product_id']??0);
        abort_if($remoteId<=0,422,'Vista did not retain a stable product ID. Resolve the order identity with the supplier.');
        $source=$this->sourceIdentity($item);
        $snapshotSku=data_get($item,'product_snapshot.sku');
        $snapshotProductId=data_get($item,'product_snapshot.warehouse_product_id');
        abort_if(($snapshotSku!==null && $this->normalize($snapshotSku)!==$source['sku']) || ($snapshotProductId!==null && (int)$snapshotProductId!==$remoteId),409,'Source purchase identity conflicts with the original order line. Review with Vista before receiving.');
        $product=Product::where('status','!=','archived')->lockForUpdate()->findOrFail($line['product_id']);
        $existing=$this->links($connection)->where('warehouse_product_id',$remoteId)->lockForUpdate()->first();
        abort_if($existing && (int)$existing->product_id!==$product->id,409,'This Vista item is linked to another local product. Reopen the original mapped product.');
        abort_if($existing && !hash_equals($existing->source_identity_hash,$this->hash($source)),409,'Source product identity changed since the original link. Reconcile the original identities before receiving.');
        abort_if($this->links($connection)->where('product_id',$product->id)->where('warehouse_product_id','!=',$remoteId)->exists(),409,'This local product is already linked to a different Vista warehouse SKU.');
        $reference=trim($line['identity_reference']??'')?:($existing?->identity_reference??null);
        if ($reason=$this->compare($source,$product,$reference)) $this->invalid('lines',$reason);
        $localHash=$this->hash($this->localIdentity($product));
        abort_if($existing && $localHash!==$existing->local_identity_hash && mb_strlen(trim($line['identity_reference']??''))<3,422,'Record new identity verification when the mapped local product has changed.');
        $fields=['product_id'=>$product->id,'source_sku'=>$item['sku'],'source_identity_hash'=>$this->hash($source),
            'local_identity_hash'=>$localHash,'source_identity'=>json_encode($source,JSON_THROW_ON_ERROR),'identity_reference'=>$reference,
            'confirmed_by'=>$actor,'updated_at'=>now()];
        if ($existing) $this->links($connection)->where('id',$existing->id)->update($fields);
        else DB::table('vista_warehouse_product_links')->insert(['shop_id'=>$connection->shop_id,'vista_connection_id'=>$connection->id,
            'warehouse_product_id'=>$remoteId,'created_at'=>now(),...$fields]);
        return $product;
    }

    public function confirm(VistaConnection $connection,array $order,int $orderId,array $d,int $actor): array
    {
        $items=$this->sourceItems($connection,$order,$orderId);
        return DB::transaction(function()use($connection,$order,$orderId,$d,$actor,$items) {
            $shop=ShopLock::acquire();
            if ($previous=$this->existing($connection,$orderId,$d)) return $this->detail($connection,(int)$previous->id);
            $fresh=VistaConnection::lockForUpdate()->findOrFail($connection->id);
            abort_unless($fresh->status!=='disconnected' && $fresh->access_mode==='vista360' && $fresh->access_token && $fresh->expires_at?->isFuture() && (string)$fresh->store_id===(string)$connection->store_id &&
                (string)$fresh->subject===(string)$connection->subject && $fresh->provider===$connection->provider,409,'Vista seller connection changed. Refresh and verify the order again.');
            if ($reason=$this->eligibility($order)) $this->invalid('order',$reason);
            if (!empty($order['paid_at'])) {
                try {
                    $paidDay=\Illuminate\Support\Carbon::parse($order['paid_at'])->setTimezone($shop->timezone ?: 'UTC')->toDateString();
                } catch (\Exception) {
                    abort(502,'Vista returned an invalid source payment date.');
                }
                abort_if($d['received_on']<$paidDay,422,'Physical receipt date cannot precede the source payment date.');
            }
            abort_unless(in_array($d['physical_confirmed'],[true,1,'1','yes','on','true'],true),422,'Physically verify the accepted goods before posting stock.');
            $supplier=Supplier::where('kind','supplier')->where('active',true)->findOrFail($d['supplier_id']);
            $location=StockLocation::where('active',true)->findOrFail($d['location_id']);
            $evidence=trim($d['evidence_reference']);
            if (mb_strlen($evidence)<3) $this->invalid('evidence_reference','Enter the actual supplier receipt evidence reference.');
            $hasDdt=trim($d['document_number']??'')!=='';
            $documentDate=$d['document_date']??null;
            abort_unless($hasDdt===($documentDate!==null),422,'Provide both actual DDT number and document date, or leave both empty.');
            abort_if(!$hasDdt && isset($d['declared_quantity']),422,'A declared DDT quantity requires the actual dated DDT.');
            $evidenceKey=$this->hash($hasDdt?['ddt',$supplier->id,substr($documentDate,0,4),$this->normalize(preg_replace('/\s+/u','',$d['document_number']))]:['receipt',$this->normalize($evidence)]);
            abort_if($this->receipts($connection)->where('order_id',$orderId)->where('evidence_key',$evidenceKey)->exists(),409,'This evidence already belongs to a receipt for the order. Open the existing receipt, or provide distinct physical delivery evidence.');
            $progress=$this->progress($connection,$orderId);
            foreach ($progress as $id=>$accepted) {
                abort_unless(isset($items[$id]) && (int)$items[$id]['quantity']>=$accepted['received'] &&
                    (int)$items[$id]['warehouse_product_id']===$accepted['warehouse_product_id'],409,'Source order changed after receipt. Reconcile manually.');
            }
            $canonical=[]; $lineFacts=[]; $seen=[];
            foreach ($d['lines'] as $line) {
                $itemId=(int)$line['order_item_id']; $item=$items[$itemId]??null;
                abort_unless($item,422,'Receipt line must belong to the selected Vista order.');
                abort_if(isset($seen[$itemId]),422,'Each source line may only appear once in a receipt.');
                $seen[$itemId]=true;
                $quantity=(int)$line['quantity'];
                abort_unless($quantity>0 && $quantity<=(int)$item['quantity']-($progress[$itemId]['received']??0),422,'Receipt quantity exceeds the outstanding order quantity.');
                abort_unless(in_array($line['identity_confirmed'],[true,1,'1','yes','on','true'],true),422,'Confirm exact product identity before receipt.');
                $product=$this->matchProduct($connection,$item,$line,$actor);
                abort_unless($product->currency==='EUR' && $product->price_decimals===2,422,'Local product currency differs from the Vista order.');
                abort_if(($progress[$itemId]['product_id']??$product->id)!==$product->id,409,'Previously received order line is linked to a different product.');
                $cost=Money::parse($line['unit_cost'],'EUR','unit_cost');
                abort_if($cost>intdiv(Money::MAX_AMOUNT,$quantity),422,'Receipt amount exceeds supported limit.');
                $vat=isset($line['vat_basis_points'])?(int)$line['vat_basis_points']:null;
                // The actual Vista price has no explicit net/gross meaning. It
                // is evidence only: never use it as the local net purchase cost.
                if ($hasDdt && $vat===null) $this->invalid('lines','Enter the actual verified VAT rate for each DDT line.');
                if ($cost===0 && !empty($item['unit_price']) && Money::parse((string)$item['unit_price'],'EUR','source_unit_price')>0 && mb_strlen(trim($line['discrepancy_note']??''))<3) {
                    $this->invalid('lines','A zero verified net cost for a paid item requires an actual discrepancy explanation.');
                }
                $lot=trim($line['lot_number']??'')?:null;
                if (!$hasDdt && $lot!==null && \App\Models\InventoryBatch::where('product_id',$product->id)->where('location_id',$location->id)->where('lot_number',$lot)->exists()) $this->invalid('lines','This lot already has a receipt source. Reconcile the traceable supplier delivery; do not overwrite earlier batch provenance.');
                $expiry=$line['expires_on']??null;
                $sourceExpiry=data_get($item,'product_snapshot.details.expiry_date');
                if ($sourceExpiry && $expiry && substr((string)$sourceExpiry,0,10)!==$expiry && mb_strlen(trim($line['discrepancy_note']??''))<3) {
                    $this->invalid('lines','The physical expiry differs from the purchased snapshot. Record the actual discrepancy before accepting goods.');
                }
                // Never mistake an internal synthetic lot for a manufacturer lot
                // on dated, traceable products.
                if (in_array($product->warehouse_category,['contact_lenses','contact_lens_solutions'],true) && (!$lot || !$expiry)) {
                    $this->invalid('lines','Record the actual lot and expiry for contact lenses or solution goods.');
                }
                $canonical[]=['product_id'=>$product->id,'quantity'=>$quantity,'unit_cost'=>Money::decimal($cost,2),
                    'vat_basis_points'=>$vat,'lot_number'=>$lot,'expires_on'=>$expiry,
                    'description'=>mb_substr((string)($item['product_name']??$item['sku']),0,500)];
                $lineFacts[$product->id]=['item'=>$item,'source_item_id'=>$itemId,'quantity'=>$quantity,'cost'=>$cost,'vat'=>$vat,
                    'identity_reference'=>trim($line['identity_reference']??'')?:null,'discrepancy_note'=>trim($line['discrepancy_note']??'')?:null];
            }
            $memo='Local receipt for Vista Warehouse order '.$order['order_number'].' (already paid from Seller Wallet; do not create a new payable). Evidence: '.$evidence;
            if (trim($d['notes']??'')!=='') $memo.="\n".$d['notes'];
            foreach ($lineFacts as $facts) if ($facts['discrepancy_note']) $memo.="\n".$facts['item']['sku'].': '.$facts['discrepancy_note'];
            $receiptKey=strtolower($d['creation_key']);
            $sourceLines=[];
            if ($hasDdt) {
                $service=app(SupplierDeliveries::class);
                $actual=array_sum(array_column($canonical,'quantity'));
                $declared=isset($d['declared_quantity'])?(int)$d['declared_quantity']:null;
                $discrepancy=$declared!==null && $declared!==$actual;
                if ($discrepancy && mb_strlen(trim($d['notes']??''))<3) $this->invalid('notes','Declared pieces differ from actual accepted quantity. Record the discrepancy reason.');
                $delivery=$service->save(['supplier_id'=>$supplier->id,'location_id'=>$location->id,'number'=>trim($d['document_number']),
                    'document_date'=>$documentDate,'received_on'=>$d['received_on'],'declared_quantity'=>$declared,
                    'notes'=>mb_substr($memo,0,4000),'creation_key'=>(string)Str::uuid(),'lines'=>$canonical],$actor);
                $delivery=$service->confirm($delivery->id,['version'=>$delivery->version,'creation_key'=>$receiptKey,
                    'discrepancy_reason'=>$discrepancy?trim($d['notes']):null],$actor);
                $sourceType='supplier_delivery'; $sourceId=$delivery->id; $reference=$delivery->number;
                foreach ($delivery->lines()->get() as $line) $sourceLines[$line->product_id]=['line_id'=>$line->id,'movement_id'=>$line->stock_movement_id];
            } else {
                // Use a local, immediately received PO record for the actual
                // subset counted, never a second remote purchase or a new debt.
                // Its note makes provenance clear; the source order's outstanding
                // lines are tracked here, not represented as misleading local PO demand.
                $svc=app(Procurement::class);
                $po=$svc->createPurchaseOrder(['supplier_id'=>$supplier->id,'location_id'=>$location->id,'document_on'=>$d['received_on'],
                    'notes'=>mb_substr($memo,0,4000),'creation_key'=>(string)Str::uuid(),'items'=>$canonical],$actor);
                $po=$svc->transitionPurchaseOrder($po->id,['version'=>$po->version,'action'=>'order'],$actor);
                $inputs=[];
                foreach ($canonical as $line) {
                    $poLine=$po->items->firstWhere('product_id',$line['product_id']);
                    $inputs[]=['id'=>$poLine->id,'quantity'=>$line['quantity'],'lot_number'=>$line['lot_number'],'expires_on'=>$line['expires_on']];
                }
                $po=$svc->receivePurchaseOrder($po->id,['version'=>$po->version,'creation_key'=>$receiptKey,'items'=>$inputs],$actor);
                $sourceType='purchase_order';$sourceId=$po->id;$reference=$po->number;
                foreach ($po->items as $line) {
                    $movement=StockMovement::where('request_key','po:'.$po->id.':receipt:'.$receiptKey.':'.$line->id)->firstOrFail();
                    $sourceLines[$line->product_id]=['line_id'=>$line->id,'movement_id'=>$movement->id];
                }
            }
            $evidenceOrder=array_intersect_key($order,array_flip(['id','order_number','status','payment_status','seller_id','store_id','currency','subtotal','shipping_fee','total','paid_at','delivered_at','tracking_number','shipping_carrier']));
            $id=DB::table('vista_warehouse_receipts')->insertGetId([
                'shop_id'=>$shop->id,'vista_connection_id'=>$connection->id,'order_id'=>$orderId,'order_number'=>$order['order_number'],
                'order_evidence'=>json_encode($evidenceOrder,JSON_THROW_ON_ERROR),'supplier_id'=>$supplier->id,'location_id'=>$location->id,
                'received_on'=>$d['received_on'],'source_type'=>$sourceType,'source_id'=>$sourceId,'reference'=>$reference,
                'evidence_key'=>$evidenceKey,'evidence_reference'=>$evidence,'notes'=>$d['notes']??null,'creation_key'=>$receiptKey,
                'request_hash'=>$this->requestHash($orderId,$d),'actor_id'=>$actor,
                'operator_name'=>app(TenantContext::class)->membership()->operatorName(),'created_at'=>now(),'updated_at'=>now(),
            ]);
            foreach ($lineFacts as $productId=>$facts) {
                $item=$facts['item']; $local=$sourceLines[$productId];
                DB::table('vista_warehouse_receipt_lines')->insert([
                    'shop_id'=>$shop->id,'receipt_id'=>$id,'order_item_id'=>$facts['source_item_id'],'warehouse_product_id'=>(int)$item['warehouse_product_id'],
                    'product_id'=>$productId,'source_line_id'=>$local['line_id'],'stock_movement_id'=>$local['movement_id'],'quantity'=>$facts['quantity'],
                    'unit_cost_minor'=>$facts['cost'],'vat_basis_points'=>$facts['vat'],'source_snapshot'=>json_encode($item,JSON_THROW_ON_ERROR),
                    'identity_reference'=>$facts['identity_reference'],'discrepancy_note'=>$facts['discrepancy_note'],'created_at'=>now(),'updated_at'=>now(),
                ]);
            }
            Audit::record('vista_warehouse.received',$shop->id,$actor,'vista_warehouse_receipt',$id);
            return $this->detail($connection,$id);
        },3);
    }


    private function lines(object $receipt): array
    {
        return $this->table('vista_warehouse_receipt_lines')->where('receipt_id',$receipt->id)->orderBy('id')->get()
            ->map(function($line) use($receipt) {
                $line->source_type=$receipt->source_type;
                $source=json_decode($line->source_snapshot,true,512,JSON_THROW_ON_ERROR);
                $product=Product::find($line->product_id);
                $canonical=$this->table($receipt->source_type==='supplier_delivery'?'supplier_delivery_lines':'purchase_order_items')->where('id',$line->source_line_id)->first();
                $movement=StockMovement::find($line->stock_movement_id);
                $batch=$receipt->source_type==='purchase_order'?\App\Models\InventoryBatch::where('purchase_order_item_id',$line->source_line_id)->where('location_id',$receipt->location_id)->where('product_id',$line->product_id)->first():null;
                return [
                    'id'=>(int)$line->id,'order_item_id'=>(int)$line->order_item_id,'warehouse_product_id'=>(int)$line->warehouse_product_id,
                    'sku'=>$source['sku']??null,'product_name'=>$source['product_name']??null,'product_id'=>(int)$line->product_id,
                    'local_product'=>$product?->only(['id','name','sku','status','warehouse_category']),
                    'quantity'=>(int)$line->quantity,'returned_quantity'=>$this->returned($line),'unit_cost_minor'=>(int)$line->unit_cost_minor,
                    'vat_basis_points'=>$line->vat_basis_points===null?null:(int)$line->vat_basis_points,'source_unit_price'=>$source['unit_price']??null,
                    'identity_reference'=>$line->identity_reference,'discrepancy_note'=>$line->discrepancy_note,
                    'source_line_id'=>(int)$line->source_line_id,'lot_number'=>$canonical->lot_number??$batch?->lot_number,'expires_on'=>$canonical->expires_on??$batch?->expires_on?->toDateString(),
                    'stock_movement_id'=>(int)$line->stock_movement_id,'movement'=>$movement?->only(['id','kind','quantity_delta','reason','created_at','on_hand_after']),
                    'snapshot'=>$source['product_snapshot']??null,
                ];
            })->all();
    }

    private function summary(object $row,?array $lines=null): array
    {
        if ($lines===null) {
            $totals=$this->lineProjection()->where('receipt.id',$row->id)
                ->selectRaw('COALESCE(SUM(line.quantity),0) AS received, COALESCE(SUM(COALESCE(ddt.returned_quantity,poi.returned_quantity,0)),0) AS returned')->first();
            $quantity=(int)$totals->received;
            $returned=(int)$totals->returned;
        } else {
            $quantity=array_sum(array_column($lines,'quantity'));
            $returned=array_sum(array_column($lines,'returned_quantity'));
        }
        return [
            'id'=>(int)$row->id,'order_id'=>(int)$row->order_id,'order_number'=>$row->order_number,
            'source_type'=>$row->source_type,'source_id'=>(int)$row->source_id,'reference'=>$row->reference,
            'received_on'=>$row->received_on,'location'=>StockLocation::find($row->location_id)?->only(['id','name']),
            'supplier'=>Supplier::find($row->supplier_id)?->only(['id','name','code']),
            'quantity_total'=>$quantity,'returned_quantity_total'=>$returned,
            'operator_name'=>$row->operator_name,'created_at'=>$row->created_at,
            'status'=>$returned===0?'posted':($returned===$quantity?'reversed':'corrected'),
            'payment_status'=>'paid_externally',
        ];
    }

    public function history(VistaConnection $connection,array $filters=[]): array
    {
        $q=$this->receipts($connection)
            ->when(trim($filters['search']??'')!=='',fn($q)=>$q->where(fn($q)=>$q->where('reference','like','%'.trim($filters['search']).'%')->orWhere('order_number','like','%'.trim($filters['search']).'%')))
            ->when($filters['location_id']??null,fn($q,$v)=>$q->where('location_id',$v))
            ->when($filters['date_from']??null,fn($q,$v)=>$q->whereDate('received_on','>=',$v))
            ->when($filters['date_to']??null,fn($q,$v)=>$q->whereDate('received_on','<=',$v))
            ->orderByDesc('id');
        return $q->paginate(30)->through(fn($receipt)=>$this->summary($receipt))->toArray();
    }

    public function detail(VistaConnection $connection,int $id): array
    {
        $row=$this->receipts($connection)->where('id',$id)->first();
        abort_unless($row,404,'Receipt not found.');
        $lines=$this->lines($row);
        return [...$this->summary($row,$lines),'evidence_reference'=>$row->evidence_reference,'notes'=>$row->notes,
            'order_evidence'=>json_decode($row->order_evidence,true,512,JSON_THROW_ON_ERROR),'lines'=>$lines];
    }
}
