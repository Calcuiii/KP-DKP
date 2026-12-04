<?php

namespace App\Http\Controllers\Api\Concerns;

use App\Models\Participant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Sesi token aplikasi mobile: dipakai bersama oleh API peserta dan API admin.
 */
trait ResolvesMobileSession
{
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
