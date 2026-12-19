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

class MobileAttendanceApiTest extends TestCase
{
    use RefreshDatabase;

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
        Http::fake(['https://www.googleapis.com/oauth2/v3/certs' => Http::response([
            'keys' => [self::$certificate],
        ])]);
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

    public function test_verified_google_email_creates_a_hashed_session_and_logout_revokes_it(): void
    {
        $application = $this->participant();
        $application->forceFill(['attendance_active' => null])->save();
        $token = $this->login('intern@example.test')->assertOk()
            ->assertJsonPath('access.role', 'participant')
            ->assertJsonPath('access.applicationId', (string) $application->id)
            ->assertJsonPath('access.startDate', '2026-12-01')
            ->json('token');

        $this->assertDatabaseHas('mobile_attendance_sessions', ['token_hash' => hash('sha256', $token)]);
        $this->assertDatabaseMissing('mobile_attendance_sessions', ['token_hash' => $token]);
        $this->assertNull($application->fresh()->attendance_active);
        $this->withToken($token)->getJson('/api/mobile/attendance')->assertOk()
            ->assertJsonPath('serverTime', '2026-12-03T07:27:00+07:00')
            ->assertJsonPath('office.checkInOpens', '05:00')
            ->assertJsonPath('office.checkInDeadline', '07:30')
            ->assertJsonPath('office.checkOutOpens', '15:30')
            ->assertJsonPath('office.checkOutCloses', '18:00')
            ->assertJsonPath('office.radiusMeters', 75)->assertJsonCount(0, 'records');
        $this->withToken($token)->postJson('/api/mobile/logout')->assertOk();
        $this->withToken($token)->getJson('/api/mobile/attendance')->assertUnauthorized();
    }

    public function test_google_token_must_be_for_this_app_and_authoritative_for_the_email(): void
    {
        $this->participant();
        $this->login('intern@example.test', ['aud' => 'wrong-app'])->assertUnauthorized();
        $this->login('intern@example.test', ['email_verified' => false])->assertUnauthorized();
        $this->login('intern@example.test', ['exp' => time() - 1])->assertUnauthorized();
        $this->login('outside@example.test', ['hd' => null])->assertUnauthorized();
        $this->login('unknown.person@example.test')->assertForbidden();
        $this->assertDatabaseCount('mobile_attendance_sessions', 0);
    }

    public function test_eligibility_must_hold_at_login_and_when_reusing_a_session(): void
    {
        $application = $this->participant();
        $application->forceFill(['attendance_active' => null, 'decision' => 'rejected'])->save();
        $this->login('intern@example.test')->assertForbidden();
        $application->update(['decision' => 'accepted', 'official_started_at' => '2026-12-04']);
        $this->login('intern@example.test')->assertForbidden();
        $application->update(['official_started_at' => '2026-12-01']);
        $application->forceFill(['attendance_active' => false])->save();
        $this->login('intern@example.test')->assertForbidden();
        $application->forceFill(['attendance_active' => null])->save();
        $token = $this->login('intern@example.test')->assertOk()->json('token');

        $application->forceFill(['attendance_active' => false])->save();
        $this->withToken($token)->getJson('/api/mobile/attendance')->assertForbidden()
            ->assertJsonPath('code', 'ACCESS_ENDED');
        $application->forceFill(['attendance_active' => null, 'completed_at' => now()])->save();
        $this->login('intern@example.test')->assertForbidden();
        $this->withToken($token)->getJson('/api/mobile/attendance')->assertForbidden();
        $application->forceFill(['completed_at' => null])->save();
        $application->update(['official_ended_at' => '2026-12-02']);
        $this->login('intern@example.test')->assertForbidden();
        $this->withToken($token)->getJson('/api/mobile/attendance')->assertForbidden()
            ->assertJsonPath('code', 'ACCESS_ENDED');
        $this->withToken($token)->postJson('/api/mobile/attendance', $this->sample())->assertForbidden();
        $this->assertDatabaseCount('mobile_attendances', 0);
    }

