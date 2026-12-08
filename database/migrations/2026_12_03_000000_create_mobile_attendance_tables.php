<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mobile_attendance_sessions', function (Blueprint $table): void {
            $table->char('token_hash', 64)->primary();
            $table->foreignId('participant_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('email');
            $table->dateTime('expires_at')->index();
        });

        Schema::create('mobile_attendances', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('application_id')->constrained('participant_applications')->restrictOnDelete();
            $table->date('date')->index();
            $table->json('check_in');
            $table->json('check_out')->nullable();
            $table->unique(['application_id', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mobile_attendances');
        Schema::dropIfExists('mobile_attendance_sessions');
    }
};
