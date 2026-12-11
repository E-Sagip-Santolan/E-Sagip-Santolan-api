<?php

namespace Database\Seeders;

use App\Models\TrainingModule;
use Illuminate\Database\Seeder;

class TrainingModuleSeeder extends Seeder
{
    public function run(): void
    {
        $modules = [
            [
                'slug' => 'post-flood-debris-and-drainage-safety',
                'title' => 'Post-Flood Debris, Wading & Drainage Safety',
                'hazard_type' => TrainingModule::HAZARD_FLOOD,
                'duration_minutes' => 4,
                'summary' => 'Essential PPE, electrical hazard checks, and leptospirosis prevention during Barangay Santolan post-flood clearing.',
                'lesson_points' => [
                    'Always wear closed rubber boots, thick work gloves, and a face mask before clearing flood mud or drainage debris.',
                    'Never wade near fallen Meralco wires, submerged outlets, or leaning utility poles—step back and escalate to the BDRRMC coordinator or 911.',
                    'Cover any open skin cuts with waterproof dressings and wash thoroughly with soap and clean water after your shift to reduce leptospirosis risk.',
                    'Work in pairs (buddy system) around open manholes, canals, and slippery riverbanks near Marikina River zones.',
                ],
                'quiz_questions' => [
                    [
                        'question' => 'Before starting a post-flood mud and drainage cleanup shift, which protective gear is mandatory?',
                        'options' => [
                            'Open sandals so water drains out quickly',
                            'Closed rubber boots, heavy work gloves, and a face mask',
                            'Regular cotton socks without footwear',
                            'No gear is needed once floodwater recedes',
                        ],
                        'correct_index' => 1,
                        'explanation' => 'Closed rubber boots, work gloves, and masks protect against sharp debris and contaminated flood mud.',
                    ],
                    [
                        'question' => 'What should you do if you spot a fallen electrical wire touching a puddle in your assigned sitio?',
                        'options' => [
                            'Move the wire aside with a wooden broomstick',
                            'Step over the puddle carefully and keep sweeping',
                            'Keep everyone back, do not touch the water, and alert the BDRRMC coordinator / 911 immediately',
                            'Pour dry sand directly over the live wire yourself',
                        ],
                        'correct_index' => 2,
                        'explanation' => 'Volunteers must never handle downed electrical lines; secure a safe distance and escalate immediately.',
                    ],
                    [
                        'question' => 'Why must volunteers cover skin cuts and wash immediately after post-flood operations?',
                        'options' => [
                            'To prevent leptospirosis and wound infections from contaminated flood residue',
                            'Only to keep uniforms looking neat for photos',
                            'Because check-out codes stop working otherwise',
                            'To avoid sunburn after rain',
                        ],
                        'correct_index' => 0,
                        'explanation' => 'Flood mud can carry Leptospira bacteria and pathogens that enter through broken skin.',
                    ],
                    [
                        'question' => 'How should volunteers operate near open drainage canals or low-visibility debris piles?',
                        'options' => [
                            'Work alone to cover more streets faster',
                            'Use the buddy system and stay within sight of your team lead',
                            'Enter deep drainage culverts without telling anyone',
                            'Skip the safety reminder briefing',
                        ],
                        'correct_index' => 1,
                        'explanation' => 'Working in pairs ensures immediate help if someone slips or encounters a hidden hazard.',
                    ],
                ],
                'passing_score' => 75,
                'is_active' => true,
                'sort_order' => 1,
            ],
            [
                'slug' => 'post-fire-rehab-and-relief-distribution',
                'title' => 'Post-Fire Site Safety & Fair Relief Distribution',
                'hazard_type' => TrainingModule::HAZARD_FIRE,
                'duration_minutes' => 4,
                'summary' => 'Safe post-fire cleanup after BFP clearance, respiratory protection, and accountable relief pack distribution.',
                'lesson_points' => [
                    'Enter post-fire recovery areas only after the Bureau of Fire Protection (BFP) and BDRRMC declare the structure cool and cleared.',
                    'Wear N95/protective masks, closed shoes, and gloves—ash, soot, nails, and brittle tin sheets cause respiratory irritation and puncture wounds.',
                    'During relief distribution, follow the BDRRMC roster and treat displaced residents with dignity; never post photos of victims online (RA 10173).',
                    'Report unstable walls, smoldering hotspots, or gas odors immediately instead of attempting structural demolition yourself.',
                ],
                'quiz_questions' => [
                    [
                        'question' => 'When may volunteers enter a burned residential zone for post-fire cleanup?',
                        'options' => [
                            'As soon as visible flames disappear',
                            'Only after BFP and the BDRRMC coordinator confirm the site is cleared for entry',
                            'Whenever a neighbor asks you to retrieve heavy appliances inside',
                            'Before firefighters finish overhaul',
                        ],
                        'correct_index' => 1,
                        'explanation' => 'Post-fire sites can hide re-ignition hotspots and weakened roofs until cleared by BFP and BDRRMC.',
                    ],
                    [
                        'question' => 'Which privacy rule applies when assisting fire-affected families at distribution points?',
                        'options' => [
                            'Post selfies with affected families on social media for awareness',
                            'Share household lists in public group chats',
                            'Protect resident dignity and never photograph or publish personal data of victims (RA 10173)',
                            'Collect extra ID photos on your personal phone',
                        ],
                        'correct_index' => 2,
                        'explanation' => 'RA 10173 and BDRRMC ethics strictly prohibit exposing affected residents or collecting unauthorized personal data.',
                    ],
                    [
                        'question' => 'You notice wispy smoke and heat rising from a debris pile during cleanup. What is the right action?',
                        'options' => [
                            'Dig into the pile with bare hands to check',
                            'Ignore it if it looks small',
                            'Halt clearing in that spot, alert the coordinator, and let trained responders handle the hotspot',
                            'Cover it with plastic tarps',
                        ],
                        'correct_index' => 2,
                        'explanation' => 'Hidden embers can flare up rapidly when exposed to oxygen; alert the coordinator immediately.',
                    ],
                    [
                        'question' => 'Why are masks and thick-soled footwear important during post-fire debris sorting?',
                        'options' => [
                            'Fine ash irritates airways and charred wood often hides upturned nails and glass',
                            'They are optional accessories',
                            'Only team leads need masks',
                            'Ash is completely harmless once dry',
                        ],
                        'correct_index' => 0,
                        'explanation' => 'Soot/ash inhalation and puncture injuries from nails/sheet metal are the top post-fire volunteer hazards.',
                    ],
                ],
                'passing_score' => 75,
                'is_active' => true,
                'sort_order' => 2,
            ],
            [
                'slug' => 'evacuation-support-and-volunteer-boundaries',
                'title' => 'Evacuation Center Support & Volunteer SOP Boundaries',
                'hazard_type' => TrainingModule::HAZARD_GENERAL,
                'duration_minutes' => 3,
                'summary' => 'Assisting evacuees safely, prioritizing vulnerable groups, check-in/out accountability, and medical/rescue escalation rules.',
                'lesson_points' => [
                    'Prioritize calm, respectful assistance for seniors, PWDs, pregnant women, and families with infants at Santolan evacuation centers.',
                    'Volunteers provide logistics and support—never diagnose illnesses, prescribe/dispense medicine doses, or perform technical rescue beyond your certification.',
                    'Always acknowledge the operation safety reminder, check in on site with the coordinator’s 6-digit code, and check out before leaving.',
                    'For any life-threatening medical emergency, unconscious person, or active fire/flood entrapment, call 911 and alert the BDRRMC desk immediately.',
                ],
                'quiz_questions' => [
                    [
                        'question' => 'An evacuee asks you what medicine dose to give for chest pain and dizziness. What must you do?',
                        'options' => [
                            'Guess a dose from your own medicine kit',
                            'Do not prescribe or give medical treatment advice; immediately alert the on-site health officer / BDRRMC or call 911',
                            'Tell them to ignore the symptoms until tomorrow',
                            'Look up a random dosage online',
                        ],
                        'correct_index' => 1,
                        'explanation' => 'Volunteers must never give medical diagnoses or medication doses; escalate immediately to medical personnel or 911.',
                    ],
                    [
                        'question' => 'How are your official Barangay Santolan volunteer service hours verified?',
                        'options' => [
                            'Hours are counted automatically just by tapping Join',
                            'Check in on site with the 6-digit code, check out after duty, and receive BDRRMC admin confirmation',
                            'Confirming before checking out',
                            'Messaging hours in group chat only',
                        ],
                        'correct_index' => 1,
                        'explanation' => 'Both check-in and check-out timestamps plus BDRRMC admin confirmation are required for verified hours and QR certificates.',
                    ],
                    [
                        'question' => 'Which evacuees should be guided to priority seating/assistance lanes during intake?',
                        'options' => [
                            'Only people you know personally',
                            'Senior citizens, PWDs, pregnant women, and caregivers with infants',
                            'Whoever shouts loudest in line',
                            'No priority lanes are used',
                        ],
                        'correct_index' => 1,
                        'explanation' => 'Vulnerable groups receive priority intake and accessible placement in evacuation centers.',
                    ],
                    [
                        'question' => 'If phone signal drops during heavy rain at an operation site, how should you record attendance in E-Sagip?',
                        'options' => [
                            'Skip checking in completely',
                            'Use E-Sagip offline check-in/check-out so it queues locally and syncs once connection returns',
                            'Share someone else’s account',
                            'Wait three weeks before reporting',
                        ],
                        'correct_index' => 1,
                        'explanation' => 'E-Sagip supports offline check-in and check-out queuing with automatic sync when connectivity resumes.',
                    ],
                ],
                'passing_score' => 75,
                'is_active' => true,
                'sort_order' => 3,
            ],
        ];

        foreach ($modules as $data) {
            TrainingModule::query()->updateOrCreate(
                ['slug' => $data['slug']],
                $data,
            );
        }
    }
}
