<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class OperationSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            return;
        }

        $this->call(SkillSeeder::class);

        $creator = DB::table('users')->where('email', 'super@example.test')->value('id');

        $operations = [
            [
                'Flood Clean-Up',
                'Clear mud and debris from community areas after flooding.',
                'Santolan Covered Court',
                now()->addDays(2)->setTime(8, 0),
                40,
                ['Mud Clearing & Sweeping', 'Debris Clearing & Heavy Lifting'],
            ],
            [
                'Relief Packing',
                'Pack and sort relief goods for affected families.',
                'Santolan Multi-Purpose Hall',
                now()->addDays(4)->setTime(8, 0),
                30,
                ['Relief Goods Packing', 'Donation Sorting'],
            ],
        ];

        foreach ($operations as [$title, $description, $location, $startsAt, $slots, $skills]) {
            $endsAt = $startsAt->copy()->addHours(4);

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
                    'status' => 'scheduled',
                    'created_by' => $creator,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]
            );

            $operationId = DB::table('operations')->where('title', $title)->value('id');

            if (! $operationId) {
                throw new RuntimeException("Unable to find seeded operation [{$title}].");
            }

            DB::table('operation_skills')->where('operation_id', $operationId)->delete();

            foreach ($skills as $skillName) {
                $skillId = DB::table('skills')->where('name', $skillName)->value('id');

                if (! $skillId) {
                    throw new RuntimeException("Unable to find seeded skill [{$skillName}].");
                }

                DB::table('operation_skills')->updateOrInsert(
                    ['operation_id' => $operationId, 'skill_id' => $skillId],
                    ['operation_id' => $operationId, 'skill_id' => $skillId]
                );
            }
        }
    }
}
