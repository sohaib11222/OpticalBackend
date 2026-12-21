<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

class LoginRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        foreach (['email', 'username', 'store_code'] as $field) {
            if (is_string($this->input($field))) {
                $value = trim($this->input($field));
                $this->merge([$field => $field === 'store_code' ? strtoupper($value) : strtolower($value)]);
            }
        }
    }

    public function rules(): array
    {
        $operator = ! $this->is('api/v1/admin/*') && ($this->has('username') || $this->has('store_code'));

        return [
            'email' => $operator ? 'prohibited' : 'required|email:rfc|max:254',
            'username' => $operator ? ['required', 'string', 'min:3', 'max:64', 'regex:/\A[a-z0-9][a-z0-9._-]+\z/D'] : 'prohibited',
            'store_code' => $operator ? ['required', 'string', 'regex:/\ASHOP-[1-9][0-9]{0,14}\z/D'] : 'prohibited',
            'password' => 'required|string|max:1024', 'role' => 'prohibited', 'shop_id' => 'prohibited',
        ];
    }
}
