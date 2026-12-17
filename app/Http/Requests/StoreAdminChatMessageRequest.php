<?php

namespace App\Http\Requests;

use App\Models\AdminChatMessage;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreAdminChatMessageRequest extends FormRequest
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
            'message' => ['required', 'string', 'max:1000'],
            'channel' => ['sometimes', 'string', Rule::in(AdminChatMessage::CHANNELS)],
            'recipient_id' => ['required_if:channel,dm', 'nullable', 'integer', 'exists:users,id'],
        ];
    }
}
