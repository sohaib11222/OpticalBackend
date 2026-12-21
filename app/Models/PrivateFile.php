<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use App\Services\FinancialVisibility;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class PrivateFile extends Model
{
    use BelongsToShop;

    public const SUPPLIER_RECEIPT = 'supplier_receipt';

    public function scopeVisibleDocumentMetadata(Builder $query): Builder
    {
        return FinancialVisibility::can(FinancialVisibility::COST)
            ? $query : $query->where('category', '!=', self::SUPPLIER_RECEIPT);
    }

    public function requireDocumentVisibility(): void
    {
        if ($this->category === self::SUPPLIER_RECEIPT) {
            FinancialVisibility::require(FinancialVisibility::COST);
        }
    }

    protected $guarded = ['id', 'shop_id'];

    public function uploader()
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    protected $hidden = ['storage_key', 'upload_key'];

    protected function casts(): array
    {
        return ['version' => 'integer', 'archived_at' => 'datetime', 'scanned_at' => 'datetime'];
    }
}
