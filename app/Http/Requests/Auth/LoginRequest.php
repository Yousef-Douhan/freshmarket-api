<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

class LoginRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'login' => ['required', 'string', 'max:50'],
            'password' => ['required', 'string', 'max:255'],
            'device' => ['required', 'array'],
            'device.uuid' => ['required', 'uuid'],
            'device.name' => ['required', 'string', 'max:100'],
            'device.platform' => ['nullable', 'string', 'in:android,ios,web'],
            'device.app_version' => ['nullable', 'string', 'max:20'],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'login' => 'اسم المستخدم أو رقم الهاتف',
            'password' => 'كلمة المرور',
            'device.uuid' => 'معرّف الجهاز',
            'device.name' => 'اسم الجهاز',
        ];
    }
}
