<?php

namespace App\Http\Requests;

use App\Models\Operation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class BroadcastNotificationRequest extends FormRequest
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
            'body' => ['required', 'string', 'max:2000'],
            'skill_id' => ['sometimes', 'nullable', 'integer', 'exists:skills,id'],
            'zone_code' => ['sometimes', 'nullable', 'string', Rule::in(Operation::validZoneCodes())],
            'only_available' => ['sometimes', 'boolean'],
        ];
    }
}
