<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ValidatesOfflineTimestamp;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class CheckoutRequest extends FormRequest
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
            'recorded_offline' => ['sometimes', 'boolean'],
            'client_checkout_at' => ['nullable', 'date'],
        ];
    }

    /**
     * Enforce offline check-out timestamp presence and clock-skew bounds.
     */
    public function withValidator(Validator $validator): void
    {
        $this->validateOfflineTimestamp($validator, 'client_checkout_at');
    }
}
