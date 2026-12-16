<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create the superadmin CMS settings table.
     */
    public function up(): void
    {
        Schema::create('cms_settings', function (Blueprint $table) {
            $table->id();
            $table->string('key', 100)->unique();
            $table->string('group', 40)->index();
            $table->string('label', 150);
            $table->text('value')->nullable();
            $table->string('value_type', 20)->default('text');
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    /**
     * Drop the superadmin CMS settings table.
     */
    public function down(): void
    {
        Schema::dropIfExists('cms_settings');
    }
};
