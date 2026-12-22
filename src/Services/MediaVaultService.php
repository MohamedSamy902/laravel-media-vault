<?php

declare(strict_types=1);

namespace MohamedSamy902\LaravelMediaVault\Services;

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Auth;
use MohamedSamy902\LaravelMediaVault\Contracts\MediaVaultContract;
use MohamedSamy902\LaravelMediaVault\Contracts\QuotaManagerContract;
use MohamedSamy902\LaravelMediaVault\ValueObjects\UploadResult;
use RuntimeException;

use MohamedSamy902\LaravelMediaVault\Security\VirusScanner;

/**
 * Orchestrates file upload operations.
 *
 * This class does not implement any storage, validation, downloading, or
 * processing logic itself. It delegates each concern to a focused dependency:
 *
 *   - UrlDownloader     : fetches files from remote URLs
 *   - FileValidator     : validates MIME types and Laravel validation rules
 *   - StorageManager    : writes files to disk, generates URLs, handles deletion
 *   - QuotaManagerContract : enforces per-user storage limits
 *   - VirusScanner      : scans files for viruses and malware before storage
 *
 * The upload() method accepts three source types:
 *   1. A URL string (or array of URLs) — delegates to UrlDownloader
 *   2. An Illuminate Request — supports chunked and multi-file uploads
 *   3. A direct UploadedFile (or array of files)
 */
class MediaVaultService implements MediaVaultContract
{
    private readonly VirusScanner $virusScanner;

    public function __construct(
        private readonly UrlDownloader         $urlDownloader,
        private readonly FileValidator         $fileValidator,
        private readonly StorageManager        $storageManager,
        private readonly QuotaManagerContract  $quotaManager,
        ?VirusScanner                           $virusScanner = null,
    ) {
        $this->virusScanner = $virusScanner ?? app(VirusScanner::class);
    }

    /**
     * Uploads a file from the given source to the configured storage disk.
     *
     * @param mixed $source  The upload source
     * @param array<string, mixed> $options
     *
     * @return UploadResult|array<int, UploadResult|array<string, mixed>>
     * @throws RuntimeException When the source is invalid or the upload fails
     */
    #[\Override]
    public function upload(mixed $source, array $options = []): UploadResult|array
    {
        $disk       = $options['disk']        ?? (string) config('media-vault.storage.disk', 'public');
        $basePath   = $options['path']        ?? (string) config('media-vault.storage.path', 'uploads');
        $folderName = $options['folder_name'] ?? (string) config('media-vault.storage.default_folder', 'default');

        $this->assertCloudDependenciesInstalled($disk);

        $storagePath = $folderName
            ? trim($basePath, '/') . '/' . trim($folderName, '/')
            : trim($basePath, '/');

        $customRules = $options['validation_rules'] ?? [];

        if (isset($options['url'])) {
            return $this->handleUrlSource($options['url'], $storagePath, $disk, $options, $customRules);
        }

        if ($source instanceof Request) {
            return $this->handleRequestSource($source, $storagePath, $disk, $options, $customRules);
        }

        return $this->handleDirectSource($source, $storagePath, $disk, $options, $customRules);
    }

    /**
     * Uploads one or more files from a remote URL.
     *
     * @param string|array<int, string> $url
     * @param array<string, mixed> $options
     * @return UploadResult|array<int, UploadResult|array<string, mixed>>
     */
    #[\Override]
    public function uploadFromUrl(string|array $url, array $options = []): UploadResult|array
    {
        $options['url'] = $url;
        return $this->upload(null, $options);
    }

    /**
     * Soft-deletes (moves to trash) a file or a batch of files.
     *
     * @param int|string|array<int, int|string> $idOrPath
     * @return array<string, mixed>|array<int, array<string, mixed>>
     */
    #[\Override]
    public function trash(int|string|array $idOrPath): array
    {
        return $this->mutateMany($idOrPath, fn (int|string $item) => $this->storageManager->trash($item));
    }

    /**
     * Restores a soft-deleted file (or batch) from trash.
     *
     * @param int|string|array<int, int|string> $idOrPath
     * @return array<string, mixed>|array<int, array<string, mixed>>
     */
    #[\Override]
    public function restore(int|string|array $idOrPath): array
    {
        return $this->mutateMany($idOrPath, fn (int|string $item) => $this->storageManager->restore($item));
    }

    /**
     * Permanently deletes a file or batch from database and storage.
     *
     * @param int|string|array<int, int|string> $idOrPath
     * @return array<string, mixed>|array<int, array<string, mixed>>
     */
    #[\Override]
    public function forceDelete(int|string|array $idOrPath): array
    {
        return $this->mutateMany($idOrPath, fn (int|string $item) => $this->storageManager->forceDelete($item));
    }

