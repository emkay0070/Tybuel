<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\PlatformAuthorizationService;
use App\Services\PlatformEcosystemService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * PlatformEcosystemController — read + safe lifecycle administration for the
 * PO-3 ecosystem directories (Organizations, Independent Specialists,
 * Customers) and the ecosystem overview statistics.
 *
 * Security boundaries honoured here:
 *  - Every endpoint is additionally guarded by `platform.role:*` middleware.
 *  - Read capabilities and mutation capabilities are checked independently:
 *    `ecosystem_view` never implies `ecosystem_manage`.
 *  - Mutations are limited to non-destructive lifecycle flags. Ownership,
 *    membership, provider assignments and customer records are never mutated
 *    from this controller, and nothing is ever deleted.
 */
class PlatformEcosystemController extends Controller
{
    public function __construct(
        private PlatformEcosystemService $ecosystem,
        private PlatformAuthorizationService $auth
    ) {}

    // =========================================================================
    // Overview
    // =========================================================================

    public function overview(Request $request): JsonResponse
    {
        if (!$this->auth->canViewEcosystem($request->user())) {
            return response()->json(['message' => 'Forbidden: Insufficient platform permissions to view the ecosystem.'], 403);
        }

        return response()->json(['data' => $this->ecosystem->getOverviewStats()]);
    }

    // =========================================================================
    // Organizations
    // =========================================================================

    public function organizations(Request $request): JsonResponse
    {
        if (!$this->auth->canViewEcosystem($request->user())) {
            return response()->json(['message' => 'Forbidden: Insufficient platform permissions to view organizations.'], 403);
        }

        $filters = $request->only(['search', 'status', 'type', 'per_page', 'page']);

        return response()->json($this->ecosystem->listOrganizations($filters));
    }

    public function organization(Request $request, string $id): JsonResponse
    {
        if (!$this->auth->canViewEcosystem($request->user())) {
            return response()->json(['message' => 'Forbidden: Insufficient platform permissions to view organizations.'], 403);
        }

        $organization = $this->ecosystem->getOrganizationDetail($id);
        if (!$organization) {
            return response()->json(['message' => 'Organization not found.'], 404);
        }

        return response()->json(['data' => $organization]);
    }

    /**
     * Non-destructive Organization lifecycle status change only.
     * Ownership and structure are deliberately out of scope.
     */
    public function updateOrganizationStatus(Request $request, string $id): JsonResponse
    {
        if (!$this->auth->canManageEcosystem($request->user())) {
            return response()->json(['message' => 'Forbidden: Insufficient platform permissions to manage organizations.'], 403);
        }

        $validated = $request->validate([
            'status' => 'required|string|max:32',
            'reason' => 'required|string|max:1000',
        ]);

        $result = $this->ecosystem->updateOrganizationStatus(
            $id,
            $validated['status'],
            $validated['reason'],
            $request->user()
        );

        if (!($result['found'] ?? false)) {
            return response()->json(['message' => 'Organization not found.'], 404);
        }

        return response()->json([
            'message' => 'Organization status updated.',
            'data'    => $result,
        ]);
    }

    // =========================================================================
    // Independent Specialists
    // =========================================================================

    public function specialists(Request $request): JsonResponse
    {
        if (!$this->auth->canViewEcosystem($request->user())) {
            return response()->json(['message' => 'Forbidden: Insufficient platform permissions to view specialists.'], 403);
        }

        $filters = $request->only([
            'search', 'verification_status', 'account_status',
            'independent_only', 'per_page', 'page',
        ]);

        return response()->json($this->ecosystem->listSpecialists($filters));
    }

    public function specialist(Request $request, string $id): JsonResponse
    {
        if (!$this->auth->canViewEcosystem($request->user())) {
            return response()->json(['message' => 'Forbidden: Insufficient platform permissions to view specialists.'], 403);
        }

        $specialist = $this->ecosystem->getSpecialistDetail($id);
        if (!$specialist) {
            return response()->json(['message' => 'Specialist not found.'], 404);
        }

        return response()->json(['data' => $specialist]);
    }

    public function updateSpecialistVerification(Request $request, string $id): JsonResponse
    {
        if (!$this->auth->canManageEcosystem($request->user())) {
            return response()->json(['message' => 'Forbidden: Insufficient platform permissions to manage specialists.'], 403);
        }

        $validated = $request->validate([
            'status' => 'required|string|max:32',
            'reason' => 'required|string|max:1000',
        ]);

        $result = $this->ecosystem->updateSpecialistVerification(
            $id,
            $validated['status'],
            $validated['reason'],
            $request->user()
        );

        if (!($result['found'] ?? false)) {
            return response()->json(['message' => 'Specialist not found.'], 404);
        }

        return response()->json([
            'message' => 'Specialist verification updated.',
            'data'    => $result,
        ]);
    }

    public function updateSpecialistAccountStatus(Request $request, string $id): JsonResponse
    {
        if (!$this->auth->canManageEcosystem($request->user())) {
            return response()->json(['message' => 'Forbidden: Insufficient platform permissions to manage specialists.'], 403);
        }

        $validated = $request->validate([
            'is_active' => 'required|boolean',
            'reason'    => 'required|string|max:1000',
        ]);

        $result = $this->ecosystem->updateSpecialistAccountStatus(
            $id,
            (bool) $validated['is_active'],
            $validated['reason'],
            $request->user()
        );

        if (!($result['found'] ?? false)) {
            return response()->json(['message' => 'No login account is linked to this Specialist.'], 404);
        }

        return response()->json([
            'message' => 'Specialist account status updated.',
            'data'    => $result,
        ]);
    }

    // =========================================================================
    // Customers (privacy-conscious directory)
    // =========================================================================

    public function customers(Request $request): JsonResponse
    {
        if (!$this->auth->canViewEcosystem($request->user())) {
            return response()->json(['message' => 'Forbidden: Insufficient platform permissions to view customers.'], 403);
        }

        $filters = $request->only(['search', 'account_status', 'identity', 'per_page', 'page']);

        return response()->json($this->ecosystem->listCustomers($filters));
    }

    public function customer(Request $request, string $id): JsonResponse
    {
        if (!$this->auth->canViewEcosystem($request->user())) {
            return response()->json(['message' => 'Forbidden: Insufficient platform permissions to view customers.'], 403);
        }

        $customer = $this->ecosystem->getCustomerDetail($id);
        if (!$customer) {
            return response()->json(['message' => 'Customer not found.'], 404);
        }

        return response()->json(['data' => $customer]);
    }
}
