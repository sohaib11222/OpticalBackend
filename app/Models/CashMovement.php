<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

class CashMovement extends Model
{
    use BelongsToShop;

    public $timestamps = false;
    protected $guarded = ['id', 'shop_id'];
    protected $hidden = ['creation_key', 'creation_hash'];
    protected function casts(): array { return ['amount_minor' => 'integer', 'price_decimals' => 'integer', 'occurred_on' => 'date:Y-m-d', 'created_at' => 'datetime']; }
    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('Cash movements are immutable. Record a correcting movement instead.'));
        static::deleting(fn () => throw new \LogicException('Cash movements must be retained.'));
    }
    public function actor() { return $this->belongsTo(User::class, 'actor_id'); }
}
