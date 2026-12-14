<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\PlatformAdministrationService;
use App\Services\PlatformAuthorizationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * PlatformAdministratorController — the Administrators & Permissions workspace
 * API.
 *
 * Every method re-checks the required capability inline in addition to the
 * `platform.role` route middleware. All mutations require a `reason` and are
 * written to the immutable administrative audit log. The founding Platform
 * Owner is rejected as a subject by the service layer, so no route here can
 * create, reassign, suspend or remove Owner authority.
 */
class PlatformAdministratorController extends Controller
{
    public function __construct(
        private PlatformAdministrationService $administration,
        private PlatformAuthorizationService $auth
    ) {}

    public function catalogue(Request $request): JsonResponse
    {
        if (!$this->auth->canViewAdministrators($request->user())) {
            return response()->json(['message' => 'Forbidden: Insufficient platform permissions.'], 403);
        }

        return response()->json(['data' => $this->administration->permissionCatalogue()]);
    }

    public function overview(Request $request): JsonResponse
    {
        if (!$this->auth->canViewPlatformOverview($request->user())) {
            return response()->json(['message' => 'Forbidden: Insufficient platform permissions.'], 403);
        }

        return response()->json(['data' => $this->administration->overview()]);
    }

    public function index(Request $request): JsonResponse
    {
        if (!$this->auth->canViewAdministrators($request->user())) {
            return response()->json(['message' => 'Forbidden: Insufficient platform permissions.'], 403);
        }

        $filters = $request->only(['search', 'role', 'status', 'per_page', 'page']);

        return response()->json($this->administration->listAdministrators($filters));
    }

    public function show(Request $request, string $userId): JsonResponse
    {
        if (!$this->auth->canViewAdministrators($request->user())) {
            return response()->json(['message' => 'Forbidden: Insufficient platform permissions.'], 403);
        }

        return response()->json(['data' => $this->administration->getAdministratorDetail($userId)]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email'                => 'required|email',
            'role'                 => 'required|string',
            'reason'               => 'required|string|min:3|max:500',
            'granted_permissions'  => 'sometimes|array',
            'granted_permissions.*' => 'string',
            'revoked_permissions'  => 'sometimes|array',
            'revoked_permissions.*' => 'string',
        ]);

        return response()->json($this->administration->invite($validated, $request->user()), 201);
    }

    public function updateRole(Request $request, string $userId): JsonResponse
    {
        $validated = $request->validate([
            'role'   => 'required|string',
            'reason' => 'required|string|min:3|max:500',
        ]);

        return response()->json($this->administration->updateRole($userId, $validated, $request->user()));
    }

    public function updatePermissions(Request $request, string $userId): JsonResponse
    {
        $validated = $request->validate([
            'granted_permissions'   => 'sometimes|array',
            'granted_permissions.*' => 'string',
            'revoked_permissions'   => 'sometimes|array',
            'revoked_permissions.*' => 'string',
            'reason'                => 'required|string|min:3|max:500',
        ]);

        return response()->json($this->administration->setPermissions($userId, $validated, $request->user()));
    }

    public function suspend(Request $request, string $userId): JsonResponse
    {
        $validated = $request->validate([
            'reason' => 'required|string|min:3|max:500',
        ]);

        return response()->json($this->administration->suspend($userId, $validated, $request->user()));
    }

    public function reinstate(Request $request, string $userId): JsonResponse
    {
        $validated = $request->validate([
            'reason' => 'required|string|min:3|max:500',
        ]);

        return response()->json($this->administration->reinstate($userId, $validated, $request->user()));
    }

    public function revoke(Request $request, string $userId): JsonResponse
    {
        $validated = $request->validate([
            'reason' => 'required|string|min:3|max:500',
        ]);

        return response()->json($this->administration->revoke($userId, $validated, $request->user()));
    }
}
