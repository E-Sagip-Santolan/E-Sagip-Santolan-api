<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ActivityLogResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'user_id' => $this->user_id,
            'user_name' => $this->user?->name,
            'action' => $this->action,
            'module' => $this->module,
            'details' => $this->details,
            'ip_address' => $this->ip_address,
            'created_at' => $this->created_at
                ->copy()
                ->setTimezone('Asia/Manila')
                ->toIso8601String(),
        ];
    }
}
