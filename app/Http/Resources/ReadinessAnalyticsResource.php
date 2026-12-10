<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property array<string, mixed> $resource
 */
class ReadinessAnalyticsResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'volunteer_readiness' => $this->resource['volunteer_readiness'] ?? [],
            'monthly_trends' => $this->resource['monthly_trends'] ?? [],
            'skill_gaps' => $this->resource['skill_gaps'] ?? [],
            'zone_activity' => $this->resource['zone_activity'] ?? [],
            'seasonal_weather' => $this->resource['seasonal_weather'] ?? null,
            'planning_note' => $this->resource['planning_note'] ?? '',
        ];
    }
}
