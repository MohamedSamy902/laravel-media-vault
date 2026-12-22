<?php

declare(strict_types=1);

namespace MohamedSamy902\LaravelMediaVault\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * @method static \MohamedSamy902\LaravelMediaVault\ValueObjects\UploadResult|array<string, mixed>|array<int, \MohamedSamy902\LaravelMediaVault\ValueObjects\UploadResult|array<string, mixed>> upload(mixed $source, array<string, mixed> $options = [])
 * @method static \MohamedSamy902\LaravelMediaVault\ValueObjects\UploadResult|array<int|string, mixed> uploadFromUrl(string|array<int, string> $url, array<string, mixed> $options = [])
 * @method static array<string, mixed>|array<int, array<string, mixed>> trash(int|string|array<int, int|string> $idOrPath)
 * @method static array<string, mixed>|array<int, array<string, mixed>> restore(int|string|array<int, int|string> $idOrPath)
 * @method static array<string, mixed>|array<int, array<string, mixed>> forceDelete(int|string|array<int, int|string> $idOrPath)
 * @method static array<string, mixed>|array<int, array<string, mixed>> delete(int|string|array<int, int|string> $idOrPath)
 * @method static array<string, mixed>|array<int, array<string, mixed>> markAsUsed(int|string|array<int, int|string> $idOrPath, ?object $owner = null)
 * @method static array<string, mixed>|array<int, array<string, mixed>> markAsUnused(int|string|array<int, int|string> $idOrPath, bool $clearOwnership = true)
 * @method static string|null temporaryUrl(string $path, \DateTimeInterface|\DateInterval|int $expiration = 60, ?string $disk = null)
 *
 * @see \MohamedSamy902\LaravelMediaVault\Services\MediaVaultService
 */
class MediaVault extends Facade
{
    #[\Override]
    protected static function getFacadeAccessor(): string
    {
        return \MohamedSamy902\LaravelMediaVault\Services\MediaVaultService::class;
    }
}