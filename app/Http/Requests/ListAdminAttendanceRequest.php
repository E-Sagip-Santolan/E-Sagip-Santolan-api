<?php

namespace App\Http\Requests;

use App\Models\Attendance;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListAdminAttendanceRequest extends FormRequest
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
            'operation_id' => ['nullable', 'integer', 'exists:operations,id'],
            'mine' => ['nullable', 'boolean'],
            'status' => ['nullable', 'string', Rule::in([
                Attendance::STATUS_PENDING,
                Attendance::STATUS_CONFIRMED,
                Attendance::STATUS_REJECTED,
                Attendance::STATUS_ABSENT,
            ])],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
