<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreAdminChatMessageRequest;
use App\Http\Resources\AdminChatMessageResource;
use App\Models\AdminChatMessage;
use App\Models\AdminPermission;
use App\Models\User;
use App\Models\UserNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AdminChatController extends Controller
{
    /**
     * List active administrators and superadmins available for direct messages (PMs).
     */
    public function peers(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $peers = User::query()
            ->whereIn('role', [User::ROLE_ADMIN, User::ROLE_SUPERADMIN])
            ->where('is_active', true)
            ->where('id', '!=', $user->id)
            ->orderBy('name')
            ->get(['id', 'name', 'email', 'role'])
            ->map(static fn (User $peer): array => [
                'id' => $peer->id,
                'name' => $peer->name,
                'email' => $peer->email,
                'role' => $peer->role === User::ROLE_SUPERADMIN ? 'Superadmin' : 'Admin',
            ])
            ->values();

        return response()->json([
            'data' => $peers,
            'message' => 'OK',
        ]);
    }

    /**
     * List recent admin coordinator chat messages for general, announcement, or PM channel.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $validated = $request->validate([
            'channel' => ['sometimes', 'string', Rule::in(AdminChatMessage::CHANNELS)],
            'recipient_id' => ['required_if:channel,dm', 'nullable', 'integer', 'exists:users,id'],
        ]);

        $channel = (string) ($validated['channel'] ?? AdminChatMessage::CHANNEL_GENERAL);
        $recipientId = isset($validated['recipient_id']) ? (int) $validated['recipient_id'] : null;

        $query = AdminChatMessage::query()
            ->with(['sender:id,name,role', 'recipient:id,name'])
            ->where('channel', $channel);

        if ($channel === AdminChatMessage::CHANNEL_DM) {
            if (! $recipientId || $recipientId === $user->id) {
                return response()->json([
                    'message' => 'The given data was invalid.',
                    'errors' => [
                        'recipient_id' => ['Select another administrator to message.'],
                    ],
                ], 422);
            }

            $query->where(function ($q) use ($user, $recipientId): void {
                $q->where(function ($direct) use ($user, $recipientId): void {
                    $direct->where('user_id', $user->id)
                        ->where('recipient_id', $recipientId);
                })->orWhere(function ($reverse) use ($user, $recipientId): void {
                    $reverse->where('user_id', $recipientId)
                        ->where('recipient_id', $user->id);
                });
            });
        }

        $messages = $query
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
     * Post a new message to general, direct message (PM), or announcement channel.
     */
    public function store(StoreAdminChatMessageRequest $request): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $channel = (string) ($request->validated('channel') ?? AdminChatMessage::CHANNEL_GENERAL);

        if ($channel === AdminChatMessage::CHANNEL_ANNOUNCEMENT && ! $this->canPostAnnouncement($user)) {
            return response()->json([
                'message' => 'You do not have access to post admin announcements.',
            ], 403);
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

        $recipientId = null;
        if ($channel === AdminChatMessage::CHANNEL_DM) {
            $recipientId = (int) $request->validated('recipient_id');
            if ($recipientId === $user->id) {
                return response()->json([
                    'message' => 'The given data was invalid.',
                    'errors' => [
                        'recipient_id' => ['You cannot send a direct message to yourself.'],
                    ],
                ], 422);
            }

            $recipient = User::query()->find($recipientId);
            if (! $recipient || ! $recipient->isAdmin(true) || ! $recipient->is_active) {
                return response()->json([
                    'message' => 'The given data was invalid.',
                    'errors' => [
                        'recipient_id' => ['Recipient must be an active administrator or superadmin.'],
                    ],
                ], 422);
            }
        }

        $chat = AdminChatMessage::query()->create([
            'user_id' => $user->id,
            'channel' => $channel,
            'recipient_id' => $recipientId,
            'message' => $text,
        ]);
        $chat->load(['sender:id,name,role', 'recipient:id,name']);

        $this->notifyAdmins($user, $channel, $recipientId, $text);

        $statusMessage = match ($channel) {
            AdminChatMessage::CHANNEL_ANNOUNCEMENT => 'Announcement posted to admin chat.',
            AdminChatMessage::CHANNEL_DM => 'Direct message sent.',
            default => 'Message sent to admin chat.',
        };

        return response()->json([
            'data' => new AdminChatMessageResource($chat),
            'message' => $statusMessage,
        ], 201);
    }

    private function canPostAnnouncement(User $user): bool
    {
        return $user->isSuperadmin()
            || $user->hasPermission(AdminPermission::COMMUNITY_PUBLISHING)
            || $user->hasPermission(AdminPermission::OPERATION_MANAGEMENT);
    }

    private function notifyAdmins(User $sender, string $channel, ?int $recipientId, string $text): void
    {
        $now = now();
        $preview = mb_strlen($text) > 140 ? mb_substr($text, 0, 137).'...' : $text;

        if ($channel === AdminChatMessage::CHANNEL_DM && $recipientId) {
            UserNotification::query()->create([
                'user_id' => $recipientId,
                'type' => 'admin_dm',
                'title' => "Direct message from {$sender->name}",
                'body' => $preview,
                'created_at' => $now,
            ]);

            return;
        }

        if ($channel === AdminChatMessage::CHANNEL_ANNOUNCEMENT) {
            $adminIds = User::query()
                ->whereIn('role', [User::ROLE_ADMIN, User::ROLE_SUPERADMIN])
                ->where('is_active', true)
                ->where('id', '!=', $sender->id)
                ->pluck('id');

            foreach ($adminIds as $adminId) {
                UserNotification::query()->create([
                    'user_id' => $adminId,
                    'type' => 'admin_announcement',
                    'title' => "Announcement from {$sender->name}",
                    'body' => $preview,
                    'created_at' => $now,
                ]);
            }
        }
    }
}
