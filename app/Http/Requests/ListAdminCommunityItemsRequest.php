<?php

namespace App\Http\Requests;

use App\Models\CommunityItem;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListAdminCommunityItemsRequest extends FormRequest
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
            'status' => ['sometimes', 'string', Rule::in(CommunityItem::STATUSES)],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }
}
