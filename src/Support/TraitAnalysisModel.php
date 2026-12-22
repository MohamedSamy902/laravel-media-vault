<?php

declare(strict_types=1);

namespace MohamedSamy902\LaravelMediaVault\Support;

use Illuminate\Database\Eloquent\Model;
use MohamedSamy902\LaravelMediaVault\Traits\HasMediaFields;
use MohamedSamy902\LaravelMediaVault\Traits\HasUploads;

/**
 * Lets static analysis inspect the public model traits.
 *
 * Application models use these traits; the package itself does not.
 *
 * @internal
 */
final class TraitAnalysisModel extends Model
{
    use HasMediaFields;
    use HasUploads;
}
