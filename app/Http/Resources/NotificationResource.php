<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class NotificationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type,
            'title' => $this->title,
            'body' => $this->body,
            'bullets' => is_array($this->bullets) ? array_values($this->bullets) : [],
            'read_at' => $this->read_at?->setTimezone('Asia/Manila')->toIso8601String(),
            'created_at' => $this->created_at?->setTimezone('Asia/Manila')->toIso8601String(),
        ];
    }
}
