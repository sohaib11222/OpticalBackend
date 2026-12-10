<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

class Payable extends Model
{
    use BelongsToShop;

    protected $guarded = ['id', 'shop_id'];
    protected $hidden = ['creation_key', 'creation_hash'];
    protected function casts(): array { return ['amount_minor' => 'integer', 'price_decimals' => 'integer', 'due_on' => 'date:Y-m-d', 'version' => 'integer']; }
    public function supplier() { return $this->belongsTo(Supplier::class); }
    public function purchaseOrder() { return $this->belongsTo(PurchaseOrder::class); }
    public function entries() { return $this->hasMany(PayablePaymentEntry::class); }
}
