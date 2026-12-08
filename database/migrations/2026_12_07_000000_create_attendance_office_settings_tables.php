<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Satu baris: area presensi yang sedang berlaku untuk peserta. Selama tabel
        // kosong, area dari .env (ATTENDANCE_OFFICE_*) tetap dipakai.
        Schema::create('attendance_office_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 100);
            $table->string('address')->nullable();
            $table->decimal('latitude', 10, 7);
            $table->decimal('longitude', 10, 7);
            $table->unsignedSmallInteger('radius_meters');
            $table->dateTime('activated_at');
            $table->foreignId('activated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // Riwayat setiap pengaktifan area: nilai lama dan nilai baru.
        Schema::create('attendance_office_setting_logs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('setting_id')->constrained('attendance_office_settings')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 20);
            $table->json('old_values')->nullable();
            $table->json('new_values');
            $table->dateTime('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_office_setting_logs');
        Schema::dropIfExists('attendance_office_settings');
    }
};
