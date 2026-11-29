<?php

namespace App\Http\Requests\Expenses;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** يُرسل multipart/form-data عند وجود صورة إيصال، أو JSON بدونها. */
class StoreExpenseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('expenses.create');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $branchId = $this->user()->branch_id;

        return [
            'uuid' => ['nullable', 'uuid'],
            'expense_category_id' => ['required', 'integer',
                Rule::exists('expense_categories', 'id')->where('branch_id', $branchId)->where('is_active', true)],
            'amount' => ['required', 'regex:/^\d{1,12}(\.\d{1,2})?$/'],
            'payment_method_id' => ['required', 'integer',
                Rule::exists('payment_methods', 'id')->where('branch_id', $branchId)->where('is_active', true)],
            'expense_date' => ['nullable', 'date', 'before_or_equal:today'],
            'description' => ['nullable', 'string', 'max:255'],
            'receipt_image' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ];
    }
}
