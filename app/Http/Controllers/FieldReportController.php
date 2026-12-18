<?php

namespace App\Http\Controllers;

use App\Http\Requests\ConvertFieldReportRequest;
use App\Http\Requests\StoreFieldReportRequest;
use App\Http\Requests\TriageFieldReportRequest;
use App\Http\Resources\FieldReportResource;
use App\Http\Resources\OperationDetailResource;
use App\Models\ActivityLog;
use App\Models\FieldReport;
use App\Models\FieldReportUpvote;
use App\Models\Operation;
use App\Models\User;
use App\Models\VolunteerProfile;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class FieldReportController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $filters = $request->validate([
            'hazard_type' => ['sometimes', 'string', Rule::in(Operation::HAZARD_TYPES)],
            'zone_code' => ['sometimes', 'string', Rule::in(Operation::validZoneCodes())],
            'status' => ['sometimes', 'string', Rule::in([
                FieldReport::STATUS_PENDING_REVIEW,
                FieldReport::STATUS_CONVERTED_TO_OPERATION,
            ])],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $query = FieldReport::query()
            ->whereIn('status', [
                FieldReport::STATUS_PENDING_REVIEW,
                FieldReport::STATUS_CONVERTED_TO_OPERATION,
            ])
            ->with('reporter:id,name')
            ->withExists([
                'upvotes as has_upvoted' => fn (Builder $q) => $q->where('user_id', $user->id),
            ])
            ->when(isset($filters['hazard_type']), fn (Builder $q) => $q->where('hazard_type', $filters['hazard_type']))
            ->when(isset($filters['zone_code']), fn (Builder $q) => $q->where('zone_code', $filters['zone_code']))
            ->when(isset($filters['status']), fn (Builder $q) => $q->where('status', $filters['status']))
            ->orderByDesc('upvotes_count')
            ->orderByDesc('id');

        $paginator = $query->paginate(20);

        return response()->json([
            'data' => FieldReportResource::collection($paginator->items()),
            'message' => 'OK',
            'meta' => [
                'page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function adminIndex(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'hazard_type' => ['sometimes', 'string', Rule::in(Operation::HAZARD_TYPES)],
            'zone_code' => ['sometimes', 'string', Rule::in(Operation::validZoneCodes())],
            'status' => ['sometimes', 'string', Rule::in(FieldReport::STATUSES)],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $paginator = FieldReport::query()
            ->with('reporter:id,name')
            ->when(isset($filters['hazard_type']), fn (Builder $q) => $q->where('hazard_type', $filters['hazard_type']))
            ->when(isset($filters['zone_code']), fn (Builder $q) => $q->where('zone_code', $filters['zone_code']))
            ->when(isset($filters['status']), fn (Builder $q) => $q->where('status', $filters['status']))
            ->orderByRaw('CASE WHEN status = ? THEN 0 ELSE 1 END ASC', [FieldReport::STATUS_PENDING_REVIEW])
            ->orderByDesc('upvotes_count')
            ->orderByDesc('id')
            ->paginate(20);

        return response()->json([
            'data' => FieldReportResource::collection($paginator->items()),
            'message' => 'OK',
            'meta' => [
                'page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function store(StoreFieldReportRequest $request): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $data = $request->validated();
        $photo = $request->file('photo');

        $report = FieldReport::create([
            'user_id' => $user->id,
            'title' => trim($data['title']),
            'description' => trim($data['description']),
            'hazard_type' => $data['hazard_type'],
            'zone_code' => $data['zone_code'],
            'location_detail' => isset($data['location_detail']) && trim((string) $data['location_detail']) !== ''
                ? trim((string) $data['location_detail'])
                : null,
            'photo_data' => $photo ? VolunteerProfile::encryptDocumentBinary($photo->get()) : null,
            'photo_mime' => $photo ? ($photo->getMimeType() ?: 'image/jpeg') : null,
            'photo_size' => $photo ? (int) $photo->getSize() : null,
            'status' => FieldReport::STATUS_PENDING_REVIEW,
            'upvotes_count' => 0,
        ]);

        $report->load('reporter:id,name');

        return response()->json([
            'data' => new FieldReportResource($report),
            'message' => 'Field report submitted for BDRRMC review.',
        ], 201);
    }

    public function toggleUpvote(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        return DB::transaction(function () use ($user, $id): JsonResponse {
            $report = FieldReport::query()->lockForUpdate()->find($id);

            if (! $report) {
                return response()->json(['message' => 'Not found.'], 404);
            }

            if (in_array($report->status, [FieldReport::STATUS_REFERRED_LGU, FieldReport::STATUS_OUT_OF_SCOPE], true)) {
                return response()->json([
                    'message' => 'Closed field reports cannot be upvoted.',
                ], 409);
            }

            $existing = FieldReportUpvote::query()
                ->where('field_report_id', $report->id)
                ->where('user_id', $user->id)
                ->first();

            if ($existing) {
                $existing->delete();
                $hasUpvoted = false;
            } else {
                FieldReportUpvote::create([
                    'field_report_id' => $report->id,
                    'user_id' => $user->id,
                    'created_at' => now(),
                ]);
                $hasUpvoted = true;
            }

            $count = FieldReportUpvote::query()
                ->where('field_report_id', $report->id)
                ->count();

            $report->forceFill(['upvotes_count' => $count])->save();
            $report->load('reporter:id,name');
            $report->setAttribute('has_upvoted', $hasUpvoted);

            return response()->json([
                'data' => new FieldReportResource($report),
                'message' => $hasUpvoted ? 'Field report upvoted.' : 'Upvote removed.',
            ]);
        });
    }

    public function photo(Request $request, int $id): Response|JsonResponse
    {
        $report = FieldReport::query()->find($id);

        if (! $report || empty($report->photo_data)) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        $binary = $report->decodePhotoBinary();
        if ($binary === null) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        return response($binary, 200, [
            'Content-Type' => $report->photo_mime ?: 'image/jpeg',
            'Content-Length' => (string) strlen($binary),
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function convert(ConvertFieldReportRequest $request, int $id): JsonResponse
    {
        $admin = $request->user();
        if (! $admin instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $data = $request->validated();

        return DB::transaction(function () use ($request, $admin, $id, $data): JsonResponse {
            $report = FieldReport::query()->lockForUpdate()->find($id);

            if (! $report) {
                return response()->json(['message' => 'Not found.'], 404);
            }

            if ($report->status !== FieldReport::STATUS_PENDING_REVIEW) {
                return response()->json([
                    'message' => 'Only pending field reports can be converted into an operation.',
                ], 409);
            }

            $defaultCategory = $report->hazard_type === Operation::HAZARD_FIRE
                ? Operation::CATEGORY_POST_FIRE_CLEANUP
                : Operation::CATEGORY_POST_FLOOD_DEBRIS;

            $category = $data['category'] ?? $defaultCategory;
            if (! in_array($category, Operation::allowedCategoriesForHazard($report->hazard_type), true)) {
                throw ValidationException::withMessages([
                    'category' => ['The selected category is invalid for the report hazard type.'],
                ]);
            }

            $zoneName = $report->zone()['name'] ?? $report->zone_code;

            $operation = Operation::create([
                'title' => trim((string) ($data['title'] ?? $report->title)),
                'description' => $data['description'] ?? $report->description,
                'location' => trim((string) ($data['location'] ?? ($report->location_detail ? "{$zoneName} ({$report->location_detail})" : $zoneName))),
                'hazard_type' => $report->hazard_type,
                'category' => $category,
                'zone_code' => $report->zone_code,
                'starts_at' => Carbon::parse($data['starts_at'])->utc(),
                'ends_at' => Carbon::parse($data['ends_at'])->utc(),
                'volunteer_slots' => $data['volunteer_slots'],
                'safety_reminder' => trim($data['safety_reminder']),
                'safety_reminder_version' => '1.0',
                'status' => Operation::STATUS_SCHEDULED,
                'checkin_code' => Operation::generateCheckinCode(),
                'created_by' => $admin->id,
            ]);

            if (array_key_exists('skills', $data)) {
                $operation->skills()->sync($data['skills']);
            }

            $report->update([
                'status' => FieldReport::STATUS_CONVERTED_TO_OPERATION,
                'admin_note' => isset($data['admin_note']) ? trim((string) $data['admin_note']) : null,
                'reviewed_by' => $admin->id,
                'reviewed_at' => now(),
                'converted_operation_id' => $operation->id,
            ]);

            ActivityLog::record(
                $admin->id,
                'field_report_converted',
                'operations',
                "Converted field report #{$report->id} into operation #{$operation->id}.",
                $request->ip(),
            );

            $report->load('reporter:id,name');
            $operation->load('skills')->loadCount(['activeSignups as signed_up_count']);

            return response()->json([
                'data' => [
                    'report' => new FieldReportResource($report),
                    'operation' => new OperationDetailResource($operation),
                ],
                'message' => 'Field report converted to operation.',
            ], 201);
        });
    }

    public function triage(TriageFieldReportRequest $request, int $id): JsonResponse
    {
        $admin = $request->user();
        if (! $admin instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $data = $request->validated();

        return DB::transaction(function () use ($request, $admin, $id, $data): JsonResponse {
            $report = FieldReport::query()->lockForUpdate()->find($id);

            if (! $report) {
                return response()->json(['message' => 'Not found.'], 404);
            }

            if ($report->status !== FieldReport::STATUS_PENDING_REVIEW) {
                return response()->json([
                    'message' => 'Only pending field reports can be triaged.',
                ], 409);
            }

            $report->update([
                'status' => $data['status'],
                'admin_note' => isset($data['admin_note']) && trim((string) $data['admin_note']) !== ''
                    ? trim((string) $data['admin_note'])
                    : null,
                'reviewed_by' => $admin->id,
                'reviewed_at' => now(),
            ]);

            ActivityLog::record(
                $admin->id,
                'field_report_triaged',
                'operations',
                "Triaged field report #{$report->id} as {$data['status']}.",
                $request->ip(),
            );

            $report->load('reporter:id,name');

            return response()->json([
                'data' => new FieldReportResource($report),
                'message' => 'Field report updated.',
            ]);
        });
    }
}
