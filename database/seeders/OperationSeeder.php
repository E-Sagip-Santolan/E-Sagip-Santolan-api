<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class OperationSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            return;
        }

        $creator = DB::table('users')->where('email', 'super@example.test')->value('id');

        $operations = [
            ['Flood Relief Distribution', 'Packing and distributing relief goods to affected families.', 'Santolan Covered Court', now()->addDays(2)->setTime(8, 0), 35, ['Relief Goods Packing', 'Donation Sorting']],
            ['Community Evacuation Drill', 'Barangay-wide evacuation drill and safety briefing.', 'Santolan Elementary School', now()->addDays(4)->setTime(7, 30), 50, ['Crowd Control & Ushering']],
            ['Post-Flood Medical Mission', 'Basic health checks and first aid for residents.', 'Barangay Health Center', now()->addDays(5)->setTime(9, 0), 25, ['Basic First Aid / CPR', 'Medical Professional']],
        ];

        foreach ($operations as [$title, $description, $location, $startsAt, $slots, $skills]) {
            DB::table('operations')->updateOrInsert(
                ['title' => $title],
                [
                    'description' => $description,
                    'location' => $location,
                    'starts_at' => $startsAt,
                    'volunteer_slots' => $slots,
                    'status' => 'scheduled',
                    'created_by' => $creator,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]
            );

            $operationId = DB::table('operations')->where('title', $title)->value('id');

            foreach ($skills as $skillName) {
                $skillId = DB::table('skills')->where('name', $skillName)->value('id');

                if ($skillId) {
                    DB::table('operation_skills')->updateOrInsert(
                        ['operation_id' => $operationId, 'skill_id' => $skillId],
                        []
                    );
                }
            }
        }
    }
}