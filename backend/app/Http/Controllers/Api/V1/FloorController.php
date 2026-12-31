<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\BookingActivity;
use App\Models\BookingService as BookingServiceModel;
use App\Services\BookingConflictService;
use App\Services\BookingService;
use App\Services\EmployeeWorkScope;
use App\Services\ProviderUserAuthorityService;
use App\Services\SequentialBooking;
use App\Services\SessionService;
use App\Services\SlotRecoveryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * FloorController — Operational salon floor lifecycle
 *
 * This controller owns the operational layer of the booking journey:
 *   confirmed → arrived → waiting → in_progress → completed → payment
 *
 * It is intentionally separate from BookingController (reservation management)
 * and SessionController (treatment timer). Each controller has one domain.
 *
 * All endpoints here require auth:sanctum (staff/provider session).
 */
class FloorController extends Controller
{
    public function __construct(
        private BookingService $bookingService,
        private SessionService $sessionService,
        private \App\Services\SpecialistBreakService $specialistBreakService,
        private SlotRecoveryService $slotRecoveryService
    ) {}

    /**
     * Whether the given booking belongs to the caller's provider context.
     * Prevents cross-tenant operational mutations through booking routes.
     */
    private function bookingBelongsToProvider(Request $request, Booking $booking): bool
    {
        $providerId = $request->attributes->get('provider_id');

        if (!$providerId || !app(ProviderUserAuthorityService::class)->userCanPerformAction(
            $providerId, $request->user()?->id, 'operate_floor', $request->attributes->get('location_id'),
        )) {
            return false;
        }

        if ($providerId === null || $booking->provider_id !== $providerId) {
            return false;
        }

        if ($request->attributes->get('location_id')
            && $request->attributes->get('location_id') !== $booking->location_id) {
            return false;
        }

        // Ordinary employees (any role outside owner/manager/receptionist,
        // fail closed) may only run floor actions on their OWN assigned work.
        // A booking here is attributed by `specialist_id` (the assignment flow
        // does not populate `staff_id`), so ownership is resolved through the
        // shared EmployeeWorkScope — the same mechanism used by the booking
        // list/detail and the personal records.
        $scope = EmployeeWorkScope::forProvider($providerId, auth()->id());

        if ($scope->isOrdinaryEmployee()) {
            return $scope->ownsBooking($booking);
        }

        return true;
    }

    /**
     * POST /bookings/{booking}/arrive
     *
     * Mark a confirmed booking as arrived.
     * Records arrived_at timestamp and transitions status → arrived.
     * If booking is in needs_resolution state, uses resolution layer for late arrival.
     */
    public function arrive(Request $request, Booking $booking): JsonResponse
    {
        if (!$this->bookingBelongsToProvider($request, $booking)) {
            return response()->json(['message' => 'Booking not found'], 404);
        }

        try {
            $actor = $request->user();

            // If booking is in needs_resolution state, use resolveBooking for late arrival
            if ($booking->operational_state === 'needs_resolution') {
                $updated = $this->bookingService->resolveBooking(
                    $booking,
                    'CUSTOMER_ARRIVED',
                    'CUSTOMER_ARRIVED_LATE',
                    'staff',
                    $actor->id,
                    ['notes' => 'Customer arrived after grace period expired']
                );

                return response()->json([
                    'booking'    => $updated->load(['location', 'customer', 'specialist', 'service', 'bookingServices', 'resolution']),
                    'message'    => 'Customer arrived late and booking resolved.',
                    'arrived_at' => $updated->arrived_at,
                ]);
            }

            // Regular arrival for bookings not in needs_resolution
            $updated = $this->bookingService->transitionStatus(
                $booking,
                'arrived',
                'staff',
                $actor->id,
                'Client marked as arrived by staff'
            );

            return response()->json([
                'booking'    => $updated->load(['location', 'customer', 'specialist', 'service', 'bookingServices']),
                'message'    => 'Client marked as arrived.',
                'arrived_at' => $updated->arrived_at,
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'errors'  => $e->errors(),
            ], 422);
        }
    }

