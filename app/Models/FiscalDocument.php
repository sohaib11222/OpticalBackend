<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

class FiscalDocument extends Model
{
    use BelongsToShop;

    protected $guarded = ['id', 'shop_id'];
    protected $hidden = ['creation_key', 'creation_hash'];
    protected function casts(): array { return ['amount_minor' => 'integer', 'price_decimals' => 'integer', 'payload' => 'array', 'provider_response' => 'array', 'finalized_at' => 'datetime', 'submitted_at' => 'datetime', 'version' => 'integer']; }
    public function customer() { return $this->belongsTo(Customer::class); }
    public function order() { return $this->belongsTo(Order::class); }
}
