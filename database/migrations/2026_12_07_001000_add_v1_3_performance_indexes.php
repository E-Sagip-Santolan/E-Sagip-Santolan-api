<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add composite performance indexes for E-Sagip 1.3 sort, filter, and archive queries.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->index(
                ['role', 'deleted_at', 'archived_at', 'status'],
                'users_role_deleted_archived_status_idx',
            );
            $table->index(
                ['role', 'archived_at', 'id'],
                'users_role_archived_id_idx',
            );
        });

        Schema::table('operations', function (Blueprint $table) {
            $table->index(
                ['archived_at', 'status', 'starts_at'],
                'operations_archived_status_starts_idx',
            );
            $table->index(
                ['archived_at', 'id'],
                'operations_archived_id_idx',
            );
        });
    }

    /**
     * Drop the E-Sagip 1.3 composite performance indexes.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex('users_role_deleted_archived_status_idx');
            $table->dropIndex('users_role_archived_id_idx');
        });

        Schema::table('operations', function (Blueprint $table) {
            $table->dropIndex('operations_archived_status_starts_idx');
            $table->dropIndex('operations_archived_id_idx');
        });
    }
};