    /**
     * POST /bookings/{booking}/wait
     *
     * Place an arrived client in the waiting queue.
     * Records waiting_since and optionally sets queue_position.
     */
    public function wait(Request $request, Booking $booking): JsonResponse
    {
        if (!$this->bookingBelongsToProvider($request, $booking)) {
            return response()->json(['message' => 'Booking not found'], 404);
        }

        $validated = $request->validate([
            'queue_position' => 'nullable|integer|min:1',
        ]);

        try {
            $actor = $request->user();
            $updated = $this->bookingService->transitionStatus(
                $booking,
                'waiting',
                'staff',
                $actor->id,
                'Client placed in waiting queue by staff'
            );

            if (!empty($validated['queue_position'])) {
                $updated->update(['queue_position' => $validated['queue_position']]);
                $updated = $updated->fresh();
            }

            return response()->json([
                'booking'       => $updated->load(['location', 'customer', 'specialist', 'service']),
                'message'       => 'Client placed in waiting queue.',
                'waiting_since' => $updated->waiting_since,
                'queue_position'=> $updated->queue_position,
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'errors'  => $e->errors(),
            ], 422);
        }
    }

    /**
     * POST /bookings/{booking}/services/{bookingServiceId}/start
     *
     * Start a service session from the salon floor.
     */
    public function startSession(Request $request, Booking $booking, string $bookingServiceId): JsonResponse
    {
        if (!$this->bookingBelongsToProvider($request, $booking)) {
            return response()->json(['message' => 'Booking not found'], 404);
        }

        $bookingService = BookingServiceModel::with(['booking', 'booking.location', 'service'])
            ->where('booking_id', $booking->id)
            ->findOrFail($bookingServiceId);

        try {
            $actor = $request->user();
            $updatedBookingService = $this->sessionService->startSession($bookingService, $actor);
            
            return response()->json([
                'booking_service' => new \App\Http\Resources\BookingServiceResource($updatedBookingService->load(['booking', 'booking.location', 'service'])),
                'message'         => 'Service session started.',
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'errors'  => $e->errors(),
            ], 422);
        }
    }

    /**
     * POST /bookings/{booking}/services/{bookingServiceId}/complete
     *
     * Complete a service session from the salon floor.
     */
    public function completeSession(Request $request, Booking $booking, string $bookingServiceId): JsonResponse
    {
        if (!$this->bookingBelongsToProvider($request, $booking)) {
            return response()->json(['message' => 'Booking not found'], 404);
        }

        $bookingService = BookingServiceModel::with(['booking', 'booking.location', 'service'])
            ->where('booking_id', $booking->id)
            ->findOrFail($bookingServiceId);

        try {
            $actor = $request->user();
            $updatedBookingService = $this->sessionService->completeSession($bookingService, $actor);
            
            return response()->json([
                'booking_service' => new \App\Http\Resources\BookingServiceResource($updatedBookingService->load(['booking', 'booking.location', 'service'])),
                'message'         => 'Service session completed.',
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'errors'  => $e->errors(),
            ], 422);
        }
    }

    /**
     * POST /bookings/{booking}/services/{bookingServiceId}/end-early
     *
     * End an in-progress service session early (employee self-execution or
     * manager intervention). A reason is mandatory; authorization is delegated
     * to SessionService, which validates the active Specialist Assignment,
     * provider, location and ownership of the assigned session.
     */
    public function endSessionEarly(Request $request, Booking $booking, string $bookingServiceId): JsonResponse
    {
        if (!$this->bookingBelongsToProvider($request, $booking)) {
            return response()->json(['message' => 'Booking not found'], 404);
        }

        $validated = $request->validate([
            'reason' => 'required|string|min:3|max:500',
        ]);

        $bookingService = BookingServiceModel::with(['booking', 'booking.location', 'service'])
            ->where('booking_id', $booking->id)
            ->findOrFail($bookingServiceId);

        try {
            $actor = $request->user();
            $updatedBookingService = $this->sessionService->endSessionEarly($bookingService, $actor, $validated['reason']);

            return response()->json([
                'booking_service' => new \App\Http\Resources\BookingServiceResource($updatedBookingService->load(['booking', 'booking.location', 'service'])),
                'message'         => 'Service session ended early.',
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'errors'  => $e->errors(),
            ], 422);
        }
    }

