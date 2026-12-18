<?php

use App\Models\FieldReport;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('field_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('title', 255);
            $table->text('description');
            $table->string('hazard_type', 32);
            $table->string('zone_code', 64);
            $table->string('location_detail', 255)->nullable();
            $table->text('photo_data')->nullable();
            $table->string('photo_mime', 100)->nullable();
            $table->unsignedInteger('photo_size')->nullable();
            $table->string('status', 32)->default(FieldReport::STATUS_PENDING_REVIEW);
            $table->string('admin_note', 500)->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->foreignId('converted_operation_id')->nullable()->constrained('operations')->nullOnDelete();
            $table->unsignedInteger('upvotes_count')->default(0);
            $table->timestamps();

            $table->index('hazard_type');
            $table->index('zone_code');
            $table->index('status');
            $table->index(['status', 'upvotes_count']);
        });

        Schema::create('field_report_upvotes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('field_report_id')->constrained('field_reports')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['field_report_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('field_report_upvotes');
        Schema::dropIfExists('field_reports');
    }
};
