<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Schema;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

umask(0077);
$home = '/home/dkpppid';
$root = $home.'/si-melayur-app';
$stage = $home.'/si-melayur-staging-monitoring-43afa7d';
$files = [
    'app/Http/Controllers/Api/Concerns/ResolvesMobileSession.php' => ['40b4095c75cf934c9804695e87f3d6718e159e32433e9e38d9c3a9ba62d32489', null],
    'app/Services/MobileAttendanceRoster.php' => ['72da8dad7d4afd4d851479d323632bc4795dd34c97c146431a9c2cb5ef59c870', null],
    'app/Http/Controllers/Api/MobileAdminAttendanceController.php' => ['41a06a16a6692c73bd11a123e0eaa8a57f4985eb883b00b72f88fe6b105ca3b2', null],
    'app/Http/Controllers/Api/MobileAttendanceController.php' => ['4cf334868d33317cb7b7704a5c1459a2f65761e51e0351ded67fd48e04965691', '68bee85f2d8d296781fa94ab2fb26384e6ead9882ef4efd221b8da90c7a0d436'],
    'config/attendance.php' => ['23dca37e9174ecb822629796f87b0c578310d36a85087d6a7df6bc7df0277f28', '403f4abdee9dd6621267e9677e4c5bacd4cce87b831ec8f378ecf927bb33c734'],
    'routes/api.php' => ['6040495cbdd8744153316a6de92dada809255123ca4f4e2c0fc4fc7ed2ea1b04', '8edbce803df370a4553ead18ba2550c8de11ecb41576a33602a3f9fdb9dd55f9'],
];

