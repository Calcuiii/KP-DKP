<?php

namespace Tests\Feature;

use App\Models\Participant;
use App\Models\ParticipantApplication;
use App\Models\User;
use App\Services\MobileAttendanceLocation;
use Carbon\CarbonImmutable;
use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Pengaturan Area Presensi oleh PJ/admin. Koordinat di sini hanya data uji,
 * bukan titik resmi DKP.
 */
class MobileAdminOfficeApiTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'kata-sandi-uji-panjang';

    /** Titik dari .env (cadangan lama). */
    private const ENV = [-7.3300000, 112.7400000];

    /** Titik A dan B yang dipilih admin, sekitar 95 m terpisah. */
    private const A = [-7.3285870, 112.7293600];

    private const B = [-7.3280000, 112.7300000];

    private static string $privateKey;

    private static array $certificate;

    private string $participant;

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
        $this->travelTo(CarbonImmutable::parse('2026-12-03 07:20:00', 'Asia/Jakarta'));
        config([
            'attendance.mobile.google_client_id' => 'test-client.apps.googleusercontent.com',
            'attendance.mobile.office' => [
                'active' => true, 'latitude' => self::ENV[0], 'longitude' => self::ENV[1],
                'radius_meters' => 2, 'max_accuracy_meters' => 10,
            ],
        ]);

        $participant = Participant::factory()->create(['email' => 'area@example.test', 'name' => 'Peserta Area']);
        $application = $participant->applications()->create([
            'service_type' => ParticipantApplication::SERVICE_MAGANG_PKL,
            'status' => 'accepted', 'decision' => 'accepted',
            'official_started_at' => '2026-12-01', 'official_ended_at' => '2026-12-31',
        ]);
        $application->forceFill(['attendance_active' => true])->save();
        $jwt = JWT::encode([
            'iss' => 'https://accounts.google.com', 'aud' => 'test-client.apps.googleusercontent.com',
            'sub' => 'google-area', 'iat' => time() - 1, 'exp' => time() + 3600,
            'email' => 'area@example.test', 'email_verified' => true, 'hd' => 'example.test',
        ], self::$privateKey, 'RS256', 'test-signing-key');
        $this->participant = $this->postJson('/api/mobile/login/google', ['idToken' => $jwt])->assertOk()->json('token');
    }

    public function test_participants_and_guests_cannot_use_office_endpoints(): void
    {
        foreach ([['GET', []], ['PUT', $this->area(self::A)], ['POST', $this->area(self::A)]] as [$method, $body]) {
            $this->withToken($this->participant)->json($method, '/api/mobile/admin/office', $body)
                ->assertForbidden()->assertJsonPath('message', 'Halaman ini hanya untuk akun PJ/admin.');
            $this->withHeaders(['Authorization' => ''])->json($method, '/api/mobile/admin/office', $body)
                ->assertUnauthorized();
        }
        $this->assertDatabaseCount('attendance_office_settings', 0);
    }

    public function test_admin_sees_the_env_area_until_one_is_activated(): void
    {
        $this->withToken($this->admin())->getJson('/api/mobile/admin/office')->assertOk()
            ->assertJsonPath('source', 'env')
            ->assertJsonPath('office.latitude', self::ENV[0])
            ->assertJsonPath('office.longitude', self::ENV[1])
            ->assertJsonPath('office.radiusMeters', 2)
            ->assertJsonPath('office.name', 'Kantor Pusat DKP Provinsi Jawa Timur')
            ->assertJsonPath('office.address', null)
            ->assertJsonPath('activatedAt', null)
            ->assertJsonPath('activatedBy', null)
            ->assertJsonPath('radiusLimits', ['min' => 1, 'max' => 100]);
    }

    public function test_admin_activates_a_new_area_in_one_step_and_it_is_audited(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-07 09:15:00', 'Asia/Jakarta'));
        $admin = $this->admin();

        $this->withToken($admin)->putJson('/api/mobile/admin/office', $this->area(self::A, [
            'address' => '  Jl. Uji No. 1, Surabaya  ', 'radiusMeters' => 5,
        ]))->assertOk()
            ->assertJsonPath('source', 'database')
            ->assertJsonPath('office.latitude', self::A[0])
            ->assertJsonPath('office.longitude', self::A[1])
            ->assertJsonPath('office.radiusMeters', 5)
            ->assertJsonPath('office.maxAccuracyMeters', 10)
            ->assertJsonPath('office.address', 'Jl. Uji No. 1, Surabaya')
            ->assertJsonPath('office.name', 'Kantor Pusat DKP Provinsi Jawa Timur')
            ->assertJsonPath('activatedAt', '2026-12-07T02:15:00+00:00')
            ->assertJsonPath('activatedBy', 'PJ Uji');

        // Mengaktifkan lagi mengganti area yang sama, bukan menambah baris.
        $this->withToken($admin)->postJson('/api/mobile/admin/office', $this->area(self::B, ['radiusMeters' => 3, 'address' => '']))
            ->assertOk()->assertJsonPath('office.latitude', self::B[0])->assertJsonPath('office.radiusMeters', 3)
            ->assertJsonPath('office.address', null);
        $this->assertDatabaseCount('attendance_office_settings', 1);

        $logs = DB::table('attendance_office_setting_logs')->orderBy('id')->get();
        $this->assertSame(['activate', 'activate'], $logs->pluck('action')->all());
        $first = json_decode($logs[0]->old_values, true);
        $this->assertSame('env', $first['source']);
        $this->assertSame(self::ENV[0], $first['latitude']);
        $this->assertSame(self::A[0], json_decode($logs[0]->new_values, true)['latitude']);
        $this->assertSame(5, json_decode($logs[1]->old_values, true)['radius_meters']);
        $this->assertSame('Jl. Uji No. 1, Surabaya', json_decode($logs[1]->old_values, true)['address']);
        $this->assertSame(3, json_decode($logs[1]->new_values, true)['radius_meters']);
        $this->assertSame(User::where('email', 'pj.uji@example.test')->value('id'), $logs[1]->user_id);
    }

    public function test_radius_must_be_a_whole_number_from_1_to_100(): void
    {
        $admin = $this->admin();
        $put = fn (array $overrides) => $this->withToken($admin)
            ->putJson('/api/mobile/admin/office', $this->area(self::A, $overrides));

        foreach ([0, 101, -3, 2.5, 'lima', null] as $radius) {
            $put(['radiusMeters' => $radius])->assertUnprocessable()
                ->assertJsonPath('errors.radiusMeters.0', 'Isi radius 1 sampai 100 meter.');
        }
        $put(['latitude' => -91])->assertUnprocessable()->assertJsonValidationErrors('latitude');
        $put(['address' => str_repeat('a', 256)])->assertUnprocessable()->assertJsonValidationErrors('address');
        $put(['latitude' => 0, 'longitude' => 0])->assertUnprocessable()->assertJsonPath('code', 'OFFICE_INVALID');
        $this->assertDatabaseCount('attendance_office_settings', 0);

        $put(['radiusMeters' => 1])->assertOk()->assertJsonPath('office.radiusMeters', 1);
        $put(['radiusMeters' => 100])->assertOk()->assertJsonPath('office.radiusMeters', 100);
    }

    public function test_activation_needs_the_env_accuracy_limit(): void
    {
        config(['attendance.mobile.office.max_accuracy_meters' => null]);

        $this->withToken($this->admin())->putJson('/api/mobile/admin/office', $this->area(self::A))
            ->assertConflict()->assertJsonPath('code', 'OFFICE_ACCURACY_MISSING');
        $this->assertDatabaseCount('attendance_office_settings', 0);
    }

    public function test_database_area_replaces_env_even_when_env_is_inactive(): void
    {
        config(['attendance.mobile.office.active' => false]);
        $this->participantConfig()->assertJsonPath('office', null);

        $this->withToken($this->admin())->putJson('/api/mobile/admin/office', $this->area(self::A))->assertOk();
        $this->participantConfig()->assertJsonPath('office.latitude', self::A[0])
            ->assertJsonPath('office.radiusMeters', 2)->assertJsonPath('office.maxAccuracyMeters', 10);
    }

    public function test_attendance_uses_the_newly_activated_area(): void
    {
        $admin = $this->admin();
        // Sebelum ada area di database, .env yang berlaku.
        $this->attend(self::A)->assertForbidden()->assertJsonPath('code', 'OUTSIDE_AREA');

        $this->withToken($admin)->putJson('/api/mobile/admin/office', $this->area(self::A, ['radiusMeters' => 5]))
            ->assertOk();
        $this->participantConfig()->assertJsonPath('office.latitude', self::A[0])
            ->assertJsonPath('office.longitude', self::A[1])->assertJsonPath('office.radiusMeters', 5)
            ->assertJsonPath('office.maxAccuracyMeters', 10)->assertJsonPath('office.address', 'Jl. Uji No. 1');
        $this->attend($this->north(self::A, 5.5))->assertForbidden()->assertJsonPath('code', 'OUTSIDE_AREA');
        $this->attend($this->north(self::A, 4))->assertOk();

        $this->travelTo(CarbonImmutable::parse('2026-12-03 16:00:00', 'Asia/Jakarta'));
        $this->withToken($admin)->putJson('/api/mobile/admin/office', $this->area(self::B))->assertOk();
        $this->attend($this->north(self::A, 1), 'checkOut')->assertForbidden()->assertJsonPath('code', 'OUTSIDE_AREA');
        $this->attend($this->north(self::B, 1.5), 'checkOut')->assertOk();

        // Batas akurasi tetap dari .env.
        config(['attendance.mobile.office.max_accuracy_meters' => 3]);
        $this->participantConfig()->assertJsonPath('office.maxAccuracyMeters', 3);
    }

    private function admin(): string
    {
        User::query()->firstOrCreate(['email' => 'pj.uji@example.test'], [
            'name' => 'PJ Uji', 'password' => self::PASSWORD, 'role' => 'admin', 'status' => 'Aktif',
        ]);

        return $this->postJson('/api/mobile/login/admin', [
            'email' => 'pj.uji@example.test', 'password' => self::PASSWORD, 'device_name' => 'Tes',
        ])->assertOk()->json('token');
    }

    private function area(array $point, array $overrides = []): array
    {
        return array_replace([
            'address' => 'Jl. Uji No. 1', 'latitude' => $point[0], 'longitude' => $point[1], 'radiusMeters' => 2,
        ], $overrides);
    }

    private function participantConfig()
    {
        return $this->withToken($this->participant)->getJson('/api/mobile/attendance')->assertOk();
    }

    /** Titik [lat, lng] sejauh $meters ke utara dari $from (haversine persis). */
    private function north(array $from, float $meters): array
    {
        return [$from[0] + rad2deg($meters / MobileAttendanceLocation::EARTH_RADIUS_METERS), $from[1]];
    }

    private function attend(array $point, string $stage = 'checkIn')
    {
        return $this->withToken($this->participant)->postJson('/api/mobile/attendance', [
            'stage' => $stage, 'latitude' => $point[0], 'longitude' => $point[1], 'accuracy' => 5,
            'isMocked' => false, 'capturedAt' => CarbonImmutable::now()->getTimestampMs(),
        ]);
    }
}
