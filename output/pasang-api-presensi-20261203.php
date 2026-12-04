<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

umask(0077);
$home = '/home/dkpppid';
$root = $home.'/si-melayur-app';
$stage = $home.'/si-melayur-staging-presensi';
$migration = '2026_12_03_000000_create_mobile_attendance_tables';

$files = [
    'app/Services/AttendanceParticipantLookup.php' => ['8b28d2105e64cd6a984909725e15fa02ba7dc5780467257a15f18b58dd368c50', null],
    'app/Services/MobileAttendanceLocation.php' => ['64bad34c8b6dcdee44355f969474b1389ca64dbe11cc569b5ea4dad1f6b189bf', null],
    'app/Services/MobileGoogleIdentity.php' => ['849cee34aa2de04564cc33d7aae09bb893a22e5baedc9b086e5490a6d5882fca', null],
    'app/Http/Controllers/Api/MobileAttendanceController.php' => ['43a1f0108167b6a642b22deb9e9d7ba2c4920a458d65f2b42247ad82e8ee9623', null],
    'app/Http/Controllers/Api/VerifyAttendanceParticipantController.php' => ['8d0f4bc86e7a2f29f4d4187d52f0297b9bb51b9f627c69b8efd50ab33866b88a', '8f904e8f5bc497663b7a2f1e9e5cd5bed180a50452e1c34d2dd8da388626c987'],
    'config/attendance.php' => ['403f4abdee9dd6621267e9677e4c5bacd4cce87b831ec8f378ecf927bb33c734', 'fe800567bbf7660f5449743c94cede413df3558d47a69572fecf5e987ae32cb6'],
    'routes/api.php' => ['889ff71533000c29c120e485dec3636c110c314ba8924aa030039525a3ae0cbc', '6e7a11bd93a99b57feae783a53297c3efcccb9eadd17f98f0db5daf50810a10a'],
];

function need(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

function verifyFile(string $path, string $sha256): void
{
    need(is_file($path) && ! is_link($path) && hash_file('sha256', $path) === $sha256, 'Isi file berbeda atau tidak terbaca: '.$path);
}

function atomicCopy(string $source, string $target, int $mode): void
{
    $temporary = tempnam(dirname($target), '.presensi-');
    need($temporary !== false, 'Gagal membuat file sementara: '.$target);
    try {
        need(realpath(dirname($temporary)) === realpath(dirname($target)), 'Folder tujuan tidak dapat ditulis: '.$target);
        need(copy($source, $temporary) && chmod($temporary, $mode) && rename($temporary, $target), 'Gagal menyalin: '.$target);
    } finally {
        if (is_file($temporary)) {
            unlink($temporary);
        }
    }
}

function artisan(string $command, array $options = []): string
{
    $application = require 'bootstrap/app.php';
    $kernel = $application->make(Kernel::class);
    $status = $kernel->call($command, $options + ['--no-ansi' => true, '--no-interaction' => true]);
    $output = $kernel->output();
    need($status === 0, 'Artisan '.$command.' gagal. '.$output);

    return $output;
}

$originals = [];
$changed = [];
try {
    need(chdir($root), 'Folder aplikasi aktif tidak ditemukan.');
    verifyFile('database/migrations/'.$migration.'.php', '6821e48c02fcb1f74533733ab3a36c01a78dc3a412bf533f4e634ff2b3bc7878');
    foreach ($files as $path => [$newHash, $oldHash]) {
        verifyFile($stage.'/'.$path, $newHash);
        if ($oldHash === null) {
            need(! file_exists($path) && ! is_link($path), 'File tujuan sudah ada: '.$path);
        } else {
            verifyFile($path, $oldHash);
        }
    }

    require 'vendor/autoload.php';
    $app = require 'bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    $database = DB::connection();
    need($database->getDatabaseName() === 'dkpppid_simelayur_baru', 'Nama database aktif perlu diperiksa.');
    need($database->table('migrations')->where('migration', $migration)->exists(), 'Migrasi presensi belum tercatat.');
    foreach (['mobile_attendance_sessions', 'mobile_attendances'] as $table) {
        need($database->getSchemaBuilder()->hasTable($table), 'Tabel presensi belum lengkap: '.$table);
    }

    $configCache = $app->getCachedConfigPath();
    $routesCache = $app->getCachedRoutesPath();
    $backup = $home.'/si-melayur-cadangan-api-presensi-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(3));
    need(mkdir($backup, 0700), 'Folder cadangan tidak dapat dibuat.');
    foreach ([...array_keys($files), $configCache, $routesCache] as $path) {
        need(! is_link($path), 'File tujuan berupa symlink: '.$path);
        if (is_file($path)) {
            $backupFile = $backup.'/'.basename($path);
            $mode = fileperms($path);
            need($mode !== false && ! file_exists($backupFile) && copy($path, $backupFile), 'File cadangan gagal dibuat: '.$path);
            $originals[$path] = [$backupFile, $mode & 0777];
        }
    }
    echo 'Cadangan file: '.$backup.PHP_EOL;

    foreach (array_keys($files) as $path) {
        if ($path === 'routes/api.php') {
            // Load the new config before adding the public routes.
            $changed[] = $configCache;
            artisan('config:cache');
            $cached = require $configCache;
            $mobile = $cached['attendance']['mobile'] ?? null;
            need(is_array($mobile) && empty($mobile['google_client_id']) && empty($mobile['office']['active']), 'Periksa konfigurasi Google dan lokasi sebelum membuka API.');
        }
        $changed[] = $path;
        atomicCopy($stage.'/'.$path, $path, $originals[$path][1] ?? 0644);
    }

    if (is_file($routesCache)) {
        $changed[] = $routesCache;
        artisan('route:clear');
    }
    $routes = json_decode(artisan('route:list', ['--path' => 'api/', '--json' => true]), true, 512, JSON_THROW_ON_ERROR);
    $registered = array_map(fn ($route) => $route['method'].' '.$route['uri'], $routes);
    $expected = [
        'POST api/mobile/login/google',
        'GET|HEAD api/mobile/attendance',
        'POST api/mobile/attendance',
        'POST api/mobile/logout',
        'POST api/participants/verify',
    ];
    need(array_diff($expected, $registered) === [], 'Sebagian rute API belum terdaftar.');
    echo implode(PHP_EOL, $expected).PHP_EOL;
    echo 'STATUS: OK | file API presensi terpasang.'.PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, 'GAGAL: '.$error->getMessage().PHP_EOL);
    $failed = [];
    foreach (array_reverse($changed) as $path) {
        try {
            if (isset($originals[$path])) {
                atomicCopy($originals[$path][0], $path, $originals[$path][1]);
            } elseif (is_file($path)) {
                need(unlink($path), 'File tidak dapat dilepas.');
            }
        } catch (Throwable) {
            $failed[] = $path;
        }
    }
    if ($failed !== []) {
        fwrite(STDERR, 'Cek cadangan untuk: '.implode(', ', $failed).PHP_EOL);
    } elseif ($changed !== []) {
        fwrite(STDERR, 'File yang sempat diubah sudah dipulihkan.'.PHP_EOL);
    }
    exit(1);
}
