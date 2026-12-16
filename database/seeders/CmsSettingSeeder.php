<?php

namespace Database\Seeders;

use App\Models\CmsSetting;
use Illuminate\Database\Seeder;

class CmsSettingSeeder extends Seeder
{
    /**
     * Seed default superadmin CMS settings idempotently.
     */
    public function run(): void
    {
        foreach (CmsSetting::defaults() as $item) {
            CmsSetting::query()->firstOrCreate(
                ['key' => $item['key']],
                $item,
            );
        }
    }
}
