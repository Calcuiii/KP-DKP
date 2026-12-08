<?php

namespace App\Console\Commands;

use App\Models\Participant;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

/**
 * Membuat atau memperbarui akun PJ/admin untuk login email + kata sandi di
 * aplikasi mobile. Kata sandi hanya dibaca dari prompt tersembunyi atau dari
 * env SIMELAYUR_ADMIN_PASSWORD, tidak pernah dari argumen.
 */
class SetAdminPassword extends Command
{
    protected $signature = 'simelayur:admin-password {email} {--name= : Nama tampilan bila akun baru}';

    protected $description = 'Buat atau perbarui kata sandi akun admin SI-MELAYUR (kata sandi disimpan ter-hash)';

    public function handle(): int
    {
        $email = mb_strtolower(trim((string) $this->argument('email')));
        if (Participant::query()->whereRaw('LOWER(email) = ?', [$email])->exists()) {
            $this->error('Email ini terdaftar sebagai peserta. Gunakan email lain untuk akun admin.');

            return self::FAILURE;
        }

        $existing = User::query()->whereRaw('LOWER(email) = ?', [$email])->first();
        if ($existing && ! $existing->isAdmin()) {
            $this->error('Email ini dipakai akun non-admin. Ubah perannya lewat pengelolaan admin.');

            return self::FAILURE;
        }

        $fromEnv = Env::get('SIMELAYUR_ADMIN_PASSWORD');
        if (is_string($fromEnv) && $fromEnv !== '') {
            $password = $confirmation = $fromEnv;
        } else {
            $password = (string) $this->secret('Kata sandi (minimal 12 karakter, huruf besar/kecil dan angka)', false);
            $confirmation = (string) $this->secret('Ulangi kata sandi', false);
        }

        $name = $existing?->name ?: ($this->option('name') ?: $this->ask('Nama administrator'));
        $validator = Validator::make(
            ['email' => $email, 'name' => $name, 'password' => $password, 'password_confirmation' => $confirmation],
            [
                'email' => ['required', 'email', 'max:255'],
                'name' => ['required', 'string', 'max:255'],
                'password' => ['required', 'confirmed', Password::min(12)->mixedCase()->numbers()],
            ],
        );
        if ($validator->fails()) {
            $this->error('Data tidak valid. Periksa email, nama, serta panjang dan konfirmasi kata sandi.');

            return self::FAILURE;
        }

        $user = $existing ?? new User(['role' => 'admin']);
        // Cast "hashed" pada model User menyimpan kata sandi dalam bentuk hash.
        $user->fill(['name' => $name, 'email' => $email, 'password' => $password, 'status' => 'Aktif']);
        $user->save();
        $this->info(($existing ? 'Akun admin diperbarui' : 'Akun admin dibuat').'. Kata sandi tidak ditampilkan.');

        return self::SUCCESS;
    }
}
