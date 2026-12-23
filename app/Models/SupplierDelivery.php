<?php
namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\HidesRestrictedFinancialFields;
use App\Services\FinancialVisibility;
use Illuminate\Database\Eloquent\Model;

class SupplierDelivery extends Model
{
    use BelongsToShop, HidesRestrictedFinancialFields;
    protected $guarded = ['id','shop_id'];
    protected $hidden = ['creation_key','creation_hash','number_normalized','confirmation_key'];
    protected function restrictedFinancialFields(): array
    {
        return [FinancialVisibility::COST => ['source_document_id','net_minor','vat_minor','gross_minor'], FinancialVisibility::ACCOUNTING => ['invoice_id','billing_status','advance_available_minor','advance_total_minor','advance_allocated_minor']];
    }
    protected function casts(): array
    {
        return ['document_identity'=>'array','document_date'=>'date:Y-m-d','received_on'=>'date:Y-m-d','confirmed_at'=>'datetime','version'=>'integer','net_minor'=>'integer','vat_minor'=>'integer','gross_minor'=>'integer','price_decimals'=>'integer','quantity_total'=>'integer','returned_quantity_total'=>'integer','declared_quantity'=>'integer'];
    }
    public function supplier() { return $this->belongsTo(Supplier::class); }
    public function location() { return $this->belongsTo(StockLocation::class,'location_id'); }
    public function purchaseOrder() { return $this->belongsTo(PurchaseOrder::class); }
    public function lines() { return $this->hasMany(SupplierDeliveryLine::class,'delivery_id'); }
}
