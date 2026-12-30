<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\BookingService;
use App\Models\Specialist;
use App\Models\SpecialistAssignment;
use Illuminate\Validation\ValidationException;

class SessionService
{
    /**
     * Start a session for a booking service.
     *
     * @param BookingService $bookingService
     * @param mixed $actor
     * @return BookingService
     * @throws ValidationException
     */
    public function startSession(BookingService $bookingService, $actor): BookingService
    {
        return $this->locked($bookingService, $actor, 'start');
    }

    /**
     * Start the next scheduled service line for a booking — the canonical entry
     * point for any generic "start this appointment" action that does not
     * already carry an explicit service line.
     *
     * A generic booking-status update must never move an appointment into
     * in_progress by inventing a service start: it resolves the next scheduled
     * line and routes it through startSession(). When the appointment has no
     * eligible service line to begin, the transition is rejected with a
     * meaningful validation response instead of being fabricated.
     *
     * @throws ValidationException
     */
    public function startNextScheduledSession(Booking $booking, $actor): BookingService
    {
        $line = $booking->bookingServices()
            ->where('session_status', 'scheduled')
            ->orderBy('start_time')
            ->orderBy('id')
            ->first();

        if (!$line) {
            throw ValidationException::withMessages([
                'session' => 'Starting a service requires an eligible service session. This appointment has no scheduled service to start.',
            ]);
        }

        return $this->startSession($line, $actor);
    }

    private function startLocked(BookingService $bookingService, $actor, Booking $booking): BookingService
    {

        // Validate booking is in a valid state.
        //
        // A session may begin while the appointment is confirmed/arrived/waiting.
        // It may also begin on an appointment already marked in_progress when
        // either (a) it carries multiple services — starting the next service of
        // an in-flight visit — or (b) no service line has started yet, which
        // happens when the floor advances the appointment status without a
        // session (confirmed/arrived → in_progress). Without (b) a single-service
        // appointment could be marked in_progress but never started.
        $servicesCount = $booking->bookingServices()->count();
        $hasStartedService = $booking->bookingServices()->whereNotNull('started_at')->exists();

        $startable = in_array($booking->status, ['confirmed', 'arrived', 'waiting'], true)
            || ($booking->status === 'in_progress' && ($servicesCount > 1 || !$hasStartedService));

        if (!$startable) {
            throw ValidationException::withMessages([
                'booking' => "Booking must be confirmed, arrived, or waiting before starting a session. Current status: {$booking->status}"
            ]);
        }

        // Validate specialist owns this booking
        if ($booking->specialist_id === null) {
            throw ValidationException::withMessages([
                'specialist' => 'Booking has no assigned specialist.'
            ]);
        }

        $specialist = Specialist::findOrFail($booking->specialist_id);

        // Authorize actor
        $this->authorizeActorForSession($actor, $booking, $specialist);

        // Validate specialist has active assignment at the booking's provider/location
        $assignment = SpecialistAssignment::where('specialist_id', $specialist->id)
            ->where('provider_id', $booking->provider_id)
            ->eligible()
            ->first();

        if (!$assignment) {
            throw ValidationException::withMessages([
                'specialist' => 'The assigned specialist does not have an active assignment at this provider.'
            ]);
        }

        // Concurrency check: specialist cannot have another active session.
        // Exclude the session being started — it must not conflict with itself.
        $activeSessionExists = BookingService::where('id', '!=', $bookingService->id)
            ->whereHas('booking', function ($q) use ($specialist) {
                $q->where('specialist_id', $specialist->id);
            })
            ->where('session_status', 'in_progress')
            ->exists();
            
        if ($activeSessionExists) {
            throw ValidationException::withMessages([
                'session' => 'Specialist is already serving another customer.'
            ]);
        }

        // Break check: specialist cannot be on an active break
        $activeBreakExists = \App\Models\SpecialistBreak::where('specialist_id', $specialist->id)
            ->whereNull('actual_end_at')
            ->where('expected_end_at', '>', now())
            ->exists();

        if ($activeBreakExists) {
            throw ValidationException::withMessages([
                'session' => 'Cannot start session: Specialist is currently on break.'
            ]);
        }

        // Validate session is in scheduled state
        if ($bookingService->session_status !== 'scheduled') {
            throw ValidationException::withMessages([
                'session' => "Session is not in scheduled state. Current status: {$bookingService->session_status}"
            ]);
        }

        // Validate session has not already started
        if ($bookingService->started_at !== null) {
            throw ValidationException::withMessages([
                'session' => 'Session has already been started.'
            ]);
        }

        if ($booking->bookingServices()->where('id', '!=', $bookingService->id)
            ->where('session_status', 'in_progress')->exists()) {
            throw ValidationException::withMessages([
                'session' => 'Complete the current service before starting the next sequential service.',
            ]);
        }

        // A service may be started late only when its actual execution window
        // still fits the dynamically projected queue. The global check returns
        // a boolean across workplaces; RLS-scoped projection checks preserve
        // local queue order without disclosing other tenants' appointments.
        $bookedMinutes = app(\App\Services\SessionOccupancyService::class)
            ->bookedDurationMinutes($bookingService);
        if ($bookedMinutes === null) {
            throw ValidationException::withMessages([
                'session' => 'This service has no valid persisted booked duration and cannot safely be started.',
            ]);
        }
        $actualStart = now();
        $actualFinish = $actualStart->copy()->addMinutes($bookedMinutes);
        if (app(BookingConflictService::class)->hasIntervalConflict(
            $specialist->id,
            $booking->location_id,
            $actualStart,
            $actualFinish,
            $booking->id,
            $booking->provider_id
        )) {
            throw ValidationException::withMessages([
                'session' => 'This service cannot start because the Specialist is still committed to another service.',
            ]);
        }

        // Start the session
        $bookingService->update([
            'started_at' => now(),
            'session_status' => 'in_progress',
            'started_by_actor_type' => get_class($actor),
            'started_by_actor_id' => $actor->id,
        ]);

        // Advance booking state if not already in_progress
        if ($booking->status !== 'in_progress') {
            app(\App\Services\BookingService::class)->transitionStatus(
                $booking,
                'in_progress',
                'staff',
                $actor->id,
                'Service session started'
            );
        }

        $booking->refresh();

        // Invalidate availability cache for this booking's context
        app(\App\Services\AvailabilityEngine::class)->clearAvailabilityCacheForSession(
            $booking->location_id,
            \Carbon\Carbon::parse($booking->date)->format('Y-m-d'),
            $booking->service_id,
            $booking->specialist_id,
            $booking->provider_id
        );

        return $bookingService->fresh();
    }

