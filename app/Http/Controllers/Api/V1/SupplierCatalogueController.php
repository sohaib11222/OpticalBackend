<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\{Supplier, SupplierCatalogueImport, SupplierCatalogueItem};
use App\Services\FinancialVisibility;
use App\Services\Commerce\WarehouseProduct;
use App\Services\Files\FileScanner;
use App\Services\Imports\{ArticoliReader, SupplierCatalogue};
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class SupplierCatalogueController extends Controller {
    private function read(int $supplier, bool $financial=false): Supplier {
        abort_unless(app(TenantContext::class)->membership()->can('suppliers.read'),403);
        if($financial) FinancialVisibility::require(FinancialVisibility::COST);
        return Supplier::where('kind','supplier')->findOrFail($supplier);
    }
    private function write(int $supplier, array $actions): void {
        $s=$this->read($supplier,true); $m=app(TenantContext::class)->membership();
        abort_unless($s->active,409,'Reactivate the supplier before importing.');
        abort_unless($m->can('suppliers.write'),403);
        foreach($actions as $action) {
            $permission='suppliers.'.$action;
            abort_unless($m->can($permission)||(!str_starts_with($m->role->name??'','operator_')&&!array_key_exists($permission,$m->permission_overrides??[])),403);
        }
    }
    public function index(Request $r,int $supplier) {
        $this->read($supplier);
        $d=$r->validate(['search'=>'nullable|string|max:150','group'=>'nullable|string|max:16','link_status'=>'nullable|in:linked,catalogue_only','page'=>'nullable|integer|min:1',
            'warehouse_categories'=>'nullable|array|max:7','warehouse_categories.*'=>['required','distinct',Rule::in(array_keys(WarehouseProduct::FIELDS))]]);
        $base=SupplierCatalogueItem::where('supplier_id',$supplier)->where('active',true);
        $groups=(clone $base)->selectRaw('source_group, COUNT(*) AS item_count')->groupBy('source_group')->pluck('item_count','source_group')->all();
        $total=(clone $base)->count(); $linked=(clone $base)->whereNotNull('product_id')->count();
        $q=(clone $base)->when($d['group']??null,fn($q,$v)=>$q->where('source_group',$v));
        if (!empty($d['warehouse_categories'])) {
            // Include unmapped records with a known source group for browsing only; no category is silently assigned.
            $suggested=array_keys(array_filter(SupplierCatalogue::GROUPS,fn($category)=>in_array($category,$d['warehouse_categories'],true)));
            $q->where(fn($query)=>$query->whereIn('warehouse_category',$d['warehouse_categories'])->orWhere(fn($unmapped)=>$unmapped->whereNull('warehouse_category')->whereIn('source_group',$suggested)));
        }
        if(($d['link_status']??null)==='linked') $q->whereNotNull('product_id');
        if(($d['link_status']??null)==='catalogue_only') $q->whereNull('product_id');
        if($term=trim($d['search']??'')){
            $like='%'.str_replace(['!','%','_'],['!!','!%','!_'],mb_strtolower($term)).'%';
            $equivalent=WarehouseProduct::equivalentGtins($term);
            $q->where(fn($p)=>$p->whereIn('barcode',$equivalent)->orWhereRaw("LOWER(barcode) LIKE ? ESCAPE '!'",[$like])
                ->orWhereRaw("LOWER(source_key) LIKE ? ESCAPE '!'",[$like])->orWhereRaw("LOWER(model) LIKE ? ESCAPE '!'",[$like])
                ->orWhereRaw("LOWER(name) LIKE ? ESCAPE '!'",[$like])->orWhereRaw("LOWER(brand_code) LIKE ? ESCAPE '!'",[$like])
                ->orWhereRaw("LOWER(brand) LIKE ? ESCAPE '!'",[$like]));
        }
        $result=$q->orderBy('id')->paginate(100)->toArray();
        $result['summary']=['total'=>$total,'linked'=>$linked,'catalogue_only'=>$total-$linked,'groups'=>(object)$groups];
        return $result;
    }
    public function item(int $supplier,int $id) {
        $this->read($supplier);
        return ['data'=>SupplierCatalogueItem::where('supplier_id',$supplier)->findOrFail($id)];
    }
    public function profile(int $supplier,SupplierCatalogue $service) {
        $this->read($supplier,true);
        $brands=SupplierCatalogueItem::where('supplier_id',$supplier)->where('brand_code','!=','')->selectRaw('brand_code, COUNT(*) AS item_count')->groupBy('brand_code')->pluck('item_count','brand_code')->all();
        $observed=SupplierCatalogueImport::where('supplier_id',$supplier)->whereIn('status',['preview','committed'])->orderByDesc('id')->first()?->brands??[];
        return ['data'=>$service->profile($supplier),'suggested_groups'=>SupplierCatalogue::GROUPS,'suggested_brands'=>(object)array_replace($brands,$observed)];
    }
    public function saveProfile(Request $r,int $supplier,SupplierCatalogue $service) {
        $d=$r->validate(['version'=>'required|integer|min:0','groups'=>'present|array|max:100','groups.*'=>'array:warehouse_category,category_id',
            'groups.*.warehouse_category'=>['nullable',Rule::in(array_keys(WarehouseProduct::FIELDS))],'groups.*.category_id'=>'nullable|integer|min:1',
            'brands'=>'present|array|max:300','brands.*'=>'required|string|max:100','prices'=>'nullable|array:currency,scale,cost_field,retail_field,cost_vat_basis,retail_vat_basis,vat_basis_points,evidence',
            'prices.currency'=>'nullable|string|size:3','prices.scale'=>'nullable|integer|between:0,4','prices.cost_field'=>'nullable|in:A,B','prices.retail_field'=>'nullable|in:A,B',
            'prices.cost_vat_basis'=>'nullable|in:net,gross','prices.retail_vat_basis'=>'nullable|in:net,gross','prices.vat_basis_points'=>'nullable|integer|between:0,10000','prices.evidence'=>'nullable|string|max:1000']);
        $this->write($supplier,[$d['version']===0?'create':'edit']);
        return ['data'=>$service->saveProfile($supplier,$d,$r->user()->id),'suggested_groups'=>SupplierCatalogue::GROUPS];
    }
    public function history(Request $r,int $supplier) {
        $this->read($supplier,true);
        $d=$r->validate(['status'=>'nullable|in:preview,committed,failed','page'=>'nullable|integer|min:1']);
        return SupplierCatalogueImport::where('supplier_id',$supplier)->when($d['status']??null,fn($q,$v)=>$q->where('status',$v))->orderByDesc('id')->paginate(20,['id','supplier_id','filename','hash','source_hash','source_date','profile_version','skip_purchase_prices','skip_retail_prices','status','counts','created_at','updated_at','committed_at','created_by','committed_by']);
    }
    public function import(int $supplier,int $id) {
        $this->read($supplier,true);
        return ['data'=>SupplierCatalogueImport::where('supplier_id',$supplier)->findOrFail($id)];
    }
    public function preview(Request $r,int $supplier,FileScanner $scanner,ArticoliReader $reader,SupplierCatalogue $service) {
        $this->write($supplier,['create','edit']);
        $validated=$r->validate(['file'=>'required|file|max:10240','skip_purchase_prices'=>'sometimes|boolean','skip_retail_prices'=>'sometimes|boolean']);
        $file=$validated['file'];
        abort_unless(strtolower($file->getClientOriginalExtension())==='zip',422,'Upload the original ZIP file.');
        $path=$file->getRealPath(); $handle=fopen($path,'rb');
        abort_unless($handle!==false,422,'Could not read file.');
        try { abort_unless($scanner->scan($handle),422,'The file could not be cleared for import.'); }
        finally { fclose($handle); }
        $filename=mb_substr(preg_replace('/[^\pL\pN._ -]/u','_',basename($file->getClientOriginalName()))??'Articoli.zip',0,255);
        return response()->json(['data'=>$service->preview($supplier,$path,$filename,$r->user()->id,$reader,(bool)($validated['skip_purchase_prices']??false),(bool)($validated['skip_retail_prices']??false))],200);
    }
    public function commit(Request $r,int $supplier,int $id,SupplierCatalogue $service) {
        $this->write($supplier,['create','edit']);
        return ['data'=>$service->commit($supplier,$id,$r->user()->id)];
    }
}
