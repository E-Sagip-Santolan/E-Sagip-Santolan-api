<?php

namespace App\Http\Controllers;

use App\Http\Resources\SkillResource;
use App\Models\Skill;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

class SkillController extends Controller
{
    /**
     * Return all available skills for registration and profile editing.
     */
    public function index(): JsonResponse
    {
        $skills = Cache::remember(
            Skill::CACHE_KEY,
            3600,
            fn () => Skill::orderBy('id')->get(),
        );

        return response()->json([
            'data' => SkillResource::collection($skills),
            'message' => 'OK',
        ], 200)->header('Cache-Control', 'public, max-age=3600');
    }
}
