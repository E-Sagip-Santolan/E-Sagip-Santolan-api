<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SanitizeApiInput
{
    /**
     * Keys that must never be modified (passwords and signed auth tokens).
     *
     * @var array<int, string>
     */
    private const SKIP_KEYS = [
        'password',
        'password_confirmation',
        'current_password',
        'id_token',
        'google_id_token',
    ];

    /**
     * Strip HTML/script tags from incoming /api string fields before validation.
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->is('api/*')) {
            $input = $request->input();

            if (is_array($input) && $input !== []) {
                $request->merge($this->sanitizeArray($input));
            }
        }

        return $next($request);
    }

    /**
     * @param  array<string|int, mixed>  $data
     * @return array<string|int, mixed>
     */
    private function sanitizeArray(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && in_array($key, self::SKIP_KEYS, true)) {
                continue;
            }

            if (is_array($value)) {
                $data[$key] = $this->sanitizeArray($value);
            } elseif (is_string($value)) {
                // Remove <script> / <style> blocks with their contents, then strip remaining HTML tags.
                $cleaned = preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', '', $value) ?? $value;
                $cleaned = trim(strip_tags($cleaned));
                $data[$key] = $cleaned === '' ? null : $cleaned;
            }
        }

        return $data;
    }
}
