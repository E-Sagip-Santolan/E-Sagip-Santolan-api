<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;

class ZoneController extends Controller
{
    /**
     * Return predefined Barangay Santolan zones with static map coordinates.
     */
    public function index(): JsonResponse
    {
        $zones = array_values((array) config('zones.santolan', []));

        return response()->json([
            'data' => $zones,
            'message' => 'OK',
        ], 200)->header('Cache-Control', 'public, max-age=3600');
    }
}
