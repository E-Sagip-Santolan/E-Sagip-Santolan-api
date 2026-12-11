<?php

namespace App\Http\Controllers;

use App\Http\Resources\NotificationResource;
use App\Models\User;
use App\Models\UserNotification;
use App\Http\Requests\BroadcastNotificationRequest;
use App\Http\Resources\NotificationResource;
use App\Models\ActivityLog;
use App\Models\User;
use App\Models\UserNotification;
use App\Models\VolunteerProfile;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $validated = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);

        $perPage = (int) ($validated['per_page'] ?? 20);

        $notifications = UserNotification::query()
            ->where('user_id', $user->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage);

        $unreadCount = UserNotification::query()
            ->where('user_id', $user->id)
            ->whereNull('read_at')
            ->count();

        return response()->json([
            'data' => NotificationResource::collection($notifications->items()),
            'message' => 'OK',
            'meta' => [
                'page' => $notifications->currentPage(),
                'per_page' => $notifications->perPage(),
                'total' => $notifications->total(),
                'last_page' => $notifications->lastPage(),
                'unread_count' => $unreadCount,
            ],
        ]);
    }

    public function markRead(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $notification = UserNotification::query()
            ->where('user_id', $user->id)
            ->find($id);

        if (! $notification) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        if ($notification->read_at === null) {
            $notification->forceFill(['read_at' => now()])->save();
        }

        return response()->json([
            'data' => new NotificationResource($notification),
            'message' => 'Notification marked as read.',
        ]);
    }

    public function markAllRead(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $updated = UserNotification::query()
            ->where('user_id', $user->id)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        return response()->json([
            'data' => ['marked_read' => (int) $updated],
            'message' => 'All notifications marked as read.',
        ]);
    }

    public function broadcast(BroadcastNotificationRequest $request): JsonResponse
    {
        $admin = $request->user();
        if (! $admin instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $data = $request->validated();
        $skillId = $data['skill_id'] ?? null;
        $zoneCode = $data['zone_code'] ?? null;
        $onlyAvailable = (bool) ($data['only_available'] ?? false);

        $zoneName = null;
        if (is_string($zoneCode) && $zoneCode !== '') {
            foreach ((array) config('zones.santolan', []) as $zone) {
                if (($zone['code'] ?? null) === $zoneCode) {
                    $zoneName = (string) $zone['name'];
                    break;
                }
            }
        }

        $volunteerIds = User::query()
            ->where('role', User::ROLE_VOLUNTEER)
            ->where('status', User::STATUS_APPROVED)
            ->where('is_active', true)
            ->whereNull('archived_at')
            ->whereNull('deleted_at')
            ->when($skillId !== null, function (Builder $q) use ($skillId): void {
                $q->whereHas('skills', fn (Builder $s) => $s->where('skills.id', (int) $skillId));
            })
            ->when($onlyAvailable, function (Builder $q): void {
                $q->whereHas('volunteerProfile', fn (Builder $p) => $p->where('availability', VolunteerProfile::AVAILABILITY_AVAILABLE));
            })
            ->when($zoneCode !== null, function (Builder $q) use ($zoneCode, $zoneName): void {
                $q->whereHas('volunteerProfile', function (Builder $p) use ($zoneCode, $zoneName): void {
                    $p->where(function (Builder $match) use ($zoneCode, $zoneName): void {
                        $match->whereRaw('LOWER(address_area) LIKE ?', ['%'.strtolower($zoneCode).'%']);
                        if ($zoneName !== null) {
                            $match->orWhereRaw('LOWER(address_area) LIKE ?', ['%'.strtolower($zoneName).'%']);
                        }
                    });
                });
            })
            ->pluck('id')
            ->all();

        $now = now();
        $rows = array_map(static fn (int $volunteerId): array => [
            'user_id' => $volunteerId,
            'type' => UserNotification::TYPE_READINESS_PRE_ALERT,
            'title' => trim($data['title']),
            'body' => trim($data['body']),
            'bullets' => json_encode([]),
            'created_at' => $now,
        ], $volunteerIds);

        if ($rows !== []) {
            foreach (array_chunk($rows, 200) as $chunk) {
                UserNotification::query()->insert($chunk);
            }
        }

        ActivityLog::record(
            $admin->id,
            'notification_broadcast',
            'notifications',
            sprintf('Broadcast pre-alert "%s" to %d volunteer(s).', trim($data['title']), count($volunteerIds)),
            $request->ip(),
        );

        return response()->json([
            'data' => [
                'recipients_count' => count($volunteerIds),
            ],
            'message' => 'Pre-alert broadcast sent.',
        ], 201);
    }
}
