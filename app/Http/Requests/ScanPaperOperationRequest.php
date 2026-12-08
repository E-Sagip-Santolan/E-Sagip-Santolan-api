<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ScanPaperOperationRequest extends FormRequest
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
            'image' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'image.required' => 'Please attach a photo of the operation paperwork.',
            'image.mimes' => 'The photo must be a JPG, PNG, or WEBP image.',
            'image.max' => 'The photo may not be larger than 5 MB.',
        ];
    }
}