    /**
     * Complete a session for a booking service.
     *
     * @param BookingService $bookingService
     * @param mixed $actor
     * @return BookingService
     * @throws ValidationException
     */
    public function completeSession(BookingService $bookingService, $actor): BookingService
    {
        return $this->locked($bookingService, $actor, 'complete');
    }

    private function completeLocked(BookingService $bookingService, $actor, Booking $booking): BookingService
    {

        // Validate specialist owns this booking
        if ($booking->specialist_id === null) {
            throw ValidationException::withMessages([
                'specialist' => 'Booking has no assigned specialist.'
            ]);
        }

        $specialist = Specialist::findOrFail($booking->specialist_id);

        // Authorize actor
        $this->authorizeActorForSession($actor, $booking, $specialist);

        // Validate session is in progress
        if ($bookingService->session_status !== 'in_progress') {
            throw ValidationException::withMessages([
                'session' => "Session is not in progress. Current status: {$bookingService->session_status}"
            ]);
        }

        // Validate session has been started
        if ($bookingService->started_at === null) {
            throw ValidationException::withMessages([
                'session' => 'Session must be started before completion.'
            ]);
        }

        // Validate session has not already been completed
        if ($bookingService->actual_end_at !== null) {
            throw ValidationException::withMessages([
                'session' => 'Session has already been completed.'
            ]);
        }

        // Complete the session
        $bookingService->update([
            'actual_end_at' => now(),
            'session_status' => 'completed',
            'completed_by_actor_type' => get_class($actor),
            'completed_by_actor_id' => $actor->id,
        ]);

        $actorType = $actor instanceof \App\Models\User
            ? 'staff'
            : ($actor instanceof \App\Models\SpecialistAccount ? 'specialist' : 'system');
        $actorId = is_object($actor) && method_exists($actor, 'getKey') ? (string) $actor->getKey() : null;

        \App\Models\BookingActivity::create([
            'booking_id' => $booking->id,
            'type' => 'service_session_completed',
            'title' => 'Service session completed',
            'description' => 'Service session completed.',
            'data' => [
                'booking_service_id' => $bookingService->id,
                'service_id' => $bookingService->service_id,
                'performing_specialist_id' => $booking->specialist_id,
                'actual_end_at' => $bookingService->actual_end_at?->toIso8601String(),
            ],
            'actor_type' => $actorType,
            'actor_id' => $actorId,
        ]);

        // PSI-04: Parent transitions to completed when all service lines are
        // terminal (completed or cancelled). This supports partial delivery
        // where some services were delivered and others cancelled.
        $allLines = BookingService::where('booking_id', $booking->id)->get();
        $allTerminal = $allLines->every(fn ($l) => in_array($l->session_status, ['completed', 'cancelled'], true));
        $hasDelivered = $allLines->contains(fn ($l) => $l->session_status === 'completed');

        if ($allTerminal && $hasDelivered && $booking->status !== 'completed') {
            app(\App\Services\BookingService::class)->transitionStatus(
                $booking,
                'completed',
                $actorType,
                $actorId,
                'All service sessions terminal (completed or cancelled)'
            );
        }

        $booking->refresh();

        // Invalidate availability cache for this booking's context
        app(\App\Services\AvailabilityEngine::class)->clearAvailabilityCacheForSession(
            $booking->location_id,
            \Carbon\Carbon::parse($booking->date)->format('Y-m-d'),
            $booking->service_id,
            $booking->specialist_id,
            $booking->provider_id
        );

        return $bookingService->fresh();
    }

