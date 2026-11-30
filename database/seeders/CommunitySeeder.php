<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class CommunitySeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            return;
        }

        $publisherId = DB::table('users')
            ->where('role', 'superadmin')
            ->value('id');

        $now = now();

        $items = [
            [
                'title' => 'Orange Rainfall Warning',
                'type' => 'emergency_alert',
                'body' => 'PAGASA has raised an Orange Rainfall Warning over Metro Manila. Flooding is threatening in low-lying areas of Barangay Santolan. Stay alert and prepare for possible evacuation.',
                'status' => 'published',
                'published_by' => $publisherId,
                'published_at' => $now->copy()->subHours(2),
            ],
            [
                'title' => 'Relief Distribution Schedule',
                'type' => 'announcement',
                'body' => 'Relief packs will be distributed at the Santolan Covered Court from 9:00 AM to 4:00 PM. Please bring your barangay ID or coordinate with your purok leader.',
                'status' => 'published',
                'published_by' => $publisherId,
                'published_at' => $now->copy()->subHour(),
            ],
            [
                'title' => 'Evacuation Safety Guidelines',
                'type' => 'advisory',
                'body' => 'Turn off the main electrical breaker before leaving your home, bring your emergency go-bag, and proceed calmly to the nearest designated evacuation center.',
                'status' => 'draft',
                'published_by' => null,
                'published_at' => null,
            ],
        ];

        foreach ($items as $item) {
            DB::table('community_items')->updateOrInsert(
                ['title' => $item['title']],
                [
                    'type' => $item['type'],
                    'body' => $item['body'],
                    'status' => $item['status'],
                    'published_by' => $item['published_by'],
                    'published_at' => $item['published_at'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]
            );
        }

        $centers = [
            [
                'name' => 'Santolan Covered Court',
                'address' => 'Evangelista St., Barangay Santolan, Pasig City',
                'notes' => 'Primary evacuation site and relief distribution hub.',
            ],
            [
                'name' => 'Santolan Elementary School',
                'address' => 'P. Burgos St., Barangay Santolan, Pasig City',
                'notes' => 'Classrooms open for families during heavy flooding.',
            ],
            [
                'name' => 'Barangay Health Center',
                'address' => 'Santolan Barangay Hall Compound, Pasig City',
                'notes' => 'First-aid station and priority shelter for seniors and infants.',
            ],
        ];

        foreach ($centers as $center) {
            DB::table('evacuation_centers')->updateOrInsert(
                ['name' => $center['name']],
                [
                    'address' => $center['address'],
                    'notes' => $center['notes'],
                    'updated_at' => $now,
                ]
            );
        }

        DB::table('emergency_contacts')->updateOrInsert(
            ['name' => 'National Emergency Hotline'],
            [
                'phone_number' => '911',
                'category' => 'Emergency',
                'updated_at' => $now,
            ]
        );

        $tips = [
            [
                'title' => 'Prepare an Emergency Go-Bag',
                'body' => 'Pack at least 3 days of drinking water, ready-to-eat food, flashlight, extra batteries, first-aid kit, important documents in a waterproof pouch, and maintenance medicines.',
                'source' => 'BDRRMC Santolan',
            ],
            [
                'title' => 'Know Your Nearest Evacuation Center',
                'body' => 'Identify the safest route from your street to Santolan Covered Court, Santolan Elementary School, or the Barangay Health Center before floodwaters rise.',
                'source' => 'BDRRMC Santolan',
            ],
            [
                'title' => 'Stay Updated on Weather Advisories',
                'body' => 'Monitor official PAGASA and Barangay Santolan BDRRMC advisories and avoid walking or driving through moving floodwater.',
                'source' => 'BDRRMC Santolan',
            ],
        ];

        foreach ($tips as $tip) {
            DB::table('preparedness_tips')->updateOrInsert(
                ['title' => $tip['title']],
                [
                    'body' => $tip['body'],
                    'source' => $tip['source'],
                    'updated_at' => $now,
                ]
            );
        }
    }
}
