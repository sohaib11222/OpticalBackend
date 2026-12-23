<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\HidesRestrictedFinancialFields;
use App\Services\FinancialVisibility;
use Illuminate\Database\Eloquent\Model;

class SupplierCatalogueItem extends Model {
    use BelongsToShop, HidesRestrictedFinancialFields;
    protected $guarded = ['id','shop_id'];
    protected $hidden = ['content_hash','last_import_id'];
    protected function restrictedFinancialFields(): array {
        return [FinancialVisibility::COST => ['raw_fields','cost_minor','retail_price_minor','price_a_raw','price_b_raw','currency','price_decimals','vat_basis_points']];
    }
    protected function casts(): array {
        return ['warehouse_attributes'=>'array','raw_fields'=>'array','active'=>'boolean','version'=>'integer','cost_minor'=>'integer','retail_price_minor'=>'integer',
            'price_decimals'=>'integer','vat_basis_points'=>'integer','source_date'=>'date:Y-m-d','product_id'=>'integer','category_id'=>'integer','supplier_id'=>'integer'];
    }
    public function supplier(){return $this->belongsTo(Supplier::class);}
    public function product(){return $this->belongsTo(Product::class);}
}
