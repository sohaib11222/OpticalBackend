<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\{Product,PurchaseOrder,StockBalance,StockLocation,Supplier,SupplierDelivery,SupplierCatalogueItem};
use App\Services\{AccessCatalog,FinancialVisibility};
use App\Services\Commerce\{SupplierDeliveries,SupplierDocumentIdentity,SupplierCatalogueReceiving,WarehouseProduct};
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SupplierDeliveryController extends Controller
{
    private function permitRead(): void
    {
        $m=app(TenantContext::class)->membership();
        abort_unless($m->can('procurement.read') || ($m->can('accounting.read') && FinancialVisibility::can(FinancialVisibility::ACCOUNTING)),403);
    }
    private function permitWrite(string $action='receive'): void
    {
        $m=app(TenantContext::class)->membership();
        $fine='procurement.'.$action;
        $legacy=!str_starts_with($m->role->name??'','operator_') && !array_key_exists($fine,$m->permission_overrides??[]) && collect(AccessCatalog::ROUTE_LEGACY_FALLBACK[$fine]??[])->contains(fn($p)=>$m->can($p));
        abort_unless($m->can('procurement.write') && $m->can('stock.write') && ($m->can($fine) || $legacy),403);
    }
    private function details(SupplierDelivery $delivery): SupplierDelivery
    {
        $delivery->load(['supplier','location','purchaseOrder','lines.product']);
        $delivery->setAttribute('quantity_total',$delivery->lines->sum('quantity'));
        $delivery->setAttribute('returned_quantity_total',$delivery->lines->sum('returned_quantity'));
        $delivery->setAttribute('confirmed_operator_name',DB::table('audit_events')->where('shop_id',$delivery->shop_id)->where('subject_type','supplier_delivery')->where('subject_id',$delivery->id)->where('action','supplier_delivery.confirmed')->value('actor_name'));
        $delivery->setAttribute('stock_movements',\App\Models\StockMovement::where('subject_type','supplier_delivery')->where('subject_id',$delivery->id)->orderBy('id')->get());
        return $this->enrich($delivery);
    }
    private function enrich(SupplierDelivery $delivery): SupplierDelivery
    {
        if (FinancialVisibility::can(FinancialVisibility::ACCOUNTING) && app(TenantContext::class)->membership()->can('accounting.read')) {
            $delivery->setAttribute('invoice_id',DB::table('supplier_invoice_deliveries')->where('shop_id',$delivery->shop_id)->where('delivery_id',$delivery->id)->value('invoice_id'));
            $external=DB::table('vista_warehouse_receipts')->where('shop_id',$delivery->shop_id)->where('source_type','supplier_delivery')->where('source_id',$delivery->id)->first();
            $delivery->setAttribute('billing_status',$external ? 'paid_externally' : ($delivery->invoice_id ? 'billed' : (in_array($delivery->status,['confirmed','corrected']) ? 'to_invoice' : null)));
            $advances=DB::table('supplier_advances')->where('shop_id',$delivery->shop_id)->where('delivery_id',$delivery->id)->where('status','available');
            $delivery->setAttribute('advance_total_minor',(int)(clone $advances)->sum('amount_minor'));
            $delivery->setAttribute('advance_allocated_minor',(int)(clone $advances)->sum('allocated_minor'));
            $delivery->setAttribute('advance_available_minor',$delivery->advance_total_minor-$delivery->advance_allocated_minor);
        }
        return $delivery;
    }
    public function index(Request $r)
    {
        $this->permitRead();
        $d=$r->validate(['search'=>'nullable|string|max:100','supplier_id'=>'nullable|integer|min:1','status'=>'nullable|in:draft,confirmed,corrected,reversed','billing_status'=>'nullable|in:to_invoice,billed,paid_externally','date_from'=>'nullable|date_format:Y-m-d','date_to'=>'nullable|date_format:Y-m-d','page'=>'nullable|integer|min:1']);
        if (isset($d['billing_status'])) {
            FinancialVisibility::require(FinancialVisibility::ACCOUNTING);
            abort_unless(app(TenantContext::class)->membership()->can('accounting.read'),403);
        }
        $q=SupplierDelivery::with(['supplier','location','purchaseOrder'])->withCount('lines')->withSum('lines as quantity_total','quantity')->withSum('lines as returned_quantity_total','returned_quantity')->when($d['search']??null,fn($q,$v)=>$q->where(fn($q)=>$q->where('number','like','%'.$v.'%')->orWhereHas('supplier',fn($q)=>$q->where('name','like','%'.$v.'%'))))->when($d['supplier_id']??null,fn($q,$v)=>$q->where('supplier_id',$v))->when($d['status']??null,fn($q,$v)=>$q->where('status',$v))->when($d['date_from']??null,fn($q,$v)=>$q->whereDate('document_date','>=',$v))->when($d['date_to']??null,fn($q,$v)=>$q->whereDate('document_date','<=',$v));
        if (!empty($d['billing_status'])) {
            $linked=DB::table('supplier_invoice_deliveries')->where('shop_id',app(TenantContext::class)->id())->select('delivery_id');
            if ($d['billing_status']==='billed') $q->whereIn('id',$linked);
            elseif ($d['billing_status']==='paid_externally') $q->whereIn('id',DB::table('vista_warehouse_receipts')->where('shop_id',app(TenantContext::class)->id())->where('source_type','supplier_delivery')->select('source_id'));
            else $q->whereIn('status',['confirmed','corrected'])->whereNotIn('id',$linked)->whereNotIn('id',DB::table('vista_warehouse_receipts')->where('shop_id',app(TenantContext::class)->id())->where('source_type','supplier_delivery')->select('source_id'));
        }
        $summaryQuery=(clone $q)->whereIn('status',['confirmed','corrected','reversed']);
        $summaryIds=(clone $summaryQuery)->select('supplier_deliveries.id');
        $summary = ['confirmed_quantity'=>(int)DB::table('supplier_delivery_lines')->where('shop_id',app(TenantContext::class)->id())->whereIn('delivery_id',$summaryIds)->sum(DB::raw('quantity-returned_quantity'))];
        if(FinancialVisibility::can(FinancialVisibility::ACCOUNTING) && app(TenantContext::class)->membership()->can('accounting.read')) {
            $linked=DB::table('supplier_invoice_deliveries')->where('shop_id',app(TenantContext::class)->id())->select('delivery_id');
            $toInvoice=(clone $summaryQuery)->whereIn('status',['confirmed','corrected'])->whereNotIn('id',$linked)->whereNotIn('id',DB::table('vista_warehouse_receipts')->where('shop_id',app(TenantContext::class)->id())->where('source_type','supplier_delivery')->select('source_id'));
            $summary['to_invoice_count']=(clone $toInvoice)->count();
            $summary['billed_count']=(clone $summaryQuery)->whereIn('id',$linked)->count();
            if(FinancialVisibility::can(FinancialVisibility::COST)) $summary['estimated_to_invoice_minor']=(int)$toInvoice->sum('gross_minor');
        }
        $result=$q->orderByDesc('document_date')->orderByDesc('id')->paginate(30)->through(fn($delivery)=>$this->enrich($delivery))->toArray();
        $result['summary']=$summary;
        return $result;
    }
    public function options(Request $r)
    {
        $this->permitRead();
        $d=$r->validate(['search'=>'nullable|string|max:100','supplier_id'=>'nullable|integer|min:1','warehouse_category'=>'nullable|in:optical_frames,sunglasses,ophthalmic_lenses,contact_lenses,contact_lens_solutions,accessories_spare_parts,other_products','location_id'=>'nullable|integer|min:1']);
        $location=isset($d['location_id'])?StockLocation::where('active',true)->findOrFail($d['location_id'])->id:null;
        $canStock=app(TenantContext::class)->membership()->can('stock.read');
        $products=Product::where('status','!=','archived')->when($d['warehouse_category']??null,fn($q,$v)=>$q->where('warehouse_category',$v));
        if ($term=trim($d['search']??'')) {
            $exact=(clone $products)->where(fn($q)=>$q->whereIn('barcode',WarehouseProduct::equivalentGtins($term))->orWhere('internal_barcode',$term)->orWhereRaw('LOWER(sku) = ?',[mb_strtolower($term)])->orWhereRaw('LOWER(internal_code) = ?',[mb_strtolower($term)]));
            $products=$exact->exists()?$exact:$products->where(fn($q)=>$q->where('name','like','%'.$term.'%')->orWhere('sku','like','%'.$term.'%'));
        }
        $products=$products->orderBy('name')->limit(50)->get(['id','name','sku','barcode','internal_code','internal_barcode','brand','cost_minor','vat_rate','price_decimals','currency','price_minor','average_cost_minor','warehouse_category','model','color','warehouse_attributes','sale_price_minor','low_stock_threshold','max_stock_threshold']);
        $shop=app(TenantContext::class)->membership()->shop;
        $catalogueItems=collect();
        if ($term && isset($d['supplier_id'])) {
            Supplier::where('kind','supplier')->where('active',true)->findOrFail($d['supplier_id']);
            $catalogue=app(SupplierCatalogueReceiving::class);
            $catalogueItems=SupplierCatalogueItem::where('supplier_id',$d['supplier_id'])->where('active',true)
                ->where(fn($q)=>$q->whereIn('barcode',WarehouseProduct::equivalentGtins($term))->orWhere('source_key',$term))
                ->orderBy('id')->limit(51)->get()->map(fn($item)=>$catalogue->option($item,$shop));
        }
        // Stock values describe the selected active location, or all locations
        // when no location is supplied. Never expose quantities to an operator
        // with accounting/procurement read alone.
        $productIds=$products->pluck('id')->merge($catalogueItems->pluck('product_id')->filter())->unique()->values();
        $stockProducts=collect(); $balances=collect();
        if ($canStock && $productIds->isNotEmpty()) {
            $stockProducts=Product::whereKey($productIds)->get(['id','low_stock_threshold','max_stock_threshold'])->keyBy('id');
            $balances=StockBalance::whereIn('product_id',$productIds)->when($location,fn($q)=>$q->where('location_id',$location))
                ->selectRaw('product_id, SUM(on_hand) AS quantity')->groupBy('product_id')->pluck('quantity','product_id');
        }
        foreach ($products as $product) {
            $min=$product->low_stock_threshold; $max=$product->max_stock_threshold;
            $product->makeHidden(['low_stock_threshold','max_stock_threshold']);
            if ($canStock) $product->forceFill(['on_hand'=>(int)($balances[$product->id]??0),'stock_minimum'=>$min,'stock_maximum'=>$max]);
        }
        if ($canStock) $catalogueItems=$catalogueItems->map(function($item) use($stockProducts,$balances) {
            $product=$stockProducts->get($item['product_id']);
            if ($item['resolution']==='new') return $item+['on_hand'=>0,'stock_minimum'=>null,'stock_maximum'=>null];
            if (! $product || $item['resolution']!=='existing') return $item;
            return $item+['on_hand'=>(int)($balances[$product->id]??0),'stock_minimum'=>$product->low_stock_threshold,'stock_maximum'=>$product->max_stock_threshold];
        });
        return ['data'=>['company'=>SupplierDocumentIdentity::company($shop),'catalogue_items'=>$catalogueItems,'suppliers'=>Supplier::where('kind','supplier')->where('active',true)->orderBy('name')->get(),'locations'=>StockLocation::where('active',true)->orderByDesc('is_default')->orderBy('name')->get(),'products'=>$products,'purchase_orders'=>PurchaseOrder::with('items.product')->whereIn('status',['ordered','partially_received'])->when($d['supplier_id']??null,fn($q,$v)=>$q->where('supplier_id',$v))->orderByDesc('id')->limit(100)->get()]];
    }
    public function show(int $id)
    {
        $this->permitRead();
        return ['data'=>$this->details(SupplierDelivery::findOrFail($id))];
    }
    public function save(Request $r,SupplierDeliveries $service,?int $id=null)
    {
        $this->permitWrite();
        $posted=$id && SupplierDelivery::findOrFail($id)->status!=='draft';
        $required=$posted?'prohibited':'required';
        $d=$r->validate(['supplier_id'=>$required.'|integer|min:1','number'=>$required.'|string|max:100','document_date'=>$required.'|date_format:Y-m-d','received_on'=>$required.'|date_format:Y-m-d|after_or_equal:document_date|before_or_equal:'.now(app(TenantContext::class)->membership()->shop->timezone)->toDateString(),'location_id'=>$required.'|integer|min:1','purchase_order_id'=>($posted?'prohibited':'nullable').'|integer|min:1','declared_quantity'=>($posted?'prohibited':'nullable').'|integer|min:0|max:100000000','discrepancy_reason'=>'prohibited','notes'=>'nullable|string|max:4000','source_document_id'=>'nullable|integer|min:1','creation_key'=>$id?'prohibited':'required|uuid','version'=>$id?'required|integer|min:1':'prohibited','lines'=>$required.'|array|min:1|max:100','lines.*'=>'array:id,product_id,catalogue_item_id,catalogue_version,retail_price,purchase_order_item_id,quantity,lot_number,expires_on,unit_cost,vat_basis_points,description','lines.*.id'=>'nullable|integer|min:1|distinct','lines.*.product_id'=>'required_without:lines.*.catalogue_item_id|nullable|integer|min:1','lines.*.catalogue_item_id'=>'nullable|integer|min:1','lines.*.catalogue_version'=>'required_with:lines.*.catalogue_item_id|nullable|integer|min:1','lines.*.purchase_order_item_id'=>'nullable|integer|min:1','lines.*.quantity'=>'required|integer|min:1|max:1000000','lines.*.lot_number'=>'nullable|string|max:100','lines.*.expires_on'=>'nullable|date_format:Y-m-d','lines.*.unit_cost'=>'nullable|string|max:24','lines.*.retail_price'=>'nullable|string|max:24','lines.*.vat_basis_points'=>'nullable|integer|min:0|max:10000','lines.*.description'=>'nullable|string|max:500',...SupplierDocumentIdentity::rules()]);
        abort_if($posted && array_key_exists('company_identity',$d),422,'Document identity is locked after confirmation.');
        return response()->json(['data'=>$this->details($service->save($d,$r->user()->id,$id))],$id?200:201);
    }
    public function confirm(Request $r,SupplierDeliveries $service,int $id)
    {
        $this->permitWrite();
        $d=$r->validate(['version'=>'required|integer|min:1','creation_key'=>'required|uuid','discrepancy_reason'=>'nullable|string|min:3|max:2000']);
        return ['data'=>$this->details($service->confirm($id,$d,$r->user()->id))];
    }
    public function correct(Request $r,SupplierDeliveries $service,int $id)
    {
        $this->permitWrite('return');
        $d=$r->validate(['version'=>'required|integer|min:1','creation_key'=>'required|uuid','reason'=>'required|string|min:3|max:2000','items'=>'required|array|min:1|max:100','items.*.id'=>'required|integer|min:1|distinct','items.*.quantity'=>'required|integer|min:1|max:1000000']);
        return ['data'=>$this->details($service->correct($id,$d,$r->user()->id))];
    }
}
