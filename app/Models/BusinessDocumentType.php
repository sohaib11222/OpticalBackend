<?php
namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

class BusinessDocumentType extends Model
{
    use BelongsToShop;
    protected $guarded = ['id','shop_id'];
    protected function casts(): array { return ['active'=>'boolean','version'=>'integer','fields'=>'array']; }
    protected static function booted(): void
    {
        static::deleting(fn () => throw new \LogicException('Document templates must be deactivated rather than deleted.'));
    }
}
