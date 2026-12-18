<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property array<string, mixed> $resource
 */
class VolunteerReadinessSummaryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'availability' => $this->resource['availability'] ?? 'available',
            'standby_enabled' => (bool) ($this->resource['standby_enabled'] ?? false),
            'readiness_tier' => (string) ($this->resource['readiness_tier'] ?? 'basic'),
            'readiness_tier_label' => (string) ($this->resource['readiness_tier_label'] ?? 'Basic'),
            'go_bag_completion_percent' => (int) ($this->resource['go_bag_completion_percent'] ?? 0),
            'passed_trainings_count' => (int) ($this->resource['passed_trainings_count'] ?? 0),
            'skills_count' => (int) ($this->resource['skills_count'] ?? 0),
            'completed_operations_count' => (int) ($this->resource['completed_operations_count'] ?? 0),
            'confirmed_hours' => (float) ($this->resource['confirmed_hours'] ?? 0),
            'upcoming_signups_count' => (int) ($this->resource['upcoming_signups_count'] ?? 0),
            'seasonal_weather' => $this->resource['seasonal_weather'] ?? null,
            'planning_note' => $this->resource['planning_note'] ?? '',
        ];
    }
}
