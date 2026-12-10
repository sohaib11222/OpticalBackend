<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

class PurchaseOrder extends Model
{
    use BelongsToShop;
    protected $guarded = ['id', 'shop_id'];
    protected $hidden = ['creation_key', 'creation_hash'];
    protected function casts(): array { return ['expected_on' => 'date', 'ordered_at' => 'datetime', 'invoice_due_on' => 'date', 'version' => 'integer']; }
    public function supplier() { return $this->belongsTo(Supplier::class); }
    public function location() { return $this->belongsTo(StockLocation::class, 'location_id'); }
    public function items() { return $this->hasMany(PurchaseOrderItem::class); }
}
