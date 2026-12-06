<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Attendance;
use App\Models\Operation;
use App\Models\User;
use App\Services\CsvExporter;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportController extends Controller
{
    public function __construct(
        private readonly CsvExporter $csvExporter,
    ) {}

    public function operations(Request $request): JsonResponse
    {
        $operations = Operation::query()
            ->withCount(['activeSignups as signed_up'])
            ->orderByDesc('starts_at')
            ->orderByDesc('id')
            ->get();

        $data = $operations->map(function (Operation $operation): array {
            $signedUp = (int) $operation->signed_up;
            $capacity = (int) $operation->volunteer_slots;

            return [
                'id' => $operation->id,
                'title' => $operation->title,
                'status' => $operation->status,
                'display_status' => $operation->displayStatus(),
                'signed_up' => $signedUp,
                'capacity' => $capacity,
                'fill_rate' => $capacity > 0
                    ? round(($signedUp / $capacity) * 100, 1)
                    : 0,
            ];
        });

        return response()->json([
            'data' => $data,
            'message' => 'OK',
        ]);
    }

    public function rosterCsv(Request $request): StreamedResponse
    {
        $admin = $this->authenticatedAdmin($request);
        $volunteers = User::query()
            ->where('role', User::ROLE_VOLUNTEER)
            ->where('status', User::STATUS_APPROVED)
            ->where('is_active', true)
            ->whereNull('archived_at')
            ->whereNull('deleted_at')
            ->with([
                'volunteerProfile:id,user_id,contact_number,address_area,availability,training',
                'skills:id,name',
            ])
            ->orderBy('name')
            ->get(['id', 'name', 'email']);

        $rows = $volunteers->map(function (User $volunteer): array {
            $profile = $volunteer->volunteerProfile;

            return [
                $volunteer->name,
                $volunteer->email,
                $profile?->contact_number,
                $profile?->address_area,
                $profile?->availability,
                $volunteer->skills->pluck('name')->implode('; '),
                $profile?->training,
            ];
        });

        ActivityLog::record(
            $admin->id,
            'report_exported',
            'Reports',
            'Exported volunteer roster CSV.',
            $request->ip(),
        );

        return $this->csvExporter->download(
            'volunteer-roster.csv',
            ['name', 'email', 'contact_number', 'address_area', 'availability', 'skills', 'training'],
            $rows,
        );
    }

    public function operationsCsv(Request $request): StreamedResponse
    {
        $admin = $this->authenticatedAdmin($request);
        $operations = Operation::query()
            ->withCount(['activeSignups as signed_up_count'])
            ->withCount([
                'attendance as confirmed_attendance_count' => fn (Builder $query) => $query
                    ->where('attendance.status', Attendance::STATUS_CONFIRMED),
            ])
            ->orderByDesc('starts_at')
            ->orderByDesc('id')
            ->get();

        $rows = $operations->map(function (Operation $operation): array {
            $signedUp = (int) $operation->signed_up_count;
            $capacity = (int) $operation->volunteer_slots;
            $fillRate = $capacity > 0 ? round(($signedUp / $capacity) * 100, 1) : 0;
            $formattedFillRate = rtrim(rtrim(number_format($fillRate, 1, '.', ''), '0'), '.').'%';

            return [
                $operation->title,
                $operation->location,
                $operation->starts_at->copy()->setTimezone('Asia/Manila')->toIso8601String(),
                $operation->displayStatus(),
                $capacity,
                $signedUp,
                (int) $operation->confirmed_attendance_count,
                $formattedFillRate,
            ];
        });

        ActivityLog::record(
            $admin->id,
            'report_exported',
            'Reports',
            'Exported operations report CSV.',
            $request->ip(),
        );

        return $this->csvExporter->download(
            'operations-report.csv',
            ['title', 'location', 'starts_at', 'status', 'slots', 'signed_up', 'confirmed_attendance', 'fill_rate'],
            $rows,
        );
    }

    private function authenticatedAdmin(Request $request): User
    {
        $admin = $request->user();

        if (! $admin instanceof User) {
            throw new AuthenticationException;
        }

        return $admin;
    }
}
