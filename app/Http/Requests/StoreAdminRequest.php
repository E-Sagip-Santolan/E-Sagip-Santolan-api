<?php

namespace App\Http\Requests;

use App\Models\AdminPermission;
use App\Models\User;
use App\Support\InputRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\Validator;

class StoreAdminRequest extends FormRequest
{
    /**
     * Route middleware enforces superadmin-only access.
     */
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('email') && is_string($this->input('email'))) {
            $this->merge([
                'email' => InputRules::normalizeEmail($this->input('email')),
            ]);
        }
    }

    /**
     * Validation rules for creating an admin account.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => InputRules::personName(required: true),
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', Password::defaults()],
            'role' => ['required', 'string', Rule::in([User::ROLE_ADMIN, User::ROLE_SUPERADMIN])],
            'permissions' => ['sometimes', 'array'],
            'permissions.*' => ['string', Rule::in(AdminPermission::ALL)],
            'current_password' => ['sometimes', 'nullable', 'string'],
        ];
    }

    /**
     * Require and verify the superadmin's current password when provisioning a superadmin account.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $email = is_string($this->input('email')) ? $this->input('email') : null;

            if (! $validator->errors()->has('password')
                && InputRules::passwordContainsEmail((string) $this->input('password', ''), $email)) {
                $validator->errors()->add('password', 'Password cannot contain the account email address.');
            }

            if ($validator->errors()->has('role') || $validator->errors()->has('current_password')) {
                return;
            }

            $requiresPassword = $this->input('role') === User::ROLE_SUPERADMIN;
            $provided = $this->input('current_password');
            $hasValue = is_string($provided) && $provided !== '';

            if ($requiresPassword && ! $hasValue) {
                $validator->errors()->add(
                    'current_password',
                    'Please confirm your current password to create a Superadmin account.',
                );

                return;
            }

            if ($hasValue && (! $this->user() || ! Hash::check($provided, $this->user()->password))) {
                $validator->errors()->add(
                    'current_password',
                    'Your current password is incorrect.',
                );
            }
        });
    }

    /**
     * Custom messages matching docs/api.md.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.regex' => 'Name may only contain letters, spaces, hyphens, apostrophes, and periods.',
            'permissions.*.in' => 'The selected permission is invalid.',
        ];
    }
}