    /**
     * POST /bookings/{booking}/services/{bookingServiceId}/expected-finish
     *
     * FLOW-01 — revise the expected finish of an active service session
     * (Dynamic Service Occupancy). Accepts either an absolute
     * `expected_finish_at` or a relative `add_minutes` increment whose base
     * is resolved inside the authoritative session transaction.
     *
     * The revision never restarts the session, never changes the actual
     * start, the original reservation, prices or payments, and never
     * modifies any other appointment. Affected reservations are returned as
     * structured conflict information within the caller's authorized scope.
     */
    public function reviseExpectedFinish(Request $request, Booking $booking, string $bookingServiceId): JsonResponse
    {
        if (!$this->bookingBelongsToProvider($request, $booking)) {
            return response()->json(['message' => 'Booking not found'], 404);
        }

        $validated = $request->validate([
            'expected_finish_at' => 'nullable|required_without:add_minutes|date',
            'add_minutes'        => 'nullable|required_without:expected_finish_at|integer|min:1|max:480',
            'reason'             => 'nullable|string|min:3|max:500',
        ]);

        if (isset($validated['expected_finish_at']) && isset($validated['add_minutes'])) {
            return response()->json([
                'message' => 'Provide either expected_finish_at or add_minutes, not both.',
                'errors'  => [
                    'expected_finish_at' => ['Provide either expected_finish_at or add_minutes, not both.'],
                ],
            ], 422);
        }

        $bookingService = BookingServiceModel::with(['booking', 'booking.location', 'service'])
            ->where('booking_id', $booking->id)
            ->findOrFail($bookingServiceId);

        try {
            $actor = $request->user();

            $scope = [
                'provider_id' => $request->attributes->get('provider_id') ?? $booking->provider_id,
                'location_id' => $request->attributes->get('location_id'),
            ];

            $result = isset($validated['add_minutes'])
                ? $this->sessionService->addMinutesToExpectedFinish(
                    $bookingService,
                    $actor,
                    (int) $validated['add_minutes'],
                    $validated['reason'] ?? null,
                    $scope
                )
                : $this->sessionService->reviseExpectedFinish(
                    $bookingService,
                    $actor,
                    \Carbon\Carbon::parse($validated['expected_finish_at']),
                    $validated['reason'] ?? null,
                    $scope
                );

            return response()->json([
                'booking_service' => new \App\Http\Resources\BookingServiceResource(
                    $result['booking_service']->load(['booking', 'booking.location', 'service'])
                ),
                'conflicts' => $result['conflicts'],
                'revised'   => $result['revised'],
                'message'   => $result['revised']
                    ? 'Expected finish revised.'
                    : 'Expected finish already set to that time.',
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'errors'  => $e->errors(),
            ], 422);
        }
    }

    /**
     * POST /specialists/{specialist}/breaks
     */
    public function startBreak(Request $request, \App\Models\Specialist $specialist): JsonResponse
    {
        $validated = $request->validate([
            'duration_minutes' => 'required|integer|min:1|max:480',
            'location_id'      => 'nullable|uuid'
        ]);

        try {
            $actor = $request->user();
            $providerId = $request->attributes->get('provider_id');
            $break = $this->specialistBreakService->startBreak(
                $specialist,
                $actor,
                $validated['duration_minutes'],
                $providerId,
                $validated['location_id'] ?? $request->attributes->get('location_id')
            );

            return response()->json([
                'break'   => $break,
                'message' => 'Specialist break started.',
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'errors'  => $e->errors(),
            ], 422);
        }
    }

