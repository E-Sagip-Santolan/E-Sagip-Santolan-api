<?php

namespace App\Http\Requests;

use App\Models\Operation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListOperationsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Normalize boolean query strings (?archived=true / ?archived=false) before validation.
     */
    protected function prepareForValidation(): void
    {
        if ($this->has('archived') && is_string($this->input('archived'))) {
            $value = strtolower($this->input('archived'));

            if ($value === 'true') {
                $this->merge(['archived' => true]);
            } elseif ($value === 'false') {
                $this->merge(['archived' => false]);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'status' => ['sometimes', 'string', Rule::in([
                'scheduled',
                'ongoing',
                'completed',
                'cancelled',
            ])],
            'skill' => ['sometimes', 'integer', 'exists:skills,id'],
            'hazard_type' => ['sometimes', 'string', Rule::in(Operation::HAZARD_TYPES)],
            'category' => ['sometimes', 'string', Rule::in(Operation::CATEGORIES)],
            'zone_code' => ['sometimes', 'string', Rule::in(Operation::validZoneCodes())],
            'search' => ['sometimes', 'string', 'max:255'],
            'archived' => ['sometimes', 'boolean'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ];
    }
}
