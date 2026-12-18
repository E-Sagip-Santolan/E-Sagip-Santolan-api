<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class OpenMeteoClient
{
    private const CACHE_KEY = 'open_meteo:santolan:v1';

    private const CACHE_TTL_SECONDS = 1800;

    private const SANTOLAN_LATITUDE = 14.6143;

    private const SANTOLAN_LONGITUDE = 121.0897;

    /**
     * Fetch a cached 3-day Open-Meteo readiness outlook for Barangay Santolan.
     * Returns null when the upstream weather API is unavailable.
     *
     * @return array<string, mixed>|null
     */
    public function getSantolanSummary(): ?array
    {
        $cached = Cache::get(self::CACHE_KEY);
        if (is_array($cached)) {
            return $cached;
        }

        try {
            $response = Http::acceptJson()
                ->timeout(5)
                ->get('https://api.open-meteo.com/v1/forecast', [
                    'latitude' => self::SANTOLAN_LATITUDE,
                    'longitude' => self::SANTOLAN_LONGITUDE,
                    'current' => 'temperature_2m,precipitation,weather_code',
                    'daily' => 'weather_code,temperature_2m_max,precipitation_sum,precipitation_probability_max',
                    'timezone' => 'Asia/Manila',
                    'forecast_days' => 3,
                ]);
        } catch (Throwable $e) {
            Log::warning('Open-Meteo weather fetch failed.', [
                'exception' => $e::class,
            ]);

            return null;
        }

        if (! $response->successful()) {
            Log::warning('Open-Meteo returned non-success status.', [
                'status' => $response->status(),
            ]);

            return null;
        }

        $json = $response->json();
        if (! is_array($json)) {
            return null;
        }

        $current = is_array($json['current'] ?? null) ? $json['current'] : [];
        $daily = is_array($json['daily'] ?? null) ? $json['daily'] : [];
        $dates = is_array($daily['time'] ?? null) ? $daily['time'] : [];
        $codes = is_array($daily['weather_code'] ?? null) ? $daily['weather_code'] : [];
        $maxTemps = is_array($daily['temperature_2m_max'] ?? null) ? $daily['temperature_2m_max'] : [];
        $precipSums = is_array($daily['precipitation_sum'] ?? null) ? $daily['precipitation_sum'] : [];
        $precipProbs = is_array($daily['precipitation_probability_max'] ?? null) ? $daily['precipitation_probability_max'] : [];

        $forecast = [];
        foreach ($dates as $index => $date) {
            $code = isset($codes[$index]) ? (int) $codes[$index] : null;
            $forecast[] = [
                'date' => (string) $date,
                'weather_code' => $code,
                'condition' => $this->describeWeatherCode($code),
                'temp_max_c' => isset($maxTemps[$index]) ? (float) $maxTemps[$index] : null,
                'precipitation_mm' => isset($precipSums[$index]) ? (float) $precipSums[$index] : null,
                'precipitation_probability_percent' => isset($precipProbs[$index]) ? (int) $precipProbs[$index] : null,
            ];
        }

        $currentCode = isset($current['weather_code']) ? (int) $current['weather_code'] : null;
        $currentPrecip = isset($current['precipitation']) ? (float) $current['precipitation'] : null;
        $maxDailyPrecip = collect($forecast)->pluck('precipitation_mm')->filter(fn ($v) => $v !== null)->max();

        $summary = [
            'source' => 'Open-Meteo',
            'location' => 'Barangay Santolan, Pasig City',
            'latitude' => self::SANTOLAN_LATITUDE,
            'longitude' => self::SANTOLAN_LONGITUDE,
            'readiness_level' => $this->determineReadinessLevel($currentCode, $currentPrecip, $maxDailyPrecip),
            'current' => [
                'temperature_c' => isset($current['temperature_2m']) ? (float) $current['temperature_2m'] : null,
                'precipitation_mm' => $currentPrecip,
                'weather_code' => $currentCode,
                'condition' => $this->describeWeatherCode($currentCode),
            ],
            'daily' => $forecast,
            'fetched_at' => now()->setTimezone('Asia/Manila')->toIso8601String(),
        ];

        Cache::put(self::CACHE_KEY, $summary, self::CACHE_TTL_SECONDS);

        return $summary;
    }

    private function describeWeatherCode(?int $code): string
    {
        if ($code === null) {
            return 'Unknown';
        }

        return match (true) {
            $code === 0 => 'Clear sky',
            in_array($code, [1, 2, 3], true) => 'Partly cloudy',
            in_array($code, [45, 48], true) => 'Foggy',
            in_array($code, [51, 53, 55, 56, 57], true) => 'Drizzle',
            in_array($code, [61, 63, 65, 66, 67, 80, 81, 82], true) => 'Rain showers',
            in_array($code, [95, 96, 99], true) => 'Thunderstorm',
            default => 'Cloudy',
        };
    }

    private function determineReadinessLevel(?int $currentCode, ?float $currentPrecip, mixed $maxDailyPrecip): string
    {
        if (in_array($currentCode, [65, 82, 95, 96, 99], true) || ($currentPrecip ?? 0) >= 10 || ((float) ($maxDailyPrecip ?? 0)) >= 25) {
            return 'elevated';
        }

        if (in_array($currentCode, [51, 53, 55, 61, 63, 80, 81], true) || ((float) ($maxDailyPrecip ?? 0)) >= 5) {
            return 'moderate';
        }

        return 'normal';
    }
}
