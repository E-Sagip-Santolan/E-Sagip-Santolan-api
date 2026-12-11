<?php

namespace App\Http\Resources;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class OperationUpdateResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $role = $this->author?->role;

        return [
            'id' => $this->id,
            'operation_id' => (int) $this->operation_id,
            'title' => $this->title,
            'body' => $this->body,
            'is_pinned' => (bool) $this->is_pinned,
            'author_name' => $this->author?->name,
            'author_role_badge' => in_array($role, [User::ROLE_ADMIN, User::ROLE_SUPERADMIN], true) ? 'Coordinator' : 'Volunteer',
            'created_at' => $this->created_at?->setTimezone('Asia/Manila')->toIso8601String(),
        ];
    }
}
