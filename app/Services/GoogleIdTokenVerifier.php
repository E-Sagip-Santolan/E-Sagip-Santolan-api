<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class GoogleIdTokenVerifier
{
    private const TOKENINFO_URL = 'https://oauth2.googleapis.com/tokeninfo';

    private const VALID_ISSUERS = [
        'https://accounts.google.com',
        'accounts.google.com',
    ];

    /**
     * Verify a Google Sign-In ID token and return normalized identity claims or null if invalid.
     *
     * @return array{google_id: string, email: string, name: string}|null
     */
    public function verify(string $idToken): ?array
    {
        $clientId = trim((string) config('services.google.client_id', ''));
        $trimmedToken = trim($idToken);

        // Fail closed when GOOGLE_CLIENT_ID is not configured.
        if ($clientId === '' || $trimmedToken === '') {
            return null;
        }

        try {
            $response = Http::acceptJson()
                ->timeout(8)
                ->get(self::TOKENINFO_URL, [
                    'id_token' => $trimmedToken,
                ]);
        } catch (Throwable $e) {
            Log::warning('Google token verification request failed.', [
                'exception' => $e::class,
            ]);

            return null;
        }

        if (! $response->successful()) {
            return null;
        }

        $payload = $response->json();

        if (! is_array($payload)) {
            return null;
        }

        $aud = trim((string) ($payload['aud'] ?? ''));
        $iss = trim((string) ($payload['iss'] ?? ''));
        $sub = trim((string) ($payload['sub'] ?? ''));
        $email = strtolower(trim((string) ($payload['email'] ?? '')));
        $verified = $payload['email_verified'] ?? false;
        $exp = $payload['exp'] ?? null;

        $isEmailVerified = $verified === true || $verified === 'true' || $verified === 1 || $verified === '1';

        if (! hash_equals($clientId, $aud)
            || ! in_array($iss, self::VALID_ISSUERS, true)
            || $sub === ''
            || $email === ''
            || filter_var($email, FILTER_VALIDATE_EMAIL) === false
            || ! $isEmailVerified) {
            return null;
        }

        if (is_numeric($exp) && (int) $exp <= now()->getTimestamp()) {
            return null;
        }

        $name = trim((string) ($payload['name'] ?? ''));

        return [
            'google_id' => $sub,
            'email' => $email,
            'name' => $name !== '' ? $name : explode('@', $email)[0],
        ];
    }
}
