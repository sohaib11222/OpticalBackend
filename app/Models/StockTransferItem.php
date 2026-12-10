<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

class StockTransferItem extends Model
{
    use BelongsToShop;
    protected $guarded = ['id', 'shop_id'];
    protected function casts(): array { return ['quantity' => 'integer']; }
    public function product() { return $this->belongsTo(Product::class); }
}
