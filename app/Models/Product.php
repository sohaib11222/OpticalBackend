<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\HidesRestrictedFinancialFields;
use App\Services\FinancialVisibility;
use Illuminate\Database\Eloquent\Model;

class Product extends Model
{
    use BelongsToShop, HidesRestrictedFinancialFields;

    protected function restrictedFinancialFields(): array
    {
        return [
            FinancialVisibility::COST => ['cost_minor', 'average_cost_minor', 'minimum_selling_price_minor', 'supplier_list_price_minor', 'markup_percent', 'profit_margin_percent'],
            FinancialVisibility::MARGIN => ['markup_percent', 'profit_margin_percent'],
        ];
    }

    protected $guarded = ['id', 'shop_id'];

    protected $hidden = ['creation_key', 'creation_hash', 'variation_key'];

    protected function casts(): array
    {
        return ['price_minor' => 'integer', 'cost_minor' => 'integer', 'average_cost_minor' => 'integer', 'price_decimals' => 'integer', 'version' => 'integer', 'low_stock_threshold' => 'integer', 'warranty_months' => 'integer', 'variation_attributes' => 'array', 'optical_attributes' => 'array', 'tags' => 'array',
            'warehouse_attributes' => 'array', 'max_stock_threshold' => 'integer',
            'minimum_selling_price_minor' => 'integer', 'sale_price_minor' => 'integer',
            'vat_rate' => 'decimal:2', 'front_image_id' => 'integer', 'side_image_id' => 'integer',
            'supplier_list_price_minor' => 'integer'];
    }

    protected $appends = ['markup_percent', 'profit_margin_percent'];

    public function getMarkupPercentAttribute(): ?float
    {
        $cost = $this->average_cost_minor ?: $this->cost_minor;

        return $cost > 0 ? round(100 * ($this->price_minor - $cost) / $cost, 2) : null;
    }

    public function getProfitMarginPercentAttribute(): ?float
    {
        $cost = $this->average_cost_minor ?: $this->cost_minor;

        return $this->price_minor > 0 && $cost > 0 ? round(100 * ($this->price_minor - $cost) / $this->price_minor, 2) : null;
    }

    public function parentProduct()
    {
        return $this->belongsTo(self::class, 'parent_product_id');
    }

    public function variations()
    {
        return $this->hasMany(self::class, 'parent_product_id');
    }

    public function category()
    {
        return $this->belongsTo(ProductCategory::class);
    }

    public function balance()
    {
        return $this->hasOne(StockBalance::class);
    }

    public function balances()
    {
        return $this->hasMany(StockBalance::class);
    }

    public function supplier()
    {
        return $this->belongsTo(Supplier::class);
    }

    public function priceListItems()
    {
        return $this->hasMany(SupplierPriceListItem::class);
    }

    public function batches()
    {
        return $this->hasMany(InventoryBatch::class);
    }

    public function images()
    {
        return $this->hasMany(ProductImage::class);
    }

    public function primaryImage()
    {
        return $this->belongsTo(ProductImage::class, 'primary_image_id');
    }
}
