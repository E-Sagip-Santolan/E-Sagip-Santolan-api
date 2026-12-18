<?php

namespace App\Http\Requests;

use App\Support\InputRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\Validator;

class ChangePasswordRequest extends FormRequest
{
    /**
     * Route middleware enforces authentication for all users.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Validate current password, new password strength, confirmation, and non-reuse.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'current_password' => ['required', 'string', 'current_password'],
            'password' => ['required', 'string', 'confirmed', 'different:current_password', Password::defaults()],
        ];
    }

    /**
     * Reject new passwords containing the authenticated user's email address.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->has('password')) {
                return;
            }

            if (InputRules::passwordContainsEmail((string) $this->input('password', ''), $this->user()?->email)) {
                $validator->errors()->add('password', 'Password cannot contain your email address.');
            }
        });
    }

    /**
     * Custom validation messages.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'current_password.current_password' => 'Your current password is incorrect.',
            'password.different' => 'Your new password must be different from your current password.',
        ];
    }
}
