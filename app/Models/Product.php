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
        return [FinancialVisibility::COST => ['cost_minor', 'average_cost_minor']];
    }

    protected $guarded = ['id', 'shop_id'];

    protected $hidden = ['creation_key', 'creation_hash', 'variation_key'];

    protected function casts(): array
    {
        return ['price_minor' => 'integer', 'cost_minor' => 'integer', 'average_cost_minor' => 'integer', 'price_decimals' => 'integer', 'version' => 'integer', 'low_stock_threshold' => 'integer', 'warranty_months' => 'integer', 'variation_attributes' => 'array', 'optical_attributes' => 'array', 'tags' => 'array'];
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
