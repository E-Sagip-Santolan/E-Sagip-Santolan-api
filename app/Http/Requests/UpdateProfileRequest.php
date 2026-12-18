<?php

namespace App\Http\Requests;

use App\Models\VolunteerProfile;
use App\Support\InputRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateProfileRequest extends FormRequest
{
    /**
     * Any authenticated user may update their own profile.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Strip spaces and dashes from contact numbers before format validation.
     */
    protected function prepareForValidation(): void
    {
        if ($this->has('contact_number') && is_string($this->input('contact_number'))) {
            $this->merge([
                'contact_number' => InputRules::normalizePhone($this->input('contact_number')),
            ]);
        }
    }

    /**
     * Validation rules for partial profile updates.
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
            'contact_number' => InputRules::phone(required: false),
            'address_area' => ['sometimes', 'string', 'max:255'],
            'availability' => ['sometimes', 'string', Rule::in(VolunteerProfile::AVAILABILITIES)],
            'training' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'skills' => ['sometimes', 'array'],
            'skills.*' => ['integer', 'exists:skills,id'],
        ];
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
            'skills.*.exists' => 'The selected skill is invalid.',
        ];
    }
}
