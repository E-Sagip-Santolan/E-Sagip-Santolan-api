<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('last_name', 80)->nullable()->after('name');
            $table->string('first_name', 80)->nullable()->after('last_name');
            $table->string('middle_name', 80)->nullable()->after('first_name');
            $table->string('name_extension', 20)->nullable()->after('middle_name');
            $table->string('rbac_preset', 40)->nullable()->after('role');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn([
                'last_name',
                'first_name',
                'middle_name',
                'name_extension',
                'rbac_preset',
            ]);
        });
    }
};
