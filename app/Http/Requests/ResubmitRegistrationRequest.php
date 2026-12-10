<?php

namespace App\Http\Requests;

use App\Models\User;
use App\Models\VolunteerProfile;
use App\Support\InputRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ResubmitRegistrationRequest extends FormRequest
{
    /**
     * Only active volunteer accounts may attempt a registration resubmission.
     */
    public function authorize(): bool
    {
        $user = $this->user();

        return $user instanceof User && $user->isVolunteer() && $user->is_active;
    }

    /**
     * Normalize phone formatting and multipart string booleans before validation.
     */
    protected function prepareForValidation(): void
    {
        $normalized = [];

        if ($this->has('contact_number') && is_string($this->input('contact_number'))) {
            $normalized['contact_number'] = InputRules::normalizePhone($this->input('contact_number'));
        }

        if ($this->has('is_resident') && is_string($this->input('is_resident'))) {
            $value = strtolower($this->input('is_resident'));

            if ($value === 'true') {
                $normalized['is_resident'] = true;
            } elseif ($value === 'false') {
                $normalized['is_resident'] = false;
            }
        }

        if ($normalized !== []) {
            $this->merge($normalized);
        }
    }

    /**
     * Validation rules for a rejected volunteer updating and resubmitting their registration.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $user = $this->user();
        $hasExistingId = $user instanceof User
            && ! empty($user->volunteerProfile?->id_document_data);

        return [
            'name' => InputRules::personName(required: false),
            'first_name' => InputRules::personNamePart(required: false),
            'last_name' => InputRules::personNamePart(required: false),
            'middle_name' => InputRules::personNamePart(required: false),
            'name_extension' => InputRules::nameExtension(),
            'contact_number' => InputRules::phone(required: false),
            'address_area' => ['sometimes', 'string', 'max:255'],
            // Use Asia/Manila so residents turning 18 today are accepted even when UTC is still yesterday.
            'birthdate' => InputRules::birthdate(required: false),
            'is_resident' => ['sometimes', 'boolean', 'accepted'],
            'availability' => ['sometimes', 'string', Rule::in(VolunteerProfile::AVAILABILITIES)],
            'training' => ['nullable', 'string', 'max:1000'],
            'skills' => ['sometimes', 'array'],
            'skills.*' => ['integer', 'exists:skills,id'],
            'valid_id' => [
                $hasExistingId ? 'sometimes' : 'required',
                'file',
                'mimes:jpg,jpeg,png',
                'max:5120',
            ],
            'selfie' => ['sometimes', 'nullable', 'file', 'mimes:jpg,jpeg,png', 'max:5120'],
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
            'contact_number.regex' => 'Please enter a valid phone number (7 to 15 digits, optional + country code).',
            'birthdate.before_or_equal' => 'You must be 18 or older.',
            'birthdate.after_or_equal' => 'Please enter a valid date of birth.',
            'is_resident.accepted' => 'You must be a resident of Barangay Santolan.',
            'skills.*.exists' => 'The selected skill is invalid.',
            'valid_id.required' => 'Please upload a valid ID image (JPG or PNG, max 5 MB).',
            'valid_id.mimes' => 'The valid ID must be a JPG or PNG image.',
            'valid_id.max' => 'The valid ID must not be greater than 5 MB.',
        ];
    }
}
