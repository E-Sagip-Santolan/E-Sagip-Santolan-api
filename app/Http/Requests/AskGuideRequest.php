<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class AskGuideRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('question'))) {
            $this->merge([
                'question' => trim($this->input('question')),
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $maxLength = max(1, (int) config('guide.max_question_length', 200));

        return [
            'question' => ['required', 'string', 'min:1', "max:{$maxLength}"],
        ];
    }
}
