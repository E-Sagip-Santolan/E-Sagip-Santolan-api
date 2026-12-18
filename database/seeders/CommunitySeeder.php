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
                'status' => 'open',
                'capacity_summary' => 'Approx. 500 evacuees',
                'notes' => 'Primary evacuation site and relief distribution hub.',
            ],
            [
                'name' => 'Santolan Elementary School',
                'address' => 'P. Burgos St., Barangay Santolan, Pasig City',
                'status' => 'open',
                'capacity_summary' => 'Approx. 950 evacuees',
                'notes' => 'Classrooms open for families during heavy flooding.',
            ],
            [
                'name' => 'Barangay Health Center',
                'address' => 'Santolan Barangay Hall Compound, Pasig City',
                'status' => 'standby',
                'capacity_summary' => 'Priority shelter (seniors/infants)',
                'notes' => 'First-aid station and priority shelter for seniors and infants.',
            ],
        ];

        foreach ($centers as $center) {
            DB::table('evacuation_centers')->updateOrInsert(
                ['name' => $center['name']],
                [
                    'address' => $center['address'],
                    'status' => $center['status'],
                    'capacity_summary' => $center['capacity_summary'],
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
                'hours' => '24/7',
                'is_primary' => true,
                'updated_at' => $now,
            ]
        );

        $tips = [
            [
                'title' => 'Prepare an Emergency Go-Bag',
                'body' => 'Pack at least 3 days of drinking water, ready-to-eat food, flashlight, extra batteries, first-aid kit, important documents in a waterproof pouch, and personal essentials.',
                'keywords' => 'go-bag, emergency kit, supplies, pagkain, tubig, flashlight, balde, bag',
                'source' => 'BDRRMC Santolan',
            ],
            [
                'title' => 'Know Your Nearest Evacuation Center',
                'body' => 'Identify the safest route from your street to Santolan Covered Court, Santolan Elementary School, or the Barangay Health Center before floodwaters rise.',
                'keywords' => 'evacuation center, shelter, likas, evacuation, covered court, school, health center',
                'source' => 'BDRRMC Santolan',
            ],
            [
                'title' => 'Stay Updated on Weather Advisories',
                'body' => 'Monitor official PAGASA and Barangay Santolan BDRRMC advisories and avoid walking or driving through moving floodwater.',
                'keywords' => 'weather, advisory, bagyo, ulan, pagasa, rainfall, warning, babala',
                'source' => 'BDRRMC Santolan',
            ],
            [
                'title' => 'Fire Safety and Response',
                'body' => 'If a fire starts, stay low under smoke, exit immediately using the nearest safe route, do not re-enter the building, and call 911 or the BDRRMC hotline from a safe place.',
                'keywords' => 'fire, sunog, smoke, usok, apoy, fire exit, emergency',
                'source' => 'Sample content, replace with BDRRMC-approved text',
            ],
            [
                'title' => 'Flood Safety Basics',
                'body' => 'Move to higher ground before floodwaters rise, turn off the main electrical breaker if instructed, and never walk, swim, or drive through moving floodwater.',
                'keywords' => 'flood, baha, tubig, flash flood, high ground, electrical, ulan',
                'source' => 'Sample content, replace with BDRRMC-approved text',
            ],
            [
                'title' => 'Earthquake Drop, Cover, and Hold',
                'body' => 'During shaking, drop to your hands and knees, cover your head and neck under sturdy furniture, and hold on until shaking stops. After shaking, evacuate calmly to an open area away from wires and walls.',
                'keywords' => 'earthquake, lindol, drop cover hold, aftershock, yanig, safe',
                'source' => 'Sample content, replace with BDRRMC-approved text',
            ],
            [
                'title' => 'Evacuation Basics',
                'body' => 'Evacuate early when Barangay Santolan BDRRMC issues an alert. Bring your go-bag, lock your home, follow barangay marshals, and check in at the nearest evacuation center.',
                'keywords' => 'evacuation, evacuate, likas, paglikas, shelter, marshal, alert',
                'source' => 'Sample content, replace with BDRRMC-approved text',
            ],
            [
                'title' => 'Go-Bag Checklist Essentials',
                'body' => 'Keep a whistle, flashlight, power bank, bottled water, non-perishable food, clean clothes, hygiene items, and copies of IDs in an easy-to-carry bag ready at all times.',
                'keywords' => 'go-bag, gobag, checklist, gamit, whistle, power bank, ids, bag',
                'source' => 'Sample content, replace with BDRRMC-approved text',
            ],
            [
                'title' => 'Emergency Medical Reporting & Readiness',
                'body' => 'Keep a stocked first-aid kit in your go-bag and save emergency hotlines ahead of time. For any injury, bleeding, or medical emergency, call 911 or Barangay Santolan BDRRMC immediately so trained responders can assist.',
                'keywords' => 'first aid, injury, bleeding, emergency, sugat, dumudugo, tulong, 911',
                'source' => 'BDRRMC Santolan',
            ],
        ];

        foreach ($tips as $tip) {
            DB::table('preparedness_tips')->updateOrInsert(
                ['title' => $tip['title']],
                [
                    'body' => $tip['body'],
                    'keywords' => $tip['keywords'],
                    'source' => $tip['source'],
                    'updated_at' => $now,
                ]
            );
        }
    }
}
