<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

class LaboratoryJob extends Model
{
    use BelongsToShop;

    protected $guarded = ['id', 'shop_id'];

    protected function casts(): array
    {
        return [
            'expected_on' => 'date:Y-m-d',
            'started_at' => 'datetime',
            'quality_checked_at' => 'datetime',
            'ready_at' => 'datetime',
            'delivered_at' => 'datetime',
            'order_snapshot' => 'array',
            'version' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $job) {
            $permitted = ['status', 'version', 'laboratory_supplier_id', 'purchase_order_id', 'expected_on', 'started_at', 'quality_checked_at', 'ready_at', 'delivered_at', 'notes', 'updated_at'];
            if (array_diff(array_keys($job->getDirty()), $permitted)) {
                throw new \LogicException('Laboratory job identity and envelope details are immutable.');
            }
        });
        static::deleting(fn () => throw new \LogicException('Laboratory jobs must be retained.'));
    }

    public function order() { return $this->belongsTo(Order::class); }
    public function customer() { return $this->belongsTo(Customer::class); }
    public function prescription() { return $this->belongsTo(OpticalRecord::class, 'prescription_id'); }
    public function laboratory() { return $this->belongsTo(Supplier::class, 'laboratory_supplier_id'); }
    public function purchaseOrder() { return $this->belongsTo(PurchaseOrder::class); }
    public function events() { return $this->hasMany(LaboratoryJobEvent::class); }
}
