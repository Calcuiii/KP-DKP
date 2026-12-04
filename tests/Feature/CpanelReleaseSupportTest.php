<?php

namespace Tests\Feature;

use App\Models\User;
use App\Providers\AppServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class CpanelReleaseSupportTest extends TestCase
{
    use RefreshDatabase;

    public function test_private_password_file_provisions_once_and_is_removed_after_success(): void
    {
        $directory = storage_path('app/private/deployment');
        if (! is_dir($directory)) {
            mkdir($directory, 0700, true);
        }
        $path = $directory.'/test-'.bin2hex(random_bytes(8)).'.txt';
        $password = 'LocalFixtureStrong42';
        file_put_contents($path, $password."\n");
        try {
            $this->artisan('admin:provision', ['email' => 'release@example.test', '--name' => 'Release Operator', '--password-file' => $path])
                ->doesntExpectOutputToContain($password)->assertSuccessful();
            $this->assertFileDoesNotExist($path);
            $admin = User::where('email', 'release@example.test')->firstOrFail();
            $this->assertTrue(Hash::check($password, $admin->password));
            file_put_contents($path, 'DifferentPassword42');
            $this->artisan('admin:provision', ['email' => 'release@example.test', '--name' => 'Release Operator', '--password-file' => $path])->assertFailed();
            $this->assertTrue(Hash::check($password, $admin->fresh()->password));
        } finally {
            @unlink($path);
        }
    }

    public function test_password_file_outside_private_deployment_directory_is_rejected(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'cpanel-password-test-');
        file_put_contents($path, 'LocalFixtureStrong42');
        try {
            $this->artisan('admin:provision', ['email' => 'release@example.test', '--name' => 'Release Operator', '--password-file' => $path])->assertFailed();
            $this->assertDatabaseCount('users', 0);
            $this->assertFileExists($path);
        } finally {
            @unlink($path);
        }
    }

    public function test_split_public_path_updates_assets_and_storage_link_location(): void
    {
        $original = $this->app->publicPath();
        $directory = storage_path('framework/testing/release-public-'.bin2hex(random_bytes(8)));
        mkdir($directory, 0700, true);
        try {
            config(['deployment.public_path' => $directory]);
            (new AppServiceProvider($this->app))->register();
            $this->assertSame(realpath($directory), public_path());
            $this->assertSame(storage_path('app/public'), config('filesystems.links')[public_path('storage')]);
            $this->assertArrayNotHasKey($original.DIRECTORY_SEPARATOR.'storage', config('filesystems.links'));
        } finally {
            $this->app->usePublicPath($original);
            @rmdir($directory);
        }
    }
}