    /**
     * POST /specialists/{specialist}/breaks/end
     */
    public function endBreak(Request $request, \App\Models\Specialist $specialist): JsonResponse
    {
        try {
            $actor = $request->user();
            $providerId = $request->attributes->get('provider_id');
            $locationId = $request->attributes->get('location_id') ?? $request->input('location_id');
            $break = $this->specialistBreakService->endBreak($specialist, $actor, $providerId, $locationId);

            return response()->json([
                'break'   => $break,
                'message' => 'Specialist break ended.',
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'errors'  => $e->errors(),
            ], 422);
        }
    }

    /**
     * GET /floor/queue
     *
     * Returns the live operational queue for a location:
     * all bookings in arrived or waiting state, ordered by arrival/wait time.
     * Used by the receptionist floor view.
     */
    public function queue(Request $request): JsonResponse
    {
        $locationId = $request->attributes->get('location_id');
        $providerId = $request->attributes->get('provider_id');
        abort_unless($providerId && app(ProviderUserAuthorityService::class)->userCanPerformAction(
            $providerId, $request->user()?->id, 'operate_floor', $locationId,
        ), 403);

        $query = Booking::with(['customer', 'specialist', 'service', 'bookingServices.service'])
            ->whereIn('status', ['arrived', 'waiting'])
            ->whereDate('date', now()->toDateString());

        if ($locationId) {
            $query->where('location_id', $locationId);
        } elseif ($providerId) {
            $query->where('provider_id', $providerId);
        } else {
            return response()->json(['message' => 'No location context.'], 400);
        }

        EmployeeWorkScope::forProvider($providerId, $request->user()?->id)->applyToBookingsQuery($query);

        $queue = $query
            ->orderByRaw("CASE WHEN status = 'waiting' THEN 1 ELSE 2 END") // waiting first
            ->orderBy('arrived_at', 'asc')
            ->get()
            ->map(fn($b) => $this->formatQueueItem($b));

        return response()->json([
            'date'  => now()->toDateString(),
            'count' => $queue->count(),
            'queue' => $queue,
        ]);
    }

    /**
     * GET /floor/live
     *
     * Returns all in-progress sessions at this location today.
     * Used by the specialist floor view to see who is being served.
     */
    public function live(Request $request): JsonResponse
    {
        $locationId = $request->attributes->get('location_id');
        $providerId = $request->attributes->get('provider_id');
        abort_unless($providerId && app(ProviderUserAuthorityService::class)->userCanPerformAction(
            $providerId, $request->user()?->id, 'operate_floor', $locationId,
        ), 403);

        $query = Booking::with(['customer', 'specialist', 'service', 'bookingServices.service'])
            ->where('status', 'in_progress')
            ->whereDate('date', now()->toDateString());

        if ($locationId) {
            $query->where('location_id', $locationId);
        } elseif ($providerId) {
            $query->where('provider_id', $providerId);
        } else {
            return response()->json(['message' => 'No location context.'], 400);
        }

        EmployeeWorkScope::forProvider($providerId, $request->user()?->id)->applyToBookingsQuery($query);

        $sessions = $query->get()->map(fn($b) => $this->formatLiveSession($b));

        return response()->json([
            'date'     => now()->toDateString(),
            'count'    => $sessions->count(),
            'sessions' => $sessions,
        ]);
    }

