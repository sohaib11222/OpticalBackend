<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

class SupplierCatalogueProfile extends Model {
    use BelongsToShop;
    protected $guarded = ['id','shop_id'];
    protected function casts(): array { return ['groups'=>'array','brands'=>'array','prices'=>'array','version'=>'integer']; }
}
