<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class FieldReportResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'description' => $this->description,
            'hazard_type' => $this->hazard_type,
            'zone_code' => $this->zone_code,
            'zone' => $this->zone(),
            'location_detail' => $this->location_detail,
            'has_photo' => ! empty($this->photo_mime),
            'status' => $this->status,
            'admin_note' => $this->admin_note,
            'converted_operation_id' => $this->converted_operation_id !== null ? (int) $this->converted_operation_id : null,
            'upvotes_count' => (int) $this->upvotes_count,
            'has_upvoted' => (bool) ($this->resource->getAttribute('has_upvoted') ?? false),
            // Expose only display name for community attribution; never expose reporter email/phone/address.
            'reported_by_name' => $this->reporter?->name,
            'reviewed_at' => $this->reviewed_at?->setTimezone('Asia/Manila')->toIso8601String(),
            'created_at' => $this->created_at?->setTimezone('Asia/Manila')->toIso8601String(),
        ];
    }
}
