<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('volunteer_profiles', 'selfie_data')) {
            Schema::table('volunteer_profiles', function (Blueprint $table) {
                $table->text('selfie_data')->nullable()->after('id_document_uploaded_at');
                $table->string('selfie_mime', 100)->nullable()->after('selfie_data');
                $table->unsignedInteger('selfie_size')->nullable()->after('selfie_mime');
                $table->timestamp('selfie_uploaded_at')->nullable()->after('selfie_size');
            });
        }

        if (! Schema::hasColumn('users', 'rejection_reasons')) {
            Schema::table('users', function (Blueprint $table) {
                $table->json('rejection_reasons')->nullable()->after('rejection_reason');
            });
        }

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
    }

    public function down(): void
    {
        Schema::dropIfExists('notifications');

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('rejection_reasons');
        });

        Schema::table('volunteer_profiles', function (Blueprint $table) {
            $table->dropColumn([
                'selfie_data',
                'selfie_mime',
                'selfie_size',
                'selfie_uploaded_at',
            ]);
        });
    }
};
