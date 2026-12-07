<?php

namespace App\Http\Controllers;

use App\Http\Requests\ListAdminCommunityItemsRequest;
use App\Http\Requests\StoreAppHelpEntryRequest;
use App\Http\Requests\StoreCommunityItemRequest;
use App\Http\Requests\StoreEmergencyContactRequest;
use App\Http\Requests\StoreEvacuationCenterRequest;
use App\Http\Requests\StorePreparednessTipRequest;
use App\Http\Requests\UpdateAppHelpEntryRequest;
use App\Http\Requests\UpdateCommunityItemRequest;
use App\Http\Requests\UpdateEmergencyContactRequest;
use App\Http\Requests\UpdateEvacuationCenterRequest;
use App\Http\Requests\UpdatePreparednessTipRequest;
use App\Http\Resources\AppHelpEntryResource;
use App\Http\Resources\CommunityItemResource;
use App\Http\Resources\EmergencyContactResource;
use App\Http\Resources\EvacuationCenterResource;
use App\Http\Resources\PreparednessTipResource;
use App\Models\AppHelpEntry;
use App\Models\CommunityItem;
use App\Models\EmergencyContact;
use App\Models\EvacuationCenter;
use App\Models\PreparednessTip;
use App\Services\ActivityLogger;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminCommunityController extends Controller
{
    public function indexItems(ListAdminCommunityItemsRequest $request): JsonResponse
    {
        $filters = $request->validated();

        $query = CommunityItem::query()
            ->when($filters['type'] ?? null, fn ($q, $type) => $q->where('type', $type))
            ->when($filters['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->orderByDesc('id');

        $page = (int) ($filters['page'] ?? 1);
        $items = $query->paginate(10, ['*'], 'page', $page);

        return response()->json([
            'data' => CommunityItemResource::collection($items->items()),
            'message' => 'OK',
            'meta' => [
                'page' => $items->currentPage(),
                'per_page' => $items->perPage(),
                'total' => $items->total(),
                'last_page' => $items->lastPage(),
            ],
        ], 200);
    }

    public function storeItem(StoreCommunityItemRequest $request): JsonResponse
    {
        $data = $request->validated();

        $item = CommunityItem::create([
            'type' => $data['type'],
            'title' => trim($data['title']),
            'body' => trim($data['body']),
            'status' => CommunityItem::STATUS_DRAFT,
        ]);

        ActivityLogger::log(
            $request->user(),
            'community_created',
            'Community',
            "Created draft community item #{$item->id} ({$item->title}).",
        );

        return response()->json([
            'data' => new CommunityItemResource($item),
            'message' => 'Community item created.',
        ], 201);
    }

    public function updateItem(UpdateCommunityItemRequest $request, int $id): JsonResponse
    {
        $item = CommunityItem::find($id);

        if (! $item) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        if ($item->status === CommunityItem::STATUS_ARCHIVED) {
            return response()->json([
                'message' => 'Archived community items cannot be edited.',
            ], 409);
        }

        $data = $request->validated();
        $updates = [];

        if (array_key_exists('type', $data)) {
            $updates['type'] = $data['type'];
        }
        if (array_key_exists('title', $data)) {
            $updates['title'] = trim($data['title']);
        }
        if (array_key_exists('body', $data)) {
            $updates['body'] = trim($data['body']);
        }

        if ($updates !== []) {
            $item->update($updates);
        }

        ActivityLogger::log(
            $request->user(),
            'content_updated',
            'Community',
            "Updated community item #{$item->id} ({$item->title}).",
        );

        return response()->json([
            'data' => new CommunityItemResource($item->fresh()),
            'message' => 'Community item updated.',
        ], 200);
    }

    public function publishItem(Request $request, int $id): JsonResponse
    {
        $item = CommunityItem::find($id);

        if (! $item) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        $item->update([
            'status' => CommunityItem::STATUS_PUBLISHED,
            'published_by' => $request->user()->id,
            'published_at' => now(),
        ]);

        ActivityLogger::log(
            $request->user(),
            'community_published',
            'Community',
            "Published community item #{$item->id} ({$item->title}).",
        );

        return response()->json([
            'data' => new CommunityItemResource($item->fresh()),
            'message' => 'Community item published.',
        ], 200);
    }

    public function archiveItem(Request $request, int $id): JsonResponse
    {
        $item = CommunityItem::find($id);

        if (! $item) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        $item->update([
            'status' => CommunityItem::STATUS_ARCHIVED,
        ]);

        ActivityLogger::log(
            $request->user(),
            'community_archived',
            'Community',
            "Archived community item #{$item->id} ({$item->title}).",
        );

        return response()->json([
            'data' => new CommunityItemResource($item->fresh()),
            'message' => 'Community item archived.',
        ], 200);
    }

    public function indexEvacuationCenters(): JsonResponse
    {
        return $this->listResource(EvacuationCenter::class, EvacuationCenterResource::class, 'name');
    }

    public function storeEvacuationCenter(StoreEvacuationCenterRequest $request): JsonResponse
    {
        return $this->storeResource(
            $request,
            EvacuationCenter::class,
            EvacuationCenterResource::class,
            'evacuation center',
            $request->validated(),
        );
    }

    public function updateEvacuationCenter(UpdateEvacuationCenterRequest $request, int $id): JsonResponse
    {
        return $this->updateResource(
            $request,
            $id,
            EvacuationCenter::class,
            EvacuationCenterResource::class,
            'evacuation center',
            $request->validated(),
        );
    }

    public function destroyEvacuationCenter(Request $request, int $id): JsonResponse
    {
        return $this->deleteResource($request, $id, EvacuationCenter::class, 'evacuation center');
    }

    public function indexEmergencyContacts(): JsonResponse
    {
        return $this->listResource(EmergencyContact::class, EmergencyContactResource::class, 'id');
    }

    public function storeEmergencyContact(StoreEmergencyContactRequest $request): JsonResponse
    {
        return $this->storeResource(
            $request,
            EmergencyContact::class,
            EmergencyContactResource::class,
            'emergency contact',
            $request->validated(),
        );
    }

    public function updateEmergencyContact(UpdateEmergencyContactRequest $request, int $id): JsonResponse
    {
        return $this->updateResource(
            $request,
            $id,
            EmergencyContact::class,
            EmergencyContactResource::class,
            'emergency contact',
            $request->validated(),
        );
    }

    public function destroyEmergencyContact(Request $request, int $id): JsonResponse
    {
        return $this->deleteResource($request, $id, EmergencyContact::class, 'emergency contact');
    }

    public function indexPreparednessTips(): JsonResponse
    {
        return $this->listResource(PreparednessTip::class, PreparednessTipResource::class, 'id');
    }

    public function storePreparednessTip(StorePreparednessTipRequest $request): JsonResponse
    {
        return $this->storeResource(
            $request,
            PreparednessTip::class,
            PreparednessTipResource::class,
            'preparedness tip',
            $request->validated(),
        );
    }

    public function updatePreparednessTip(UpdatePreparednessTipRequest $request, int $id): JsonResponse
    {
        return $this->updateResource(
            $request,
            $id,
            PreparednessTip::class,
            PreparednessTipResource::class,
            'preparedness tip',
            $request->validated(),
        );
    }

    public function destroyPreparednessTip(Request $request, int $id): JsonResponse
    {
        return $this->deleteResource($request, $id, PreparednessTip::class, 'preparedness tip');
    }

    public function indexAppHelpEntries(): JsonResponse
    {
        return $this->listResource(AppHelpEntry::class, AppHelpEntryResource::class, 'id');
    }

    public function storeAppHelpEntry(StoreAppHelpEntryRequest $request): JsonResponse
    {
        return $this->storeResource(
            $request,
            AppHelpEntry::class,
            AppHelpEntryResource::class,
            'app help entry',
            $request->validated(),
        );
    }

    public function updateAppHelpEntry(UpdateAppHelpEntryRequest $request, int $id): JsonResponse
    {
        return $this->updateResource(
            $request,
            $id,
            AppHelpEntry::class,
            AppHelpEntryResource::class,
            'app help entry',
            $request->validated(),
        );
    }

    public function destroyAppHelpEntry(Request $request, int $id): JsonResponse
    {
        return $this->deleteResource($request, $id, AppHelpEntry::class, 'app help entry');
    }

    /**
     * @param  class-string<Model>  $modelClass
     * @param  class-string<\Illuminate\Http\Resources\Json\JsonResource>  $resourceClass
     */
    private function listResource(string $modelClass, string $resourceClass, string $orderColumn): JsonResponse
    {
        $rows = $modelClass::query()->orderBy($orderColumn)->orderBy('id')->get();

        return response()->json([
            'data' => $resourceClass::collection($rows),
            'message' => 'OK',
        ], 200);
    }

    /**
     * @param  class-string<Model>  $modelClass
     * @param  class-string<\Illuminate\Http\Resources\Json\JsonResource>  $resourceClass
     * @param  array<string, mixed>  $data
     */
    private function storeResource(
        Request $request,
        string $modelClass,
        string $resourceClass,
        string $label,
        array $data,
    ): JsonResponse {
        $record = $modelClass::create($this->trimStrings($data));

        ActivityLogger::log(
            $request->user(),
            'community_created',
            'Community',
            "Created {$label} #{$record->id}.",
        );

        return response()->json([
            'data' => new $resourceClass($record),
            'message' => ucfirst($label).' created.',
        ], 201);
    }

    /**
     * @param  class-string<Model>  $modelClass
     * @param  class-string<\Illuminate\Http\Resources\Json\JsonResource>  $resourceClass
     * @param  array<string, mixed>  $data
     */
    private function updateResource(
        Request $request,
        int $id,
        string $modelClass,
        string $resourceClass,
        string $label,
        array $data,
    ): JsonResponse {
        $record = $modelClass::find($id);

        if (! $record) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        $updates = $this->trimStrings($data);

        if ($updates !== []) {
            $record->update($updates);
        }

        ActivityLogger::log(
            $request->user(),
            'content_updated',
            'Community',
            "Updated {$label} #{$record->id}.",
        );

        return response()->json([
            'data' => new $resourceClass($record->fresh()),
            'message' => ucfirst($label).' updated.',
        ], 200);
    }

    /**
     * @param  class-string<Model>  $modelClass
     */
    private function deleteResource(Request $request, int $id, string $modelClass, string $label): JsonResponse
    {
        $record = $modelClass::find($id);

        if (! $record) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        $record->delete();

        ActivityLogger::log(
            $request->user(),
            'content_deleted',
            'Community',
            "Deleted {$label} #{$id}.",
        );

        return response()->json([
            'data' => ['id' => $id],
            'message' => 'Deleted.',
        ], 200);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function trimStrings(array $data): array
    {
        return array_map(
            function ($value) {
                if (is_string($value)) {
                    return trim($value);
                }

                if (is_array($value)) {
                    return array_values(array_map(
                        fn ($item) => is_string($item) ? trim($item) : $item,
                        $value,
                    ));
                }

                return $value;
            },
            $data,
        );
    }
}
