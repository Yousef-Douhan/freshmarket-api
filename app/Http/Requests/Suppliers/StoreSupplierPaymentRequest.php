<?php

namespace App\Http\Requests\Suppliers;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreSupplierPaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('suppliers.pay');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $branchId = $this->user()->branch_id;

        return [
            'uuid' => ['nullable', 'uuid'],
            'supplier_id' => ['required', 'integer', Rule::exists('suppliers', 'id')->where('branch_id', $branchId)->whereNull('deleted_at')],
            'payment_method_id' => ['required', 'integer', Rule::exists('payment_methods', 'id')->where('branch_id', $branchId)->where('is_active', true)],
            'amount' => ['required', 'regex:/^\d{1,12}(\.\d{1,2})?$/'],
            'allocations' => ['nullable', 'array', 'max:100'],
            'allocations.*.purchase_id' => ['required', 'integer', 'distinct'],
            'allocations.*.amount' => ['required', 'regex:/^\d{1,12}(\.\d{1,2})?$/'],
            'paid_at' => ['nullable', 'date', 'before_or_equal:now'],
            'reference' => ['nullable', 'string', 'max:80'],
            'notes' => ['nullable', 'string', 'max:255'],
        ];
    }

    /** @return array<int, string>|null */
    public function allocationMap(): ?array
    {
        if (! $this->filled('allocations')) {
            return null;
        }

        return collect($this->validated('allocations'))
            ->mapWithKeys(fn (array $a) => [(int) $a['purchase_id'] => (string) $a['amount']])
            ->all();
    }
}
