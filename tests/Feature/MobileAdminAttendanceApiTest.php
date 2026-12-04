<?php

namespace Tests\Feature;

use App\Models\Participant;
use App\Models\ParticipantApplication;
use App\Models\User;
use Carbon\CarbonImmutable;
use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Presensi yang dikirim peserta dari aplikasi harus langsung terlihat di
 * layar monitoring PJ/admin, dengan status yang dihitung server.
 */
class MobileAdminAttendanceApiTest extends TestCase
{
    use RefreshDatabase;

    // Data palsu khusus tes.
    private const PASSWORD = 'ContohSandiUji123';

    private static string $privateKey;

    private static array $certificate;

    protected function setUp(): void
    {
        parent::setUp();

        if (! isset(self::$privateKey)) {
            $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
            openssl_pkey_export($key, $privateKey);
            self::$privateKey = $privateKey;
            $parts = openssl_pkey_get_details($key)['rsa'];
            self::$certificate = [
                'kty' => 'RSA', 'kid' => 'test-signing-key', 'alg' => 'RS256',
                'n' => JWT::urlsafeB64Encode($parts['n']), 'e' => JWT::urlsafeB64Encode($parts['e']),
            ];
        }
        Http::preventStrayRequests();
        Http::fake(['https://www.googleapis.com/oauth2/v3/certs' => Http::response(['keys' => [self::$certificate]])]);
        $this->travelTo(CarbonImmutable::parse('2026-12-03 07:27:00', 'Asia/Jakarta'));
        config([
            'attendance.mobile.google_client_id' => 'test-client.apps.googleusercontent.com',
            'attendance.mobile.check_in_deadline' => '07:30',
            'attendance.mobile.office' => [
                'active' => true, 'latitude' => -7.328587, 'longitude' => 112.72936,
                'radius_meters' => 75, 'max_accuracy_meters' => 35,
            ],
        ]);
    }

    public function test_participant_check_ins_appear_on_the_admin_roster_with_server_status(): void
    {
        $tepat = $this->participant('tepat@example.test', 'Ayu Tepat', 'Universitas Uji');
        $this->participant('telat@example.test', 'Budi Telat', 'Politeknik Uji');
        $this->participant('belum@example.test', 'Citra Belum', null);
        $this->participant('nonaktif@example.test', 'Dodi Nonaktif', null, ['attendance_active' => false]);
        $this->participant('selesai@example.test', 'Eka Selesai', null, ['official_ended_at' => '2026-12-02']);

        $access = $this->google('tepat@example.test')->assertOk()->json('access');
        $this->checkIn($this->tokenFor('tepat@example.test'));
        $this->travelTo(CarbonImmutable::parse('2026-12-03 08:15:00', 'Asia/Jakarta'));
        $telatToken = $this->tokenFor('telat@example.test');
        $this->checkIn($telatToken);
        $this->travelTo(CarbonImmutable::parse('2026-12-03 16:05:00', 'Asia/Jakarta'));
        $this->checkIn($telatToken, 'checkOut');

        $response = $this->withToken($this->admin())->getJson('/api/mobile/admin/attendance')->assertOk()
            ->assertJsonPath('date', '2026-12-03')
            ->assertJsonPath('checkInDeadline', '07:30')
            ->assertJsonPath('permissionsTracked', false)
            ->assertJsonPath('summary', [
                'total' => 3, 'checkedIn' => 2, 'onTime' => 1, 'late' => 1, 'notCheckedIn' => 1, 'permission' => 0,
            ])
            ->assertJsonCount(3, 'participants');

        $rows = collect($response->json('participants'))->keyBy('email');
        $this->assertSame(['Ayu Tepat', 'Budi Telat', 'Citra Belum'], $rows->pluck('name')->all());
        $this->assertSame('onTime', $rows['tepat@example.test']['status']);
        $this->assertSame((string) $tepat->id, $rows['tepat@example.test']['id']);
        $this->assertSame($access['applicationId'], $rows['tepat@example.test']['id']);
        $this->assertSame('Universitas Uji', $rows['tepat@example.test']['institution']);
        $this->assertSame('Magang / PKL', $rows['tepat@example.test']['activity']);
        $this->assertSame('2026-12-03T00:27:00+00:00', $rows['tepat@example.test']['checkIn']['at']);
        $this->assertArrayNotHasKey('latitude', $rows['tepat@example.test']['checkIn']);
        $this->assertNull($rows['tepat@example.test']['checkOut']);
        $this->assertSame('late', $rows['telat@example.test']['status']);
        $this->assertSame('2026-12-03T09:05:00+00:00', $rows['telat@example.test']['checkOut']['at']);
        $this->assertSame('notCheckedIn', $rows['belum@example.test']['status']);
        $this->assertNull($rows['belum@example.test']['checkIn']);
    }

    public function test_detail_uses_the_same_si_melayur_record_as_the_participant_login(): void
    {
        $application = $this->participant('tepat@example.test', 'Ayu Tepat', 'Universitas Uji');
        $access = $this->google('tepat@example.test')->assertOk()->json('access');
        $this->checkIn($this->tokenFor('tepat@example.test'));

        $detail = $this->withToken($this->admin())->getJson("/api/mobile/admin/attendance/{$application->id}?date=2026-12-03")
            ->assertOk()
            ->assertJsonPath('participant.status', 'onTime')
            ->assertJsonPath('participant.periodStatus', 'ongoing')
            ->assertJsonPath('participant.checkIn.latitude', -7.328587)
            ->assertJsonPath('participant.checkIn.accuracy', 10)
            ->assertJsonPath('placement', null)
            ->assertJsonPath('supervisor', null)
            ->assertJsonPath('permissions', [])
            ->json('participant');

        $this->assertSame($access['name'], $detail['name']);
        $this->assertSame($access['email'], $detail['email']);
        $this->assertSame($access['institution'], $detail['institution']);
        $this->assertSame($access['startDate'], $detail['startDate']);
        $this->assertSame($access['endDate'], $detail['endDate']);
        $this->withToken($this->admin())->getJson('/api/mobile/admin/attendance/999999')->assertNotFound();
    }

