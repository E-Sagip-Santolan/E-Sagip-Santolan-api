<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class VolunteerResource extends JsonResource
{
    /**
     * Transform a volunteer user for admin list and approval responses.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'last_name' => $this->last_name,
            'first_name' => $this->first_name,
            'middle_name' => $this->middle_name,
            'name_extension' => $this->name_extension,
            'email' => $this->email,
            'contact_number' => $this->volunteerProfile?->contact_number,
            'address_area' => $this->volunteerProfile?->address_area,
            'birthdate' => $this->volunteerProfile?->birthdate?->toDateString(),
            'is_resident' => $this->volunteerProfile ? (bool) $this->volunteerProfile->is_resident : null,
            'status' => $this->status,
            'is_active' => (bool) $this->is_active,
            'email_verified_at' => $this->email_verified_at?->setTimezone('Asia/Manila')->toIso8601String(),
            'rejection_reason' => $this->rejection_reason,
            'rejection_reasons' => is_array($this->rejection_reasons) ? array_values($this->rejection_reasons) : [],
            'approved_by' => $this->approved_by,
            'approved_at' => $this->approved_at?->toIso8601String(),
            'availability' => $this->volunteerProfile?->availability,
            'training' => $this->volunteerProfile?->training,
            'has_valid_id' => $this->volunteerProfile?->id_document_uploaded_at !== null,
            'id_document_uploaded_at' => $this->volunteerProfile?->id_document_uploaded_at?->toIso8601String(),
            'has_selfie' => $this->volunteerProfile?->selfie_uploaded_at !== null,
            'selfie_uploaded_at' => $this->volunteerProfile?->selfie_uploaded_at?->toIso8601String(),
            'last_login_at' => $this->last_login_at?->toIso8601String(),
            'archived_at' => $this->archived_at?->toIso8601String(),
            'archive_reason' => $this->archive_reason,
            'deleted_at' => $this->deleted_at?->toIso8601String(),
            'deletion_requested_at' => $this->deletion_requested_at?->toIso8601String(),
            'anonymized_at' => $this->anonymized_at?->toIso8601String(),
            'skills' => SkillResource::collection($this->skills),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