    /**
     * Permanently deletes a file or a batch of files.
     *
     * Alias of forceDelete() for backward compatibility.
     *
     * @param int|string|array<int, int|string> $idOrPath
     * @return array<string, mixed>|array<int, array<string, mixed>>
     */
    #[\Override]
    public function delete(int|string|array $idOrPath): array
    {
        return $this->forceDelete($idOrPath);
    }

    /**
     * Mark upload record(s) as used. Optionally bind a polymorphic owner.
     *
     * @param int|string|array<int, int|string> $idOrPath
     * @param object|null $owner
     * @return array<string, mixed>|array<int, array<string, mixed>>
     */
    #[\Override]
    public function markAsUsed(int|string|array $idOrPath, ?object $owner = null): array
    {
        return $this->mutateMany($idOrPath, function (int|string $item) use ($owner) {
            $record = $this->findUploadRecord($item);
            if (!$record) {
                return ['status' => false, 'message' => "Upload [{$item}] was not found."];
            }

            $payload = ['is_used' => true];
            if ($owner instanceof \Illuminate\Database\Eloquent\Model) {
                $payload['model_type'] = $owner->getMorphClass();
                $payload['model_id'] = $owner->getKey();
            }

            $record->forceFill($payload)->save();

            return ['status' => true, 'message' => 'Marked as used.', 'id' => $record->id, 'path' => $record->path];
        });
    }

    /**
     * Mark upload record(s) as unused.
     *
     * @param int|string|array<int, int|string> $idOrPath
     * @return array<string, mixed>|array<int, array<string, mixed>>
     */
    #[\Override]
    public function markAsUnused(int|string|array $idOrPath, bool $clearOwnership = true): array
    {
        return $this->mutateMany($idOrPath, function (int|string $item) use ($clearOwnership) {
            $record = $this->findUploadRecord($item);
            if (!$record) {
                return ['status' => false, 'message' => "Upload [{$item}] was not found."];
            }

            $payload = ['is_used' => false];
            if ($clearOwnership) {
                $payload['model_type'] = null;
                $payload['model_id'] = null;
            }

            $record->forceFill($payload)->save();

            return ['status' => true, 'message' => 'Marked as unused.', 'id' => $record->id, 'path' => $record->path];
        });
    }

    /**
     * Resolve a temporary URL for a stored path (disk temporaryUrl or signed local route).
     */
    public function temporaryUrl(
        string $path,
        \DateTimeInterface|\DateInterval|int $expiration = 60,
        ?string $disk = null,
    ): ?string {
        return app(\MohamedSamy902\LaravelMediaVault\Support\TemporaryUrl::class)
            ->for($path, $expiration, $disk);
    }

    /**
     * @param int|string $idOrPath
     */
    private function findUploadRecord(int|string $idOrPath): ?\MohamedSamy902\LaravelMediaVault\Models\FileUpload
    {
        if (!config('media-vault.database.enabled', false)) {
            return null;
        }

        $modelClass = config('media-vault.database.model', \MohamedSamy902\LaravelMediaVault\Models\FileUpload::class);

        if (is_int($idOrPath) || ctype_digit((string) $idOrPath)) {
            return $modelClass::query()->find((int) $idOrPath);
        }

        return $modelClass::query()->where('path', $idOrPath)->first();
    }

    /**
     * @param int|string|array<int, int|string> $idOrPath
     * @param callable(int|string): array<string, mixed> $callback
     * @return array<string, mixed>|array<int, array<string, mixed>>
     */
    private function mutateMany(int|string|array $idOrPath, callable $callback): array
    {
        if (!is_array($idOrPath)) {
            return $callback($idOrPath);
        }

        $results = [];

        foreach ($idOrPath as $item) {
            try {
                $results[] = $callback($item);
            } catch (\Exception $e) {
                $results[] = ['status' => false, 'error' => $e->getMessage(), 'item' => $item];
            }
        }

        return $results;
    }

    /**
     * Handles uploads initiated from one or more remote URLs.
     *
     * @param string|array<string> $urls
     * @param string       $storagePath
     * @param string       $disk
     * @param array<string, mixed> $options
     * @param array<string, mixed> $customRules
     * @return UploadResult|array<int, UploadResult|array<string, mixed>>
     */
    private function handleUrlSource(
        string|array $urls,
        string       $storagePath,
        string       $disk,
        array        $options,
        array        $customRules,
    ): UploadResult|array {
        if (!is_array($urls)) {
            return $this->processSingleUrl($urls, $storagePath, $disk, $options, $customRules);
        }

        $results = [];

        foreach ($urls as $url) {
            try {
                $results[] = $this->processSingleUrl($url, $storagePath, $disk, $options, $customRules);
            } catch (\Exception $e) {
                Log::error("URL upload failed [{$url}]: " . $e->getMessage());
                $results[] = ['status' => false, 'error' => $e->getMessage(), 'url' => $url];
            }
        }

        return $results;
    }