    /**
     * End a session early (before its scheduled completion).
     *
     * Sets actual_end_at to now(), marks the session as completed, and records
     * the reason and actor attribution. The parent booking transitions to
     * completed when all lines are terminal.
     *
     * @param BookingService $bookingService
     * @param mixed $actor
     * @param string $reason Reason for early termination
     * @return BookingService
     * @throws ValidationException
     */
    public function endSessionEarly(BookingService $bookingService, $actor, string $reason): BookingService
    {
        return $this->locked($bookingService, $actor, 'end_early', $reason);
    }

    /**
     * Cancel a session for a booking service.
     *
     * @param BookingService $bookingService
     * @param mixed $actor
     * @return BookingService
     * @throws ValidationException
     */
    public function cancelSession(BookingService $bookingService, $actor): BookingService
    {
        return $this->locked($bookingService, $actor, 'cancel');
    }

    private function cancelLocked(BookingService $bookingService, $actor, Booking $booking): BookingService
    {

        // Validate specialist owns this booking
        if ($booking->specialist_id === null) {
            throw ValidationException::withMessages([
                'specialist' => 'Booking has no assigned specialist.'
            ]);
        }

        $specialist = Specialist::findOrFail($booking->specialist_id);

        // Authorize actor
        $this->authorizeActorForSession($actor, $booking, $specialist);

        // Validate session is in cancellable state
        if (!in_array($bookingService->session_status, ['scheduled', 'in_progress'])) {
            throw ValidationException::withMessages([
                'session' => "Session cannot be cancelled. Current status: {$bookingService->session_status}"
            ]);
        }

        // Validate session has not already been cancelled
        if ($bookingService->session_status === 'cancelled') {
            throw ValidationException::withMessages([
                'session' => 'Session has already been cancelled.'
            ]);
        }

        // Cancel the session
        $bookingService->update([
            'session_status' => 'cancelled',
            'cancelled_at'   => now(),
            'cancelled_by_actor_type' => is_object($actor) ? get_class($actor) : 'system',
            'cancelled_by_actor_id'   => is_object($actor) && method_exists($actor, 'getKey') ? $actor->getKey() : null,
        ]);

        $booking->refresh();

        // PSI-04: After line cancellation, determine the parent booking's
        // terminal state for partial delivery.
        //   - All lines cancelled, none delivered  -> parent -> cancelled
        //   - Some lines delivered, rest cancelled -> parent -> completed
        //   - Lines still scheduled/in_progress    -> no parent transition
        $allLines = $booking->bookingServices()->get();
        $allTerminal = $allLines->every(fn ($l) => in_array($l->session_status, ['completed', 'cancelled'], true));
        $hasDelivered = $allLines->contains(fn ($l) => $l->session_status === 'completed');

        if ($allTerminal && !$hasDelivered && !in_array($booking->status, ['cancelled', 'completed', 'no_show'], true)) {
            // All lines cancelled, nothing delivered -> parent -> cancelled
            $actorType = $actor instanceof \App\Models\User
                ? 'staff'
                : ($actor instanceof \App\Models\SpecialistAccount ? 'specialist' : 'system');
            $actorId = is_object($actor) && method_exists($actor, 'getKey') ? $actor->getKey() : null;

            app(\App\Services\BookingService::class)->transitionStatus(
                $booking,
                'cancelled',
                $actorType,
                $actorId,
                'All service sessions cancelled'
            );
            $booking->refresh();
        } elseif ($allTerminal && $hasDelivered && !in_array($booking->status, ['completed', 'cancelled', 'no_show'], true)) {
            // Some lines delivered, rest cancelled -> parent -> completed
            // (preserves delivered-service revenue attribution).
            $actorType = $actor instanceof \App\Models\User
                ? 'staff'
                : ($actor instanceof \App\Models\SpecialistAccount ? 'specialist' : 'system');
            $actorId = is_object($actor) && method_exists($actor, 'getKey') ? $actor->getKey() : null;

            app(\App\Services\BookingService::class)->transitionStatus(
                $booking,
                'completed',
                $actorType,
                $actorId,
                'Partial delivery: some services completed, others cancelled'
            );
            $booking->refresh();
        }

        // Invalidate availability cache for this booking's context
        app(\App\Services\AvailabilityEngine::class)->clearAvailabilityCacheForSession(
            $booking->location_id,
            \Carbon\Carbon::parse($booking->date)->format('Y-m-d'),
            $booking->service_id,
            $booking->specialist_id,
            $booking->provider_id
        );

        return $bookingService->fresh();
    }

