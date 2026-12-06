<?php

namespace App\Http\Requests;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;

class DeactivateAccountRequest extends FormRequest
{
    /**
     * Only active, non-archived, non-deleted volunteer accounts can self-deactivate.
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
     * Require current password confirmation before deactivating the account.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'password' => ['required', 'string', 'current_password'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'password.current_password' => 'The provided password is incorrect.',
        ];
    }
}
