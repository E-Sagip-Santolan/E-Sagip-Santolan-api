<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class Version13And14SchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_version_1_3_composite_indexes_exist(): void
    {
        $this->assertTrue(Schema::hasIndex('users', ['role', 'deleted_at', 'archived_at', 'status']));
        $this->assertTrue(Schema::hasIndex('users', ['role', 'archived_at', 'id']));
        $this->assertTrue(Schema::hasIndex('operations', ['archived_at', 'status', 'starts_at']));
        $this->assertTrue(Schema::hasIndex('operations', ['archived_at', 'id']));
    }

    public function test_version_1_4_tables_and_user_auth_columns_exist(): void
    {
        $this->assertTrue(Schema::hasColumns('users', [
            'email_verified_at',
            'google_id',
            'auth_provider',
            'must_change_password',
        ]));

        $this->assertTrue(Schema::hasTable('email_verification_codes'));
        $this->assertTrue(Schema::hasColumns('email_verification_codes', [
            'id',
            'user_id',
            'code_hash',
            'expires_at',
            'attempts',
            'used_at',
            'created_at',
        ]));
        $this->assertTrue(Schema::hasIndex('email_verification_codes', ['user_id', 'expires_at']));

        $this->assertTrue(Schema::hasTable('password_reset_codes'));
        $this->assertTrue(Schema::hasColumns('password_reset_codes', [
            'id',
            'user_id',
            'code_hash',
            'expires_at',
            'attempts',
            'used_at',
            'created_at',
        ]));
        $this->assertTrue(Schema::hasIndex('password_reset_codes', ['user_id', 'expires_at']));
    }

    public function test_version_1_4_defaults_unique_google_id_and_cascade_deletes(): void
    {
        $user = User::factory()->create([
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
        ]);

        $freshUser = DB::table('users')->where('id', $user->id)->first();
        $this->assertSame('local', $freshUser->auth_provider);
        $this->assertFalse((bool) $freshUser->must_change_password);
        $this->assertNull($freshUser->google_id);

        DB::table('users')->where('id', $user->id)->update(['google_id' => 'google-sub-123']);

        $otherUser = User::factory()->create([
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
        ]);

        $this->expectException(QueryException::class);
        DB::table('users')->where('id', $otherUser->id)->update(['google_id' => 'google-sub-123']);
    }

    public function test_otp_tables_default_attempts_to_zero_and_cascade_on_user_delete(): void
    {
        $user = User::factory()->create([
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
        ]);

        $verifId = DB::table('email_verification_codes')->insertGetId([
            'user_id' => $user->id,
            'code_hash' => hash('sha256', '123456'),
            'expires_at' => now()->addMinutes(15),
        ]);

        $resetId = DB::table('password_reset_codes')->insertGetId([
            'user_id' => $user->id,
            'code_hash' => hash('sha256', '654321'),
            'expires_at' => now()->addMinutes(15),
        ]);

        $this->assertDatabaseHas('email_verification_codes', [
            'id' => $verifId,
            'attempts' => 0,
            'used_at' => null,
        ]);

        $this->assertDatabaseHas('password_reset_codes', [
            'id' => $resetId,
            'attempts' => 0,
            'used_at' => null,
        ]);

        $user->delete();

        $this->assertDatabaseMissing('email_verification_codes', ['id' => $verifId]);
        $this->assertDatabaseMissing('password_reset_codes', ['id' => $resetId]);
    }
}
