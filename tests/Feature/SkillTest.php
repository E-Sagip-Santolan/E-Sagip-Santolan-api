<?php

namespace Tests\Feature;

use App\Models\Skill;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SkillTest extends TestCase
{
    use RefreshDatabase;

    public function test_anyone_can_list_skills_without_authentication(): void
    {
        $first = Skill::create(['name' => 'First Aid', 'category' => 'Medical & First Aid']);
        $second = Skill::create(['name' => 'Relief Goods Packing', 'category' => 'Logistics & Relief Operations']);

        $response = $this->getJson('/api/skills');

        $response->assertStatus(200)
            ->assertHeader('Cache-Control', 'max-age=3600, public')
            ->assertJsonPath('message', 'OK')
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0', [
                'id' => $first->id,
                'name' => 'First Aid',
                'category' => 'Medical & First Aid',
            ])
            ->assertJsonPath('data.1', [
                'id' => $second->id,
                'name' => 'Relief Goods Packing',
                'category' => 'Logistics & Relief Operations',
            ]);
    }

    public function test_skills_list_is_cached_and_invalidates_when_skills_change(): void
    {
        Skill::create(['name' => 'First Aid', 'category' => 'Medical & First Aid']);

        // First request warms cache.
        $this->getJson('/api/skills')->assertOk()->assertJsonCount(1, 'data');

        // Second request reads from cache with zero database queries.
        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->getJson('/api/skills')->assertOk()->assertJsonCount(1, 'data');

        $this->assertCount(0, DB::getQueryLog());
        DB::disableQueryLog();

        // Creating or deleting a skill automatically clears the cache.
        $second = Skill::create(['name' => 'Search and Rescue', 'category' => 'Field']);
        $this->getJson('/api/skills')->assertOk()->assertJsonCount(2, 'data');

        $second->delete();
        $this->getJson('/api/skills')->assertOk()->assertJsonCount(1, 'data');
    }
}
