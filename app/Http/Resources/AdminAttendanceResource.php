<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AdminAttendanceResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return array_merge([
            'id' => $this->id,
            'signup_id' => $this->signup_id,
            'operation_id' => $this->signup->operation_id,
            'operation_title' => $this->signup->operation->title,
            'user_id' => $this->signup->user_id,
            'volunteer_name' => $this->signup->user->name,
            'checkin_at' => $this->checkin_at?->setTimezone('Asia/Manila')->toIso8601String(),
            'checkout_at' => $this->checkout_at?->setTimezone('Asia/Manila')->toIso8601String(),
            'status' => $this->status,
            'source' => $this->source,
            'hours' => $this->hours(),
            'confirmed_by' => $this->confirmed_by,
            'confirmed_at' => $this->confirmed_at?->setTimezone('Asia/Manila')->toIso8601String(),
        ], $this->resource->offlineMetadata());
    }
}
