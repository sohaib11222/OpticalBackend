<?php

namespace App\Services\Commerce;

use App\Models\{Product, ProductCategory, Shop, Supplier, SupplierCatalogueItem, SupplierPriceListItem};
use App\Services\FinancialVisibility;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/** Supplier catalogue lookup never creates a local product or stock. Materialization is
 * called only by the confirmed physical receipt inside the shop-locked transaction. */
class SupplierCatalogueReceiving
{
    private function matchingProducts(SupplierCatalogueItem $item): Builder
    {
        $codes = WarehouseProduct::equivalentGtins($item->barcode);
        return Product::where(fn ($q) => $q->whereIn('barcode', $codes)->orWhereIn('internal_barcode', $codes));
    }

    public function resolve(SupplierCatalogueItem $item): array
    {
        $codes = WarehouseProduct::equivalentGtins($item->barcode);
        if (! WarehouseProduct::validGtin($item->barcode) || SupplierCatalogueItem::where('supplier_id', $item->supplier_id)->where('active', true)->whereIn('barcode', $codes)->whereKeyNot($item->id)->exists()) {
            return [null, 'conflict', 'This supplier barcode has conflicting catalogue records. Review the supplier catalogue.'];
        }
        $products = $this->matchingProducts($item)->limit(2)->get();
        if ($products->count() > 1) return [null, 'conflict', 'This barcode identifies multiple local products. Review the existing products.'];
        $product = $products->first();
        if ($item->product_id && $product?->id !== $item->product_id) return [null, 'conflict', 'The linked product no longer matches this barcode. Review the catalogue link.'];
        if ($product && (! in_array($product->barcode, $codes, true) || $product->status === 'archived')) return [null, 'conflict', 'The matching local product is archived or has a conflicting internal barcode.'];
        if ($product) return [$product, 'existing', null];
        if (! $item->category_id || ! ProductCategory::where('status', 'active')->whereKey($item->category_id)->exists()
            || ! $item->warehouse_category || ! array_key_exists($item->warehouse_category, WarehouseProduct::FIELDS)
            || (trim($item->brand ?? '') === '' && trim($item->brand_code ?? '') === '') || trim($item->model ?? '') === '' || trim($item->color ?? '') === '' || trim($item->name ?? '') === '') {
            return [null, 'conflict', 'Configure the catalogue category and confirm source brand code, model and colour before receiving this new product.'];
        }
        return [null, 'new', null];
    }

    public function compatibleMoney(SupplierCatalogueItem $item, Shop $shop): bool
    {
        return $item->currency === $shop->currency && $item->price_decimals === Money::precision($shop->currency);
    }

    public function mappedRetail(SupplierCatalogueItem $item, Shop $shop): ?int
    {
        return $this->compatibleMoney($item,$shop) && $item->retail_price_minor > 0 ? $item->retail_price_minor : null;
    }

    public function snapshot(SupplierCatalogueItem $item): array
    {
        return $item->only(['name','brand','brand_code','model','color','barcode','source_key','warehouse_category','warehouse_attributes']);
    }

    public function option(SupplierCatalogueItem $item, Shop $shop): array
    {
        [$product, $resolution, $reason] = $this->resolve($item);
        $money = $this->compatibleMoney($item, $shop);
        return array_merge($this->snapshot($item), [
            'id'=>$item->id, 'version'=>$item->version, 'product_id'=>$product?->id,
            'category_id'=>$item->category_id, 'currency'=>$item->currency, 'price_decimals'=>$item->price_decimals,
            'requires_cost'=>!$money || $item->cost_minor === null,
            'requires_vat'=>$item->vat_basis_points === null,
            'requires_retail'=>$resolution==='new' && $this->mappedRetail($item,$shop)===null,
            'resolution'=>$resolution, 'blocking_reason'=>$reason,
        ], FinancialVisibility::can(FinancialVisibility::COST) ? [
            'cost_minor'=>$money ? $item->cost_minor : null,
            'retail_price_minor'=>$money ? $item->retail_price_minor : null,
            'vat_basis_points'=>$item->vat_basis_points,
        ] : []);
    }

    public function selected(int $id, int $version, int $supplier): SupplierCatalogueItem
    {
        Supplier::where('kind','supplier')->where('active',true)->findOrFail($supplier);
        $item = SupplierCatalogueItem::where('supplier_id', $supplier)->where('active', true)->lockForUpdate()->findOrFail($id);
        abort_unless($item->version === $version, 409, 'The supplier catalogue changed. Scan the item again and review this delivery.');
        return $item;
    }

    public function materialize(SupplierCatalogueItem $item, Shop $shop, int $cost, int $vat, int $actor, ?int $verifiedRetail=null): array
    {
        [$product, $resolution, $reason] = $this->resolve($item);
        abort_if($resolution === 'conflict', 422, $reason ?? 'The supplier catalogue item conflicts with a local product.');
        $created = false;
        if (!$product) {
            $retail = $this->mappedRetail($item,$shop) ?? $verifiedRetail;
            abort_if($retail === null || $retail <= 0 || $retail > Money::MAX_AMOUNT,422,'Verify the retail selling price for this catalogue product before its first receipt.');
            [$product, $created] = app(Catalog::class)->save([
                'name'=>$item->name, 'brand'=>trim($item->brand??'')!==''?$item->brand:'Brand code '.$item->brand_code, 'model'=>$item->model, 'color'=>$item->color,
                'barcode'=>$item->barcode, 'description'=>$item->name,
                'category_id'=>$item->category_id, 'warehouse_category'=>$item->warehouse_category,
                'warehouse_attributes'=>$item->warehouse_attributes,
                'supplier_id'=>$item->supplier_id, 'price'=>Money::decimal($retail, Money::precision($shop->currency)),
                'cost'=>Money::decimal($cost,Money::precision($shop->currency)), 'vat_rate'=>Money::decimal($vat,2),
                'low_stock_threshold'=>0, 'initial_quantity'=>0, 'creation_key'=>(string)Str::uuid(),
            ], $actor);
        }
        abort_unless($product->currency === $shop->currency && $product->price_decimals === Money::precision($shop->currency),422,'Product currency must match the shop currency.');
        if (!$item->product_id) { $item->product_id = $product->id; $item->save(); }

        // Keep the existing supplier price-list relation available to procurement/lens
        // search, but never use an actual DDT override as a supplier list price.
        if ($this->compatibleMoney($item,$shop) && $item->cost_minor !== null) {
            $listing = SupplierPriceListItem::where('supplier_id',$item->supplier_id)->where('product_id',$product->id)->first();
            if (!$listing) {
                SupplierPriceListItem::create(['supplier_id'=>$item->supplier_id,'product_id'=>$product->id,'supplier_sku'=>$item->source_key,'supplier_catalogue_item_id'=>$item->id,
                    'cost_minor'=>$item->cost_minor,'currency'=>$item->currency,'price_decimals'=>$item->price_decimals,'active'=>true]);
            }
        }
        return [$product,$created];
    }
}
