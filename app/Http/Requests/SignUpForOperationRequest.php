<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SignUpForOperationRequest extends FormRequest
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
            'safety_acknowledged' => ['required', 'boolean', 'accepted'],
            'reminder_version' => ['required', 'string', 'max:255'],
        ];
    }
}
