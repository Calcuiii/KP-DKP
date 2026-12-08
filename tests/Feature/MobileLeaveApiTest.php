<?php

namespace Tests\Feature;

use App\Models\Participant;
use App\Models\ParticipantApplication;
use App\Models\User;
use Carbon\CarbonImmutable;
use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Izin/sakit cukup tercatat (tanpa persetujuan). Peserta mengirim dengan
 * bukti privat; PJ/admin melihat, membuka lampiran, dan menandai dilihat.
 */
class MobileLeaveApiTest extends TestCase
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
        Storage::fake('local');
        $this->travelTo(CarbonImmutable::parse('2026-12-05 06:40:00', 'Asia/Jakarta'));
        config([
            'attendance.mobile.google_client_id' => 'test-client.apps.googleusercontent.com',
            'attendance.mobile.check_in_deadline' => '07:30',
            'attendance.mobile.office' => [
                'active' => true, 'latitude' => -7.328587, 'longitude' => 112.72936,
                'radius_meters' => 75, 'max_accuracy_meters' => 35,
            ],
        ]);
    }

    public function test_sick_leave_needs_proof_is_stored_privately_and_shows_in_history(): void
    {
        $application = $this->participant('sakit@example.test', 'Ayu Sakit');
        $token = $this->tokenFor('sakit@example.test');

        $this->withToken($token)->post('/api/mobile/leave', [
            'type' => 'sick', 'startDate' => '2026-12-05', 'reason' => 'Demam',
        ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('attachment');

        $response = $this->withToken($token)->post('/api/mobile/leave', [
            'type' => 'sick', 'startDate' => '2026-12-05', 'reason' => 'Demam',
            'note' => "  Demam sejak semalam,\n istirahat di rumah. ",
            'attachment' => UploadedFile::fake()->image('surat-dokter.jpg', 600, 800),
        ], ['Accept' => 'application/json'])->assertCreated()
            ->assertJsonPath('type', 'sick')
            ->assertJsonPath('startDate', '2026-12-05')
            ->assertJsonPath('endDate', '2026-12-05')
            ->assertJsonPath('days', 1)
            ->assertJsonPath('reason', 'Demam')
            ->assertJsonPath('note', 'Demam sejak semalam, istirahat di rumah.')
            ->assertJsonPath('attachment.mime', 'image/jpeg')
            ->assertJsonPath('seen', false)
            ->assertJsonMissingPath('attachmentPath');

        $row = DB::table('mobile_leave_requests')->find($response->json('id'));
        $this->assertSame($application->id, $row->application_id);
        $this->assertStringStartsWith("mobile-leave/{$application->id}/", $row->attachment_path);
        $this->assertStringNotContainsString('surat-dokter', $row->attachment_path);
        Storage::disk('local')->assertExists($row->attachment_path);
        $this->assertStringNotContainsString($row->attachment_path, $response->getContent());

        $this->withToken($token)->getJson('/api/mobile/attendance')->assertOk()
            ->assertJsonCount(1, 'leaves')->assertJsonPath('leaves.0.type', 'sick');
        $this->withToken($token)->getJson('/api/mobile/leave')->assertOk()
            ->assertJsonCount(1, 'requests')->assertJsonPath('requests.0.reason', 'Demam');
    }

    public function test_permit_proof_is_optional_and_files_are_checked(): void
    {
        $this->participant('izin@example.test', 'Budi Izin');
        $token = $this->tokenFor('izin@example.test');

        $this->withToken($token)->post('/api/mobile/leave', [
            'type' => 'permit', 'startDate' => '2026-12-08', 'reason' => 'Urusan kampus',
            'attachment' => UploadedFile::fake()->create('skrip.exe', 10, 'application/x-msdownload'),
        ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('attachment');
        $this->withToken($token)->post('/api/mobile/leave', [
            'type' => 'permit', 'startDate' => '2026-12-08',
            'attachment' => UploadedFile::fake()->create('besar.pdf', 6000, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('attachment');
        $this->withToken($token)->postJson('/api/mobile/leave', ['type' => 'permit', 'startDate' => '2026-12-08'])
            ->assertUnprocessable()->assertJsonPath('code', 'LEAVE_NOTE_REQUIRED');
        $this->withToken($token)->postJson('/api/mobile/leave', [
            'type' => 'cuti', 'startDate' => '2026-12-08', 'reason' => 'Liburan',
        ])->assertUnprocessable()->assertJsonValidationErrors('type');

        $this->withToken($token)->postJson('/api/mobile/leave', [
            'type' => 'permit', 'startDate' => '2026-12-08', 'endDate' => '2026-12-09', 'reason' => 'Urusan kampus',
        ])->assertCreated()->assertJsonPath('days', 2)->assertJsonPath('attachment', null);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_dates_must_fit_the_internship_and_not_clash(): void
    {
        $application = $this->participant('tanggal@example.test', 'Citra Tanggal');
        $token = $this->tokenFor('tanggal@example.test');
        $send = fn (string $start, ?string $end = null) => $this->withToken($token)->postJson('/api/mobile/leave', array_filter([
            'type' => 'permit', 'startDate' => $start, 'endDate' => $end, 'reason' => 'Urusan keluarga',
        ]));

        $send('2026-12-06', '2026-12-05')->assertUnprocessable()->assertJsonPath('code', 'LEAVE_INVALID_RANGE');
        $send('2026-12-06', '2026-12-25')->assertUnprocessable()->assertJsonPath('code', 'LEAVE_TOO_LONG');
        $send('2026-11-20')->assertUnprocessable()->assertJsonPath('code', 'LEAVE_OUT_OF_WINDOW');
        $send('2026-12-30', '2027-01-02')->assertUnprocessable()->assertJsonPath('code', 'LEAVE_OUTSIDE_PERIOD');

        DB::table('mobile_attendances')->insert([
            'application_id' => $application->id, 'date' => '2026-12-04',
            'check_in' => json_encode(['at' => '2026-12-04T00:20:00Z']),
        ]);
        $send('2026-12-03', '2026-12-04')->assertConflict()->assertJsonPath('code', 'LEAVE_ALREADY_CHECKED_IN');

        $send('2026-12-10', '2026-12-11')->assertCreated();
        $send('2026-12-11', '2026-12-12')->assertConflict()->assertJsonPath('code', 'LEAVE_OVERLAP');
        $this->assertDatabaseCount('mobile_leave_requests', 1);
    }

    public function test_admins_see_leave_on_the_roster_open_proof_and_mark_it_seen(): void
    {
        $sick = $this->participant('sakit@example.test', 'Ayu Sakit');
        $this->participant('hadir@example.test', 'Budi Hadir');
        $sickToken = $this->tokenFor('sakit@example.test');
        $id = $this->withToken($sickToken)->post('/api/mobile/leave', [
            'type' => 'sick', 'startDate' => '2026-12-05', 'reason' => 'Demam',
            'attachment' => UploadedFile::fake()->image('surat.png'),
        ], ['Accept' => 'application/json'])->assertCreated()->json('id');

        // Peserta tidak boleh membuka halaman admin.
        $this->withToken($sickToken)->getJson('/api/mobile/admin/leave')->assertForbidden();
        $this->withToken($sickToken)->get("/api/mobile/admin/leave/{$id}/attachment")->assertForbidden();

        $admin = $this->admin();
        $this->withToken($admin)->getJson('/api/mobile/admin/attendance')->assertOk()
            ->assertJsonPath('permissionsTracked', true)
            ->assertJsonPath('summary.permission', 1)
            ->assertJsonPath('summary.notCheckedIn', 1)
            ->assertJsonPath('participants.0.name', 'Ayu Sakit')
            ->assertJsonPath('participants.0.status', 'permission')
            ->assertJsonPath('participants.0.leave.type', 'sick')
            ->assertJsonPath('participants.1.status', 'notCheckedIn')
            ->assertJsonPath('participants.1.leave', null);
        $this->withToken($admin)->getJson("/api/mobile/admin/attendance/{$sick->id}")->assertOk()
            ->assertJsonPath('participant.status', 'permission')
            ->assertJsonPath('permissions.0.id', $id);

        $this->withToken($admin)->getJson('/api/mobile/admin/leave')->assertOk()
            ->assertJsonPath('summary', ['total' => 1, 'sick' => 1, 'permit' => 0, 'unseen' => 1])
            ->assertJsonPath('requests.0.name', 'Ayu Sakit')
            ->assertJsonPath('requests.0.seen', false);
        $this->withToken($admin)->getJson('/api/mobile/admin/leave?date=2026-12-06')->assertOk()
            ->assertJsonPath('summary.total', 0);

        $this->withToken($admin)->get("/api/mobile/admin/leave/{$id}/attachment")->assertOk()
            ->assertHeader('Content-Type', 'image/png')
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $url = $this->withToken($admin)->postJson("/api/mobile/admin/leave/{$id}/attachment-link")->assertOk()->json('url');
        $this->get($url)->assertOk()->assertDownload('bukti-sakit-2026-12-05.png');
        $this->get($url.'x')->assertForbidden();

        $this->withToken($admin)->postJson("/api/mobile/admin/leave/{$id}/seen")->assertOk()->assertJsonPath('seen', true);
        $this->assertNotNull(DB::table('mobile_leave_requests')->find($id)->seen_by);
        $this->withToken($sickToken)->getJson('/api/mobile/leave')->assertJsonPath('requests.0.seen', true);

        $this->withToken($admin)->postJson('/api/mobile/admin/attendance/export')->assertOk();
        $this->withToken($admin)->getJson('/api/mobile/admin/leave/999/attachment')->assertNotFound();
    }

    public function test_check_in_after_leave_still_counts_as_present(): void
    {
        $this->participant('hadir@example.test', 'Ayu Hadir');
        $token = $this->tokenFor('hadir@example.test');
        $this->withToken($token)->postJson('/api/mobile/leave', [
            'type' => 'permit', 'startDate' => '2026-12-05', 'reason' => 'Periksa ke dokter',
        ])->assertCreated();
        $this->withToken($token)->postJson('/api/mobile/attendance', [
            'stage' => 'checkIn', 'latitude' => -7.328587, 'longitude' => 112.72936,
            'accuracy' => 10, 'isMocked' => false, 'capturedAt' => CarbonImmutable::now()->getTimestampMs(),
        ])->assertOk();

        $this->withToken($this->admin())->getJson('/api/mobile/admin/attendance')->assertOk()
            ->assertJsonPath('participants.0.status', 'onTime')
            ->assertJsonPath('summary.permission', 0);
    }

    private function participant(string $email, string $name): ParticipantApplication
    {
        $participant = Participant::factory()->create(['email' => $email, 'name' => $name]);
        $application = $participant->applications()->create([
            'service_type' => ParticipantApplication::SERVICE_MAGANG_PKL,
            'status' => 'accepted', 'decision' => 'accepted',
            'official_started_at' => '2026-12-01', 'official_ended_at' => '2026-12-31',
        ]);
        $application->forceFill(['attendance_active' => true])->save();

        return $application;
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

    private function tokenFor(string $email): string
    {
        $token = JWT::encode([
            'iss' => 'https://accounts.google.com', 'aud' => 'test-client.apps.googleusercontent.com',
            'sub' => 'google-'.$email, 'iat' => time() - 1, 'exp' => time() + 3600,
            'email' => $email, 'email_verified' => true, 'hd' => 'example.test',
        ], self::$privateKey, 'RS256', 'test-signing-key');

        return $this->postJson('/api/mobile/login/google', ['idToken' => $token])->assertOk()->json('token');
    }
}
