<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\PlatformAuthorizationService;
use App\Services\PlatformSystemOperationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * PlatformSystemOperationController — the System & Seeders workspace API.
 *
 * Only keys present in `config('platform.system_operations')` resolve. No
 * endpoint accepts a seeder class name, an Artisan command, PHP or SQL, and
 * no endpoint performs a database reset or an unrestricted migration.
 */
class PlatformSystemOperationController extends Controller
{
    public function __construct(
        private PlatformSystemOperationService $operations,
        private PlatformAuthorizationService $auth
    ) {}

    public function index(Request $request): JsonResponse
    {
        if (!$this->auth->canViewSystemOperations($request->user())) {
            return response()->json(['message' => 'Forbidden: Insufficient platform permissions.'], 403);
        }

        return response()->json($this->operations->registry($request->user()));
    }

    public function history(Request $request): JsonResponse
    {
        if (!$this->auth->canViewSystemOperations($request->user())) {
            return response()->json(['message' => 'Forbidden: Insufficient platform permissions.'], 403);
        }

        $filters = $request->only(['operation', 'status', 'search', 'per_page', 'page']);

        return response()->json($this->operations->history($filters));
    }

    public function execute(Request $request, string $key): JsonResponse
    {
        if (!$this->auth->canExecuteSystemOperations($request->user())) {
            return response()->json(['message' => 'Forbidden: Insufficient platform permissions to execute system operations.'], 403);
        }

        $validated = $request->validate([
            'confirmation' => 'required|string',
            'reason'       => 'required|string|min:3|max:500',
        ]);

        return response()->json($this->operations->execute($key, $validated, $request->user()));
    }
}
