<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PreparednessTipResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'body' => $this->body,
            'keywords' => $this->keywords,
            'badge' => $this->badge,
            'phase' => $this->phase,
            'hazard' => $this->hazard,
            'checklist' => $this->checklist ?? [],
            'source' => $this->source,
            'updated_at' => $this->updated_at?->setTimezone('Asia/Manila')->toIso8601String(),
        ];
    }
}
