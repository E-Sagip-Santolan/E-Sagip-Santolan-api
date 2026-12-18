<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AdminPersonalAttendanceResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'user_id' => $this->user_id,
            'admin_name' => $this->whenLoaded('user', fn () => $this->user?->name),
            'checked_in_at' => $this->checked_in_at?->setTimezone('Asia/Manila')->toIso8601String(),
            'checked_out_at' => $this->checked_out_at?->setTimezone('Asia/Manila')->toIso8601String(),
            'hours_rendered' => $this->hours_rendered !== null ? round((float) $this->hours_rendered, 2) : null,
            'status' => $this->status,
            'notes' => $this->notes,
        ];
    }
}
