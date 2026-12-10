<?php

namespace App\Http\Requests;

use App\Models\VolunteerProfile;
use App\Support\InputRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\Validator;

class RegisterRequest extends FormRequest
{
    /**
     * Public registration is open to anyone.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Normalize email case, phone formatting, and multipart string booleans before validation.
     */
    protected function prepareForValidation(): void
    {
        $normalized = [];

        if ($this->has('email') && is_string($this->input('email'))) {
            $normalized['email'] = InputRules::normalizeEmail($this->input('email'));
        }

        if ($this->has('contact_number') && is_string($this->input('contact_number'))) {
            $normalized['contact_number'] = InputRules::normalizePhone($this->input('contact_number'));
        }

        foreach (['is_resident', 'consent'] as $field) {
            if ($this->has($field) && is_string($this->input($field))) {
                $value = strtolower($this->input($field));

                if ($value === 'true') {
                    $normalized[$field] = true;
                } elseif ($value === 'false') {
                    $normalized[$field] = false;
                }
            }
        }

        if ($normalized !== []) {
            $this->merge($normalized);
        }
    }

    /**
     * Validation rules for volunteer sign-up.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => array_merge(
                ['required_without_all:first_name,last_name'],
                array_slice(InputRules::personName(required: false), 1),
            ),
            'first_name' => InputRules::personNamePart(required: false),
            'last_name' => InputRules::personNamePart(required: false),
            'middle_name' => InputRules::personNamePart(required: false),
            'name_extension' => InputRules::nameExtension(),
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'confirmed', Password::defaults()],
            'contact_number' => InputRules::phone(required: true),
            'address_area' => ['required', 'string', 'max:255'],
            // Use Asia/Manila so residents turning 18 today are accepted even when UTC is still yesterday.
            'birthdate' => InputRules::birthdate(required: true),
            'is_resident' => ['required', 'boolean', 'accepted'],
            'availability' => ['sometimes', 'string', Rule::in(VolunteerProfile::AVAILABILITIES)],
            'training' => ['nullable', 'string', 'max:1000'],
            'skills' => ['sometimes', 'array'],
            'skills.*' => ['integer', 'exists:skills,id'],
            'consent' => ['required', 'boolean', 'accepted'],
            'policy_version' => ['sometimes', 'string', 'max:50'],
            'valid_id' => ['required', 'file', 'mimes:jpg,jpeg,png', 'max:5120'],
            'selfie' => ['sometimes', 'nullable', 'file', 'mimes:jpg,jpeg,png', 'max:5120'],
            'google_id_token' => ['sometimes', 'nullable', 'string', 'min:10', 'max:4096'],
        ];
    }

    /**
     * Reject passwords that contain the user's email address or email local-part.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($this->filled('first_name') && ! $this->filled('last_name')) {
                $validator->errors()->add('last_name', 'Last name is required when first name is provided.');
            }
            if ($this->filled('last_name') && ! $this->filled('first_name')) {
                $validator->errors()->add('first_name', 'First name is required when last name is provided.');
            }

            if ($validator->errors()->has('password')) {
                return;
            }

            $password = (string) $this->input('password', '');
            $email = is_string($this->input('email')) ? $this->input('email') : null;

            if (InputRules::passwordContainsEmail($password, $email)) {
                $validator->errors()->add('password', 'Your password cannot contain your email address.');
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
            'contact_number.regex' => 'Please enter a valid phone number (7 to 15 digits, optional leading +).',
            'birthdate.before_or_equal' => 'You must be 18 or older.',
            'birthdate.after_or_equal' => 'Please enter a valid date of birth.',
            'is_resident.accepted' => 'You must be a resident of Barangay Santolan.',
            'consent.accepted' => 'You must accept the privacy notice.',
            'skills.*.exists' => 'The selected skill is invalid.',
            'valid_id.required' => 'Please upload a valid ID image (JPG or PNG, max 5 MB).',
            'valid_id.mimes' => 'The valid ID must be a JPG or PNG image.',
            'valid_id.max' => 'The valid ID must not be greater than 5 MB.',
        ];
    }
}
