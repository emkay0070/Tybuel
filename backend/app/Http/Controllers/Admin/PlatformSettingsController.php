<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\PlatformAuthorizationService;
use App\Services\PlatformSettingsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * PlatformSettingsController — supported platform-level configuration only.
 *
 * Read access returns the allowlisted editable settings, the read-only
 * environment, live operational status and the NAMES of configuration that
 * requires server access. Mutation is restricted to the exhaustive
 * `platform.settings.editable` allowlist; there is no generic environment
 * editor and no secret is ever read or returned.
 */
class PlatformSettingsController extends Controller
{
    public function __construct(
        private PlatformSettingsService $settings,
        private PlatformAuthorizationService $auth
    ) {}

    public function index(Request $request): JsonResponse
    {
        if (!$this->auth->canViewPlatformSettings($request->user())) {
            return response()->json(['message' => 'Forbidden: Insufficient platform permissions to view platform settings.'], 403);
        }

        return response()->json(['data' => $this->settings->show()]);
    }

    public function update(Request $request, string $key): JsonResponse
    {
        if (!$this->auth->canManagePlatformSettings($request->user())) {
            return response()->json(['message' => 'Forbidden: Insufficient platform permissions to change platform settings.'], 403);
        }

        $validated = $request->validate([
            'value'  => 'present',
            'reason' => 'required|string|min:3|max:500',
        ]);

        $validated['key'] = $key;

        return response()->json($this->settings->update($validated, $request->user()));
    }
}
