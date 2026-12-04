<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('classes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('academic_period_id')->constrained()->restrictOnDelete();
            $table->foreignId('course_id')->constrained()->restrictOnDelete();
            // Disalin dari kurikulum MK saat dibuat: dasar lingkup kaprodi tanpa join berlapis.
            $table->foreignId('study_program_id')->constrained()->restrictOnDelete();
            $table->string('section', 5);
            $table->unsignedSmallInteger('capacity');
            // Kolom turunan: hanya diubah dalam transaksi KRS (Sesi 3) dengan UPDATE bersyarat (rules/06 §4.3).
            $table->unsignedSmallInteger('enrolled_count')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['academic_period_id', 'course_id', 'section']);
            $table->index(['academic_period_id', 'study_program_id']);
        });

        Schema::create('class_lecturers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('class_id')->constrained('classes')->restrictOnDelete();
            $table->foreignId('lecturer_id')->constrained()->restrictOnDelete();
            $table->boolean('is_coordinator')->default(false);
            $table->timestamps();
            $table->unique(['class_id', 'lecturer_id']);
            $table->index('lecturer_id');
        });

        Schema::create('class_meetings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('class_id')->constrained('classes')->restrictOnDelete();
            $table->unsignedTinyInteger('day'); // 1 = Senin ... 7 = Minggu
            $table->string('starts_at', 5); // HH:MM 24 jam; urutan teks = urutan waktu
            $table->string('ends_at', 5);
            $table->foreignId('room_id')->constrained()->restrictOnDelete();
            $table->timestamps();
            $table->index(['room_id', 'day', 'starts_at']);
            $table->index('class_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('class_meetings');
        Schema::dropIfExists('class_lecturers');
        Schema::dropIfExists('classes');
    }
};
