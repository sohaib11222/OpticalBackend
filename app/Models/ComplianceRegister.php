<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

class ComplianceRegister extends Model
{
    use BelongsToShop;

    protected $guarded = ['id', 'shop_id'];
    protected function casts(): array { return ['reviewed_at' => 'datetime', 'version' => 'integer']; }
    public function reviewer() { return $this->belongsTo(User::class, 'reviewed_by'); }
}
