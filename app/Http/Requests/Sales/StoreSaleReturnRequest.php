<?php

namespace App\Http\Requests\Sales;

use Illuminate\Foundation\Http\FormRequest;

class StoreSaleReturnRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('sales.return');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'uuid' => ['nullable', 'uuid'],
            'reason' => ['required', 'string', 'min:3', 'max:255'],
            'refund_method' => ['required', 'in:cash,account'],
            'payment_method_id' => ['nullable', 'integer'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.sale_item_id' => ['required', 'integer', 'distinct'],
            'items.*.quantity' => ['required', 'regex:/^\d{1,9}(\.\d{1,3})?$/'],
            'items.*.condition' => ['required', 'in:resellable,damaged'],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'reason' => 'سبب المرتجع',
            'items.*.quantity' => 'الكمية المرتجعة',
            'items.*.condition' => 'حالة البضاعة',
        ];
    }
}
