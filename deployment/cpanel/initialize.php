<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

// CLI/Cron only. Never place this file inside public_html.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// Configuration caches and installation state may contain credentials.
umask(0077);

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

$directory = storage_path('app/private/deployment');
if (! is_dir($directory)) {
    mkdir($directory, 0700, true);
}
$lock = fopen($directory.'/initialize.lock', 'c');
if (! $lock || ! flock($lock, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "Persiapan lain sedang berlangsung.\n");
    exit(1);
}

$passwordFile = null;
$exitCode = 0;
$stage = 'validasi konfigurasi';
try {
    if (is_file($directory.'/installed.json')) {
        echo "Instalasi awal sudah selesai. Tidak ada key atau password yang diganti. Hapus Cron persiapan ini.\n";

        return;
    }
    if (! app()->isProduction() || config('app.debug') || ! filled(config('deployment.public_path'))) {
        throw new RuntimeException;
    }
    $driver = config('database.default');
    $connection = config('database.connections.'.$driver, []);
    if (! in_array($driver, ['mysql', 'sqlite'], true) || empty($connection['database'])
        || ($driver === 'mysql' && empty($connection['username']))) {
        throw new RuntimeException;
    }
    $credentialsPath = $directory.'/admin.json';
    if (! is_readable($credentialsPath) || filesize($credentialsPath) > 16384) {
        throw new RuntimeException;
    }
    $credentials = json_decode(file_get_contents($credentialsPath), true, 512, JSON_THROW_ON_ERROR);
    $validator = Validator::make($credentials, [
        'email' => ['required', 'email', 'max:255'],
        'name' => ['required', 'string', 'max:255'],
        'password' => ['required', Password::min(12)->mixedCase()->numbers()],
    ]);
    if ($validator->fails()) {
        throw new RuntimeException;
    }

    $stage = 'pemeriksaan database khusus';
    $fingerprint = hash('sha256', json_encode([$driver, $connection['host'] ?? '', $connection['port'] ?? '', $connection['database'], $connection['username'] ?? '']));
    $startedPath = $directory.'/started.json';
    if (is_file($startedPath)) {
        $started = json_decode(file_get_contents($startedPath), true, 512, JSON_THROW_ON_ERROR);
        if (! hash_equals($fingerprint, $started['database_fingerprint'] ?? '')) {
            throw new RuntimeException;
        }
    } else {
        if (Schema::getTables() !== []) {
            throw new RuntimeException('Use an empty dedicated database.');
        }
        file_put_contents($startedPath, json_encode(['database_fingerprint' => $fingerprint]));
        chmod($startedPath, 0600);
    }

    $stage = 'APP_KEY';
    if (! filled(config('app.key')) && $kernel->call('key:generate', ['--force' => true]) !== 0) {
        throw new RuntimeException;
    }
    $stage = 'migrasi';
    if ($kernel->call('migrate', ['--force' => true]) !== 0) {
        throw new RuntimeException;
    }
    $stage = 'superadmin';
    $passwordFile = tempnam($directory, 'admin-password-');
    chmod($passwordFile, 0600);
    file_put_contents($passwordFile, $credentials['password']);
    if ($kernel->call('admin:provision', [
        'email' => $credentials['email'], '--name' => $credentials['name'], '--password-file' => $passwordFile,
    ]) !== 0) {
        throw new RuntimeException;
    }
    $passwordFile = null;
    $stage = 'cache';
    // Keep routes uncached: trimming a subdirectory's root URI in the
    // framework's compiled matcher loses its base path on this release.
    foreach (['config:cache', 'route:clear', 'view:cache'] as $command) {
        if ($kernel->call($command) !== 0) {
            throw new RuntimeException;
        }
    }
    $stage = 'penghapusan file password';
    if (! unlink($credentialsPath)) {
        throw new RuntimeException;
    }
    file_put_contents($directory.'/installed.json', json_encode(['installed_at' => gmdate(DATE_ATOM), 'database_fingerprint' => $fingerprint]));
    chmod($directory.'/installed.json', 0600);
    echo "Instalasi awal selesai. File kredensial admin telah dihapus. Hapus Cron persiapan dan jalankan deployment:check sebelum membuka akses publik.\n";
} catch (Throwable $exception) {
    // Do not print exception messages: database/provider messages can contain secrets.
    fwrite(STDERR, 'Persiapan gagal pada tahap '.$stage.' ('.get_class($exception)."). Periksa konfigurasi privat; jangan jalankan ulang dengan database berbeda.\n");
    $exitCode = 1;
} finally {
    if ($passwordFile && is_file($passwordFile)) {
        unlink($passwordFile);
    }
    flock($lock, LOCK_UN);
    fclose($lock);
}
exit($exitCode);
