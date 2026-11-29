<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('operations', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->text('description')->nullable();
            $table->string('location');
            $table->timestamp('starts_at');
            $table->unsignedInteger('volunteer_slots');
            $table->string('status')->default('scheduled');
            $table->string('checkin_code', 6)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['status', 'starts_at']);
        });

        DB::statement('ALTER TABLE operations ADD CONSTRAINT operations_slots_check CHECK (volunteer_slots >= 1)');
    }

    public function down(): void
    {
        Schema::dropIfExists('operations');
    }
};