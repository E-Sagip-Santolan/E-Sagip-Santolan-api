<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('notifications')) {
            Schema::create('notifications', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('type', 64);
                $table->string('title', 255);
                $table->text('body');
                $table->json('bullets')->nullable();
                $table->timestamp('read_at')->nullable();
                $table->timestamp('created_at')->useCurrent();

                $table->index(['user_id', 'read_at']);
                $table->index(['user_id', 'created_at']);
                $table->index('type');
            });
        }

        Schema::create('operation_updates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('operation_id')->constrained('operations')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('title', 255);
            $table->text('body');
            $table->boolean('is_pinned')->default(true);
            $table->timestamp('created_at')->useCurrent();

            $table->index(['operation_id', 'is_pinned', 'created_at']);
        });

        Schema::create('operation_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('operation_id')->constrained('operations')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('body', 1000);
            $table->timestamp('created_at')->useCurrent();

            $table->index(['operation_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('operation_messages');
        Schema::dropIfExists('operation_updates');
    }
};
