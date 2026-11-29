<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class OperationSignupListResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'user_id' => $this->user_id,
            'name' => $this->user->name,
            'email' => $this->user->email,
            'contact_number' => $this->user->volunteerProfile?->contact_number,
            'address_area' => $this->user->volunteerProfile?->address_area,
            'availability' => $this->user->volunteerProfile?->availability,
            'skills' => SkillResource::collection($this->user->skills),
            'status' => $this->status,
            'acknowledged_at' => $this->safetyAcknowledgment?->acknowledged_at
                ?->setTimezone('Asia/Manila')
                ->toIso8601String(),
            'reminder_version' => $this->safetyAcknowledgment?->reminder_version,
        ];
    }
}
