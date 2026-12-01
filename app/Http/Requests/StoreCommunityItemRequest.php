<?php

namespace App\Http\Requests;

use App\Models\CommunityItem;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreCommunityItemRequest extends FormRequest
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
            'type' => ['required', 'string', Rule::in(CommunityItem::TYPES)],
            'title' => ['required', 'string', 'max:150'],
            'body' => ['required', 'string'],
        ];
    }
}
