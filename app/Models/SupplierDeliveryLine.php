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
    protected function restrictedFinancialFields(): array { return [FinancialVisibility::COST => ['unit_cost_minor','vat_basis_points','verified_retail_price_minor']]; }
    protected function casts(): array { return ['catalogue_item_id'=>'integer','catalogue_version'=>'integer','catalogue_snapshot'=>'array','verified_retail_price_minor'=>'integer','product_id'=>'integer','expires_on'=>'date:Y-m-d','quantity'=>'integer','returned_quantity'=>'integer','unit_cost_minor'=>'integer','vat_basis_points'=>'integer','price_decimals'=>'integer']; }
    public function product() { return $this->belongsTo(Product::class); }
}
