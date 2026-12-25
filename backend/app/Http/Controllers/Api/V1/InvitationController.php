<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Invitation;
use App\Models\Customer;
use App\Models\Location;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\PortalAccount;
use App\Models\ProviderUser;
use App\Models\SpecialistAccount;
use App\Models\User;
use App\Models\Provider;
use App\Services\OrganizationService;
use App\Services\ProviderUserAccessService;
use App\Support\IdentityLock;
use App\Support\RlsContext;
use App\Support\TenantBootstrap;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class InvitationController extends Controller
{
    use AuthorizesRequests;

    /**
     * List invitations for the current provider (authenticated owner/manager)
     */
    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Invitation::class);

        $providerId = auth()->user()->currentProvider()?->id
            ?? $request->attributes->get('provider_id');
        if (!$providerId) {
            return response()->json(['message' => 'No active provider context'], 403);
        }

        $invitations = Invitation::where('provider_id', $providerId)
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json(['invitations' => $invitations]);
    }

    /**
     * Create a new invitation (authenticated owner/manager)
     */
    public function store(Request $request): JsonResponse
    {
        $this->authorize('create', Invitation::class);

        $providerId = auth()->user()->currentProvider()?->id;
        if (!$providerId) {
            $providerId = $request->attributes->get('provider_id');
        }
        if (!$providerId) {
            return response()->json(['message' => 'No active provider context'], 403);
        }

        $validated = $request->validate([
            'role' => 'required|in:customer,staff,specialist,manager,receptionist',
            'email' => 'nullable|email',
            'target_id' => 'nullable|uuid', // e.g. Customer ID or Staff ID
            'location_id' => 'nullable|uuid', // Location-scoped invitation
            // Position/profession (identity) stays separate from access
            // authority (`role`): only an explicit profession marks the invitee
            // as a service professional for acceptance.
            'profession_id' => 'nullable|uuid|exists:professions,id',
        ]);

        if (!empty($validated['location_id'])) {
            $locationValid = Location::where('provider_id', $providerId)
                ->whereKey($validated['location_id'])
                ->exists();
            if (!$locationValid) {
                return response()->json(['message' => 'Location does not belong to this provider'], 422);
            }
        }

        if ($validated['role'] === 'customer') {
            abort_unless($request->attributes->get('provider_id') === $providerId, 403);
            if (!empty($validated['target_id'])) {
                $target = Customer::findOrFail($validated['target_id']);
                $this->authorize('view', $target);
                if ($branch = $request->attributes->get('location_id')) {
                    abort_unless($target->bookings()->where('provider_id', $providerId)->where('location_id', $branch)->exists(), 403);
                }
                abort_if($target->portalAccount()->exists(), 409, 'This client is already connected.');
                $validated['email'] = $target->email;
            }
        }

        $issueData = Invitation::issue([
            'provider_id' => $providerId,
            'location_id' => $validated['location_id'] ?? null,
            'role' => $validated['role'],
            'profession_id' => $validated['profession_id'] ?? null,
            'email' => !empty($validated['email']) ? IdentityLock::normalize($validated['email']) : null,
            'target_id' => $validated['target_id'] ?? null,
            'status' => 'pending',
            'created_by' => auth()->id(),
        ], now()->addDays(7));

        $invitation = $issueData['invitation'];
        $rawToken = $issueData['rawToken'];
        
        $joinUrl = $invitation->publicJoinUrl($rawToken);

        return response()->json([
            'message' => 'Invitation created successfully',
            'invitation' => $invitation,
            'join_url' => $joinUrl,
            'raw_token' => $rawToken,
        ], 201);
    }

    /**
     * Validate an invitation token (public endpoint)
     */
    public function show(string $token): JsonResponse
    {
        $invitation = Invitation::findByToken($token);

        if (!$invitation) {
            return response()->json(['message' => 'Invitation not found'], 404);
        }

        if (!$invitation->isValid()) {
            return response()->json(['message' => 'Invitation is expired, revoked, or already accepted'], 400);
        }

        $orgId = $this->resolveTrustedOrganizationId($invitation);
        if (!$orgId) {
            return response()->json(['message' => 'Invalid invitation context'], 400);
        }

        return RlsContext::run($orgId, function () use ($invitation) {
            $invitation->load(['organization', 'provider', 'location', 'createdBy']);

            $response = [
                'organization_name'          => $invitation->organization?->name ?? $invitation->provider?->organization?->name,
                'organization_role'          => $invitation->organization_role,
                'provider_name'              => $invitation->provider?->display_name,
                'provider_id'                => $invitation->provider_id,
                'provider_slug'              => $invitation->provider?->slug,
                'role'                       => $invitation->role,
                'authority_scope'            => $invitation->authority_scope,
                'email'                      => $invitation->email,
                'is_organization_invitation' => $invitation->organization_id !== null,
            ];

            if ($invitation->location_id && $invitation->location) {
                $response['location'] = $invitation->location->name;
            }

            if (!empty($invitation->location_ids) && $invitation->provider_id) {
                $response['locations'] = Location::where('provider_id', $invitation->provider_id)
                    ->whereIn('id', $invitation->location_ids)
                    ->get(['id', 'name']);
            }

            if ($invitation->createdBy) {
                $response['invited_by'] = $invitation->createdBy->name;
            }

            if ($invitation->target_id) {
                if ($invitation->role === 'customer') {
                    $target = Customer::find($invitation->target_id);
                    if ($target) {
                        $response['target'] = [
                            'id' => $target->id,
                            'name' => $target->name,
                            'email' => $target->email,
                            'phone' => $target->phone,
                        ];
                    }
                } elseif (in_array($invitation->role, ['staff', 'specialist', 'manager', 'receptionist'])) {
                    $target = \App\Models\Staff::find($invitation->target_id);
                    if ($target) {
                        $response['target'] = [
                            'id' => $target->id,
                            'name' => $target->name,
                            'email' => $target->email,
                            // Display-only designation; the invitation's own
                            // `role` above is the access role being granted.
                            'job_title' => $target->job_title,
                        ];
                    }
                }
            }

            return response()->json($response);
        });
    }

    /**
     * Accept an invitation and register or link an existing account (public or authenticated)
     */
    public function accept(Request $request, string $token): JsonResponse
    {
        $invitation = Invitation::findByToken($token);

        if (!$invitation || !$invitation->isValid()) {
            return response()->json(['message' => 'Invalid, revoked, or expired invitation'], 400);
        }

        $authActor = Auth::guard('sanctum')->user()
            ?? Auth::guard('specialist')->user()
            ?? Auth::user();

        if ($authActor instanceof User || $authActor instanceof SpecialistAccount) {
            $validated = $request->validate([
                'name'     => 'sometimes|string',
                'email'    => 'sometimes|email',
                'password' => 'nullable|string',
            ]);

            $actorEmail = IdentityLock::normalize((string) $authActor->email);
            if ($invitation->email !== null && $actorEmail !== IdentityLock::normalize($invitation->email)) {
                return response()->json(['message' => 'This invitation was issued for a different email address.'], 403);
            }

            if (!empty($validated['email']) && IdentityLock::normalize($validated['email']) !== $actorEmail) {
                return response()->json(['message' => 'Submitted email does not match your signed-in account.'], 422);
            }

            $validated['email'] = $actorEmail;
            if (empty($validated['name'])) {
                $validated['name'] = $authActor instanceof User
                    ? $authActor->name
                    : ($authActor->specialist?->name ?? 'Member');
            }
        } else {
            $validated = $request->validate([
                'name'     => 'required|string',
                'email'    => 'required|email',
                'password' => 'required|string|min:8',
            ]);

            $submittedEmail = IdentityLock::normalize($validated['email']);
            if ($invitation->email !== null && $submittedEmail !== IdentityLock::normalize($invitation->email)) {
                return response()->json(['message' => 'The provided email does not match this invitation.'], 422);
            }

            $validated['email'] = $submittedEmail;
        }

        if ($invitation->organization_id !== null) {
            return $this->acceptOrganizationInvitation($invitation, $validated, $authActor);
        }

        if ($invitation->role === 'customer') {
            return $this->acceptCustomer($invitation, $validated);
        } elseif ($invitation->role === 'specialist') {
            return $this->acceptSpecialist($invitation, $validated, $authActor);
        } else {
            // staff, manager, receptionist all go to provider workspace
            return $this->acceptStaff($invitation, $validated, $invitation->role, $authActor);
        }
    }

    private function acceptCustomer(Invitation $invitation, array $validated): JsonResponse
    {
        $invitation->load(['provider', 'provider.primaryLocation', 'location']);

        // 1. Resolve Customer Record
        $customer = null;
        if ($invitation->target_id) {
            $customer = Customer::find($invitation->target_id);
        }

        // If no target_id was provided, try matching by email in that provider
        if (!$customer) {
            $customer = Customer::whereHas('providers', function($q) use ($invitation) {
                $q->where('providers.id', $invitation->provider_id);
            })->where('email', $validated['email'])->first();
        }

        // If still no customer, create a new one from the invitation.
        // Phone is not provided through the invitation flow — set to null (nullable since
        // migration 2026_07_31_191109). The customer can add their phone later via their
        // portal account. Never store a placeholder string like 'TBD'.
        if (!$customer) {
            $customer = Customer::create([
                'name'  => $validated['name'],
                'email' => $validated['email'],
                'phone' => null,
            ]);
        }

        // Always ensure the customer has a provider relationship for this invitation's provider.
        // This is critical for existing customers found by target_id — they may have been
        // added to the system (e.g. via a booking) but never formally linked to the provider pivot.
        $hasProviderRelationship = $customer->providers()->where('providers.id', $invitation->provider_id)->exists();
        if (!$hasProviderRelationship) {
            $customer->providers()->attach($invitation->provider_id, [
                'id'        => (string) Str::uuid(),
                'visits'    => 0,
                'joined_at' => now(),
            ]);
        }

        // 2. Create Portal Account
        if ($customer->hasPortalAccount()) {
            return response()->json(['message' => 'Customer already has a portal account'], 409);
        }

        $email = IdentityLock::normalize($validated['email']);

        // Cross-table normalized-email uniqueness: the shared transaction-scoped
        // identity lock is acquired in a dedicated statement BEFORE the
        // cross-table existence check, and the insert happens in the same
        // transaction — a concurrent creation for the same address on any of the
        // three identity tables cannot slip between the check and the insert.
        $portalAccount = DB::transaction(function () use ($customer, $email, $validated) {
            IdentityLock::acquire($email);

            if (IdentityLock::exists($email)) {
                return null;
            }

            return PortalAccount::create([
                'customer_id' => $customer->id,
                'email'       => $email,
                'password'    => Hash::make($validated['password']),
            ]);
        });

        if (!$portalAccount) {
            return response()->json(['message' => 'Email is already registered'], 409);
        }

        $invitation->update([
            'status'           => 'accepted',
            'accepted_at'      => now(),
            'accepted_user_id' => $portalAccount->id, // Store portal account ID as accepting user
        ]);

        return response()->json([
            'message'        => 'Customer account created successfully',
            'portal_account' => $portalAccount,
        ]);
    }

    /**
     * Accept a specialist invitation.
     *
     * Security model (Phase 2):
     *  - The provider and its owning organization are resolved from the
     *    invitation's trusted database relationships on the privileged
     *    bootstrap connection — NEVER from submitted identifiers.
     *  - Token validation and password-verification behaviour are preserved
     *    and both run BEFORE any write occurs.
     *  - Every protected write runs inside ONE transaction with the inviting
     *    organization's context set on that transaction's connection, so RLS
     *    authorizes each row. Any verification failure throws and rolls the
     *    whole acceptance back — no partial state can survive.
     */
    private function acceptSpecialist(Invitation $invitation, array $validated, mixed $authActor = null): JsonResponse
    {
        // 1. Trusted pre-context resolution: invitation → provider → organization.
        $context = $this->resolveTrustedProviderContext($invitation);
        if (!$context) {
            return response()->json(['message' => 'Invalid provider'], 400);
        }
        [$orgId, $providerId] = $context;

        // Use invitation location if specified, otherwise NULL for Provider-wide
        $locationId = $invitation->location_id;

        $email = IdentityLock::normalize($validated['email']);

        // 2. Credential check BEFORE any write — a wrong password must never
        //    create partial state (behaviour preserved from the original flow).
        $existingAccount = $authActor instanceof SpecialistAccount
            ? $authActor
            : \App\Models\SpecialistAccount::whereRaw('lower(email) = ?', [$email])->first();
        $specialist = null;

        if ($existingAccount) {
            if (!($authActor instanceof SpecialistAccount)
                && !Hash::check($validated['password'], $existingAccount->password)
            ) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'email' => ['The provided credentials are incorrect.'],
                ]);
            }

            // Trusted FK read: a global identity may live in ANOTHER
            // organization, so it is read pre-context on the privileged
            // bootstrap connection where RLS org visibility cannot hide it.
            $specialist = \App\Models\Specialist::on(TenantBootstrap::connectionName())
                ->find($existingAccount->specialist_id);

            if (!$specialist) {
                return response()->json(['message' => 'Specialist account exists but has no specialist profile'], 400);
            }

            $specialist->setConnection(null);
        }

        // 3. Brand-new global identity: register BEFORE the org transaction.
        //    The Specialist + SpecialistAccount are created by the approved
        //    SECURITY DEFINER procedure with its own atomic transaction. The
        //    privileged bootstrap read must happen pre-context: the bootstrap
        //    connection cannot see rows still uncommitted inside the outer
        //    transaction. If the outer transaction later fails, a retry of the
        //    same invitation safely resumes through the existing-account branch.
        $preAccount = null;
        if (!$specialist) {
            if (empty($validated['password'])) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'password' => ['A password is required to create a specialist profile.'],
                ]);
            }

            $registration = app(\App\Services\SpecialistRegistrationService::class)->register(
                $validated['name'],
                $email,
                $validated['password']
            );

            $specialist = \App\Models\Specialist::on(TenantBootstrap::connectionName())
                ->find($registration['specialist_id']);

            if (!$specialist) {
                throw new \RuntimeException('Specialist identity could not be created; acceptance aborted.');
            }

            $specialist->setConnection(null);

            $preAccount = \App\Models\SpecialistAccount::on(TenantBootstrap::connectionName())
                ->find($registration['account_id']);

            if (!$preAccount) {
                throw new \RuntimeException('Specialist account could not be created; acceptance aborted.');
            }

            $preAccount->setConnection(null);
        }

        // 4. All protected writes in one transaction under the inviting org context.
        return DB::transaction(function () use (
            $invitation, $validated, $orgId, $providerId, $locationId, $existingAccount, $preAccount, $specialist, $email, $authActor
        ) {
            $this->establishOrganizationContext($orgId);

            $account = $existingAccount ?? $preAccount;

            if (!$account) {
                throw new \RuntimeException('Specialist account could not be created; acceptance aborted.');
            }

            // Assignment to the inviting provider (location-scoped when invited so).
            $assignmentData = [
                'specialist_id' => $specialist->id,
                'provider_id' => $providerId,
            ];

            if ($locationId) {
                $assignmentData['location_id'] = $locationId;
            }

            $assignment = \App\Models\SpecialistAssignment::firstOrCreate(
                $assignmentData,
                [
                    'is_primary' => false,
                    'status' => 'ACTIVE',
                    'role' => 'SPECIALIST',
                    'employment_type' => 'EMPLOYEE',
                    'starts_at' => now(),
                ]
            );

            // --- Verification: affected rows + resulting state (F18) ---
            // Assignment must exist under the inviting org and point at exactly
            // this specialist/provider (and location, when invitation-scoped).
            $verifiedAssignment = \App\Models\SpecialistAssignment::where('specialist_id', $specialist->id)
                ->where('provider_id', $providerId)
                ->when($locationId, fn ($q) => $q->where('location_id', $locationId))
                ->first();

            if (!$verifiedAssignment
                || (string) $verifiedAssignment->id !== (string) $assignment->id
                || (string) $verifiedAssignment->specialist_id !== (string) $specialist->id
                || (string) $verifiedAssignment->provider_id !== (string) $providerId
                || $verifiedAssignment->status !== 'ACTIVE'
            ) {
                throw new \RuntimeException('Specialist assignment could not be verified; acceptance aborted.');
            }

            // Specialist row must be visible under the inviting org context
            // (assignment-derived tenant visibility) with the accepted email.
            $verifiedSpecialist = \App\Models\Specialist::where('id', $specialist->id)->first();
            if (!$verifiedSpecialist || $verifiedSpecialist->email !== $email) {
                throw new \RuntimeException('Specialist identity could not be verified; acceptance aborted.');
            }

            // Account must link to exactly this specialist.
            $verifiedAccount = \App\Models\SpecialistAccount::find($account->id);
            if (!$verifiedAccount
                || (string) $verifiedAccount->specialist_id !== (string) $specialist->id
            ) {
                throw new \RuntimeException('Specialist account link could not be verified; acceptance aborted.');
            }

            // --- Workforce relationship (B): Staff row linked to the assignment.
            // Reuse any existing Staff row for this professional at this provider
            // (email first, then name with no email) — never duplicate a person.
            $staff = \App\Models\Staff::where('provider_id', $providerId)
                ->where('email', $email)
                ->first()
                ?? \App\Models\Staff::where('provider_id', $providerId)
                    ->where('name', $specialist->name)
                    ->whereNull('email')
                    ->first();

            if (!$staff) {
                $staff = \App\Models\Staff::create([
                    'provider_id' => $providerId,
                    'location_id' => $locationId,
                    'user_id'     => $authActor instanceof User ? $authActor->id : null,
                    'name'        => $specialist->name,
                    'email'       => $email,
                    'active'      => true,
                ]);
            } elseif (!$staff->active) {
                $staff->update(['active' => true]);
            }

            \App\Models\SpecialistAssignment::whereKey($assignment->id)
                ->update(['staff_id' => $staff->id]);

            $verifiedAssignment->refresh();
            if ((string) $verifiedAssignment->staff_id !== (string) $staff->id) {
                throw new \RuntimeException('Specialist assignment staff link could not be verified; acceptance aborted.');
            }

            // Profession (canonical registry) travels with the invitation —
            // attach it to the reused/created Specialist identity. Idempotent;
            // never creates independent membership or trial state.
            if (!empty($invitation->profession_id)) {
                app(\App\Services\WorkforceProfessionalService::class)
                    ->ensureProfessional($staff, $invitation->profession_id);
            }

            // --- Organization membership (B): MEMBER role only — accepting a
            // business invitation must never create workspace ownership.
            $org = \App\Models\Organization::find($orgId);
            if ($org) {
                $orgService = app(\App\Services\OrganizationService::class);
                if (!$org->hasMember($account)) {
                    $orgService->addMember($org, $account, \App\Models\OrganizationMembership::ROLE_MEMBER);
                }
                if ($authActor instanceof User && !$org->hasMember($authActor)) {
                    $orgService->addMember($org, $authActor, \App\Models\OrganizationMembership::ROLE_MEMBER);
                }
            }

            // --- Provider access (B): only when a standard User principal is
            // accepting. SpecialistAccount-only specialists are authorized
            // through specialist_assignments by the specialist portal.
            if ($authActor instanceof User && $org) {
                $provider = \App\Models\Provider::find($providerId);
                if ($provider) {
                    try {
                        $authority = app(\App\Services\ProviderUserAuthorityService::class)
                            ->resolveInvitationAuthority($invitation, $providerId);
                        $accessService = app(\App\Services\ProviderUserAccessService::class);
                        $existingPu = \App\Models\ProviderUser::where('provider_id', $providerId)
                            ->where('user_id', $authActor->id)->first();
                        if ($existingPu) {
                            $accessService->updateAccess(
                                $provider,
                                $existingPu,
                                'staff',
                                $authority['scope'],
                                $authority['scope'] === 'location_scoped' ? $authority['location_ids'] : null
                            );
                        } else {
                            $accessService->grantAccess(
                                $org,
                                $provider,
                                $authActor->id,
                                'staff',
                                $authority['scope'],
                                $authority['scope'] === 'location_scoped' ? $authority['location_ids'] : []
                            );
                        }
                    } catch (\InvalidArgumentException|\RuntimeException $e) {
                        // Fail closed: no provider access rather than a broken acceptance.
                    }
                }
            }

            // Mark invitation accepted and verify the row state.
            $invitation->update([
                'status'           => 'accepted',
                'accepted_at'      => now(),
                'accepted_user_id' => $account->id,
            ]);
            $this->assertInvitationAccepted($invitation, (string) $account->id);

            return response()->json([
                'message'   => 'Specialist invitation accepted successfully',
                'specialist' => $specialist,
                'assignment' => $assignment,
            ]);
        });
    }

    /**
     * Accept a staff/manager/receptionist invitation.
     *
     * Same security model as acceptSpecialist: trusted pre-context provider/org
     * resolution, credential verification before any write, and every protected
     * write inside ONE transaction under the inviting organization's context
     * with affected-row + resulting-state verification. Any failure rolls the
     * whole acceptance back. Cross-org targets are invisible to the trusted
     * pre-context read and are rejected before a single row is written.
     */
    private function acceptStaff(Invitation $invitation, array $validated, string $role = 'staff', mixed $authActor = null): JsonResponse
    {
        // 1. Trusted pre-context resolution: invitation → provider → organization.
        $context = $this->resolveTrustedProviderContext($invitation);
        if (!$context) {
            return response()->json(['message' => 'Invalid provider'], 400);
        }
        [$orgId, $providerId] = $context;

        // Use invitation location if specified, otherwise NULL for Provider-wide
        $locationId = $invitation->location_id;

        // 2. Case C target validated BEFORE any write so an invalid or
        //    cross-org staff target can never leave partial state behind.
        $targetStaff = null;
        if ($invitation->target_id) {
            $targetStaff = \App\Models\Staff::on(TenantBootstrap::connectionName())
                ->find($invitation->target_id);

            if (!$targetStaff) {
                return response()->json(['message' => 'Target staff record not found'], 404);
            }

            if ($targetStaff->provider_id !== $providerId
                || ($locationId && $targetStaff->location_id !== $locationId)
            ) {
                return response()->json(['message' => 'Staff record does not belong to this provider/location'], 400);
            }

            $targetStaff->setConnection(null);
        }

        $email = IdentityLock::normalize($validated['email']);

        // 3. Credential verification preserved — before any write.
        $user = $authActor instanceof User
            ? $authActor
            : User::whereRaw('lower(email) = ?', [$email])->first();

        if ($user && !($authActor instanceof User) && !Hash::check($validated['password'], $user->password)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'email' => ['The provided credentials are incorrect.'],
            ]);
        }

        // 4. All protected writes in one transaction under the inviting org context.
        return DB::transaction(function () use (
            $invitation, $validated, $orgId, $providerId, $locationId, $user, $targetStaff, $role, $email
        ) {
            $this->establishOrganizationContext($orgId);

            $lockedInvitation = Invitation::whereKey($invitation->id)->lockForUpdate()->first();
            if (!$lockedInvitation || !$lockedInvitation->isValid()) {
                return response()->json(['message' => 'Invalid, revoked, or expired invitation'], 400);
            }

            if (!$user) {
                // New User - create account (staff bypass onboarding). The shared
                // transaction-scoped identity lock is acquired in a dedicated
                // statement before the cross-table existence check; the insert
                // runs in the same transaction.
                IdentityLock::acquire($email);

                if (IdentityLock::exists($email)) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'email' => ['This email is already registered.'],
                    ]);
                }

                $user = User::create([
                    'name' => $validated['name'],
                    'email' => $email,
                    'password' => Hash::make($validated['password']),
                    'status' => 'active',
                ]);
            }

            // Attach User to Provider with the authority the invitation
            // contract + the inviter's own authority legitimately grant
            // (explicit location first; provider_wide only when both support
            // it — see ProviderUserAuthorityService::resolveInvitationAuthority).
            $authority = app(\App\Services\ProviderUserAuthorityService::class)
                ->resolveInvitationAuthority($invitation, $providerId);
            $scope = $authority['scope'];
            $grantLocations = $authority['location_ids'];
            $staffLocationId = $locationId
                ?? ($scope === 'location_scoped' && count($grantLocations) === 1 ? $grantLocations[0] : null);

            $exists = $user->providers()->where('providers.id', $providerId)->first();
            if (!$exists) {
                $user->providers()->attach($providerId, [
                    'id' => (string) Str::uuid(),
                    'role' => $role,
                    'authority_scope' => $scope,
                ]);
            } else {
                // Never downgrade existing authority: an owner/manager (or a
                // provider-wide grant) accepting a lower invitation keeps the
                // role and scope they already hold in this workspace.
                // NOTE: role/authority_scope live on the PIVOT, not the Provider
                // model — reading them off $exists directly would yield null and
                // silently downgrade the grant.
                $pivotRole = $exists->pivot->role ?? null;
                $pivotScope = $exists->pivot->authority_scope ?? null;
                $effectiveScope = $pivotScope === 'provider_wide' ? 'provider_wide' : $scope;
                $effectiveRole = in_array($pivotRole, ['owner', 'manager'], true) ? $pivotRole : $role;
                $affected = $user->providers()->updateExistingPivot($providerId, [
                    'role' => $effectiveRole,
                    'authority_scope' => $effectiveScope,
                ]);

                if ($affected !== 1) {
                    throw new \RuntimeException('Staff provider membership could not be updated; acceptance aborted.');
                }
                $scope = $effectiveScope;
                $role = $effectiveRole;
            }

            // Verify the pivot row's resulting state (affected rows + state).
            $providerUser = \App\Models\ProviderUser::where('user_id', $user->id)
                ->where('provider_id', $providerId)
                ->first();

            if (!$providerUser || $providerUser->role !== $role) {
                throw new \RuntimeException('Staff provider membership could not be verified; acceptance aborted.');
            }

            // Authorized location grants: the invitation location, the
            // provider's sole location, or the inviter's permitted locations.
            if ($scope === 'location_scoped') {
                foreach ($grantLocations as $grantedLocationId) {
                    \App\Models\ProviderUserLocation::firstOrCreate([
                        'provider_user_id' => $providerUser->id,
                        'location_id' => $grantedLocationId,
                    ]);
                }
                if (\App\Models\ProviderUserLocation::where('provider_user_id', $providerUser->id)->count() < 1) {
                    throw new \RuntimeException('Location authority could not be granted; acceptance aborted.');
                }
            }

            // If invitation is location-scoped, create ProviderUserLocation record.
            if ($locationId && $scope !== 'location_scoped') {
                \App\Models\ProviderUserLocation::firstOrCreate([
                    'provider_user_id' => $providerUser->id,
                    'location_id' => $locationId,
                ]);
            }

            if ($targetStaff) {
                // Case C: link the pre-validated Staff record to this User.
                $affected = \App\Models\Staff::whereKey($targetStaff->id)->update([
                    'user_id' => $user->id,
                    'email'   => $email,
                    'name'    => $validated['name'],
                ]);

                if ($affected !== 1) {
                    throw new \RuntimeException('Staff record link could not be verified; acceptance aborted.');
                }

                $staff = \App\Models\Staff::find($targetStaff->id);
                if (!$staff || (string) $staff->user_id !== (string) $user->id) {
                    throw new \RuntimeException('Staff record state could not be verified; acceptance aborted.');
                }
            } else {
                // Case D: canonical Staff relationship for this provider.
                // Reuse FIRST — by linked user, then by verified e-mail — so a
                // re-invitation (or a location mismatch) can never create a
                // duplicate workforce record. Linking is only ever done on
                // verified identity (user id / e-mail), never on display name.
                $staff = \App\Models\Staff::where('provider_id', $providerId)
                    ->where('user_id', $user->id)
                    ->first()
                    ?? \App\Models\Staff::where('provider_id', $providerId)
                        ->whereRaw('lower(email) = ?', [$email])
                        ->first();

                if ($staff) {
                    $update = [
                        'user_id' => $user->id,
                        'email'   => $email,
                        'name'    => $validated['name'],
                        'active'  => true,
                    ];
                    // Fill in the authorized location when the canonical row
                    // does not have one yet (never move an existing link).
                    if ($staffLocationId && !$staff->location_id) {
                        $update['location_id'] = $staffLocationId;
                    }
                    $affected = \App\Models\Staff::whereKey($staff->id)->update($update);
                    if ($affected !== 1) {
                        throw new \RuntimeException('Staff record link could not be verified; acceptance aborted.');
                    }
                    $staff->refresh();
                } else {
                    $staff = \App\Models\Staff::create([
                        'provider_id' => $providerId,
                        'user_id'     => $user->id,
                        'location_id' => $staffLocationId,
                        'name'        => $validated['name'],
                        'email'       => $email,
                        'active'      => true,
                    ]);
                }

                $verifiedStaff = \App\Models\Staff::where('provider_id', $providerId)
                    ->where('user_id', $user->id)
                    ->first();

                if (!$verifiedStaff
                    || (string) $verifiedStaff->id !== (string) $staff->id
                    || $verifiedStaff->name !== $validated['name']
                    || $verifiedStaff->email !== $email
                ) {
                    throw new \RuntimeException('Staff record could not be verified; acceptance aborted.');
                }
            }

            // Professional responsibilities (explicitly configured on the
            // invitation): create/reuse the Specialist identity + active
            // SpecialistAssignment linked to this Staff row — the exact
            // structure direct team-member creation builds (shared service).
            // Invitations WITHOUT a profession (ordinary employees,
            // managers, receptionists) never create Specialist records, and
            // no independent membership/trial is ever activated here.
            if (!empty($invitation->profession_id)) {
                app(\App\Services\WorkforceProfessionalService::class)
                    ->ensureProfessional($staff, $invitation->profession_id);
            }

            // Ensure User holds an active OrganizationMembership (org_member if not already a member)
            // so ResolveOrganizationContext & RLS work on subsequent requests.
            $org = Organization::find($orgId);
            if ($org && !$org->hasMember($user)) {
                app(OrganizationService::class)->addMember($org, $user, OrganizationMembership::ROLE_MEMBER);
            }

            // Mark invitation accepted and verify the row state.
            $invitation->update([
                'status'           => 'accepted',
                'accepted_at'      => now(),
                'accepted_user_id' => $user->id,
            ]);
            $this->assertInvitationAccepted($invitation, (string) $user->id);

            return response()->json([
                'message' => ucfirst($role) . ' account created successfully',
                'user'    => $user,
                'staff'   => $staff,
            ]);
        });
    }

    /**
     * Accept an Organization-originated invitation.
     *
     * Creates OrganizationMembership (org_admin or org_member) and, only when
     * provider_id is specified, grants ProviderUser + ProviderUserLocation access.
     * Never creates Staff profiles automatically.
     */
    private function acceptOrganizationInvitation(Invitation $invitation, array $validated, mixed $authActor = null): JsonResponse
    {
        $orgId = (string) $invitation->organization_id;
        $email = IdentityLock::normalize($validated['email']);

        if ($authActor instanceof SpecialistAccount) {
            if ($invitation->provider_id !== null) {
                return response()->json([
                    'message' => 'Invitations with Provider access require a standard User account.',
                ], 422);
            }
            $principal = $authActor;
        } elseif ($authActor instanceof User) {
            $principal = $authActor;
        } else {
            $existingUser = User::whereRaw('lower(email) = ?', [$email])->first();
            if ($existingUser && !Hash::check($validated['password'], $existingUser->password)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'email' => ['The provided credentials are incorrect.'],
                ]);
            }
            $principal = $existingUser;
        }

        return RlsContext::run($orgId, function () use ($invitation, $validated, $orgId, $email, $principal) {
            return DB::transaction(function () use ($invitation, $validated, $orgId, $email, $principal) {
                $locked = Invitation::whereKey($invitation->id)->lockForUpdate()->first();
                if (!$locked || !$locked->isValid()) {
                    return response()->json(['message' => 'Invalid, revoked, or expired invitation'], 400);
                }

                $org = Organization::find($orgId);
                if (!$org) {
                    return response()->json(['message' => 'Invalid organization'], 400);
                }

                if (!$principal) {
                    IdentityLock::acquire($email);
                    if (IdentityLock::exists($email)) {
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            'email' => ['This email is already registered.'],
                        ]);
                    }

                    $principal = User::create([
                        'name'     => $validated['name'],
                        'email'    => $email,
                        'password' => Hash::make($validated['password']),
                        'status'   => 'active',
                    ]);
                }

                $orgRole = $locked->organization_role ?? OrganizationMembership::ROLE_MEMBER;
                if (!$org->hasMember($principal)) {
                    $membership = app(OrganizationService::class)->addMember($org, $principal, $orgRole);
                } else {
                    $membership = OrganizationMembership::where('organization_id', $org->id)
                        ->when($principal instanceof User, fn ($q) => $q->where('user_id', $principal->id))
                        ->when($principal instanceof SpecialistAccount, fn ($q) => $q->where('specialist_account_id', $principal->id))
                        ->first();
                }

                $providerUser = null;
                if ($locked->provider_id !== null) {
                    if (!$principal instanceof User) {
                        return response()->json([
                            'message' => 'Invitations with Provider access require a standard User account.',
                        ], 422);
                    }

                    $provider = $org->providers()->whereKey($locked->provider_id)->first();
                    if (!$provider) {
                        return response()->json(['message' => 'Invited provider not found in organization.'], 400);
                    }

                    $scope = $locked->authority_scope ?? 'location_scoped';
                    $locIds = $locked->location_ids ?? ($locked->location_id ? [$locked->location_id] : []);
                    $accessService = app(ProviderUserAccessService::class);

                    $existingPu = ProviderUser::where('provider_id', $provider->id)
                        ->where('user_id', $principal->id)
                        ->first();

                    if ($existingPu) {
                        $providerUser = $accessService->updateAccess(
                            $provider,
                            $existingPu,
                            $locked->role,
                            $scope,
                            $scope === 'location_scoped' ? $locIds : null
                        );
                    } else {
                        $providerUser = $accessService->grantAccess(
                            $org,
                            $provider,
                            $principal->id,
                            $locked->role,
                            $scope,
                            $scope === 'location_scoped' ? $locIds : []
                        );
                    }
                }

                $locked->update([
                    'status'           => Invitation::STATUS_ACCEPTED,
                    'accepted_at'      => now(),
                    'accepted_user_id' => (string) $principal->id,
                ]);
                $this->assertInvitationAccepted($locked, (string) $principal->id);

                return response()->json([
                    'message'      => 'Organization invitation accepted successfully.',
                    'organization' => ['id' => $org->id, 'name' => $org->name],
                    'membership'   => $membership,
                    'provider_user'=> $providerUser,
                ]);
            });
        });
    }

    private function resolveTrustedOrganizationId(Invitation $invitation): ?string
    {
        if ($invitation->organization_id !== null) {
            return (string) $invitation->organization_id;
        }

        if ($invitation->provider_id !== null) {
            $provider = Provider::on(TenantBootstrap::connectionName())->find($invitation->provider_id);
            return $provider?->organization_id ? (string) $provider->organization_id : null;
        }

        return null;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Trusted context helpers (Phase 2)
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Resolve [organization_id, provider_id] from the invitation's trusted
     * database relationships on the privileged bootstrap connection (the
     * sanctioned pre-context read). Returns null when the provider is missing
     * or unowned — acceptance fails closed before any write.
     *
     * @return array{0: string, 1: string}|null
     */
    private function resolveTrustedProviderContext(Invitation $invitation): ?array
    {
        $provider = Provider::on(TenantBootstrap::connectionName())
            ->find($invitation->provider_id);

        if (!$provider || !$provider->organization_id) {
            return null;
        }

        return [(string) $provider->organization_id, (string) $provider->id];
    }

    /**
     * Publish the organization context transaction-locally (is_local = true) on
     * the CURRENT default connection's open transaction. Every protected write
     * executed afterwards is authorized by RLS against this organization; the
     * setting is discarded automatically when the transaction ends.
     */
    private function establishOrganizationContext(string $organizationId): void
    {
        DB::connection()->statement(
            "SELECT set_config('app.current_organization_id', ?, true)",
            [$organizationId]
        );
    }

    /**
     * Verify the invitation row reached the accepted state (F18 discipline).
     * Throws so the surrounding transaction rolls back every write.
     */
    private function assertInvitationAccepted(Invitation $invitation, string $accountId): void
    {
        $fresh = Invitation::find($invitation->id);

        if (!$fresh
            || $fresh->status !== 'accepted'
            || !$fresh->accepted_at
            || (string) $fresh->accepted_user_id !== $accountId
        ) {
            throw new \RuntimeException('Invitation acceptance could not be verified; transaction aborted.');
        }
    }
}
