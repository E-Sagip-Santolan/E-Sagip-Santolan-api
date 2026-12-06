<?php

namespace App\Http\Requests;

use App\Models\User;
use App\Models\VolunteerProfile;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class ListVolunteersRequest extends FormRequest
{
    /**
     * Route middleware enforces admin/superadmin permission checks.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Normalize boolean query strings (?deleted=true / ?archived=true) before validation.
     */
    protected function prepareForValidation(): void
    {
        $normalized = [];

        foreach (['archived', 'deleted'] as $field) {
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
     * Validation rules for volunteer list query parameters.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'status' => ['sometimes', 'string', Rule::in([
                User::STATUS_PENDING,
                User::STATUS_APPROVED,
                User::STATUS_REJECTED,
            ])],
            'skill' => ['sometimes', 'integer', 'exists:skills,id'],
            'availability' => ['sometimes', 'string', Rule::in(VolunteerProfile::AVAILABILITIES)],
            'address_area' => ['sometimes', 'string', 'max:255'],
            'search' => ['sometimes', 'string', 'max:255'],
            'archived' => ['sometimes', 'boolean'],
            'deleted' => ['sometimes', 'boolean'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ];
    }

    /**
     * Reject conflicting archived=true and deleted=true filters at the same time.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($this->boolean('archived') && $this->boolean('deleted')) {
                $validator->errors()->add('deleted', 'Cannot filter archived and deleted volunteers at the same time.');
            }
        });
    }
}