    /**
     * FLOW-01 — revise the expected finish of an ACTIVE service session.
     *
     * Canonical operation for Dynamic Service Occupancy. The revision:
     *   - persists only the expected finish (original reservation, actual
     *     start, prices, payments and other appointments are untouched),
     *   - records a human-attributed BookingActivity revision event,
     *   - invalidates the availability cache for the booking context,
     *   - returns the structured occupancy conflicts of the revised
     *     expectation within the caller's authorized scope.
     *
     * $expectedFinish must be an absolute timestamp in the future. Relative
     * requests ("add 10 minutes") must be resolved by the caller only after
     * entering the authoritative transaction — use addMinutesToExpectedFinish()
     * so the base estimate is read under the same locks.
     *
     * @param BookingService $bookingService
     * @param mixed $actor
     * @param \Carbon\CarbonInterface $expectedFinish
     * @param string|null $reason
     * @param array{provider_id?:string|null,location_id?:string|null} $scope Authorized disclosure scope
     * @return array{booking_service: BookingService, conflicts: array, revised: bool}
     * @throws ValidationException
     */
    public function reviseExpectedFinish(
        BookingService $bookingService,
        $actor,
        \Carbon\CarbonInterface $expectedFinish,
        ?string $reason = null,
        array $scope = []
    ): array {
        return $this->locked($bookingService, $actor, 'revise_estimate', [
            'mode'            => 'absolute',
            'expected_finish' => \Carbon\Carbon::parse($expectedFinish),
            'reason'          => $reason,
            'scope'           => $scope,
        ]);
    }

    /**
     * FLOW-01 — relative revision ("Add 5 / 10 / 15 minutes").
     *
     * The base estimate is resolved INSIDE the locked transaction so a
     * concurrent completion, termination or revision can never be added to.
     *
     * @param int $minutes
     * @param array{provider_id?:string|null,location_id?:string|null} $scope
     * @return array{booking_service: BookingService, conflicts: array, revised: bool}
     * @throws ValidationException
     */
    public function addMinutesToExpectedFinish(
        BookingService $bookingService,
        $actor,
        int $minutes,
        ?string $reason = null,
        array $scope = []
    ): array {
        if ($minutes < 1 || $minutes > 480) {
            throw ValidationException::withMessages([
                'add_minutes' => 'Minutes must be between 1 and 480.',
            ]);
        }

        return $this->locked($bookingService, $actor, 'revise_estimate', [
            'mode'     => 'add',
            'minutes'  => $minutes,
            'reason'   => $reason,
            'scope'    => $scope,
        ]);
    }

