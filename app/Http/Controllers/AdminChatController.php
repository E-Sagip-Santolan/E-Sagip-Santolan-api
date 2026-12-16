<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreAdminChatMessageRequest;
use App\Http\Resources\AdminChatMessageResource;
use App\Models\AdminChatMessage;
use App\Models\User;
use Illuminate\Http\JsonResponse;

class AdminChatController extends Controller
{
    /**
     * List recent internal admin coordinator chat messages.
     */
    public function index(): JsonResponse
    {
        $messages = AdminChatMessage::query()
            ->with('sender:id,name,role')
            ->orderByDesc('id')
            ->limit(50)
            ->get()
            ->reverse()
            ->values();

        return response()->json([
            'data' => AdminChatMessageResource::collection($messages),
            'message' => 'OK',
        ]);
    }

    /**
     * Post a new message to the internal admin coordinator chat.
     */
    public function store(StoreAdminChatMessageRequest $request): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $text = trim((string) $request->validated('message'));
        if ($text === '') {
            return response()->json([
                'message' => 'The given data was invalid.',
                'errors' => [
                    'message' => ['The message field is required.'],
                ],
            ], 422);
        }

        $chat = AdminChatMessage::query()->create([
            'user_id' => $user->id,
            'message' => $text,
        ]);
        $chat->load('sender:id,name,role');

        return response()->json([
            'data' => new AdminChatMessageResource($chat),
            'message' => 'Message sent to admin chat.',
        ], 201);
    }
}
