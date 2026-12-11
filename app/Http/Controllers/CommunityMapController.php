<?php

namespace App\Http\Controllers;

use App\Models\EvacuationCenter;
use App\Models\FieldReport;
use App\Models\Operation;
use Illuminate\Http\JsonResponse;

class CommunityMapController extends Controller
{
    /**
     * Return static-coordinate Barangay Santolan zone pins enriched with
     * ongoing/scheduled operations, pending field reports, and evacuation centers.
     */
    public function index(): JsonResponse
    {
        $now = now();

        $activeOperations = Operation::query()
            ->whereNull('archived_at')
            ->where('status', Operation::STATUS_SCHEDULED)
            ->where('ends_at', '>', $now)
            ->whereNotNull('zone_code')
            ->withCount(['activeSignups as signed_up_count'])
            ->get();

        $pendingReports = FieldReport::query()
            ->where('status', FieldReport::STATUS_PENDING_REVIEW)
            ->orderByDesc('upvotes_count')
            ->orderByDesc('id')
            ->get();

        $opsByZone = $activeOperations->groupBy('zone_code');
        $reportsByZone = $pendingReports->groupBy('zone_code');

        $pins = collect((array) config('zones.santolan', []))
            ->map(function (array $zone) use ($opsByZone, $reportsByZone, $now): array {
                $code = (string) ($zone['code'] ?? '');
                $zoneOps = $opsByZone->get($code, collect());
                $zoneReports = $reportsByZone->get($code, collect());

                $ongoing = $zoneOps->filter(static fn (Operation $op): bool => $op->starts_at?->lte($now) ?? false)->values();
                $scheduled = $zoneOps->filter(static fn (Operation $op): bool => $op->starts_at?->gt($now) ?? false)->values();

                $hasHighUpvoteReport = $zoneReports->contains(static fn (FieldReport $r): bool => (int) $r->upvotes_count >= 3);

                $pinColor = 'green';
                if ($ongoing->isNotEmpty() || $hasHighUpvoteReport) {
                    $pinColor = 'red';
                } elseif ($scheduled->isNotEmpty() || $zoneReports->isNotEmpty()) {
                    $pinColor = 'amber';
                }

                return [
                    'zone_code' => $code,
                    'zone_name' => (string) ($zone['name'] ?? $code),
                    'latitude' => (float) ($zone['latitude'] ?? 0),
                    'longitude' => (float) ($zone['longitude'] ?? 0),
                    'pin_color' => $pinColor,
                    'ongoing_operations_count' => $ongoing->count(),
                    'scheduled_operations_count' => $scheduled->count(),
                    'urgent_reports_count' => $zoneReports->count(),
                    'operations' => $zoneOps->map(static fn (Operation $op): array => [
                        'id' => $op->id,
                        'title' => $op->title,
                        'hazard_type' => $op->hazard_type,
                        'category' => $op->category,
                        'display_status' => $op->displayStatus(),
                        'starts_at' => $op->starts_at?->setTimezone('Asia/Manila')->toIso8601String(),
                        'remaining_slots' => max(0, (int) $op->volunteer_slots - (int) $op->signed_up_count),
                    ])->values()->all(),
                    'urgent_reports' => $zoneReports->take(5)->map(static fn (FieldReport $report): array => [
                        'id' => $report->id,
                        'title' => $report->title,
                        'hazard_type' => $report->hazard_type,
                        'upvotes_count' => (int) $report->upvotes_count,
                        'created_at' => $report->created_at?->setTimezone('Asia/Manila')->toIso8601String(),
                    ])->values()->all(),
                ];
            })
            ->values()
            ->all();

        $evacuationCenters = EvacuationCenter::query()
            ->orderBy('name')
            ->get(['id', 'name', 'address', 'status', 'capacity_summary', 'phone_number']);

        return response()->json([
            'data' => [
                'zones' => $pins,
                'evacuation_centers' => $evacuationCenters,
            ],
            'message' => 'OK',
        ]);
    }
}
