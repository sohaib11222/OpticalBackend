<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

class LaboratoryJobEvent extends Model
{
    use BelongsToShop;

    public $timestamps = false;
    protected $guarded = ['id', 'shop_id'];
    protected $hidden = ['request_key', 'request_hash'];

    protected function casts(): array
    {
        return ['version' => 'integer', 'created_at' => 'datetime'];
    }

    public function actor() { return $this->belongsTo(User::class, 'actor_id'); }
}
