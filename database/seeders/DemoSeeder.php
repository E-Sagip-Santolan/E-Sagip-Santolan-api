<?php

namespace Database\Seeders;

use App\Models\Attendance;
use App\Models\CommunityItem;
use App\Models\Operation;
use App\Models\Signup;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class DemoSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            return;
        }

        $this->call([
            SkillSeeder::class,
            TestDataSeeder::class,
            CommunitySeeder::class,
            AppHelpSeeder::class,
        ]);

        $now = now();
        $superadminId = DB::table('users')->where('email', 'super@example.test')->value('id');
        $maria = User::query()->where('email', 'maria.santos@example.test')->first();
        $juan = User::query()->where('email', 'juan.delacruz@example.test')->first();
        $miguel = User::query()->where('email', 'miguel.garcia@example.test')->first();

        // Keep Carla Mendoza pending so she is always ready for the live approval demo.
        DB::table('users')
            ->where('email', 'carla.mendoza@example.test')
            ->update([
                'status' => User::STATUS_PENDING,
                'rejection_reason' => null,
                'approved_by' => null,
                'approved_at' => null,
                'updated_at' => $now,
            ]);

        // 1. Ongoing operation (started 1 hour ago, known check-in code 123456).
        $ongoingId = $this->upsertOperation(
            title: 'Santolan Riverbank Monitoring',
            description: 'Active flood-level monitoring and coordination along Marikina Riverbank.',
            location: 'Santolan Riverbank Post',
            startsAt: $now->copy()->subHour(),
            endsAt: $now->copy()->addHours(4),
            slots: 25,
            status: Operation::STATUS_SCHEDULED,
            checkinCode: '123456',
            createdBy: $superadminId,
        );

        // 2. Scheduled 1-slot operation (full-operation demo).
        $fullId = $this->upsertOperation(
            title: 'Emergency Supply Dispatch',
            description: 'Dispatch urgent hygiene kits to Zone 3 households.',
            location: 'Santolan Barangay Hall',
            startsAt: $now->copy()->addDays(2)->setTime(9, 0),
            endsAt: $now->copy()->addDays(2)->setTime(13, 0),
            slots: 1,
            status: Operation::STATUS_SCHEDULED,
            checkinCode: '654321',
            createdBy: $superadminId,
        );

        // 3. Completed operation with confirmed attendance & hours for Maria and Juan.
        $completedId = $this->upsertOperation(
            title: 'Post-Typhoon Relief Packing',
            description: 'Packed and inventoried family relief boxes after heavy rainfall.',
            location: 'Santolan Covered Court',
            startsAt: $now->copy()->subDays(3)->setTime(8, 0),
            endsAt: $now->copy()->subDays(3)->setTime(12, 0),
            slots: 30,
            status: Operation::STATUS_COMPLETED,
            checkinCode: '789012',
            createdBy: $superadminId,
        );

        if ($maria) {
            $this->upsertSignup($ongoingId, $maria->id, $now->copy()->subHours(2));

            $mariaCompletedSignupId = $this->upsertSignup($completedId, $maria->id, $now->copy()->subDays(4));
            $this->upsertConfirmedAttendance(
                signupId: $mariaCompletedSignupId,
                checkinAt: $now->copy()->subDays(3)->setTime(8, 0),
                checkoutAt: $now->copy()->subDays(3)->setTime(12, 0),
                confirmedBy: $superadminId,
            );
        }

        if ($juan) {
            $juanCompletedSignupId = $this->upsertSignup($completedId, $juan->id, $now->copy()->subDays(4));
            $this->upsertConfirmedAttendance(
                signupId: $juanCompletedSignupId,
                checkinAt: $now->copy()->subDays(3)->setTime(8, 15),
                checkoutAt: $now->copy()->subDays(3)->setTime(11, 45),
                confirmedBy: $superadminId,
            );
        }

        if ($miguel) {
            $this->upsertSignup($fullId, $miguel->id, $now->copy()->subHour());
        }

        // 4. Published emergency alert.
        DB::table('community_items')->updateOrInsert(
            ['title' => 'Orange Rainfall Warning'],
            [
                'type' => CommunityItem::TYPE_EMERGENCY_ALERT,
                'body' => 'PAGASA has raised an Orange Rainfall Warning over Metro Manila. Flooding is threatening in low-lying areas of Barangay Santolan. Stay alert and prepare for possible evacuation.',
                'status' => CommunityItem::STATUS_PUBLISHED,
                'published_by' => $superadminId,
                'published_at' => $now->copy()->subMinutes(30),
                'created_at' => $now,
                'updated_at' => $now,
            ]
        );

        foreach ([$maria, $juan, $miguel] as $volunteer) {
            $volunteer?->syncOperationAvailability();
        }
    }

    private function upsertOperation(
        string $title,
        string $description,
        string $location,
        mixed $startsAt,
        mixed $endsAt,
        int $slots,
        string $status,
        string $checkinCode,
        ?int $createdBy,
    ): int {
        $now = now();

        DB::table('operations')->updateOrInsert(
            ['title' => $title],
            [
                'description' => $description,
                'location' => $location,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'volunteer_slots' => $slots,
                'safety_reminder' => 'Wear closed-toe shoes, follow BDRRMC safety protocols, and report to the team lead.',
                'safety_reminder_version' => '1.0',
                'status' => $status,
                'checkin_code' => $checkinCode,
                'created_by' => $createdBy,
                'created_at' => $now,
                'updated_at' => $now,
            ]
        );

        return (int) DB::table('operations')->where('title', $title)->value('id');
    }

    private function upsertSignup(int $operationId, int $userId, mixed $createdAt): int
    {
        DB::table('signups')->updateOrInsert(
            [
                'operation_id' => $operationId,
                'user_id' => $userId,
            ],
            [
                'status' => Signup::STATUS_SIGNED_UP,
                'created_at' => $createdAt,
            ]
        );

        $signupId = (int) DB::table('signups')
            ->where('operation_id', $operationId)
            ->where('user_id', $userId)
            ->value('id');

        DB::table('safety_acknowledgments')->updateOrInsert(
            ['signup_id' => $signupId],
            [
                'reminder_version' => '1.0',
                'acknowledged_at' => $createdAt,
            ]
        );

        return $signupId;
    }

    private function upsertConfirmedAttendance(
        int $signupId,
        mixed $checkinAt,
        mixed $checkoutAt,
        ?int $confirmedBy,
    ): void {
        DB::table('attendance')->updateOrInsert(
            ['signup_id' => $signupId],
            [
                'checkin_at' => $checkinAt,
                'checkout_at' => $checkoutAt,
                'status' => Attendance::STATUS_CONFIRMED,
                'source' => Attendance::SOURCE_APP,
                'confirmed_by' => $confirmedBy,
                'confirmed_at' => $checkoutAt->copy()->addMinutes(15),
                'created_at' => $checkinAt,
                'updated_at' => $checkoutAt->copy()->addMinutes(15),
            ]
        );
    }
}
