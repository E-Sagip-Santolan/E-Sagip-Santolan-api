<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add channel (general, dm, announcement) and recipient_id for admin PMs.
     */
    public function up(): void
    {
        Schema::table('admin_chat_messages', function (Blueprint $table) {
            $table->string('channel', 20)->default('general')->after('user_id');
            $table->foreignId('recipient_id')->nullable()->after('channel')->constrained('users')->nullOnDelete();

            $table->index('channel');
            $table->index('recipient_id');
        });
    }

    /**
     * Remove channel and recipient_id from admin_chat_messages.
     */
    public function down(): void
    {
        Schema::table('admin_chat_messages', function (Blueprint $table) {
            $table->dropIndex(['channel']);
            $table->dropConstrainedForeignId('recipient_id');
            $table->dropColumn('channel');
        });
    }
};
