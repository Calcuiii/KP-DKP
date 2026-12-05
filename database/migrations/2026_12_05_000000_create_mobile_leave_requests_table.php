<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pengajuan izin/sakit peserta dari aplikasi mobile. Cukup tercatat (tanpa
 * persetujuan); admin hanya melihat dan menandai sudah dilihat. Lampiran
 * disimpan di disk privat `local` dengan nama acak.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mobile_leave_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('application_id')->constrained('participant_applications')->restrictOnDelete();
            $table->string('type', 10); // sick | permit
            $table->date('start_date');
            $table->date('end_date');
            $table->string('reason', 60)->nullable();
            $table->string('note', 500)->nullable();
            $table->string('attachment_path')->nullable();
            $table->string('attachment_mime', 100)->nullable();
            $table->unsignedInteger('attachment_size')->nullable();
            $table->dateTime('seen_at')->nullable();
            $table->foreignId('seen_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['application_id', 'start_date']);
            $table->index(['start_date', 'end_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mobile_leave_requests');
    }
};
