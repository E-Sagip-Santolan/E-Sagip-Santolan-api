<?php

namespace App\Http\Controllers;

use App\Http\Requests\ListActivityLogsRequest;
use App\Http\Resources\ActivityLogResource;
use App\Models\ActivityLog;
use App\Models\User;
use App\Services\CsvExporter;
use Carbon\Carbon;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ActivityLogController extends Controller
{
    public function __construct(
        private readonly CsvExporter $csvExporter,
    ) {}

    public function index(ListActivityLogsRequest $request): JsonResponse
    {
        $filters = $request->validated();
        $logs = $this->filteredQuery($filters)
            ->paginate(20, ['*'], 'page', (int) ($filters['page'] ?? 1));

        return response()->json([
            'data' => ActivityLogResource::collection($logs->items()),
            'meta' => [
                'page' => $logs->currentPage(),
                'per_page' => $logs->perPage(),
                'total' => $logs->total(),
                'last_page' => $logs->lastPage(),
            ],
            'message' => 'OK',
        ]);
    }

    public function exportCsv(ListActivityLogsRequest $request): StreamedResponse
    {
        $filters = $request->validated();
        $logs = $this->filteredQuery($filters)->get();
        $rows = $logs->map(fn (ActivityLog $log): array => [
            $log->created_at->copy()->setTimezone('Asia/Manila')->toIso8601String(),
            $log->user?->name,
            $log->action,
            $log->module,
            $log->details,
            $log->ip_address,
        ]);
        $admin = $request->user();

        if (! $admin instanceof User) {
            throw new AuthenticationException;
        }

        ActivityLog::record(
            $admin->id,
            'report_exported',
            'Reports',
            'Exported activity logs CSV.',
            $request->ip(),
        );

        return $this->csvExporter->download(
            'activity-logs.csv',
            ['created_at', 'user_name', 'action', 'module', 'details', 'ip_address'],
            $rows,
        );
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<ActivityLog>
     */
    private function filteredQuery(array $filters): Builder
    {
        $query = ActivityLog::query()
            ->with('user:id,name');

        if (isset($filters['module']) && trim($filters['module']) !== '') {
            $query->whereRaw('LOWER(activity_logs.module) = ?', [strtolower(trim($filters['module']))]);
        }

        if (isset($filters['search']) && trim($filters['search']) !== '') {
            $term = '%'.strtolower(trim($filters['search'])).'%';
            $query->where(function (Builder $query) use ($term): void {
                $query->whereRaw('LOWER(activity_logs.action) LIKE ?', [$term])
                    ->orWhereRaw("LOWER(COALESCE(activity_logs.details, '')) LIKE ?", [$term]);
            });
        }

        if (isset($filters['date_from'])) {
            $start = Carbon::parse($filters['date_from'], 'Asia/Manila')->startOfDay()->utc();
            $query->where('activity_logs.created_at', '>=', $start);
        }

        if (isset($filters['date_to'])) {
            $end = Carbon::parse($filters['date_to'], 'Asia/Manila')->endOfDay()->utc();
            $query->where('activity_logs.created_at', '<=', $end);
        }

        if (isset($filters['year'])) {
            $query->whereYear('activity_logs.created_at', (int) $filters['year']);
        }

        return $query
            ->orderByDesc('activity_logs.created_at')
            ->orderByDesc('activity_logs.id');
    }
}
