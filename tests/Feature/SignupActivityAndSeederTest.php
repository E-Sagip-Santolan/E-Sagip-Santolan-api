<?php

namespace Tests\Feature;

use App\Models\Operation;
use App\Models\Signup;
use App\Models\User;
use Database\Seeders\SignupSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SignupActivityAndSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_signup_and_cancel_sequence_logs_activity_and_enforces_slot_limit(): void
    {
        $volunteerA = User::factory()->create([
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        $volunteerA->volunteerProfile()->create([
            'contact_number' => '09170000001',
            'address_area' => 'Zone 1, Santolan',
            'birthdate' => '1995-01-01',
            'is_resident' => true,
            'availability' => 'available',
        ]);

        $volunteerB = User::factory()->create([
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        $volunteerB->volunteerProfile()->create([
            'contact_number' => '09170000002',
            'address_area' => 'Zone 2, Santolan',
            'birthdate' => '1996-01-01',
            'is_resident' => true,
            'availability' => 'available',
        ]);

        $operation = Operation::create([
            'title' => 'Single Slot Operation',
            'description' => 'Test slot locking.',
            'location' => 'Santolan Hall',
            'starts_at' => now()->addDays(2),
            'ends_at' => now()->addDays(2)->addHours(4),
            'volunteer_slots' => 1,
            'safety_reminder' => 'Follow safety rules.',
            'safety_reminder_version' => '1.0',
            'status' => Operation::STATUS_SCHEDULED,
        ]);

        // 1. Volunteer A joins -> 201 + signup_joined log.
        Sanctum::actingAs($volunteerA);
        $this->postJson("/api/operations/{$operation->id}/signup", [
            'safety_acknowledged' => true,
            'reminder_version' => '1.0',
        ])->assertStatus(201);

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $volunteerA->id,
            'action' => 'signup_joined',
            'module' => 'operations',
            'ip_address' => '127.0.0.1',
        ]);

        // 2. Volunteer B tries to join while full -> refused.
        Sanctum::actingAs($volunteerB);
        $this->postJson("/api/operations/{$operation->id}/signup", [
            'safety_acknowledged' => true,
            'reminder_version' => '1.0',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['operation']);

        // 3. Volunteer A cancels -> 200 + signup_cancelled log.
        Sanctum::actingAs($volunteerA);
        $this->postJson("/api/operations/{$operation->id}/cancel-signup")
            ->assertStatus(200);

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $volunteerA->id,
            'action' => 'signup_cancelled',
            'module' => 'operations',
            'ip_address' => '127.0.0.1',
        ]);

        // 4. Volunteer B can now join the freed slot -> 201 + signup_joined log.
        Sanctum::actingAs($volunteerB);
        $this->postJson("/api/operations/{$operation->id}/signup", [
            'safety_acknowledged' => true,
            'reminder_version' => '1.0',
        ])->assertStatus(201);

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $volunteerB->id,
            'action' => 'signup_joined',
            'module' => 'operations',
            'ip_address' => '127.0.0.1',
        ]);
    }

    public function test_signup_seeder_is_idempotent_and_seeds_demo_signups(): void
    {
        $this->seed(SignupSeeder::class);
        $this->seed(SignupSeeder::class);

        $operation = Operation::where('title', 'Flood Clean-Up')->first();
        $this->assertNotNull($operation);

        $maria = User::where('email', 'maria.santos@example.test')->first();
        $juan = User::where('email', 'juan.delacruz@example.test')->first();

        $this->assertNotNull($maria);
        $this->assertNotNull($juan);

        $this->assertDatabaseHas('signups', [
            'operation_id' => $operation->id,
            'user_id' => $maria->id,
            'status' => Signup::STATUS_SIGNED_UP,
        ]);

        $this->assertDatabaseHas('signups', [
            'operation_id' => $operation->id,
            'user_id' => $juan->id,
            'status' => Signup::STATUS_SIGNED_UP,
        ]);

        $this->assertSame(2, Signup::where('operation_id', $operation->id)->count());
    }
}
