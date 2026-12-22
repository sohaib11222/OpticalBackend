<?php
namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\HidesRestrictedFinancialFields;
use App\Services\FinancialVisibility;
use Illuminate\Database\Eloquent\Model;

class SupplierDeliveryLine extends Model
{
    use BelongsToShop, HidesRestrictedFinancialFields;
    protected $guarded = ['id','shop_id'];
    protected function restrictedFinancialFields(): array { return [FinancialVisibility::COST => ['unit_cost_minor','vat_basis_points']]; }
    protected function casts(): array { return ['expires_on'=>'date:Y-m-d','quantity'=>'integer','returned_quantity'=>'integer','unit_cost_minor'=>'integer','vat_basis_points'=>'integer','price_decimals'=>'integer']; }
    public function product() { return $this->belongsTo(Product::class); }
}
