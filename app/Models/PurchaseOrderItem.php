<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\HidesRestrictedFinancialFields;
use App\Services\FinancialVisibility;
use Illuminate\Database\Eloquent\Model;

class PurchaseOrderItem extends Model
{
    use BelongsToShop, HidesRestrictedFinancialFields;

    protected function restrictedFinancialFields(): array
    {
        return [FinancialVisibility::COST => ['unit_cost_minor']];
    }
    protected $guarded = ['id', 'shop_id'];
    protected function casts(): array { return ['ordered_quantity' => 'integer', 'received_quantity' => 'integer', 'returned_quantity' => 'integer', 'unit_cost_minor' => 'integer', 'price_decimals' => 'integer']; }
    public function product() { return $this->belongsTo(Product::class); }
    public function batches() { return $this->hasMany(InventoryBatch::class); }
}
