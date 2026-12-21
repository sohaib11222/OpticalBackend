<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\HidesRestrictedFinancialFields;
use App\Services\FinancialVisibility;
use Illuminate\Database\Eloquent\Model;

class OrderItem extends Model
{
    use BelongsToShop, HidesRestrictedFinancialFields;

    protected function restrictedFinancialFields(): array
    {
        return [FinancialVisibility::COST => ['unit_cost_minor']];
    }

    public $timestamps = false;

    protected $guarded = ['id', 'shop_id'];

    protected function casts(): array
    {
        return ['quantity' => 'integer', 'unit_price_minor' => 'integer', 'unit_cost_minor' => 'integer', 'total_minor' => 'integer'];
    }

    protected static function booted(): void
    {
        $check = function ($item) {
            if (Order::findOrFail($item->order_id)->status !== 'draft') {
                throw new \LogicException('Confirmed order items cannot change.');
            }
        };
        static::saving($check);
        static::deleting($check);
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function isStockedProduct(): bool
    {
        return $this->line_type === 'product' && $this->product_id !== null;
    }
}
