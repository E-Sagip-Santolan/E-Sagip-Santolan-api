<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Attendance;
use App\Models\User;
use App\Models\VolunteerCertificate;
use App\Services\CertificateSigner;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class VolunteerCertificateController extends Controller
{
    /**
     * Return the approved volunteer's digital ID card data and confirmed service summary.
     */
    public function digitalId(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $user->loadMissing('volunteerProfile');
        [$totalHours, $operationsCount] = $this->confirmedSummary($user);

        $latest = VolunteerCertificate::query()
            ->where('user_id', $user->id)
            ->orderByDesc('issued_at')
            ->orderByDesc('id')
            ->first();

        return response()->json([
            'data' => [
                'id_number' => self::idNumber($user),
                'name' => $user->name,
                'status' => $user->status,
                'address_area' => $user->volunteerProfile?->address_area,
                'member_since' => $user->approved_at?->setTimezone('Asia/Manila')->toDateString()
                    ?? $user->created_at?->setTimezone('Asia/Manila')->toDateString(),
                'total_hours' => $totalHours,
                'operations_count' => $operationsCount,
                'latest_certificate_code' => $latest?->code,
                'verify_path' => $latest ? '/api/verify/certificates/'.$latest->code : null,
            ],
            'message' => 'OK',
        ], 200);
    }

    /**
     * List the authenticated volunteer's issued certificates.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $certificates = VolunteerCertificate::query()
            ->where('user_id', $user->id)
            ->orderByDesc('issued_at')
            ->orderByDesc('id')
            ->get();

        return response()->json([
            'data' => $certificates->map(fn (VolunteerCertificate $certificate) => $this->ownerPayload($certificate, $user))->values(),
            'message' => 'OK',
        ], 200);
    }

    /**
     * Issue a signed certificate from the volunteer's currently confirmed hours.
     */
    public function store(Request $request, CertificateSigner $signer): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        [$totalHours, $operationsCount] = $this->confirmedSummary($user);

        if ($totalHours <= 0 || $operationsCount < 1) {
            return response()->json([
                'message' => 'You need at least one admin-confirmed operation with recorded hours to get a certificate.',
            ], 422);
        }

        $existing = VolunteerCertificate::query()
            ->where('user_id', $user->id)
            ->where('total_hours', number_format($totalHours, 2, '.', ''))
            ->where('operations_count', $operationsCount)
            ->orderByDesc('id')
            ->first();

        if ($existing) {
            return response()->json([
                'data' => $this->ownerPayload($existing, $user),
                'message' => 'Your certificate is already up to date.',
            ], 200);
        }

        $issuedAt = now()->startOfSecond();
        $code = $this->generateUniqueCode();

        $certificate = VolunteerCertificate::create([
            'user_id' => $user->id,
            'code' => $code,
            'total_hours' => number_format($totalHours, 2, '.', ''),
            'operations_count' => $operationsCount,
            'issued_at' => $issuedAt,
            'hmac_signature' => $signer->sign($code, $user->id, $totalHours, $operationsCount, $issuedAt),
        ]);

        ActivityLog::record(
            $user->id,
            'certificate_issued',
            'Certificates',
            "certificate_id={$certificate->id}",
            $request->ip(),
        );

        return response()->json([
            'data' => $this->ownerPayload($certificate, $user),
            'message' => 'Certificate issued.',
        ], 201);
    }

    /**
     * Public verification of a certificate code. Exposes only a masked name and service totals.
     */
    public function verify(string $code): JsonResponse
    {
        $certificate = VolunteerCertificate::query()
            ->with('user')
            ->where('code', strtoupper($code))
            ->first();

        if (! $certificate) {
            return response()->json([
                'data' => ['valid' => false],
                'message' => 'Certificate not found.',
            ], 404);
        }

        if (! $certificate->hasValidSignature()) {
            return response()->json([
                'data' => ['valid' => false, 'code' => $certificate->code],
                'message' => 'Certificate failed signature verification.',
            ], 200);
        }

        return response()->json([
            'data' => [
                'valid' => true,
                'code' => $certificate->code,
                'volunteer_name' => self::maskedName($certificate->user?->name),
                'total_hours' => $certificate->total_hours,
                'operations_count' => $certificate->operations_count,
                'issued_at' => $certificate->issued_at?->setTimezone('Asia/Manila')->toIso8601String(),
                'issuer' => 'Barangay Santolan BDRRMC',
            ],
            'message' => 'Certificate is valid.',
        ], 200);
    }

    /**
     * @return array<string, mixed>
     */
    private function ownerPayload(VolunteerCertificate $certificate, User $user): array
    {
        return [
            'id' => $certificate->id,
            'code' => $certificate->code,
            'volunteer_name' => $user->name,
            'id_number' => self::idNumber($user),
            'total_hours' => $certificate->total_hours,
            'operations_count' => $certificate->operations_count,
            'issued_at' => $certificate->issued_at?->setTimezone('Asia/Manila')->toIso8601String(),
            'verify_path' => '/api/verify/certificates/'.$certificate->code,
        ];
    }

    /**
     * Sum confirmed attendance hours and count distinct operations that contributed hours.
     *
     * @return array{0: float, 1: int}
     */
    private function confirmedSummary(User $user): array
    {
        $records = Attendance::query()
            ->where('status', Attendance::STATUS_CONFIRMED)
            ->whereHas('signup', fn (Builder $signups) => $signups->where('user_id', $user->id))
            ->with('signup')
            ->get();

        $total = 0.0;
        $operationIds = [];

        foreach ($records as $record) {
            $hours = $record->hours();

            if ($hours > 0) {
                $total += $hours;
                $operationIds[$record->signup->operation_id] = true;
            }
        }

        return [round($total, 2), count($operationIds)];
    }

    private function generateUniqueCode(): string
    {
        do {
            $code = strtoupper(Str::random(12));
        } while (VolunteerCertificate::query()->where('code', $code)->exists());

        return $code;
    }

    private static function idNumber(User $user): string
    {
        return 'ESG-'.str_pad((string) $user->id, 6, '0', STR_PAD_LEFT);
    }

    /**
     * Mask a full name to "First L." so the public verification page exposes minimal personal data.
     */
    private static function maskedName(?string $name): string
    {
        $parts = preg_split('/\s+/', trim((string) $name), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if (count($parts) === 0) {
            return 'Volunteer';
        }

        if (count($parts) === 1) {
            return $parts[0];
        }

        return $parts[0].' '.mb_strtoupper(mb_substr(end($parts), 0, 1)).'.';
    }
}