function must(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

function hasHash(string $file, string $hash): bool
{
    return is_file($file) && ! is_link($file) && hash_file('sha256', $file) === $hash;
}

function publishFile(string $source, string $target, int $mode): void
{
    $temp = tempnam(dirname($target), '.monitoring-');
    must($temp !== false, 'Tidak bisa membuat file sementara untuk '.basename($target));
    try {
        must(realpath(dirname($temp)) === realpath(dirname($target)), 'Folder tujuan tidak dapat ditulis.');
        must(copy($source, $temp) && chmod($temp, $mode) && rename($temp, $target), 'Gagal menyalin '.basename($target));
    } finally {
        if (is_file($temp)) {
            unlink($temp);
        }
    }
}

function runArtisan(string $command, array $options = []): string
{
    $app = require 'bootstrap/app.php';
    $kernel = $app->make(Kernel::class);
    must($kernel->call($command, $options + ['--no-ansi' => true, '--no-interaction' => true]) === 0, 'Artisan gagal: '.$command);

    return $kernel->output();
}

$backupFiles = [];
$changed = [];
$createdDirectory = null;
$phase = 'pemeriksaan awal';
try {
    must(__DIR__ === $stage && realpath($root) === $root && chdir($root), 'Jalur produksi atau staging berbeda.');
    $lock = @fopen($stage.'/monitoring-43afa7d.attempt', 'x');
    if ($lock === false) {
        exit(0);
    }
    fclose($lock);
    foreach ($files as $path => [$new, $old]) {
        must(hasHash($stage.'/'.$path, $new), 'File staging berbeda: '.$path);
        must($old === null ? ! file_exists($path) && ! is_link($path) : hasHash($path, $old), 'File produksi berbeda: '.$path);
        $directory = dirname($path);
        if (! is_dir($directory)) {
            $directory = dirname($directory);
        }
        must(realpath($directory) === $root.'/'.$directory && is_writable($directory), 'Folder produksi tidak dapat ditulis: '.$directory);
    }

    require 'vendor/autoload.php';
    $app = require 'bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    $mobileBefore = config('attendance.mobile');
    must($app->isProduction() && is_array($mobileBefore) && ! empty($mobileBefore['google_client_id']) && empty($mobileBefore['office']['active']), 'Konfigurasi produksi, Google, atau area tidak sesuai.');
    must(Schema::hasTable('mobile_attendances') && Schema::hasTable('mobile_attendance_sessions'), 'Tabel presensi belum lengkap.');
    $configCache = $app->getCachedConfigPath();
    $routesCache = $app->getCachedRoutesPath();
    foreach ([$configCache, $routesCache] as $path) {
        must(realpath(dirname($path)) === $root.'/bootstrap/cache' && ! is_link($path), 'Lokasi cache berbeda.');
    }

    $phase = 'pencadangan';
    $backup = $home.'/si-melayur-cadangan-monitoring-43afa7d-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(3));
    must(mkdir($backup, 0700), 'Folder cadangan gagal dibuat.');
    foreach ([...array_keys($files), $configCache, $routesCache] as $path) {
        if (is_file($path)) {
            $target = $backup.'/'.basename($path);
            must(! file_exists($target) && copy($path, $target) && chmod($target, 0600) && hash_file('sha256', $target) === hash_file('sha256', $path), 'Cadangan gagal: '.basename($path));
            $backupFiles[$path] = [$target, fileperms($path) & 0777];
        }
    }
    echo 'Cadangan: '.$backup.PHP_EOL;

    $phase = 'pemasangan';
    foreach ($files as $path => [$new, $old]) {
        if (! is_dir(dirname($path))) {
            must(mkdir(dirname($path), 0755), 'Folder Concerns gagal dibuat.');
            $createdDirectory = dirname($path);
        }
        $changed[] = $path;
        publishFile($stage.'/'.$path, $path, $backupFiles[$path][1] ?? 0644);
        must(hasHash($path, $new), 'Checksum hasil berbeda: '.$path);
    }

    $phase = 'verifikasi';
    $changed[] = $configCache;
    runArtisan('config:cache');
    $cached = require $configCache;
    $mobileAfter = $cached['attendance']['mobile'] ?? [];
    must(($mobileAfter['google_client_id'] ?? null) === $mobileBefore['google_client_id'] && ($mobileAfter['office'] ?? null) === $mobileBefore['office'] && ($mobileAfter['check_in_deadline'] ?? null) !== null, 'Konfigurasi mobile berubah di luar cakupan.');
    if (isset($backupFiles[$routesCache])) {
        $changed[] = $routesCache;
        runArtisan('route:cache');
    }
    $routes = json_decode(runArtisan('route:list', ['--path' => 'api/', '--json' => true]), true, 512, JSON_THROW_ON_ERROR);
    $registered = array_map(static fn ($route) => $route['method'].' '.$route['uri'], $routes);
    $expected = [
        'POST api/mobile/login/google',
        'POST api/mobile/login/admin',
        'GET|HEAD api/mobile/admin/attendance',
        'GET|HEAD api/mobile/admin/attendance/{application}',
        'POST api/mobile/admin/attendance/export',
        'GET|HEAD api/mobile/admin/attendance/export/{user}',
        'GET|HEAD api/mobile/attendance',
        'POST api/mobile/attendance',
        'POST api/mobile/logout',
        'POST api/participants/verify',
    ];
    must(array_diff($expected, $registered) === [], 'Sebagian rute API belum terdaftar.');
    echo implode(PHP_EOL, $expected).PHP_EOL.'STATUS: OK | monitoring 43afa7d terpasang'.PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, 'GAGAL pada '.$phase.': '.($error::class === RuntimeException::class ? $error->getMessage() : $error::class).PHP_EOL);
    $failed = [];
    foreach (array_reverse($changed) as $path) {
        try {
            if (isset($backupFiles[$path])) {
                publishFile($backupFiles[$path][0], $path, $backupFiles[$path][1]);
            } elseif (is_file($path)) {
                must(unlink($path), 'Tidak dapat menghapus file baru.');
            }
        } catch (Throwable) {
            $failed[] = basename($path);
        }
    }
    if ($createdDirectory !== null && is_dir($createdDirectory)) {
        @rmdir($createdDirectory);
    }
    if ($changed !== []) {
        fwrite(STDERR, ($failed === [] ? 'File produksi dipulihkan.' : 'Perlu pulihkan manual: '.implode(', ', $failed)).PHP_EOL);
    }
    exit(1);
}