    public function test_attendance_rejects_invalid_locations_and_records_each_stage_once(): void
    {
        $this->participant();
        $token = $this->login('intern@example.test')->assertOk()->json('token');
        $this->withToken($token)->postJson('/api/mobile/attendance', $this->sample(['stage' => 'checkOut']))
            ->assertConflict();
        $this->withToken($token)->postJson('/api/mobile/attendance', $this->sample(['isMocked' => true]))
            ->assertForbidden();
        $this->withToken($token)->postJson('/api/mobile/attendance', $this->sample(['latitude' => -7.34]))
            ->assertForbidden();
        $this->withToken($token)->postJson('/api/mobile/attendance', $this->sample(['accuracy' => 50]))
            ->assertUnprocessable();
        $this->withToken($token)->postJson('/api/mobile/attendance', $this->sample(['capturedAt' => 1]))
            ->assertUnprocessable();
        $this->assertDatabaseCount('mobile_attendances', 0);

        $first = $this->withToken($token)->postJson('/api/mobile/attendance', $this->sample())
            ->assertOk()->assertJsonPath('date', '2026-12-03')
            ->assertJsonPath('duplicate', false)->json('checkIn.at');
        $this->withToken($token)->postJson('/api/mobile/attendance', $this->sample())
            ->assertOk()->assertJsonPath('duplicate', true)->assertJsonPath('checkIn.at', $first);
        $this->travelTo(CarbonImmutable::parse('2026-12-03 15:30:00', 'Asia/Jakarta'));
        $this->withToken($token)->postJson('/api/mobile/attendance', $this->sample(['stage' => 'checkOut']))
            ->assertOk()->assertJsonPath('duplicate', false)->assertJsonStructure(['checkOut' => ['at']]);
        $this->assertDatabaseCount('mobile_attendances', 1);
        $this->withToken($token)->getJson('/api/mobile/attendance')->assertOk()
            ->assertJsonCount(1, 'records')->assertJsonMissingPath('records.0.checkIn.latitude');
    }

    public function test_attendance_windows_follow_server_minutes_even_when_the_phone_disagrees(): void
    {
        $this->participant();
        $this->travelTo(CarbonImmutable::parse('2026-12-03 04:59:59', 'Asia/Jakarta'));
        $token = $this->login('intern@example.test')->assertOk()->json('token');
        // The GPS sample is already at 05:00, but the server is still at 04:59.
        $this->withToken($token)->postJson('/api/mobile/attendance', $this->sample([
            'capturedAt' => CarbonImmutable::now()->addSecond()->getTimestampMs(),
        ]))->assertUnprocessable()->assertJsonPath('code', 'CHECK_IN_NOT_OPEN');
        $this->assertDatabaseCount('mobile_attendances', 0);

        $this->travelTo(CarbonImmutable::parse('2026-12-03 05:00:00', 'Asia/Jakarta'));
        $this->withToken($token)->postJson('/api/mobile/attendance', $this->sample())
            ->assertOk()->assertJsonPath('checkIn.at', '2026-12-02T22:00:00+00:00');
        $this->travelTo(CarbonImmutable::parse('2026-12-03 15:29:59', 'Asia/Jakarta'));
        $this->withToken($token)->postJson('/api/mobile/attendance', $this->sample(['stage' => 'checkOut']))
            ->assertUnprocessable()->assertJsonPath('code', 'CHECK_OUT_NOT_OPEN');
        $this->assertDatabaseHas('mobile_attendances', ['date' => '2026-12-03', 'check_out' => null]);

        $this->travelTo(CarbonImmutable::parse('2026-12-03 15:30:00', 'Asia/Jakarta'));
        $this->withToken($token)->postJson('/api/mobile/attendance', $this->sample(['stage' => 'checkOut']))
            ->assertOk()->assertJsonPath('checkOut.at', '2026-12-03T08:30:00+00:00');
    }

