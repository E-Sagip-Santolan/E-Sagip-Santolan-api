<?php

namespace App\Http\Resources;

use App\Models\CmsSetting;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin CmsSetting
 */
class CmsSettingResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'key' => $this->key,
            'group' => $this->group,
            'label' => $this->label,
            'value' => $this->value,
            'value_type' => $this->value_type,
            'updated_at' => $this->updated_at?->setTimezone('Asia/Manila')->toIso8601String(),
        ];
    }
}
