<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class OperationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $signedUpCount = (int) ($this->resource->getAttribute('signed_up_count') ?? 0);
        $remainingSlots = max((int) $this->volunteer_slots - $signedUpCount, 0);
        $canManageOperations = $request->user()?->hasPermission('operation_management') ?? false;

        return [
            'id' => $this->id,
            'title' => $this->title,
            'description' => $this->description,
            'location' => $this->location,
            'hazard_type' => $this->hazard_type,
            'category' => $this->category,
            'zone_code' => $this->zone_code,
            'zone' => $this->zone(),
            'starts_at' => $this->starts_at?->toIso8601String(),
            'ends_at' => $this->ends_at?->toIso8601String(),
            'volunteer_slots' => (int) $this->volunteer_slots,
            'status' => $this->status,
            'display_status' => $this->displayStatus(),
            'signed_up_count' => $signedUpCount,
            'remaining_slots' => $remainingSlots,
            'is_full' => $remainingSlots === 0,
            'is_signed_up' => (bool) $this->resource->getAttribute('is_signed_up'),
            'my_attendance' => $this->whenLoaded('activeSignups', function () {
                $attendance = $this->activeSignups->first()?->attendance;

                if (! $attendance) {
                    return null;
                }

                return array_merge([
                    'id' => $attendance->id,
                    'status' => $attendance->status,
                    'checkin_at' => $attendance->checkin_at?->setTimezone('Asia/Manila')->toIso8601String(),
                    'checkout_at' => $attendance->checkout_at?->setTimezone('Asia/Manila')->toIso8601String(),
                    'hours' => $attendance->hours(),
                ], $attendance->offlineMetadata());
            }),
            'checkin_code' => $this->when(
                $canManageOperations,
                $this->checkin_code,
            ),
            'archived_at' => $this->when(
                $canManageOperations,
                fn () => $this->archived_at?->toIso8601String(),
            ),
            'archived_by' => $this->when(
                $canManageOperations,
                $this->archived_by !== null ? (int) $this->archived_by : null,
            ),
            'skills' => SkillResource::collection($this->whenLoaded('skills')),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
