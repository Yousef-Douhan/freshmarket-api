<?php

namespace App\Http\Requests\Suppliers;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreSupplierRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('suppliers.manage');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'uuid' => ['nullable', 'uuid', 'unique:suppliers,uuid'],
            'name' => ['required', 'string', 'max:150'],
            'phone' => ['nullable', 'string', 'max:20', 'regex:/^\+?[0-9]{7,15}$/',
                Rule::unique('suppliers')->where('branch_id', $this->user()->branch_id)],
            'whatsapp' => ['nullable', 'string', 'max:20', 'regex:/^\+?[0-9]{7,15}$/'],
            'contact_person' => ['nullable', 'string', 'max:120'],
            'address' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'opening_balance' => ['nullable', 'decimal:0,2', 'min:0'],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['name' => 'اسم المورد', 'phone' => 'رقم الهاتف', 'opening_balance' => 'الرصيد الافتتاحي'];
    }
}
