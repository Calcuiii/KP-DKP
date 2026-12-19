<?php

namespace App\Services;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class MobileAttendanceSchedule
{
    private const TABLE = 'mobile_attendance_schedules';

    /** Batas yang dipakai catatan lama sebelum ada pengaturan jam di aplikasi. */
    public static function originalDeadline(): string
    {
        $value = (string) config('attendance.mobile.check_in_deadline');

        return preg_match('/\A([01]\d|2[0-3]):[0-5]\d\z/', $value) ? $value : '07:30';
    }

    public function current(): array
    {
        $row = Schema::hasTable(self::TABLE)
            ? DB::table(self::TABLE)->orderByDesc('revision')->first()
            : null;

        return [
            'revision' => (int) ($row->revision ?? 0),
            'checkInOpens' => $row->check_in_opens ?? '05:00',
            'checkInDeadline' => $row->check_in_deadline ?? self::originalDeadline(),
            'checkOutOpens' => $row->check_out_opens ?? '15:30',
            'checkOutCloses' => $row->check_out_closes ?? '18:00',
        ];
    }

    public function activate(array $input, User $admin): array
    {
        if (! Schema::hasTable(self::TABLE)) {
            $this->fail('Penyimpanan jadwal belum siap. Hubungi pengelola.', 409, 'SCHEDULE_UNAVAILABLE');
        }
        if ($input['checkInOpens'] >= $input['checkInDeadline']
            || $input['checkInDeadline'] >= $input['checkOutOpens']
            || $input['checkOutOpens'] >= $input['checkOutCloses']) {
            $this->fail('Urutkan jam masuk, batas tepat waktu, mulai pulang, dan batas pulang dalam satu hari.', 422, 'SCHEDULE_INVALID');
        }

        $current = $this->current();
        $next = ['revision' => $current['revision']] + $input;
        if ($next == $current) {
            return $current; // Permintaan ulang setelah respons terputus.
        }

        // Dua admin yang mengedit revisi sama tidak dapat saling menimpa.
        if ($current['revision'] !== (int) $input['revision']) {
            $this->conflict();
        }
        $next['revision']++;
        try {
            DB::table(self::TABLE)->insert([
                'revision' => $next['revision'],
                'check_in_opens' => $next['checkInOpens'],
                'check_in_deadline' => $next['checkInDeadline'],
                'check_out_opens' => $next['checkOutOpens'],
                'check_out_closes' => $next['checkOutCloses'],
                'activated_by' => $admin->id,
                'activated_at' => CarbonImmutable::now('UTC'),
            ]);
        } catch (UniqueConstraintViolationException) {
            $this->conflict();
        }

        return $next;
    }

    private function conflict(): never
    {
        $this->fail('Jadwal sudah diubah admin lain. Muat ulang sebelum mengedit.', 409, 'SCHEDULE_CHANGED');
    }

    /** Gunakan waktu server untuk menentukan jendela dan menyimpan batas saat masuk. */
    public function forAttendance(string $stage, CarbonImmutable $now): array
    {
        $schedule = $this->current();
        $time = $now->format('H:i');
        $opens = $schedule['checkInOpens'];
        $switch = $schedule['checkOutOpens'];
        $closes = $schedule['checkOutCloses'];
        if ($stage === 'check_in') {
            if ($time < $opens) {
                $this->fail("Presensi masuk dibuka pukul $opens WIB.", 422, 'CHECK_IN_NOT_OPEN');
            }
            if ($time >= $switch) {
                $this->fail("Presensi masuk sudah ditutup sejak pukul $switch WIB.", 422, 'CHECK_IN_CLOSED');
            }
        } elseif ($time < $switch) {
            $this->fail("Presensi pulang dibuka pukul $switch WIB.", 422, 'CHECK_OUT_NOT_OPEN');
        } elseif ($time > $closes) {
            $this->fail("Batas presensi pulang pukul $closes WIB sudah lewat.", 422, 'CHECK_OUT_CLOSED');
        }

        return $schedule;
    }

    private function fail(string $message, int $status, string $code): never
    {
        throw new HttpResponseException(response()->json(compact('message', 'code'), $status));
    }
}
