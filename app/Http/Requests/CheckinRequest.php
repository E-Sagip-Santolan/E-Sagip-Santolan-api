<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ValidatesOfflineTimestamp;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class CheckinRequest extends FormRequest
{
    use ValidatesOfflineTimestamp;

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
            'code' => ['required', 'string', 'digits:6'],
            'recorded_offline' => ['sometimes', 'boolean'],
            'client_recorded_at' => ['nullable', 'date'],
        ];
    }

    /**
     * Enforce offline check-in timestamp presence and clock-skew bounds.
     */
    public function withValidator(Validator $validator): void
    {
        $this->validateOfflineTimestamp($validator, 'client_recorded_at');
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'code.required' => 'The check-in code is required.',
            'code.digits' => 'The check-in code must be 6 digits.',
        ];
    }
}
