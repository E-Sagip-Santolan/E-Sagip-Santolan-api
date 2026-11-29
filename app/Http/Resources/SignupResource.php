<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SignupResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'operation_id' => $this->operation_id,
            'user_id' => $this->user_id,
            'status' => $this->status,
            'acknowledged_at' => $this->safetyAcknowledgment->acknowledged_at
                ?->setTimezone('Asia/Manila')
                ->toIso8601String(),
            'reminder_version' => $this->safetyAcknowledgment->reminder_version,
        ];
    }
}
