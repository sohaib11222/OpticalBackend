<?php

namespace App\Services\Commerce;

use App\Models\InventoryBatch;
use App\Models\PrivateFile;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\StockBalance;
use App\Models\StockLocation;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Models\StockTransferItem;
use App\Models\Supplier;
use App\Models\SupplierDelivery;
use App\Models\SupplierDeliveryLine;
use App\Services\Audit;
use Illuminate\Support\Facades\DB;

/** Procurement uses Inventory's immutable, idempotent ledger; it never mutates a balance directly. */
class Procurement
{
    public function createPurchaseOrder(array $d, int $actor): PurchaseOrder
    {
        return DB::transaction(function () use ($d, $actor) {
            ShopLock::acquire();
            $hash = hash('sha256', json_encode($d, JSON_THROW_ON_ERROR));
            if ($old = PurchaseOrder::where('creation_key', $d['creation_key'])->first()) {
                abort_unless(hash_equals($old->creation_hash, $hash), 409, 'This purchase-order key was already used with different details.');

                return $old->load(['supplier', 'location', 'items.product']);
            }
            $supplier = Supplier::where('active', true)->findOrFail($d['supplier_id']);
            $location = StockLocation::where('active', true)->findOrFail($d['location_id']);
            $order = PurchaseOrder::create([
                'supplier_id' => $supplier->id, 'location_id' => $location->id,
                'number' => $this->nextNumber(), 'expected_on' => $d['expected_on'] ?? null,
                'notes' => $d['notes'] ?? null, 'creation_key' => $d['creation_key'],
                'creation_hash' => $hash, 'created_by' => $actor,
            ]);
            foreach ($d['items'] as $line) {
                $product = Product::findOrFail($line['product_id']);
                PurchaseOrderItem::create([
                    'purchase_order_id' => $order->id, 'product_id' => $product->id,
                    'product_name' => $product->name, 'product_sku' => $product->sku,
                    'ordered_quantity' => $line['quantity'], 'unit_cost_minor' => Money::parse($line['unit_cost'], $product->currency),
                    'currency' => $product->currency, 'price_decimals' => $product->price_decimals,
                ]);
            }
            Audit::record('purchase_order.created', $order->shop_id, $actor, 'purchase_order', $order->id);

            return $order->fresh()->load(['supplier', 'location', 'items.product']);
        }, 3);
    }

    public function transitionPurchaseOrder(int $id, array $d, int $actor): PurchaseOrder
    {
        return DB::transaction(function () use ($id, $d, $actor) {
            ShopLock::acquire();
            $order = PurchaseOrder::lockForUpdate()->findOrFail($id);
            abort_unless($order->version === (int) $d['version'], 409, 'Purchase order changed. Refresh before continuing.');
            $action = $d['action'];
            if ($action === 'order') {
                abort_unless($order->status === 'draft', 422, 'Only a draft purchase order can be sent.');
                $order->status = 'ordered';
                $order->ordered_at = now();
            } elseif ($action === 'cancel') {
                abort_unless(in_array($order->status, ['draft', 'ordered']), 422, 'Only an unreceived purchase order can be cancelled.');
                $order->status = 'cancelled';
            } elseif ($action === 'verify_invoice') {
                abort_unless(in_array($order->status, ['partially_received', 'received']), 422, 'Receive goods before verifying an invoice.');
                $order->invoice_number = $d['invoice_number'];
                $order->invoice_due_on = $d['invoice_due_on'] ?? null;
                $order->invoice_status = 'verified';
            }
            $order->version++;
            $order->save();
            Audit::record('purchase_order.'.$action, $order->shop_id, $actor, 'purchase_order', $order->id);

            return $order->load(['supplier', 'location', 'items.product']);
        }, 3);
    }

