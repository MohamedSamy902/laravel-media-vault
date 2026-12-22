<?php

declare(strict_types=1);

namespace MohamedSamy902\LaravelMediaVault\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use MohamedSamy902\LaravelMediaVault\Exceptions\SsrfException;
use MohamedSamy902\LaravelMediaVault\Models\FileUpload;
use MohamedSamy902\LaravelMediaVault\Security\SsrfValidator;
use MohamedSamy902\LaravelMediaVault\Services\ResumableUploadService;
use MohamedSamy902\LaravelMediaVault\Support\TrashPath;
use MohamedSamy902\LaravelMediaVault\Tests\TestCase;

class SecurityReleaseFixesTest extends TestCase
{
    use RefreshDatabase;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('media-vault.database.enabled', true);
        $app['config']->set('media-vault.security.strict_mime_validation', true);
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        $app['config']->set('filesystems.disks.public.visibility', 'public');
        $app['config']->set('filesystems.disks.public.driver', 'local');
    }

    public function test_html_upload_is_rejected(): void
    {
        Storage::fake('public');

        $file = UploadedFile::fake()->createWithContent('page.html', '<html><body>hi</body></html>');

        $this->expectException(\RuntimeException::class);
        $this->service()->upload($file);
    }

    public function test_public_disk_trash_is_not_left_on_the_public_disk(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('uploads/default/secret.pdf', 'private-bytes');

        $record = FileUpload::create([
            'original_name' => 'secret.pdf',
            'name' => 'secret.pdf',
            'path' => 'uploads/default/secret.pdf',
            'disk' => 'public',
            'mime_type' => 'application/pdf',
            'type' => 'document',
            'size' => 13,
            'is_used' => false,
        ]);

        $repo = $this->app->make(\MohamedSamy902\LaravelMediaVault\Contracts\FileRepositoryContract::class);
        $this->assertTrue($repo->delete($record->path, false));

        Storage::disk('public')->assertMissing('uploads/default/secret.pdf');
        Storage::disk('public')->assertMissing(TrashPath::toTrash($record->path));
        Storage::disk('local')->assertExists(TrashPath::toTrash($record->path));
    }

    public function test_resumable_session_rejects_missing_token(): void
    {
        $service = $this->app->make(ResumableUploadService::class);
        $session = $service->startSession('clip.mp4', 'video/mp4', 1000, 1, 'public', 'uploads');

        $this->assertNotEmpty($session->session_token);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unauthorized access to upload session');
        $service->getSession($session->session_id);
    }

    public function test_ipv4_mapped_and_nat64_loopback_are_blocked(): void
    {
        $validator = new SsrfValidator();

        foreach (['http://[::ffff:127.0.0.1]/admin', 'http://[64:ff9b::7f00:1]/admin'] as $url) {
            try {
                $validator->validate($url);
                $this->fail("Expected SSRF block for {$url}");
            } catch (SsrfException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }

    private function service(): \MohamedSamy902\LaravelMediaVault\Services\MediaVaultService
    {
        return $this->app->make(\MohamedSamy902\LaravelMediaVault\Services\MediaVaultService::class);
    }
}
