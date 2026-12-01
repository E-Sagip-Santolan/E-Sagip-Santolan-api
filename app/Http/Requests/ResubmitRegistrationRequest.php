<?php

namespace App\Http\Requests;

use App\Models\User;
use App\Models\VolunteerProfile;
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
     * Normalize string booleans sent via multipart/form-data from mobile clients.
     */
    protected function prepareForValidation(): void
    {
        if ($this->has('is_resident') && is_string($this->input('is_resident'))) {
            $value = strtolower($this->input('is_resident'));

            if ($value === 'true') {
                $this->merge(['is_resident' => true]);
            } elseif ($value === 'false') {
                $this->merge(['is_resident' => false]);
            }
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
            'name' => ['sometimes', 'string', 'max:255'],
            'contact_number' => ['sometimes', 'string', 'max:50'],
            'address_area' => ['sometimes', 'string', 'max:255'],
            // Use Asia/Manila so residents turning 18 today are accepted even when UTC is still yesterday.
            'birthdate' => ['sometimes', 'date', 'before_or_equal:'.now('Asia/Manila')->subYears(18)->toDateString()],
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
            'birthdate.before_or_equal' => 'You must be 18 or older.',
            'is_resident.accepted' => 'You must be a resident of Barangay Santolan.',
            'skills.*.exists' => 'The selected skill is invalid.',
            'valid_id.required' => 'Please upload a valid ID image (JPG or PNG, max 5 MB).',
            'valid_id.mimes' => 'The valid ID must be a JPG or PNG image.',
            'valid_id.max' => 'The valid ID must not be greater than 5 MB.',
        ];
    }
}
