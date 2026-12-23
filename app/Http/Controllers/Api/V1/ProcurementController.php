<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\InventoryBatch;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\StockLocation;
use App\Models\StockTransfer;
use App\Models\Supplier;
use App\Models\SupplierPriceListItem;
use App\Services\Audit;
use App\Services\Commerce\Money;
use App\Services\Commerce\Procurement;
use App\Services\Commerce\ShopLock;
use App\Services\FinancialVisibility;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProcurementController extends Controller
{
    private function permit(string $permission): void
    {
        abort_unless(app(TenantContext::class)->membership()->can($permission), 403);
    }

    public function suppliers(Request $r)
    {
        $this->permit('suppliers.read');
        $d = $r->validate(['search' => 'nullable|string|max:100', 'kind' => 'nullable|in:supplier,laboratory,carrier', 'active' => 'nullable|boolean', 'page' => 'nullable|integer|min:1']);

        return Supplier::when($d['search'] ?? null, fn ($q, $v) => $q->where(fn ($q) => $q->where('name', 'like', '%'.$v.'%')->orWhere('code', 'like', '%'.$v.'%')))->when($d['kind'] ?? null, fn ($q, $v) => $q->where('kind', $v))->when(array_key_exists('active', $d), fn ($q) => $q->where('active', $d['active']))->orderBy('name')->paginate(30);
    }

    public function saveSupplier(Request $r, ?int $id = null)
    {
        $this->permit('suppliers.write');
        if ($r->exists('payment_terms')) {
            FinancialVisibility::require(FinancialVisibility::ACCOUNTING);
        }
        $d = $r->validate(['code' => 'required|string|max:40', 'name' => 'required|string|max:150', 'kind' => 'required|in:supplier,laboratory,carrier', 'vat_number' => 'nullable|string|max:32', 'tax_code' => 'nullable|string|max:32', 'contact_name' => 'nullable|string|max:120', 'email' => 'nullable|email|max:150', 'phone' => 'nullable|string|max:50', 'payment_terms' => 'nullable|string|max:120', 'address' => 'nullable|string|max:2000', 'active' => 'required|boolean', 'version' => $id ? 'required|integer|min:1' : 'prohibited']);

        return DB::transaction(function () use ($d, $id, $r) {
            ShopLock::acquire();
            $supplier = $id ? Supplier::lockForUpdate()->findOrFail($id) : new Supplier;
            if ($id) {
                abort_unless($supplier->version === (int) $d['version'], 409, 'Supplier changed. Refresh before saving.');
            }
            if (Supplier::whereRaw('LOWER(code) = ?', [mb_strtolower($d['code'])])->when($id, fn ($q) => $q->whereKeyNot($id))->exists()) {
                throw ValidationException::withMessages(['code' => 'This supplier code already exists.']);
            }
            $supplier->fill($d);
            if ($id) {
                $supplier->version++;
            } $supplier->save();
            Audit::record('supplier.saved', $supplier->shop_id, $r->user()->id, 'supplier', $supplier->id);

            return response()->json(['data' => $supplier], $id ? 200 : 201);
        }, 3);
    }

    public function priceList(Request $r, int $supplier)
    {
        $this->permit('suppliers.read');
        FinancialVisibility::require(FinancialVisibility::COST);
        Supplier::findOrFail($supplier);

        return SupplierPriceListItem::with('product:id,name,sku,brand')->where('supplier_id', $supplier)->orderBy('product_id')->paginate(100);
    }

    public function savePriceList(Request $r, int $supplier, ?int $id = null)
    {
        $this->permit('suppliers.write');
        FinancialVisibility::require(FinancialVisibility::COST);
        $d = $r->validate(['product_id' => 'required|integer|min:1', 'supplier_sku' => 'nullable|string|max:100', 'cost' => 'required|string|max:24', 'valid_from' => 'nullable|date', 'valid_until' => 'nullable|date|after_or_equal:valid_from', 'active' => 'required|boolean']);

        return DB::transaction(function () use ($supplier, $id, $d) {
            $shop = ShopLock::acquire();
            Supplier::findOrFail($supplier);
            $product = Product::findOrFail($d['product_id']);
            $item = $id ? SupplierPriceListItem::where('supplier_id', $supplier)->findOrFail($id) : new SupplierPriceListItem;
            if (! $id && SupplierPriceListItem::where('supplier_id', $supplier)->where('product_id', $product->id)->exists()) {
                throw ValidationException::withMessages(['product_id' => 'This product already has a price-list entry for the supplier.']);
            }
            $item->fill(['supplier_catalogue_item_id' => null, 'supplier_id' => $supplier, 'product_id' => $product->id, 'supplier_sku' => $d['supplier_sku'] ?? null, 'cost_minor' => Money::parse($d['cost'], $shop->currency), 'currency' => $shop->currency, 'price_decimals' => Money::precision($shop->currency), 'valid_from' => $d['valid_from'] ?? null, 'valid_until' => $d['valid_until'] ?? null, 'active' => $d['active']]);
            $item->save();

            return response()->json(['data' => $item->load('product:id,name,sku,brand')], $id ? 200 : 201);
        }, 3);
    }

    public function locations()
    {
        $this->permit('stock.read');

        return ['data' => StockLocation::orderByDesc('is_default')->orderBy('name')->get()];
    }

    public function saveLocation(Request $r, ?int $id = null)
    {
        $this->permit('stock.write');
        $d = $r->validate(['code' => 'required|string|max:40', 'name' => 'required|string|max:100', 'location_type' => 'required|in:warehouse,store,lab', 'is_default' => 'required|boolean', 'active' => 'required|boolean']);

        return DB::transaction(function () use ($r, $d, $id) {
            ShopLock::acquire();
            $location = $id ? StockLocation::lockForUpdate()->findOrFail($id) : new StockLocation;
            if (StockLocation::whereRaw('LOWER(code) = ?', [mb_strtolower($d['code'])])->when($id, fn ($q) => $q->whereKeyNot($id))->exists()) {
                throw ValidationException::withMessages(['code' => 'This location code already exists.']);
            }
            if ($d['is_default']) {
                StockLocation::where('is_default', true)->update(['is_default' => false]);
            }
            if ($id && $location->is_default && ! $d['is_default']) {
                abort_unless(StockLocation::where('is_default', true)->whereKeyNot($id)->exists(), 422, 'Choose another default location first.');
            }
            $location->fill($d);
            $location->save();
            Audit::record('stock_location.saved', $location->shop_id, $r->user()->id, 'stock_location', $location->id);

            return response()->json(['data' => $location], $id ? 200 : 201);
        }, 3);
    }

    public function batches(Request $r)
    {
        $this->permit('stock.read');
        $d = $r->validate(['product_id' => 'nullable|integer|min:1', 'location_id' => 'nullable|integer|min:1', 'expiring_before' => 'nullable|date', 'page' => 'nullable|integer|min:1']);

        return InventoryBatch::with(['product:id,name,sku', 'location:id,name,code'])->when($d['product_id'] ?? null, fn ($q, $v) => $q->where('product_id', $v))->when($d['location_id'] ?? null, fn ($q, $v) => $q->where('location_id', $v))->when($d['expiring_before'] ?? null, fn ($q, $v) => $q->whereDate('expires_on', '<=', $v))->orderBy('expires_on')->paginate(50);
    }

    public function purchaseOrders(Request $r)
    {
        $this->permit('procurement.read');
        $d = $r->validate(['status' => 'nullable|in:draft,ordered,partially_received,received,cancelled', 'receivable' => 'nullable|boolean', 'supplier_id' => 'nullable|integer|min:1', 'page' => 'nullable|integer|min:1']);

        return PurchaseOrder::with(['supplier', 'location'])->when($d['receivable'] ?? false, fn ($q) => $q->whereIn('status', ['ordered', 'partially_received']))->when($d['status'] ?? null, fn ($q, $v) => $q->where('status', $v))->when($d['supplier_id'] ?? null, fn ($q, $v) => $q->where('supplier_id', $v))->orderByDesc('id')->paginate(30);
    }

    public function purchaseOrder(int $id)
    {
        $this->permit('procurement.read');

        return ['data' => PurchaseOrder::with(['supplier', 'location', 'items.product', 'items.batches'])->findOrFail($id)];
    }

    private function purchaseOrderData(Request $r, bool $edit): array
    {
        $this->permit('procurement.write');
        FinancialVisibility::require(FinancialVisibility::COST);
        if ($r->exists('payment_method') || $r->exists('payment_terms') || $r->exists('payment_due_on')) {
            FinancialVisibility::require(FinancialVisibility::ACCOUNTING);
        }
        return $r->validate([
            'supplier_id' => 'required|integer|min:1', 'location_id' => 'required|integer|min:1',
            'expected_on' => 'nullable|date', 'notes' => 'nullable|string|max:4000',
            'document_on' => 'nullable|date_format:Y-m-d',
            'company_identity' => 'nullable|array:vat_number,tax_code',
            'company_identity.vat_number' => 'nullable|string|max:32',
            'company_identity.tax_code' => 'nullable|string|max:32',
            'payment_method' => 'nullable|in:bank_transfer,cash,card,cheque,direct_debit,rid_sdd,riba,cash_on_delivery,other',
            'payment_terms' => 'nullable|string|max:120',
            'payment_due_on' => 'nullable|date_format:Y-m-d',
            'creation_key' => $edit ? 'prohibited' : 'required|uuid',
            'version' => $edit ? 'required|integer|min:1' : 'prohibited',
            'items' => 'required|array|min:1|max:100',
            'items.*.product_id' => 'required|integer|min:1|distinct',
            'items.*.quantity' => 'required|integer|min:1|max:1000000',
            'items.*.unit_cost' => 'required|string|max:24',
            'items.*.description' => 'nullable|string|max:1000',
            'items.*.vat_basis_points' => 'nullable|integer|min:0|max:10000',
        ]);
    }

    public function createPurchaseOrder(Request $r, Procurement $procurement)
    {
        return response()->json(['data' => $procurement->createPurchaseOrder($this->purchaseOrderData($r, false), $r->user()->id)], 201);
    }

    public function updatePurchaseOrder(Request $r, Procurement $procurement, int $id)
    {
        return ['data' => $procurement->updatePurchaseOrder($id, $this->purchaseOrderData($r, true), $r->user()->id)];
    }

    public function transitionPurchaseOrder(Request $r, Procurement $procurement, int $id)
    {
        $this->permit('procurement.write');
        $d = $r->validate(['action' => 'required|in:order,cancel,verify_invoice', 'version' => 'required|integer|min:1', 'invoice_number' => 'required_if:action,verify_invoice|nullable|string|max:100', 'invoice_due_on' => 'nullable|date']);
        if ($d['action'] === 'verify_invoice') {
            FinancialVisibility::require(FinancialVisibility::ACCOUNTING);
        }

        return ['data' => $procurement->transitionPurchaseOrder($id, $d, $r->user()->id)];
    }

    public function receivePurchaseOrder(Request $r, Procurement $procurement, int $id)
    {
        $this->permit('procurement.write');
        $this->permit('stock.write');
        $d = $r->validate(['version' => 'required|integer|min:1', 'creation_key' => 'required|uuid', 'items' => 'required|array|min:1|max:100', 'items.*.id' => 'required|integer|min:1|distinct', 'items.*.quantity' => 'required|integer|min:1|max:1000000', 'items.*.lot_number' => 'nullable|string|max:100', 'items.*.expires_on' => 'nullable|date', 'source_document_id' => 'nullable|integer|min:1', 'delivery_id' => 'nullable|integer|min:1', 'delivery_version' => 'required_with:delivery_id|integer|min:1', 'ddt' => 'nullable|array:number,document_date,received_on,notes', 'ddt.number' => 'required_with:ddt|string|max:100', 'ddt.document_date' => 'required_with:ddt|date_format:Y-m-d', 'ddt.received_on' => 'required_with:ddt|date_format:Y-m-d|after_or_equal:ddt.document_date|before_or_equal:'.now(app(TenantContext::class)->membership()->shop->timezone ?: 'UTC')->toDateString(), 'ddt.notes' => 'nullable|string|max:4000']);
        if (! empty($d['source_document_id'])) {
            $this->permit('files.read');
            FinancialVisibility::require(FinancialVisibility::COST);
        }

        return ['data' => $procurement->receivePurchaseOrder($id, $d, $r->user()->id)];
    }

    public function returnPurchaseOrder(Request $r, Procurement $procurement, int $id)
    {
        $this->permit('procurement.write');
        $this->permit('stock.write');
        $d = $r->validate(['version' => 'required|integer|min:1', 'creation_key' => 'required|uuid', 'reason' => 'required|string|min:3|max:2000', 'items' => 'required|array|min:1|max:100', 'items.*.id' => 'required|integer|min:1|distinct', 'items.*.batch_id' => 'required|integer|min:1', 'items.*.quantity' => 'required|integer|min:1|max:1000000']);

        return ['data' => $procurement->returnToSupplier($id, $d, $r->user()->id)];
    }

    public function transfers(Request $r)
    {
        $this->permit('stock.read');
        $d = $r->validate(['status' => 'nullable|in:draft,in_transit,received,cancelled', 'page' => 'nullable|integer|min:1', 'id' => 'nullable|integer|min:1']);

        return StockTransfer::with(['fromLocation', 'toLocation'])->when($d['id'] ?? null, fn ($q, $v) => $q->whereKey($v))->when($d['status'] ?? null, fn ($q, $v) => $q->where('status', $v))->orderByDesc('id')->paginate(30);
    }

    public function transfer(int $id)
    {
        $this->permit('stock.read');

        return ['data' => StockTransfer::with(['fromLocation', 'toLocation', 'items.product'])->findOrFail($id)];
    }

    public function createTransfer(Request $r, Procurement $procurement)
    {
        $this->permit('stock.write');
        $d = $r->validate(['from_location_id' => 'required|integer|min:1', 'to_location_id' => 'required|integer|min:1|different:from_location_id', 'notes' => 'nullable|string|max:4000', 'creation_key' => 'required|uuid', 'items' => 'required|array|min:1|max:100', 'items.*.product_id' => 'required|integer|min:1|distinct', 'items.*.quantity' => 'required|integer|min:1|max:1000000']);

        return response()->json(['data' => $procurement->createTransfer($d, $r->user()->id)], 201);
    }

    public function transitionTransfer(Request $r, Procurement $procurement, int $id)
    {
        $this->permit('stock.write');
        $d = $r->validate(['action' => 'required|in:dispatch,receive,cancel', 'version' => 'required|integer|min:1']);

        return ['data' => $procurement->transitionTransfer($id, $d, $r->user()->id)];
    }
}
