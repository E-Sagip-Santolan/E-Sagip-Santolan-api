<?php

namespace Tests\Feature;

use App\Models\EmergencyContact;
use App\Models\EvacuationCenter;
use App\Models\PreparednessTip;
use App\Models\Skill;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use stdClass;
use Tests\TestCase;

class CommunityCacheSerializationTest extends TestCase
{
    use RefreshDatabase;

    public function test_community_and_skills_endpoints_cache_plain_arrays_and_self_heal_stale_entries(): void
    {
        $skill = Skill::create(['name' => 'First Aid', 'category' => 'Medical']);
        $center = EvacuationCenter::create([
            'name' => 'Santolan Elementary School',
            'address' => 'Evangelista St., Santolan',
            'capacity' => 250,
            'status' => 'open',
            'notes' => 'Ground floor',
        ]);
        $contact = EmergencyContact::create([
            'name' => 'BDRRMC Santolan Hotline',
            'phone_number' => '09171234567',
            'category' => 'rescue',
        ]);
        $tip = PreparednessTip::create([
            'title' => 'Go Bag Checklist',
            'body' => 'Pack water, flashlight, and first aid kit.',
            'keywords' => 'go bag, flood',
            'source' => 'BDRRMC Santolan',
        ]);

        // Unauthenticated check on community endpoints (401)
        $this->getJson('/api/evacuation-centers')->assertUnauthorized();

        // Pending volunteer check on community endpoints (403)
        $pending = User::factory()->create([
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_PENDING,
            'is_active' => true,
        ]);
        Sanctum::actingAs($pending);
        $this->getJson('/api/evacuation-centers')->assertForbidden();

        // Approved volunteer
        $approved = User::factory()->create([
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        Sanctum::actingAs($approved);

        $endpoints = [
            ['/api/evacuation-centers', EvacuationCenter::CACHE_KEY, $center->id],
            ['/api/emergency-contacts', EmergencyContact::CACHE_KEY, $contact->id],
            ['/api/preparedness-tips', PreparednessTip::CACHE_KEY, $tip->id],
            ['/api/skills', Skill::CACHE_KEY, $skill->id],
        ];

        foreach ($endpoints as [$uri, $cacheKey, $expectedId]) {
            Cache::forget($cacheKey);

            // Cold cache -> populates plain array
            $this->getJson($uri)
                ->assertOk()
                ->assertJsonPath('data.0.id', $expectedId);

            $stored = Cache::get($cacheKey);
            $this->assertIsArray($stored);
            $this->assertIsArray($stored[0]);

            // Warm cache hit -> still 200
            $this->getJson($uri)
                ->assertOk()
                ->assertJsonPath('data.0.id', $expectedId);

            // Stale non-array cache entry (simulating __PHP_Incomplete_Class) -> self-heals
            Cache::put($cacheKey, new stdClass, 300);

            $this->getJson($uri)
                ->assertOk()
                ->assertJsonPath('data.0.id', $expectedId);

            $this->assertIsArray(Cache::get($cacheKey));
        }
    }
}
