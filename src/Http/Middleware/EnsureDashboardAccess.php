<?php

declare(strict_types=1);

namespace MohamedSamy902\LaravelMediaVault\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/**
 * Optional dashboard gate. When ui.gate is set, the authenticated user must pass it.
 */
final class EnsureDashboardAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        $gate = config('media-vault.ui.gate');

        if (is_string($gate) && $gate !== '') {
            if (!Auth::check() || !Gate::allows($gate)) {
                abort(403, 'This account is not allowed to manage media.');
            }
        }

        return $next($request);
    }
}
