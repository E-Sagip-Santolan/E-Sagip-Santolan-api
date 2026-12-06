<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendance', function (Blueprint $table) {
            $table->boolean('recorded_offline')->default(false);
            $table->timestamp('client_recorded_at')->nullable();
            $table->timestamp('client_checkout_at')->nullable();
            $table->timestamp('synced_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('attendance', function (Blueprint $table) {
            $table->dropColumn([
                'recorded_offline',
                'client_recorded_at',
                'client_checkout_at',
                'synced_at',
            ]);
        });
    }
};
