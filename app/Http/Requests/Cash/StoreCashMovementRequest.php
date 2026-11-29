<?php

namespace App\Http\Requests\Cash;

use App\Services\Cash\CashOperationService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreCashMovementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('cash.manage');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'cash_account_id' => ['required', 'integer',
                Rule::exists('cash_accounts', 'id')->where('branch_id', $this->user()->branch_id)->where('is_active', true)],
            'type' => ['required', Rule::in(array_keys(CashOperationService::MANUAL_TYPES))],
            'amount' => ['required', 'regex:/^\d{1,12}(\.\d{1,2})?$/'],
            'notes' => ['required', 'string', 'min:3', 'max:255'],
        ];
    }
}
