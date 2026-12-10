<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

class SupplierPriceListItem extends Model
{
    use BelongsToShop;
    protected $guarded = ['id', 'shop_id'];
    protected function casts(): array { return ['cost_minor' => 'integer', 'price_decimals' => 'integer', 'active' => 'boolean', 'valid_from' => 'date', 'valid_until' => 'date']; }
    public function supplier() { return $this->belongsTo(Supplier::class); }
    public function product() { return $this->belongsTo(Product::class); }
}
