<?php

namespace App\Http\Controllers;

use App\Http\Requests\CheckinRequest;
use App\Http\Requests\CheckoutRequest;
use App\Models\Attendance;
use App\Models\Operation;
use App\Models\User;
use App\Services\ActivityLogger;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AttendanceController extends Controller
{
    /**
     * Check in an approved, signed-up volunteer using the operation's 6-digit code,
     * supporting both live check-in and delayed offline sync.
     */
    public function checkin(CheckinRequest $request, int $id): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $code = (string) $request->validated('code');
        $recordedOffline = $request->boolean('recorded_offline');
        $clientRecordedAt = $recordedOffline
            ? Carbon::parse((string) $request->validated('client_recorded_at'))->utc()->startOfSecond()
            : null;

        return DB::transaction(function () use ($user, $id, $code, $recordedOffline, $clientRecordedAt): JsonResponse {
            $operation = Operation::query()->lockForUpdate()->find($id);

            if (! $operation) {
                return response()->json(['message' => 'Not found.'], 404);
            }

            if ($operation->status !== Operation::STATUS_SCHEDULED) {
                return response()->json([
                    'message' => 'Check-in is only open for scheduled operations.',
                ], 409);
            }

            if ($operation->starts_at->isFuture()) {
                return response()->json([
                    'message' => 'Check-in has not opened yet.',
                ], 409);
            }

            $signup = $operation->activeSignups()
                ->where('user_id', $user->id)
                ->first();

            if (! $signup) {
                return response()->json([
                    'message' => 'You are not signed up for this operation.',
                ], 409);
            }

            $existing = $signup->attendance()->lockForUpdate()->first();

            if ($existing) {
                // Allow idempotent mobile retries when the exact same offline check-in was already saved.
                if ($recordedOffline
                    && $existing->recorded_offline
                    && $clientRecordedAt !== null
                    && $existing->client_recorded_at?->copy()->startOfSecond()->equalTo($clientRecordedAt)
                    && is_string($operation->checkin_code)
                    && hash_equals($operation->checkin_code, $code)) {
                    return response()->json([
                        'data' => $this->attendancePayload($existing, $operation->id),
                        'message' => 'Check-in already synced.',
                    ], 200);
                }

                return response()->json([
                    'message' => 'You already checked in.',
                ], 409);
            }

            if (! is_string($operation->checkin_code) || ! hash_equals($operation->checkin_code, $code)) {
                return response()->json([
                    'message' => 'The given data was invalid.',
                    'errors' => [
                        'code' => ['That code is not correct.'],
                    ],
                ], 422);
            }

            if ($clientRecordedAt !== null && $clientRecordedAt->lessThan($operation->starts_at)) {
                return response()->json([
                    'message' => 'The given data was invalid.',
                    'errors' => [
                        'client_recorded_at' => ['Offline check-in time cannot be before the operation start time.'],
                    ],
                ], 422);
            }

            $attendance = $signup->attendance()->create([
                'checkin_at' => $clientRecordedAt ?? now(),
                'status' => Attendance::STATUS_PENDING,
                'source' => Attendance::SOURCE_APP,
                'recorded_offline' => $recordedOffline,
                'client_recorded_at' => $clientRecordedAt,
                'synced_at' => $recordedOffline ? now() : null,
            ]);

            ActivityLogger::log(
                $user,
                'attendance_checkin',
                'Attendance',
                $recordedOffline
                    ? "Checked in for operation #{$operation->id} (offline sync)."
                    : "Checked in for operation #{$operation->id}.",
            );

            return response()->json([
                'data' => $this->attendancePayload($attendance, $operation->id),
                'message' => 'Checked in successfully.',
            ], 201);
        });
    }

    /**
     * Check out a volunteer who has an open check-in, supporting live and offline sync.
     */
    public function checkout(CheckoutRequest $request, int $id): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $recordedOffline = $request->boolean('recorded_offline');
        $clientCheckoutAt = $recordedOffline
            ? Carbon::parse((string) $request->validated('client_checkout_at'))->utc()->startOfSecond()
            : null;

        return DB::transaction(function () use ($user, $id, $recordedOffline, $clientCheckoutAt): JsonResponse {
            $operation = Operation::query()->lockForUpdate()->find($id);

            if (! $operation) {
                return response()->json(['message' => 'Not found.'], 404);
            }

            if ($operation->isArchived()) {
                return response()->json([
                    'message' => 'Cannot check out of an archived operation.',
                ], 409);
            }

            if ($operation->status === Operation::STATUS_CANCELLED) {
                return response()->json([
                    'message' => 'Cannot check out of a cancelled operation.',
                ], 409);
            }

            $signup = $operation->activeSignups()
                ->where('user_id', $user->id)
                ->first();

            $attendance = $signup
                ? $signup->attendance()->lockForUpdate()->first()
                : null;

            if (! $attendance) {
                return response()->json(['message' => 'Not found.'], 404);
            }

            if (! $attendance->checkin_at) {
                return response()->json([
                    'message' => 'You have not checked in yet.',
                ], 409);
            }

            if ($attendance->checkout_at !== null) {
                if ($recordedOffline
                    && $clientCheckoutAt !== null
                    && $attendance->client_checkout_at?->copy()->startOfSecond()->equalTo($clientCheckoutAt)) {
                    return response()->json([
                        'data' => $this->attendancePayload($attendance, $operation->id, includeHours: true),
                        'message' => 'Check-out already synced.',
                    ], 200);
                }

                return response()->json([
                    'message' => 'You have already checked out.',
                ], 409);
            }

            $effectiveCheckoutAt = $clientCheckoutAt ?? now();

            if ($clientCheckoutAt !== null && ! $effectiveCheckoutAt->greaterThan($attendance->checkin_at)) {
                return response()->json([
                    'message' => 'The given data was invalid.',
                    'errors' => [
                        'client_checkout_at' => ['Offline check-out time must be after check-in time.'],
                    ],
                ], 422);
            }

            // Guard live check-out if a forward-skewed offline check-in timestamp has not passed yet.
            if ($clientCheckoutAt === null && ! $effectiveCheckoutAt->greaterThan($attendance->checkin_at)) {
                return response()->json([
                    'message' => 'Check-out time cannot be earlier than your recorded check-in time.',
                ], 409);
            }

            $attendance->checkout_at = $effectiveCheckoutAt;

            if ($recordedOffline) {
                $attendance->recorded_offline = true;
                $attendance->client_checkout_at = $clientCheckoutAt;
                $attendance->synced_at = now();
            }

            $attendance->save();

            ActivityLogger::log(
                $user,
                'attendance_checkout',
                'Attendance',
                $recordedOffline
                    ? "Checked out of operation #{$operation->id} (offline sync)."
                    : "Checked out of operation #{$operation->id}.",
            );

            return response()->json([
                'data' => $this->attendancePayload($attendance, $operation->id, includeHours: true),
                'message' => 'Checked out successfully.',
            ], 200);
        });
    }

    /**
     * Return the authenticated volunteer's attendance records and confirmed total hours.
     */
    public function history(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $records = Attendance::query()
            ->with(['signup.operation'])
            ->whereHas('signup', fn (Builder $signups) => $signups->where('user_id', $user->id))
            ->orderByDesc('id')
            ->get();

        $totalHours = $this->confirmedTotalHours($user, $records);

        $formatted = $records->map(fn (Attendance $record) => array_merge([
            'id' => $record->id,
            'operation_id' => $record->signup->operation_id,
            'operation_title' => $record->signup->operation->title,
            'operation_starts_at' => $record->signup->operation->starts_at
                ?->setTimezone('Asia/Manila')
                ->toIso8601String(),
            'checkin_at' => $record->checkin_at?->setTimezone('Asia/Manila')->toIso8601String(),
            'checkout_at' => $record->checkout_at?->setTimezone('Asia/Manila')->toIso8601String(),
            'status' => $record->status,
            'source' => $record->source,
            'hours' => $record->hours(),
        ], $record->offlineMetadata()))->values();

        return response()->json([
            'data' => [
                'records' => $formatted,
                'total_hours' => $totalHours,
            ],
            'message' => 'OK',
        ], 200);
    }

    /**
     * Format a consistent attendance payload for check-in and check-out responses.
     *
     * @return array<string, mixed>
     */
    private function attendancePayload(Attendance $attendance, int $operationId, bool $includeHours = false): array
    {
        $payload = [
            'id' => $attendance->id,
            'signup_id' => $attendance->signup_id,
            'operation_id' => $operationId,
            'checkin_at' => $attendance->checkin_at?->setTimezone('Asia/Manila')->toIso8601String(),
            'checkout_at' => $attendance->checkout_at?->setTimezone('Asia/Manila')->toIso8601String(),
            'status' => $attendance->status,
            'source' => $attendance->source,
        ];

        if ($includeHours) {
            $payload['hours'] = $attendance->hours();
        }

        return array_merge($payload, $attendance->offlineMetadata());
    }

    /**
     * Sum confirmed hours using PostgreSQL epoch extraction in Postgres and model math in SQLite tests.
     *
     * @param  \Illuminate\Support\Collection<int, Attendance>  $records
     */
    private function confirmedTotalHours(User $user, $records): float
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            $total = Attendance::query()
                ->whereHas('signup', fn (Builder $signups) => $signups->where('user_id', $user->id))
                ->where('status', Attendance::STATUS_CONFIRMED)
                ->whereNotNull('checkin_at')
                ->whereNotNull('checkout_at')
                ->whereColumn('checkout_at', '>', 'checkin_at')
                ->selectRaw('COALESCE(SUM(EXTRACT(EPOCH FROM (checkout_at - checkin_at)) / 3600), 0) as total')
                ->value('total');

            return round((float) $total, 2);
        }

        return round((float) $records->sum(fn (Attendance $record) => $record->hours()), 2);
    }
}
