<?php

namespace App\Http\Requests;

use App\Models\PreparednessTip;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdatePreparednessTipRequest extends FormRequest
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
            'body' => ['sometimes', 'string'],
            'keywords' => ['nullable', 'string', 'max:500'],
            'badge' => ['nullable', 'string', 'max:100'],
            'phase' => ['nullable', 'string', Rule::in(PreparednessTip::PHASES)],
            'hazard' => ['nullable', 'string', 'max:100'],
            'checklist' => ['nullable', 'array', 'max:20'],
            'checklist.*' => ['required', 'string', 'max:255'],
            'source' => ['nullable', 'string', 'max:255'],
        ];
    }
}
