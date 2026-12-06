<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('last_login_at')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->string('archive_reason')->nullable();
            $table->timestamp('deleted_at')->nullable();
            $table->timestamp('deletion_requested_at')->nullable();
            $table->timestamp('anonymized_at')->nullable();

            $table->index('last_login_at');
            $table->index('archived_at');
            $table->index('deleted_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['last_login_at']);
            $table->dropIndex(['archived_at']);
            $table->dropIndex(['deleted_at']);

            $table->dropColumn([
                'last_login_at',
                'archived_at',
                'archive_reason',
                'deleted_at',
                'deletion_requested_at',
                'anonymized_at',
            ]);
        });
    }
};
