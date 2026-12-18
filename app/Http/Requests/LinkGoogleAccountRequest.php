<?php

namespace App\Http\Requests;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;

class LinkGoogleAccountRequest extends FormRequest
{
    /**
     * Only active, non-archived, non-deleted volunteers may link a Google account.
     */
    public function authorize(): bool
    {
        $user = $this->user();

        return $user instanceof User
            && $user->isVolunteer()
            && $user->is_active
            && ! $user->isArchived()
            && ! $user->isSoftDeleted();
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'id_token' => ['required', 'string', 'min:10', 'max:4096'],
        ];
    }
}
