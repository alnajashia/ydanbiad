<?php

namespace App\Http\Middleware;

use App\Features\Permissions\Application\Services\PermissionService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsurePermission
{
    public function __construct(private PermissionService $permissions) {}

    /**
     * Usage: ->middleware('permission:shipments.view').
     * Effective grant = per-user override ?? job override ?? role
     * default (admin default = everything). An explicit deny blocks
     * everyone, admins included — no bypass.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next, string $code): Response
    {
        if (! $this->permissions->has($request->user(), $code)) {
            abort(403, __('errors.unauthorized'));
        }

        return $next($request);
    }
}
