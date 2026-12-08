<?php

namespace Tests\Feature;

use App\Models\Participant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class MobileAdminPasswordLoginTest extends TestCase
{
    use RefreshDatabase;

    // Data palsu khusus tes.
    private const EMAIL = 'pj.uji@example.test';

    private const PASSWORD = 'ContohSandiUji123';

    public function test_active_admin_gets_the_same_session_payload_as_google_login(): void
    {
        $admin = User::factory()->create([
            'name' => 'PJ Uji', 'email' => self::EMAIL, 'password' => self::PASSWORD,
            'role' => 'admin', 'status' => 'Aktif',
        ]);

        $token = $this->attempt('PJ.Uji@Example.test', self::PASSWORD)->assertOk()
            ->assertJsonPath('access.role', 'admin')
            ->assertJsonPath('access.name', 'PJ Uji')
            ->assertJsonPath('access.email', self::EMAIL)
            ->json('token');

        $this->assertMatchesRegularExpression('/\A[a-zA-Z0-9]{64}\z/', $token);
        $this->assertDatabaseHas('mobile_attendance_sessions', [
            'token_hash' => hash('sha256', $token), 'user_id' => $admin->id, 'participant_id' => null,
        ]);
        $this->withToken($token)->getJson('/api/mobile/attendance')->assertOk();
        $this->withToken($token)->postJson('/api/mobile/logout')->assertOk();
        $this->withToken($token)->getJson('/api/mobile/attendance')->assertUnauthorized();
    }

    public function test_wrong_password_and_unknown_email_get_the_same_generic_401(): void
    {
        User::factory()->create(['email' => self::EMAIL, 'password' => self::PASSWORD, 'role' => 'admin', 'status' => 'Aktif']);

        $wrong = $this->attempt(self::EMAIL, 'SandiSalah12345')->assertUnauthorized()->json('message');
        $unknown = $this->attempt('tidak.ada@example.test', self::PASSWORD)->assertUnauthorized()->json('message');

        $this->assertSame('Email atau kata sandi salah.', $wrong);
        $this->assertSame($wrong, $unknown);
        $this->attempt('tidak.ada@example.test', 'awal'.chr(0).'akhir')->assertUnauthorized()
            ->assertJsonPath('message', $wrong);
        $this->assertDatabaseCount('mobile_attendance_sessions', 0);
    }

    public function test_non_admin_or_inactive_accounts_are_rejected(): void
    {
        // Kolom role hanya admin/superadmin; akun non-admin = peserta atau admin nonaktif.
        User::factory()->create(['email' => 'nonaktif@example.test', 'password' => self::PASSWORD, 'role' => 'admin', 'status' => 'Nonaktif']);
        Participant::factory()->create(['email' => 'peserta@example.test']);

        $this->attempt('nonaktif@example.test', self::PASSWORD)->assertUnauthorized();
        $this->attempt('peserta@example.test', self::PASSWORD)->assertUnauthorized();
        $this->assertDatabaseCount('mobile_attendance_sessions', 0);
    }

    public function test_repeated_failures_are_throttled_per_email_and_ip(): void
    {
        User::factory()->create(['email' => self::EMAIL, 'password' => self::PASSWORD, 'role' => 'admin', 'status' => 'Aktif']);

        for ($i = 0; $i < 5; $i++) {
            $this->attempt(self::EMAIL, 'SandiSalah12345')->assertUnauthorized();
        }
        $this->attempt(self::EMAIL, self::PASSWORD)->assertStatus(429)
            ->assertJsonPath('code', 'TOO_MANY_ATTEMPTS');
        $this->assertDatabaseCount('mobile_attendance_sessions', 0);
    }

    public function test_input_is_validated(): void
    {
        $this->postJson('/api/mobile/login/admin', ['email' => 'bukan-email', 'password' => ''])
            ->assertUnprocessable()->assertJsonValidationErrors(['email', 'password']);
    }

    public function test_artisan_command_creates_and_updates_a_hashed_admin_password_from_env(): void
    {
        putenv('SIMELAYUR_ADMIN_PASSWORD='.self::PASSWORD);
        $_ENV['SIMELAYUR_ADMIN_PASSWORD'] = $_SERVER['SIMELAYUR_ADMIN_PASSWORD'] = self::PASSWORD;
        try {
            $this->artisan('simelayur:admin-password', ['email' => 'Baru@Example.test', '--name' => 'Admin Baru'])
                ->doesntExpectOutputToContain(self::PASSWORD)
                ->assertSuccessful();

            $user = User::query()->where('email', 'baru@example.test')->firstOrFail();
            $this->assertSame('admin', $user->role);
            $this->assertSame('Aktif', $user->status);
            $this->assertNotSame(self::PASSWORD, $user->getRawOriginal('password'));
            $this->assertTrue(Hash::check(self::PASSWORD, $user->password));
            $this->attempt('baru@example.test', self::PASSWORD)->assertOk()->assertJsonPath('access.role', 'admin');

            Participant::factory()->create(['email' => 'peserta@example.test']);
            $this->artisan('simelayur:admin-password', ['email' => 'peserta@example.test'])->assertFailed();
        } finally {
            putenv('SIMELAYUR_ADMIN_PASSWORD');
            unset($_ENV['SIMELAYUR_ADMIN_PASSWORD'], $_SERVER['SIMELAYUR_ADMIN_PASSWORD']);
        }
    }

    public function test_artisan_command_rejects_weak_passwords_from_the_prompt(): void
    {
        $this->artisan('simelayur:admin-password', ['email' => 'lemah@example.test', '--name' => 'Admin'])
            ->expectsQuestion('Kata sandi (minimal 12 karakter, huruf besar/kecil dan angka)', 'pendek')
            ->expectsQuestion('Ulangi kata sandi', 'pendek')
            ->assertFailed();
        $this->assertDatabaseMissing('users', ['email' => 'lemah@example.test']);
    }

    private function attempt(string $email, string $password)
    {
        return $this->postJson('/api/mobile/login/admin', [
            'email' => $email, 'password' => $password, 'device_name' => 'Tes',
        ]);
    }
}
