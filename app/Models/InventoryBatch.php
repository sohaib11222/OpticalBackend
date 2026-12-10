<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

class InventoryBatch extends Model
{
    use BelongsToShop;
    protected $guarded = ['id', 'shop_id'];
    protected function casts(): array { return ['expires_on' => 'date', 'received_quantity' => 'integer', 'quantity_on_hand' => 'integer', 'version' => 'integer']; }
    public function product() { return $this->belongsTo(Product::class); }
    public function location() { return $this->belongsTo(StockLocation::class, 'location_id'); }
}