    /**
     * GET /floor/snapshot
     *
     * Complete floor view: confirmed (upcoming today), arrived, waiting, in_progress.
     * This is the single endpoint the dashboard should call on load.
     */
    public function snapshot(Request $request): JsonResponse
    {
        $locationId = $request->attributes->get('location_id');
        $providerId = $request->attributes->get('provider_id');
        abort_unless($providerId && app(ProviderUserAuthorityService::class)->userCanPerformAction(
            $providerId, $request->user()?->id, 'operate_floor', $locationId,
        ), 403);

        $employeeScope = EmployeeWorkScope::forProvider($providerId, $request->user()?->id);

        $baseQuery = fn() => $employeeScope->applyToBookingsQuery(Booking::with(['customer', 'specialist', 'service', 'bookingServices.service'])
            ->whereDate('date', now()->toDateString())
            ->when($locationId, fn($q) => $q->where('location_id', $locationId))
            ->when(!$locationId && $providerId, fn($q) => $q->where('provider_id', $providerId)));

        $confirmed  = (clone $baseQuery())->where('status', 'confirmed')->orderBy('time')->get();
        $arrived    = (clone $baseQuery())->where('status', 'arrived')->orderBy('arrived_at')->get();
        $waiting    = (clone $baseQuery())->where('status', 'waiting')->orderBy('waiting_since')->get();
        $inProgress = (clone $baseQuery())->where('status', 'in_progress')->get();

        // Professional floor state for every specialist visible in this snapshot,
        // including specialists that have no row of their own (available / on break).
        $specialistIds = $confirmed->concat($arrived)->concat($waiting)->concat($inProgress)
            ->pluck('specialist.id')->filter()->unique()->values();

        if ($providerId) {
            $assignments = \App\Models\SpecialistAssignment::eligible()
                    ->where('provider_id', $providerId)
                    ->when($locationId, fn($q) => $q->where(
                        fn($b) => $b->whereNull('location_id')->orWhere('location_id', $locationId)
                    ))
                    ->pluck('specialist_id');
            if ($employeeScope->isOrdinaryEmployee()) {
                $assignments = $assignments->intersect($employeeScope->ownSpecialistIds());
            }
            $specialistIds = $specialistIds->merge($assignments)->unique()->values();
        }

        $specialists = $specialistIds->map(fn($id) => [
            'id'          => $id,
            'floor_state' => $this->getSpecialistFloorState($id),
        ])->values();

        return response()->json([
            'date' => now()->toDateString(),
            'snapshot' => [
                'confirmed'   => $confirmed->map(fn($b) => $this->formatQueueItem($b)),
                'arrived'     => $arrived->map(fn($b) => $this->formatQueueItem($b)),
                'waiting'     => $waiting->map(fn($b) => $this->formatQueueItem($b)),
                'in_progress' => $inProgress->map(fn($b) => $this->formatLiveSession($b)),
            ],
            'counts' => [
                'confirmed'   => $confirmed->count(),
                'arrived'     => $arrived->count(),
                'waiting'     => $waiting->count(),
                'in_progress' => $inProgress->count(),
            ],
            // Additive: specialist floor state (BUSY / ON_BREAK / AVAILABLE).
            'specialists' => $specialists,
            // Assisted slot recovery recommendations derived from released
            // capacity + current waiting queue (read-only; no auto offers).
            'recovery' => $providerId
                ? $this->slotRecoveryService->recommendations($providerId, $locationId)
                : [],
        ]);
    }

