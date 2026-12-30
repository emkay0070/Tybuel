<?php

namespace App\Http\Controllers;

use App\Models\SpecialistAccount;
use App\Models\Specialist;
use App\Models\SpecialistAssignment;

use App\Models\Customer;
use App\Models\Booking;
use App\Models\SpecialistTimeOff;
use App\Services\CustomerWorkspaceInvitationService;
use App\Services\SpecialistCapabilityResolver;
use App\Services\SpecialistRegistrationService;
use App\Services\SpecialistClaimService;
use App\Support\IdentityLock;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Carbon\Carbon;

class SpecialistPortalController extends Controller
{
    private CustomerWorkspaceInvitationService $invitationService;
    private SpecialistCapabilityResolver $capabilityResolver;
    private SpecialistRegistrationService $registrationService;
    private SpecialistClaimService $claimService;

    public function __construct(
        CustomerWorkspaceInvitationService $invitationService,
        SpecialistCapabilityResolver $capabilityResolver,
        SpecialistRegistrationService $registrationService,
        SpecialistClaimService $claimService
    ) {
        $this->invitationService = $invitationService;
        $this->capabilityResolver = $capabilityResolver;
        $this->registrationService = $registrationService;
        $this->claimService = $claimService;
    }

    /**
     * Resolve the Specialist's active SpecialistAssignment for a given provider slug.
     *
     * SECURITY RULE: The provider_slug coming from the URL is NEVER trusted directly
     * to scope data. We always verify that the authenticated Specialist has an ACTIVE
     * assignment with a Provider whose slug matches, and then derive the provider_id
     * from that verified assignment record.
     *
     * Returns null when no provider_slug is given (= global / god-view mode).
     * Returns the SpecialistAssignment when slug is present and valid.
     * Throws a 403 JsonResponse when slug is present but the Specialist has no active assignment.
     *
     * @param  Specialist  $specialist
     * @param  string|null $providerSlug
     * @return SpecialistAssignment|null
     * @throws \Symfony\Component\HttpKernel\Exception\HttpException
     */
    private function resolveAssignment(Specialist $specialist, ?string $providerSlug): ?SpecialistAssignment
    {
        if (!$providerSlug) {
            return null; // Global mode — no workspace context requested
        }

        $assignment = SpecialistAssignment::where('specialist_id', $specialist->id)
            ->eligible()
            ->whereHas('provider', fn ($q) => $q->where('slug', $providerSlug))
            ->with('provider')
            ->first();

        if (!$assignment) {
            abort(response()->json([
                'message' => 'You do not have an active assignment at this workspace.',
            ], 403));
        }

        return $assignment;
    }

    /**
     * Login specialist
     */
    public function login(Request $request): JsonResponse
    {
        $request->validate([
            'email' => 'required|email',
            'password' => 'required',
        ]);

        // Normalized (case-insensitive) identity lookup — matches the
        // cross-table uniqueness convention.
        $account = SpecialistAccount::whereRaw('lower(email) = ?', [IdentityLock::normalize($request->email)])->first();

        if (!$account || !Hash::check($request->password, $account->password)) {
            throw ValidationException::withMessages([
                'email' => ['The provided credentials are incorrect.'],
            ]);
        }

        if (!$account->is_active) {
            return response()->json(['message' => 'Account is inactive'], 403);
        }

        $account->updateLastLogin();
        $token = $account->createToken('specialist-portal')->plainTextToken;

        return response()->json([
            'token' => $token,
            'account' => $account,
            'specialist' => $account->specialist,
        ]);
    }

    /**
     * Get specialist context.
     *
     * INVARIANT: specialist_assignments is the single source of truth for
     * Specialist ↔ Provider relationships. Never fall back to the legacy
     * salons() pivot. A Specialist can simultaneously have multiple Provider
     * assignments, including owning an independent_specialist Provider while
     * also being an employee/contractor elsewhere.
     */
    public function context(Request $request): JsonResponse
    {
        $account = auth('specialist')->user();
        $specialist = $account->specialist;

        if (!$specialist) {
            return response()->json(['message' => 'Specialist not found'], 404);
        }

        // Fetch all active Provider relationships from specialist_assignments.
        // Each assignment carries employment_type at the Provider level.
        // Business authority is determined by ProviderUser, not SpecialistAssignment.role
        $workplaces = $specialist->assignments()
            ->eligible()
            ->with(['provider.providerType', 'location'])
            ->get()
            ->map(function ($assignment) {
                $provider = $assignment->provider;
                    $providerTypeKey = $provider?->providerTypeKey();
                    $definition = $providerTypeKey !== null
                        ? app(\App\Domain\Provider\ProviderTypeRegistry::class)->for($providerTypeKey)
                        : null;
                    // Independent business ownership is determined by the
                    // canonical Provider Type relationship, not the legacy
                    // Provider.type column or SpecialistAssignment.role.
                    $isIndependentBusiness = $definition && $definition->isIndependent;

                    // Determine role and permissions based on ProviderUser relationship
                    // Note: Specialist may not have a User record for ProviderUser lookup
                    // Default to SPECIALIST role with no management permissions
                    $role = 'SPECIALIST';
                    $canManageProvider = false;
                    $canCreateServices = false;

                    // If the provider is an independent_specialist type, the specialist is the owner
                    if ($isIndependentBusiness) {
                        $role = 'OWNER';
                        $canManageProvider = true;
                        $canCreateServices = true;
                    }

                    return [
                        'assignment_id'   => $assignment->id,
                        'provider_id'     => $assignment->provider_id,
                        'provider_name'   => $provider?->display_name,
                        'provider_type'   => $providerTypeKey,
                        'provider_slug'   => $provider?->slug,
                        'provider_logo'   => $provider?->logo_url,
                        'location_id'     => $assignment->location_id,
                        'location_name'   => $assignment->location?->name,
                        'location_slug'   => $assignment->location?->slug,
                        'employment_type' => $assignment->employment_type,
                        'is_primary'      => $assignment->is_primary,
                        'is_independent_business' => $isIndependentBusiness,
                        'role'            => $role,
                        'can_manage_provider' => $canManageProvider,
                        'can_create_services' => $canCreateServices,
                    ];
            });

        // The primary workplace is the first independent business context (their own Provider),
        // or the is_primary assignment if no independent business context exists.
        $primaryWorkplace = $workplaces->firstWhere('is_independent_business', true)
            ?? $workplaces->firstWhere('is_primary', true)
            ?? $workplaces->first();

        // If provider_slug is provided, resolve the current workplace from URL
        $currentWorkplace = null;
        $providerSlug = $request->query('provider_slug');
        
        if ($providerSlug) {
            $currentWorkplace = $workplaces->firstWhere('provider_slug', $providerSlug);
            
            // Security: Reject if specialist doesn't have an active assignment to this provider
            if (!$currentWorkplace) {
                return response()->json([
                    'message' => 'You do not have access to this workplace',
                ], 403);
            }
        }

        return response()->json([
            'specialist_account' => $account,
            'specialist'         => $specialist,
            'workplaces'         => $workplaces,
            'primary_workplace'  => $primaryWorkplace,
            'current_workplace'  => $currentWorkplace,
        ]);
    }


    /**
     * Get specialist profile
     */
    public function getProfile(Request $request, \App\Domain\Specialist\Services\SpecialistProfileService $profileService): JsonResponse
    {
        $account = auth('specialist')->user();
        $specialist = $account->specialist;

        if (!$specialist) {
            return response()->json(['message' => 'Specialist not found'], 404);
        }

        return response()->json($profileService->getProfile($specialist));
    }

    /**
     * Update specialist profile
     */
    public function updateProfile(Request $request, \App\Domain\Specialist\Services\SpecialistProfileService $profileService): JsonResponse
    {
        $account = auth('specialist')->user();
        $specialist = $account->specialist;

        if (!$specialist) {
            return response()->json(['message' => 'Specialist not found'], 404);
        }

        $specialist = $profileService->updateProfile($specialist, $request->all());

        return response()->json([
            'message' => 'Profile updated successfully',
            'profile' => $profileService->getProfile($specialist)
        ]);
    }

    /**
     * Get specialist dashboard stats
     */
    public function dashboardStats(Request $request, \App\Domain\Specialist\Services\SpecialistDashboardService $dashboardService): JsonResponse
    {
        $account = auth('specialist')->user();
        $specialist = $account->specialist;

        if (!$specialist) {
            return response()->json(['message' => 'Specialist not found'], 404);
        }

        $stats = $dashboardService->getDashboardStats($specialist);

        return response()->json($stats);
    }

