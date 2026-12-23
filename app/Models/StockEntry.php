<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

class StockEntry extends Model
{
    use BelongsToShop;

    protected $guarded = ['id', 'shop_id'];
    protected $hidden = ['number_normalized', 'creation_key', 'creation_hash', 'confirmation_key', 'confirmation_hash'];

    protected function casts(): array
    {
        return ['entry_date' => 'date:Y-m-d', 'confirmed_at' => 'datetime', 'version' => 'integer'];
    }

    public function location() { return $this->belongsTo(StockLocation::class); }
    public function lines() { return $this->hasMany(StockEntryLine::class, 'entry_id')->orderBy('id'); }
}
