<?php

namespace App\Http\Requests;

use App\Models\Operation;
use App\Support\InputRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ConvertFieldReportRequest extends FormRequest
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
            'category' => ['sometimes', 'string', Rule::in(Operation::CATEGORIES)],
            'starts_at' => ['required', 'date', 'after:now'],
            'ends_at' => ['required', 'date', 'after:starts_at'],
            'volunteer_slots' => ['required', 'integer', 'min:1', 'max:'.InputRules::MAX_VOLUNTEER_SLOTS],
            'safety_reminder' => ['required', 'string', 'max:2000'],
            'skills' => ['sometimes', 'array'],
            'skills.*' => ['integer', 'exists:skills,id'],
            'admin_note' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }
}