    /**
     * End a session early (before scheduled completion).
     *
     * Records the actual end time, marks the session completed, and captures
     * the reason and actor attribution for the early termination.
     *
     * @param BookingService $bookingService
     * @param mixed $actor
     * @param Booking $booking
     * @param string $reason Reason for early termination
     * @return BookingService
     */
    private function endEarlyLocked(BookingService $bookingService, $actor, Booking $booking, string $reason): BookingService
    {
        // Validate specialist owns this booking
        if ($booking->specialist_id === null) {
            throw ValidationException::withMessages([
                'specialist' => 'Booking has no assigned specialist.'
            ]);
        }

        $specialist = Specialist::findOrFail($booking->specialist_id);

        // Authorize the assigned specialist or an authorized provider operator
        // within scope. Both paths keep the booking's assigned professional intact.
        $this->authorizeActorForSession($actor, $booking, $specialist);

        // End the session early
        $bookingService->update([
            'actual_end_at' => now(),
            'session_status' => 'completed',
            'completed_by_actor_type' => get_class($actor),
            'completed_by_actor_id' => $actor->id,
        ]);

        // Record early termination reason and actor in the activity log
        $actorType = $actor instanceof \App\Models\User
            ? 'staff'
            : ($actor instanceof \App\Models\SpecialistAccount ? 'specialist' : 'system');
        $actorId = is_object($actor) && method_exists($actor, 'getKey') ? $actor->getKey() : null;

        \App\Models\BookingActivity::create([
            'booking_id' => $booking->id,
            'type' => 'session_ended_early',
            'title' => 'Session ended early',
            'description' => $reason,
            'data' => [
                'booking_service_id' => $bookingService->id,
                'reason' => $reason,
                'actual_end_at' => now()->toIso8601String(),
                'actor_type' => $actorType,
                'actor_id' => $actorId,
            ],
            'actor_type' => $actorType,
            'actor_id' => $actorId,
        ]);

        $booking->refresh();

        // PSI-04: Check if all lines are now terminal (completed or cancelled)
        // to transition the parent booking.
        $allLines = $booking->bookingServices()->get();
        $allTerminal = $allLines->every(fn ($l) => in_array($l->session_status, ['completed', 'cancelled'], true));
        $hasDelivered = $allLines->contains(fn ($l) => $l->session_status === 'completed');

        if ($allTerminal && $hasDelivered && !in_array($booking->status, ['completed', 'cancelled', 'no_show'], true)) {
            app(\App\Services\BookingService::class)->transitionStatus(
                $booking,
                'completed',
                $actorType,
                $actorId,
                'All service sessions terminal (early end + completed/cancelled)'
            );
            $booking->refresh();
        }

        // Invalidate availability cache — released capacity becomes bookable
        app(\App\Services\AvailabilityEngine::class)->clearAvailabilityCacheForSession(
            $booking->location_id,
            \Carbon\Carbon::parse($booking->date)->format('Y-m-d'),
            $booking->service_id,
            $booking->specialist_id,
            $booking->provider_id
        );

        return $bookingService->fresh();
    }