    public function test_check_in_closes_when_check_out_opens_and_check_out_includes_the_last_minute(): void
    {
        $this->participant();
        $token = $this->login('intern@example.test')->assertOk()->json('token');
        $this->travelTo(CarbonImmutable::parse('2026-12-03 15:30:00', 'Asia/Jakarta'));
        $this->withToken($token)->postJson('/api/mobile/attendance', $this->sample())
            ->assertUnprocessable()->assertJsonPath('code', 'CHECK_IN_CLOSED');
        $this->assertDatabaseCount('mobile_attendances', 0);

        $this->travelTo(CarbonImmutable::parse('2026-12-03 15:29:59', 'Asia/Jakarta'));
        $this->withToken($token)->postJson('/api/mobile/attendance', $this->sample())->assertOk();
        $this->travelTo(CarbonImmutable::parse('2026-12-03 18:01:00', 'Asia/Jakarta'));
        $this->withToken($token)->postJson('/api/mobile/attendance', $this->sample(['stage' => 'checkOut']))
            ->assertUnprocessable()->assertJsonPath('code', 'CHECK_OUT_CLOSED');
        $this->assertDatabaseHas('mobile_attendances', ['date' => '2026-12-03', 'check_out' => null]);

        $this->travelTo(CarbonImmutable::parse('2026-12-03 18:00:59', 'Asia/Jakarta'));
        $this->withToken($token)->postJson('/api/mobile/attendance', $this->sample(['stage' => 'checkOut']))
            ->assertOk()->assertJsonPath('checkOut.at', '2026-12-03T11:00:59+00:00');
        $this->travelTo(CarbonImmutable::parse('2026-12-03 18:01:01', 'Asia/Jakarta'));
        $this->withToken($token)->postJson('/api/mobile/attendance', $this->sample(['stage' => 'checkOut']))
            ->assertOk()->assertJsonPath('duplicate', true)->assertJsonPath('checkOut.at', '2026-12-03T11:00:59+00:00');
    }

    public function test_admin_can_monitor_only_with_an_active_admin_account(): void
    {
        $this->participant();
        $admin = User::factory()->create([
            'email' => 'admin@example.test', 'role' => 'admin', 'status' => 'Aktif',
        ]);
        $participantSession = $this->login('intern@example.test')->assertOk()->json('token');
        $this->withToken($participantSession)->postJson('/api/mobile/attendance', $this->sample())->assertOk();

        $adminSession = $this->login('admin@example.test')->assertOk()->assertJsonPath('access.role', 'admin')->json('token');
        $this->withToken($adminSession)->getJson('/api/mobile/attendance')->assertOk()
            ->assertJsonPath('records.0.name', 'Peserta Uji');
        $this->withToken($adminSession)->postJson('/api/mobile/attendance', $this->sample())->assertForbidden();
        $admin->update(['status' => 'Nonaktif']);
        $this->withToken($adminSession)->getJson('/api/mobile/attendance')->assertForbidden();
    }

    private function login(string $email, array $overrides = [])
    {
        $claims = array_replace([
            'iss' => 'https://accounts.google.com',
            'aud' => 'test-client.apps.googleusercontent.com',
            'sub' => 'google-test-subject',
            'iat' => time() - 1,
            'exp' => time() + 3600,
            'email' => $email,
            'email_verified' => true,
            'hd' => 'example.test',
        ], $overrides);
        $token = JWT::encode($claims, self::$privateKey, 'RS256', 'test-signing-key');

        return $this->postJson('/api/mobile/login/google', ['idToken' => $token]);
    }

    private function participant(): ParticipantApplication
    {
        $participant = Participant::factory()->create(['email' => 'intern@example.test', 'name' => 'Peserta Uji']);
        $application = $participant->applications()->create([
            'service_type' => ParticipantApplication::SERVICE_MAGANG_PKL,
            'status' => 'accepted', 'decision' => 'accepted',
            'official_started_at' => '2026-12-01', 'official_ended_at' => '2026-12-31',
        ]);
        $application->forceFill(['attendance_active' => true])->save();

        return $application;
    }

    private function sample(array $overrides = []): array
    {
        return array_replace([
            'stage' => 'checkIn', 'latitude' => -7.328587, 'longitude' => 112.72936,
            'accuracy' => 10, 'isMocked' => false, 'capturedAt' => CarbonImmutable::now()->getTimestampMs(),
        ], $overrides);
    }
}
