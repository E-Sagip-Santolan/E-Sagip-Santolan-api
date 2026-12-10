<?php

use App\Models\Operation;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('operations', function (Blueprint $table) {
            $table->string('hazard_type', 32)->default(Operation::HAZARD_FLOOD)->after('location');
            $table->string('category', 64)->default(Operation::CATEGORY_POST_FLOOD_DEBRIS)->after('hazard_type');
            $table->string('zone_code', 64)->nullable()->after('category');

            $table->index('hazard_type');
            $table->index('category');
            $table->index('zone_code');
        });
    }

    public function down(): void
    {
        Schema::table('operations', function (Blueprint $table) {
            $table->dropIndex(['hazard_type']);
            $table->dropIndex(['category']);
            $table->dropIndex(['zone_code']);
            $table->dropColumn(['hazard_type', 'category', 'zone_code']);
        });
    }
};
