<?php
namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

class BusinessDocument extends Model
{
    use BelongsToShop;
    protected $guarded = ['id','shop_id'];
    protected $hidden = ['number_key','template_snapshot','source_snapshot','document_details'];
    protected function casts(): array
    {
        return ['document_on'=>'date:Y-m-d','version'=>'integer','amount_minor'=>'integer','price_decimals'=>'integer','template_snapshot'=>'array','source_snapshot'=>'array','template_values'=>'array','document_details'=>'array'];
    }
    protected static function booted(): void
    {
        static::deleting(fn () => throw new \LogicException('Business document records must be retained.'));
    }
}

