<?php

namespace App\Http\Requests;

use App\Models\Operation;
use App\Support\InputRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateOperationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'title' => ['sometimes', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'location' => ['sometimes', 'string', 'max:255'],
            'hazard_type' => ['sometimes', 'string', Rule::in(Operation::HAZARD_TYPES)],
            'category' => ['sometimes', 'string', Rule::in(Operation::CATEGORIES)],
            'zone_code' => ['sometimes', 'nullable', 'string', Rule::in(Operation::validZoneCodes())],
            'starts_at' => ['sometimes', 'date'],
            'ends_at' => ['sometimes', 'date'],
            'volunteer_slots' => ['sometimes', 'integer', 'min:1', 'max:'.InputRules::MAX_VOLUNTEER_SLOTS],
            'safety_reminder' => ['sometimes', 'string', 'max:2000'],
            'skills' => ['sometimes', 'array'],
            'skills.*' => ['integer', 'exists:skills,id'],
            'status' => ['sometimes', 'string', Rule::in([Operation::STATUS_SCHEDULED])],
        ];
    }
}
