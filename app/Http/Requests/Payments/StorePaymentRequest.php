<?php

namespace App\Http\Requests\Payments;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StorePaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('payments.receive');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $branchId = $this->user()->branch_id;

        return [
            'uuid' => ['nullable', 'uuid'],
            'customer_id' => ['required', 'integer',
                Rule::exists('customers', 'id')->where('branch_id', $branchId)->where('is_walk_in', false)->whereNull('deleted_at')],
            'payment_method_id' => ['required', 'integer',
                Rule::exists('payment_methods', 'id')->where('branch_id', $branchId)->where('is_active', true)],
            'amount' => ['required', 'regex:/^\d{1,12}(\.\d{1,2})?$/'],
            'allocations' => ['nullable', 'array', 'max:100'],
            'allocations.*.sale_id' => ['required', 'integer', 'distinct'],
            'allocations.*.amount' => ['required', 'regex:/^\d{1,12}(\.\d{1,2})?$/'],
            'paid_at' => ['nullable', 'date', 'before_or_equal:now'],
            'reference' => ['nullable', 'string', 'max:80'],
            'notes' => ['nullable', 'string', 'max:255'],
        ];
    }

    /** @return array<int, string>|null [sale_id => amount] أو null للتوزيع التلقائي */
    public function allocationMap(): ?array
    {
        if (! $this->filled('allocations')) {
            return null;
        }

        return collect($this->validated('allocations'))
            ->mapWithKeys(fn (array $a) => [(int) $a['sale_id'] => (string) $a['amount']])
            ->all();
    }
}
