<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add volunteer standby/Go-Bag/readiness tier fields and micro-training quiz tables.
     */
    public function up(): void
    {
        Schema::table('volunteer_profiles', function (Blueprint $table) {
            $table->boolean('standby_enabled')->default(false)->after('availability');
            $table->json('go_bag_checked_items')->nullable()->after('training');
            $table->timestamp('go_bag_updated_at')->nullable()->after('go_bag_checked_items');
            $table->string('readiness_tier', 32)->default('basic')->after('go_bag_updated_at');

            $table->index('standby_enabled', 'volunteer_profiles_standby_idx');
            $table->index('readiness_tier', 'volunteer_profiles_readiness_tier_idx');
        });

        Schema::create('training_modules', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 100)->unique();
            $table->string('title', 255);
            $table->string('hazard_type', 32)->default('general');
            $table->unsignedSmallInteger('duration_minutes')->default(4);
            $table->string('summary', 500);
            $table->json('lesson_points');
            $table->json('quiz_questions');
            $table->unsignedSmallInteger('passing_score')->default(75);
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['is_active', 'sort_order'], 'training_modules_active_sort_idx');
            $table->index('hazard_type', 'training_modules_hazard_idx');
        });

        Schema::create('training_completions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('training_module_id')->constrained('training_modules')->cascadeOnDelete();
            $table->unsignedSmallInteger('score_percent');
            $table->boolean('passed')->default(false);
            $table->unsignedInteger('attempts')->default(1);
            $table->timestamp('passed_at')->nullable();
            $table->timestamp('last_attempt_at');

            $table->unique(['user_id', 'training_module_id'], 'training_completions_user_module_unique');
            $table->index(['user_id', 'passed'], 'training_completions_user_passed_idx');
        });
    }

    /**
     * Reverse the readiness and micro-training tables and columns.
     */
    public function down(): void
    {
        Schema::dropIfExists('training_completions');
        Schema::dropIfExists('training_modules');

        Schema::table('volunteer_profiles', function (Blueprint $table) {
            $table->dropIndex('volunteer_profiles_standby_idx');
            $table->dropIndex('volunteer_profiles_readiness_tier_idx');
            $table->dropColumn([
                'standby_enabled',
                'go_bag_checked_items',
                'go_bag_updated_at',
                'readiness_tier',
            ]);
        });
    }
};
