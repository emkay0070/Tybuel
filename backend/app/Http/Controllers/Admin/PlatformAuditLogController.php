<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\PlatformAuditService;
use App\Services\PlatformAuthorizationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * PlatformAuditLogController — centralised, read-only administrative audit
 * visibility across financial, ecosystem, administrator, settings and system
 * operation records.
 *
 * Source records are preserved in their own tables; this controller offers
 * no delete and no edit path.
 */
class PlatformAuditLogController extends Controller
{
    public function __construct(
        private PlatformAuditService $audit,
        private PlatformAuthorizationService $auth
    ) {}

    public function index(Request $request): JsonResponse
    {
        if (!$this->auth->canViewAuditLogs($request->user())) {
            return response()->json(['message' => 'Forbidden: Insufficient platform permissions to view audit logs.'], 403);
        }

        $filters = $request->only(['domain', 'action', 'search', 'from', 'to', 'per_page', 'page']);

        return response()->json($this->audit->list($filters));
    }

    public function show(Request $request, string $domain, string $id): JsonResponse
    {
        if (!$this->auth->canViewAuditLogs($request->user())) {
            return response()->json(['message' => 'Forbidden: Insufficient platform permissions to view audit logs.'], 403);
        }

        return response()->json($this->audit->detail($domain, $id));
    }
}
