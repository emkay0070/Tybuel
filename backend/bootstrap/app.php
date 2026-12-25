<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Handle CORS headers for all requests (required for frontend on port 3000)
        $middleware->prepend(\Illuminate\Http\Middleware\HandleCors::class);

        // ── RLS context BEFORE route-model binding ─────────────────────────────
        // SubstituteBindings lives in the `api` group, so implicit binding
        // (e.g. Staff $staff) ran BEFORE organization context existed:
        // with app.current_organization_id unset, RLS hid every row and every
        // bound detail route 404'd with "No query results for model".
        // Register both in the middleware PRIORITY list (inserted immediately
        // before SubstituteBindings) so binding resolution happens after the
        // tenant context is established. Priority sorting only reorders
        // middleware already present in a route's stack, so authentication,
        // provider/location authorization and route order are untouched, and
        // neither middleware is registered globally or run twice.
        $middleware->prependToPriorityList(
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
            \App\Http\Middleware\ResolveOrganizationContext::class,
        );
        $middleware->prependToPriorityList(
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
            \App\Http\Middleware\SetOrganizationDatabaseContext::class,
        );

        $middleware->alias([
            'auth.any' => \App\Http\Middleware\AuthenticateAnyActor::class,
            'organization.context' => \App\Http\Middleware\ResolveOrganizationContext::class,
            // Sets PostgreSQL session variable app.current_organization_id (transaction-scoped).
            // Must be listed AFTER organization.context in route middleware chains.
            'organization.db_context' => \App\Http\Middleware\SetOrganizationDatabaseContext::class,
            // Sets PostgreSQL session variable app.current_specialist_id (transaction-scoped).
            // Must be listed AFTER auth.specialist in route middleware chains.
            'specialist.db_context' => \App\Http\Middleware\SetSpecialistDbContext::class,
            'provider.context' => \App\Http\Middleware\ResolveProviderContext::class,
            'location.context' => \App\Http\Middleware\ResolveLocationContext::class,
            'portal.context' => \App\Http\Middleware\ResolvePortalContext::class,
            // Sets PostgreSQL session variable app.current_customer_id (transaction-scoped)
            // so the bookings RLS policy recognises rows the customer owns.
            // Must be listed AFTER auth:portal in route middleware chains.
            'portal.db_context' => \App\Http\Middleware\SetPortalCustomerDbContext::class,
            'track.views' => \App\Http\Middleware\TrackViewCount::class,
            'specialist.capability' => \App\Http\Middleware\SpecialistCapabilityMiddleware::class,
            // CE-2: Organization-level (business) capability enforcement.
            'org.capability' => \App\Http\Middleware\OrganizationCapabilityMiddleware::class,
            'platform.role' => \App\Http\Middleware\EnsurePlatformRole::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );
    })->create();
