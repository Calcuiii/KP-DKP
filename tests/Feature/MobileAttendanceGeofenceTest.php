<?php

namespace Tests\Feature;

use App\Models\Participant;
use App\Models\ParticipantApplication;
use App\Services\MobileAttendanceLocation;
use Carbon\CarbonImmutable;
use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Geofence radius 2 m. Aturan: diterima bila akurasi ≤ batas akurasi dan
 * jarak haversine ≤ radius (toleransi 1 mm). Koordinat di sini hanya data uji.
 */
class MobileAttendanceGeofenceTest extends TestCase
{
    use RefreshDatabase;

    private const LAT = -7.328587;

    private const LNG = 112.72936;

    private static string $privateKey;

    private static array $certificate;

    private string $token;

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
                'active' => true, 'latitude' => self::LAT, 'longitude' => self::LNG,
                'radius_meters' => 2, 'max_accuracy_meters' => 10,
            ],
        ]);

        $participant = Participant::factory()->create(['email' => 'geo@example.test', 'name' => 'Peserta Geofence']);
        $application = $participant->applications()->create([
            'service_type' => ParticipantApplication::SERVICE_MAGANG_PKL,
            'status' => 'accepted', 'decision' => 'accepted',
            'official_started_at' => '2026-12-01', 'official_ended_at' => '2026-12-31',
        ]);
        $application->forceFill(['attendance_active' => true])->save();
        $jwt = JWT::encode([
            'iss' => 'https://accounts.google.com', 'aud' => 'test-client.apps.googleusercontent.com',
            'sub' => 'google-geo', 'iat' => time() - 1, 'exp' => time() + 3600,
            'email' => 'geo@example.test', 'email_verified' => true, 'hd' => 'example.test',
        ], self::$privateKey, 'RS256', 'test-signing-key');
        $this->token = $this->postJson('/api/mobile/login/google', ['idToken' => $jwt])->assertOk()->json('token');
    }

    public function test_participant_receives_the_2_meter_office_and_accuracy_limit(): void
    {
        $this->withToken($this->token)->getJson('/api/mobile/attendance')->assertOk()
            ->assertJsonPath('office.radiusMeters', 2)
            ->assertJsonPath('office.maxAccuracyMeters', 10);
    }

    public function test_points_beyond_two_meters_are_outside_the_area(): void
    {
        foreach ([2.01, 2.5, 500.0] as $meters) {
            $this->attend($this->north($meters))->assertForbidden()->assertJsonPath('code', 'OUTSIDE_AREA');
        }
        $this->attend($this->east(2.01))->assertForbidden()->assertJsonPath('code', 'OUTSIDE_AREA');
        $this->attend($this->north(2.5))->assertJsonPath(
            'message', 'Posisi berada di luar area presensi (2,5 m dari titik pusat, radius 2 m).'
        );
        $this->assertDatabaseCount('mobile_attendances', 0);
    }

    public function test_inaccurate_readings_are_rejected_separately_even_inside_the_radius(): void
    {
        $this->attend($this->north(1), ['accuracy' => 10.5])->assertUnprocessable()
            ->assertJsonPath('code', 'ACCURACY_INSUFFICIENT')
            ->assertJsonPath('message', 'Akurasi GPS belum cukup (±11 m, batas ±10 m). Tunggu sebentar di area terbuka lalu coba lagi.');
        // Bacaan jauh di luar yang juga belum akurat tetap dilaporkan sebagai masalah akurasi.
        $this->attend($this->north(30), ['accuracy' => 40])->assertJsonPath('code', 'ACCURACY_INSUFFICIENT');
        $this->assertDatabaseCount('mobile_attendances', 0);
    }

    public function test_stale_and_mocked_locations_are_rejected(): void
    {
        $this->attend($this->north(1), ['capturedAt' => CarbonImmutable::now()->subSeconds(61)->getTimestampMs()])
            ->assertUnprocessable()->assertJsonPath('code', 'LOCATION_STALE');
        $this->attend($this->north(1), ['capturedAt' => CarbonImmutable::now()->addSeconds(16)->getTimestampMs()])
            ->assertUnprocessable()->assertJsonPath('code', 'LOCATION_STALE');
        $this->attend($this->north(1), ['isMocked' => true])->assertForbidden()->assertJsonPath('code', 'MOCK_LOCATION');
        $this->attend($this->north(1), ['latitude' => 'x'])->assertUnprocessable()->assertJsonPath('code', 'LOCATION_INVALID');
        $this->assertDatabaseCount('mobile_attendances', 0);
    }

    public function test_exactly_two_meters_is_inside_and_one_meter_check_out_is_stored(): void
    {
        $this->assertEqualsWithDelta(2.0, MobileAttendanceLocation::distance(...$this->north(2.0), ...[self::LAT, self::LNG]), 1e-6);
        $this->attend($this->north(2.0), ['accuracy' => 10])->assertOk()->assertJsonPath('duplicate', false);

        $this->travelTo(CarbonImmutable::parse('2026-12-03 16:00:00', 'Asia/Jakarta'));
        $this->attend($this->east(1.0), ['stage' => 'checkOut', 'accuracy' => 4])->assertOk();

        $row = DB::table('mobile_attendances')->first();
        $this->assertEqualsWithDelta(2.0, json_decode($row->check_in, true)['distanceMeters'], 1e-6);
        $this->assertEqualsWithDelta(1.0, json_decode($row->check_out, true)['distanceMeters'], 1e-6);
    }

    /** Titik [lat, lng] sejauh $meters ke utara dari kantor (haversine persis). */
    private function north(float $meters): array
    {
        return [self::LAT + rad2deg($meters / MobileAttendanceLocation::EARTH_RADIUS_METERS), self::LNG];
    }

    private function east(float $meters): array
    {
        $c = $meters / MobileAttendanceLocation::EARTH_RADIUS_METERS;
        $dLng = 2 * asin(sin($c / 2) / cos(deg2rad(self::LAT)));

        return [self::LAT, self::LNG + rad2deg($dLng)];
    }

    private function attend(array $point, array $overrides = [])
    {
        return $this->withToken($this->token)->postJson('/api/mobile/attendance', array_replace([
            'stage' => 'checkIn', 'latitude' => $point[0], 'longitude' => $point[1], 'accuracy' => 5,
            'isMocked' => false, 'capturedAt' => CarbonImmutable::now()->getTimestampMs(),
        ], $overrides));
    }
}
