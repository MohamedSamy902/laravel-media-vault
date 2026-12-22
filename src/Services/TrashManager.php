<?php

declare(strict_types=1);

namespace MohamedSamy902\LaravelMediaVault\Services;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use MohamedSamy902\LaravelMediaVault\Support\TrashPath;

/**
 * Moves files and thumbnails between active storage and .trash/.
 *
 * When the source disk is a publicly served local disk, trashed bytes are
 * stored on the private trash disk so the previous public URL cannot fetch them.
 */
final class TrashManager
{
    /**
     * Moves a logical file path (and known thumbnails) into .trash/.
     *
     * @param array<string, string>|null $thumbnailPaths Map of size => path (logical/active paths)
     */
    public function moveToTrash(string $disk, string $logicalPath, ?array $thumbnailPaths = null): bool
    {
        $trashDisk = TrashPath::trashDisk($disk);
        $moved = $this->moveBetween($disk, $logicalPath, $trashDisk, TrashPath::toTrash($logicalPath));

        foreach ($this->resolveThumbnailPaths($logicalPath, $thumbnailPaths) as $thumbPath) {
            if (TrashPath::isTrashed($thumbPath)) {
                continue;
            }
            $this->moveBetween($disk, $thumbPath, $trashDisk, TrashPath::toTrash($thumbPath));
        }

        return $moved;
    }

    /**
     * Moves a logical file path (and thumbnails) out of .trash/ back to the active path.
     *
     * @param array<string, string>|null $thumbnailPaths Map of size => path (logical/active paths)
     */
    public function restoreFromTrash(string $disk, string $logicalPath, ?array $thumbnailPaths = null): bool
    {
        $logicalPath = TrashPath::normalize($logicalPath);
        $restored = $this->restoreOne($disk, $logicalPath);

        foreach ($this->resolveThumbnailPaths($logicalPath, $thumbnailPaths) as $thumbPath) {
            $this->restoreOne($disk, $thumbPath);
        }

        return $restored;
    }

    /**
     * Permanently deletes a file from active path and/or trash, including thumbnails.
     *
     * @param array<string, string>|null $thumbnailPaths
     */
    public function purge(string $disk, string $logicalPath, ?array $thumbnailPaths = null): void
    {
        $candidates = array_unique([
            TrashPath::normalize($logicalPath),
            TrashPath::toTrash($logicalPath),
            TrashPath::fromTrash($logicalPath),
        ]);

        $trashDisk = TrashPath::trashDisk($disk);

        foreach ($candidates as $path) {
            $this->deleteIfExists($disk, $path);
            if ($trashDisk !== $disk) {
                $this->deleteIfExists($trashDisk, $path);
            }
        }

        foreach ($this->resolveThumbnailPaths($logicalPath, $thumbnailPaths) as $thumbPath) {
            $this->deleteIfExists($disk, $thumbPath);
            $this->deleteIfExists($disk, TrashPath::toTrash($thumbPath));
            if ($trashDisk !== $disk) {
                $this->deleteIfExists($trashDisk, $thumbPath);
                $this->deleteIfExists($trashDisk, TrashPath::toTrash($thumbPath));
            }
        }
    }

    public function existsAnywhere(string $disk, string $logicalPath): bool
    {
        $logical = TrashPath::normalize($logicalPath);
        $trash = TrashPath::toTrash($logical);
        $trashDisk = TrashPath::trashDisk($disk);

        return Storage::disk($disk)->exists($logical)
            || Storage::disk($disk)->exists($trash)
            || Storage::disk($disk)->exists(TrashPath::fromTrash($logical))
            || ($trashDisk !== $disk && Storage::disk($trashDisk)->exists($trash));
    }

    public function physicalExists(string $disk, string $logicalPath, bool $trashed): bool
    {
        $physical = TrashPath::physical($logicalPath, $trashed);

        if (!$trashed) {
            return Storage::disk($disk)->exists($physical);
        }

        $trashDisk = TrashPath::trashDisk($disk);

        return Storage::disk($trashDisk)->exists($physical)
            || Storage::disk($disk)->exists($physical);
    }