    public function receivePurchaseOrder(int $id, array $d, int $actor): PurchaseOrder
    {
        return DB::transaction(function () use ($id, $d, $actor) {
            ShopLock::acquire();
            $order = PurchaseOrder::with('items.product')->lockForUpdate()->findOrFail($id);
            $keyPrefix = 'po:'.$order->id.':receipt:'.strtolower($d['creation_key']).':';
            // A numbered DDT and the legacy receipt must never both post the same request.
            $key = strtolower($d['creation_key']);
            $canonical = SupplierDelivery::where('purchase_order_id', $order->id)->where('confirmation_key', $key)->first();
            if (!empty($d['delivery_id']) || !empty($d['ddt']) || $canonical) {
                abort_if(!empty($d['delivery_id']) && !empty($d['ddt']),422,'Choose an existing DDT or enter a new DDT, not both.');
                abort_if(StockMovement::where('request_key','like',$keyPrefix.'%')->exists(),409,'This receipt was already posted without a DDT. Do not receive it again.');
                if (!$canonical) abort_unless($order->version === (int)$d['version'],409,'Purchase order changed. Refresh before receiving goods.');
                $service=app(SupplierDeliveries::class);
                $delivery=$canonical;
                if (!empty($d['delivery_id'])) {
                    $selected=SupplierDelivery::where('purchase_order_id',$order->id)->findOrFail($d['delivery_id']);
                    abort_if($canonical && $canonical->id !== $selected->id,409,'Receipt key already used for a different DDT.');
                    $delivery=$selected;
                } elseif (!empty($d['ddt'])) {
                    $lines=[];
                    foreach ($d['items'] as $item) {
                        $poLine=$order->items->firstWhere('id',$item['id']);
                        abort_unless($poLine,422,'Receipt line is not part of this purchase order.');
                        $lines[]=['product_id'=>$poLine->product_id,'purchase_order_item_id'=>$poLine->id,'quantity'=>$item['quantity'],'lot_number'=>$item['lot_number']??null,'expires_on'=>$item['expires_on']??null];
                    }
                    $delivery=$service->save(array_merge($d['ddt'],['supplier_id'=>$order->supplier_id,'location_id'=>$order->location_id,'purchase_order_id'=>$order->id,'source_document_id'=>$d['source_document_id']??null,'creation_key'=>$key,'lines'=>$lines]),$actor);
                    abort_if($canonical && $canonical->id !== $delivery->id,409,'Receipt key already used for another DDT.');
                }
                abort_unless($delivery && $delivery->purchase_order_id === $order->id,422,'Choose a DDT from this purchase order.');
                if (isset($d['source_document_id'])) abort_unless((int)$delivery->source_document_id === (int)$d['source_document_id'],409,'Source document differs from the selected DDT.');
                // Legacy receipt payload has one entry per PO item. If a DDT has
                // multiple lots for one item, use its dedicated confirmation screen.
                $actual=$delivery->lines()->get();
                abort_unless($actual->count() === count($d['items']),409,'Receipt lines differ from the selected DDT.');
                foreach ($d['items'] as $item) {
                    $line=$actual->firstWhere('purchase_order_item_id',(int)$item['id']);
                    $expectedLot=trim($item['lot_number']??'') ?: null;
                    $actualLot=$line?->lot_number;
                    if ($line && $actualLot==='DDT-'.$delivery->id.'-'.$line->id) $actualLot=null;
                    abort_unless($line && $line->quantity===(int)$item['quantity'] && $actualLot===$expectedLot && $line->expires_on?->format('Y-m-d')=== (empty($item['expires_on'])?null:substr($item['expires_on'],0,10)),409,'Receipt lines differ from the selected DDT.');
                }
                $service->confirm($delivery->id,['version'=>$d['delivery_version']??$delivery->version,'creation_key'=>$key],$actor);
                return $order->fresh()->load(['supplier','location','items.product']);
            }
            $reason = 'Purchase order '.$order->number;
            if (! empty($d['source_document_id'])) {
                $reason .= ' · Supplier document #'.(int) $d['source_document_id'];
            }
            $already = StockMovement::where('request_key', 'like', $keyPrefix.'%')->get()->keyBy('request_key');
            if ($already->isNotEmpty()) {
                abort_unless($already->count() === count($d['items']), 409, 'This receipt key was already used for different lines.');
                foreach ($d['items'] as $item) {
                    $movement = $already->get($keyPrefix.$item['id']);
                    // Preserve older reason-only receipts; new receipts also compare the lot and expiry.
                    abort_unless($movement && $movement->quantity_delta === (int) $item['quantity']
                        && ($movement->reason === $reason || $movement->reason === $this->receiptReason($order, $item, $reason)), 409, 'This receipt key was already used for different receipt details.');
                }

                return $order->fresh()->load(['supplier', 'location', 'items.product']);
            }
            if (! empty($d['source_document_id'])) {
                $file = PrivateFile::visibleDocumentMetadata()->where('category', PrivateFile::SUPPLIER_RECEIPT)->whereNull('customer_id')->whereNull('optical_record_id')->lockForUpdate()->findOrFail($d['source_document_id']);
                abort_unless($file->scan_status === 'clean' && ! $file->archived_at
                    && in_array($file->mime, ['application/pdf', 'image/png', 'image/jpeg'], true), 422, 'Choose a non-archived supplier document that passed safety scanning.');
            }
            abort_unless($order->version === (int) $d['version'], 409, 'Purchase order changed. Refresh before receiving goods.');
            abort_unless(in_array($order->status, ['ordered', 'partially_received']), 422, 'Only an ordered purchase order can receive stock.');
            $inventory = app(Inventory::class);
            foreach ($d['items'] as $receipt) {
                $line = $order->items->firstWhere('id', $receipt['id']);
                abort_unless($line, 422, 'A receipt line is not part of this purchase order.');
                abort_unless($receipt['quantity'] <= $line->ordered_quantity - $line->received_quantity, 422, 'Received quantity exceeds the outstanding order quantity.');
                $product = $line->product;
                $before = StockBalance::where('product_id', $product->id)->sum('on_hand');
                $inventory->moveAt($product, $order->location_id, 'purchase_receipt', $receipt['quantity'], 0, $keyPrefix.$line->id, $this->receiptReason($order, $receipt, $reason), $actor, 'purchase_order', $order->id);
                $lot = trim($receipt['lot_number'] ?? '') ?: $order->number.'-'.$line->id;
                $batch = InventoryBatch::firstOrNew(['product_id' => $product->id, 'location_id' => $order->location_id, 'lot_number' => $lot]);
                abort_if($batch->exists && SupplierDeliveryLine::where('batch_id', $batch->id)->exists(), 409, 'Use a numbered supplier DDT for this traceable batch.');
                $batch->fill(['supplier_id' => $order->supplier_id, 'purchase_order_item_id' => $line->id, 'expires_on' => $receipt['expires_on'] ?? null, 'status' => 'available']);
                $batch->received_quantity += $receipt['quantity'];
                $batch->quantity_on_hand += $receipt['quantity'];
                if ($batch->exists) {
                    $batch->version++;
                }
                $batch->save();
                $line->received_quantity += $receipt['quantity'];
                $line->save();
                $newOnHand = $before + $receipt['quantity'];
                $product->average_cost_minor = (int) round((($product->average_cost_minor * $before) + ($line->unit_cost_minor * $receipt['quantity'])) / max(1, $newOnHand));
                $product->cost_minor = $line->unit_cost_minor;
                $product->save();
            }
            $outstanding = $order->items()->whereColumn('received_quantity', '<', 'ordered_quantity')->exists();
            $order->status = $outstanding ? 'partially_received' : 'received';
            $order->invoice_status = $order->invoice_status === 'not_received' ? 'pending_verification' : $order->invoice_status;
            $order->version++;
            $order->save();
            Audit::record('purchase_order.received', $order->shop_id, $actor, 'purchase_order', $order->id);

            return $order->fresh()->load(['supplier', 'location', 'items.product']);
        }, 3);
    }

