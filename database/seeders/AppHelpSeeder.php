<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class AppHelpSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            return;
        }

        $now = now();

        $entries = [
            [
                'title' => 'How to Register as a Volunteer',
                'body' => 'Open the E-Sagip mobile app, read and accept the Data Privacy Notice, fill in your account details, upload a clear photo of a valid ID, select your skills and availability, and submit your registration.',
                'keywords' => 'register, signup, sign up, account, rehistro, magparehistro, valid id',
            ],
            [
                'title' => 'Why Your Account Is Pending Approval',
                'body' => 'New volunteer accounts start as Pending until a Barangay Santolan BDRRMC administrator reviews your registration details and valid ID. You can sign in to view your status and will gain access to operations once approved.',
                'keywords' => 'pending, approval, approve, status, review, waiting, bakit pending',
            ],
            [
                'title' => 'How to Join an Operation',
                'body' => 'Approved volunteers can browse upcoming operations in the Operations tab, open an operation to view details and remaining slots, tick the safety reminder confirmation, and tap Join.',
                'keywords' => 'join, operation, sign up, slots, sali, sumali, operasyon',
            ],
            [
                'title' => 'About the Safety Reminder Confirmation',
                'body' => 'Before joining any operation, you must read and tick the safety reminder checkbox to confirm you understand the BDRRMC safety rules for that activity.',
                'keywords' => 'safety reminder, safety, checkbox, acknowledge, paalala, kaligtasan',
            ],
            [
                'title' => 'How to Cancel a Sign-Up',
                'body' => 'Open the operation from the Operations or My Tasks tab before its scheduled start time and tap Cancel Sign-Up. Cancelling frees your slot for another volunteer. Once an operation starts, you can no longer cancel.',
                'keywords' => 'cancel, cancel signup, leave, withdraw, kansela, magkansela',
            ],
            [
                'title' => 'How to Check In with an Operation Code',
                'body' => 'When an operation has started, open it in My Tasks, ask the BDRRMC coordinator on site for the 6-digit check-in code, enter the code, and submit to record your check-in time.',
                'keywords' => 'check in, checkin, code, 6-digit, attendance, time in, pasok',
            ],
            [
                'title' => 'How to Check Out of an Operation',
                'body' => 'After finishing your duty, open the operation in My Tasks and tap Check Out to record your check-out time. Your record stays Pending until an admin confirms it.',
                'keywords' => 'check out, checkout, time out, finish, tapos, uwi, attendance',
            ],
            [
                'title' => 'Where Your Volunteer Hours and History Appear',
                'body' => 'Open the Attendance or History section in the app to view your past check-ins, approval statuses, and total confirmed hours. Only admin-confirmed records with both check-in and check-out count toward total hours.',
                'keywords' => 'hours, total hours, history, attendance, oras, kasaysayan, confirmed',
            ],
        ];

        foreach ($entries as $entry) {
            DB::table('app_help_entries')->updateOrInsert(
                ['title' => $entry['title']],
                [
                    'body' => $entry['body'],
                    'keywords' => $entry['keywords'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]
            );
        }
    }
}
