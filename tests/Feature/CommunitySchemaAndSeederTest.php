<?php

namespace Tests\Feature;

use Database\Seeders\CommunitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CommunitySchemaAndSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_community_tables_have_expected_columns(): void
    {
        $this->assertTrue(Schema::hasColumns('community_items', [
            'id', 'type', 'title', 'body', 'status', 'published_by', 'published_at', 'created_at', 'updated_at',
        ]));

        $this->assertTrue(Schema::hasColumns('evacuation_centers', [
            'id', 'name', 'address', 'notes', 'updated_at',
        ]));

        $this->assertTrue(Schema::hasColumns('emergency_contacts', [
            'id', 'name', 'phone_number', 'category', 'updated_at',
        ]));

        $this->assertTrue(Schema::hasColumns('preparedness_tips', [
            'id', 'title', 'body', 'keywords', 'source', 'updated_at',
        ]));
    }

    public function test_community_seeder_is_idempotent_and_seeds_expected_rows(): void
    {
        $this->seed(CommunitySeeder::class);
        $this->seed(CommunitySeeder::class);

        $this->assertSame(3, DB::table('community_items')->count());
        $this->assertSame(2, DB::table('community_items')->where('status', 'published')->count());
        $this->assertSame(1, DB::table('community_items')->where('status', 'draft')->count());

        $this->assertSame(3, DB::table('evacuation_centers')->count());
        $this->assertSame(1, DB::table('emergency_contacts')->count());
        $this->assertSame('911', DB::table('emergency_contacts')->value('phone_number'));
        $this->assertSame(9, DB::table('preparedness_tips')->count());
    }
}
