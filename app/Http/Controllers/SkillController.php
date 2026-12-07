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
        $skills = Cache::get(Skill::CACHE_KEY);

        if (! is_array($skills)) {
            $skills = SkillResource::collection(Skill::orderBy('id')->get())->resolve();
            Cache::put(Skill::CACHE_KEY, $skills, 3600);
        }

        return response()->json([
            'data' => $skills,
            'message' => 'OK',
        ], 200)->header('Cache-Control', 'public, max-age=3600');
    }
}