    /**
     * @param array<string, string>|null $thumbnailPaths
     * @return array<int, string>
     */
    private function resolveThumbnailPaths(string $logicalPath, ?array $thumbnailPaths): array
    {
        $paths = [];

        if (is_array($thumbnailPaths)) {
            foreach ($thumbnailPaths as $thumbPath) {
                if ($thumbPath !== '') {
                    $paths[] = TrashPath::normalize(
                        TrashPath::isTrashed($thumbPath) ? TrashPath::fromTrash($thumbPath) : $thumbPath
                    );
                }
            }
        }

        foreach (\MohamedSamy902\LaravelMediaVault\Support\ThumbnailPath::allFor($logicalPath) as $thumbPath) {
            $paths[] = TrashPath::normalize($thumbPath);
        }

        return array_values(array_unique($paths));
    }

    private function restoreOne(string $disk, string $logicalPath): bool
    {
        $logicalPath = TrashPath::normalize($logicalPath);
        $trashPath = TrashPath::toTrash($logicalPath);
        $trashDisk = TrashPath::trashDisk($disk);

        if (Storage::disk($trashDisk)->exists($trashPath)) {
            return $this->moveBetween($trashDisk, $trashPath, $disk, $logicalPath);
        }

        // Legacy copies that still live on the original disk.
        if (Storage::disk($disk)->exists($trashPath)) {
            return $this->moveBetween($disk, $trashPath, $disk, $logicalPath);
        }

        $legacyTrashPath = TrashPath::storageBase() . '/.trash/' . basename($logicalPath);
        if ($legacyTrashPath !== $trashPath && Storage::disk($disk)->exists($legacyTrashPath)) {
            return $this->moveBetween($disk, $legacyTrashPath, $disk, $logicalPath);
        }

        if ($trashDisk !== $disk && Storage::disk($trashDisk)->exists($legacyTrashPath)) {
            return $this->moveBetween($trashDisk, $legacyTrashPath, $disk, $logicalPath);
        }

        return false;
    }

    private function moveBetween(string $fromDisk, string $from, string $toDisk, string $to): bool
    {
        $from = TrashPath::normalize($from);
        $to = TrashPath::normalize($to);

        if ($fromDisk === $toDisk) {
            return $this->movePath($fromDisk, $from, $to);
        }

        $source = Storage::disk($fromDisk);
        $target = Storage::disk($toDisk);

        if (!$source->exists($from)) {
            return false;
        }

        $targetDir = dirname($to);
        if ($targetDir !== '.' && !$target->exists($targetDir)) {
            $target->makeDirectory($targetDir);
        }

        if ($target->exists($to)) {
            $target->delete($to);
        }

        try {
            $stream = $source->readStream($from);
            if (!is_resource($stream)) {
                return false;
            }

            $written = $target->writeStream($to, $stream);
            fclose($stream);

            if ($written === false) {
                return false;
            }

            return (bool) $source->delete($from);
        } catch (\Throwable $e) {
            Log::error("TrashManager failed to move [{$fromDisk}:{$from}] → [{$toDisk}:{$to}]: " . $e->getMessage());

            return false;
        }
    }

    private function movePath(string $disk, string $from, string $to): bool
    {
        $from = TrashPath::normalize($from);
        $to = TrashPath::normalize($to);

        if ($from === $to) {
            return true;
        }

        /** @var \Illuminate\Filesystem\FilesystemAdapter $storage */
        $storage = Storage::disk($disk);

        if (!$storage->exists($from)) {
            return false;
        }

        $targetDir = dirname($to);
        if ($targetDir !== '.' && !$storage->exists($targetDir)) {
            $storage->makeDirectory($targetDir);
        }

        if ($storage->exists($to)) {
            $storage->delete($to);
        }

        try {
            return (bool) $storage->move($from, $to);
        } catch (\Throwable $e) {
            Log::error("TrashManager failed to move [{$from}] → [{$to}]: " . $e->getMessage());

            return false;
        }
    }

    private function deleteIfExists(string $disk, string $path): void
    {
        $path = TrashPath::normalize($path);

        /** @var \Illuminate\Filesystem\FilesystemAdapter $storage */
        $storage = Storage::disk($disk);

        if ($storage->exists($path)) {
            $storage->delete($path);
        }
    }
}
