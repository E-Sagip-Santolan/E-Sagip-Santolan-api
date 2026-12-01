<?php

namespace App\Http\Requests;

use App\Models\CommunityItem;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateCommunityItemRequest extends FormRequest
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
            'type' => ['sometimes', 'string', Rule::in(CommunityItem::TYPES)],
            'title' => ['sometimes', 'string', 'max:150'],
            'body' => ['sometimes', 'string'],
        ];
    }
}
