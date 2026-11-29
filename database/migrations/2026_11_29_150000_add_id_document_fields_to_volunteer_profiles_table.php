<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add private valid ID document columns to volunteer_profiles.
     */
    public function up(): void
    {
        Schema::table('volunteer_profiles', function (Blueprint $table) {
            $table->longText('id_document_data')->nullable();
            $table->string('id_document_mime', 50)->nullable();
            $table->unsignedInteger('id_document_size')->nullable();
            $table->timestamp('id_document_uploaded_at')->nullable();
        });
    }

    /**
     * Remove valid ID document columns from volunteer_profiles.
     */
    public function down(): void
    {
        Schema::table('volunteer_profiles', function (Blueprint $table) {
            $table->dropColumn([
                'id_document_data',
                'id_document_mime',
                'id_document_size',
                'id_document_uploaded_at',
            ]);
        });
    }
};
