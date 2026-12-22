<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

class Customer extends Model
{
    use BelongsToShop;

    public const FIELDS = ['first_name', 'last_name', 'date_of_birth', 'phone', 'email', 'street_address', 'city', 'postal_code', 'sex'];
    /**
     * Phase 2 enriches the customer profile without changing the original
     * nine-field import contract (`FIELDS`).
     */
    public const PROFILE_FIELDS = [...self::FIELDS, 'title', 'fiscal_code', 'birth_country_code', 'birth_municipality_id', 'birth_place', 'birth_province_code', 'residence_country_code', 'residence_municipality_id', 'residence_province_code', 'billing_name', 'billing_fiscal_code', 'billing_vat_number', 'billing_pec', 'billing_recipient_code', 'billing_street_address', 'billing_city', 'billing_postal_code', 'billing_country_code', 'billing_municipality_id', 'billing_province_code'];

    /** Fields that can be kept independent of Personal Details. */
    public const BILLING_SYNC_FIELDS = ['billing_street_address', 'billing_city', 'billing_postal_code', 'billing_country_code', 'billing_municipality_id', 'billing_province_code', 'billing_name', 'billing_fiscal_code'];

    protected $fillable = [...self::PROFILE_FIELDS, 'custom_fields'];

    protected $hidden = ['creation_key', 'creation_hash', 'phone_normalized'];

    protected function casts(): array
    {
        return ['date_of_birth' => 'date:Y-m-d', 'version' => 'integer', 'custom_fields' => 'array', 'billing_sync_overrides' => 'array'];
    }

    public function events()
    {
        return $this->hasMany(CustomerEvent::class);
    }

    public function birthMunicipality()
    {
        return $this->belongsTo(TerritoryMunicipality::class, 'birth_municipality_id');
    }

    public function residenceMunicipality()
    {
        return $this->belongsTo(TerritoryMunicipality::class, 'residence_municipality_id');
    }

    public function billingMunicipality()
    {
        return $this->belongsTo(TerritoryMunicipality::class, 'billing_municipality_id');
    }
}
