<?php

namespace App\Http\Requests;

use App\Models\FieldReport;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class TriageFieldReportRequest extends FormRequest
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
            'status' => ['required', 'string', Rule::in([
                FieldReport::STATUS_REFERRED_LGU,
                FieldReport::STATUS_OUT_OF_SCOPE,
            ])],
            'admin_note' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }
}