    private function receiptReason(PurchaseOrder $order, array $item, string $reason): string
    {
        $lot = trim($item['lot_number'] ?? '') ?: $order->number.'-'.$item['id'];
        $expiry = empty($item['expires_on']) ? '' : ' · Expiry '.$item['expires_on'];

        return $reason.' · Lot '.$lot.$expiry;
    }

    public function returnToSupplier(int $id, array $d, int $actor): PurchaseOrder
    {
        return DB::transaction(function () use ($id, $d, $actor) {
            ShopLock::acquire();
            $order = PurchaseOrder::with('items.product')->lockForUpdate()->findOrFail($id);
            abort_unless($order->version === (int) $d['version'], 409, 'Purchase order changed. Refresh before returning stock.');
            $inventory = app(Inventory::class);
            foreach ($d['items'] as $return) {
                $line = $order->items->firstWhere('id', $return['id']);
                abort_unless($line, 422, 'A return line is not part of this purchase order.');
                $batch = InventoryBatch::where('purchase_order_item_id', $line->id)->where('location_id', $order->location_id)->findOrFail($return['batch_id']);
                abort_if(SupplierDeliveryLine::where('batch_id', $batch->id)->exists(), 409, 'Return this numbered delivery through its supplier DDT correction workflow.');
                abort_unless($return['quantity'] <= $line->received_quantity - $line->returned_quantity && $return['quantity'] <= $batch->quantity_on_hand, 422, 'Return quantity exceeds available received stock.');
                $inventory->moveAt($line->product, $order->location_id, 'purchase_return', -$return['quantity'], 0, 'po:'.$order->id.':return:'.$d['creation_key'].':'.$line->id, $d['reason'], $actor, 'purchase_order', $order->id);
                $batch->quantity_on_hand -= $return['quantity'];
                $batch->version++;
                $batch->save();
                $line->returned_quantity += $return['quantity'];
                $line->save();
            }
            $order->version++;
            $order->save();
            Audit::record('purchase_order.returned', $order->shop_id, $actor, 'purchase_order', $order->id);

            return $order->fresh()->load(['supplier', 'location', 'items.product']);
        }, 3);
    }

