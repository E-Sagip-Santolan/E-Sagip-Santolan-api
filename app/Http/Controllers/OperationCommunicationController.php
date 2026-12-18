<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreOperationMessageRequest;
use App\Http\Requests\StoreOperationUpdateRequest;
use App\Http\Resources\OperationMessageResource;
use App\Http\Resources\OperationUpdateResource;
use App\Models\Operation;
use App\Models\OperationMessage;
use App\Models\OperationUpdate;
use App\Models\Signup;
use App\Models\User;
use App\Models\UserNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class OperationCommunicationController extends Controller
{
    public function indexUpdates(Request $request, int $id): JsonResponse
    {
        $operation = $this->authorizeParticipantOrCoordinator($request, $id);
        if ($operation instanceof JsonResponse) {
            return $operation;
        }

        $updates = OperationUpdate::query()
            ->where('operation_id', $operation->id)
            ->with('author:id,name,role')
            ->orderByDesc('is_pinned')
            ->orderByDesc('id')
            ->get();

        return response()->json([
            'data' => OperationUpdateResource::collection($updates),
            'message' => 'OK',
            'meta' => [
                'is_locked' => $operation->isCommunicationLocked(),
            ],
        ]);
    }

    public function storeUpdate(StoreOperationUpdateRequest $request, int $id): JsonResponse
    {
        $admin = $request->user();
        if (! $admin instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $operation = Operation::query()->find($id);
        if (! $operation) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        if ($operation->isCommunicationLocked()) {
            return response()->json([
                'message' => 'Operation updates are locked because this operation has ended, been cancelled, or been archived.',
            ], 409);
        }

        $data = $request->validated();

        $update = DB::transaction(function () use ($operation, $admin, $data): OperationUpdate {
            $update = OperationUpdate::create([
                'operation_id' => $operation->id,
                'user_id' => $admin->id,
                'title' => trim($data['title']),
                'body' => trim($data['body']),
                'is_pinned' => array_key_exists('is_pinned', $data) ? (bool) $data['is_pinned'] : true,
                'created_at' => now(),
            ]);

            $volunteerIds = $operation->activeSignups()->pluck('user_id')->unique()->all();
            $now = now();
            $rows = array_map(static fn (int $volunteerId): array => [
                'user_id' => $volunteerId,
                'type' => UserNotification::TYPE_OPERATION_UPDATE,
                'title' => "{$operation->title}: {$update->title}",
                'body' => $update->body,
                'bullets' => json_encode([]),
                'created_at' => $now,
            ], $volunteerIds);

            if ($rows !== []) {
                UserNotification::query()->insert($rows);
            }

            return $update;
        });

        $update->load('author:id,name,role');

        return response()->json([
            'data' => new OperationUpdateResource($update),
            'message' => 'Operation update posted.',
        ], 201);
    }

    public function indexMessages(Request $request, int $id): JsonResponse
    {
        $operation = $this->authorizeParticipantOrCoordinator($request, $id);
        if ($operation instanceof JsonResponse) {
            return $operation;
        }

        $validated = $request->validate([
            'after_id' => ['sometimes', 'integer', 'min:0'],
        ]);

        $afterId = (int) ($validated['after_id'] ?? 0);

        $messages = OperationMessage::query()
            ->where('operation_id', $operation->id)
            ->when($afterId > 0, fn ($q) => $q->where('id', '>', $afterId))
            ->with('sender:id,name,role')
            ->orderBy('id')
            ->limit(100)
            ->get();

        return response()->json([
            'data' => OperationMessageResource::collection($messages),
            'message' => 'OK',
            'meta' => [
                'is_locked' => $operation->isCommunicationLocked(),
            ],
        ]);
    }

    public function storeMessage(StoreOperationMessageRequest $request, int $id): JsonResponse
    {
        $operation = $this->authorizeParticipantOrCoordinator($request, $id);
        if ($operation instanceof JsonResponse) {
            return $operation;
        }

        if ($operation->isCommunicationLocked()) {
            return response()->json([
                'message' => 'Operation chat is read-only because this operation has ended, been cancelled, or been archived.',
            ], 409);
        }

        $user = $request->user();
        $message = OperationMessage::create([
            'operation_id' => $operation->id,
            'user_id' => $user->id,
            'body' => trim($request->validated('body')),
            'created_at' => now(),
        ]);

        $message->load('sender:id,name,role');

        return response()->json([
            'data' => new OperationMessageResource($message),
            'message' => 'Message sent.',
        ], 201);
    }

    private function authorizeParticipantOrCoordinator(Request $request, int $operationId): Operation|JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $operation = Operation::query()->find($operationId);
        if (! $operation) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        if ($user->isSuperadmin() || ($user->isAdmin() && $user->is_active && $user->hasPermission('operation_management'))) {
            return $operation;
        }

        if ($user->isApprovedVolunteer()) {
            $isParticipant = $operation->signups()
                ->where('user_id', $user->id)
                ->where('status', Signup::STATUS_SIGNED_UP)
                ->exists();

            if ($isParticipant) {
                return $operation;
            }
        }

        return response()->json([
            'message' => 'You do not have access to this operation chat.',
        ], 403);
    }
}
