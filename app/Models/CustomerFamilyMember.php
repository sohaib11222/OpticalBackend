<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

class CustomerFamilyMember extends Model
{
    use BelongsToShop;

    protected $guarded = ['id', 'shop_id'];

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function relatedCustomer()
    {
        return $this->belongsTo(Customer::class, 'related_customer_id');
    }
}
