<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\StockBalance;
use App\Models\StockMovement;
use App\Services\Commerce\SalesLedger;
use App\Services\FinancialVisibility;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AnalyticsController extends Controller
{
    private function period(Request $request): array
    {
        abort_unless(app(TenantContext::class)->membership()->can('reports.advanced'), 403);
        $data = $request->validate(['from' => 'required|date_format:Y-m-d', 'to' => 'required|date_format:Y-m-d|after_or_equal:from']);
        $shop = app(TenantContext::class)->membership()->shop;
        $from = CarbonImmutable::createFromFormat('!Y-m-d', $data['from'], $shop->timezone)->utc();
        $to = CarbonImmutable::createFromFormat('!Y-m-d', $data['to'], $shop->timezone)->addDay()->utc();
        abort_if($from->diffInDays($to) > 366, 422, 'Choose a reporting period of up to 366 days.');
        return [$data, $from, $to];
    }

    private function fulfilled($from, $to)
    {
        return Order::where('orders.status', 'fulfilled')->where('orders.fulfilled_at', '>=', $from)->where('orders.fulfilled_at', '<', $to)->whereNotExists(function ($query) {
            $query->selectRaw('1')->from('sale_entries as reversals')->whereColumn('reversals.order_id', 'orders.id')->where('reversals.kind', 'reversal');
        });
    }

    public function overview(Request $request)
    {
        [$data, $from, $to] = $this->period($request);
        $orders = $this->fulfilled($from, $to);
        $orderIds = (clone $orders)->pluck('id');
        $membership = app(TenantContext::class)->membership();
        $turnover = FinancialVisibility::can(FinancialVisibility::TURNOVER);
        $profitability = FinancialVisibility::canSeeProfitability();
        $ledger = \App\Models\SaleEntry::where('created_at', '>=', $from)->where('created_at', '<', $to);
        $groupedProducts = OrderItem::query()->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->whereIn('order_items.order_id', $orderIds)
            ->selectRaw('order_items.product_id, order_items.name, order_items.sku, order_items.brand, SUM(order_items.quantity) as units')
            ->groupBy('order_items.product_id', 'order_items.name', 'order_items.sku', 'order_items.brand')
            ->orderByDesc($turnover ? 'revenue_minor' : 'units')->orderBy('order_items.name')->limit(20);
        if ($turnover) {
            $groupedProducts->selectRaw('SUM(order_items.total_minor) as revenue_minor');
        }
        if ($profitability) {
            $groupedProducts->selectRaw('SUM(order_items.quantity * order_items.unit_cost_minor) as cost_minor');
        }
        $products = $groupedProducts->get();
        $brands = $turnover ? (clone $products)->groupBy(fn ($row) => $row->brand ?: 'Unbranded')->map(fn ($rows, $brand) => ['brand' => $brand, 'revenue_minor' => $rows->sum('revenue_minor'), 'units' => $rows->sum('units')])->sortByDesc('revenue_minor')->values() : [];
        $staff = $turnover ? (clone $orders)->selectRaw('orders.created_by, users.name, COUNT(*) as orders, SUM(orders.total_minor) as revenue_minor')->join('users', 'users.id', '=', 'orders.created_by')->groupBy('orders.created_by', 'users.name')->orderByDesc('revenue_minor')->get() : [];
        $products = $products->map(fn ($row) => [
            ...$row->only(['product_id', 'name', 'sku', 'brand', 'units']),
            ...($turnover ? ['revenue_minor' => (int) $row->revenue_minor] : []),
            ...($profitability ? [
                'cost_minor' => (int) $row->cost_minor,
                'profit_margin_minor' => (int) $row->revenue_minor - (int) $row->cost_minor,
            ] : []),
        ]);
        $inventory = $membership->can('stock.read') ? Product::where('status', 'active')->with('category:id,name')->get()->map(function (Product $product) use ($from, $to) {
            $onHand = (int) StockBalance::where('product_id', $product->id)->sum('on_hand');
            $available = (int) StockBalance::where('product_id', $product->id)->sum(DB::raw('on_hand - reserved'));
            $sold = (int) StockMovement::where('product_id', $product->id)->where('kind', 'fulfilment')->where('created_at', '>=', $from)->where('created_at', '<', $to)->sum(DB::raw('-quantity_delta'));
            return ['product_id' => $product->id, 'sku' => $product->sku, 'name' => $product->name, 'category' => $product->category?->name, 'on_hand' => $onHand, 'available' => $available, 'sold_units' => $sold, 'turnover' => $onHand ? round($sold / max(1, $onHand), 2) : null, 'slow' => $onHand > 0 && $sold === 0];
        }) : collect();
        $suppliers = $membership->can('procurement.read') ? PurchaseOrder::with('supplier:id,code,name')->where('created_at', '>=', $from)->where('created_at', '<', $to)->get()->groupBy('supplier_id')->map(function ($rows) { $supplier = $rows->first()->supplier; return ['supplier_id' => $supplier?->id, 'supplier' => $supplier?->name, 'purchase_orders' => $rows->count(), 'open_orders' => $rows->whereNotIn('status', ['received', 'cancelled'])->count()]; })->values() : [];

        return ['period' => ['from' => $data['from'], 'to' => $data['to']], 'summary' => $turnover ? SalesLedger::summary($ledger) : [], 'products' => $products, 'brands' => $brands, 'staff' => $staff, 'inventory' => $inventory->sortByDesc('slow')->values(), 'suppliers' => $suppliers];
    }
}