    public function test_previous_dates_and_deadline_configuration(): void
    {
        $this->participant('tepat@example.test', 'Ayu Tepat', null);
        $this->checkIn($this->tokenFor('tepat@example.test'));
        $admin = $this->admin();

        config(['attendance.mobile.check_in_deadline' => '07:15']);
        $this->withToken($admin)->getJson('/api/mobile/admin/attendance?date=2026-12-03')->assertOk()
            ->assertJsonPath('participants.0.status', 'late')->assertJsonPath('checkInDeadline', '07:15');

        $this->withToken($admin)->getJson('/api/mobile/admin/attendance?date=2026-12-02')->assertOk()
            ->assertJsonPath('summary.total', 1)->assertJsonPath('participants.0.status', 'notCheckedIn');
        $this->withToken($admin)->getJson('/api/mobile/admin/attendance?date=2026-11-30')->assertOk()
            ->assertJsonPath('summary.total', 0);
        foreach (['2026-12-04', '2026-02-30', 'kemarin', '2026-12-3'] as $invalid) {
            $this->withToken($admin)->getJson('/api/mobile/admin/attendance?date='.$invalid)
                ->assertUnprocessable()->assertJsonPath('code', 'INVALID_DATE');
        }
    }

    public function test_admin_endpoints_require_an_active_admin_session(): void
    {
        $this->participant('tepat@example.test', 'Ayu Tepat', null);
        $participantToken = $this->tokenFor('tepat@example.test');

        $this->getJson('/api/mobile/admin/attendance')->assertUnauthorized();
        $this->withToken($participantToken)->getJson('/api/mobile/admin/attendance')->assertForbidden();
        $this->withToken($participantToken)->postJson('/api/mobile/admin/attendance/export')->assertForbidden();

        $token = $this->admin();
        User::query()->where('email', 'pj.uji@example.test')->update(['status' => 'Nonaktif']);
        $this->withToken($token)->getJson('/api/mobile/admin/attendance')->assertForbidden();
    }

    public function test_csv_export_uses_a_short_lived_signed_link(): void
    {
        $this->participant('tepat@example.test', '=Ayu Tepat', 'Universitas Uji');
        $this->checkIn($this->tokenFor('tepat@example.test'));

        $link = $this->withToken($this->admin())->postJson('/api/mobile/admin/attendance/export?date=2026-12-03')
            ->assertOk()->assertJsonPath('filename', 'presensi-2026-12-03.csv')->json('url');

        $csv = $this->get($link)->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8')->streamedContent();
        $this->assertStringContainsString('Tanggal,Nama,Email,Institusi,Kegiatan,Masuk,Keluar,Status', $csv);
        $this->assertStringContainsString('2026-12-03,"\'=Ayu Tepat",tepat@example.test,"Universitas Uji","Magang / PKL",07:27,,"Tepat waktu"', $csv);

        $this->get(str_replace('date=2026-12-03', 'date=2026-12-02', $link))->assertForbidden();
        User::query()->where('email', 'pj.uji@example.test')->update(['status' => 'Nonaktif']);
        $this->get($link)->assertForbidden();
        $this->travel(6)->minutes();
        $this->get($link)->assertForbidden();
    }

    private function participant(string $email, string $name, ?string $institution, array $overrides = []): ParticipantApplication
    {
        $participant = Participant::factory()->create(['email' => $email, 'name' => $name, 'institution' => $institution]);
        $application = $participant->applications()->create(array_replace([
            'service_type' => ParticipantApplication::SERVICE_MAGANG_PKL,
            'status' => 'accepted', 'decision' => 'accepted',
            'official_started_at' => '2026-12-01', 'official_ended_at' => '2026-12-31',
        ], array_diff_key($overrides, ['attendance_active' => true])));
        $application->forceFill(['attendance_active' => $overrides['attendance_active'] ?? true])->save();

        return $application;
    }

    private function admin(): string
    {
        User::query()->firstOrCreate(['email' => 'pj.uji@example.test'], [
            'name' => 'PJ Uji', 'password' => self::PASSWORD, 'role' => 'admin', 'status' => 'Aktif',
        ]);

        return $this->postJson('/api/mobile/login/admin', [
            'email' => 'pj.uji@example.test', 'password' => self::PASSWORD, 'device_name' => 'Tes',
        ])->assertOk()->assertJsonPath('access.role', 'admin')->json('token');
    }

    private function tokenFor(string $email): string
    {
        return $this->google($email)->assertOk()->json('token');
    }

    private function google(string $email)
    {
        $token = JWT::encode([
            'iss' => 'https://accounts.google.com', 'aud' => 'test-client.apps.googleusercontent.com',
            'sub' => 'google-'.$email, 'iat' => time() - 1, 'exp' => time() + 3600,
            'email' => $email, 'email_verified' => true, 'hd' => 'example.test',
        ], self::$privateKey, 'RS256', 'test-signing-key');

        return $this->postJson('/api/mobile/login/google', ['idToken' => $token]);
    }

    private function checkIn(string $token, string $stage = 'checkIn'): void
    {
        $this->withToken($token)->postJson('/api/mobile/attendance', [
            'stage' => $stage, 'latitude' => -7.328587, 'longitude' => 112.72936,
            'accuracy' => 10, 'isMocked' => false, 'capturedAt' => CarbonImmutable::now()->getTimestampMs(),
        ])->assertOk();
    }
}
