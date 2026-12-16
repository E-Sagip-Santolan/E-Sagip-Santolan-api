<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create the internal admin coordinator chat table.
     */
    public function up(): void
    {
        Schema::create('admin_chat_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->text('message');
            $table->timestamps();

            $table->index('created_at');
        });
    }

    /**
     * Drop the internal admin coordinator chat table.
     */
    public function down(): void
    {
        Schema::dropIfExists('admin_chat_messages');
    }
};
