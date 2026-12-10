<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

class OpticalService extends Model
{
    use BelongsToShop;

    protected $guarded = ['id', 'shop_id'];

    protected function casts(): array
    {
        return ['price_minor' => 'integer', 'price_decimals' => 'integer', 'active' => 'boolean', 'version' => 'integer'];
    }
}
