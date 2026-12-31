<?php

namespace App\Http\Middleware;

use App\Services\MediaAuthorizationService;
use Closure;
use Illuminate\Http\Request;

class MediaScope
{
    public function handle(Request $request, Closure $next, ?string $mode = null)
    {
        if ($mode==='organization') {
            // Global professional and customer identities need no workplace selection.
            if (!$request->user() instanceof \App\Models\User) {
                return $next($request);
            }
            return app(ResolveOrganizationContext::class)->handle($request,
                fn($r)=>app(SetOrganizationDatabaseContext::class)->handle($r,$next));
        }
        $access = app(MediaAuthorizationService::class);
        if ($mode==='personal') {
            abort_unless($request->user() instanceof \App\Models\User, 403);
            return $access->within($access->personalScope($request->user()), fn() => $next($request));
        }
        return $access->within($access->scope($request->user()), fn() => $next($request));
    }
}
