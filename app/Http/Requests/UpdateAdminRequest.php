<?php

namespace App\Http\Requests;

use App\Models\AdminPermission;
use App\Models\User;
use App\Support\InputRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateAdminRequest extends FormRequest
{
    /**
     * Route middleware enforces superadmin-only access.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Validation rules for updating an admin account.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => InputRules::personName(required: false),
            'first_name' => InputRules::personNamePart(required: false),
            'last_name' => InputRules::personNamePart(required: false),
            'middle_name' => InputRules::personNamePart(required: false),
            'name_extension' => InputRules::nameExtension(),
            'role' => ['sometimes', 'string', Rule::in([User::ROLE_ADMIN, User::ROLE_SUPERADMIN])],
            'rbac_preset' => ['sometimes', 'nullable', 'string', Rule::in(AdminPermission::PRESET_KEYS)],
            'permissions' => ['sometimes', 'array'],
            'permissions.*' => ['string', Rule::in(AdminPermission::ALL)],
            'is_active' => ['sometimes', 'boolean'],
            'current_password' => ['sometimes', 'nullable', 'string'],
        ];
    }

    /**
     * Verify current_password whenever supplied.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->has('current_password')) {
                return;
            }

            $provided = $this->input('current_password');

            if (is_string($provided) && $provided !== ''
                && (! $this->user() || ! Hash::check($provided, $this->user()->password))) {
                $validator->errors()->add(
                    'current_password',
                    'Your current password is incorrect.',
                );
            }

            $preset = $this->input('rbac_preset');
            if (is_string($preset)
                && $preset !== ''
                && $preset !== AdminPermission::PRESET_CUSTOM
                && $this->has('permissions')) {
                $expected = AdminPermission::PRESETS[$preset] ?? [];
                $submitted = array_values(array_unique((array) $this->input('permissions', [])));
                sort($expected);
                sort($submitted);

                if ($submitted !== $expected) {
                    $validator->errors()->add(
                        'permissions',
                        'Permissions are fixed for the selected RBAC preset. Choose "custom" to customize permissions.',
                    );
                }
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
