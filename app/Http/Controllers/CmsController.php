<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateCmsSettingsRequest;
use App\Http\Resources\CmsSettingResource;
use App\Models\CmsSetting;
use App\Models\User;
use App\Services\ActivityLogger;
use Database\Seeders\CmsSettingSeeder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class CmsController extends Controller
{
    /**
     * Return grouped non-sensitive CMS configuration for mobile & web startup.
     */
    public function publicConfig(): JsonResponse
    {
        return response()->json([
            'data' => CmsSetting::publicConfig(),
            'message' => 'OK',
        ]);
    }

    /**
     * List all CMS settings for the superadmin editor, seeding defaults if empty.
     */
    public function index(): JsonResponse
    {
        if (CmsSetting::query()->count() < count(CmsSetting::defaults())) {
            (new CmsSettingSeeder())->run();
        }

        $settings = CmsSetting::query()
            ->orderBy('group')
            ->orderBy('id')
            ->get();

        return response()->json([
            'data' => CmsSettingResource::collection($settings),
            'message' => 'OK',
        ]);
    }

    /**
     * Update one or more CMS settings (superadmin only) and record an audit entry.
     */
    public function update(UpdateCmsSettingsRequest $request): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        /** @var array<int, array{key: string, value: string|null}> $items */
        $items = $request->validated('settings');
        $updatedKeys = [];

        DB::transaction(function () use ($items, $user, &$updatedKeys): void {
            foreach ($items as $item) {
                $key = (string) $item['key'];
                $value = $item['value'] === null ? null : trim((string) $item['value']);

                CmsSetting::query()
                    ->where('key', $key)
                    ->update([
                        'value' => $value,
                        'updated_by' => $user->id,
                        'updated_at' => now(),
                    ]);

                $updatedKeys[] = $key;
            }

            $uniqueKeys = array_values(array_unique($updatedKeys));
            ActivityLogger::log(
                $user,
                'cms_updated',
                'system',
                'Updated CMS settings: '.implode(', ', $uniqueKeys),
            );
        });

        $settings = CmsSetting::query()
            ->orderBy('group')
            ->orderBy('id')
            ->get();

        return response()->json([
            'data' => CmsSettingResource::collection($settings),
            'message' => 'CMS settings updated.',
        ]);
    }
}