    /**
     * Downloads a single URL and stores the result.
     *
     * @param string $url
     * @param string $storagePath
     * @param string $disk
     * @param array<string, mixed> $options
     * @param array<string, mixed> $customRules
     * @return UploadResult
     */
    private function processSingleUrl(
        string $url,
        string $storagePath,
        string $disk,
        array  $options,
        array  $customRules,
    ): UploadResult {
        $file = null;

        try {
            $file = $this->urlDownloader->download($url, $options);

            $this->fileValidator->validate($file, $file->getMimeType() ?? '', 'file', $customRules);

            $this->virusScanner->scan((string) $file->getRealPath());

            return $this->storeWithinQuota($file, $storagePath, $disk, $options);

        } finally {
            $this->cleanupTempFile($file);
        }
    }

    /**
     * Handles uploads submitted through an HTTP Request object.
     *
     * Supports three sub-cases:
     *   1. Chunked upload — returns progress JSON for incomplete chunks and a result for the final chunk.
     *   2. Multiple files under a "files" field.
     *   3. Single file under the configured field name.
     *
     * @param Request $request
     * @param string  $storagePath
     * @param string  $disk
     * @param array<string, mixed> $options
     * @param array<string, mixed> $customRules
     * @return UploadResult|array<mixed>
     */
    private function handleRequestSource(
        Request $request,
        string  $storagePath,
        string  $disk,
        array   $options,
        array   $customRules,
    ): UploadResult|array {
        $fieldName = $options['field_name'] ?? 'file';

        // Check if this is a chunked upload from our JS client
        if ($request->has(['chunkNumber', 'totalChunks', 'originalName'])) {
            $chunkIndex   = (int) $request->input('chunkNumber') - 1; // 0-based index
            $totalChunks  = (int) $request->input('totalChunks');
            $originalName = (string) $request->input('originalName');
            $sessionId    = $request->input('sessionId');
            $sessionToken = $request->input('sessionToken');
            
            $file = $request->file($fieldName);
            if (!$file instanceof UploadedFile || !$file->isValid()) {
                throw new RuntimeException('Chunk file is invalid or missing.');
            }

            if (!config('media-vault.database.enabled', true)) {
                throw new RuntimeException('Resumable chunked uploads require database tracking to be enabled (media-vault.database.enabled = true).');
            }

            $resumable = app(ResumableUploadService::class);
            
            if (!empty($sessionId)) {
                $existingSession = \MohamedSamy902\LaravelMediaVault\Models\UploadSession::where('session_id', $sessionId)->first();
                if ($existingSession === null || $existingSession->status === 'complete' || !$existingSession->isValid()) {
                    $sessionId = null;
                }
            }

            if (empty($sessionId)) {
                $totalSize = (int) $request->input('totalSize', $file->getSize() * $totalChunks);
                $session   = $resumable->startSession(
                    $originalName,
                    $file->getMimeType() ?? 'application/octet-stream',
                    $totalSize,
                    $totalChunks,
                    $disk,
                    trim($storagePath, '/'),
                    $options,
                );
                $sessionId = $session->session_id;
                $sessionToken = $session->session_token;
            }

            $progress = $resumable->uploadChunk((string) $sessionId, $chunkIndex, $file, is_string($sessionToken) ? $sessionToken : null);
            
            if (empty($progress['missing'])) {
                return $resumable->completeSession((string) $sessionId, $options, is_string($sessionToken) ? $sessionToken : null);
            }
            
            return [
                'status'    => true,
                'sessionId' => $sessionId,
                'sessionToken' => $sessionToken,
                'done'      => ($progress['received'] / $progress['total']) * 100,
                'missing'   => $progress['missing']
            ];
        }

        $files = $request->file('files') ?? $request->file($fieldName);

        if (is_array($files)) {
            return $this->processFileArray($files, $storagePath, $disk, $options, $customRules);
        }

        $file = $request->file($fieldName);

        if (!$file instanceof UploadedFile || !$file->isValid()) {
            throw new RuntimeException('The uploaded file is invalid or missing.');
        }

        $this->fileValidator->validate($file, $file->getMimeType() ?? '', $fieldName, $customRules);

        $this->virusScanner->scan((string) $file->getRealPath());

        return $this->storeWithinQuota($file, $storagePath, $disk, $options);
    }