    public function createTransfer(array $d, int $actor): StockTransfer
    {
        return DB::transaction(function () use ($d, $actor) {
            ShopLock::acquire();
            abort_unless($d['from_location_id'] !== $d['to_location_id'], 422, 'Choose two different stock locations.');
            $hash = hash('sha256', json_encode($d, JSON_THROW_ON_ERROR));
            if ($old = StockTransfer::where('creation_key', $d['creation_key'])->first()) {
                abort_unless(hash_equals($old->creation_hash, $hash), 409, 'This transfer key was already used with different details.');

                return $old->load(['fromLocation', 'toLocation', 'items.product']);
            }
            StockLocation::where('active', true)->findOrFail($d['from_location_id']);
            StockLocation::where('active', true)->findOrFail($d['to_location_id']);
            $transfer = StockTransfer::create(['from_location_id' => $d['from_location_id'], 'to_location_id' => $d['to_location_id'], 'number' => 'TR-'.str_pad((string) ((int) StockTransfer::max('id') + 1), 6, '0', STR_PAD_LEFT), 'notes' => $d['notes'] ?? null, 'creation_key' => $d['creation_key'], 'creation_hash' => $hash, 'created_by' => $actor]);
            foreach ($d['items'] as $line) {
                Product::findOrFail($line['product_id']);
                StockTransferItem::create(['stock_transfer_id' => $transfer->id, 'product_id' => $line['product_id'], 'quantity' => $line['quantity']]);
            }
            Audit::record('stock_transfer.created', $transfer->shop_id, $actor, 'stock_transfer', $transfer->id);

            return $transfer->fresh()->load(['fromLocation', 'toLocation', 'items.product']);
        }, 3);
    }

    public function transitionTransfer(int $id, array $d, int $actor): StockTransfer
    {
        return DB::transaction(function () use ($id, $d, $actor) {
            ShopLock::acquire();
            $transfer = StockTransfer::with('items.product')->lockForUpdate()->findOrFail($id);
            abort_unless($transfer->version === (int) $d['version'], 409, 'Transfer changed. Refresh before continuing.');
            $inventory = app(Inventory::class);
            if ($d['action'] === 'dispatch') {
                abort_unless($transfer->status === 'draft', 422, 'Only a draft transfer can be dispatched.');
                foreach ($transfer->items as $line) {
                    $inventory->moveAt($line->product, $transfer->from_location_id, 'transfer_out', -$line->quantity, 0, 'transfer:'.$transfer->id.':dispatch:'.$line->id, 'Transfer '.$transfer->number.' dispatched', $actor, 'stock_transfer', $transfer->id);
                }
                $transfer->status = 'in_transit';
                $transfer->dispatched_at = now();
            } elseif ($d['action'] === 'receive') {
                abort_unless($transfer->status === 'in_transit', 422, 'Only a dispatched transfer can be received.');
                foreach ($transfer->items as $line) {
                    $inventory->moveAt($line->product, $transfer->to_location_id, 'transfer_in', $line->quantity, 0, 'transfer:'.$transfer->id.':receive:'.$line->id, 'Transfer '.$transfer->number.' received', $actor, 'stock_transfer', $transfer->id);
                }
                $transfer->status = 'received';
                $transfer->received_at = now();
            } else {
                abort_unless($transfer->status === 'draft', 422, 'Only a draft transfer can be cancelled.');
                $transfer->status = 'cancelled';
            }
            $transfer->version++;
            $transfer->save();
            Audit::record('stock_transfer.'.$d['action'], $transfer->shop_id, $actor, 'stock_transfer', $transfer->id);

            return $transfer->fresh()->load(['fromLocation', 'toLocation', 'items.product']);
        }, 3);
    }

    private function nextNumber(): string
    {
        return 'PO-'.str_pad((string) ((int) PurchaseOrder::max('id') + 1), 6, '0', STR_PAD_LEFT);
    }
}
