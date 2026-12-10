<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

class StockTransfer extends Model
{
    use BelongsToShop;
    protected $guarded = ['id', 'shop_id'];
    protected $hidden = ['creation_key', 'creation_hash'];
    protected function casts(): array { return ['dispatched_at' => 'datetime', 'received_at' => 'datetime', 'version' => 'integer']; }
    public function fromLocation() { return $this->belongsTo(StockLocation::class, 'from_location_id'); }
    public function toLocation() { return $this->belongsTo(StockLocation::class, 'to_location_id'); }
    public function items() { return $this->hasMany(StockTransferItem::class); }
}
