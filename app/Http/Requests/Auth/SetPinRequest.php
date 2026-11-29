<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Validator;

class SetPinRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'current_password' => ['required', 'string'],
            'pin' => ['required', 'digits_between:4,6', 'confirmed'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if (! Hash::check((string) $this->input('current_password'), $this->user()->password)) {
                    $validator->errors()->add('current_password', 'كلمة المرور الحالية غير صحيحة.');
                }
                if (preg_match('/^(\d)\1+$/', (string) $this->input('pin')) || in_array($this->input('pin'), ['1234', '12345', '123456'], true)) {
                    $validator->errors()->add('pin', 'رمز PIN سهل التخمين. اختر رمزاً آخر.');
                }
            },
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['current_password' => 'كلمة المرور الحالية', 'pin' => 'رمز PIN'];
    }
}
