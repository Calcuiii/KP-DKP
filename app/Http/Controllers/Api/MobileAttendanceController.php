<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Participant;
use App\Models\ParticipantApplication;
use App\Models\User;
use App\Services\AttendanceParticipantLookup;
use App\Services\MobileAttendanceLocation;
use App\Services\MobileGoogleIdentity;
use Carbon\CarbonImmutable;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

final class MobileAttendanceController extends Controller
{
    public function __construct(
        private AttendanceParticipantLookup $participants,
        private MobileAttendanceLocation $location,
    ) {}

    public function login(Request $request, MobileGoogleIdentity $google): JsonResponse
    {
        $this->requireHttps($request);
        $input = $request->validate(['idToken' => ['required', 'string', 'max:8192']]);
        if (! config('attendance.mobile.google_client_id')) {
            $this->fail('Login Google belum dikonfigurasi oleh pengelola.', 503);
        }

        try {
            $email = $google->email($input['idToken']);
        } catch (\InvalidArgumentException $exception) {
            $email = null;
        } catch (\RuntimeException $exception) {
            $this->fail('Layanan verifikasi Google belum dapat dihubungi. Coba kembali.', 503);
        }
        if ($email === null) {
            $this->fail('Akun Google tidak dapat diverifikasi. Gunakan akun Gmail atau Google Workspace yang terdaftar.', 401);
        }

        $participants = Participant::query()->whereRaw('LOWER(email) = ?', [$email])->limit(2)->get();
        $admins = User::query()->whereRaw('LOWER(email) = ?', [$email])->limit(2)->get();
        if ($participants->count() + $admins->count() !== 1) {
            $this->fail('Akun belum terdaftar atau perlu dikonfirmasi oleh pengelola SI-MELAYUR.', 403);
        }

        $participant = $participants->first();
        $admin = $admins->first();
        $access = $participant ? $this->participantAccess($participant) : $this->adminAccess($admin);
        $token = Str::random(64);
        $utc = CarbonImmutable::now('UTC');
        DB::table('mobile_attendance_sessions')->where('expires_at', '<=', $utc)->delete();
        DB::table('mobile_attendance_sessions')->insert([
            'token_hash' => hash('sha256', $token),
            'participant_id' => $participant?->id,
            'user_id' => $admin?->id,
            'email' => $email,
            'expires_at' => $utc->addHours(12),
        ]);

        return response()->json(['token' => $token, 'access' => $access]);
    }

