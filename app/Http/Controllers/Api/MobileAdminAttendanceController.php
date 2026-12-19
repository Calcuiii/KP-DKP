<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ResolvesMobileSession;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\MobileAttendanceExcel;
use App\Services\MobileAttendanceLocation;
use App\Services\MobileAttendanceRoster;
use App\Services\MobileAttendanceSchedule;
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

    public function schedule(Request $request, MobileAttendanceSchedule $schedule): JsonResponse
    {
        $this->admin($request);

        return response()->json(['schedule' => $schedule->current()]);
    }

    public function updateSchedule(Request $request, MobileAttendanceSchedule $schedule): JsonResponse
    {
        $admin = $this->admin($request);
        $time = ['required', 'string', 'date_format:H:i'];
        $input = $request->validate([
            'revision' => ['required', 'integer', 'min:0'],
            'checkInOpens' => $time,
            'checkInDeadline' => $time,
            'checkOutOpens' => $time,
            'checkOutCloses' => $time,
        ], [
            'required' => 'Lengkapi seluruh jam presensi.',
            'date_format' => 'Gunakan format 24 jam, misalnya 15:30.',
        ]);

        return response()->json(['schedule' => $schedule->activate($input, $admin)]);
    }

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

    /** Hanya admin aktif yang boleh membuat tautan atau mengunduh rekap. */
    public function exportLink(Request $request): JsonResponse
    {
        $admin = $this->admin($request);
        $day = $this->day($request);
        if (! class_exists(\ZipArchive::class)) {
            $this->fail('Ekspor Excel belum tersedia. Minta pengelola mengaktifkan ekstensi ZIP pada server.', 422);
        }

        return response()->json([
            'url' => URL::temporarySignedRoute('mobile.admin.attendance.xlsx', now()->addMinutes(5), [
                'user' => $admin->id, 'date' => $day,
            ]),
            'filename' => MobileAttendanceExcel::filename($day),
        ]);
    }

    public function download(Request $request, User $user, MobileAttendanceExcel $excel): StreamedResponse
    {
        $this->requireHttps($request);
        $this->adminAccess($user);
        $day = $this->day($request);
        $bytes = $excel->generate($day, $this->roster->forDate($day));

        return response()->streamDownload(static function () use ($bytes): void {
            echo $bytes;
        }, MobileAttendanceExcel::filename($day), [
            'Content-Type' => MobileAttendanceExcel::MIME,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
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
