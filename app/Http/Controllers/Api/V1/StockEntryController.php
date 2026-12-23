<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\InventoryBatch;
use App\Models\Product;
use App\Models\StockBalance;
use App\Models\StockEntry;
use App\Models\StockLocation;
use App\Models\StockMovement;
use App\Services\Commerce\StockEntries;
use App\Services\Commerce\WarehouseProduct;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class StockEntryController extends Controller
{
    private function membership() { return app(TenantContext::class)->membership(); }

    private function read(): void
    {
        abort_unless($this->membership()->can('stock.read'), 403);
    }

    private function write(string $action): void
    {
        $this->read();
        abort_unless($this->membership()->can('stock.write') && $this->membership()->can('stock.'.$action), 403, 'This stock operation is not included in your permissions.');
    }

    private function like(string $term): string
    {
        return '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower(trim($term))).'%';
    }

    private function categoryRule(): array
    {
        return ['nullable', Rule::in(array_keys(WarehouseProduct::FIELDS))];
    }

    public function options(Request $r)
    {
        $this->read();
        abort_unless($this->membership()->can('products.read'), 403);
        $d = $r->validate(['search' => 'nullable|string|max:150', 'warehouse_category' => $this->categoryRule(), 'location_id' => 'nullable|integer|min:1']);
        if (isset($d['location_id'])) StockLocation::where('active', true)->findOrFail($d['location_id']);
        $locations = StockLocation::where('active', true)->orderByDesc('is_default')->orderBy('name')->get(['id', 'name', 'code', 'is_default']);
        $location = $d['location_id'] ?? $locations->first()?->id;
        $q = Product::where('status', '!=', 'archived')->when($d['warehouse_category'] ?? null, fn ($q, $v) => $q->where('warehouse_category', $v));
        $exactCount = 0;
        if ($term = trim($d['search'] ?? '')) {
            $lower = mb_strtolower($term);
            $exact = (clone $q)->where(fn ($p) => $p->whereRaw('LOWER(sku) = ?', [$lower])
                ->orWhereRaw('LOWER(barcode) = ?', [$lower])->orWhereRaw('LOWER(internal_barcode) = ?', [$lower])->orWhereRaw('LOWER(internal_code) = ?', [$lower]));
            $exactCount = $exact->count();
            if ($exactCount > 0) $q = $exact;
            else {
                $like = $this->like($term);
                $q->where(fn ($p) => $p->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("LOWER(sku) LIKE ? ESCAPE '!'", [$like])->orWhereRaw("LOWER(brand) LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("LOWER(model) LIKE ? ESCAPE '!'", [$like])->orWhereRaw("LOWER(barcode) LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("LOWER(internal_barcode) LIKE ? ESCAPE '!'", [$like])->orWhereRaw("LOWER(internal_code) LIKE ? ESCAPE '!'", [$like]));
            }
        }
        $columns = ['id', 'name', 'sku', 'barcode', 'internal_barcode', 'internal_code', 'warehouse_category', 'warehouse_attributes', 'description', 'brand', 'model', 'color', 'material', 'category_id', 'status'];
        $products = $q->orderBy('name')->orderBy('id')->limit(50)->get($columns);
        $balances = $location ? StockBalance::where('location_id', $location)->whereIn('product_id', $products->pluck('id'))->get()->keyBy('product_id') : collect();
        $products = $products->map(function ($p) use ($columns, $balances) {
            $balance = $balances->get($p->id);
            return array_merge($p->only($columns), ['on_hand' => $balance?->on_hand ?? 0, 'reserved' => $balance?->reserved ?? 0, 'available' => $balance?->available ?? 0]);
        });
        return ['data' => ['locations' => $locations, 'products' => $products, 'exact_match_count' => $exactCount]];
    }

    /** Stock register reads existing source records rather than manufacturing parallel receipts. */
    public function index(Request $r)
    {
        $this->read();
        $d = $r->validate([
            'search' => 'nullable|string|max:150', 'status' => 'nullable|in:draft,confirmed,corrected,reversed,ordered,partially_received,received,cancelled',
            'source' => 'nullable|in:manual,supplier_ddt,purchase_order', 'location_id' => 'nullable|integer|min:1', 'warehouse_category' => $this->categoryRule(),
            'date_from' => 'nullable|date_format:Y-m-d', 'date_to' => $r->filled('date_from') ? 'nullable|date_format:Y-m-d|after_or_equal:date_from' : 'nullable|date_format:Y-m-d', 'page' => 'nullable|integer|min:1',
        ]);
        $shop = app(TenantContext::class)->id();
        $src = $d['source'] ?? null;
        $procurement = $this->membership()->can('procurement.read');
        abort_if($src && $src !== 'manual' && !$procurement, 403);
        $search = isset($d['search']) ? $this->like($d['search']) : null;
        $category = $d['warehouse_category'] ?? null;

        $manual = DB::table('stock_entries as se')->where('se.shop_id', $shop)
            ->selectRaw("se.id, 'manual' AS source, se.id AS source_id, se.number, se.entry_date, se.location_id, se.reason, se.status, se.version")
            ->selectRaw("(SELECT a.actor_name FROM audit_events a WHERE a.shop_id=se.shop_id AND a.subject_type='stock_entry' AND a.subject_id=se.id AND a.action=CASE WHEN se.status='draft' THEN 'stock_entry.created' ELSE 'stock_entry.confirmed' END ORDER BY a.id LIMIT 1) AS operator_name")
            ->selectRaw('COALESCE((SELECT SUM(l.quantity) FROM stock_entry_lines l WHERE l.shop_id=se.shop_id AND l.entry_id=se.id),0) AS quantity_total')
            ->selectRaw('COALESCE((SELECT SUM(l.returned_quantity) FROM stock_entry_lines l WHERE l.shop_id=se.shop_id AND l.entry_id=se.id),0) AS returned_quantity_total')
            ->when($search, fn ($q, $term) => $q->where(fn ($w) => $w->whereRaw("LOWER(se.number) LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("LOWER(se.reason) LIKE ? ESCAPE '!'", [$term])
                ->orWhereExists(fn ($l) => $l->selectRaw('1')->from('stock_entry_lines as sl')->whereColumn('sl.shop_id', 'se.shop_id')->whereColumn('sl.entry_id', 'se.id')
                    ->where(fn ($p) => $p->whereRaw("LOWER(sl.product_name) LIKE ? ESCAPE '!'", [$term])->orWhereRaw("LOWER(sl.product_sku) LIKE ? ESCAPE '!'", [$term])))))
            ->when($category, fn ($q, $v) => $q->whereExists(fn ($l) => $l->selectRaw('1')->from('stock_entry_lines as sl')->whereColumn('sl.shop_id', 'se.shop_id')->whereColumn('sl.entry_id', 'se.id')->where('sl.warehouse_category', $v)));
        if ($src && $src !== 'manual') $manual->whereRaw('1=0');

        if ($procurement && (!$src || $src === 'supplier_ddt')) {
            $ddt = DB::table('supplier_deliveries as sd')->join('suppliers as sup', fn ($j) => $j->on('sup.id', '=', 'sd.supplier_id')->on('sup.shop_id', '=', 'sd.shop_id'))->where('sd.shop_id', $shop)
                ->selectRaw("sd.id, 'supplier_ddt' AS source, sd.id AS source_id, sd.number, sd.received_on AS entry_date, sd.location_id, sup.name AS reason, sd.status, sd.version")
                ->selectRaw("(SELECT a.actor_name FROM audit_events a WHERE a.shop_id=sd.shop_id AND a.subject_type='supplier_delivery' AND a.subject_id=sd.id AND a.action=CASE WHEN sd.status='draft' THEN 'supplier_delivery.created' ELSE 'supplier_delivery.confirmed' END ORDER BY a.id LIMIT 1) AS operator_name")
                ->selectRaw('COALESCE((SELECT SUM(l.quantity) FROM supplier_delivery_lines l WHERE l.shop_id=sd.shop_id AND l.delivery_id=sd.id),0) AS quantity_total')
                ->selectRaw('COALESCE((SELECT SUM(l.returned_quantity) FROM supplier_delivery_lines l WHERE l.shop_id=sd.shop_id AND l.delivery_id=sd.id),0) AS returned_quantity_total')
                ->when($search, fn ($q, $term) => $q->where(fn ($w) => $w->whereRaw("LOWER(sd.number) LIKE ? ESCAPE '!'", [$term])
                    ->orWhereRaw("LOWER(sup.name) LIKE ? ESCAPE '!'", [$term])
                    ->orWhereExists(fn ($l) => $l->selectRaw('1')->from('supplier_delivery_lines as dl')->whereColumn('dl.shop_id', 'sd.shop_id')->whereColumn('dl.delivery_id', 'sd.id')
                        ->where(fn ($p) => $p->whereRaw("LOWER(dl.product_name) LIKE ? ESCAPE '!'", [$term])->orWhereRaw("LOWER(dl.product_sku) LIKE ? ESCAPE '!'", [$term])))))
                ->when($category, fn ($q, $v) => $q->whereExists(fn ($l) => $l->selectRaw('1')->from('supplier_delivery_lines as dl')
                    ->join('products as p', fn ($j) => $j->on('p.id', '=', 'dl.product_id')->on('p.shop_id', '=', 'dl.shop_id'))
                    ->whereColumn('dl.shop_id', 'sd.shop_id')->whereColumn('dl.delivery_id', 'sd.id')->where('p.warehouse_category', $v)));
            $manual->unionAll($ddt);
        }
        if ($procurement && (!$src || $src === 'purchase_order')) {
            // Only legacy unnumbered PO receipt movements appear here. DDT-backed
            // purchase movements have a separate supplier_delivery subject.
            $po = DB::table('purchase_orders as po')->join('suppliers as sup', fn ($j) => $j->on('sup.id', '=', 'po.supplier_id')->on('sup.shop_id', '=', 'po.shop_id'))->where('po.shop_id', $shop)
                ->whereExists(fn ($m) => $m->from('stock_movements as sm')->selectRaw('1')->whereColumn('sm.shop_id', 'po.shop_id')->whereColumn('sm.subject_id', 'po.id')->where('sm.subject_type', 'purchase_order')->where('sm.kind', 'purchase_receipt'))
                ->selectRaw("po.id, 'purchase_order' AS source, po.id AS source_id, po.number, (SELECT DATE(MAX(m.created_at)) FROM stock_movements m WHERE m.shop_id=po.shop_id AND m.subject_type='purchase_order' AND m.subject_id=po.id AND m.kind='purchase_receipt') AS entry_date, po.location_id, sup.name AS reason, po.status, po.version")
                ->selectRaw("(SELECT a.actor_name FROM audit_events a WHERE a.shop_id=po.shop_id AND a.subject_type='stock_movement' AND a.action='stock.purchase_receipt' AND a.subject_id=(SELECT MAX(m.id) FROM stock_movements m WHERE m.shop_id=po.shop_id AND m.subject_type='purchase_order' AND m.subject_id=po.id AND m.kind='purchase_receipt') ORDER BY a.id LIMIT 1) AS operator_name")
                ->selectRaw("COALESCE((SELECT SUM(m.quantity_delta) FROM stock_movements m WHERE m.shop_id=po.shop_id AND m.subject_type='purchase_order' AND m.subject_id=po.id AND m.kind='purchase_receipt'),0) AS quantity_total")
                ->selectRaw("COALESCE((SELECT -SUM(m.quantity_delta) FROM stock_movements m WHERE m.shop_id=po.shop_id AND m.subject_type='purchase_order' AND m.subject_id=po.id AND m.kind='purchase_return'),0) AS returned_quantity_total")
                ->when($search, fn ($q, $term) => $q->where(fn ($w) => $w->whereRaw("LOWER(po.number) LIKE ? ESCAPE '!'", [$term])
                    ->orWhereRaw("LOWER(sup.name) LIKE ? ESCAPE '!'", [$term])
                    ->orWhereExists(fn ($l) => $l->selectRaw('1')->from('stock_movements as pm')
                        ->join('products as p', fn ($j) => $j->on('p.id', '=', 'pm.product_id')->on('p.shop_id', '=', 'pm.shop_id'))
                        ->whereColumn('pm.shop_id', 'po.shop_id')->whereColumn('pm.subject_id', 'po.id')->where('pm.subject_type', 'purchase_order')->where('pm.kind', 'purchase_receipt')
                        ->where(fn ($p) => $p->whereRaw("LOWER(p.name) LIKE ? ESCAPE '!'", [$term])->orWhereRaw("LOWER(p.sku) LIKE ? ESCAPE '!'", [$term])))))
                ->when($category, fn ($q, $v) => $q->whereExists(fn ($l) => $l->selectRaw('1')->from('stock_movements as pm')
                    ->join('products as p', fn ($j) => $j->on('p.id', '=', 'pm.product_id')->on('p.shop_id', '=', 'pm.shop_id'))
                    ->whereColumn('pm.shop_id', 'po.shop_id')->whereColumn('pm.subject_id', 'po.id')->where('pm.subject_type', 'purchase_order')->where('pm.kind', 'purchase_receipt')->where('p.warehouse_category', $v)));
            $manual->unionAll($po);
        }

        $rows = DB::query()->fromSub($manual, 'register')
            ->when($d['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($d['location_id'] ?? null, fn ($q, $v) => $q->where('location_id', $v))
            ->when($d['date_from'] ?? null, fn ($q, $v) => $q->where('entry_date', '>=', $v))
            ->when($d['date_to'] ?? null, fn ($q, $v) => $q->where('entry_date', '<=', $v))
            ->orderByDesc('entry_date')->orderByDesc('id')->orderBy('source')->paginate(30);
        $locations = StockLocation::whereIn('id', $rows->pluck('location_id'))->get(['id', 'name', 'code', 'active'])->keyBy('id');
        return $rows->through(function ($row) use ($locations) {
            $data = (array) $row;
            $data['location'] = $locations->get((int) $row->location_id);
            foreach (['id', 'source_id', 'version', 'location_id', 'quantity_total', 'returned_quantity_total'] as $field) $data[$field] = (int) $data[$field];
            return $data;
        });
    }

    private function details(StockEntry $entry): array
    {
        $entry->load(['location:id,name,code,active', 'lines']);
        $result = $entry->toArray();
        $result['source'] = 'manual';
        $result['source_id'] = $entry->id;
        $result['quantity_total'] = $entry->lines->sum('quantity');
        $result['returned_quantity_total'] = $entry->lines->sum('returned_quantity');
        $ids = $entry->lines->pluck('product_id');
        $balances = StockBalance::where('location_id', $entry->location_id)->whereIn('product_id', $ids)->get()->keyBy('product_id');
        $batched = InventoryBatch::where('location_id', $entry->location_id)->whereIn('product_id', $ids)->groupBy('product_id')->selectRaw('product_id,SUM(quantity_on_hand) AS quantity')->pluck('quantity', 'product_id');
        $result['lines'] = $entry->lines->map(function ($line) use ($entry, $balances, $batched) {
            $balance = $balances->get($line->product_id);
            $correctable = in_array($entry->status, ['confirmed', 'corrected'])
                ? min($line->quantity - $line->returned_quantity, max(0, ($balance?->available ?? 0) - (int) $batched->get($line->product_id, 0))) : 0;
            return array_merge($line->toArray(), ['on_hand' => $balance?->on_hand ?? 0, 'reserved' => $balance?->reserved ?? 0,
                'available' => $balance?->available ?? 0, 'correctable_quantity' => $correctable]);
        })->values();
        $actorEvents = DB::table('audit_events')->where('shop_id', $entry->shop_id)->where('subject_type', 'stock_entry')->where('subject_id', $entry->id)
            ->whereIn('action', ['stock_entry.created', 'stock_entry.confirmed'])->orderBy('id')->get(['action','actor_name'])->keyBy('action');
        $result['created_operator_name'] = $actorEvents->get('stock_entry.created')?->actor_name;
        $result['confirmed_operator_name'] = $actorEvents->get('stock_entry.confirmed')?->actor_name;
        $movements = StockMovement::where('subject_type', 'stock_entry')->where('subject_id', $entry->id)->orderBy('id')->get();
        $actors = DB::table('audit_events')->where('shop_id', $entry->shop_id)->where('subject_type', 'stock_movement')->whereIn('subject_id', $movements->pluck('id'))
            ->orderBy('id')->get(['subject_id', 'actor_name'])->keyBy('subject_id');
        $result['stock_movements'] = $movements->map(fn ($m) => array_merge($m->toArray(), ['actor_name' => $actors->get($m->id)?->actor_name]));
        $result['corrections'] = DB::table('stock_entry_corrections')->where('shop_id', $entry->shop_id)->where('entry_id', $entry->id)->orderBy('id')
            ->get(['id','reason','items','actor_id','created_at'])->map(function ($c) use ($actors) {
                $items = json_decode($c->items, true, 512, JSON_THROW_ON_ERROR);
                return array_merge((array) $c, ['items' => $items, 'actor_name' => $actors->get($items[0]['movement_id'] ?? 0)?->actor_name]);
            });
        return ['data' => $result];
    }

    public function show(int $id)
    {
        $this->read();
        return $this->details(StockEntry::findOrFail($id));
    }

    public function save(Request $r, StockEntries $service, ?int $id = null)
    {
        $this->write($id ? 'edit' : 'create');
        abort_unless($this->membership()->can('products.read'), 403);
        $d = $r->validate([
            'number' => 'nullable|string|max:100', 'entry_date' => 'required|date_format:Y-m-d', 'location_id' => 'required|integer|min:1',
            'reason' => 'required|string|min:3|max:2000', 'notes' => 'nullable|string|max:4000', 'shop_id' => 'prohibited',
            'creation_key' => $id ? 'prohibited' : 'required|uuid', 'version' => $id ? 'required|integer|min:1' : 'prohibited',
            'lines' => 'required|array|min:1|max:100', 'lines.*' => 'array:product_id,quantity,description', 'lines.*.product_id' => 'required|integer|min:1|distinct',
            'lines.*.quantity' => 'required|integer|min:1|max:1000000', 'lines.*.description' => 'nullable|string|max:2000',
        ]);
        return response()->json($this->details($service->save($d, $r->user()->id, $id)), $id ? 200 : 201);
    }

    public function confirm(Request $r, StockEntries $service, int $id)
    {
        $this->write('create');
        $d = $r->validate(['version' => 'required|integer|min:1', 'creation_key' => 'required|uuid', 'shop_id' => 'prohibited']);
        return $this->details($service->confirm($id, $d, $r->user()->id));
    }

    public function correct(Request $r, StockEntries $service, int $id)
    {
        $this->write('edit');
        $d = $r->validate(['version' => 'required|integer|min:1', 'creation_key' => 'required|uuid', 'reason' => 'required|string|min:3|max:2000', 'shop_id' => 'prohibited',
            'items' => 'required|array|min:1|max:100', 'items.*' => 'array:id,quantity', 'items.*.id' => 'required|integer|min:1|distinct', 'items.*.quantity' => 'required|integer|min:1|max:1000000']);
        return $this->details($service->correct($id, $d, $r->user()->id));
    }
}
