<?php

namespace App\Http\Resources;

use App\Models\EvacuationCenter;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class EvacuationCenterResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'address' => $this->address,
            'status' => $this->status ?: EvacuationCenter::STATUS_OPEN,
            'capacity_summary' => $this->capacity_summary,
            'phone_number' => $this->phone_number,
            'notes' => $this->notes,
            'updated_at' => $this->updated_at?->setTimezone('Asia/Manila')->toIso8601String(),
        ];
    }
}
