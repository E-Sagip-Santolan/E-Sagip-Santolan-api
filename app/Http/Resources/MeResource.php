<?php

namespace App\Http\Resources;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class MeResource extends JsonResource
{
    /**
     * Transform the authenticated user with their volunteer profile (null for admins).
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $profile = null;

        if ($this->isVolunteer() && $this->volunteerProfile) {
            $profile = [
                'contact_number' => $this->volunteerProfile->contact_number,
                'address_area' => $this->volunteerProfile->address_area,
                'birthdate' => $this->volunteerProfile->birthdate?->toDateString(),
                'is_resident' => (bool) $this->volunteerProfile->is_resident,
                'availability' => $this->volunteerProfile->availability,
                'training' => $this->volunteerProfile->training,
                'skills' => SkillResource::collection($this->skills),
            ];
        }

        return [
            'id' => $this->id,
            'name' => $this->name,
            'last_name' => $this->last_name,
            'first_name' => $this->first_name,
            'middle_name' => $this->middle_name,
            'name_extension' => $this->name_extension,
            'email' => $this->email,
            'role' => $this->role,
            'rbac_preset' => $this->rbac_preset,
            'status' => $this->status,
            'is_active' => (bool) $this->is_active,
            'must_change_password' => (bool) $this->must_change_password,
            'email_verified_at' => $this->email_verified_at?->setTimezone('Asia/Manila')->toIso8601String(),
            'auth_provider' => $this->auth_provider ?: User::AUTH_PROVIDER_LOCAL,
            'google_linked' => $this->hasGoogleLinked(),
            'rejection_reason' => $this->rejection_reason,
            'rejection_reasons' => is_array($this->rejection_reasons) ? array_values($this->rejection_reasons) : [],
            'permissions' => $this->permissionNames(),
            'profile' => $profile,
        ];
    }
}
