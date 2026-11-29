<?php

namespace App\Http\Controllers;

use App\Http\Requests\CheckinRequest;
use App\Models\Attendance;
use App\Models\Operation;
use App\Models\User;
use App\Services\ActivityLogger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AttendanceController extends Controller
{
    /**
     * Check in an approved, signed-up volunteer using the operation's 6-digit code.
     */
    public function checkin(CheckinRequest $request, int $id): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $code = (string) $request->validated('code');

        return DB::transaction(function () use ($user, $id, $code): JsonResponse {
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

            if ($signup->attendance()->lockForUpdate()->exists()) {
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

            $attendance = $signup->attendance()->create([
                'checkin_at' => now(),
                'status' => Attendance::STATUS_PENDING,
                'source' => Attendance::SOURCE_APP,
            ]);

            ActivityLogger::log(
                $user,
                'attendance_checkin',
                'Attendance',
                "Checked in for operation #{$operation->id}.",
            );

            return response()->json([
                'data' => [
                    'id' => $attendance->id,
                    'signup_id' => $attendance->signup_id,
                    'operation_id' => $operation->id,
                    'checkin_at' => $attendance->checkin_at?->setTimezone('Asia/Manila')->toIso8601String(),
                    'checkout_at' => null,
                    'status' => $attendance->status,
                    'source' => $attendance->source,
                ],
                'message' => 'Checked in successfully.',
            ], 201);
        });
    }

    /**
     * Check out a volunteer who has an open check-in for the operation.
     */
    public function checkout(Request $request, int $id): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        return DB::transaction(function () use ($user, $id): JsonResponse {
            $operation = Operation::query()->lockForUpdate()->find($id);

            if (! $operation) {
                return response()->json(['message' => 'Not found.'], 404);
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
                return response()->json([
                    'message' => 'You have already checked out.',
                ], 409);
            }

            $attendance->checkout_at = now();
            $attendance->save();

            ActivityLogger::log(
                $user,
                'attendance_checkout',
                'Attendance',
                "Checked out of operation #{$operation->id}.",
            );

            return response()->json([
                'data' => [
                    'id' => $attendance->id,
                    'signup_id' => $attendance->signup_id,
                    'operation_id' => $operation->id,
                    'checkin_at' => $attendance->checkin_at?->setTimezone('Asia/Manila')->toIso8601String(),
                    'checkout_at' => $attendance->checkout_at?->setTimezone('Asia/Manila')->toIso8601String(),
                    'status' => $attendance->status,
                    'source' => $attendance->source,
                    'hours' => $attendance->hours(),
                ],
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

        $formatted = $records->map(fn (Attendance $record) => [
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
        ])->values();

        return response()->json([
            'data' => [
                'records' => $formatted,
                'total_hours' => $totalHours,
            ],
            'message' => 'OK',
        ], 200);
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
