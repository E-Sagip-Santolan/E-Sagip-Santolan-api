<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;

class InternalCronController extends Controller
{
    /**
     * Trigger the daily RA 10173 retention purge when authenticated via X-Cron-Secret.
     */
    public function purgeExpiredData(Request $request): JsonResponse
    {
        $configuredSecret = trim((string) config('services.cron.secret', ''));
        $providedSecret = trim((string) $request->header('X-Cron-Secret', ''));

        // Fail closed when CRON_SECRET is unconfigured or does not match in constant time.
        if ($configuredSecret === '' || $providedSecret === '' || ! hash_equals($configuredSecret, $providedSecret)) {
            return response()->json(['message' => 'Unauthorized.'], 401);
        }

        $exitCode = Artisan::call('esagip:purge-expired-data');

        return response()->json([
            'data' => [
                'command' => 'esagip:purge-expired-data',
                'exit_code' => $exitCode,
            ],
            'message' => 'Retention purge completed.',
        ], 200);
    }
}
