<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ResolvesMobileSession;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\MobileAttendanceLocation;
use App\Services\MobileAttendanceRoster;
use App\Services\MobileLeaveRequests;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Monitoring presensi untuk akun PJ/admin di aplikasi mobile. Semua akun
 * admin/superadmin aktif melihat seluruh peserta: SI-MELAYUR belum menyimpan
 * relasi PJ ke peserta bimbingan.
 */
final class MobileAdminAttendanceController extends Controller
{
    use ResolvesMobileSession;

    public function __construct(private MobileAttendanceRoster $roster) {}

    public function index(Request $request): JsonResponse
    {
        $this->admin($request);
        $day = $this->day($request);
        $rows = $this->roster->forDate($day);

        return response()->json([
            'date' => $day,
            'checkInDeadline' => $this->roster->deadline(),
            'summary' => $this->roster->summary($rows),
            'participants' => $rows,
            'permissionsTracked' => true,
        ]);
    }

    public function show(
        Request $request, int $application, MobileAttendanceLocation $location, MobileLeaveRequests $leaves,
    ): JsonResponse
    {
        $this->admin($request);
        $day = $this->day($request);
        $row = $this->roster->find($application, $day);
        if ($row === null) {
            $this->fail('Peserta tidak ditemukan.', 404);
        }

        return response()->json([
            'date' => $day,
            'checkInDeadline' => $this->roster->deadline(),
            'participant' => $row,
            'placement' => null,
            'supervisor' => null,
            'permissions' => $leaves->forApplication($application, 20)
                ->map(fn (object $leave) => $leaves->present($leave))->values(),
            'permissionsTracked' => true,
            'office' => $location->office(),
        ]);
    }

    /** Tautan unduh CSV bertanda tangan, berlaku 5 menit, untuk dibuka di peramban. */
    public function exportLink(Request $request): JsonResponse
    {
        $admin = $this->admin($request);
        $day = $this->day($request);

        return response()->json([
            'url' => URL::temporarySignedRoute('mobile.admin.attendance.csv', now()->addMinutes(5), [
                'user' => $admin->id, 'date' => $day,
            ]),
            'filename' => "presensi-{$day}.csv",
        ]);
    }

    public function csv(Request $request, User $user): StreamedResponse
    {
        $this->requireHttps($request);
        $this->adminAccess($user);
        $day = $this->day($request);
        $rows = $this->roster->forDate($day);
        $labels = [
            'onTime' => 'Tepat waktu', 'late' => 'Terlambat', 'notCheckedIn' => 'Belum masuk',
            'permission' => 'Izin/Sakit',
        ];
        $time = fn (?array $sample) => $sample
            ? CarbonImmutable::parse($sample['at'])->timezone(MobileAttendanceRoster::ZONE)->format('H:i') : '';
        // Cegah formula spreadsheet dari data teks bebas.
        $cell = fn (?string $value) => preg_match('/\A[=+\-@\t\r]/', (string) $value) ? "'".$value : (string) $value;

        return response()->streamDownload(function () use ($rows, $day, $labels, $time, $cell): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Tanggal', 'Nama', 'Email', 'Institusi', 'Kegiatan', 'Masuk', 'Keluar', 'Status'], escape: '');
            foreach ($rows as $row) {
                fputcsv($out, [
                    $day, $cell($row['name']), $cell($row['email']), $cell($row['institution']), $cell($row['activity']),
                    $time($row['checkIn']), $time($row['checkOut']), $labels[$row['status']],
                ], escape: '');
            }
            fclose($out);
        }, "presensi-{$day}.csv", [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    private function admin(Request $request): User
    {
        $actor = $this->actor($request);
        if (! $actor instanceof User) {
            $this->fail('Halaman ini hanya untuk akun PJ/admin.', 403);
        }

        return $actor;
    }

    private function day(Request $request): string
    {
        $today = CarbonImmutable::now(MobileAttendanceRoster::ZONE)->toDateString();
        $input = $request->query('date');
        if ($input === null || $input === '') {
            return $today;
        }
        $date = is_string($input) && preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $input)
            ? CarbonImmutable::createFromFormat('!Y-m-d', $input, MobileAttendanceRoster::ZONE) : false;
        if ($date === false || $date->toDateString() !== $input || $input > $today || $input < '2020-01-01') {
            $this->fail('Tanggal presensi tidak valid.', 422, 'INVALID_DATE');
        }

        return $input;
    }
}