    /**
     * Authorize the actor (Specialist or Staff User) for this session operation.
     *
     * FLOW-01: `revise_estimate` runs through the exact same transaction,
     * lock order (booking row → line row → specialist advisory lock) and
     * authorization path as the canonical lifecycle operations.
     *
     * @return BookingService|array
     */
    private function locked(BookingService $line, $actor, string $action, mixed $context = null): BookingService|array
    {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($line,$actor,$action,$context) {
            // Acquire the same global Specialist advisory lock used by booking
            // creation before row locks. This keeps revision/start/completion
            // lock order compatible with booking and rescheduling paths.
            $specialistId = Booking::whereKey($line->booking_id)->value('specialist_id');
            if ($specialistId) {
                app(BookingConflictService::class)->acquireSpecialistLock((string) $specialistId, '');
            }
            $booking = Booking::lockForUpdate()->findOrFail($line->booking_id);
            $current = $booking->bookingServices()->lockForUpdate()->findOrFail($line->id);
            if ($booking->specialist_id && $booking->specialist_id !== $specialistId) {
                app(BookingConflictService::class)->acquireSpecialistLock($booking->specialist_id, '');
                $eligible = SpecialistAssignment::eligible()->where('provider_id',$booking->provider_id)
                    ->where('specialist_id',$booking->specialist_id)
                    ->when($booking->location_id,fn($q)=>$q->where(fn($b)=>$b->whereNull('location_id')->orWhere('location_id',$booking->location_id)))
                    ->exists();
                if (!$eligible) throw ValidationException::withMessages(['specialist'=>'The assigned specialist does not have an active assignment at this provider or location.']);
            }
            if ($action === 'start' && $current->session_status === 'scheduled' && $booking->bookingServices()->where('session_status','scheduled')
                ->orderBy('start_time')->orderBy('id')->value('id') !== $current->id) {
                throw ValidationException::withMessages(['session'=>'Start the next scheduled service in order.']);
            }
            if (in_array($action, ['complete', 'end_early'], true) && $booking->status !== 'in_progress') {
                throw ValidationException::withMessages(['session'=>'Session is not in progress.']);
            }
            if ($action === 'end_early' && $current->session_status !== 'in_progress') {
                throw ValidationException::withMessages(['session'=>'Only an in-progress session can be ended early.']);
            }
            if ($action === 'end_early' && $current->started_at === null) {
                throw ValidationException::withMessages(['session'=>'Session must be started before ending early.']);
            }
            if ($action === 'end_early' && $current->actual_end_at !== null) {
                throw ValidationException::withMessages(['session'=>'Session has already been ended.']);
            }
            // The action key uses snake_case ('end_early') while the handler is
            // camelCase ('endEarlyLocked'); map explicitly rather than
            // interpolating the raw action into the method name.
            $handler = match ($action) {
                'start'          => 'startLocked',
                'complete'       => 'completeLocked',
                'cancel'         => 'cancelLocked',
                'end_early'      => 'endEarlyLocked',
                'revise_estimate'=> 'reviseLocked',
                default     => throw ValidationException::withMessages([
                    'session' => "Unsupported session action: {$action}",
                ]),
            };
            $result = $this->{$handler}($current,$actor,$booking,$context);
            if (is_array($result)) {
                return $result;
            }
            $line->setRawAttributes($result->getAttributes(),true);
            return $result;
        });
    }

    /**
     * FLOW-01 — canonical expected-finish revision, executed inside the
     * locked session transaction.
     *
     * Never restarts the session, never touches the actual start, the
     * original reservation, prices, payments or any other appointment.
     */
    private function reviseLocked(BookingService $current, $actor, Booking $booking, array $context): array
    {
        if ($booking->specialist_id === null) {
            throw ValidationException::withMessages([
                'specialist' => 'Booking has no assigned specialist.',
            ]);
        }

        $specialist = Specialist::findOrFail($booking->specialist_id);

        // Identical authorization path to start / complete / end-early:
        // own assigned session, or manager-class intervention within scope.
        $this->authorizeActorForSession($actor, $booking, $specialist);

        // Re-validated UNDER the lock: a session that completed, was
        // cancelled or never started while this revision waited for its
        // lock is rejected. A completed session is never revived.
        if ($current->session_status === 'completed' || $current->actual_end_at !== null) {
            throw ValidationException::withMessages([
                'session' => 'A completed session cannot be revised.',
            ]);
        }

        if ($current->session_status === 'cancelled') {
            throw ValidationException::withMessages([
                'session' => 'A cancelled session cannot be revised.',
            ]);
        }

        if ($current->session_status !== 'in_progress' || $current->started_at === null) {
            throw ValidationException::withMessages([
                'session' => 'The session has not started, so there is no expected finish to revise.',
            ]);
        }

        $occupancy = app(\App\Services\SessionOccupancyService::class);
        $previous = $occupancy->expectedFinish($current);
        $now = now();

        // Relative requests ("Add 5 / 10 / 15 minutes") resolve their base
        // estimate HERE — inside the authoritative transaction and lock, so
        // they can never be applied to a stale or already-completed session.
        if (($context['mode'] ?? 'absolute') === 'add') {
            $base = $previous && $previous->gt($now) ? $previous->copy() : $now->copy();
            $target = $base->addMinutes((int) $context['minutes']);
        } else {
            $target = $context['expected_finish']->copy();
        }

        if ($target->lte($now)) {
            throw ValidationException::withMessages([
                'expected_finish_at' => 'The revised expected finish must be in the future.',
            ]);
        }

        $reason = !empty($context['reason']) ? (string) $context['reason'] : null;
        $changed = $previous === null
            || $previous->format('Y-m-d H:i:s') !== $target->format('Y-m-d H:i:s');

        if ($changed) {
            $current->update([
                'expected_finish_at'         => $target,
                'expected_finish_revised_at' => $now,
            ]);

            // Human attribution — never recorded as a system action.
            $actorType = $actor instanceof \App\Models\User
                ? 'staff'
                : ($actor instanceof \App\Models\SpecialistAccount ? 'specialist' : 'system');
            $actorId = is_object($actor) && method_exists($actor, 'getKey') ? $actor->getKey() : null;

            \App\Models\BookingActivity::create([
                'booking_id'  => $booking->id,
                'type'        => 'session_expected_finish_revised',
                'title'       => 'Expected finish revised',
                'description' => $reason ?? 'Expected finish revised.',
                'data'        => [
                    'booking_service_id'       => $current->id,
                    'previous_expected_finish' => $previous?->toIso8601String(),
                    'revised_expected_finish'  => $target->toIso8601String(),
                    'reason'                   => $reason,
                    'revised_at'               => $now->toIso8601String(),
                ],
                'actor_type'  => $actorType,
                'actor_id'    => $actorId,
            ]);

            // Revised occupancy must invalidate cached availability at once.
            app(\App\Services\AvailabilityEngine::class)->clearAvailabilityCacheForSession(
                $booking->location_id,
                \Carbon\Carbon::parse($booking->date)->format('Y-m-d'),
                $booking->service_id,
                $booking->specialist_id,
                $booking->provider_id
            );
        }

        return [
            'booking_service' => $current->fresh(),
            'conflicts'       => $this->occupancyConflicts($booking, $current, $target, $context['scope'] ?? []),
            'revised'         => $changed,
        ];
    }

    /**
     * FLOW-01 — structured conflicts produced by a revised expectation.
     *
     * Detection follows the professional's global identity across
     * workplaces (tenant-visible rows). Disclosure is limited to the
     * caller's authorized provider/location scope: anything outside it is
     * reported as a restricted indication only — no booking identifier, no
     * times, no customer information.
     *
     * Existing appointments are NEVER modified by this scan.
     */
    private function occupancyConflicts(Booking $booking, BookingService $line, \Carbon\Carbon $until, array $scope): array
    {
        if (!$booking->specialist_id) {
            return [];
        }

        $windowStart = $line->started_at ?? $line->start_time;
        if (!$windowStart) {
            return [];
        }

        $conflictService = app(BookingConflictService::class);

        $others = Booking::where('specialist_id', $booking->specialist_id)
            ->where('id', '!=', $booking->id)
            ->where('date', \Carbon\Carbon::parse($booking->date)->format('Y-m-d'))
            ->whereIn('status', ['confirmed', 'pending', 'reserved', 'pending_payment', 'arrived', 'waiting', 'in_progress'])
            ->where(function ($q) {
                $q->where('status', '!=', 'reserved')
                    ->orWhereNull('slot_locked_until')
                    ->orWhere('slot_locked_until', '>', now());
            })
            ->with(['bookingServices.service', 'service'])
            ->get();

        $conflicts = [];

        foreach ($others as $other) {
            $interval = $conflictService->calculateBookingOccupiedInterval($other);

            if (!$this->occupancyIntervalsOverlap($windowStart, $until, $interval['start'], $interval['end'])) {
                continue;
            }

            if (!$this->conflictWithinScope($other, $scope)) {
                $conflicts[] = [
                    'booking_id' => null,
                    'scope'      => 'restricted',
                    'message'    => 'A conflicting reservation exists outside your authorized scope.',
                ];
                continue;
            }

            $overlapStart = $windowStart->gt($interval['start']) ? $windowStart->copy() : $interval['start']->copy();
            $overlapEnd   = $until->lt($interval['end']) ? $until->copy() : $interval['end']->copy();

            $conflicts[] = [
                'booking_id'             => $other->id,
                'scope'                  => 'authorized',
                'date'                   => \Carbon\Carbon::parse($other->date)->format('Y-m-d'),
                'start_time'             => $interval['start']->toIso8601String(),
                'end_time'               => $interval['end']->toIso8601String(),
                'overlap_start'          => $overlapStart->toIso8601String(),
                'overlap_end'            => $overlapEnd->toIso8601String(),
                'expected_delay_minutes' => max(0, (int) round($interval['start']->diffInMinutes($until))),
            ];
        }

        return $conflicts;
    }

    /**
     * Whether a conflicting reservation may be disclosed in full to the
     * caller's authorized scope.
     */
    private function conflictWithinScope(Booking $other, array $scope): bool
    {
        $providerId = $scope['provider_id'] ?? null;
        if (!$providerId || $other->provider_id !== $providerId) {
            return false;
        }

        $locationId = $scope['location_id'] ?? null;
        if ($locationId && $other->location_id && $other->location_id !== $locationId) {
            return false;
        }

        return true;
    }

    private function occupancyIntervalsOverlap(
        \Carbon\Carbon $start1,
        \Carbon\Carbon $end1,
        \Carbon\Carbon $start2,
        \Carbon\Carbon $end2
    ): bool {
        return $start1->lt($end2) && $end1->gt($start2);
    }

    private function authorizeActorForSession($actor, Booking $booking, Specialist $specialist)
    {
        if ($actor instanceof \App\Models\SpecialistAccount) {
            if ($actor->specialist_id !== $specialist->id) {
                throw ValidationException::withMessages([
                    'authorization' => 'You are not the assigned specialist for this booking.'
                ]);
            }
            return;
        }

        if ($actor instanceof \App\Models\User) {
            $providerUser = \App\Models\ProviderUser::where('user_id', $actor->id)
                ->where('provider_id', $booking->provider_id)
                ->first();

            if (!$providerUser) {
                throw ValidationException::withMessages([
                    'authorization' => 'You do not belong to this provider.'
                ]);
            }

            $authorityService = app(\App\Services\ProviderUserAuthorityService::class);
            if (!$authorityService->canPerformAction($providerUser, 'operate_floor')) {
                throw ValidationException::withMessages([
                    'authorization' => 'You do not have permission to operate the floor.'
                ]);
            }

            if ($booking->location_id && !$authorityService->canAccessLocation($providerUser, $booking->location_id)) {
                throw ValidationException::withMessages([
                    'authorization' => 'You do not have permission to access this location.'
                ]);
            }

            // Manager-class roles (owner/manager/receptionist) may intervene on
            // any session within their provider/location scope — manager
            // intervention is intentional and is not derived from a
            // Specialist Assignment.
            if (in_array($providerUser->role, ['owner', 'manager', 'receptionist'], true)) {
                return;
            }

            // Every other role (fail closed) may only operate the session they
            // are actually assigned to. Ownership is established through the
            // canonical, currently-active SpecialistAssignment for this
            // provider, location and specialist — not through the staff role or
            // `operate_floor` alone.
            $staff = \App\Models\Staff::where('provider_id', $booking->provider_id)
                ->where('user_id', $actor->id)
                ->first();

            if (!$staff) {
                throw ValidationException::withMessages([
                    'authorization' => 'You are not assigned to this booking.'
                ]);
            }

            $ownsSession = SpecialistAssignment::eligible()
                ->where('specialist_id', $specialist->id)
                ->where('provider_id', $booking->provider_id)
                ->where('staff_id', $staff->id)
                ->when($booking->location_id, function ($query) use ($booking) {
                    $query->where(function ($inner) use ($booking) {
                        $inner->whereNull('location_id')->orWhere('location_id', $booking->location_id);
                    });
                })
                ->exists();

            if (!$ownsSession) {
                throw ValidationException::withMessages([
                    'authorization' => 'You are not the assigned specialist for this session.'
                ]);
            }

            return;
        }

        // Portal accounts cannot perform specialist/floor session operations.
        if ($actor instanceof \App\Models\PortalAccount) {
            throw ValidationException::withMessages([
                'authorization' => 'Portal accounts cannot perform session operations.'
            ]);
        }

        throw ValidationException::withMessages([
            'authorization' => 'Unknown actor type.'
        ]);
    }
}
