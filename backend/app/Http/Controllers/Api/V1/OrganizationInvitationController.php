<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Invitation;
use App\Models\Location;
use App\Models\OrganizationMembership;
use App\Services\OrganizationContext;
use App\Services\ProviderUserAccessService;
use App\Support\IdentityLock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * OrganizationInvitationController manages Organization-scoped invitations
 * under auth.any + organization.context + organization.db_context.
 *
 * Requires Organization Owner or Admin authority.
 */
class OrganizationInvitationController extends Controller
{
    public function __construct(
        protected OrganizationContext $organizationContext
    ) {
    }

    /**
     * List invitations belonging to the resolved Organization.
     */
    public function index(Request $request): JsonResponse
    {
        $this->organizationContext->resolveFromRequest($request);
        $org = $this->organizationContext->getOrganization();

        if (!$org) {
            return response()->json(['message' => 'No organization found.'], 404);
        }

        if (!$this->organizationContext->isAdmin()) {
            return response()->json(['message' => 'Insufficient organization authority.'], 403);
        }

        $providerIds = $org->providers()->pluck('id');

        $invitations = Invitation::query()
            ->where(function ($q) use ($org, $providerIds) {
                $q->where('organization_id', $org->id);
                if ($providerIds->isNotEmpty()) {
                    $q->orWhereIn('provider_id', $providerIds);
                }
            })
            ->with(['provider:id,display_name,slug', 'location:id,name'])
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json([
            'organization_id' => $org->id,
            'invitations'     => $invitations,
        ]);
    }

    /**
     * Issue a new Organization-scoped invitation (optionally with Provider & Location access).
     */
    public function store(Request $request): JsonResponse
    {
        $this->organizationContext->resolveFromRequest($request);
        $org = $this->organizationContext->getOrganization();

        if (!$org) {
            return response()->json(['message' => 'No organization found.'], 404);
        }

        if (!$this->organizationContext->isAdmin()) {
            return response()->json(['message' => 'Insufficient organization authority.'], 403);
        }

        $validated = $request->validate([
            'email'             => 'required|email',
            'organization_role' => ['required', Rule::in([
                OrganizationMembership::ROLE_ADMIN,
                OrganizationMembership::ROLE_MEMBER,
            ])],
            'provider_id'       => 'nullable|uuid',
            'provider_role'     => ['nullable', 'required_with:provider_id', Rule::in(ProviderUserAccessService::ASSIGNABLE_ROLES)],
            'authority_scope'   => ['nullable', 'required_with:provider_id', Rule::in(ProviderUserAccessService::AUTHORITY_SCOPES)],
            'location_ids'      => 'nullable|array',
            'location_ids.*'    => 'uuid',
        ]);

        $email = IdentityLock::normalize($validated['email']);

        // Prevent duplicate pending invitations for the same normalized email and Organization.
        $duplicatePending = Invitation::query()
            ->where('organization_id', $org->id)
            ->whereRaw('lower(email) = ?', [$email])
            ->pending()
            ->exists();

        if ($duplicatePending) {
            return response()->json([
                'message' => 'A pending invitation already exists for this email in this organization.',
            ], 422);
        }

        $providerId = $validated['provider_id'] ?? null;
        $providerRole = $validated['provider_role'] ?? null;
        $authorityScope = $validated['authority_scope'] ?? null;
        $locationIds = array_values(array_unique(array_map('strval', $validated['location_ids'] ?? [])));

        if ($providerId !== null) {
            $provider = $org->providers()->whereKey($providerId)->first();
            if (!$provider) {
                return response()->json(['message' => 'Provider not found in organization.'], 422);
            }

            if ($authorityScope === 'provider_wide' && count($locationIds) > 0) {
                return response()->json([
                    'message' => 'Provider-wide invitations cannot specify location assignments.',
                ], 422);
            }

            if ($authorityScope === 'location_scoped') {
                if (count($locationIds) < 1) {
                    return response()->json([
                        'message' => 'A location-scoped invitation must include at least one valid location.',
                    ], 422);
                }

                $validCount = Location::query()
                    ->where('provider_id', $provider->id)
                    ->whereIn('id', $locationIds)
                    ->count();

                if ($validCount !== count($locationIds)) {
                    return response()->json([
                        'message' => 'One or more locations do not belong to the selected provider.',
                    ], 422);
                }
            }
        } else {
            if (!empty($locationIds)) {
                return response()->json([
                    'message' => 'Locations cannot be specified without a provider.',
                ], 422);
            }
            $providerRole = null;
            $authorityScope = null;
        }

        $actor = Auth::guard('sanctum')->user()
            ?? Auth::guard('specialist')->user()
            ?? Auth::user();
        $createdByUserId = $actor instanceof \App\Models\User ? $actor->id : null;

        $issueData = Invitation::issue([
            'organization_id'   => $org->id,
            'provider_id'       => $providerId,
            'location_id'       => count($locationIds) === 1 ? $locationIds[0] : null,
            'location_ids'      => $providerId !== null && $authorityScope === 'location_scoped' ? $locationIds : null,
            'email'             => $email,
            'role'              => $providerRole ?? $validated['organization_role'],
            'organization_role' => $validated['organization_role'],
            'authority_scope'   => $authorityScope,
            'status'            => Invitation::STATUS_PENDING,
            'created_by'        => $createdByUserId,
        ], now()->addDays(7));

        $invitation = $issueData['invitation']->load(['provider:id,display_name,slug', 'location:id,name']);
        $rawToken = $issueData['rawToken'];

        return response()->json([
            'message'    => 'Invitation created successfully.',
            'invitation' => $invitation,
            'join_url'   => $invitation->publicJoinUrl($rawToken),
            'raw_token'  => $rawToken,
        ], 201);
    }

