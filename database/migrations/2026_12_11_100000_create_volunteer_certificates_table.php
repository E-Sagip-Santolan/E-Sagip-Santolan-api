<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create signed volunteer service-hour certificates verifiable through a public code.
     */
    public function up(): void
    {
        Schema::create('volunteer_certificates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('code', 32)->unique();
            $table->decimal('total_hours', 8, 2);
            $table->unsignedInteger('operations_count');
            $table->timestamp('issued_at');
            $table->string('hmac_signature', 64);

            $table->index(['user_id', 'issued_at'], 'volunteer_certificates_user_issued_idx');
        });
    }

    /**
     * Drop the volunteer certificates table.
     */
    public function down(): void
    {
        Schema::dropIfExists('volunteer_certificates');
    }
};
