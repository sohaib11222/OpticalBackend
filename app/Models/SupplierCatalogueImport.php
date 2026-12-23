<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

class SupplierCatalogueImport extends Model {
    use BelongsToShop;
    protected $guarded = ['id','shop_id'];
    protected function casts(): array {
        return ['counts'=>'array','groups'=>'array','brands'=>'array','issues'=>'array','sample'=>'array','profile_version'=>'integer','skip_purchase_prices'=>'boolean','skip_retail_prices'=>'boolean','base_import_id'=>'integer','source_date'=>'date:Y-m-d','committed_at'=>'datetime'];
    }
}
