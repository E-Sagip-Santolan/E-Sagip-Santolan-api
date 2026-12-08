<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Operation;
use App\Models\Signup;
use App\Models\User;
use App\Models\VolunteerProfile;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OperationSignupTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-11-29 10:00:00', 'Asia/Manila'));
    }

    public function test_approved_volunteer_signs_up_and_acknowledges_the_current_safety_reminder(): void
    {
        $volunteer = $this->createVolunteer();
        $profile = VolunteerProfile::create([
            'user_id' => $volunteer->id,
            'contact_number' => '09171234567',
            'address_area' => 'Zone 1, Santolan',
            'birthdate' => '2000-05-14',
            'is_resident' => true,
            'availability' => VolunteerProfile::AVAILABILITY_AVAILABLE,
        ]);
        $operation = $this->createOperation();

        $this->actingAs($volunteer)
            ->postJson("/api/operations/{$operation->id}/signup", [
                'safety_acknowledged' => true,
                'reminder_version' => '1.0',
            ])
            ->assertCreated()
            ->assertJsonPath('message', 'Signed up for operation.')
            ->assertJsonPath('data.operation_id', $operation->id)
            ->assertJsonPath('data.user_id', $volunteer->id)
            ->assertJsonPath('data.status', Signup::STATUS_SIGNED_UP)
            ->assertJsonPath('data.reminder_version', '1.0')
            ->assertJsonPath('data.acknowledged_at', '2026-11-29T10:00:00+08:00');

        $this->assertDatabaseHas('signups', [
            'operation_id' => $operation->id,
            'user_id' => $volunteer->id,
            'status' => Signup::STATUS_SIGNED_UP,
        ]);
        $this->assertDatabaseHas('safety_acknowledgments', [
            'reminder_version' => '1.0',
            'acknowledged_at' => '2026-11-29 02:00:00',
        ]);
        $this->assertSame(VolunteerProfile::AVAILABILITY_ON_OPERATION, $profile->fresh()->availability);
    }

    public function test_signup_requires_authentication_and_an_approved_active_volunteer(): void
    {
        $operation = $this->createOperation();
        $payload = ['safety_acknowledged' => true, 'reminder_version' => '1.0'];

        $this->postJson("/api/operations/{$operation->id}/signup", $payload)->assertUnauthorized();

        foreach ([
            $this->createVolunteer(['status' => User::STATUS_PENDING]),
            $this->createVolunteer(['status' => User::STATUS_REJECTED]),
            $this->createVolunteer(['is_active' => false]),
            User::factory()->create(['role' => User::ROLE_ADMIN]),
            User::factory()->create(['role' => User::ROLE_SUPERADMIN]),
        ] as $user) {
            $this->actingAs($user)
                ->postJson("/api/operations/{$operation->id}/signup", $payload)
                ->assertForbidden();
        }
    }

    public function test_signup_returns_404_for_a_missing_operation(): void
    {
        $this->actingAs($this->createVolunteer())
            ->postJson('/api/operations/99999/signup', [
                'safety_acknowledged' => true,
                'reminder_version' => '1.0',
            ])
            ->assertNotFound()
            ->assertJsonPath('message', 'Not found.');
    }

    public function test_signup_returns_422_for_invalid_acknowledgment_stale_version_full_or_duplicate(): void
    {
        $volunteer = $this->createVolunteer();
        $operation = $this->createOperation();
        $payload = ['safety_acknowledged' => true, 'reminder_version' => '1.0'];

        $this->actingAs($volunteer)
            ->postJson("/api/operations/{$operation->id}/signup", [
                'safety_acknowledged' => false,
                'reminder_version' => '1.0',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['safety_acknowledged']);

        $this->postJson("/api/operations/{$operation->id}/signup", [
            'safety_acknowledged' => true,
            'reminder_version' => '0.9',
        ])->assertUnprocessable()->assertJsonValidationErrors(['reminder_version']);

        $fullOperation = $this->createOperation('2026-11-29 13:00:00', volunteerSlots: 1);
        $this->createSignup($fullOperation, $this->createVolunteer());
        $this->postJson("/api/operations/{$fullOperation->id}/signup", $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['operation']);

        $duplicateOperation = $this->createOperation('2026-11-29 14:00:00');
        $this->createSignup($duplicateOperation, $volunteer);
        $this->postJson("/api/operations/{$duplicateOperation->id}/signup", $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['operation']);
    }

    public function test_signup_rejects_non_scheduled_or_already_started_operations(): void
    {
        $volunteer = $this->createVolunteer();
        $payload = ['safety_acknowledged' => true, 'reminder_version' => '1.0'];
        $cancelledOperation = $this->createOperation('2026-11-29 12:00:00', Operation::STATUS_CANCELLED);
        $startedOperation = $this->createOperation('2026-11-29 09:00:00');

        $this->actingAs($volunteer)
            ->postJson("/api/operations/{$cancelledOperation->id}/signup", $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['operation']);

        $this->postJson("/api/operations/{$startedOperation->id}/signup", $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['operation']);
    }

    public function test_active_signup_on_completed_same_day_operation_allows_another_signup(): void
    {
        $volunteer = $this->createVolunteer();
        $completedOperation = $this->createOperation('2026-11-29 08:00:00', Operation::STATUS_COMPLETED);
        $this->createSignup($completedOperation, $volunteer);
        $nextOperation = $this->createOperation('2026-11-29 12:00:00');

        $this->actingAs($volunteer)
            ->postJson("/api/operations/{$nextOperation->id}/signup", [
                'safety_acknowledged' => true,
                'reminder_version' => '1.0',
            ])
            ->assertCreated()
            ->assertJsonPath('data.operation_id', $nextOperation->id);

        $this->assertDatabaseHas('signups', [
            'operation_id' => $nextOperation->id,
            'user_id' => $volunteer->id,
            'status' => Signup::STATUS_SIGNED_UP,
        ]);
    }

    public function test_cancelled_signups_and_cancelled_operations_free_the_same_day_allowance(): void
    {
        $volunteer = $this->createVolunteer();
        $cancelledSignupOperation = $this->createOperation('2026-11-29 08:00:00');
        $this->createSignup($cancelledSignupOperation, $volunteer, Signup::STATUS_CANCELLED);

        $cancelledOperation = $this->createOperation('2026-11-29 09:00:00', Operation::STATUS_CANCELLED);
        $this->createSignup($cancelledOperation, $volunteer);

        $targetOperation = $this->createOperation('2026-11-29 12:00:00');

        $this->actingAs($volunteer)
            ->postJson("/api/operations/{$targetOperation->id}/signup", [
                'safety_acknowledged' => true,
                'reminder_version' => '1.0',
            ])
            ->assertCreated()
            ->assertJsonPath('data.operation_id', $targetOperation->id);
    }

    public function test_same_day_is_based_on_the_asia_manila_date_of_operation_start(): void
    {
        $volunteer = $this->createVolunteer();
        $previousNight = $this->createOperation('2026-11-29 23:30:00');
        $this->createSignup($previousNight, $volunteer);
        $nextDayOperation = $this->createOperation('2026-11-30 00:30:00');

        $this->actingAs($volunteer)
            ->postJson("/api/operations/{$nextDayOperation->id}/signup", [
                'safety_acknowledged' => true,
                'reminder_version' => '1.0',
            ])
            ->assertCreated()
            ->assertJsonPath('data.operation_id', $nextDayOperation->id);
    }

    public function test_same_day_blocks_two_manila_operations_that_cross_utc_midnight(): void
    {
        $volunteer = $this->createVolunteer();
        $earlyMorning = $this->createOperation('2026-11-30 01:00:00');
        $this->createSignup($earlyMorning, $volunteer);
        $laterSameDay = $this->createOperation('2026-11-30 10:00:00');

        $this->actingAs($volunteer)
            ->postJson("/api/operations/{$laterSameDay->id}/signup", [
                'safety_acknowledged' => true,
                'reminder_version' => '1.0',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['operation']);
    }

    public function test_volunteer_can_re_sign_up_after_cancelling_previous_signup(): void
    {
        $volunteer = $this->createVolunteer();
        $operation = $this->createOperation('2026-11-30 09:00:00');
        $cancelled = $this->createSignup($operation, $volunteer, Signup::STATUS_CANCELLED);
        $cancelled->safetyAcknowledgment()->create([
            'reminder_version' => '0.9',
            'acknowledged_at' => now()->subHour(),
        ]);

        $this->actingAs($volunteer)
            ->postJson("/api/operations/{$operation->id}/signup", [
                'safety_acknowledged' => true,
                'reminder_version' => '1.0',
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', Signup::STATUS_SIGNED_UP)
            ->assertJsonPath('data.reminder_version', '1.0');
    }

    public function test_confirmed_checked_out_attendance_allows_signing_up_for_another_same_day_operation(): void
    {
        $volunteer = $this->createVolunteer();
        $firstOperation = $this->createOperation('2026-11-29 11:00:00');
        $firstSignup = $this->createSignup($firstOperation, $volunteer);
        Attendance::create([
            'signup_id' => $firstSignup->id,
            'checkin_at' => now(),
            'checkout_at' => now()->addMinute(),
            'status' => Attendance::STATUS_CONFIRMED,
            'source' => Attendance::SOURCE_APP,
        ]);
        $secondOperation = $this->createOperation('2026-11-29 15:00:00');

        $this->actingAs($volunteer)
            ->postJson("/api/operations/{$secondOperation->id}/signup", [
                'safety_acknowledged' => true,
                'reminder_version' => '1.0',
            ])
            ->assertCreated()
            ->assertJsonPath('data.operation_id', $secondOperation->id);
    }

    public function test_pending_checkout_or_checked_in_only_attendance_still_blocks_same_day_signup(): void
    {
        $volunteer = $this->createVolunteer();
        $firstOperation = $this->createOperation('2026-11-29 11:00:00');
        $firstSignup = $this->createSignup($firstOperation, $volunteer);
        $attendance = Attendance::create([
            'signup_id' => $firstSignup->id,
            'checkin_at' => now(),
            'checkout_at' => now()->addMinute(),
            'status' => Attendance::STATUS_PENDING,
            'source' => Attendance::SOURCE_APP,
        ]);
        $secondOperation = $this->createOperation('2026-11-29 15:00:00');
        $payload = [
            'safety_acknowledged' => true,
            'reminder_version' => '1.0',
        ];

        $this->actingAs($volunteer)
            ->postJson("/api/operations/{$secondOperation->id}/signup", $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['operation']);

        $attendance->update([
            'checkout_at' => null,
            'status' => Attendance::STATUS_CONFIRMED,
        ]);

        $this->actingAs($volunteer)
            ->postJson("/api/operations/{$secondOperation->id}/signup", $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['operation']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function createOperation(
        string $startsAt = '2026-11-29 12:00:00',
        string $status = Operation::STATUS_SCHEDULED,
        int $volunteerSlots = 5,
    ): Operation {
        $start = Carbon::parse($startsAt, 'Asia/Manila')->utc();

        return Operation::create([
            'title' => 'Santolan Operation',
            'description' => 'Dummy operation details.',
            'location' => 'Santolan Multi-Purpose Hall',
            'starts_at' => $start,
            'ends_at' => $start->copy()->addHours(4),
            'volunteer_slots' => $volunteerSlots,
            'safety_reminder' => 'Follow the team lead instructions.',
            'safety_reminder_version' => '1.0',
            'status' => $status,
        ]);
    }

    private function createVolunteer(array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ], $attributes));
    }

    private function createSignup(
        Operation $operation,
        User $volunteer,
        string $status = Signup::STATUS_SIGNED_UP,
    ): Signup {
        return $operation->signups()->create([
            'user_id' => $volunteer->id,
            'status' => $status,
            'created_at' => now(),
        ]);
    }
}
