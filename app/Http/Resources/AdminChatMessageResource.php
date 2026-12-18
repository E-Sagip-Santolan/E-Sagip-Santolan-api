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
        $recipient = $this->recipient;

        return [
            'id' => $this->id,
            'channel' => $this->channel ?: AdminChatMessage::CHANNEL_GENERAL,
            'sender_id' => $this->user_id,
            'sender_name' => $sender?->name ?? 'Coordinator',
            'sender_role' => $sender?->role === 'superadmin' ? 'Superadmin' : 'Admin',
            'recipient_id' => $this->recipient_id,
            'recipient_name' => $recipient?->name,
            'message' => $this->message,
            'created_at' => $this->created_at?->setTimezone('Asia/Manila')->toIso8601String(),
        ];
    }
}
