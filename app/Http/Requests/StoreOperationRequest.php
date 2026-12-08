<?php

namespace App\Http\Requests;

use App\Support\InputRules;
use Illuminate\Foundation\Http\FormRequest;

class StoreOperationRequest extends FormRequest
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
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'location' => ['required', 'string', 'max:255'],
            'starts_at' => ['required', 'date', 'after:now'],
            'ends_at' => ['required', 'date', 'after:starts_at'],
            'volunteer_slots' => ['required', 'integer', 'min:1', 'max:'.InputRules::MAX_VOLUNTEER_SLOTS],
            'safety_reminder' => ['required', 'string', 'max:2000'],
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
            'starts_at.after' => 'Operation start date and time cannot be in the past.',
        ];
    }
}
