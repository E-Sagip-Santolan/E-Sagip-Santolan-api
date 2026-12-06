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

class OperationCancelAndMyTasksTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-11-29 10:00:00', 'Asia/Manila'));
    }

    public function test_volunteer_can_cancel_before_start_and_free_slot_availability_and_same_day_allowance(): void
    {
        $volunteer = $this->createVolunteer();
        $profile = VolunteerProfile::create([
            'user_id' => $volunteer->id,
            'contact_number' => '09171234567',
            'address_area' => 'Zone 1, Santolan',
            'birthdate' => '2000-05-14',
            'is_resident' => true,
            'availability' => VolunteerProfile::AVAILABILITY_ON_OPERATION,
        ]);
        $operation = $this->createOperation('2026-11-29 12:00:00', volunteerSlots: 1);
        $signup = $this->createSignup($operation, $volunteer);

        $this->actingAs($volunteer)
            ->postJson("/api/operations/{$operation->id}/cancel-signup")
            ->assertOk()
            ->assertExactJson([
                'data' => [
                    'operation_id' => $operation->id,
                    'user_id' => $volunteer->id,
                    'status' => Signup::STATUS_CANCELLED,
                ],
                'message' => 'Sign-up cancelled.',
            ]);

        $this->assertSame(Signup::STATUS_CANCELLED, $signup->fresh()->status);
        $this->assertSame(VolunteerProfile::AVAILABILITY_AVAILABLE, $profile->fresh()->availability);

        $otherVolunteer = $this->createVolunteer();
        $this->actingAs($otherVolunteer)
            ->postJson("/api/operations/{$operation->id}/signup", [
                'safety_acknowledged' => true,
                'reminder_version' => '1.0',
            ])
            ->assertCreated();

        $anotherOperation = $this->createOperation('2026-11-29 14:00:00');
        $this->actingAs($volunteer)
            ->postJson("/api/operations/{$anotherOperation->id}/signup", [
                'safety_acknowledged' => true,
                'reminder_version' => '1.0',
            ])
            ->assertCreated()
            ->assertJsonPath('data.operation_id', $anotherOperation->id);
    }

    public function test_my_tasks_returns_only_the_callers_active_scheduled_and_ongoing_operations_in_order(): void
    {
        $volunteer = $this->createVolunteer();
        $otherVolunteer = $this->createVolunteer();
        $ongoing = $this->createOperation('2026-11-29 09:00:00', endsAt: '2026-11-29 13:00:00');
        $scheduled = $this->createOperation('2026-11-29 12:00:00');
        $cancelled = $this->createOperation('2026-11-29 12:30:00', status: Operation::STATUS_CANCELLED);
        $completed = $this->createOperation('2026-11-29 08:00:00', status: Operation::STATUS_COMPLETED);
        $expired = $this->createOperation(
            '2026-11-29 07:00:00',
            endsAt: '2026-11-29 09:00:00',
        );
        $otherTask = $this->createOperation('2026-11-29 13:00:00');
        $cancelledSignup = $this->createOperation('2026-11-29 14:00:00');

        $this->createSignup($ongoing, $volunteer);
        $this->createSignup($scheduled, $volunteer);
        $this->createSignup($cancelled, $volunteer);
        $this->createSignup($completed, $volunteer);
        $this->createSignup($expired, $volunteer);
        $this->createSignup($otherTask, $otherVolunteer);
        $this->createSignup($cancelledSignup, $volunteer, Signup::STATUS_CANCELLED);

        $this->actingAs($volunteer)
            ->getJson('/api/my-tasks')
            ->assertOk()
            ->assertJsonPath('message', 'OK')
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $ongoing->id)
            ->assertJsonPath('data.0.display_status', 'ongoing')
            ->assertJsonPath('data.0.is_signed_up', true)
            ->assertJsonPath('data.1.id', $scheduled->id)
            ->assertJsonPath('data.1.display_status', 'scheduled')
            ->assertJsonPath('data.1.is_signed_up', true);
    }

    public function test_both_endpoints_require_authentication_and_an_approved_active_volunteer(): void
    {
        $operation = $this->createOperation();

        $this->postJson("/api/operations/{$operation->id}/cancel-signup")->assertUnauthorized();
        $this->getJson('/api/my-tasks')->assertUnauthorized();

        foreach ([
            $this->createVolunteer(['status' => User::STATUS_PENDING]),
            $this->createVolunteer(['status' => User::STATUS_REJECTED]),
            $this->createVolunteer(['is_active' => false]),
            User::factory()->create(['role' => User::ROLE_ADMIN]),
            User::factory()->create(['role' => User::ROLE_SUPERADMIN]),
        ] as $user) {
            $this->actingAs($user)
                ->postJson("/api/operations/{$operation->id}/cancel-signup")
                ->assertForbidden();

            $this->getJson('/api/my-tasks')->assertForbidden();
        }
    }

    public function test_cancel_signup_returns_404_for_missing_operation_or_missing_active_signup(): void
    {
        $volunteer = $this->createVolunteer();
        $operation = $this->createOperation();

        $this->actingAs($volunteer)
            ->postJson('/api/operations/99999/cancel-signup')
            ->assertNotFound()
            ->assertJsonPath('message', 'Not found.');

        $this->postJson("/api/operations/{$operation->id}/cancel-signup")
            ->assertNotFound()
            ->assertJsonPath('message', 'Not found.');
    }

    public function test_cancel_signup_returns_422_after_start_or_when_operation_is_cancelled(): void
    {
        $volunteer = $this->createVolunteer();
        $started = $this->createOperation('2026-11-29 09:00:00');
        $cancelled = $this->createOperation('2026-11-29 12:00:00', status: Operation::STATUS_CANCELLED);
        $this->createSignup($started, $volunteer);
        $this->createSignup($cancelled, $volunteer);

        $this->actingAs($volunteer)
            ->postJson("/api/operations/{$started->id}/cancel-signup")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['operation']);

        $this->postJson("/api/operations/{$cancelled->id}/cancel-signup")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['operation']);
    }

    public function test_my_tasks_keeps_completed_operations_with_pending_open_attendance_and_excludes_cancelled(): void
    {
        $volunteer = $this->createVolunteer();
        $otherVolunteer = $this->createVolunteer();

        $completedPendingCheckout = $this->createOperation('2026-11-29 08:00:00', status: Operation::STATUS_COMPLETED);
        $expiredPendingCheckout = $this->createOperation('2026-11-29 07:00:00', endsAt: '2026-11-29 09:00:00');
        $completedCheckedOut = $this->createOperation('2026-11-29 06:00:00', status: Operation::STATUS_COMPLETED);
        $completedConfirmed = $this->createOperation('2026-11-29 05:00:00', status: Operation::STATUS_COMPLETED);
        $cancelledPendingCheckout = $this->createOperation('2026-11-29 08:30:00', status: Operation::STATUS_CANCELLED);

        $signupOpenCompleted = $this->createSignup($completedPendingCheckout, $volunteer);
        Attendance::create([
            'signup_id' => $signupOpenCompleted->id,
            'checkin_at' => now()->subHours(2),
            'checkout_at' => null,
            'status' => Attendance::STATUS_PENDING,
            'source' => Attendance::SOURCE_APP,
        ]);

        $signupOpenExpired = $this->createSignup($expiredPendingCheckout, $volunteer);
        Attendance::create([
            'signup_id' => $signupOpenExpired->id,
            'checkin_at' => now()->subHours(3),
            'checkout_at' => null,
            'status' => Attendance::STATUS_PENDING,
            'source' => Attendance::SOURCE_APP,
        ]);

        $signupClosed = $this->createSignup($completedCheckedOut, $volunteer);
        Attendance::create([
            'signup_id' => $signupClosed->id,
            'checkin_at' => now()->subHours(4),
            'checkout_at' => now()->subHour(),
            'status' => Attendance::STATUS_PENDING,
            'source' => Attendance::SOURCE_APP,
        ]);

        $signupConfirmed = $this->createSignup($completedConfirmed, $volunteer);
        Attendance::create([
            'signup_id' => $signupConfirmed->id,
            'checkin_at' => now()->subHours(5),
            'checkout_at' => null,
            'status' => Attendance::STATUS_CONFIRMED,
            'source' => Attendance::SOURCE_APP,
        ]);

        $signupCancelled = $this->createSignup($cancelledPendingCheckout, $volunteer);
        Attendance::create([
            'signup_id' => $signupCancelled->id,
            'checkin_at' => now()->subHour(),
            'checkout_at' => null,
            'status' => Attendance::STATUS_PENDING,
            'source' => Attendance::SOURCE_APP,
        ]);

        $otherSignup = $this->createSignup($completedCheckedOut, $otherVolunteer);
        Attendance::create([
            'signup_id' => $otherSignup->id,
            'checkin_at' => now()->subHours(2),
            'checkout_at' => null,
            'status' => Attendance::STATUS_PENDING,
            'source' => Attendance::SOURCE_APP,
        ]);

        $response = $this->actingAs($volunteer)
            ->getJson('/api/my-tasks')
            ->assertOk();

        $this->assertSame(
            [$expiredPendingCheckout->id, $completedPendingCheckout->id],
            collect($response->json('data'))->pluck('id')->all(),
        );
    }

    public function test_my_tasks_includes_my_attendance_summary_for_caller(): void
    {
        $volunteer = $this->createVolunteer();
        $otherVolunteer = $this->createVolunteer();

        $notCheckedIn = $this->createOperation('2026-11-29 11:00:00');
        $checkedIn = $this->createOperation('2026-11-29 12:00:00');
        $confirmed = $this->createOperation('2026-11-29 13:00:00');

        $this->createSignup($notCheckedIn, $volunteer);
        $otherSignup = $this->createSignup($notCheckedIn, $otherVolunteer);
        Attendance::create([
            'signup_id' => $otherSignup->id,
            'checkin_at' => now()->subHour(),
            'checkout_at' => null,
            'status' => Attendance::STATUS_PENDING,
            'source' => Attendance::SOURCE_APP,
        ]);

        $checkedInSignup = $this->createSignup($checkedIn, $volunteer);
        $openAttendance = Attendance::create([
            'signup_id' => $checkedInSignup->id,
            'checkin_at' => now()->subMinutes(30),
            'checkout_at' => null,
            'status' => Attendance::STATUS_PENDING,
            'source' => Attendance::SOURCE_APP,
        ]);

        $confirmedSignup = $this->createSignup($confirmed, $volunteer);
        $confirmedAttendance = Attendance::create([
            'signup_id' => $confirmedSignup->id,
            'checkin_at' => now()->subHours(3),
            'checkout_at' => now()->subHour(),
            'status' => Attendance::STATUS_CONFIRMED,
            'source' => Attendance::SOURCE_APP,
        ]);

        $response = $this->actingAs($volunteer)
            ->getJson('/api/my-tasks')
            ->assertOk();

        $tasks = collect($response->json('data'))->keyBy('id');

        $this->assertNull($tasks[$notCheckedIn->id]['my_attendance']);

        $this->assertSame($openAttendance->id, $tasks[$checkedIn->id]['my_attendance']['id']);
        $this->assertSame(Attendance::STATUS_PENDING, $tasks[$checkedIn->id]['my_attendance']['status']);
        $this->assertNull($tasks[$checkedIn->id]['my_attendance']['checkout_at']);
        $this->assertSame(0, $tasks[$checkedIn->id]['my_attendance']['hours']);

        $this->assertSame($confirmedAttendance->id, $tasks[$confirmed->id]['my_attendance']['id']);
        $this->assertSame(Attendance::STATUS_CONFIRMED, $tasks[$confirmed->id]['my_attendance']['status']);
        $this->assertNotNull($tasks[$confirmed->id]['my_attendance']['checkout_at']);
        $this->assertEquals(2, $tasks[$confirmed->id]['my_attendance']['hours']);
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
        ?string $endsAt = null,
    ): Operation {
        $start = Carbon::parse($startsAt, 'Asia/Manila')->utc();
        $end = Carbon::parse($endsAt ?? $startsAt, 'Asia/Manila')->utc();

        if ($endsAt === null) {
            $end->addHours(4);
        }

        return Operation::create([
            'title' => 'Santolan Operation',
            'description' => 'Dummy operation details.',
            'location' => 'Santolan Multi-Purpose Hall',
            'starts_at' => $start,
            'ends_at' => $end,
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
