<?php

namespace App\Http\Requests;

use App\Models\Customer;
use App\Services\CustomerIdentity;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CustomerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('create', Customer::class);
    }

    protected function prepareForValidation(): void
    {
        // Browser forms represent cleared optional controls as an empty string.
        // Normalise them before Laravel applies integer/foreign-key rules so a
        // customer may be saved before a municipality has been selected.
        foreach ([
            'date_of_birth', 'phone', 'email', 'street_address', 'city', 'postal_code', 'sex', 'title',
            'fiscal_code', 'birth_country_code', 'birth_municipality_id', 'birth_place', 'birth_province_code',
            'residence_country_code', 'residence_municipality_id', 'residence_province_code',
            'billing_name', 'billing_fiscal_code', 'billing_vat_number', 'billing_pec', 'billing_recipient_code',
            'billing_street_address', 'billing_city', 'billing_postal_code', 'billing_country_code',
            'billing_municipality_id', 'billing_province_code',
        ] as $field) {
            if (is_string($this->input($field)) && trim($this->input($field)) === '') {
                $this->merge([$field => null]);
            }
        }
        if (is_string($this->email)) {
            $this->merge(['email' => strtolower(trim($this->email))]);
        }
        foreach (['fiscal_code', 'billing_fiscal_code'] as $field) {
            if (is_string($this->input($field))) {
                $this->merge([$field => strtoupper(trim($this->input($field)))]);
            }
        }
        foreach (['birth_country_code', 'residence_country_code', 'billing_country_code'] as $field) {
            if (is_string($this->input($field))) {
                $this->merge([$field => strtoupper(trim($this->input($field)))]);
            }
        }
    }

    public function rules(): array
    {
        return self::fieldRules() + self::profileRules() + [
            'billing_sync_overrides' => ['sometimes', 'array', 'list', 'max:8'],
            'billing_sync_overrides.*' => ['required', 'string', 'distinct:strict', Rule::in(Customer::BILLING_SYNC_FIELDS)],
            'creation_key' => ($this->isMethod('post') && ! $this->is('*/duplicate-check') ? 'required' : 'sometimes').'|uuid', 'version' => $this->isMethod('patch') ? 'required|integer|min:1' : 'prohibited',
            'preserve_fiscal_code' => 'sometimes|boolean',
            'confirm_distinct' => 'sometimes|boolean', 'custom_fields' => 'sometimes|array|max:20', 'custom_fields.*' => 'nullable|string|max:4096', 'replace_custom_fields' => 'sometimes|boolean', 'shop_id' => 'prohibited', 'status' => 'prohibited', 'source' => 'prohibited'];
    }

    public static function fieldRules(): array
    {
        return ['first_name' => 'required|string|max:100', 'last_name' => 'required|string|max:100', 'date_of_birth' => 'nullable|date_format:Y-m-d|before_or_equal:today',
            'phone' => ['nullable', 'string', 'max:40', 'regex:/^\+?[0-9 ()\-.]{7,40}$/'], 'email' => 'nullable|email:rfc|max:254', 'street_address' => 'nullable|string|max:255', 'city' => 'nullable|string|max:100', 'postal_code' => 'nullable|string|max:32', 'sex' => 'nullable|string|max:40'];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            foreach (['fiscal_code', 'billing_fiscal_code'] as $field) {
                $value = $this->input($field);
                if ($value && (! is_string($value) || ! app(CustomerIdentity::class)->isValid($value))) {
                    $validator->errors()->add($field, 'Enter a valid Italian Codice Fiscale.');
                }
            }
        });
    }

    public static function profileRules(): array
    {
        return [
            'title' => 'nullable|string|max:30',
            'fiscal_code' => 'nullable|string|size:16',
            'birth_country_code' => ['nullable', 'string', 'size:2', Rule::exists('territory_countries', 'code')],
            'birth_municipality_id' => ['nullable', 'integer', Rule::exists('territory_municipalities', 'id')],
            'birth_place' => 'nullable|string|max:150',
            'birth_province_code' => 'nullable|string|max:3',
            'residence_country_code' => ['nullable', 'string', 'size:2', Rule::exists('territory_countries', 'code')],
            'residence_municipality_id' => ['nullable', 'integer', Rule::exists('territory_municipalities', 'id')],
            'residence_province_code' => 'nullable|string|max:3',
            'billing_name' => 'nullable|string|max:200',
            'billing_fiscal_code' => 'nullable|string|size:16',
            'billing_vat_number' => 'nullable|string|max:32',
            'billing_pec' => 'nullable|email:rfc|max:254',
            'billing_recipient_code' => 'nullable|string|max:7',
            'billing_street_address' => 'nullable|string|max:255',
            'billing_city' => 'nullable|string|max:100',
            'billing_postal_code' => 'nullable|string|max:32',
            'billing_country_code' => ['nullable', 'string', 'size:2', Rule::exists('territory_countries', 'code')],
            'billing_municipality_id' => ['nullable', 'integer', Rule::exists('territory_municipalities', 'id')],
            'billing_province_code' => 'nullable|string|max:3',
        ];
    }
}
