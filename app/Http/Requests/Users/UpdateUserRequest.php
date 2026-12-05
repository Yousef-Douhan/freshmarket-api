<?php

namespace App\Http\Requests\Users;

use App\Services\Users\UserService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('users.manage');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $id = $this->route('user')?->id;

        return [
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'username' => ['sometimes', 'required', 'string', 'min:3', 'max:50', 'regex:/^[A-Za-z0-9._-]+$/', Rule::unique('users', 'username')->ignore($id)],
            'phone' => ['sometimes', 'nullable', 'string', 'max:20', 'regex:/^\+?[0-9]{7,15}$/', Rule::unique('users', 'phone')->ignore($id)],
            'role' => ['sometimes', 'required', Rule::in(UserService::ROLES)],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['name' => 'الاسم', 'username' => 'اسم المستخدم', 'phone' => 'رقم الهاتف', 'role' => 'الدور'];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['username.regex' => 'اسم المستخدم بالأحرف الإنجليزية والأرقام فقط (ويمكن . _ -).'];
    }
}
