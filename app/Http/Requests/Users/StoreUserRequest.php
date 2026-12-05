<?php

namespace App\Http\Requests\Users;

use App\Services\Users\UserService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class StoreUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('users.manage');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            'username' => ['required', 'string', 'min:3', 'max:50', 'regex:/^[A-Za-z0-9._-]+$/', Rule::unique('users', 'username')],
            'phone' => ['nullable', 'string', 'max:20', 'regex:/^\+?[0-9]{7,15}$/', Rule::unique('users', 'phone')],
            'password' => ['required', 'string', 'confirmed', Password::min(8)],
            'role' => ['required', Rule::in(UserService::ROLES)],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['name' => 'الاسم', 'username' => 'اسم المستخدم', 'phone' => 'رقم الهاتف', 'password' => 'كلمة المرور', 'role' => 'الدور'];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['username.regex' => 'اسم المستخدم بالأحرف الإنجليزية والأرقام فقط (ويمكن . _ -).'];
    }
}
