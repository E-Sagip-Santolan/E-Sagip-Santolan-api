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
        $centers = Cache::remember(
            EvacuationCenter::CACHE_KEY,
            self::CACHE_TTL_SECONDS,
            fn () => EvacuationCenter::query()->orderBy('name')->orderBy('id')->get(),
        );

        return response()->json([
            'data' => EvacuationCenterResource::collection($centers),
            'message' => 'OK',
        ]);
    }

    public function emergencyContacts(): JsonResponse
    {
        $contacts = Cache::remember(
            EmergencyContact::CACHE_KEY,
            self::CACHE_TTL_SECONDS,
            fn () => EmergencyContact::query()->orderBy('id')->get(),
        );

        return response()->json([
            'data' => EmergencyContactResource::collection($contacts),
            'message' => 'OK',
        ]);
    }

    public function preparednessTips(): JsonResponse
    {
        $tips = Cache::remember(
            PreparednessTip::CACHE_KEY,
            self::CACHE_TTL_SECONDS,
            fn () => PreparednessTip::query()->orderByDesc('updated_at')->orderByDesc('id')->get(),
        );

        return response()->json([
            'data' => PreparednessTipResource::collection($tips),
            'message' => 'OK',
        ]);
    }
}
