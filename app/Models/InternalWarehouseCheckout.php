<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

class InternalWarehouseCheckout extends Model
{
    use BelongsToShop;

    protected $guarded = ['id', 'shop_id'];
    protected $hidden = ['provider_key', 'seller_subject', 'store_id', 'vista_connection_id'];
}
