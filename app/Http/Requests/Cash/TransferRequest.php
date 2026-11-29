<?php

namespace App\Http\Requests\Cash;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class TransferRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('cash.manage');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $account = Rule::exists('cash_accounts', 'id')->where('branch_id', $this->user()->branch_id)->where('is_active', true);

        return [
            'from_account_id' => ['required', 'integer', $account],
            'to_account_id' => ['required', 'integer', 'different:from_account_id', $account],
            'amount' => ['required', 'regex:/^\d{1,12}(\.\d{1,2})?$/'],
            'notes' => ['nullable', 'string', 'max:200'],
        ];
    }
}
