<?php

namespace Database\Seeders;

use App\Models\Operation;
use App\Models\Signup;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class SignupSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            return;
        }

        $operation = Operation::query()->where('title', 'Flood Clean-Up')->first();

        if (! $operation) {
            $this->call(OperationSeeder::class);
            $operation = Operation::query()->where('title', 'Flood Clean-Up')->first();
        }

        if (! $operation) {
            return;
        }

        $emails = [
            'maria.santos@example.test',
            'juan.delacruz@example.test',
        ];

        $volunteers = User::query()->whereIn('email', $emails)->get();

        if ($volunteers->count() < count($emails)) {
            $this->call(TestDataSeeder::class);
            $volunteers = User::query()->whereIn('email', $emails)->get();
        }

        foreach ($volunteers as $volunteer) {
            DB::table('signups')->updateOrInsert(
                [
                    'operation_id' => $operation->id,
                    'user_id' => $volunteer->id,
                ],
                [
                    'status' => Signup::STATUS_SIGNED_UP,
                    'created_at' => now(),
                ]
            );

            $signupId = DB::table('signups')
                ->where('operation_id', $operation->id)
                ->where('user_id', $volunteer->id)
                ->value('id');

            if ($signupId) {
                DB::table('safety_acknowledgments')->updateOrInsert(
                    ['signup_id' => $signupId],
                    [
                        'reminder_version' => $operation->safety_reminder_version,
                        'acknowledged_at' => now(),
                    ]
                );
            }

            $volunteer->syncOperationAvailability();
        }
    }
}
