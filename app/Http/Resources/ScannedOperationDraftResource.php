<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property array<string, mixed> $resource
 */
class ScannedOperationDraftResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'title' => $this->resource['title'] ?? null,
            'description' => $this->resource['description'] ?? null,
            'location' => $this->resource['location'] ?? null,
            'starts_at' => $this->resource['starts_at'] ?? null,
            'ends_at' => $this->resource['ends_at'] ?? null,
            'volunteer_slots' => $this->resource['volunteer_slots'] ?? null,
            'skills' => $this->resource['skills'] ?? [],
            'safety_reminder' => $this->resource['safety_reminder'] ?? null,
            'warnings' => $this->resource['warnings'] ?? [],
        ];
    }
}
