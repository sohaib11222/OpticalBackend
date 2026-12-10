<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

class PurchaseOrderItem extends Model
{
    use BelongsToShop;
    protected $guarded = ['id', 'shop_id'];
    protected function casts(): array { return ['ordered_quantity' => 'integer', 'received_quantity' => 'integer', 'returned_quantity' => 'integer', 'unit_cost_minor' => 'integer', 'price_decimals' => 'integer']; }
    public function product() { return $this->belongsTo(Product::class); }
    public function batches() { return $this->hasMany(InventoryBatch::class); }
}
