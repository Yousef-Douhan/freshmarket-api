<?php

namespace App\Http\Requests\Cash;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class OpenShiftRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('cash.shift');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'uuid' => ['nullable', 'uuid'],
            'opening_amount' => ['required', 'regex:/^\d{1,12}(\.\d{1,2})?$/'],
            'cash_account_id' => ['nullable', 'integer',
                Rule::exists('cash_accounts', 'id')->where('branch_id', $this->user()->branch_id)->where('is_active', true)],
            'notes' => ['nullable', 'string', 'max:255'],
        ];
    }
}