    /**
     * Resend a pending Organization invitation by rotating its token and extending expiry.
     */
    public function resend(Request $request, string $invitation): JsonResponse
    {
        $this->organizationContext->resolveFromRequest($request);
        $org = $this->organizationContext->getOrganization();

        if (!$org) {
            return response()->json(['message' => 'No organization found.'], 404);
        }

        if (!$this->organizationContext->isAdmin()) {
            return response()->json(['message' => 'Insufficient organization authority.'], 403);
        }

        if (!Str::isUuid($invitation)) {
            return response()->json(['message' => 'Invalid invitation identifier.'], 422);
        }

        $inv = $this->findOrganizationInvitation($org->id, $invitation);
        if (!$inv) {
            return response()->json(['message' => 'Invitation not found in organization.'], 404);
        }

        if ($inv->status !== Invitation::STATUS_PENDING) {
            return response()->json(['message' => 'Only pending invitations can be resent.'], 422);
        }

        $rawToken = Str::random(64);
        $inv->update([
            'token'      => hash('sha256', $rawToken),
            'expires_at' => now()->addDays(7),
        ]);

        return response()->json([
            'message'    => 'Invitation token regenerated successfully.',
            'invitation' => $inv->fresh(['provider:id,display_name,slug', 'location:id,name']),
            'join_url'   => $inv->publicJoinUrl($rawToken),
            'raw_token'  => $rawToken,
        ]);
    }

    /**
     * Revoke (soft-cancel) an invitation so it can never be accepted.
     */
    public function destroy(Request $request, string $invitation): JsonResponse
    {
        $this->organizationContext->resolveFromRequest($request);
        $org = $this->organizationContext->getOrganization();

        if (!$org) {
            return response()->json(['message' => 'No organization found.'], 404);
        }

        if (!$this->organizationContext->isAdmin()) {
            return response()->json(['message' => 'Insufficient organization authority.'], 403);
        }

        if (!Str::isUuid($invitation)) {
            return response()->json(['message' => 'Invalid invitation identifier.'], 422);
        }

        $inv = $this->findOrganizationInvitation($org->id, $invitation);
        if (!$inv) {
            return response()->json(['message' => 'Invitation not found in organization.'], 404);
        }

        if ($inv->status === Invitation::STATUS_ACCEPTED) {
            return response()->json(['message' => 'Cannot revoke an already accepted invitation.'], 422);
        }

        if ($inv->status === Invitation::STATUS_REVOKED) {
            return response()->json(['message' => 'Invitation is already revoked.'], 422);
        }

        $inv->update(['status' => Invitation::STATUS_REVOKED]);

        return response()->json([
            'message'    => 'Invitation revoked successfully.',
            'invitation' => $inv->fresh(['provider:id,display_name,slug', 'location:id,name']),
        ]);
    }

    private function findOrganizationInvitation(string $orgId, string $invitationId): ?Invitation
    {
        return Invitation::query()
            ->whereKey($invitationId)
            ->where(function ($q) use ($orgId) {
                $q->where('organization_id', $orgId)
                    ->orWhereHas('provider', fn ($pq) => $pq->where('organization_id', $orgId));
            })
            ->first();
    }
}
