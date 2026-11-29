<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class TestDataSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            return;
        }

        $password = Hash::make('Password123');

        $superadminId = $this->user('Ramon Cruz', 'super@example.test', 'superadmin', 'approved', $password, null);
        $adminId = $this->user('Liza Ramos', 'admin@example.test', 'admin', 'approved', $password, $superadminId);

        foreach (['volunteer_approvals', 'community_publishing'] as $permission) {
            DB::table('admin_permissions')->updateOrInsert(
                ['user_id' => $adminId, 'permission' => $permission],
                []
            );
        }

        $volunteers = [
            ['Carla Mendoza', 'carla.mendoza@example.test', 'pending', '09171234501', 'Zone 1, Santolan', '1998-03-14', 'available', 'Barangay disaster response seminar', ['Relief Goods Packing', 'Inventory & Listing']],
            ['Ana Reyes', 'ana.reyes@example.test', 'pending', '09171234502', 'Zone 2, Santolan', '1995-07-22', 'available', 'Nursing graduate', ['Medical Professional', 'Psychological First Aid']],
            ['Maria Santos', 'maria.santos@example.test', 'approved', '09171234503', 'Zone 1, Santolan', '1992-11-05', 'available', 'Red Cross first aid training', ['Basic First Aid / CPR', 'Relief Goods Packing']],
            ['Juan Dela Cruz', 'juan.delacruz@example.test', 'approved', '09171234504', 'Zone 3, Santolan', '1989-01-30', 'on_operation', 'Boat operator license', ['Boat / Bangka Operator', 'Donation Sorting']],
            ['Miguel Garcia', 'miguel.garcia@example.test', 'approved', '09171234505', 'Zone 4, Santolan', '2000-09-18', 'unavailable', 'Professional driver license', ['Driver (4-Wheel / Truck / Van)', 'Debris Clearing & Heavy Lifting']],
        ];

        foreach ($volunteers as [$name, $email, $status, $phone, $area, $birthdate, $availability, $training, $skills]) {
            $id = $this->user($name, $email, 'volunteer', $status, $password, $status === 'approved' ? $superadminId : null);

            DB::table('volunteer_profiles')->updateOrInsert(
                ['user_id' => $id],
                [
                    'contact_number' => $phone,
                    'address_area' => $area,
                    'birthdate' => $birthdate,
                    'is_resident' => true,
                    'availability' => $availability,
                    'training' => $training,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]
            );

            foreach ($skills as $skillName) {
                $skillId = DB::table('skills')->where('name', $skillName)->value('id');

                if ($skillId) {
                    DB::table('volunteer_skills')->updateOrInsert(
                        ['user_id' => $id, 'skill_id' => $skillId],
                        []
                    );
                }
            }

            DB::table('consent_records')->updateOrInsert(
                ['user_id' => $id, 'policy_version' => 'v1'],
                ['accepted_at' => now()]
            );
        }
    }

    private function user(string $name, string $email, string $role, string $status, string $password, ?int $approvedBy): int
    {
        DB::table('users')->updateOrInsert(
            ['email' => $email],
            [
                'name' => $name,
                'password' => $password,
                'role' => $role,
                'status' => $status,
                'is_active' => true,
                'approved_by' => $status === 'approved' ? $approvedBy : null,
                'approved_at' => $status === 'approved' ? now() : null,
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );

        return (int) DB::table('users')->where('email', $email)->value('id');
    }
}