<?php

namespace App\Services\Commerce;

use App\Models\InventoryBatch;
use App\Models\Product;
use App\Models\StockBalance;
use App\Models\StockEntry;
use App\Models\StockEntryLine;
use App\Models\StockLocation;
use App\Services\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StockEntries
{
    private function normalized(string $number): string
    {
        return mb_strtoupper(preg_replace('/\s+/u', '', $number));
    }

    private function hash(array $data): string
    {
        return hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
    }

    public function save(array $data, int $actor, ?int $id = null): StockEntry
    {
        return DB::transaction(function () use ($data, $actor, $id) {
            $shop = ShopLock::acquire();
            if (!$id) {
                $data['creation_key'] = strtolower($data['creation_key']);
                $hash = $this->hash($data);
                if ($previous = StockEntry::where('creation_key', $data['creation_key'])->first()) {
                    abort_unless(hash_equals($previous->creation_hash, $hash), 409, 'This stock entry key was already used with different details.');
                    return $previous;
                }
            }
            $entry = $id ? StockEntry::lockForUpdate()->findOrFail($id) : new StockEntry;
            if ($id) {
                abort_unless($entry->version === (int) $data['version'], 409, 'Stock entry changed. Refresh before saving.');
                abort_unless($entry->status === 'draft', 422, 'A posted stock entry cannot be edited. Record a correction instead.');
            }
            StockLocation::where('active', true)->findOrFail($data['location_id']);
            abort_if($data['entry_date'] > now($shop->timezone ?: 'UTC')->toDateString(), 422, 'The stock entry date cannot be in the future.');
            $number = trim($data['number'] ?? '') ?: ($entry->number ?: 'SE-'.substr($data['entry_date'], 0, 4).'-'.strtoupper(substr(str_replace('-', '', $data['creation_key']), 0, 12)));
            $numberNormalized = $this->normalized($number);
            abort_if($numberNormalized === '' || mb_strlen($numberNormalized) > 100, 422, 'Enter a valid stock entry number.');
            if (StockEntry::where('number_normalized', $numberNormalized)->when($id, fn ($q) => $q->whereKeyNot($id))->exists()) {
                throw ValidationException::withMessages(['number' => 'This stock entry number already exists.']);
            }
            abort_if(mb_strlen(trim($data['reason'])) < 3, 422, 'Enter a reason for the stock receipt.');
            $entry->fill([
                'number' => $number, 'number_normalized' => $numberNormalized,
                'entry_date' => $data['entry_date'], 'location_id' => $data['location_id'],
                'reason' => trim($data['reason']), 'notes' => $data['notes'] ?? null,
                'version' => $id ? $entry->version + 1 : 1,
            ]);
            if (!$id) $entry->fill(['status' => 'draft', 'created_by' => $actor, 'creation_key' => $data['creation_key'], 'creation_hash' => $hash]);
            $entry->save();
            StockEntryLine::where('entry_id', $entry->id)->delete();
            // Products remain the single catalog authority. Each draft contains a single
            // quantity per product at the one chosen location, irrespective of scan count.
            $seen = [];
            foreach ($data['lines'] as $line) {
                $product = Product::where('status', '!=', 'archived')->findOrFail($line['product_id']);
                abort_if(isset($seen[$product->id]), 422, 'Combine repeated scans of the same product into one stock entry line.');
                $seen[$product->id] = true;
                $description = trim($line['description'] ?? '');
                $entry->lines()->create([
                    'product_id' => $product->id, 'product_name' => $product->name,
                    'product_sku' => $product->sku, 'warehouse_category' => $product->warehouse_category,
                    'description' => $description !== '' ? $description : $product->description,
                    'quantity' => (int) $line['quantity'],
                ]);
            }
            Audit::record($id ? 'stock_entry.updated' : 'stock_entry.created', $shop->id, $actor, 'stock_entry', $entry->id);
            return $entry->fresh();
        }, 3);
    }

    public function confirm(int $id, array $data, int $actor): StockEntry
    {
        return DB::transaction(function () use ($id, $data, $actor) {
            $shop = ShopLock::acquire();
            $entry = StockEntry::with('lines')->lockForUpdate()->findOrFail($id);
            $data['creation_key'] = strtolower($data['creation_key']);
            $key = $data['creation_key'];
            $hash = $this->hash($data);
            if ($entry->status !== 'draft') {
                abort_unless($entry->confirmation_key === $key && hash_equals($entry->confirmation_hash, $hash), 409, 'This stock entry is already posted.');
                return $entry;
            }
            abort_unless($entry->version === (int) $data['version'], 409, 'Stock entry changed. Refresh before confirming.');
            abort_if(StockEntry::where('confirmation_key', $key)->whereKeyNot($entry->id)->exists(), 409, 'This confirmation key is already used for another stock entry.');
            StockLocation::where('active', true)->findOrFail($entry->location_id);
            abort_if($entry->lines->isEmpty(), 422, 'Add at least one entry line.');
            foreach ($entry->lines as $line) {
                $product = Product::where('status', '!=', 'archived')->findOrFail($line->product_id);
                // Same ledger operation as the legacy standalone manual receipt.
                // Intentionally no batches, cost repricing, procurement, liabilities or invoices.
                $movement = app(Inventory::class)->moveAt($product, $entry->location_id, 'receipt', $line->quantity, 0,
                    'stock-entry:'.$entry->id.':line:'.$line->id, 'Stock entry '.$entry->number.': '.$entry->reason,
                    $actor, 'stock_entry', $entry->id);
                $line->stock_movement_id = $movement->id;
                $line->save();
            }
            $entry->fill(['status' => 'confirmed', 'confirmation_key' => $key, 'confirmation_hash' => $hash,
                'confirmed_by' => $actor, 'confirmed_at' => now(), 'version' => $entry->version + 1])->save();
            Audit::record('stock_entry.confirmed', $shop->id, $actor, 'stock_entry', $entry->id);
            return $entry->fresh();
        }, 3);
    }

    /** Conservative lower bound: do not consume supplier-batched or reserved stock. */
    public function unbatchedAvailable(int $product, int $location, ?StockBalance $balance = null): int
    {
        $balance ??= StockBalance::where('product_id', $product)->where('location_id', $location)->first();
        $batched = (int) InventoryBatch::where('product_id', $product)->where('location_id', $location)->sum('quantity_on_hand');
        return max(0, ($balance?->on_hand ?? 0) - ($balance?->reserved ?? 0) - $batched);
    }

    public function correct(int $id, array $data, int $actor): StockEntry
    {
        return DB::transaction(function () use ($id, $data, $actor) {
            $shop = ShopLock::acquire();
            $entry = StockEntry::with('lines')->lockForUpdate()->findOrFail($id);
            $data['creation_key'] = strtolower($data['creation_key']);
            $key = $data['creation_key'];
            $hash = $this->hash($data);
            $old = DB::table('stock_entry_corrections')->where('shop_id', $shop->id)->where('entry_id', $id)->where('creation_key', $key)->first();
            if ($old) {
                abort_unless(hash_equals($old->request_hash, $hash), 409, 'Correction key already used for different details.');
                return $entry;
            }
            abort_unless($entry->version === (int) $data['version'], 409, 'Stock entry changed. Refresh before correcting.');
            abort_unless(in_array($entry->status, ['confirmed', 'corrected']), 422, 'Only a posted stock entry can be corrected.');
            StockLocation::where('active', true)->findOrFail($entry->location_id);
            abort_if(mb_strlen(trim($data['reason'])) < 3, 422, 'Enter a reason for the correction.');
            $corrections = [];
            foreach ($data['items'] as $item) {
                $line = $entry->lines->firstWhere('id', (int) $item['id']);
                $quantity = (int) $item['quantity'];
                abort_unless($line && $quantity <= $line->quantity - $line->returned_quantity, 422, 'Correction exceeds the remaining entry quantity.');
                $product = Product::findOrFail($line->product_id);
                $balance = StockBalance::where('product_id', $line->product_id)->where('location_id', $entry->location_id)->lockForUpdate()->first();
                abort_unless($balance && $quantity <= $this->unbatchedAvailable($line->product_id, $entry->location_id, $balance), 422, 'Correction exceeds available unbatched stock. Review stock and supplier batches first.');
                // Not an individual legacy reversal: a grouped entry permits multiple
                // partial corrections, recorded with their original receipt reference.
                $movement = app(Inventory::class)->moveAt($product, $entry->location_id, 'adjustment_reversal', -$quantity, 0,
                    'stock-entry:'.$id.':correct:'.$key.':'.$line->id, trim($data['reason']), $actor, 'stock_entry', $entry->id);
                $line->returned_quantity += $quantity;
                $line->save();
                $corrections[] = ['line_id' => $line->id, 'quantity' => $quantity, 'movement_id' => $movement->id, 'original_movement_id' => $line->stock_movement_id];
            }
            $entry->fill(['status' => $entry->lines->every(fn ($line) => $line->quantity === $line->returned_quantity) ? 'reversed' : 'corrected',
                'version' => $entry->version + 1])->save();
            DB::table('stock_entry_corrections')->insert(['shop_id' => $shop->id, 'entry_id' => $id,
                'creation_key' => $key, 'request_hash' => $hash, 'reason' => trim($data['reason']),
                'items' => json_encode($corrections, JSON_THROW_ON_ERROR), 'actor_id' => $actor, 'created_at' => now(), 'updated_at' => now()]);
            Audit::record('stock_entry.corrected', $shop->id, $actor, 'stock_entry', $id);
            return $entry->fresh();
        }, 3);
    }
}
