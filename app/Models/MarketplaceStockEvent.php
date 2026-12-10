<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

class MarketplaceStockEvent extends Model
{
    use BelongsToShop;

    public $timestamps = false;
    protected $guarded = ['id', 'shop_id'];
    protected function casts(): array { return ['payload' => 'array', 'processed_at' => 'datetime', 'created_at' => 'datetime']; }
}