    /**
     * POST /floor/recovery/{recommendation}/assign
     *
     * Assign the recommended waiting customer to the released slot using the
     * existing sequential-booking move pipeline (no duplicate booking).
     */
    public function assignRecovery(Request $request, string $recommendation): JsonResponse
    {
        $providerId = $request->attributes->get('provider_id');
        $locationId = $request->attributes->get('location_id');

        if (!$this->canOperateRecovery($request)) {
            return response()->json(['message' => 'You do not have permission to operate the floor.'], 403);
        }

        try {
            $booking = DB::transaction(function () use ($recommendation, $providerId, $locationId) {
                $current = $this->slotRecoveryService->findRecommendation($recommendation, $providerId, $locationId);
                if (!$current) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'recovery' => 'This recovery recommendation is no longer available.',
                    ]);
                }

                app(BookingConflictService::class)->acquireSpecialistLock($current['specialist']['id'], $providerId);

                $candidate = Booking::where('provider_id', $providerId)
                    ->lockForUpdate()
                    ->findOrFail($current['candidate_booking_id']);

                // Revalidate after acquiring the lock (availability, queue
                // eligibility, conflicts, source cancellation state).
                $fresh = $this->slotRecoveryService->findRecommendation($recommendation, $providerId, $locationId);
                if (!$fresh) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'recovery' => 'This recovery recommendation is no longer available. Refresh Pulse and try again.',
                    ]);
                }

                if (!in_array($candidate->status, ['arrived', 'waiting'], true)) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'recovery' => 'The waiting appointment has changed. Refresh Pulse and try again.',
                    ]);
                }

                app(SequentialBooking::class)->move($candidate, [
                    'date' => $fresh['date'],
                    'time' => $fresh['start_time'],
                    'specialist_id' => $fresh['specialist']['id'],
                ], false);

                // The waiting customer is now a confirmed appointment in the
                // released slot, so they leave the queue and can never be
                // recommended or assigned twice. Existing completed work and
                // other confirmed appointments are untouched.
                $candidate->update([
                    'status'        => 'confirmed',
                    'waiting_since' => null,
                    'queue_position'=> null,
                ]);

                return $candidate->fresh([
                    'location', 'customer', 'specialist', 'service', 'bookingServices.service',
                ]);
            });

            return response()->json([
                'booking' => new \App\Http\Resources\BookingResource($booking),
                'message' => 'Waiting customer assigned to the released slot.',
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Illuminate\Auth\Access\AuthorizationException $e) {
            return response()->json([
                'message' => 'This booking cannot be moved in your current scope.',
                'errors' => ['recovery' => $e->getMessage()],
            ], 422);
        }
    }

    /**
     * POST /floor/recovery/{recommendation}/dismiss
     *
     * Dismisses this released-slot recommendation; the slot stays available
     * through the normal booking engine.
     */
    public function dismissRecovery(Request $request, string $recommendation): JsonResponse
    {
        $providerId = $request->attributes->get('provider_id');
        $locationId = $request->attributes->get('location_id');

        if (!$this->canOperateRecovery($request)) {
            return response()->json(['message' => 'You do not have permission to operate the floor.'], 403);
        }

        $current = $this->slotRecoveryService->findRecommendation($recommendation, $providerId, $locationId);
        if (!$current) {
            return response()->json([
                'message' => 'This recovery recommendation is no longer available.',
                'errors' => ['recovery' => 'This recovery recommendation is no longer available.'],
            ], 422);
        }

        BookingActivity::create([
            'booking_id' => $current['cancelled_booking_id'],
            'type' => 'recovery_dismissed',
            'title' => 'Recovery recommendation dismissed',
            'description' => $current['message'],
            'data' => [
                'source_line_id' => $current['cancelled_booking_service_id'],
                'candidate_booking_id' => $current['candidate_booking_id'],
                'recommendation_id' => $recommendation,
            ],
            'actor_id' => $request->user()?->id,
            'actor_type' => 'staff',
        ]);

        return response()->json(['message' => 'Recovery recommendation dismissed.']);
    }

    private function canOperateRecovery(Request $request): bool
    {
        $providerId = $request->attributes->get('provider_id');
        $locationId = $request->attributes->get('location_id');
        $user = $request->user();
        if (!$providerId || !$user) {
            return false;
        }

        $providerUser = \App\Models\ProviderUser::where('user_id', $user->id)
            ->where('provider_id', $providerId)
            ->first();
        if (!$providerUser) {
            return false;
        }

        $authority = app(ProviderUserAuthorityService::class);
        if (!$authority->canPerformAction($providerUser, 'operate_floor')) {
            return false;
        }
        if ($locationId && !$authority->canAccessLocation($providerUser, $locationId)) {
            return false;
        }

        return true;
    }

    // ── Private formatters ─────────────────────────────────────────────────────

    private function formatQueueItem(Booking $booking): array
    {
        // Expose the first BookingService that can be acted on:
        //   - for pre-session bookings (confirmed/arrived/waiting): first 'scheduled' service
        //   - for in_progress bookings: first 'in_progress' service (handled by formatLiveSession)
        $scheduledService = $booking->bookingServices
            ->where('session_status', 'scheduled')
            ->sortBy('start_time')->first();
        $current = $booking->bookingServices->firstWhere('session_status','in_progress') ?? $scheduledService;
        $service = $current?->service ?? $booking->service;

        return [
            'id'                  => $booking->id,
            'status'              => $booking->status,
            'time'                => $booking->time,
            'arrived_at'          => $booking->arrived_at,
            'waiting_since'       => $booking->waiting_since,
            'queue_position'      => $booking->queue_position,
            // The BookingService.id the floor operator should call start/complete on
            'booking_service_id'  => $scheduledService?->id,
            // Session state of the actionable line (scheduled | in_progress | ...)
            'session_status'      => $current?->session_status,
            'session_started_at'  => $current?->started_at,
            // Waiting duration in minutes (null if not yet waiting)
            // Carbon 3 diffInMinutes() is a signed float → abs() + int cast.
            'wait_minutes'        => $booking->waiting_since
                ? (int) abs(now()->diffInMinutes($booking->waiting_since))
                : null,
            'customer'       => [
                'id'       => $booking->customer?->id,
                'name'     => $booking->customer?->name,
                'is_guest' => $booking->customer?->is_guest ?? false,
            ],
            'service'        => [
                'id'       => $service?->id,
                'name'     => $service?->name,
                'duration' => $service?->duration,
            ],
            'specialist'     => $booking->specialist ? [
                'id'         => $booking->specialist->id,
                'name'       => $booking->specialist->name,
                'floor_state'=> $this->getSpecialistFloorState($booking->specialist->id),
            ] : null,
        ];
    }

    private function getSpecialistFloorState(string $specialistId): array
    {
        $activeSession = \App\Models\BookingService::whereHas('booking', function ($q) use ($specialistId) {
                $q->where('specialist_id', $specialistId);
            })
            ->where('session_status', 'in_progress')
            ->first();

        if ($activeSession) {
            $occupancy = app(\App\Services\SessionOccupancyService::class);

            return [
                'status' => 'BUSY',
                // FLOW-01: the professional's expected release time — the
                // revised estimate when one exists, otherwise actual start +
                // originally booked duration. Never the raw booked end alone.
                'expected_end_at' => $occupancy->expectedFinish($activeSession)?->toIso8601String(),
                'overtime'        => $occupancy->isOvertime($activeSession),
            ];
        }

        $activeBreak = \App\Models\SpecialistBreak::where('specialist_id', $specialistId)
            ->whereNull('actual_end_at')
            ->where('expected_end_at', '>', now())
            ->first();

        if ($activeBreak) {
            return [
                'status' => 'ON_BREAK',
                'expected_end_at' => $activeBreak->expected_end_at,
            ];
        }

        return [
            'status' => 'AVAILABLE',
            'expected_end_at' => null,
        ];
    }

    private function formatLiveSession(Booking $booking): array
    {
        $activeSession = $booking->bookingServices
            ->where('session_status', 'in_progress')
            ->first();

        return array_merge($this->formatQueueItem($booking), [
            // null when the appointment is between services (no line running)
            'session' => $activeSession ? [
                'id'           => $activeSession->id,
                'status'       => $activeSession->session_status,
                'started_at'   => $activeSession->started_at,
                'actual_end_at'=> $activeSession->actual_end_at,
                'service_name' => $activeSession->service?->name,
                'elapsed_min'  => $activeSession->started_at
                    // Carbon 3 diffInMinutes() is a signed float → abs() + int cast.
                    ? (int) abs(now()->diffInMinutes($activeSession->started_at))
                    : null,
                'expected_end' => app(\App\Services\SessionOccupancyService::class)
                    ->expectedFinish($activeSession)?->toIso8601String(),
                'overtime'     => app(\App\Services\SessionOccupancyService::class)
                    ->isOvertime($activeSession),
            ] : null,
        ]);
    }
}
