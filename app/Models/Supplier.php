<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\HidesRestrictedFinancialFields;
use App\Services\FinancialVisibility;
use Illuminate\Database\Eloquent\Model;

class Supplier extends Model
{
    use BelongsToShop, HidesRestrictedFinancialFields;

    protected function restrictedFinancialFields(): array
    {
        return [FinancialVisibility::ACCOUNTING => ['payment_terms']];
    }

    protected $guarded = ['id', 'shop_id'];

    protected function casts(): array
    {
        return ['active' => 'boolean', 'version' => 'integer'];
    }

    public function products() { return $this->hasMany(Product::class); }
    public function priceListItems() { return $this->hasMany(SupplierPriceListItem::class); }
}
