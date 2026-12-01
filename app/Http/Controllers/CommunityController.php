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

    public function evacuationCenters(): JsonResponse
    {
        $centers = EvacuationCenter::query()->orderBy('name')->orderBy('id')->get();

        return response()->json([
            'data' => EvacuationCenterResource::collection($centers),
            'message' => 'OK',
        ]);
    }

    public function emergencyContacts(): JsonResponse
    {
        $contacts = EmergencyContact::query()->orderBy('id')->get();

        return response()->json([
            'data' => EmergencyContactResource::collection($contacts),
            'message' => 'OK',
        ]);
    }

    public function preparednessTips(): JsonResponse
    {
        $tips = PreparednessTip::query()->orderByDesc('updated_at')->orderByDesc('id')->get();

        return response()->json([
            'data' => PreparednessTipResource::collection($tips),
            'message' => 'OK',
        ]);
    }
}
