<?php

namespace App\Http\Requests\Cash;

use Illuminate\Foundation\Http\FormRequest;

class CloseShiftRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('cash.shift');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'counted_amount' => ['required', 'regex:/^\d{1,12}(\.\d{1,2})?$/'],
            'notes' => ['nullable', 'string', 'max:255'],
        ];
    }
}