    /**
     * Logout specialist
     */
    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['message' => 'Logged out successfully']);
    }

    /**
     * Register a brand-new specialist identity.
     *
     * Creates a NEW global Specialist identity and its SpecialistAccount
     * atomically through the approved SECURITY DEFINER registration procedure.
     *
     * SECURITY: this endpoint deliberately does NOT accept a specialist_id. An
     * existing profile is never claimed here — claiming requires proof of
     * ownership through the verification-gated claim flow (requestClaim /
     * verifyClaim). Submitting an id, e-mail, name or phone number alone can
     * never establish control of an existing identity.
     */
    public function register(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email',
            'password' => 'required|min:8|confirmed',
            'phone' => 'nullable|string|max:32',
        ]);

        $result = $this->registrationService->register(
            $validated['name'],
            $validated['email'],
            $validated['password'],
            $validated['phone'] ?? null
        );

        $account = SpecialistAccount::find($result['account_id']);
        $token = $account?->createToken('specialist-portal')->plainTextToken;

        return response()->json([
            'message' => 'Account created successfully',
            'account' => $account,
            'specialist' => $account?->specialist,
            'token' => $token,
        ], 201);
    }

    /**
     * Request to claim an EXISTING specialist profile.
     *
     * Enumeration-safe: always returns the same response whether or not the
     * e-mail matches an unclaimed profile. A one-time, expiring verification
     * link is sent ONLY to the address already stored on that profile.
     */
    public function requestClaim(Request $request): JsonResponse
    {
        $request->validate([
            'email' => 'required|email',
        ]);

        $this->claimService->requestClaim($request->input('email'));

        return response()->json([
            'message' => 'If that email belongs to an unclaimed specialist profile, a verification link has been sent.',
        ]);
    }

    /**
     * Redeem a claim token: proof of e-mail possession plus the chosen password.
     * The SpecialistAccount is created only here, atomically with token
     * consumption.
     */
    public function verifyClaim(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'token' => 'required|string',
            'password' => 'required|min:8|confirmed',
        ]);

        $result = $this->claimService->redeemClaim($validated['token'], $validated['password']);

        $account = SpecialistAccount::find($result['account_id']);
        $token = $account?->createToken('specialist-portal')->plainTextToken;

        return response()->json([
            'message' => 'Identity verified and account created successfully',
            'account' => $account,
            'specialist' => $account?->specialist,
            'token' => $token,
        ], 201);
    }

    /**
     * Get specialist's customers
     * Requires provider_slug for workspace context to enforce data boundaries
     * 
     * Query params:
     *   ?provider_slug={provider_slug} - Required for workspace-specific customer list
     *   ?location_slug={location_slug} - Optional: filter customers by location activity
     */
    public function getCustomers(Request $request): JsonResponse
    {
        $account = auth('specialist')->user();
        $specialist = $account->specialist;

        if (!$specialist) {
            return response()->json(['message' => 'Specialist not found'], 404);
        }

        $providerSlug = $request->query('provider_slug');
        $locationSlug = $request->query('location_slug');
        
        // Resolve workspace context
        if ($providerSlug) {
            // Get ALL active assignments for this specialist at this provider
            $assignments = \App\Models\SpecialistAssignment::where('specialist_id', $specialist->id)
                ->eligible()
                ->whereHas('provider', fn($q) => $q->where('slug', $providerSlug))
                ->with(['provider', 'location'])
                ->get();

            if ($assignments->isEmpty()) {
                return response()->json(['message' => 'Invalid workspace context - no active assignment'], 403);
            }

            $providerId = $assignments->first()->provider_id;
            
            // Calculate permitted locations from all assignments
            // NULL location_id grants provider-wide access
            // Specific location_id grants access only to that location
            $hasProviderWideAccess = $assignments->contains(fn($a) => $a->location_id === null);
            $permittedLocationIds = $assignments->pluck('location_id')->filter()->unique()->values();
            
            // If location_slug is provided, validate it
            if ($locationSlug) {
                $location = \App\Models\Location::where('slug', $locationSlug)
                    ->where('provider_id', $providerId)
                    ->first();
                
                if (!$location) {
                    return response()->json(['message' => 'Location not found or does not belong to this provider'], 404);
                }
                
                // Check if specialist has access to this location
                // Access granted if: assignment has matching location_id OR assignment has null location_id (provider-wide)
                $hasLocationAccess = $assignments->contains(function ($assignment) use ($location) {
                    return $assignment->location_id === null || $assignment->location_id === $location->id;
                });
                
                if (!$hasLocationAccess) {
                    return response()->json(['message' => 'You do not have access to this location'], 403);
                }
                
                // Filter customers by location-specific booking activity
                $customers = $specialist->customers()
                    ->wherePivot('provider_id', $providerId)
                    ->whereHas('bookings', function ($q) use ($location) {
                        $q->where('location_id', $location->id);
                    })
                    ->withPivot('is_favorite', 'is_following', 'total_bookings', 'total_spent', 'last_interaction_at', 'provider_id', 'relationship_origin', 'acquisition_source')
                    ->orderBy('pivot_last_interaction_at', 'desc')
                    ->get();

                return response()->json([
                    'customers' => $customers,
                    'total' => $customers->count(),
                    'workspace_filtered' => true,
                    'location_filtered' => true,
                    'provider_slug' => $providerSlug,
                    'provider_id' => $providerId,
                    'location_slug' => $locationSlug,
                    'location_id' => $location->id,
                ]);
            }
            
            // No location_slug provided
            // Return provider-wide customers only if specialist has provider-wide access
            if ($hasProviderWideAccess) {
                $customers = $specialist->customers()
                    ->wherePivot('provider_id', $providerId)
                    ->withPivot('is_favorite', 'is_following', 'total_bookings', 'total_spent', 'last_interaction_at', 'provider_id', 'relationship_origin', 'acquisition_source')
                    ->orderBy('pivot_last_interaction_at', 'desc')
                    ->get();

                return response()->json([
                    'customers' => $customers,
                    'total' => $customers->count(),
                    'workspace_filtered' => true,
                    'location_filtered' => false,
                    'provider_slug' => $providerSlug,
                    'provider_id' => $providerId,
                    'provider_wide_access' => true,
                ]);
            }
            
            // Specialist has only location-specific access - require location selection
            return response()->json([
                'message' => 'Location selection required - you have location-specific access only',
                'available_locations' => $assignments
                    ->whereNotNull('location_id')
                    ->map(fn($a) => [
                        'location_id' => $a->location_id,
                        'location_name' => $a->location->name,
                        'location_slug' => $a->location->slug,
                    ])
                    ->unique('location_id')
                    ->values(),
            ], 400);
        }

        // If no provider_slug provided, return error - workspace context is required
        return response()->json([
            'message' => 'provider_slug is required for workspace-specific customer access',
            'available_workspaces' => $specialist->assignments()
                ->eligible()
                ->with('provider.providerType')
                ->get()
                ->map(fn($a) => [
                    'provider_slug' => $a->provider->slug,
                    'provider_name' => $a->provider->display_name,
                    'provider_type' => $a->provider->providerTypeKey(),
                ])
        ], 400);
    }

    /**
     * Send workspace invitation to a customer
     */
    public function sendInvitation(Request $request): JsonResponse
    {
        $account = auth('specialist')->user();
        $specialist = $account->specialist;

        if (!$specialist) {
            return response()->json(['message' => 'Specialist not found'], 404);
        }

        $validated = $request->validate([
            'customer_id' => 'required|uuid|exists:customers,id',
            'target_provider_id' => 'required|uuid|exists:providers,id',
            'channel' => 'nullable|in:specialist_direct_invite,platform_suggestion,referral,direct_link',
            'expires_in_hours' => 'nullable|integer|min:1|max:720',
        ]);

        try {
            $invitation = $this->invitationService->createInvitation(
                $validated['customer_id'],
                $specialist->id,
                $validated['target_provider_id'],
                null, // source_provider_id - can be added if needed
                $validated['channel'] ?? 'specialist_direct_invite',
                $validated['expires_in_hours'] ?? 168 // default 7 days
            );

            return response()->json([
                'message' => 'Invitation sent successfully',
                'invitation' => $invitation->load(['customer', 'specialist', 'targetProvider']),
            ], 201);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Failed to send invitation',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get invitation statistics for the current specialist
     */
    public function getInvitationStats(Request $request): JsonResponse
    {
        $account = auth('specialist')->user();
        $specialist = $account->specialist;

        if (!$specialist) {
            return response()->json(['message' => 'Specialist not found'], 404);
        }

        $targetProviderId = $request->query('target_provider_id');

        try {
            $stats = $this->invitationService->getInvitationStats($specialist->id, $targetProviderId);

            return response()->json([
                'stats' => $stats,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Failed to get invitation stats',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get pending invitations for a customer (for customer portal)
     */
    public function getPendingInvitations(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'customer_id' => 'required|uuid|exists:customers,id',
        ]);

        try {
            $invitations = $this->invitationService->getPendingInvitationsForCustomer($validated['customer_id']);

            return response()->json([
                'invitations' => $invitations,
                'count' => $invitations->count(),
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Failed to get pending invitations',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Accept a workspace invitation (for customer portal)
     */
    public function acceptInvitation(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'invitation_id' => 'required|uuid|exists:customer_workspace_invitations,id',
        ]);

        try {
            $relationship = $this->invitationService->acceptInvitation($validated['invitation_id']);

            return response()->json([
                'message' => 'Invitation accepted successfully',
                'relationship' => $relationship->load(['customer', 'specialist', 'provider']),
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Failed to accept invitation',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Decline a workspace invitation (for customer portal)
     */
    public function declineInvitation(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'invitation_id' => 'required|uuid|exists:customer_workspace_invitations,id',
        ]);

        try {
            $invitation = $this->invitationService->declineInvitation($validated['invitation_id']);

            return response()->json([
                'message' => 'Invitation declined successfully',
                'invitation' => $invitation->fresh(),
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Failed to decline invitation',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get specialist's bookings
     * 
     * Query params:
     *   ?scope=today|upcoming|all  (default: upcoming)
     *   ?status=pending|confirmed|completed|cancelled|no-show  (optional)
     */
    public function getBookings(Request $request): JsonResponse
    {
        $account = auth('specialist')->user();
        $specialist = $account->specialist;

        if (!$specialist) {
            return response()->json(['message' => 'Specialist not found'], 404);
        }

        // Resolve workspace context from the verified assignment.
        // - No provider_slug → global mode: all bookings across every workspace.
        // - provider_slug present → workspace mode: scoped to that assignment's provider.
        $assignment = $this->resolveAssignment($specialist, $request->query('provider_slug'));

        $scope  = $request->query('scope', 'upcoming');   // today | upcoming | all
        $status = $request->query('status');              // optional filter

        $query = Booking::where('specialist_id', $specialist->id)
            ->with(['customer', 'location', 'service', 'bookingServices']);

        // Workspace mode: filter to the provider derived from the verified assignment.
        if ($assignment) {
            $query->where('provider_id', $assignment->provider_id);
        }

        // Apply date scope
        if ($scope === 'today') {
            $query->where('date', today()->format('Y-m-d'));
        } elseif ($scope === 'upcoming') {
            $query->where('date', '>=', today()->format('Y-m-d'));
        }
        // 'all' → no date filter

        // Apply optional status filter
        if ($status) {
            $statusMap = [
                'upcoming'  => ['pending', 'confirmed'],
                'completed' => ['completed'],
                'cancelled' => ['cancelled'],
                'no-show'   => ['no_show', 'no-show'],
            ];
            $dbStatuses = $statusMap[$status] ?? [$status];
            $query->whereIn('status', $dbStatuses);
        }

        $bookings = $query->orderBy('date', 'asc')->orderBy('time', 'asc')->get();

        return response()->json([
            'bookings'      => $bookings,
            'total'         => $bookings->count(),
            'context'       => $assignment ? 'workspace' : 'global',
            'provider_id'   => $assignment?->provider_id,
        ]);
    }


    /**
     * Get customer details for assessment
     */
    public function getCustomerForAssessment(string $customerId): JsonResponse
    {
        $account = auth('specialist')->user();
        $specialist = $account->specialist;

        if (!$specialist) {
            return response()->json(['message' => 'Specialist not found'], 404);
        }

        // Authorize: specialist must have an established relationship with the customer
        // through the customer_specialist pivot (existing bookings, invitations, or direct links).
        $customer = $specialist->customers()->with('groomingProfile')->find($customerId);

        if (!$customer) {
            return response()->json(['message' => 'Customer not found or not associated with specialist'], 404);
        }

        return response()->json([
            'customer' => $customer,
            'grooming_profile' => $customer->groomingProfile,
        ]);
    }

    /**
     * Get customer details with assessments and notes
     */
    public function getCustomerDetails(string $customerId): JsonResponse
    {
        $account = auth('specialist')->user();
        $specialist = $account->specialist;

        if (!$specialist) {
            return response()->json(['message' => 'Specialist not found'], 404);
        }

        $customer = Customer::with(['groomingProfile'])
            ->whereHas('specialists', function ($query) use ($specialist) {
                $query->where('specialist_id', $specialist->id);
            })
            ->find($customerId);

        if (!$customer) {
            return response()->json(['message' => 'Customer not found or not associated with specialist'], 404);
        }

        // Get assessments for this customer by this specialist
        $assessments = \App\Models\ProfessionalAssessment::where('customer_id', $customerId)
            ->where('specialist_id', $specialist->id)
            ->orderBy('created_at', 'desc')
            ->get();

        // Get notes - for now, use assessments notes field
        // In future, a dedicated notes table could be added
        $notes = $assessments->map(function ($assessment) {
            return [
                'id' => $assessment->id,
                'content' => $assessment->notes,
                'created_at' => $assessment->created_at->format('Y-m-d H:i:s'),
                'type' => 'assessment',
            ];
        })->filter(function ($note) {
            return !empty($note['content']);
        })->values();

        return response()->json([
            'customer' => $customer,
            'grooming_profile' => $customer->groomingProfile,
            'assessments' => $assessments,
            'notes' => $notes,
        ]);
    }

    /**
     * Get calendar data for the specialist.
     *
     * Delegates entirely to SpecialistCalendarService, which asks the
     * Scheduling Domain (AvailabilityContextBuilder + ScheduleResolver)
     * for the resolved schedule per day. No schedule logic here.
     *
     * Query params:
     *   ?week_start=YYYY-MM-DD  (defaults to start of current week, Monday)
     */
    public function calendarData(
        Request $request,
        \App\Domain\Specialist\Services\SpecialistCalendarService $calendarService
    ): JsonResponse {
        $account    = auth('specialist')->user();
        $specialist = $account->specialist;

        if (!$specialist) {
            return response()->json(['message' => 'Specialist not found'], 404);
        }

        // Resolve workspace context from the verified assignment.
        // - No provider_slug → global mode: calendar aggregates all workplaces.
        // - provider_slug present → workspace mode: calendar scoped to this provider.
        $assignment = $this->resolveAssignment($specialist, $request->query('provider_slug'));

        $weekStart = $request->query('week_start')
            ? \Carbon\CarbonImmutable::parse($request->query('week_start'))->startOfWeek(\Carbon\Carbon::MONDAY)
            : \Carbon\CarbonImmutable::now()->startOfWeek(\Carbon\Carbon::MONDAY);

        $data = $calendarService->getWeekCalendar($specialist, $weekStart, $assignment);

        return response()->json($data);
    }

    /**
     * Get specialist career data
     */
    public function getCareerData(Request $request, \App\Domain\Specialist\Services\SpecialistCareerService $careerService): JsonResponse
    {
        $account = auth('specialist')->user();
        $specialist = $account->specialist;

        if (!$specialist) {
            return response()->json(['message' => 'Specialist not found'], 404);
        }

        return response()->json($careerService->getCareerData($specialist));
    }

    /**
     * Get specialist craft data
     */
    public function getCraftData(Request $request, \App\Domain\Specialist\Services\SpecialistCraftService $craftService): JsonResponse
    {
        $account = auth('specialist')->user();
        $specialist = $account->specialist;

        if (!$specialist) {
            return response()->json(['message' => 'Specialist not found'], 404);
        }

        return response()->json($craftService->getCraftData($specialist));
    }

    /**
     * Get specialist availability schedule
     */
    public function getAvailability(Request $request): JsonResponse
    {
        $account = auth('specialist')->user();
        $specialist = $account->specialist;

        if (!$specialist) {
            return response()->json(['message' => 'Specialist not found'], 404);
        }

        // Workspace mode: resolve the specific assignment for this provider.
        // Global mode (no slug): fall back to the primary assignment for backwards compat.
        $assignment = $this->resolveAssignment($specialist, $request->query('provider_slug'))
            ?? $specialist->assignments()->eligible()->where('is_primary', true)->first();

        if (!$assignment) {
            return response()->json(['message' => 'No assignment found'], 404);
        }

        $schedules = \App\Models\AssignmentSchedule::where('assignment_id', $assignment->id)
            ->get()
            ->map(function ($schedule) {
                return [
                    'day'         => $schedule->day_of_week,
                    'active'      => $schedule->is_working_day,
                    'start'       => $schedule->start_time,
                    'end'         => $schedule->end_time,
                    'break_start' => $schedule->break_start,
                    'break_end'   => $schedule->break_end,
                ];
            });

        return response()->json([
            'assignment_id' => $assignment->id,
            'provider_id'   => $assignment->provider_id,
            'schedule_mode' => $assignment->schedule_mode,
            'schedules'     => $schedules,
        ]);
    }

    /**
     * Update specialist availability schedule
     */
    public function updateAvailability(Request $request): JsonResponse
    {
        $account = auth('specialist')->user();
        $specialist = $account->specialist;

        if (!$specialist) {
            return response()->json(['message' => 'Specialist not found'], 404);
        }

        $validated = $request->validate([
            'availability'              => 'required|array',
            'availability.*.day'        => 'required|string',
            'availability.*.active'     => 'required|boolean',
            'availability.*.start'      => 'nullable|string',
            'availability.*.end'        => 'nullable|string',
            'availability.*.break_start'=> 'nullable|string',
            'availability.*.break_end'  => 'nullable|string',
        ]);

        // SECURITY: provider_slug must be present to know WHICH assignment we are updating.
        // Updating availability without knowing which workspace is ambiguous and dangerous.
        // We resolve from the verified assignment — not raw from provider_slug.
        $assignment = $this->resolveAssignment($specialist, $request->query('provider_slug'))
            ?? $specialist->assignments()->eligible()->where('is_primary', true)->first();

        if (!$assignment) {
            return response()->json(['message' => 'No assignment found'], 404);
        }

        // Set schedule mode to CUSTOM if not already
        if ($assignment->schedule_mode !== 'CUSTOM') {
            $assignment->update(['schedule_mode' => 'CUSTOM']);
        }

        // Replace schedules for this specific assignment only
        \App\Models\AssignmentSchedule::where('assignment_id', $assignment->id)->delete();

        foreach ($validated['availability'] as $day) {
            $isWorking = $day['active'] && !empty($day['start']) && !empty($day['end']);

            \App\Models\AssignmentSchedule::create([
                'assignment_id'  => $assignment->id,
                'day_of_week'    => $day['day'],
                'is_working_day' => $isWorking,
                'start_time'     => $isWorking ? $day['start'] : null,
                'end_time'       => $isWorking ? $day['end'] : null,
                'break_start'    => $day['break_start'] ?? null,
                'break_end'      => $day['break_end'] ?? null,
            ]);
        }

        return response()->json([
            'success'     => true,
            'assignment_id' => $assignment->id,
            'provider_id'   => $assignment->provider_id,
        ]);
    }

    /**
     * Get Provider services for Specialist to attach (Employee/Contractor flow).
     * 
     * The Specialist must have an active assignment with the Provider to view their services.
     */
    public function getProviderServices(string $providerSlug): JsonResponse
    {
        $account    = auth('specialist')->user();
        $specialist = $account->specialist;

        if (!$specialist) {
            return response()->json(['message' => 'Specialist not found'], 404);
        }

        // Resolve the Specialist's active assignment for this provider slug
        $assignment = $this->resolveAssignment($specialist, $providerSlug);

        if (!$assignment) {
            return response()->json(['message' => 'You do not have an active assignment at this workspace.'], 403);
        }

        // Get the provider from the verified assignment
        $provider = $assignment->provider;

        if (!$provider) {
            return response()->json(['message' => 'Provider not found'], 404);
        }

        // Fetch the provider's services
        $services = \App\Models\Service::where('provider_id', $provider->id)
            ->where('active', true)
            ->get();

        return response()->json($services);
    }

    /**
     * Attach an existing Provider service to the Specialist (Employee / Contractor flow).
     * 
     * The Specialist must have an active assignment with the Provider that owns this service.
     */
    public function attachService(Request $request): JsonResponse
    {
        $account    = auth('specialist')->user();
        $specialist = $account->specialist;

        if (!$specialist) {
            return response()->json(['message' => 'Specialist not found'], 404);
        }

        $validated = $request->validate([
            'service_id'  => 'required|uuid|exists:services,id',
            'provider_id' => 'required|uuid|exists:providers,id',
            'skill_level' => 'sometimes|in:beginner,intermediate,expert',
        ]);

        // Guard: Specialist must have an ACTIVE assignment with this Provider.
        $hasAssignment = $specialist->assignments()
            ->where('provider_id', $validated['provider_id'])
            ->eligible()
            ->exists();

        if (!$hasAssignment) {
            return response()->json(['message' => 'You have no active assignment with this Provider.'], 403);
        }

        // Guard: Service must belong to this Provider.
        $service = \App\Models\Service::where('id', $validated['service_id'])
            ->where('provider_id', $validated['provider_id'])
            ->first();

        if (!$service) {
            return response()->json(['message' => 'Service does not belong to this Provider.'], 403);
        }

        // Upsert into specialist_service pivot
        \Illuminate\Support\Facades\DB::table('specialist_service')->updateOrInsert(
            ['specialist_id' => $specialist->id, 'service_id' => $validated['service_id']],
            ['skill_level' => $validated['skill_level'] ?? 'intermediate', 'updated_at' => now(), 'created_at' => now()]
        );

        return response()->json(['message' => 'Service attached successfully.'], 201);
    }

    /**
     * Create a brand new Service under a Provider the Specialist controls (Owner / Manager flow),
     * then auto-attach it to themselves via specialist_service.
     */
    public function createAndAttachService(Request $request): JsonResponse
    {
        $account    = auth('specialist')->user();
        $specialist = $account->specialist;

        if (!$specialist) {
            return response()->json(['message' => 'Specialist not found'], 404);
        }

        $validated = $request->validate([
            'provider_id' => 'required|uuid|exists:providers,id',
            'name'        => 'required|string|max:255',
            'price'       => 'required|numeric|min:0',
            'duration'    => 'required|integer|min:5',
            'category'    => 'nullable|string|max:100',
            'craft_taxonomy_id' => 'nullable|uuid|exists:craft_taxonomy,id',
            'description' => 'nullable|string',
            'image_media_id' => 'nullable|uuid|exists:media,id',
        ]);
        if (!empty($validated['image_media_id'])) {
            app(\App\Services\MediaAuthorizationService::class)->requirePublishedAssignment($validated['image_media_id'],'service');
        }

        // Guard: Specialist must be OWNER or MANAGER of this Provider, or it must be their independent practice.
        $assignment = $specialist->assignments()
            ->where('provider_id', $validated['provider_id'])
            ->eligible()
            ->first();

        $provider = \App\Models\Provider::with('providerType')->find($validated['provider_id']);
        $providerTypeKey = $provider?->providerTypeKey();
        $definition = $providerTypeKey !== null
            ? app(\App\Domain\Provider\ProviderTypeRegistry::class)->for($providerTypeKey)
            : null;
        // Business authority is determined by ProviderUser, not SpecialistAssignment.role
        // For independent specialists, check the canonical Provider Type.
        $isIndependentSpecialist = $definition && $definition->isIndependent;

        if (!$assignment || !$isIndependentSpecialist) {
            return response()->json(['message' => 'Only independent specialists can create services for their Provider.'], 403);
        }

        // Create the service
        $service = \App\Models\Service::create([
            'provider_id' => $validated['provider_id'],
            'name'        => $validated['name'],
            'price'       => $validated['price'],
            'duration'    => $validated['duration'],
            'category'    => $validated['category'] ?? null,
            'craft_taxonomy_id' => $validated['craft_taxonomy_id'] ?? null,
            'description' => $validated['description'] ?? null,
            'image_media_id' => $validated['image_media_id'] ?? null,
            'active'      => true,
        ]);

        // Auto-attach to the Specialist as expert (they created it)
        \Illuminate\Support\Facades\DB::table('specialist_service')->insert([
            'id'            => \Illuminate\Support\Str::uuid(),
            'specialist_id' => $specialist->id,
            'service_id'    => $service->id,
            'skill_level'   => 'expert',
            'is_primary'    => false,
            'created_at'    => now(),
            'updated_at'    => now(),
        ]);

        // Also attach to the Provider's location (if assignment has a location_id)
        if ($assignment->location_id) {
            \Illuminate\Support\Facades\DB::table('location_service')->updateOrInsert(
                ['location_id' => $assignment->location_id, 'service_id' => $service->id],
                ['is_available' => true, 'updated_at' => now(), 'created_at' => now()]
            );
        }

        return response()->json(['message' => 'Service created and attached successfully.', 'service' => $service], 201);
    }

    /**
     * Update a service (only for owners/managers of the provider)
     */
    public function updateService(Request $request, string $serviceId): JsonResponse
    {
        $account = auth('specialist')->user();
        $specialist = $account->specialist;

        if (!$specialist) {
            return response()->json(['message' => 'Specialist not found'], 404);
        }

        $service = \App\Models\Service::find($serviceId);
        if (!$service) {
            return response()->json(['message' => 'Service not found'], 404);
        }

        // Guard: Specialist must be OWNER or MANAGER of this Provider
        $assignment = $specialist->assignments()
            ->where('provider_id', $service->provider_id)
            ->eligible()
            ->first();

        $provider = \App\Models\Provider::with('providerType')->find($service->provider_id);
        $providerTypeKey = $provider?->providerTypeKey();
        $definition = $providerTypeKey !== null
            ? app(\App\Domain\Provider\ProviderTypeRegistry::class)->for($providerTypeKey)
            : null;
        // Business authority is determined by ProviderUser, not SpecialistAssignment.role
        // For independent specialists, check the canonical Provider Type.
        $isIndependentSpecialist = $definition && $definition->isIndependent;

        if (!$assignment || !$isIndependentSpecialist) {
            return response()->json(['message' => 'Only independent specialists can edit services for their Provider.'], 403);
        }

        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'price' => 'sometimes|required|numeric|min:0',
            'duration' => 'sometimes|required|integer|min:5',
            'category' => 'nullable|string|max:100',
            'craft_taxonomy_id' => 'nullable|uuid|exists:craft_taxonomy,id',
            'description' => 'nullable|string',
            'image_media_id' => 'nullable|uuid|exists:media,id',
            'active' => 'sometimes|boolean',
        ]);
        if (!empty($validated['image_media_id'])) {
            app(\App\Services\MediaAuthorizationService::class)->requirePublishedAssignment($validated['image_media_id'],'service');
        }

        $service->update($validated);

        return response()->json(['message' => 'Service updated successfully.', 'service' => $service]);
    }

    /**
     * Create expertise for the authenticated specialist
     */
    public function createExpertise(Request $request): JsonResponse
    {
        $account = auth('specialist')->user();
        $specialist = $account->specialist;

        if (!$specialist) {
            return response()->json(['message' => 'Specialist not found'], 404);
        }

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'skill_level' => 'required|in:beginner,intermediate,advanced,expert',
        ]);

        $expertise = \App\Models\SpecialistExpertise::create([
            'specialist_id' => $specialist->id,
            'name' => $validated['name'],
            'skill_level' => $validated['skill_level'],
        ]);

        return response()->json(['message' => 'Expertise created successfully.', 'expertise' => $expertise], 201);
    }

    /**
     * Update expertise for the authenticated specialist
     */
    public function updateExpertise(Request $request, string $expertiseId): JsonResponse
    {
        $account = auth('specialist')->user();
        $specialist = $account->specialist;

        if (!$specialist) {
            return response()->json(['message' => 'Specialist not found'], 404);
        }

        $expertise = \App\Models\SpecialistExpertise::where('id', $expertiseId)
            ->where('specialist_id', $specialist->id)
            ->first();

        if (!$expertise) {
            return response()->json(['message' => 'Expertise not found'], 404);
        }

        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'skill_level' => 'sometimes|required|in:beginner,intermediate,advanced,expert',
        ]);

        $expertise->update($validated);

        return response()->json(['message' => 'Expertise updated successfully.', 'expertise' => $expertise]);
    }

    /**
     * Check for appointments needing attention (no-show detection)
     * 
     * This endpoint is called periodically by the frontend to detect:
     * - Bookings where scheduled time has passed
     * - No session has been started
     * - Grace period has elapsed (15 minutes after scheduled time)
     * 
     * The backend owns the state transition - frontend only triggers the check.
     * 
     * @param Request $request
     * @return JsonResponse
     */
    public function appointmentsNeedingAttention(Request $request): JsonResponse
    {
        $account = auth('specialist')->user();
        $specialist = $account->specialist;

        if (!$specialist) {
            return response()->json(['message' => 'Specialist not found'], 404);
        }

        // Resolve workspace context
        $assignment = $this->resolveAssignment($specialist, $request->query('provider_slug'));

        // Grace period: 15 minutes after scheduled time
        $gracePeriodMinutes = 15;
        $cutoffTime = now()->subMinutes($gracePeriodMinutes);

        // Query for bookings that should be marked as no-show
        $query = Booking::where('specialist_id', $specialist->id)
            ->whereIn('status', ['confirmed', 'pending'])
            ->where(function ($q) use ($cutoffTime) {
                $q->where(function ($dateQuery) use ($cutoffTime) {
                    // Booking date is in the past
                    $dateQuery->where('date', '<', $cutoffTime->format('Y-m-d'))
                        ->orWhere(function ($timeQuery) use ($cutoffTime) {
                            // Booking date is today but time has passed grace period
                            $timeQuery->where('date', '=', $cutoffTime->format('Y-m-d'))
                                ->where('time', '<=', $cutoffTime->format('H:i'));
                        });
                });
            })
            ->whereDoesntHave('bookingServices', function ($q) {
                // No session has been started
                $q->whereNotNull('started_at');
            });

        // Workspace mode: filter to the provider derived from the verified assignment
        if ($assignment) {
            $query->where('provider_id', $assignment->provider_id);
        }

        $bookingsNeedingAttention = $query->with(['customer', 'location', 'service', 'bookingServices'])->get();

        // Mark these bookings as no-show
        $noShowCount = 0;
        foreach ($bookingsNeedingAttention as $booking) {
            try {
                app(\App\Services\BookingService::class)->transitionStatus(
                    $booking,
                    'no_show',
                    'staff',
                    auth('specialist')->id(),
                    'Marked as no-show by specialist'
                );
                $noShowCount++;
            } catch (\Exception $e) {
                // Log error but continue processing other bookings
                \Log::error('Failed to mark booking as no-show', [
                    'booking_id' => $booking->id,
                    'error' => $e->getMessage()
                ]);
            }
        }

        return response()->json([
            'processed' => $noShowCount,
            'bookings' => $bookingsNeedingAttention,
            'context' => $assignment ? 'workspace' : 'global',
            'provider_id' => $assignment?->provider_id,
        ]);
    }

    /**
     * Delete expertise for the authenticated specialist
     */
    public function deleteExpertise(Request $request, string $expertiseId): JsonResponse
    {
        $account = auth('specialist')->user();
        $specialist = $account->specialist;

        if (!$specialist) {
            return response()->json(['message' => 'Specialist not found'], 404);
        }

        $expertise = \App\Models\SpecialistExpertise::where('id', $expertiseId)
            ->where('specialist_id', $specialist->id)
            ->first();

        if (!$expertise) {
            return response()->json(['message' => 'Expertise not found'], 404);
        }

        $expertise->delete();

        return response()->json(['message' => 'Expertise deleted successfully.']);
    }

    /**
     * Get craft taxonomy for expertise suggestions
     */
    public function getCraftTaxonomy(): JsonResponse
    {
        $taxonomy = \App\Models\CraftTaxonomy::roots()
            ->with(['children' => function ($query) {
                $query->active()->orderBy('sort_order')->with(['children' => function ($q) {
                    $q->active()->orderBy('sort_order');
                }]);
            }])
            ->get()
            ->map(fn ($root) => [
                'id' => $root->id,
                'name' => $root->name,
                'slug' => $root->slug,
                'icon' => $root->icon,
                'children' => $root->children->map(fn ($category) => [
                    'id' => $category->id,
                    'name' => $category->name,
                    'slug' => $category->slug,
                    'children' => $category->children->map(fn ($expertise) => [
                        'id' => $expertise->id,
                        'name' => $expertise->name,
                        'slug' => $expertise->slug,
                    ])->values(),
                ])->values(),
            ])
            ->values();

        return response()->json(['taxonomy' => $taxonomy]);
    }

    /**
     * Create an assessment for a customer
     */
    public function createAssessment(Request $request, string $customerId): JsonResponse
    {
        $account = auth('specialist')->user();
        $specialist = $account->specialist;

        if (!$specialist) {
            return response()->json(['message' => 'Specialist not found'], 404);
        }

        // Verify relationship
        $hasRelationship = $specialist->customers()->where('customers.id', $customerId)->exists();
        if (!$hasRelationship) {
            $hasBooking = Booking::where('specialist_id', $specialist->id)->where('customer_id', $customerId)->exists();
            if (!$hasBooking) {
                return response()->json(['message' => 'Unauthorized customer access'], 403);
            }
        }

        // Force specialist_id from auth, ignore any client input
        $request->merge([
            'customer_id' => $customerId,
            'specialist_id' => $specialist->id,
            'salon_id' => $request->salon_id ?? $specialist->assignments()->first()?->provider_id,
        ]);

        $controller = app(\App\Http\Controllers\SpecialistAssessmentController::class);
        return $controller->createAssessment($request);
    }

    /**
     * Get assessments for a customer
     */
    public function getAssessments(string $customerId): JsonResponse
    {
        $account = auth('specialist')->user();
        $specialist = $account->specialist;

        $assessments = \App\Models\ProfessionalAssessment::where('customer_id', $customerId)
            ->where('specialist_id', $specialist->id)
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json([
            'assessments' => $assessments,
        ]);
    }

    /**
     * Create a note for a customer
     */
    public function createNote(Request $request, string $customerId): JsonResponse
    {
        $account = auth('specialist')->user();
        $specialist = $account->specialist;

        if (!$specialist) {
            return response()->json(['message' => 'Specialist not found'], 404);
        }

        // Verify relationship
        $hasRelationship = $specialist->customers()->where('customers.id', $customerId)->exists();
        if (!$hasRelationship) {
            $hasBooking = Booking::where('specialist_id', $specialist->id)->where('customer_id', $customerId)->exists();
            if (!$hasBooking) {
                return response()->json(['message' => 'Unauthorized customer access'], 403);
            }
        }

        // Force specialist_id and customer_id from auth, ignore any client input
        $request->merge([
            'customer_id' => $customerId,
            'specialist_id' => $specialist->id,
        ]);

        $controller = app(\App\Http\Controllers\SpecialistAssessmentController::class);
        return $controller->createNote($request);
    }

    /**
     * Get notes for a customer
     */
    public function getNotes(string $customerId): JsonResponse
    {
        $account = auth('specialist')->user();
        $specialist = $account->specialist;

        $notes = \App\Models\SpecialistNote::where('customer_id', $customerId)
            ->where('specialist_id', $specialist->id)
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json([
            'notes' => $notes,
        ]);
    }

    /**
     * Update booking status
     */
    public function updateBookingStatus(Request $request, string $bookingId, \App\Services\BookingService $bookingService): JsonResponse
    {
        $account = auth('specialist')->user();
        $specialist = $account->specialist;

        $request->validate([
            'status' => 'required|string|in:confirmed,cancelled,in_progress,completed,no_show',
        ]);

        $booking = Booking::find($bookingId);

        if (!$booking) {
            return response()->json(['message' => 'Booking not found'], 404);
        }

        // Authorization: Identity must match
        if ($booking->specialist_id !== $specialist->id) {
            return response()->json(['message' => 'Unauthorized to update this booking'], 403);
        }

        // Authorization: Specialist must have an ELIGIBLE assignment at this branch
        $assignment = \App\Models\SpecialistAssignment::where('specialist_id', $specialist->id)
            ->where('provider_id', $booking->provider_id);
            
        if ($booking->location_id) {
            $assignment->where('location_id', $booking->location_id);
        }
        
        $assignment = $assignment->eligible()->first();

        if (!$assignment) {
            return response()->json(['message' => 'Unauthorized: No active assignment at this branch'], 403);
        }

        try {
            if ($request->status === 'in_progress') {
                // An appointment only reaches in_progress because a real service
                // session started — route through the canonical SessionService,
                // or reject when there is no eligible service line to begin.
                app(\App\Services\SessionService::class)->startNextScheduledSession($booking, $account);
                $booking = $booking->fresh();
            } else {
                // A specialist-driven transition is a human action and must be
                // attributed to the authenticated specialist, not the system.
                $booking = $bookingService->transitionStatus(
                    $booking,
                    $request->status,
                    'specialist',
                    $account->id,
                );
            }

            return response()->json([
                'message' => 'Booking status updated successfully',
                'booking' => $booking,
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'message' => $e->getMessage()
            ], 422);
        }
    }

    /**
     * Get Journey data for specialist
     */
    public function journey(Request $request): JsonResponse
    {
        $account = auth('specialist')->user();
        $specialist = $account->specialist;

        if (!$specialist) {
            return response()->json(['message' => 'Specialist not found'], 404);
        }

        // Resolve scope with strict validation
        $scopeResolver = new \App\Domain\Journey\Services\JourneyScopeResolver();
        $assignment = null;
        $providerSlug = $request->query('provider_slug');

        if ($providerSlug) {
            $assignment = $scopeResolver->validateAccess($specialist, $providerSlug);

            if (!$assignment) {
                return response()->json(['message' => 'You do not have access to this workplace'], 403);
            }
        }

        // Use facade - controller stays thin
        $journeyService = new \App\Domain\Journey\Services\JourneyQueryService(
            new \App\Domain\Journey\Services\JourneyMetricCalculator(),
            new \App\Domain\Journey\Services\JourneyMetricRepository(),
            $scopeResolver,
            new \App\Domain\Journey\Services\JourneyGoalService(
                new \App\Domain\Journey\Services\JourneyMetricRepository()
            ),
            new \App\Domain\Journey\Services\JourneyMilestoneService(),
            new \App\Domain\Journey\Services\JourneyGrowthOpportunityService(
                new \App\Domain\Journey\Services\GrowthOpportunityEngine()
            )
        );

        $journeyData = $journeyService->getJourney($specialist, $assignment);

        return response()->json($journeyData);
    }

    /**
     * Create a new goal
     */
    public function createGoal(Request $request): JsonResponse
    {
        $account = auth('specialist')->user();
        $specialist = $account->specialist;

        if (!$specialist) {
            return response()->json(['message' => 'Specialist not found'], 404);
        }

        $request->validate([
            'title' => 'required|string|max:255',
            'description' => 'nullable|string',
            'goal_type' => 'required|in:NUMERIC,QUALITATIVE',
            'metric_key' => 'nullable|string',
            'target_value' => 'nullable|numeric',
            'unit' => 'nullable|string',
            'deadline' => 'nullable|date',
            'priority' => 'nullable|in:LOW,MEDIUM,HIGH,URGENT',
            'scope' => 'nullable|in:SPECIALIST,WORKPLACE',
            'provider_slug' => 'nullable|string',
            'milestones' => 'nullable|array',
            'milestones.*.title' => 'required_with:milestones|string',
            'milestones.*.description' => 'nullable|string',
            'milestones.*.criteria' => 'required_with:milestones|string',
            'milestones.*.craft_taxonomy_id' => 'nullable|string',
        ]);

        $scopeResolver = new \App\Domain\Journey\Services\JourneyScopeResolver();
        $assignment = null;

        if ($request->scope === 'WORKPLACE' || $request->provider_slug) {
            $providerSlug = $request->provider_slug;
            $assignment = $scopeResolver->validateAccess($specialist, $providerSlug);

            if (!$assignment) {
                return response()->json(['message' => 'You do not have access to this workplace'], 403);
            }
        }

        $goalService = new \App\Domain\Journey\Services\JourneyGoalService(
            new \App\Domain\Journey\Services\JourneyMetricRepository()
        );

        $goal = $goalService->createGoal($request->all(), $specialist, $assignment);

        return response()->json(['goal' => $goal], 201);
    }

    /**
     * Update a goal
     */
    public function updateGoal(Request $request, string $goalId): JsonResponse
    {
        $account = auth('specialist')->user();
        $specialist = $account->specialist;

        if (!$specialist) {
            return response()->json(['message' => 'Specialist not found'], 404);
        }

        $goal = \App\Models\JourneyGoal::where('id', $goalId)
            ->where('specialist_id', $specialist->id)
            ->first();

        if (!$goal) {
            return response()->json(['message' => 'Goal not found'], 404);
        }

        $request->validate([
            'title' => 'sometimes|string|max:255',
            'description' => 'nullable|string',
            'target_value' => 'nullable|numeric',
            'unit' => 'nullable|string',
            'deadline' => 'nullable|date',
            'priority' => 'nullable|in:LOW,MEDIUM,HIGH,URGENT',
        ]);

        $goal->update($request->only(['title', 'description', 'target_value', 'unit', 'deadline', 'priority']));

        return response()->json(['goal' => $goal]);
    }

    /**
     * Delete a goal
     */
    public function deleteGoal(string $goalId): JsonResponse
    {
        $account = auth('specialist')->user();
        $specialist = $account->specialist;

        if (!$specialist) {
            return response()->json(['message' => 'Specialist not found'], 404);
        }

        $goal = \App\Models\JourneyGoal::where('id', $goalId)
            ->where('specialist_id', $specialist->id)
            ->first();

        if (!$goal) {
            return response()->json(['message' => 'Goal not found'], 404);
        }

        $goal->delete();

        return response()->json(['message' => 'Goal deleted']);
    }

    /**
     * Activate a goal
     */
    public function activateGoal(string $goalId): JsonResponse
    {
        $account = auth('specialist')->user();
        $specialist = $account->specialist;

        if (!$specialist) {
            return response()->json(['message' => 'Specialist not found'], 404);
        }

        $goal = \App\Models\JourneyGoal::where('id', $goalId)
            ->where('specialist_id', $specialist->id)
            ->first();

        if (!$goal) {
            return response()->json(['message' => 'Goal not found'], 404);
        }

        $goalService = new \App\Domain\Journey\Services\JourneyGoalService(
            new \App\Domain\Journey\Services\JourneyMetricRepository()
        );

        $goal = $goalService->activateGoal($goal);

        return response()->json(['goal' => $goal]);
    }

    /**
     * Pause a goal
     */
    public function pauseGoal(string $goalId): JsonResponse
    {
        $account = auth('specialist')->user();
        $specialist = $account->specialist;

        if (!$specialist) {
            return response()->json(['message' => 'Specialist not found'], 404);
        }

        $goal = \App\Models\JourneyGoal::where('id', $goalId)
            ->where('specialist_id', $specialist->id)
            ->first();

        if (!$goal) {
            return response()->json(['message' => 'Goal not found'], 404);
        }

        $goalService = new \App\Domain\Journey\Services\JourneyGoalService(
            new \App\Domain\Journey\Services\JourneyMetricRepository()
        );

        $goal = $goalService->pauseGoal($goal);

        return response()->json(['goal' => $goal]);
    }

    /**
     * Complete a goal
     */
    public function completeGoal(string $goalId): JsonResponse
    {
        $account = auth('specialist')->user();
        $specialist = $account->specialist;

        if (!$specialist) {
            return response()->json(['message' => 'Specialist not found'], 404);
        }

        $goal = \App\Models\JourneyGoal::where('id', $goalId)
            ->where('specialist_id', $specialist->id)
            ->first();

        if (!$goal) {
            return response()->json(['message' => 'Goal not found'], 404);
        }

        $goalService = new \App\Domain\Journey\Services\JourneyGoalService(
            new \App\Domain\Journey\Services\JourneyMetricRepository()
        );

        $goal = $goalService->completeGoal($goal);

        return response()->json(['goal' => $goal]);
    }

    /**
     * Get earnings data for a period.
     *
     * Source of truth: the Earning model (Finance Compensation domain).
     * Never calculate from Booking.price — that ignores the compensation policy.
     * Free-tier specialists receive basic earning totals; Pro adds analytics layers.
     */
    public function getEarnings(Request $request): JsonResponse
    {
        $account = auth('specialist')->user();
        $specialist = $account->specialist;

        if (!$specialist) {
            return response()->json(['message' => 'Specialist not found'], 404);
        }

        $period = $request->query('period', 'today');
        $now = Carbon::now();

        $startDate = match($period) {
            'today' => $now->copy()->startOfDay(),
            'week'  => $now->copy()->startOfWeek(),
            'month' => $now->copy()->startOfMonth(),
            default => $now->copy()->startOfDay(),
        };

        // Query Earning records for this specialist — the canonical financial truth.
        $earnings = \App\Domain\Finance\Compensation\Earning::forCompensatable(
                \App\Models\Specialist::class,
                $specialist->id
            )
            ->active()
            ->where('created_at', '>=', $startDate)
            ->where('created_at', '<=', $now)
            ->with('source', 'policy')
            ->get();

        $totalEarned       = (float) $earnings->sum('gross_amount');
        $totalSettled      = (float) $earnings->whereIn('status', [
            \App\Domain\Finance\Compensation\Earning::STATUS_PAYABLE,
            \App\Domain\Finance\Compensation\Earning::STATUS_PAID,
        ])->sum('gross_amount');
        $outstandingBalance = (float) $earnings->where('status', \App\Domain\Finance\Compensation\Earning::STATUS_EARNED)->sum('gross_amount')
            + (float) $earnings->where('status', \App\Domain\Finance\Compensation\Earning::STATUS_INCLUDED)->sum('gross_amount');

        // Unique clients: count from the source booking relationships
        $clients = $earnings
            ->filter(fn ($e) => $e->source_type === \App\Models\Booking::class)
            ->pluck('source.customer_id')
            ->filter()
            ->unique()
            ->count();

        // Group by location to show the specialist which locations generated what
        $byLocation = $earnings
            ->filter(fn ($e) => $e->source_type === \App\Models\Booking::class && $e->source)
            ->groupBy(fn ($e) => $e->source->location_id)
            ->map(function ($group, $locationId) {
                return [
                    'location_id' => $locationId,
                    'clients'  => $group
                        ->pluck('source.customer_id')
                        ->filter()
                        ->unique()
                        ->count(),
                    'revenue'  => (float) $group->sum('gross_amount'),
                ];
            })
            ->values();

        return response()->json([
            'total_earned'       => $totalEarned,
            'total_settled'      => $totalSettled,
            'outstanding_balance'=> $outstandingBalance,
            'clients'            => $clients,
            'by_location'        => $byLocation,
        ]);
    }

    /**
     * Get goal details
     */
    public function getGoal(string $goalId): JsonResponse
    {
        $account = auth('specialist')->user();
        $specialist = $account->specialist;

        if (!$specialist) {
            return response()->json(['message' => 'Specialist not found'], 404);
        }

        $goal = \App\Models\JourneyGoal::where('id', $goalId)
            ->where('specialist_id', $specialist->id)
            ->with('milestones')
            ->first();

        if (!$goal) {
            return response()->json(['message' => 'Goal not found'], 404);
        }

        return response()->json(['goal' => $goal]);
    }

    /**
     * Get specialist capabilities summary
     */
    public function capabilities(): JsonResponse
    {
        $account = auth('specialist')->user();
        $specialist = $account->specialist;

        if (!$specialist) {
            return response()->json(['message' => 'Specialist not found'], 404);
        }

        $capabilities = $this->capabilityResolver->getCapabilitiesSummary($specialist->id);

        return response()->json($capabilities);
    }

    /**
     * Return Specialist subscription status, capabilities, available plans,
     * configured manual payment methods, and any current open invoice.
     */
    public function plans(
        \App\Services\SpecialistSubscriptionService $subscriptionService,
        \App\Services\SpecialistBillingService $billingService,
        \App\Services\Payments\PlatformPaymentService $platformPaymentService
    ): JsonResponse {
        $account = auth('specialist')->user();
        $specialist = $account->specialist;

        if (!$specialist) {
            return response()->json(['message' => 'Specialist not found'], 404);
        }

        // Backend-authoritative gateway availability: channels are only ever
        // advertised when the shared Flutterwave provider is configured.
        $gatewayAvailable = $platformPaymentService->isFlutterwaveAvailable();
        $gatewayChannels = $gatewayAvailable ? $platformPaymentService->getGatewayChannels('UGX') : [];
        $gatewayAvailable = $gatewayAvailable && count($gatewayChannels) > 0;

        $capabilities = $this->capabilityResolver->getCapabilitiesSummary($specialist->id);
        $plans = $subscriptionService->getAvailablePlans()->map(function ($plan) {
            $monthly = (float) ($plan->monthly_price ?? 0);
            $yearly = (float) ($plan->yearly_price ?? 0);
            $pricingConfigured = $monthly > 0 || $yearly > 0;

            return [
                'id'                 => $plan->id,
                'name'               => $plan->name,
                'slug'               => $plan->slug,
                'description'        => $plan->description,
                'currency'           => $plan->currency ?? 'UGX',
                'monthly_price'      => $pricingConfigured ? $monthly : null,
                'yearly_price'       => $pricingConfigured ? $yearly : null,
                'pricing_configured' => $pricingConfigured,
                'features'           => is_string($plan->features)
                    ? json_decode($plan->features, true)
                    : ($plan->features ?? []),
            ];
        })->values();

        $paymentMethods = $billingService->getCustomerPaymentMethods('UGX');
        $paymentAvailable = $paymentMethods->isNotEmpty();

        return response()->json([
            'capabilities'      => $capabilities,
            'plans'             => $plans,
            'payment_available' => $paymentAvailable,
            'gateway_available' => $gatewayAvailable,
            'gateway_channels'  => $gatewayChannels,
            'payment_notice'    => ($paymentAvailable || $gatewayAvailable)
                ? null
                : 'Manual deposit payment methods are pending platform configuration.',
            'payment_methods'   => $paymentMethods->all(),
            'open_invoice'      => $billingService->getOpenInvoice($specialist),
        ]);
    }

    /**
     * Customer-safe manual deposit payment methods for Specialists, plus the
     * backend-authoritative Flutterwave gateway channel discovery.
     */
    public function paymentMethods(
        \App\Services\SpecialistBillingService $billingService,
        \App\Services\Payments\PlatformPaymentService $platformPaymentService
    ): JsonResponse {
        $methods = $billingService->getCustomerPaymentMethods('UGX');

        $gatewayAvailable = $platformPaymentService->isFlutterwaveAvailable();
        $gatewayChannels = $gatewayAvailable ? $platformPaymentService->getGatewayChannels('UGX') : [];
        $gatewayAvailable = $gatewayAvailable && count($gatewayChannels) > 0;

        return response()->json([
            'payment_available' => $methods->isNotEmpty(),
            'payment_methods'   => $methods->all(),
            'gateway_available' => $gatewayAvailable,
            'gateway_channels'  => $gatewayChannels,
        ]);
    }

    /**
     * Prepare or retrieve a checkout invoice for any Specialist purchase flow.
     */
    public function checkout(
        Request $request,
        \App\Services\SpecialistBillingService $billingService
    ): JsonResponse {
        $account = auth('specialist')->user();
        $specialist = $account->specialist;

        if (!$specialist) {
            return response()->json(['message' => 'Specialist not found'], 404);
        }

        $validated = $request->validate([
            'plan_id'       => 'required|uuid|exists:plans,id',
            'billing_cycle' => 'required|in:monthly,yearly',
            'intent'        => 'nullable|in:renewal,upgrade,cycle_change,reactivation,initial_paid,trial_conversion',
        ]);

        try {
            $result = $billingService->prepareCheckout(
                $specialist,
                $validated['plan_id'],
                $validated['billing_cycle'],
                $validated['intent'] ?? null
            );

            return response()->json($result, ($result['existing'] ?? false) ? 200 : 201);
        } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }
    }

    /**
     * Initialize a Flutterwave gateway charge for the Specialist's own open
     * invoice (initial paid / trial conversion / upgrade / cycle change /
     * renewal / reactivation / scheduled-downgrade renewal).
     *
     * Server-authoritative: amount, currency, purpose and ownership come from
     * the stored invoice — never from the request. Reused across channel
     * switches and resume (SAME invoice, fresh gateway reference). Reuses an
     * eligible open invoice and NEVER activates paid access on initialization.
     */
    public function gatewayCheckout(
        Request $request,
        string $invoiceId,
        \App\Services\Payments\SpecialistGatewayCheckoutService $gatewayService
    ): JsonResponse {
        $account = auth('specialist')->user();
        $specialist = $account->specialist;

        if (!$specialist) {
            return response()->json(['message' => 'Specialist not found'], 404);
        }

        $validated = $request->validate([
            'gateway_channel' => 'required|in:mtn_momo,airtel_money',
            'customer_phone'  => 'nullable|string|max:20',
        ]);

        $phone = trim((string) ($validated['customer_phone'] ?? ''));

        try {
            $result = $gatewayService->initializeCheckout(
                $specialist,
                $invoiceId,
                $validated['gateway_channel'],
                $phone !== '' ? $phone : ($specialist->phone ?? $account->phone ?? null),
                $specialist->name ?? $account->name ?? null,
                $account->email ?? null
            );

            return response()->json($result, 201);
        } catch (\Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }
    }

    /**
     * Server-side verification of a Specialist gateway payment — the ONLY
     * path that can activate a paid Specialist subscription from the portal.
     * A redirect or a success query parameter is never treated as proof.
     *
     * The authoritative reference is resolved from the Specialist's own stored
     * invoice association; a client-supplied reference is only accepted when
     * it matches that stored association.
     */
    public function verifyGatewayPayment(
        Request $request,
        \App\Services\Payments\SpecialistGatewayCheckoutService $gatewayService
    ): JsonResponse {
        $account = auth('specialist')->user();
        $specialist = $account->specialist;

        if (!$specialist) {
            return response()->json(['message' => 'Specialist not found'], 404);
        }

        $validated = $request->validate([
            'reference' => 'nullable|string|max:100',
        ]);

        $reference = trim((string) ($validated['reference'] ?? ''));

        if ($reference !== '') {
            $owned = \App\Models\SpecialistInvoice::where('specialist_id', $specialist->id)
                ->where(function ($q) use ($reference) {
                    $q->where('metadata->payment_reference', $reference)
                        ->orWhere('metadata->provider_reference', $reference);
                })
                ->exists();

            if (!$owned) {
                return response()->json([
                    'success' => false,
                    'message' => 'This payment reference does not belong to your Specialist account.',
                ], 403);
            }
        } else {
            $latest = \App\Models\SpecialistInvoice::where('specialist_id', $specialist->id)
                ->whereNotNull('metadata->payment_reference')
                ->latest('created_at')
                ->first();

            $reference = (string) ($latest->metadata['payment_reference'] ?? '');

            if ($reference === '') {
                return response()->json([
                    'success' => false,
                    'message' => 'No gateway payment found for this Specialist account.',
                ], 404);
            }
        }

        try {
            $result = $gatewayService->verifyPayment($reference, $specialist->id);

            return response()->json($result);
        } catch (\Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 403);
        } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 409);
        } catch (\Exception $e) {
            \Log::error('Specialist gateway payment verification failed', [
                'error'     => $e->getMessage(),
                'reference' => $reference,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Payment verification failed: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * The Specialist's resumable unpaid gateway checkout, if one exists.
     *
     * The backend — not browser storage — is the source of truth for an
     * interrupted checkout, so recovery works after a refresh, a closed tab or
     * cleared browser data.
     */
    public function pendingGatewayCheckout(): JsonResponse
    {
        $account = auth('specialist')->user();
        $specialist = $account->specialist;

        if (!$specialist) {
            return response()->json(['message' => 'Specialist not found'], 404);
        }

        $invoice = \App\Models\SpecialistInvoice::where('specialist_id', $specialist->id)
            ->where('status', \App\Models\SpecialistInvoice::STATUS_AWAITING_PAYMENT)
            ->whereNotNull('metadata->payment_reference')
            ->latest('created_at')
            ->first();

        if (!$invoice) {
            return response()->json([
                'has_pending_checkout' => false,
                'checkout'             => null,
            ]);
        }

        return response()->json([
            'has_pending_checkout' => true,
            'checkout'             => [
                'plan'            => $invoice->plan ? [
                    'id'   => $invoice->plan->id,
                    'name' => $invoice->plan->name,
                    'slug' => $invoice->plan->slug,
                ] : null,
                'billing_cycle'   => $invoice->billing_cycle,
                'amount'          => (float) $invoice->total,
                'currency'        => $invoice->currency,
                'specialist_id'   => $specialist->id,
                'invoice_id'      => $invoice->id,
                'invoice_number'  => $invoice->invoice_number,
                'reference'       => $invoice->metadata['payment_reference'] ?? null,
                'payment_link'    => $invoice->metadata['payment_link'] ?? null,
                'gateway_channel' => $invoice->metadata['gateway_channel'] ?? null,
            ],
        ]);
    }

    /**
     * List Specialist invoices & manual deposit attempts.
     */
    public function invoices(\App\Services\SpecialistBillingService $billingService): JsonResponse
    {
        $account = auth('specialist')->user();
        $specialist = $account->specialist;

        if (!$specialist) {
            return response()->json(['message' => 'Specialist not found'], 404);
        }

        return response()->json([
            'invoices' => $billingService->listInvoices($specialist),
        ]);
    }

    /**
     * Get a single Specialist invoice with ownership enforcement.
     */
    public function invoice(string $invoiceId, \App\Services\SpecialistBillingService $billingService): JsonResponse
    {
        $account = auth('specialist')->user();
        $specialist = $account->specialist;

        if (!$specialist) {
            return response()->json(['message' => 'Specialist not found'], 404);
        }

        try {
            return response()->json([
                'invoice' => $billingService->getInvoiceForSpecialist($specialist, $invoiceId),
            ]);
        } catch (\Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }
    }

    /**
     * Submit manual deposit transaction details & optional private proof for verification.
     */
    public function submitManualDeposit(
        Request $request,
        string $invoiceId,
        \App\Services\SpecialistBillingService $billingService
    ): JsonResponse {
        $account = auth('specialist')->user();
        $specialist = $account->specialist;

        if (!$specialist) {
            return response()->json(['message' => 'Specialist not found'], 404);
        }

        $validated = $request->validate([
            'payment_method_id'  => 'required|uuid|exists:platform_payment_methods,id',
            'payer_name'         => 'required|string|max:120',
            'external_reference' => 'required|string|min:4|max:120',
            'payer_contact'      => 'nullable|string|max:50',
            'customer_notes'     => 'nullable|string|max:1000',
            'proof'              => 'nullable|file|mimes:jpg,jpeg,png,pdf|max:5120',
        ]);

        try {
            $result = $billingService->submitManualDeposit(
                $specialist,
                $invoiceId,
                $validated,
                $request->file('proof')
            );

            return response()->json($result, 201);
        } catch (\Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }
    }

    /**
     * Cancel an unpaid Specialist invoice (rejected if payment is awaiting verification).
     */
    public function cancelInvoice(
        string $invoiceId,
        \App\Services\SpecialistBillingService $billingService
    ): JsonResponse {
        $account = auth('specialist')->user();
        $specialist = $account->specialist;

        if (!$specialist) {
            return response()->json(['message' => 'Specialist not found'], 404);
        }

        try {
            return response()->json([
                'message' => 'Invoice cancelled.',
                'invoice' => $billingService->cancelInvoice($specialist, $invoiceId),
            ]);
        } catch (\Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }
    }

    /**
     * Stream an authorized private proof-of-payment file for a Specialist payment.
     */
    public function downloadPaymentProof(
        string $paymentId,
        \App\Services\SpecialistBillingService $billingService
    ) {
        $account = auth('specialist')->user();
        $specialist = $account->specialist;

        if (!$specialist) {
            return response()->json(['message' => 'Specialist not found'], 404);
        }

        try {
            return $billingService->streamPaymentProof($specialist, $paymentId);
        } catch (\Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }
    }

    /**
     * Request a Specialist plan transition (never upgrades without verified payment).
     */
    public function requestPlanChange(
        Request $request,
        \App\Services\SpecialistSubscriptionService $subscriptionService
    ): JsonResponse {
        $account = auth('specialist')->user();
        $specialist = $account->specialist;

        if (!$specialist) {
            return response()->json(['message' => 'Specialist not found'], 404);
        }

        $validated = $request->validate([
            'plan_id'       => 'required|uuid|exists:plans,id',
            'billing_cycle' => 'nullable|in:monthly,yearly',
        ]);

        try {
            $result = $subscriptionService->requestPlanChange(
                $specialist,
                $validated['plan_id'],
                $validated['billing_cycle'] ?? null
            );
        } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        if ($result['action'] === 'payment_required') {
            return response()->json([
                'message'          => 'Verified payment is required before activating the selected Specialist package.',
                'payment_required' => true,
                'subscription'     => $result['subscription'],
                'invoice'          => $result['invoice'] ?? null,
                'target_plan'      => $result['target_plan'],
                'billing_cycle'    => $result['billing_cycle'],
                'payable_amount'   => $result['payable_amount'],
                'currency'         => $result['currency'],
                'prorated'         => $result['prorated'],
            ], 202);
        }

        if ($result['action'] === 'downgrade_cancelled') {
            return response()->json([
                'action'              => 'downgrade_cancelled',
                'message'             => 'Scheduled downgrade cancelled. Your current plan remains active.',
                'payment_required'    => false,
                'downgrade_scheduled' => false,
                'effective_at'        => null,
                'subscription'        => $result['subscription'],
            ]);
        }

        return response()->json([
            'action'              => $result['action'],
            'message'             => 'Downgrade scheduled for the end of your current billing period.',
            'payment_required'    => false,
            'downgrade_scheduled' => true,
            'effective_at'        => $result['effective_at'],
            'subscription'        => $result['subscription'],
        ]);
    }
}
