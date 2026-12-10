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
            'skills_count' => (int) ($this->resource['skills_count'] ?? 0),
            'completed_operations_count' => (int) ($this->resource['completed_operations_count'] ?? 0),
            'confirmed_hours' => (float) ($this->resource['confirmed_hours'] ?? 0),
            'upcoming_signups_count' => (int) ($this->resource['upcoming_signups_count'] ?? 0),
            'seasonal_weather' => $this->resource['seasonal_weather'] ?? null,
            'planning_note' => $this->resource['planning_note'] ?? '',
        ];
    }
}