    /**
     * Handles a direct UploadedFile or array of UploadedFiles passed by the caller.
     *
     * @param mixed  $source
     * @param string $storagePath
     * @param string $disk
     * @param array<string, mixed> $options
     * @param array<string, mixed> $customRules
     * @return UploadResult|array<mixed>
     */
    private function handleDirectSource(
        mixed  $source,
        string $storagePath,
        string $disk,
        array  $options,
        array  $customRules,
    ): UploadResult|array {
        if (is_array($source)) {
            return $this->processFileArray($source, $storagePath, $disk, $options, $customRules);
        }

        if (!$source instanceof UploadedFile || !$source->isValid()) {
            throw new RuntimeException('Invalid file: expected a valid UploadedFile instance.');
        }

        $this->fileValidator->validate($source, $source->getMimeType() ?? '', 'file', $customRules);

        $this->virusScanner->scan((string) $source->getRealPath());

        return $this->storeWithinQuota($source, $storagePath, $disk, $options);
    }

    /**
     * Processes an array of files, collecting results and continuing on partial failures.
     *
     * @param array<mixed> $files
     * @param string $storagePath
     * @param string $disk
     * @param array<string, mixed> $options
     * @param array<string, mixed> $customRules
     * @return array<int, UploadResult|array<string, mixed>>
     */
    private function processFileArray(
        array  $files,
        string $storagePath,
        string $disk,
        array  $options,
        array  $customRules,
    ): array {
        $results = [];

        foreach ($files as $file) {
            if (!$file instanceof UploadedFile || !$file->isValid()) {
                $name      = $file instanceof UploadedFile ? $file->getClientOriginalName() : 'unknown';
                $results[] = ['status' => false, 'error' => 'Invalid file.', 'original_name' => $name];
                continue;
            }

            try {
                $this->fileValidator->validate($file, $file->getMimeType() ?? '', 'file', $customRules);
                $this->virusScanner->scan((string) $file->getRealPath());
                $results[] = $this->storeWithinQuota($file, $storagePath, $disk, $options);
            } catch (\Exception $e) {
                $results[] = [
                    'status'        => false,
                    'error'         => $e->getMessage(),
                    'original_name' => $file->getClientOriginalName(),
                ];
            }
        }

        return $results;
    }

    /**
     * Checks the quota for the authenticated user before storing a file.
     *
     * Does nothing when quota enforcement is disabled or no user is authenticated.
     *
     * @param UploadedFile $file
     * @throws \MohamedSamy902\LaravelMediaVault\Exceptions\QuotaExceededException
     */
    /**
     * @param array<string, mixed> $options
     */
    private function storeWithinQuota(UploadedFile $file, string $storagePath, string $disk, array $options): \MohamedSamy902\LaravelMediaVault\ValueObjects\UploadResult
    {
        $store = fn () => $this->storageManager->store($file, $storagePath, $disk, $options);

        if (!config('media-vault.quota.enabled', false) || !Auth::check()) {
            return $store();
        }

        return $this->quotaManager->runExclusive((int) Auth::id(), (int) $file->getSize(), $store);
    }

    /**
     * Verifies that the required driver package is installed for cloud disks.
     *
     * Throws a RuntimeException with an actionable install command when the
     * adapter class is absent, rather than letting PHP throw a cryptic error.
     *
     * @param string $disk
     * @throws RuntimeException
     */
    protected function assertCloudDependenciesInstalled(string $disk): void
    {
        $requirements = [
            's3'  => [
                'class'   => 'League\Flysystem\AwsS3V3\AwsS3V3Adapter',
                'package' => 'league/flysystem-aws-s3-v3',
            ],
            'gcs' => [
                'class'   => 'Spatie\LaravelGoogleCloudStorage\GoogleCloudStorageAdapter',
                'package' => 'spatie/laravel-google-cloud-storage',
            ],
        ];

        if (!isset($requirements[$disk])) {
            return;
        }

        if (!class_exists($requirements[$disk]['class'])) {
            $pkg = $requirements[$disk]['package'];
            throw new RuntimeException(
                "Storage disk [{$disk}] requires the [{$pkg}] package. "
                . "Install it with: composer require {$pkg}"
            );
        }
    }

    /**
     * Removes a temp file left by a URL download, ignoring errors.
     *
     * @param UploadedFile|null $file
     */
    private function cleanupTempFile(?UploadedFile $file): void
    {
        if ($file === null) {
            return;
        }

        $path = $file->getRealPath();

        if ($path !== false && is_file($path)) {
            \Illuminate\Support\Facades\File::delete($path);
        }
    }
}
