<?php

namespace Tests\Feature;

use App\Models\AdminPermission;
use App\Models\EmergencyContact;
use App\Models\EvacuationCenter;
use App\Models\PreparednessTip;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CommunityCachingTest extends TestCase
{
    use RefreshDatabase;

    public function test_evacuation_centers_are_cached_and_invalidated_on_admin_edit(): void
    {
        $admin = $this->createCommunityAdmin();
        $volunteer = $this->createApprovedVolunteer();

        $center = EvacuationCenter::create([
            'name' => 'Santolan Covered Court',
            'address' => 'Santolan, Pasig City',
        ]);

        Sanctum::actingAs($volunteer);
        $this->getJson('/api/evacuation-centers')->assertOk()->assertJsonCount(1, 'data');
        $this->assertTrue(Cache::has(EvacuationCenter::CACHE_KEY));

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson('/api/evacuation-centers')->assertOk()->assertJsonCount(1, 'data');
        $this->assertCount(0, DB::getQueryLog());
        DB::disableQueryLog();

        Sanctum::actingAs($admin);
        $this->putJson("/api/admin/evacuation-centers/{$center->id}", [
            'name' => 'Santolan Elementary School',
            'address' => 'Santolan, Pasig City',
        ])->assertOk();

        $this->assertFalse(Cache::has(EvacuationCenter::CACHE_KEY));

        Sanctum::actingAs($volunteer);
        $this->getJson('/api/evacuation-centers')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Santolan Elementary School');
    }

    public function test_emergency_contacts_are_cached_and_invalidated_on_admin_create_and_delete(): void
    {
        $admin = $this->createCommunityAdmin();
        $volunteer = $this->createApprovedVolunteer();

        $contact = EmergencyContact::create([
            'name' => 'Barangay Santolan Hotline',
            'phone_number' => '09171234567',
            'category' => 'Barangay',
        ]);

        Sanctum::actingAs($volunteer);
        $this->getJson('/api/emergency-contacts')->assertOk()->assertJsonCount(1, 'data');
        $this->assertTrue(Cache::has(EmergencyContact::CACHE_KEY));

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson('/api/emergency-contacts')->assertOk()->assertJsonCount(1, 'data');
        $this->assertCount(0, DB::getQueryLog());
        DB::disableQueryLog();

        Sanctum::actingAs($admin);
        $this->postJson('/api/admin/emergency-contacts', [
            'name' => 'Pasig CDRRMO',
            'phone_number' => '0286430000',
            'category' => 'City',
        ])->assertCreated();

        $this->assertFalse(Cache::has(EmergencyContact::CACHE_KEY));

        Sanctum::actingAs($volunteer);
        $this->getJson('/api/emergency-contacts')->assertOk()->assertJsonCount(2, 'data');

        Sanctum::actingAs($admin);
        $this->deleteJson("/api/admin/emergency-contacts/{$contact->id}")->assertOk();

        Sanctum::actingAs($volunteer);
        $this->getJson('/api/emergency-contacts')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_preparedness_tips_are_cached_and_invalidated_on_admin_edit(): void
    {
        $admin = $this->createCommunityAdmin();
        $volunteer = $this->createApprovedVolunteer();

        $tip = PreparednessTip::create([
            'title' => 'Go Bag Essentials',
            'body' => 'Pack water, flashlight, and first aid kit.',
        ]);

        Sanctum::actingAs($volunteer);
        $this->getJson('/api/preparedness-tips')->assertOk()->assertJsonCount(1, 'data');
        $this->assertTrue(Cache::has(PreparednessTip::CACHE_KEY));

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson('/api/preparedness-tips')->assertOk()->assertJsonCount(1, 'data');
        $this->assertCount(0, DB::getQueryLog());
        DB::disableQueryLog();

        Sanctum::actingAs($admin);
        $this->putJson("/api/admin/preparedness-tips/{$tip->id}", [
            'title' => 'Updated Go Bag Essentials',
            'body' => 'Pack water, flashlight, and medicines.',
        ])->assertOk();

        $this->assertFalse(Cache::has(PreparednessTip::CACHE_KEY));

        Sanctum::actingAs($volunteer);
        $this->getJson('/api/preparedness-tips')
            ->assertOk()
            ->assertJsonPath('data.0.title', 'Updated Go Bag Essentials');
    }

    private function createCommunityAdmin(): User
    {
        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);

        AdminPermission::create([
            'user_id' => $admin->id,
            'permission' => AdminPermission::COMMUNITY_PUBLISHING,
        ]);

        return $admin;
    }

    private function createApprovedVolunteer(): User
    {
        return User::factory()->create([
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
    }
}
