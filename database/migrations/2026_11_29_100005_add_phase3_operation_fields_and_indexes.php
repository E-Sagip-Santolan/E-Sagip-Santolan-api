<?php

use Carbon\Carbon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const DEFAULT_SAFETY_REMINDER = 'Wear closed-toe shoes, follow BDRRMC safety protocols, and report to the team lead.';

    public function up(): void
    {
        Schema::table('operations', function (Blueprint $table) {
            $table->timestamp('ends_at')->nullable();
            $table->text('safety_reminder')->nullable();
            $table->string('safety_reminder_version')->default('1.0');
        });

        DB::table('operations')
            ->where(function ($query) {
                $query->whereNull('ends_at')
                    ->orWhereNull('safety_reminder');
            })
            ->orderBy('id')
            ->chunkById(100, function ($operations): void {
                foreach ($operations as $operation) {
                    $updates = [];

                    if ($operation->ends_at === null) {
                        $updates['ends_at'] = Carbon::parse($operation->starts_at)
                            ->addHours(4)
                            ->toDateTimeString();
                    }

                    if ($operation->safety_reminder === null) {
                        $updates['safety_reminder'] = self::DEFAULT_SAFETY_REMINDER;
                    }

                    if ($updates !== []) {
                        DB::table('operations')
                            ->where('id', $operation->id)
                            ->update($updates);
                    }
                }
            });

        Schema::table('operations', function (Blueprint $table) {
            $table->timestamp('ends_at')->nullable(false)->change();
            $table->text('safety_reminder')->nullable(false)->change();
            $table->index('status');
            $table->index('starts_at');
            $table->index('ends_at');
            $table->index(['status', 'starts_at', 'ends_at']);
        });

        Schema::table('operation_skills', function (Blueprint $table) {
            $table->index('skill_id');
        });

        Schema::table('signups', function (Blueprint $table) {
            $table->index('status');
            $table->index(['user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('signups', function (Blueprint $table) {
            $table->dropIndex('signups_status_index');
            $table->dropIndex('signups_user_id_status_index');
        });

        Schema::table('operation_skills', function (Blueprint $table) {
            $table->dropIndex('operation_skills_skill_id_index');
        });

        Schema::table('operations', function (Blueprint $table) {
            $table->dropIndex('operations_status_index');
            $table->dropIndex('operations_starts_at_index');
            $table->dropIndex('operations_ends_at_index');
            $table->dropIndex('operations_status_starts_at_ends_at_index');
            $table->dropColumn(['ends_at', 'safety_reminder', 'safety_reminder_version']);
        });
    }
};