    /**
     * Masuk PJ/admin dengan email dan kata sandi. Hanya akun User berperan
     * admin/superadmin yang aktif; sesi dan payload sama dengan login Google.
     */
    public function loginAdmin(Request $request): JsonResponse
    {
        $this->requireHttps($request);
        $input = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:255'],
            'device_name' => ['nullable', 'string', 'max:100'],
        ]);
        $email = mb_strtolower(trim($input['email']));
        $key = 'mobile-admin-login:'.hash('sha256', $email.'|'.$request->ip());
        if (RateLimiter::tooManyAttempts($key, 5)) {
            $this->fail('Terlalu banyak percobaan. Coba lagi nanti.', 429, 'TOO_MANY_ATTEMPTS');
        }

        $admin = User::query()->whereRaw('LOWER(email) = ?', [$email])->first();
        $hash = $admin?->password;
        if (is_string($hash) && $hash !== '') {
            $valid = Hash::check($input['password'], $hash);
        } else {
            // Samakan beban kerja agar waktu respons tidak membocorkan email terdaftar.
            Hash::make(Str::random(32));
            $valid = false;
        }
        if (! $valid || ! $admin->isAdmin() || $admin->status !== 'Aktif') {
            RateLimiter::hit($key, 60);
            $this->fail('Email atau kata sandi salah.', 401, 'INVALID_CREDENTIALS');
        }
        RateLimiter::clear($key);

        $access = $this->adminAccess($admin);
        $token = Str::random(64);
        $utc = CarbonImmutable::now('UTC');
        DB::table('mobile_attendance_sessions')->where('expires_at', '<=', $utc)->delete();
        DB::table('mobile_attendance_sessions')->insert([
            'token_hash' => hash('sha256', $token),
            'participant_id' => null,
            'user_id' => $admin->id,
            'email' => mb_strtolower(trim($admin->email)),
            'expires_at' => $utc->addHours(12),
        ]);

        return response()->json(['token' => $token, 'access' => $access]);
    }

    public function logout(Request $request): JsonResponse
    {
        $hash = $this->tokenHash($request);
        DB::table('mobile_attendance_sessions')->where('token_hash', $hash)->delete();

        return response()->json(['loggedOut' => true]);
    }

    public function history(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        if ($actor instanceof User) {
            $day = CarbonImmutable::now('Asia/Jakarta')->toDateString();
            $rows = DB::table('mobile_attendances')
                ->join('participant_applications', 'participant_applications.id', '=', 'mobile_attendances.application_id')
                ->join('participants', 'participants.id', '=', 'participant_applications.participant_id')
                ->where('mobile_attendances.date', $day)
                ->orderBy('participants.name')
                ->orderBy('mobile_attendances.id')
                ->limit(201)
                ->get(['mobile_attendances.*', 'participants.name as participant_name']);

            return response()->json([
                'date' => $day,
                'records' => $rows->take(200)->map($this->record(...))->values(),
                'limited' => $rows->count() > 200,
            ]);
        }

        $access = $this->participantAccess($actor);
        $records = DB::table('mobile_attendances')->where('application_id', $access['applicationId'])
            ->orderByDesc('date')->limit(31)->get()->map($this->record(...));

        return response()->json(['records' => $records, 'office' => $this->location->office()]);
    }

    public function store(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        if (! $actor instanceof Participant) {
            $this->fail('Presensi hanya tersedia untuk akun peserta.', 403);
        }
        $input = $request->validate(['stage' => ['required', 'in:checkIn,checkOut']]);
        $stage = $input['stage'] === 'checkIn' ? 'check_in' : 'check_out';
        $now = CarbonImmutable::now('Asia/Jakarta');
        $day = $now->toDateString();
        $access = $this->participantAccess($actor, $day);
        $record = DB::transaction(function () use ($request, $actor, $access, $stage, $now, $day): array {
            // Serialize requests for the same application even before the daily row exists.
            $application = ParticipantApplication::query()->lockForUpdate()->find($access['applicationId']);
            if (! $application || $this->participantAccess($actor, $day)['applicationId'] !== (string) $application->id) {
                $this->fail('Status kepesertaan telah berubah. Masuk kembali.', 403);
            }

            $key = ['application_id' => $application->id, 'date' => $day];
            $record = DB::table('mobile_attendances')->where($key)->first();
            if ($record && $record->{$stage} !== null) {
                return $this->record($record) + ['duplicate' => true];
            }
            if ($stage === 'check_out' && $record === null) {
                $this->fail('Lakukan presensi masuk terlebih dahulu.', 409);
            }

            $sample = $this->location->sample($request->only(['latitude', 'longitude', 'accuracy', 'isMocked', 'capturedAt']), $now);
            $payload = [$stage => json_encode($sample, JSON_THROW_ON_ERROR)];
            if ($record === null) {
                DB::table('mobile_attendances')->insert($key + $payload);
            } else {
                DB::table('mobile_attendances')->where($key)->update($payload);
            }

            return $this->record(DB::table('mobile_attendances')->where($key)->first()) + ['duplicate' => false];
        }, 3);

        return response()->json($record);
    }

    private function participantAccess(Participant $participant, ?string $day = null): array
    {
        try {
            $data = $this->participants->forParticipant($participant, allowUnsetActivity: true);
        } catch (HttpResponseException $exception) {
            $this->fail('Data magang belum lengkap atau belum dapat diverifikasi. Hubungi pengelola SI-MELAYUR.', 403, 'ACCESS_ENDED');
        }
        $day ??= CarbonImmutable::now('Asia/Jakarta')->toDateString();
        if ($data['is_active'] !== true) {
            $this->fail('Peserta belum diterima atau tidak aktif di SI-MELAYUR.', 403, 'ACCESS_ENDED');
        }
        if ($day < $data['start_date'] || $day > $data['end_date']) {
            $this->fail('Tanggal saat ini berada di luar periode magang.', 403, 'ACCESS_ENDED');
        }

        return [
            'role' => 'participant',
            'name' => $data['full_name'],
            'email' => $data['email'],
            'applicationId' => $data['id'],
            'institution' => $participant->institution,
            'startDate' => $data['start_date'],
            'endDate' => $data['end_date'],
        ];
    }

    private function adminAccess(User $admin): array
    {
        if (! $admin->isAdmin() || $admin->status !== 'Aktif') {
            $this->fail('Akses admin SI-MELAYUR tidak aktif.', 403, 'ACCESS_ENDED');
        }

        return ['role' => 'admin', 'name' => $admin->name, 'email' => $admin->email];
    }

    private function actor(Request $request): Participant|User
    {
        $session = DB::table('mobile_attendance_sessions')->where('token_hash', $this->tokenHash($request))
            ->where('expires_at', '>', CarbonImmutable::now('UTC'))->first();
        if ($session === null) {
            $this->fail('Sesi berakhir. Silakan masuk kembali.', 401);
        }
        $actor = $session->participant_id !== null
            ? Participant::find($session->participant_id)
            : User::find($session->user_id);
        if ($actor === null || mb_strtolower(trim($actor->email)) !== $session->email) {
            $this->fail('Akun telah berubah. Silakan masuk kembali.', 401);
        }
        if ($actor instanceof User) {
            $this->adminAccess($actor);
        }

        return $actor;
    }

    private function tokenHash(Request $request): string
    {
        $this->requireHttps($request);
        $token = $request->bearerToken();
        if (! is_string($token) || ! preg_match('/\A[a-zA-Z0-9]{64}\z/', $token)) {
            $this->fail('Silakan masuk kembali.', 401);
        }

        return hash('sha256', $token);
    }

    private function record(object $row): array
    {
        $in = json_decode($row->check_in, true, flags: JSON_THROW_ON_ERROR);
        $out = $row->check_out === null ? null : json_decode($row->check_out, true, flags: JSON_THROW_ON_ERROR);

        return [
            'date' => $row->date,
            'uid' => (string) $row->application_id,
            'name' => $row->participant_name ?? null,
            'checkIn' => ['at' => $in['at']],
            'checkOut' => $out === null ? null : ['at' => $out['at']],
        ];
    }

    private function requireHttps(Request $request): void
    {
        if (app()->isProduction() && ! $request->isSecure()) {
            $this->fail('Gunakan koneksi HTTPS untuk layanan presensi.', 403);
        }
    }

    private function fail(string $message, int $status, string $code = 'REQUEST_FAILED'): never
    {
        throw new HttpResponseException(response()->json(['message' => $message, 'code' => $code], $status));
    }
}
