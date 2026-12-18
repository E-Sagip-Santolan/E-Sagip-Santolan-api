<?php

namespace App\Services;

use App\Models\VolunteerCertificate;
use Illuminate\Support\Carbon;

class CertificateSigner
{
    /**
     * Build the canonical message that is signed for a certificate.
     */
    public function message(
        string $code,
        int $userId,
        float|string $totalHours,
        int $operationsCount,
        Carbon $issuedAt,
    ): string {
        return implode('|', [
            $code,
            $userId,
            number_format((float) $totalHours, 2, '.', ''),
            $operationsCount,
            $issuedAt->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
        ]);
    }

    /**
     * Sign certificate contents with HMAC-SHA256.
     */
    public function sign(
        string $code,
        int $userId,
        float|string $totalHours,
        int $operationsCount,
        Carbon $issuedAt,
    ): string {
        return hash_hmac(
            'sha256',
            $this->message($code, $userId, $totalHours, $operationsCount, $issuedAt),
            $this->secret(),
        );
    }

    /**
     * Verify a stored certificate signature in constant time.
     */
    public function verify(VolunteerCertificate $certificate): bool
    {
        $expected = $this->sign(
            $certificate->code,
            (int) $certificate->user_id,
            (string) $certificate->total_hours,
            (int) $certificate->operations_count,
            $certificate->issued_at,
        );

        return hash_equals($expected, (string) $certificate->hmac_signature);
    }

    /**
     * Dedicated signing secret, falling back to the application key.
     */
    private function secret(): string
    {
        $secret = (string) config('services.certificates.hmac_secret', '');

        return $secret !== '' ? $secret : (string) config('app.key');
    }
}
