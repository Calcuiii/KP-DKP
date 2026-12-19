<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mobile_attendance_schedules', function (Blueprint $table): void {
            // Setiap perubahan menambah satu baris. Revisi terbesar berlaku segera.
            $table->unsignedBigInteger('revision')->primary();
            $table->char('check_in_opens', 5);
            $table->char('check_in_deadline', 5);
            $table->char('check_out_opens', 5);
            $table->char('check_out_closes', 5);
            $table->foreignId('activated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('activated_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mobile_attendance_schedules');
    }
};
