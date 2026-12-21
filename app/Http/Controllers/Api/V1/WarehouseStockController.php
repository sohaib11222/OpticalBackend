<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AuditEvent;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\PurchaseOrderItem;
use App\Models\StockBalance;
use App\Models\StockLocation;
use App\Models\StockMovement;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class WarehouseStockController extends Controller
{
    private const KINDS = ['receipt', 'adjustment', 'adjustment_reversal', 'reservation', 'release', 'fulfilment', 'sale_reversal', 'purchase_receipt', 'purchase_return', 'transfer_out', 'transfer_in', 'vista_allocation', 'vista_reservation', 'vista_release'];

    private function authorizeRead(): void
    {
        abort_unless(app(TenantContext::class)->membership()->can('stock.read'), 403);
    }

    public function filters()
    {
        $this->authorizeRead();

        return ['data' => [
            'categories' => ProductCategory::orderBy('name')->get(['id', 'name']),
            'locations' => StockLocation::orderBy('name')->get(['id', 'name', 'active']),
        ]];
    }

    public function balances(Request $request)
    {
        $this->authorizeRead();
        $d = $request->validate([
            'search' => 'nullable|string|max:150',
            'category_id' => 'nullable|integer|min:1',
            'location_id' => 'nullable|integer|min:1',
            'low' => 'nullable|boolean',
            'page' => 'nullable|integer|min:1',
            'from' => 'nullable|required_with:to|date_format:Y-m-d',
            'to' => 'nullable|required_with:from|date_format:Y-m-d|after_or_equal:from',
        ]);
        [$from, $until] = $this->dateBounds($d, true);
        $movement = StockMovement::query()
            ->whereColumn('stock_movements.product_id', 'stock_balances.product_id')
            ->whereColumn('stock_movements.location_id', 'stock_balances.location_id');
        $outstanding = PurchaseOrderItem::query()
            ->join('purchase_orders', function ($join) {
                $join->on('purchase_orders.id', '=', 'purchase_order_items.purchase_order_id')
                    ->on('purchase_orders.shop_id', '=', 'purchase_order_items.shop_id');
            })
            ->whereColumn('purchase_order_items.product_id', 'stock_balances.product_id')
            ->whereColumn('purchase_orders.location_id', 'stock_balances.location_id')
            ->whereIn('purchase_orders.status', ['ordered', 'partially_received'])
            ->selectRaw('COALESCE(SUM(ordered_quantity - received_quantity), 0)');

        // Ordered goods may be heading to a location which has never held this SKU.
        // Surface those incoming rows without creating stock or zero-balance records.
        $balances = StockBalance::query()->select(['id', 'shop_id', 'product_id', 'location_id', 'on_hand', 'reserved', 'version']);
        $incomingOnly = PurchaseOrderItem::query()
            ->join('purchase_orders', function ($join) {
                $join->on('purchase_orders.id', '=', 'purchase_order_items.purchase_order_id')
                    ->on('purchase_orders.shop_id', '=', 'purchase_order_items.shop_id');
            })
            ->whereIn('purchase_orders.status', ['ordered', 'partially_received'])
            ->whereColumn('received_quantity', '<', 'ordered_quantity')
            ->whereNotExists(StockBalance::query()->selectRaw('1')
                ->whereColumn('stock_balances.product_id', 'purchase_order_items.product_id')
                ->whereColumn('stock_balances.location_id', 'purchase_orders.location_id')->toBase())
            ->selectRaw('-MIN(purchase_order_items.id) AS id, purchase_order_items.shop_id, purchase_order_items.product_id, purchase_orders.location_id, 0 AS on_hand, 0 AS reserved, 0 AS version')
            ->groupBy('purchase_order_items.shop_id', 'purchase_order_items.product_id', 'purchase_orders.location_id');

        return StockBalance::query()->fromSub($balances->toBase()->unionAll($incomingOnly->toBase()), 'stock_balances')->select('stock_balances.*')
            ->with([
                'location:id,name,code,active',
                'product:id,category_id,name,sku,status,color,variation_attributes,low_stock_threshold,max_stock_threshold',
            ])
            ->addSelect([
                'incoming' => $outstanding,
                'net_sold' => (clone $movement)->whereIn('kind', ['fulfilment', 'sale_reversal'])
                    ->where('created_at', '>=', $from)->where('created_at', '<', $until)
                    ->selectRaw('COALESCE(-SUM(quantity_delta), 0)'),
                'last_purchase_at' => (clone $movement)->where('kind', 'purchase_receipt')->selectRaw('MAX(created_at)'),
                'last_sale_at' => (clone $movement)->where('kind', 'fulfilment')->selectRaw('MAX(created_at)'),
            ])
            ->withCasts(['incoming' => 'integer', 'net_sold' => 'integer', 'last_purchase_at' => 'datetime', 'last_sale_at' => 'datetime'])
            ->when($d['location_id'] ?? null, fn ($q, $id) => $q->where('location_id', $id))
            ->whereHas('product', function ($q) use ($d) {
                $this->filterProduct($q, $d);
                if ($d['low'] ?? false) {
                    $q->where('status', 'active')->whereRaw('stock_balances.on_hand - stock_balances.reserved <= products.low_stock_threshold');
                }
            })
            ->orderBy('product_id')->orderBy('id')->paginate(30);
    }

    public function movements(Request $request)
    {
        $this->authorizeRead();
        $d = $request->validate([
            'search' => 'nullable|string|max:150',
            'location_id' => 'nullable|integer|min:1',
            'product_id' => 'nullable|integer|min:1',
            'kind' => ['nullable', Rule::in(self::KINDS)],
            'operator' => 'nullable|string|max:150',
            'outgoing' => 'nullable|boolean',
            'page' => 'nullable|integer|min:1',
            'from' => 'nullable|required_with:to|date_format:Y-m-d',
            'to' => 'nullable|required_with:from|date_format:Y-m-d|after_or_equal:from',
        ]);
        [$from, $until] = $this->dateBounds($d);
        $actor = AuditEvent::query()
            ->where('audit_events.shop_id', app(TenantContext::class)->id())
            ->where('subject_type', 'stock_movement')
            ->whereColumn('subject_id', 'stock_movements.id')
            ->whereColumn('audit_events.actor_id', 'stock_movements.actor_id')
            ->whereNotNull('actor_name');

        $rows = StockMovement::query()->select('stock_movements.*')
            ->addSelect(['actor_name' => (clone $actor)->select('actor_name')->orderBy('id')->take(1)])
            ->with(['actor:id,name', 'reversal:id,reverses_id'])
            ->when($d['location_id'] ?? null, fn ($q, $id) => $q->where('location_id', $id))
            ->when($d['product_id'] ?? null, fn ($q, $id) => $q->where('product_id', $id))
            ->when($d['kind'] ?? null, fn ($q, $kind) => $q->where('kind', $kind))
            ->when($d['outgoing'] ?? false, fn ($q) => $q->where('quantity_delta', '<', 0))
            ->when($from, fn ($q) => $q->where('stock_movements.created_at', '>=', $from)->where('stock_movements.created_at', '<', $until))
            ->when($d['operator'] ?? null, function ($q, $name) use ($actor) {
                $like = $this->like($name);
                $q->where(function ($q) use ($actor, $like) {
                    $q->whereExists((clone $actor)->whereRaw("LOWER(actor_name) LIKE ? ESCAPE '!'", [$like])->selectRaw('1')->toBase())
                        ->orWhere(fn ($q) => $q->whereNotExists((clone $actor)->selectRaw('1')->toBase())
                            ->whereHas('actor', fn ($u) => $u->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$like])));
                });
            })
            ->when($d['search'] ?? null, fn ($q, $search) => $q->whereIn('product_id', Product::query()->select('id')
                ->where(fn ($products) => $this->filterProduct($products, ['search' => $search]))))
            ->orderByDesc('id')->paginate(30);

        // Only attach stock-facing identity and location, not pricing, invoices or customer information.
        $products = Product::whereIn('id', $rows->pluck('product_id'))->get(['id', 'name', 'sku'])->keyBy('id');
        $locations = StockLocation::whereIn('id', $rows->pluck('location_id'))->get(['id', 'name', 'code', 'active'])->keyBy('id');
        $versions = StockBalance::whereIn('product_id', $rows->pluck('product_id'))
            ->whereIn('location_id', $rows->pluck('location_id'))->get(['product_id', 'location_id', 'version'])
            ->keyBy(fn ($row) => $row->product_id.':'.$row->location_id);

        return $rows->through(function ($movement) use ($products, $locations, $versions) {
            $data = $movement->toArray();
            $data['product'] = $products->get($movement->product_id);
            $data['location'] = $locations->get($movement->location_id);
            $data['balance_version'] = $versions->get($movement->product_id.':'.$movement->location_id)?->version;

            return $data;
        });
    }

    private function filterProduct(Builder $query, array $filter): void
    {
        $query->when($filter['category_id'] ?? null, fn ($q, $id) => $q->where('category_id', $id))
            ->when($filter['search'] ?? null, function ($q, $value) {
                $term = $this->like($value);
                $q->where(fn ($p) => $p->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$term])
                    ->orWhereRaw("LOWER(sku) LIKE ? ESCAPE '!'", [$term])
                    ->orWhereRaw("LOWER(barcode) LIKE ? ESCAPE '!'", [$term])
                    ->orWhereRaw("LOWER(internal_barcode) LIKE ? ESCAPE '!'", [$term])
                    ->orWhereRaw("LOWER(internal_code) LIKE ? ESCAPE '!'", [$term]));
            });
    }

    private function like(string $value): string
    {
        return '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($value)).'%';
    }

    // Pull inclusive calendar days using the shop's timezone across daylight-saving changes.
    private function dateBounds(array $d, bool $defaultMonth = false): array
    {
        $zone = app(TenantContext::class)->membership()->shop->timezone ?: 'UTC';
        if (! isset($d['from'], $d['to'])) {
            if (! $defaultMonth) {
                return [null, null];
            }

            $now = CarbonImmutable::now($zone);

            return [$now->startOfMonth()->utc(), $now->addDay()->startOfDay()->utc()];
        }

        return [
            CarbonImmutable::parse($d['from'], $zone)->startOfDay()->utc(),
            CarbonImmutable::parse($d['to'], $zone)->addDay()->startOfDay()->utc(),
        ];
    }
}
