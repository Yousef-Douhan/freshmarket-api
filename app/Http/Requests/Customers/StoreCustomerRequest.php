<?php

namespace App\Http\Requests\Customers;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * الكاشير يضيف عميلاً جديداً من شاشة البيع (customers.create)،
 * أما سقف الدين والرصيد الافتتاحي فللمدير فقط (customers.manage).
 */
class StoreCustomerRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        if ($user->can('customers.manage')) {
            return true;
        }

        return $user->can('customers.create')
            && ! $this->filled('credit_limit')
            && ! $this->filled('opening_balance');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'uuid' => ['nullable', 'uuid', 'unique:customers,uuid'],
            'name' => ['required', 'string', 'max:150'],
            'phone' => ['nullable', 'string', 'max:20', 'regex:/^\+?[0-9]{7,15}$/',
                Rule::unique('customers')->where('branch_id', $this->user()->branch_id)],
            'address' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'credit_limit' => ['nullable', 'decimal:0,2', 'min:0'],
            'opening_balance' => ['nullable', 'decimal:0,2', 'min:0'],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'name' => 'اسم العميل',
            'phone' => 'رقم الهاتف',
            'credit_limit' => 'سقف الدين',
            'opening_balance' => 'الرصيد الافتتاحي',
        ];
    }
}
