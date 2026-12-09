<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

class CustomerPrivacyConsent extends Model
{
    use BelongsToShop;

    protected $guarded = ['id', 'shop_id'];

    public $timestamps = false;

    protected function casts(): array
    {
        return ['granted' => 'boolean', 'recorded_at' => 'datetime', 'version' => 'integer'];
    }
}
