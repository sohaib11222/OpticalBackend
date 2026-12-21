<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\HidesRestrictedFinancialFields;
use App\Services\FinancialVisibility;
use Illuminate\Database\Eloquent\Model;

class SupplierPriceListItem extends Model
{
    use BelongsToShop, HidesRestrictedFinancialFields;

    protected function restrictedFinancialFields(): array
    {
        return [FinancialVisibility::COST => ['cost_minor']];
    }
    protected $guarded = ['id', 'shop_id'];
    protected function casts(): array { return ['cost_minor' => 'integer', 'price_decimals' => 'integer', 'active' => 'boolean', 'valid_from' => 'date', 'valid_until' => 'date']; }
    public function supplier() { return $this->belongsTo(Supplier::class); }
    public function product() { return $this->belongsTo(Product::class); }
}
