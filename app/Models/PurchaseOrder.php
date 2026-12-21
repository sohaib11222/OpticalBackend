<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\HidesRestrictedFinancialFields;
use App\Services\FinancialVisibility;
use Illuminate\Database\Eloquent\Model;

class PurchaseOrder extends Model
{
    use BelongsToShop, HidesRestrictedFinancialFields;

    protected function restrictedFinancialFields(): array
    {
        return [FinancialVisibility::ACCOUNTING => ['invoice_number', 'invoice_due_on', 'invoice_status']];
    }
    protected $guarded = ['id', 'shop_id'];
    protected $hidden = ['creation_key', 'creation_hash'];
    protected function casts(): array { return ['expected_on' => 'date', 'ordered_at' => 'datetime', 'invoice_due_on' => 'date', 'version' => 'integer']; }
    public function supplier() { return $this->belongsTo(Supplier::class); }
    public function location() { return $this->belongsTo(StockLocation::class, 'location_id'); }
    public function items() { return $this->hasMany(PurchaseOrderItem::class); }
}
