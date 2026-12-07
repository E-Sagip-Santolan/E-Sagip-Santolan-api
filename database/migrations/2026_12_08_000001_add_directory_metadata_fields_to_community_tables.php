<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add optional mobile directory metadata columns to community tables.
     */
    public function up(): void
    {
        Schema::table('evacuation_centers', function (Blueprint $table) {
            $table->string('status', 32)->default('open')->after('address');
            $table->string('capacity_summary')->nullable()->after('status');
            $table->string('phone_number')->nullable()->after('capacity_summary');
        });

        Schema::table('emergency_contacts', function (Blueprint $table) {
            $table->string('hours')->nullable()->after('category');
            $table->boolean('is_primary')->default(false)->after('hours');
        });

        Schema::table('preparedness_tips', function (Blueprint $table) {
            $table->string('badge', 100)->nullable()->after('keywords');
            $table->string('phase', 32)->nullable()->after('badge');
            $table->string('hazard', 100)->nullable()->after('phase');
            $table->json('checklist')->nullable()->after('hazard');
        });
    }

    /**
     * Remove mobile directory metadata columns from community tables.
     */
    public function down(): void
    {
        Schema::table('evacuation_centers', function (Blueprint $table) {
            $table->dropColumn(['status', 'capacity_summary', 'phone_number']);
        });

        Schema::table('emergency_contacts', function (Blueprint $table) {
            $table->dropColumn(['hours', 'is_primary']);
        });

        Schema::table('preparedness_tips', function (Blueprint $table) {
            $table->dropColumn(['badge', 'phase', 'hazard', 'checklist']);
        });
    }
};
