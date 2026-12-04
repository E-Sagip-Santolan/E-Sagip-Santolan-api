<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\CommunityItem;
use App\Models\Operation;
use App\Models\Signup;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DemoSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_demo_seeder_is_idempotent_and_creates_expected_demo_state(): void
    {
        $this->seed(DemoSeeder::class);
        $this->seed(DemoSeeder::class);

        $ongoing = Operation::where('title', 'Santolan Riverbank Monitoring')->first();
        $full = Operation::where('title', 'Emergency Supply Dispatch')->first();
        $completed = Operation::where('title', 'Post-Typhoon Relief Packing')->first();

        $this->assertNotNull($ongoing);
        $this->assertSame(Operation::DISPLAY_ONGOING, $ongoing->displayStatus());
        $this->assertSame('123456', $ongoing->checkin_code);

        $this->assertNotNull($full);
        $this->assertSame(Operation::STATUS_SCHEDULED, $full->displayStatus());
        $this->assertSame(1, $full->volunteer_slots);
        $this->assertSame($full->volunteer_slots, $full->activeSignups()->count());

        $this->assertNotNull($completed);
        $this->assertSame(Operation::STATUS_COMPLETED, $completed->status);

        $maria = User::where('email', 'maria.santos@example.test')->first();
        $juan = User::where('email', 'juan.delacruz@example.test')->first();
        $carla = User::where('email', 'carla.mendoza@example.test')->first();

        $this->assertNotNull($maria);
        $this->assertNotNull($juan);
        $this->assertNotNull($carla);
        $this->assertSame(User::STATUS_PENDING, $carla->status);

        $this->assertSame(2, Attendance::where('status', Attendance::STATUS_CONFIRMED)->count());
        $this->assertSame(1, Signup::where('operation_id', $full->id)->where('status', Signup::STATUS_SIGNED_UP)->count());

        $this->assertDatabaseHas('community_items', [
            'title' => 'Orange Rainfall Warning',
            'type' => CommunityItem::TYPE_EMERGENCY_ALERT,
            'status' => CommunityItem::STATUS_PUBLISHED,
        ]);
    }
}
