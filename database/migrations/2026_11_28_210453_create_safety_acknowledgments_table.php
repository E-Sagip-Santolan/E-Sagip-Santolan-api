<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('safety_acknowledgments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('signup_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('reminder_version');
            $table->timestamp('acknowledged_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('safety_acknowledgments');
    }
};