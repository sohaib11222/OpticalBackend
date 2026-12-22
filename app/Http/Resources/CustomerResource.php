<?php

namespace App\Http\Resources;

use App\Models\Customer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CustomerResource extends JsonResource
{
    public function toArray(Request $r): array
    {
        return ['id' => $this->id, ...$this->resource->only(Customer::PROFILE_FIELDS), 'custom_fields' => $this->custom_fields ?: (object) [], 'billing_sync_overrides' => $this->billing_sync_overrides, 'date_of_birth' => $this->date_of_birth?->format('Y-m-d'), 'status' => $this->status, 'version' => $this->version, 'source' => $this->source, 'birth_municipality' => $this->whenLoaded('birthMunicipality', fn () => $this->birthMunicipality?->only(['id', 'istat_code', 'name', 'province_code', 'region_name', 'cadastral_code'])), 'residence_municipality' => $this->whenLoaded('residenceMunicipality', fn () => $this->residenceMunicipality?->only(['id', 'istat_code', 'name', 'province_code', 'region_name', 'cadastral_code'])), 'billing_municipality' => $this->whenLoaded('billingMunicipality', fn () => $this->billingMunicipality?->only(['id', 'istat_code', 'name', 'province_code', 'region_name', 'cadastral_code'])), 'created_at' => $this->created_at?->toISOString(), 'updated_at' => $this->updated_at?->toISOString()];
    }
}
