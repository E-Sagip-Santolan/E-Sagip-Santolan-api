<?php

namespace App\Http\Resources;

use App\Models\AdminChatMessage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin AdminChatMessage
 */
class AdminChatMessageResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $sender = $this->sender;

        return [
            'id' => $this->id,
            'sender_name' => $sender?->name ?? 'Coordinator',
            'sender_role' => $sender?->role === 'superadmin' ? 'Superadmin' : 'Admin',
            'message' => $this->message,
            'created_at' => $this->created_at?->setTimezone('Asia/Manila')->toIso8601String(),
        ];
    }
}
