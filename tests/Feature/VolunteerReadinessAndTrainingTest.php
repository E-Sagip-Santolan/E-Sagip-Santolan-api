<?php

namespace Tests\Feature;

use App\Models\TrainingModule;
use App\Models\User;
use App\Models\VolunteerProfile;
use Database\Seeders\TrainingModuleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class VolunteerReadinessAndTrainingTest extends TestCase
{
    use RefreshDatabase;

    public function test_readiness_and_training_schema_columns_and_indexes_exist(): void
    {
        $this->assertTrue(Schema::hasColumns('volunteer_profiles', [
            'standby_enabled',
            'go_bag_checked_items',
            'go_bag_updated_at',
            'readiness_tier',
        ]));

        $this->assertTrue(Schema::hasTable('training_modules'));
        $this->assertTrue(Schema::hasColumns('training_modules', [
            'id',
            'slug',
            'title',
            'hazard_type',
            'duration_minutes',
            'summary',
            'lesson_points',
            'quiz_questions',
            'passing_score',
            'is_active',
            'sort_order',
        ]));

        $this->assertTrue(Schema::hasTable('training_completions'));
        $this->assertTrue(Schema::hasIndex('training_completions', ['user_id', 'training_module_id'], 'unique'));
    }

    public function test_volunteer_progresses_from_basic_to_field_ready_to_rapid_responder(): void
    {
        $this->seed(TrainingModuleSeeder::class);
        $volunteer = $this->createVolunteerWithProfile();

        Sanctum::actingAs($volunteer);

        // 1. Initial readiness state starts at Basic (0 Go-Bag items, 0 passed quizzes).
        $initial = $this->getJson('/api/me/readiness')
            ->assertOk()
            ->assertJsonPath('data.standby_enabled', false)
            ->assertJsonPath('data.readiness_tier', VolunteerProfile::TIER_BASIC)
            ->assertJsonPath('data.readiness_tier_label', 'Basic')
            ->assertJsonPath('data.go_bag.total_count', 10)
            ->assertJsonPath('data.go_bag.checked_count', 0)
            ->assertJsonPath('data.training_progress.total_modules', 3)
            ->assertJsonPath('data.training_progress.passed_count', 0)
            ->assertJsonPath('data.next_tier', VolunteerProfile::TIER_FIELD_READY);

        $allGoBagKeys = collect($initial->json('data.go_bag.catalog'))->pluck('key')->all();
        $this->assertCount(10, $allGoBagKeys);

        // 2. Listing training modules hides correct_index and supports hazard_type filter.
        $modulesResponse = $this->getJson('/api/training-modules')
            ->assertOk()
            ->assertJsonCount(3, 'data');

        $this->assertArrayNotHasKey('correct_index', $modulesResponse->json('data.0.quiz_questions.0'));
        $this->assertArrayNotHasKey('explanation', $modulesResponse->json('data.0.quiz_questions.0'));

        $this->getJson('/api/training-modules?hazard_type=flood')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $modules = TrainingModule::query()->orderBy('sort_order')->get();
        $firstModule = $modules[0];

        // 3. Failing quiz attempt (< 75%) records attempt without advancing tier.
        $wrongAnswers = array_map(
            static fn (array $q): int => (((int) $q['correct_index']) + 1) % count($q['options']),
            $firstModule->quiz_questions,
        );

        $this->postJson("/api/training-modules/{$firstModule->id}/quiz", [
            'answers' => $wrongAnswers,
        ])->assertOk()
            ->assertJsonPath('data.passed', false)
            ->assertJsonPath('data.score_percent', 0)
            ->assertJsonPath('data.readiness_tier', VolunteerProfile::TIER_BASIC);

        // 4. Passing first quiz (100%) + checking 5 Go-Bag items -> unlocks Field-Ready!
        $correctFirst = array_map(
            static fn (array $q): int => (int) $q['correct_index'],
            $firstModule->quiz_questions,
        );

        $this->postJson("/api/training-modules/{$firstModule->id}/quiz", [
            'answers' => $correctFirst,
        ])->assertOk()
            ->assertJsonPath('data.passed', true)
            ->assertJsonPath('data.newly_passed', true)
            ->assertJsonPath('data.score_percent', 100)
            ->assertJsonPath('data.attempts', 2);

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $volunteer->id,
            'action' => 'training_quiz_passed',
            'module' => 'Readiness',
        ]);

        // Retaking with wrong answers must NOT downgrade already-passed completion or best score.
        $this->postJson("/api/training-modules/{$firstModule->id}/quiz", [
            'answers' => $wrongAnswers,
        ])->assertOk()
            ->assertJsonPath('data.passed', false)
            ->assertJsonPath('data.module_completed', true)
            ->assertJsonPath('data.best_score_percent', 100);

        $this->patchJson('/api/me/readiness', [
            'go_bag_items' => array_slice($allGoBagKeys, 0, 5),
        ])->assertOk()
            ->assertJsonPath('data.go_bag.completion_percent', 50)
            ->assertJsonPath('data.readiness_tier', VolunteerProfile::TIER_FIELD_READY)
            ->assertJsonPath('data.readiness_tier_label', 'Field-Ready')
            ->assertJsonPath('data.next_tier', VolunteerProfile::TIER_RAPID_RESPONDER);

        $this->assertSame(
            VolunteerProfile::TIER_FIELD_READY,
            $volunteer->volunteerProfile->fresh()->readiness_tier,
        );

        // 5. Pass remaining 2 modules + check 8 Go-Bag items + enable Standby -> Rapid Responder!
        foreach ([$modules[1], $modules[2]] as $mod) {
            $correct = array_map(
                static fn (array $q): int => (int) $q['correct_index'],
                $mod->quiz_questions,
            );
            $this->postJson("/api/training-modules/{$mod->id}/quiz", ['answers' => $correct])
                ->assertOk()
                ->assertJsonPath('data.passed', true);
        }

        $this->patchJson('/api/me/readiness', [
            'standby_enabled' => true,
            'go_bag_items' => array_slice($allGoBagKeys, 0, 8),
        ])->assertOk()
            ->assertJsonPath('data.standby_enabled', true)
            ->assertJsonPath('data.go_bag.completion_percent', 80)
            ->assertJsonPath('data.training_progress.passed_count', 3)
            ->assertJsonPath('data.readiness_tier', VolunteerProfile::TIER_RAPID_RESPONDER)
            ->assertJsonPath('data.readiness_tier_label', 'Rapid Responder')
            ->assertJsonPath('data.next_tier', null)
            ->assertJsonPath('data.next_tier_requirements', []);
    }

    public function test_standby_and_availability_guards_and_validation_rules(): void
    {
        $this->seed(TrainingModuleSeeder::class);
        $volunteer = $this->createVolunteerWithProfile(VolunteerProfile::AVAILABILITY_UNAVAILABLE);
        $module = TrainingModule::query()->firstOrFail();

        Sanctum::actingAs($volunteer);

        // Enabling standby while unavailable automatically switches availability to available.
        $this->patchJson('/api/me/readiness', ['standby_enabled' => true])
            ->assertOk()
            ->assertJsonPath('data.standby_enabled', true)
            ->assertJsonPath('data.availability', VolunteerProfile::AVAILABILITY_AVAILABLE);

        // Switching availability to unavailable automatically turns standby off.
        $this->patchJson('/api/me/readiness', ['availability' => VolunteerProfile::AVAILABILITY_UNAVAILABLE])
            ->assertOk()
            ->assertJsonPath('data.standby_enabled', false)
            ->assertJsonPath('data.availability', VolunteerProfile::AVAILABILITY_UNAVAILABLE);

        // Changing availability while deployed on an active operation returns 409.
        $volunteer->volunteerProfile->forceFill([
            'availability' => VolunteerProfile::AVAILABILITY_ON_OPERATION,
        ])->save();

        $this->patchJson('/api/me/readiness', ['availability' => VolunteerProfile::AVAILABILITY_AVAILABLE])
            ->assertStatus(409);

        // Invalid Go-Bag item key and wrong quiz answer count / option index return 422.
        $this->patchJson('/api/me/readiness', ['go_bag_items' => ['invalid_item']])
            ->assertUnprocessable();

        $this->postJson("/api/training-modules/{$module->id}/quiz", ['answers' => [0]])
            ->assertUnprocessable();

        $this->postJson("/api/training-modules/{$module->id}/quiz", ['answers' => [0, 0, 0, 9]])
            ->assertUnprocessable();
    }

    public function test_readiness_and_training_endpoints_require_approved_volunteer(): void
    {
        $this->getJson('/api/me/readiness')->assertUnauthorized();
        $this->patchJson('/api/me/readiness')->assertUnauthorized();
        $this->getJson('/api/training-modules')->assertUnauthorized();
        $this->getJson('/api/training-modules/1')->assertUnauthorized();
        $this->postJson('/api/training-modules/1/quiz')->assertUnauthorized();

        $pending = User::factory()->create([
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_PENDING,
            'is_active' => true,
        ]);

        Sanctum::actingAs($pending);

        $this->getJson('/api/me/readiness')->assertForbidden();
        $this->patchJson('/api/me/readiness')->assertForbidden();
        $this->getJson('/api/training-modules')->assertForbidden();
        $this->getJson('/api/training-modules/1')->assertForbidden();
        $this->postJson('/api/training-modules/1/quiz')->assertForbidden();
    }

    private function createVolunteerWithProfile(string $availability = VolunteerProfile::AVAILABILITY_AVAILABLE): User
    {
        $user = User::factory()->create([
            'name' => 'Juan Dela Cruz',
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);

        VolunteerProfile::create([
            'user_id' => $user->id,
            'contact_number' => '09171234567',
            'address_area' => 'Ilaya / Barangay Proper',
            'birthdate' => '1999-04-12',
            'is_resident' => true,
            'availability' => $availability,
        ]);

        return $user;
    }
}
