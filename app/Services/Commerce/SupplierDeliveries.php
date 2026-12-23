<?php

namespace App\Services\Commerce;

use App\Models\{InventoryBatch,PrivateFile,Product,PurchaseOrder,StockBalance,StockLocation,Supplier,SupplierDelivery,SupplierDeliveryLine};
use App\Services\{Audit,FinancialVisibility};
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SupplierDeliveries
{
    public function save(array $d, int $actor, ?int $id = null): SupplierDelivery
    {
        return DB::transaction(function () use ($d,$actor,$id) {
            $shop = ShopLock::acquire();
            $hash = hash('sha256', json_encode($d, JSON_THROW_ON_ERROR));
            if (! $id && ($old = SupplierDelivery::where('creation_key',$d['creation_key'])->first())) {
                abort_unless(hash_equals($old->creation_hash,$hash),409,'This delivery key was already used with different details.');
                return $old;
            }
            $delivery = $id ? SupplierDelivery::lockForUpdate()->findOrFail($id) : new SupplierDelivery;
            if ($id) {
                abort_unless($delivery->version === (int) $d['version'],409,'Delivery changed. Refresh before saving.');
                if ($delivery->status !== 'draft') {
                    abort_if(array_diff(array_keys($d),['version','notes','source_document_id']),422,'Only notes and attachments may be edited after confirmation.');
                    if (array_key_exists('source_document_id',$d)) $this->checkFile($d['source_document_id'],true);
                    $delivery->fill(array_intersect_key($d,array_flip(['notes','source_document_id'])));
                    $delivery->version++;
                    $delivery->save();
                    Audit::record('supplier_delivery.metadata_updated',$shop->id,$actor,'supplier_delivery',$delivery->id);
                    return $delivery;
                }
            }
            $supplier = Supplier::where('kind','supplier')->where('active',true)->findOrFail($d['supplier_id']);
            StockLocation::where('active',true)->findOrFail($d['location_id']);
            $order = empty($d['purchase_order_id']) ? null : PurchaseOrder::with('items')->lockForUpdate()->findOrFail($d['purchase_order_id']);
            if ($order) abort_unless($order->supplier_id === $supplier->id && $order->location_id === (int) $d['location_id'] && in_array($order->status,['ordered','partially_received']),422,'Choose a receivable purchase order for this supplier and location.');
            if (array_key_exists('source_document_id',$d) && ($id || $d['source_document_id'])) $this->checkFile($d['source_document_id'], true);
            $number = trim($d['number']);
            $normalized=mb_strtoupper(preg_replace('/\s+/u','',$number));
            abort_if($normalized === '' || mb_strlen($normalized)>100,422,'Enter a valid delivery number.');
            $year=(int) substr($d['document_date'],0,4);
            if (SupplierDelivery::where('supplier_id',$supplier->id)->where('document_year',$year)->where('number_normalized',$normalized)->when($id,fn($q)=>$q->whereKeyNot($id))->exists()) throw ValidationException::withMessages(['number'=>'This supplier delivery number already exists for the year.']);
            $delivery->fill(['document_identity'=>SupplierDocumentIdentity::capture($shop,$supplier,$d['company_identity']??null,$delivery->document_identity),'supplier_id'=>$supplier->id,'location_id'=>$d['location_id'],'purchase_order_id'=>$order?->id,'number'=>$number,'number_normalized'=>$normalized,'document_year'=>$year,'document_date'=>$d['document_date'],'received_on'=>$d['received_on'],'declared_quantity'=>array_key_exists('declared_quantity',$d)?$d['declared_quantity']:$delivery->declared_quantity,'notes'=>$d['notes']??null,'source_document_id'=>array_key_exists('source_document_id',$d)?$d['source_document_id']:$delivery->source_document_id,'currency'=>$shop->currency,'price_decimals'=>Money::precision($shop->currency)]);
            if (!$id) $delivery->fill(['creation_key'=>$d['creation_key'],'creation_hash'=>$hash,'created_by'=>$actor,'status'=>'draft','version'=>1]);
            else $delivery->version++;
            $delivery->save();
            $previous = $delivery->lines()->get()->keyBy('id');
            $delivery->lines()->delete();
            $net=0; $vat=0; $quantities=[]; $retailByCatalogue=[];
            $catalogue=app(SupplierCatalogueReceiving::class);
            foreach ($d['lines'] as $line) {
                $item=null; $product=null;
                if (isset($line['catalogue_item_id'])) {
                    abort_unless(isset($line['catalogue_version']),422,'Scan the supplier catalogue item before adding it.');
                    $item=$catalogue->selected((int)$line['catalogue_item_id'],(int)$line['catalogue_version'],$supplier->id);
                    [$product,$resolution,$reason]=$catalogue->resolve($item);
                    abort_if($resolution==='conflict',422,$reason??'Resolve this supplier catalogue item first.');
                    abort_if(isset($line['product_id']) && $product?->id !== (int)$line['product_id'],422,'The product does not match the supplier catalogue item.');
                } else {
                    abort_if(isset($line['catalogue_version']),422,'Catalogue version requires a catalogue item.');
                    $product=Product::where('status','!=','archived')->findOrFail($line['product_id']);
                }
                if ($product) abort_unless($product->currency === $shop->currency,422,'Product currency must match the shop currency.');
                $poLine=$product ? $order?->items->firstWhere('product_id',$product->id) : null;
                abort_if(($order && !$poLine) || (!empty($line['purchase_order_item_id']) && $poLine?->id !== (int) $line['purchase_order_item_id']),422,'Product does not match the selected purchase order line.');
                $q=(int)$line['quantity'];
                $identity=$product ? 'product:'.$product->id : 'catalogue:'.$item->id;
                $quantities[$identity]=($quantities[$identity]??0)+$q;
                if ($poLine) abort_unless($quantities[$identity] <= $poLine->ordered_quantity-$poLine->received_quantity,422,'Received quantity exceeds outstanding purchase order stock.');
                $oldLine=$previous->get($line['id']??0);
                if ($oldLine && ($oldLine->product_id !== $product?->id || $oldLine->catalogue_item_id !== $item?->id || $oldLine->catalogue_version !== $item?->version)) $oldLine=null;
                if ($item) {
                    // No inferred historical product cost, unknown zero, or unclassified
                    // price column may become an actual purchase price on a delivery.
                    $cost=$oldLine?->unit_cost_minor ?? $poLine?->unit_cost_minor ?? ($catalogue->compatibleMoney($item,$shop) ? $item->cost_minor : null);
                    $rate=$oldLine?->vat_basis_points ?? $poLine?->vat_basis_points ?? $item->vat_basis_points;
                } else {
                    $cost=$oldLine?->unit_cost_minor ?? $poLine?->unit_cost_minor ?? $product->cost_minor;
                    $rate=$oldLine?->vat_basis_points ?? (int) round((float)$product->vat_rate * 100);
                }
                if (isset($line['unit_cost']) || isset($line['vat_basis_points'])) {
                    FinancialVisibility::require(FinancialVisibility::COST);
                    if (isset($line['unit_cost'])) $cost=Money::parse($line['unit_cost'],$shop->currency,'unit_cost');
                    if (isset($line['vat_basis_points'])) $rate=(int)$line['vat_basis_points'];
                }
                // Only when no mapped retail exists may an authorized operator
                // record a positive verified local selling price for a NEW product.
                // Keep it on the draft receipt; never change a supplier profile or
                // an already existing product's local selling price.
                $mappedRetail=$item?$catalogue->mappedRetail($item,$shop):null;
                $verifiedRetail=$item && !$product && $mappedRetail===null ? $oldLine?->verified_retail_price_minor : null;
                if (isset($line['retail_price'])) {
                    FinancialVisibility::require(FinancialVisibility::COST);
                    abort_unless($item && !$product && $mappedRetail===null,422,'Retail price verification applies only to new catalogue products without a mapped selling price.');
                    $verifiedRetail=Money::parse($line['retail_price'],$shop->currency,'retail_price');
                    abort_if($verifiedRetail<=0,422,'Enter a verified positive retail selling price.');
                }
                if ($item && !$product) {
                    $selectedRetail=$mappedRetail??$verifiedRetail;
                    abort_if(array_key_exists($item->id,$retailByCatalogue) && $retailByCatalogue[$item->id]!==$selectedRetail,422,'Use the same verified selling price for all lots of this new product.');
                    $retailByCatalogue[$item->id]=$selectedRetail;
                }
                $snapshot=$item?array_merge($catalogue->snapshot($item),['requires_retail'=>!$product && $mappedRetail===null && $verifiedRetail===null]):null;
                abort_if($cost===null || $rate===null,422,'Verify the actual purchase cost and VAT on this supplier delivery before saving.');
                abort_if($cost < 0 || $cost > intdiv(Money::MAX_AMOUNT,$q) || $rate < 0 || $rate > 10000,422,'Delivery amount exceeds supported limit.');
                $lineNet=$cost*$q;
                $net+=$lineNet; $vat+=intdiv($lineNet*$rate+5000,10000);
                abort_if($net+$vat > Money::MAX_AMOUNT,422,'Delivery amount exceeds supported limit.');
                $delivery->lines()->create(['product_id'=>$product?->id,'catalogue_item_id'=>$item?->id,'catalogue_version'=>$item?->version,'catalogue_snapshot'=>$snapshot,'verified_retail_price_minor'=>$verifiedRetail,
                    'purchase_order_item_id'=>$poLine?->id,'product_name'=>$product?->name??$item->name,'product_sku'=>$product?->sku??$item->source_key,'description'=>$line['description']??null,'quantity'=>$q,'lot_number'=>trim($line['lot_number']??'')?:null,'expires_on'=>$line['expires_on']??null,'unit_cost_minor'=>$cost,'vat_basis_points'=>$rate,'currency'=>$shop->currency,'price_decimals'=>Money::precision($shop->currency)]);
            }
            $delivery->fill(['net_minor'=>$net,'vat_minor'=>$vat,'gross_minor'=>$net+$vat])->save();
            Audit::record($id?'supplier_delivery.updated':'supplier_delivery.created',$shop->id,$actor,'supplier_delivery',$delivery->id);
            return $delivery->fresh();
        },3);
    }

    private function checkFile(?int $id, bool $authorize = true): void
    {
        if ($authorize) {
            FinancialVisibility::require(FinancialVisibility::COST);
            abort_unless(app(\App\Tenancy\TenantContext::class)->membership()->can('files.read'),403);
        }
        if (!$id) return;
        $file=PrivateFile::where('category',PrivateFile::SUPPLIER_RECEIPT)->whereNull('customer_id')->whereNull('optical_record_id')->findOrFail($id);
        abort_unless($file->scan_status==='clean' && !$file->archived_at && in_array($file->mime,['application/pdf','image/png','image/jpeg']),422,'Choose a scanned, clean supplier document.');
    }

    public function confirm(int $id,array $d,int $actor): SupplierDelivery
    {
        return DB::transaction(function() use($id,$d,$actor) {
            $shop=ShopLock::acquire();
            $delivery=SupplierDelivery::with('lines')->lockForUpdate()->findOrFail($id);
            $providedReason=trim((string)($d['discrepancy_reason']??''));
            if ($delivery->status!=='draft') {
                abort_unless($delivery->confirmation_key === strtolower($d['creation_key']),409,'This delivery is already confirmed.');
                abort_unless(($delivery->discrepancy_reason??'') === $providedReason,409,'This confirmation key was already used with different discrepancy details.');
                return $delivery;
            }
            abort_unless($delivery->version === (int)$d['version'],409,'Delivery changed. Refresh before confirmation.');
            $key=strtolower($d['creation_key']);
            // Declared quantity is the historical DDT piece count, not the stock
            // movement quantity. Only the saved actual lines can post inventory.
            $actual=(int)$delivery->lines->sum('quantity');
            $mismatch=$delivery->declared_quantity!==null && $delivery->declared_quantity!==$actual;
            if ($mismatch) {
                if (mb_strlen($providedReason)<3 || mb_strlen($providedReason)>2000) {
                    throw ValidationException::withMessages(['discrepancy_reason'=>'Declared pieces differ from scanned quantity. Confirm the actual quantity and enter a discrepancy reason in the DDT receiving screen.']);
                }
            } elseif ($providedReason!=='') {
                throw ValidationException::withMessages(['discrepancy_reason'=>'A discrepancy reason is allowed only when declared pieces differ from scanned quantity.']);
            }
            abort_if(SupplierDelivery::where('confirmation_key',$key)->whereKeyNot($delivery->id)->exists(),409,'This confirmation key is already used for another delivery.');
            if ($delivery->purchase_order_id) abort_if(\App\Models\StockMovement::where('request_key','like','po:'.$delivery->purchase_order_id.':receipt:'.$key.':%')->exists(),409,'This purchase receipt has already been posted. Do not receive it again.');
            $order=$delivery->purchase_order_id ? PurchaseOrder::with('items')->lockForUpdate()->findOrFail($delivery->purchase_order_id):null;
            if ($order) abort_unless(in_array($order->status,['ordered','partially_received']),422,'Only a receivable purchase order can receive stock.');
            if ($delivery->source_document_id) $this->checkFile($delivery->source_document_id, false);
            $inventory=app(Inventory::class);
            $catalogue=app(SupplierCatalogueReceiving::class);
            foreach ($delivery->lines as $line) {
                $item=null; $created=false;
                if ($line->catalogue_item_id) {
                    $item=$catalogue->selected($line->catalogue_item_id,$line->catalogue_version,$delivery->supplier_id);
                    [$matched,$resolution,$reason]=$catalogue->resolve($item);
                    abort_if($resolution==='conflict',422,$reason??'Resolve this supplier catalogue item first.');
                    abort_if($line->product_id && $matched?->id!==$line->product_id,409,'The supplier catalogue product changed. Review the delivery before confirming.');
                    // An unlinked catalogue line is never allowed on a purchase order.
                    abort_if($order && (!$line->product_id || !$order->items->firstWhere('product_id',$line->product_id)),422,'Product does not match the selected purchase order line.');
                    [$product,$created]=$catalogue->materialize($item,$shop,$line->unit_cost_minor,$line->vat_basis_points,$actor,$line->verified_retail_price_minor);
                    $line->fill(['product_id'=>$product->id,'product_name'=>$product->name,'product_sku'=>$product->sku])->save();
                } else {
                    $product=Product::where('status','!=','archived')->findOrFail($line->product_id);
                }
                $poLine=$order?->items->firstWhere('id',$line->purchase_order_item_id);
                if ($order) abort_unless($poLine && $line->quantity <= $poLine->ordered_quantity-$poLine->received_quantity,422,'Delivery exceeds outstanding purchase order stock.');
                $before=(int)StockBalance::where('product_id',$product->id)->sum('on_hand');
                $lot=$line->lot_number ?: 'DDT-'.$delivery->id.'-'.$line->id;
                $batch=InventoryBatch::firstOrNew(['product_id'=>$product->id,'location_id'=>$delivery->location_id,'lot_number'=>$lot]);
                if ($batch->exists) {
                    abort_unless((int)$batch->supplier_id === (int)$delivery->supplier_id && $batch->expires_on?->format('Y-m-d') === $line->expires_on?->format('Y-m-d') && $batch->purchase_order_item_id === $line->purchase_order_item_id,422,'This batch already exists with different supplier, expiry or purchase order provenance.');
                    abort_unless(SupplierDeliveryLine::where('batch_id',$batch->id)->exists(),422,'This lot belongs to an earlier unnumbered receipt. Select an independently traceable lot or review the original receipt first.');
                    $batch->version++;
                }
                $batch->fill(['supplier_id'=>$delivery->supplier_id,'purchase_order_item_id'=>$line->purchase_order_item_id,'expires_on'=>$line->expires_on,'status'=>'available']);
                $batch->received_quantity+=$line->quantity; $batch->quantity_on_hand+=$line->quantity;
                $batch->save();
                $movement=$inventory->moveAt($product,$delivery->location_id,'purchase_receipt',$line->quantity,0,'ddt:'.$delivery->id.':receipt:'.$line->id,'Supplier DDT '.$delivery->number.' / Lot '.$lot,$actor,'supplier_delivery',$delivery->id);
                $line->fill(['batch_id'=>$batch->id,'lot_number'=>$lot,'stock_movement_id'=>$movement->id])->save();
                if ($poLine) { $poLine->received_quantity+=$line->quantity; $poLine->save(); }
                $product->average_cost_minor=(int)round(($product->average_cost_minor*$before+$line->unit_cost_minor*$line->quantity)/max(1,$before+$line->quantity));
                $product->cost_minor=$line->unit_cost_minor; $product->save();
            }
            if ($order) {
                $order->status=$order->items()->whereColumn('received_quantity','<','ordered_quantity')->exists()?'partially_received':'received';
                if ($order->invoice_status==='not_received') $order->invoice_status='pending_verification';
                $order->version++; $order->save();
                Audit::record('purchase_order.received',$shop->id,$actor,'purchase_order',$order->id);
            }
            $delivery->fill(['status'=>'confirmed','confirmation_key'=>strtolower($d['creation_key']),'confirmed_at'=>now(),'confirmed_by'=>$actor,'discrepancy_reason'=>$mismatch?$providedReason:null,'version'=>$delivery->version+1])->save();
            Audit::record('supplier_delivery.confirmed',$shop->id,$actor,'supplier_delivery',$delivery->id);
            if ($mismatch) Audit::record('supplier_delivery.discrepancy_confirmed',$shop->id,$actor,'supplier_delivery',$delivery->id);
            return $delivery->fresh();
        },3);
    }

    public function correct(int $id,array $d,int $actor): SupplierDelivery
    {
        return DB::transaction(function()use($id,$d,$actor){
            $shop=ShopLock::acquire();
            $delivery=SupplierDelivery::with('lines')->lockForUpdate()->findOrFail($id);
            $hash=hash('sha256',json_encode($d,JSON_THROW_ON_ERROR));
            $key=strtolower($d['creation_key']);
            $old=DB::table('supplier_delivery_corrections')->where('shop_id',$shop->id)->where('delivery_id',$id)->where('creation_key',$key)->first();
            if ($old) { abort_unless(hash_equals($old->request_hash,$hash),409,'Correction key already used for different details.'); return $delivery; }
            abort_unless($delivery->version===(int)$d['version'],409,'Delivery changed. Refresh before correcting.');
            abort_unless(in_array($delivery->status,['confirmed','corrected']),422,'Only a confirmed delivery can be corrected.');
            // Financial consequences are handled explicitly in the supplier settlement workflow. A physical return never changes a posted invoice, advance or cash entry.
            foreach($d['items'] as $entry){
                $line=$delivery->lines->firstWhere('id',$entry['id']);
                $q=(int)$entry['quantity'];
                abort_unless($line && $q <= $line->quantity-$line->returned_quantity,422,'Correction exceeds the delivered quantity.');
                $batch=InventoryBatch::lockForUpdate()->findOrFail($line->batch_id);
                abort_unless($q <= $batch->quantity_on_hand,422,'Correction exceeds the available batch quantity.');
                $product=Product::findOrFail($line->product_id);
                app(Inventory::class)->moveAt($product,$delivery->location_id,'purchase_return',-$q,0,'ddt:'.$id.':correct:'.$key.':'.$line->id,$d['reason'],$actor,'supplier_delivery',$id);
                $batch->quantity_on_hand-=$q; $batch->version++; $batch->save();
                $line->returned_quantity+=$q; $line->save();
                if ($line->purchase_order_item_id) {
                    $poLine=\App\Models\PurchaseOrderItem::findOrFail($line->purchase_order_item_id);
                    abort_unless($q <= $poLine->received_quantity-$poLine->returned_quantity,422,'Correction exceeds the remaining purchase order quantity.');
                    $poLine->returned_quantity+=$q; $poLine->save();
                }
            }
            if ($delivery->purchase_order_id) { $order=PurchaseOrder::findOrFail($delivery->purchase_order_id); $order->version++; $order->save(); }
            $net=0;$vat=0;
            foreach($delivery->lines as $line) { $amount=$line->unit_cost_minor*($line->quantity-$line->returned_quantity); $net+=$amount; $vat+=intdiv($amount*$line->vat_basis_points+5000,10000); }
            $delivery->fill(['status'=>$delivery->lines->every(fn($l)=>$l->quantity===$l->returned_quantity)?'reversed':'corrected','version'=>$delivery->version+1,'net_minor'=>$net,'vat_minor'=>$vat,'gross_minor'=>$net+$vat])->save();
            DB::table('supplier_delivery_corrections')->insert(['shop_id'=>$shop->id,'delivery_id'=>$id,'creation_key'=>$key,'request_hash'=>$hash,'reason'=>$d['reason'],'actor_id'=>$actor,'created_at'=>now(),'updated_at'=>now()]);
            Audit::record('supplier_delivery.corrected',$shop->id,$actor,'supplier_delivery',$id);
            return $delivery->fresh();
        },3);
    }
}
