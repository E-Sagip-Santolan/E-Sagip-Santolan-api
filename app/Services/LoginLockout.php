<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;

class LoginLockout
{
    private int $maxAttempts;

    private int $lockoutSeconds;

    public function __construct()
    {
        $this->maxAttempts = max(1, (int) config('auth.login_lockout.max_attempts', 5));
        $this->lockoutSeconds = max(60, ((int) config('auth.login_lockout.minutes', 15)) * 60);
    }

    /**
     * Return remaining lockout seconds for this email, or 0 if not currently locked.
     */
    public function secondsRemaining(string $email): int
    {
        $key = $this->lockKey($email);
        $lockedUntil = Cache::get($key);

        if (! is_numeric($lockedUntil)) {
            return 0;
        }

        $remaining = (int) $lockedUntil - now()->getTimestamp();

        if ($remaining <= 0) {
            $this->clear($email);

            return 0;
        }

        return $remaining;
    }

    /**
     * Record a failed password check and return true when the failure threshold triggers a new lock.
     */
    public function recordFailure(string $email): bool
    {
        $nowTs = now()->getTimestamp();
        $attemptKey = $this->attemptKey($email);
        $state = Cache::get($attemptKey);

        $count = (is_array($state) && ($state['expires_at'] ?? 0) > $nowTs)
            ? ((int) ($state['count'] ?? 0)) + 1
            : 1;

        if ($count >= $this->maxAttempts) {
            $lockedUntil = $nowTs + $this->lockoutSeconds;
            Cache::put($this->lockKey($email), $lockedUntil, $this->lockoutSeconds);
            Cache::forget($attemptKey);

            return true;
        }

        Cache::put($attemptKey, [
            'count' => $count,
            'expires_at' => $nowTs + $this->lockoutSeconds,
        ], $this->lockoutSeconds);

        return false;
    }

    /**
     * Clear any failure count or lockout state after a valid sign-in.
     */
    public function clear(string $email): void
    {
        Cache::forget($this->attemptKey($email));
        Cache::forget($this->lockKey($email));
    }

    public function lockoutMinutes(): int
    {
        return (int) ceil($this->lockoutSeconds / 60);
    }

    private function normalizeHash(string $email): string
    {
        return hash('sha256', strtolower(trim($email)));
    }

    private function attemptKey(string $email): string
    {
        return 'login_lockout:attempts:'.$this->normalizeHash($email);
    }

    private function lockKey(string $email): string
    {
        return 'login_lockout:locked:'.$this->normalizeHash($email);
    }
}
