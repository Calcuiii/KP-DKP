<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ResolvesMobileSession;
use App\Http\Controllers\Controller;
use App\Models\Participant;
use App\Models\ParticipantApplication;
use App\Models\User;
use App\Services\AttendanceParticipantLookup;
use App\Services\MobileAttendanceRoster;
use App\Services\MobileLeaveRequests;
use Carbon\CarbonImmutable;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Izin/sakit dari aplikasi mobile. Peserta mengirim dan melihat pengajuannya
 * sendiri; PJ/admin melihat, membuka lampiran, dan menandai sudah dilihat.
 * Tidak ada persetujuan dan tidak ada WhatsApp.
 */
final class MobileLeaveController extends Controller
{
    use ResolvesMobileSession;

    private const DISK = 'local';

    public function __construct(
        private MobileLeaveRequests $leaves,
        private AttendanceParticipantLookup $participants,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $application = $this->application($request);

        return response()->json([
            'requests' => $this->leaves->forApplication($application['id'])
                ->map(fn (object $row) => $this->leaves->present($row))->values(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $application = $this->application($request);
        $input = $request->validate([
            'type' => ['required', Rule::in(MobileLeaveRequests::TYPES)],
            'startDate' => ['required', 'date_format:Y-m-d'],
            'endDate' => ['nullable', 'date_format:Y-m-d'],
            'reason' => ['nullable', 'string', 'max:60'],
            'note' => ['nullable', 'string', 'max:500'],
            // Bukti wajib untuk sakit, opsional untuk izin.
            'attachment' => [
                Rule::requiredIf(fn () => $request->input('type') === 'sick'),
                'nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'mimetypes:image/jpeg,image/png,application/pdf', 'max:5120',
            ],
        ], [
            'attachment.required' => 'Lampirkan bukti, misalnya foto surat dokter.',
            'attachment.mimes' => 'Bukti harus berupa foto JPG/PNG atau PDF.',
            'attachment.mimetypes' => 'Bukti harus berupa foto JPG/PNG atau PDF.',
            'attachment.max' => 'Ukuran bukti maksimal 5 MB.',
        ]);
        $reason = $this->clean($input['reason'] ?? null);
        $note = $this->clean($input['note'] ?? null);
        if ($reason === null && $note === null) {
            $this->fail('Tulis keterangan singkat atau pilih salah satu alasan.', 422, 'LEAVE_NOTE_REQUIRED');
        }

        $start = $input['startDate'];
        $end = $input['endDate'] ?? $start;
        $today = CarbonImmutable::now(MobileAttendanceRoster::ZONE)->toDateString();
        if ($end < $start) {
            $this->fail('Tanggal selesai tidak boleh sebelum tanggal mulai.', 422, 'LEAVE_INVALID_RANGE');
        }
        if (CarbonImmutable::parse($start)->diffInDays(CarbonImmutable::parse($end)) + 1 > MobileLeaveRequests::MAX_DAYS) {
            $this->fail('Izin/sakit paling lama '.MobileLeaveRequests::MAX_DAYS.' hari dalam satu pengajuan.', 422, 'LEAVE_TOO_LONG');
        }
        if ($start < CarbonImmutable::parse($today)->subDays(7)->toDateString()
            || $start > CarbonImmutable::parse($today)->addDays(30)->toDateString()) {
            $this->fail('Tanggal mulai hanya boleh 7 hari ke belakang sampai 30 hari ke depan.', 422, 'LEAVE_OUT_OF_WINDOW');
        }
        if ($start < $application['start'] || $end > $application['end']) {
            $this->fail('Tanggal berada di luar periode magang.', 422, 'LEAVE_OUTSIDE_PERIOD');
        }

        $file = $request->file('attachment');
        $path = $file?->store('mobile-leave/'.$application['id'], self::DISK);
        if ($file !== null && ! is_string($path)) {
            $this->fail('Bukti belum dapat disimpan. Coba lagi.', 500);
        }

        try {
            $row = DB::transaction(function () use ($application, $input, $start, $end, $reason, $note, $file, $path): object {
                // Kunci kepesertaan agar dua pengajuan bersamaan tidak saling tumpang tindih.
                ParticipantApplication::query()->lockForUpdate()->findOrFail($application['id']);
                if ($this->leaves->overlaps($application['id'], $start, $end)) {
                    $this->fail('Sudah ada pengajuan izin/sakit pada tanggal itu.', 409, 'LEAVE_OVERLAP');
                }
                if ($this->leaves->checkedInBetween($application['id'], $start, $end)) {
                    $this->fail('Kamu sudah presensi masuk pada tanggal itu.', 409, 'LEAVE_ALREADY_CHECKED_IN');
                }
                $now = CarbonImmutable::now('UTC');
                $id = DB::table('mobile_leave_requests')->insertGetId([
                    'application_id' => $application['id'],
                    'type' => $input['type'],
                    'start_date' => $start,
                    'end_date' => $end,
                    'reason' => $reason,
                    'note' => $note,
                    'attachment_path' => $path,
                    'attachment_mime' => $file?->getMimeType(),
                    'attachment_size' => $file?->getSize(),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                return DB::table('mobile_leave_requests')->find($id);
            }, 3);
        } catch (\Throwable $exception) {
            if (is_string($path)) {
                Storage::disk(self::DISK)->delete($path);
            }
            throw $exception;
        }

        return response()->json($this->leaves->present($row), 201);
    }

    public function adminIndex(Request $request): JsonResponse
    {
        $this->admin($request);
        $day = $this->day($request);
        $rows = DB::table('mobile_leave_requests')
            ->join('participant_applications', 'participant_applications.id', '=', 'mobile_leave_requests.application_id')
            ->join('participants', 'participants.id', '=', 'participant_applications.participant_id')
            ->where('mobile_leave_requests.start_date', '<=', $day)
            ->where('mobile_leave_requests.end_date', '>=', $day)
            ->orderBy('participants.name')->orderBy('mobile_leave_requests.id')
            ->get(['mobile_leave_requests.*', 'participants.name as participant_name']);

        return response()->json([
            'date' => $day,
            'summary' => [
                'total' => $rows->count(),
                'sick' => $rows->where('type', 'sick')->count(),
                'permit' => $rows->where('type', 'permit')->count(),
                'unseen' => $rows->whereNull('seen_at')->count(),
            ],
            'requests' => $rows->map(fn (object $row) => $this->leaves->present($row, $row->participant_name))->values(),
        ]);
    }

    public function markSeen(Request $request, int $leave): JsonResponse
    {
        $admin = $this->admin($request);
        $row = $this->find($leave);
        if ($row->seen_at === null) {
            DB::table('mobile_leave_requests')->where('id', $leave)->update([
                'seen_at' => CarbonImmutable::now('UTC'), 'seen_by' => $admin->id, 'updated_at' => CarbonImmutable::now('UTC'),
            ]);
        }

        return response()->json($this->leaves->present($this->find($leave)));
    }

    /** Lampiran untuk pratinjau di aplikasi admin (butuh token admin). */
    public function attachment(Request $request, int $leave): StreamedResponse
    {
        $this->admin($request);

        return $this->stream($this->find($leave));
    }

    /** Tautan unduh bertanda tangan, berlaku 5 menit, untuk dibuka di peramban. */
    public function attachmentLink(Request $request, int $leave): JsonResponse
    {
        $admin = $this->admin($request);
        $row = $this->find($leave);
        if ($row->attachment_path === null) {
            $this->fail('Pengajuan ini tidak memiliki lampiran.', 404, 'LEAVE_NO_ATTACHMENT');
        }

        return response()->json([
            'url' => URL::temporarySignedRoute('mobile.admin.leave.download', now()->addMinutes(5), [
                'leave' => $row->id, 'user' => $admin->id,
            ]),
        ]);
    }

    public function download(Request $request, int $leave): StreamedResponse
    {
        $this->requireHttps($request);
        $admin = User::find($request->integer('user'));
        if ($admin === null) {
            $this->fail('Tautan tidak berlaku.', 403);
        }
        $this->adminAccess($admin);

        return $this->stream($this->find($leave), download: true);
    }

    private function stream(object $row, bool $download = false): StreamedResponse
    {
        $disk = Storage::disk(self::DISK);
        if ($row->attachment_path === null || ! $disk->exists($row->attachment_path)) {
            $this->fail('Lampiran tidak ditemukan.', 404, 'LEAVE_NO_ATTACHMENT');
        }
        $extension = match ($row->attachment_mime) {
            'application/pdf' => 'pdf', 'image/png' => 'png', default => 'jpg',
        };
        $name = 'bukti-'.($row->type === 'sick' ? 'sakit' : 'izin').'-'.substr($row->start_date, 0, 10).'.'.$extension;
        $headers = [
            'Content-Type' => $row->attachment_mime ?? 'application/octet-stream',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ];

        return $download
            ? $disk->download($row->attachment_path, $name, $headers)
            : $disk->response($row->attachment_path, $name, $headers);
    }

    private function find(int $leave): object
    {
        return DB::table('mobile_leave_requests')->find($leave)
            ?? $this->fail('Pengajuan tidak ditemukan.', 404);
    }

    /** @return array{id: int, start: string, end: string} */
    private function application(Request $request): array
    {
        $actor = $this->actor($request);
        if (! $actor instanceof Participant) {
            $this->fail('Izin/sakit hanya tersedia untuk akun peserta.', 403);
        }
        try {
            $data = $this->participants->forParticipant($actor, allowUnsetActivity: true);
        } catch (HttpResponseException) {
            $this->fail('Data magang belum lengkap atau belum dapat diverifikasi. Hubungi pengelola SI-MELAYUR.', 403, 'ACCESS_ENDED');
        }
        if ($data['is_active'] !== true) {
            $this->fail('Peserta belum diterima atau tidak aktif di SI-MELAYUR.', 403, 'ACCESS_ENDED');
        }

        return ['id' => (int) $data['id'], 'start' => $data['start_date'], 'end' => $data['end_date']];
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
        $input = $request->query('date');
        if ($input === null || $input === '') {
            return CarbonImmutable::now(MobileAttendanceRoster::ZONE)->toDateString();
        }
        $date = is_string($input) && preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $input)
            ? CarbonImmutable::createFromFormat('!Y-m-d', $input, MobileAttendanceRoster::ZONE) : false;
        if ($date === false || $date->toDateString() !== $input || $input < '2020-01-01') {
            $this->fail('Tanggal tidak valid.', 422, 'INVALID_DATE');
        }

        return $input;
    }

    private function clean(?string $value): ?string
    {
        $value = trim(preg_replace('/\s+/u', ' ', (string) $value) ?? '');

        return $value === '' ? null : $value;
    }
}
