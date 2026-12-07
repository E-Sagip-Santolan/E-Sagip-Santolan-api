<?php

namespace App\Http\Controllers;

use App\Http\Requests\ListCommunityItemsRequest;
use App\Http\Resources\CommunityItemResource;
use App\Http\Resources\EmergencyContactResource;
use App\Http\Resources\EvacuationCenterResource;
use App\Http\Resources\PreparednessTipResource;
use App\Models\CommunityItem;
use App\Models\EmergencyContact;
use App\Models\EvacuationCenter;
use App\Models\PreparednessTip;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

class CommunityController extends Controller
{
    public function index(ListCommunityItemsRequest $request): JsonResponse
    {
        $items = CommunityItem::query()
            ->where('status', CommunityItem::STATUS_PUBLISHED)
            ->when(
                $request->validated('type'),
                fn ($query, $type) => $query->where('type', $type),
            )
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->get();

        return response()->json([
            'data' => CommunityItemResource::collection($items),
            'message' => 'OK',
        ]);
    }

    private const CACHE_TTL_SECONDS = 300;

    public function evacuationCenters(): JsonResponse
    {
        $centers = $this->rememberArray(
            EvacuationCenter::CACHE_KEY,
            self::CACHE_TTL_SECONDS,
            fn (): array => EvacuationCenterResource::collection(
                EvacuationCenter::query()->orderBy('name')->orderBy('id')->get(),
            )->resolve(),
        );

        return response()->json([
            'data' => $centers,
            'message' => 'OK',
        ]);
    }

    public function emergencyContacts(): JsonResponse
    {
        $contacts = $this->rememberArray(
            EmergencyContact::CACHE_KEY,
            self::CACHE_TTL_SECONDS,
            fn (): array => EmergencyContactResource::collection(
                EmergencyContact::query()->orderBy('id')->get(),
            )->resolve(),
        );

        return response()->json([
            'data' => $contacts,
            'message' => 'OK',
        ]);
    }

    public function preparednessTips(): JsonResponse
    {
        $tips = $this->rememberArray(
            PreparednessTip::CACHE_KEY,
            self::CACHE_TTL_SECONDS,
            fn (): array => PreparednessTipResource::collection(
                PreparednessTip::query()->orderByDesc('updated_at')->orderByDesc('id')->get(),
            )->resolve(),
        );

        return response()->json([
            'data' => $tips,
            'message' => 'OK',
        ]);
    }

    /**
     * Read a cached plain-array payload, rebuilding automatically if a stale object entry exists.
     *
     * @param  callable(): array<int, mixed>  $resolver
     * @return array<int, mixed>
     */
    private function rememberArray(string $key, int $ttlSeconds, callable $resolver): array
    {
        $cached = Cache::get($key);

        if (is_array($cached)) {
            return $cached;
        }

        $data = $resolver();
        Cache::put($key, $data, $ttlSeconds);

        return $data;
    }
}
