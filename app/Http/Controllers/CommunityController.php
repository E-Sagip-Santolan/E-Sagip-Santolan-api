<?php

namespace App\Http\Controllers;

use App\Http\Requests\ListCommunityItemsRequest;
use App\Http\Resources\CommunityItemResource;
use App\Models\CommunityItem;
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
}
