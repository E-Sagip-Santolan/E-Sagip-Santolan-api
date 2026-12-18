<?php

namespace Tests\Feature;

use App\Models\AdminPermission;
use App\Models\Attendance;
use App\Models\Operation;
use App\Models\Signup;
use App\Models\Skill;
use App\Models\User;
use App\Models\VolunteerProfile;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ReadinessAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-11 08:00:00', 'Asia/Manila'));
        Cache::forget('open_meteo:santolan:v1');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Cache::forget('open_meteo:santolan:v1');

        parent::tearDown();
    }

    public function test_admin_with_reports_permission_gets_readiness_analytics_with_open_meteo(): void
    {
        $admin = $this->createAdminWithReportsPermission();
        $firstAid = Skill::create(['name' => 'Basic First Aid / CPR', 'category' => 'Medical & First Aid']);
        $mudClearing = Skill::create(['name' => 'Mud Clearing & Sweeping', 'category' => 'Physical Labor & Clean-Up']);

        $availableVolunteer = $this->createVolunteerWithProfile(VolunteerProfile::AVAILABILITY_AVAILABLE);
        $availableVolunteer->skills()->attach($firstAid->id);

        $this->createVolunteerWithProfile(VolunteerProfile::AVAILABILITY_ON_OPERATION);

        $upcomingOp = Operation::create([
            'title' => 'Tawiran Canal Cleanup',
            'description' => 'Clear drainage.',
            'location' => 'Sitio Tawiran',
            'hazard_type' => Operation::HAZARD_FLOOD,
            'category' => Operation::CATEGORY_POST_FLOOD_DRAINAGE,
            'zone_code' => 'tawiran',
            'starts_at' => Carbon::parse('2026-12-12 08:00:00', 'Asia/Manila')->utc(),
            'ends_at' => Carbon::parse('2026-12-12 12:00:00', 'Asia/Manila')->utc(),
            'volunteer_slots' => 5,
            'safety_reminder' => 'Wear boots.',
            'safety_reminder_version' => '1.0',
            'status' => Operation::STATUS_SCHEDULED,
        ]);
        $upcomingOp->skills()->attach([$firstAid->id, $mudClearing->id]);

        $completedOp = Operation::create([
            'title' => 'Ilaya Relief Packing',
            'description' => 'Pack goods.',
            'location' => 'Ilaya',
            'hazard_type' => Operation::HAZARD_FIRE,
            'category' => Operation::CATEGORY_RELIEF_DISTRIBUTION,
            'zone_code' => 'ilaya',
            'starts_at' => Carbon::parse('2026-12-05 08:00:00', 'Asia/Manila')->utc(),
            'ends_at' => Carbon::parse('2026-12-05 12:00:00', 'Asia/Manila')->utc(),
            'volunteer_slots' => 10,
            'safety_reminder' => 'Wear mask.',
            'safety_reminder_version' => '1.0',
            'status' => Operation::STATUS_COMPLETED,
        ]);
        $signup = Signup::create([
            'operation_id' => $completedOp->id,
            'user_id' => $availableVolunteer->id,
            'status' => Signup::STATUS_SIGNED_UP,
            'created_at' => now(),
        ]);
        Attendance::create([
            'signup_id' => $signup->id,
            'checkin_at' => Carbon::parse('2026-12-05 08:00:00', 'Asia/Manila')->utc(),
            'checkout_at' => Carbon::parse('2026-12-05 11:30:00', 'Asia/Manila')->utc(),
            'status' => Attendance::STATUS_CONFIRMED,
            'source' => Attendance::SOURCE_APP,
        ]);

        Http::fake([
            'api.open-meteo.com/*' => Http::response([
                'current' => [
                    'temperature_2m' => 29.5,
                    'precipitation' => 1.5,
                    'weather_code' => 61,
                ],
                'daily' => [
                    'time' => ['2026-12-11', '2026-12-12', '2026-12-13'],
                    'weather_code' => [61, 80, 1],
                    'temperature_2m_max' => [31.0, 30.2, 32.0],
                    'precipitation_sum' => [6.5, 12.0, 0.2],
                    'precipitation_probability_max' => [70, 80, 20],
                ],
            ], 200),
        ]);

        $response = $this->actingAs($admin)
            ->getJson('/api/admin/analytics/readiness?months=6')
            ->assertOk()
            ->assertJsonPath('message', 'OK')
            ->assertJsonPath('data.volunteer_readiness.available', 1)
            ->assertJsonPath('data.volunteer_readiness.on_operation', 1)
            ->assertJsonPath('data.volunteer_readiness.total_approved', 2)
            ->assertJsonPath('data.volunteer_readiness.readiness_rate_percent', 50)
            ->assertJsonCount(6, 'data.monthly_trends')
            ->assertJsonPath('data.seasonal_weather.source', 'Open-Meteo')
            ->assertJsonPath('data.seasonal_weather.readiness_level', 'moderate')
            ->assertJsonPath('data.seasonal_weather.current.condition', 'Rain showers');

        $skillGaps = collect($response->json('data.skill_gaps'))->keyBy('skill_id');
        $this->assertSame('shortage', $skillGaps[$mudClearing->id]['status']);
        $this->assertSame(5, $skillGaps[$mudClearing->id]['gap']);
        $this->assertSame(4, $skillGaps[$firstAid->id]['gap']);

        $trends = collect($response->json('data.monthly_trends'))->keyBy('month');
        $this->assertSame(2, $trends['2026-12']['operations_count']);
        $this->assertSame(1, $trends['2026-12']['flood_count']);
        $this->assertSame(1, $trends['2026-12']['fire_count']);
        $this->assertSame(1, $trends['2026-12']['confirmed_attendances']);
        $this->assertEquals(3.5, $trends['2026-12']['total_confirmed_hours']);
    }

    public function test_admin_analytics_gracefully_returns_null_weather_when_open_meteo_fails(): void
    {
        $superadmin = User::factory()->create([
            'role' => User::ROLE_SUPERADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);

        Http::fake([
            'api.open-meteo.com/*' => Http::response([], 503),
        ]);

        $this->actingAs($superadmin)
            ->getJson('/api/admin/analytics/readiness')
            ->assertOk()
            ->assertJsonPath('data.seasonal_weather', null);
    }

    public function test_admin_analytics_enforces_auth_permissions_and_validation(): void
    {
        $this->getJson('/api/admin/analytics/readiness')->assertUnauthorized();

        $volunteer = $this->createVolunteerWithProfile();
        $disabledAdmin = $this->createAdminWithReportsPermission(['is_active' => false]);
        $adminWithoutPermission = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);

        foreach ([$volunteer, $disabledAdmin, $adminWithoutPermission] as $user) {
            $this->actingAs($user)
                ->getJson('/api/admin/analytics/readiness')
                ->assertForbidden();
        }

        $admin = $this->createAdminWithReportsPermission();
        $this->actingAs($admin)
            ->getJson('/api/admin/analytics/readiness?months=1&hazard_type=earthquake')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['months', 'hazard_type']);
    }

    public function test_approved_volunteer_gets_personal_readiness_summary_and_auth_is_enforced(): void
    {
        $this->getJson('/api/volunteer/readiness-summary')->assertUnauthorized();

        $pendingVolunteer = $this->createVolunteerWithProfile(VolunteerProfile::AVAILABILITY_AVAILABLE, [
            'status' => User::STATUS_PENDING,
        ]);
        $admin = $this->createAdminWithReportsPermission();

        foreach ([$pendingVolunteer, $admin] as $user) {
            $this->actingAs($user)
                ->getJson('/api/volunteer/readiness-summary')
                ->assertForbidden();
        }

        $volunteer = $this->createVolunteerWithProfile(VolunteerProfile::AVAILABILITY_AVAILABLE);
        $skill = Skill::create(['name' => 'Relief Goods Packing', 'category' => 'Logistics']);
        $volunteer->skills()->attach($skill->id);

        $upcomingOp = Operation::create([
            'title' => 'Upcoming Relief',
            'location' => 'Ilaya',
            'hazard_type' => Operation::HAZARD_FLOOD,
            'category' => Operation::CATEGORY_RELIEF_DISTRIBUTION,
            'zone_code' => 'ilaya',
            'starts_at' => Carbon::parse('2026-12-13 08:00:00', 'Asia/Manila')->utc(),
            'ends_at' => Carbon::parse('2026-12-13 12:00:00', 'Asia/Manila')->utc(),
            'volunteer_slots' => 10,
            'safety_reminder' => 'Bring water.',
            'safety_reminder_version' => '1.0',
            'status' => Operation::STATUS_SCHEDULED,
        ]);
        Signup::create([
            'operation_id' => $upcomingOp->id,
            'user_id' => $volunteer->id,
            'status' => Signup::STATUS_SIGNED_UP,
            'created_at' => now(),
        ]);

        $pastOp = Operation::create([
            'title' => 'Past Cleanup',
            'location' => 'Ilaya',
            'hazard_type' => Operation::HAZARD_FLOOD,
            'category' => Operation::CATEGORY_POST_FLOOD_DEBRIS,
            'zone_code' => 'ilaya',
            'starts_at' => Carbon::parse('2026-12-02 08:00:00', 'Asia/Manila')->utc(),
            'ends_at' => Carbon::parse('2026-12-02 12:00:00', 'Asia/Manila')->utc(),
            'volunteer_slots' => 10,
            'safety_reminder' => 'Wear boots.',
            'safety_reminder_version' => '1.0',
            'status' => Operation::STATUS_COMPLETED,
        ]);
        $pastSignup = Signup::create([
            'operation_id' => $pastOp->id,
            'user_id' => $volunteer->id,
            'status' => Signup::STATUS_SIGNED_UP,
            'created_at' => now()->subDays(9),
        ]);
        Attendance::create([
            'signup_id' => $pastSignup->id,
            'checkin_at' => Carbon::parse('2026-12-02 08:00:00', 'Asia/Manila')->utc(),
            'checkout_at' => Carbon::parse('2026-12-02 10:00:00', 'Asia/Manila')->utc(),
            'status' => Attendance::STATUS_CONFIRMED,
            'source' => Attendance::SOURCE_APP,
        ]);

        Http::fake([
            'api.open-meteo.com/*' => Http::response([
                'current' => [
                    'temperature_2m' => 30.1,
                    'precipitation' => 0.0,
                    'weather_code' => 1,
                ],
                'daily' => [
                    'time' => ['2026-12-11'],
                    'weather_code' => [1],
                    'temperature_2m_max' => [31.5],
                    'precipitation_sum' => [0.0],
                    'precipitation_probability_max' => [10],
                ],
            ], 200),
        ]);

        $this->actingAs($volunteer)
            ->getJson('/api/volunteer/readiness-summary')
            ->assertOk()
            ->assertJsonPath('data.availability', VolunteerProfile::AVAILABILITY_AVAILABLE)
            ->assertJsonPath('data.skills_count', 1)
            ->assertJsonPath('data.completed_operations_count', 1)
            ->assertJsonPath('data.confirmed_hours', 2)
            ->assertJsonPath('data.upcoming_signups_count', 1)
            ->assertJsonPath('data.seasonal_weather.readiness_level', 'normal');
    }

    private function createAdminWithReportsPermission(array $attributes = []): User
    {
        $admin = User::factory()->create(array_merge([
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ], $attributes));
        $admin->adminPermissions()->create([
            'permission' => AdminPermission::REPORTS_EXPORTS,
        ]);

        return $admin;
    }

    private function createVolunteerWithProfile(
        string $availability = VolunteerProfile::AVAILABILITY_AVAILABLE,
        array $userAttributes = [],
    ): User {
        $volunteer = User::factory()->create(array_merge([
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ], $userAttributes));
        VolunteerProfile::create([
            'user_id' => $volunteer->id,
            'contact_number' => '09171234567',
            'address_area' => 'Zone 1, Santolan',
            'birthdate' => '2000-05-14',
            'is_resident' => true,
            'availability' => $availability,
        ]);

        return $volunteer;
    }
}
