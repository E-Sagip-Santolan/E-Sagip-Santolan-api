<?php

namespace App\Http\Resources;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class OperationMessageResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $role = $this->sender?->role;

        return [
            'id' => $this->id,
            'operation_id' => (int) $this->operation_id,
            // Expose only display name and role badge; never expose email, phone, or address.
            'sender_name' => $this->sender?->name,
            'sender_role_badge' => in_array($role, [User::ROLE_ADMIN, User::ROLE_SUPERADMIN], true) ? 'Coordinator' : 'Volunteer',
            'is_mine' => $request->user()?->id === $this->user_id,
            'body' => $this->body,
            'created_at' => $this->created_at?->setTimezone('Asia/Manila')->toIso8601String(),
        ];
    }
}
