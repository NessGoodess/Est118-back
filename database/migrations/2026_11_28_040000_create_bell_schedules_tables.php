<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bell_audio_files', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('storage_path');
            $table->string('mime', 80);
            $table->unsignedInteger('duration_ms')->nullable();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('bell_schedules', function (Blueprint $table) {
            $table->id();
            $table->boolean('is_active')->default(true);
            $table->foreignId('default_audio_id')->nullable()->constrained('bell_audio_files')->nullOnDelete();
            $table->unsignedSmallInteger('default_play_duration_seconds')->default(20);
            $table->timestamps();
        });

        Schema::create('bell_schedule_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bell_schedule_id')->constrained('bell_schedules')->cascadeOnDelete();
            $table->time('time');
            $table->string('kind', 32);
            $table->string('label')->nullable();
            $table->foreignId('audio_id')->nullable()->constrained('bell_audio_files')->nullOnDelete();
            $table->unsignedSmallInteger('play_duration_seconds')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('enabled')->default(true);
            $table->timestamps();

            $table->unique(['bell_schedule_id', 'time']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bell_schedule_events');
        Schema::dropIfExists('bell_schedules');
        Schema::dropIfExists('bell_audio_files');
    }
};
