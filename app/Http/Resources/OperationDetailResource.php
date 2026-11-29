<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;

class OperationDetailResource extends OperationResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return array_merge(parent::toArray($request), [
            'safety_reminder' => $this->safety_reminder,
            'safety_reminder_version' => $this->safety_reminder_version,
        ]);
    }
}
