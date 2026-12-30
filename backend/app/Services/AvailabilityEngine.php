<?php

namespace App\Services;


use App\Models\Specialist;
use App\Models\Service;
use App\Models\Booking;
use App\Models\Provider;
use App\Domain\Availability\DTOs\AvailabilityResult;
use App\Domain\Availability\DTOs\ResolvedSchedule;
use App\Domain\Availability\DTOs\ProviderLocationContext;
use App\Domain\Availability\Statuses\AvailabilityDomainStatus;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Collection;

class AvailabilityEngine
{
    /** Slot granularity in minutes for time slot generation */
    private const SLOT_GRANULARITY_MINUTES = 15;
    
    /** Slot lock duration in minutes for concurrent booking protection */
    private const SLOT_LOCK_MINUTES = 10;

    // -------------------------------------------------------------------------
    // PRIMARY API — Provider + Location
    // -------------------------------------------------------------------------

    /**
     * Get available time slots for a Provider+Location context on a specific date.
     *
     * This is the destination-architecture primary entry point.
     * Provider is the business/tenant. Location is the optional physical context.
     * Use locationId = null for independent/mobile providers.
     *
     * @param string      $providerId  Provider UUID
     * @param string|null $locationId  Location UUID, or null for independent
     * @param string      $date        Date in Y-m-d format
     * @param string|null $serviceId   Optional service filter
     * @param string|null $specialistId Optional specialist filter
     * @param int         $slotGranularity Slot size in minutes
     * @return AvailabilityResult
     */
    public function getAvailableSlots(
        string $providerId,
        ?string $locationId,
        string $date,
        ?string $serviceId = null,
        ?string $specialistId = null,
        int $slotGranularity = self::SLOT_GRANULARITY_MINUTES,
        array $sequence = [], ?string $exclude = null
    ): AvailabilityResult {
        $ctx = new ProviderLocationContext($providerId, $locationId);
        if ($sequence) return $this->computeAvailableSlots($ctx,$date,$serviceId,$specialistId,$slotGranularity,$sequence,$exclude);

        // Service occupancy can change in another workplace when a Specialist
        // session starts, ends or is revised. A local workplace cache cannot
        // be invalidated safely without revealing all assignment contexts, so
        // service-specific and Specialist-specific results are derived fresh.
        if ($specialistId || $serviceId) {
            return $this->computeAvailableSlots($ctx, $date, $serviceId, $specialistId, $slotGranularity, [], $exclude);
        }

        // FLOW-01: a session in OVERTIME occupies on a rolling, time-derived
        // window. A cached snapshot would freeze that window and advertise
        // availability the safeguard is meant to protect, so such contexts
        // are computed fresh instead of being read from / written to cache.
        if ($this->hasOvertimeSession($ctx, $date, $specialistId)) {
            return $this->computeAvailableSlots($ctx, $date, $serviceId, $specialistId, $slotGranularity);
        }

        $cacheKey = $this->getContextCacheKey($ctx, $date, $serviceId, $specialistId);

        $cachedData = Cache::remember($cacheKey, 300, function () use (
            $ctx, $date, $serviceId, $specialistId, $slotGranularity
        ) {
            $result = $this->computeAvailableSlots($ctx, $date, $serviceId, $specialistId, $slotGranularity);
            return $result->toLegacyPayload();
        });

        return $this->reconstructFromCache($cachedData, $locationId, $date);
    }



    /**
     * Reconstruct AvailabilityResult from cached array data
     */
    private function reconstructFromCache(array $data, ?string $locationId, string $date): AvailabilityResult
    {
        $status = AvailabilityDomainStatus::from($data['domain_status'] ?? AvailabilityDomainStatus::AVAILABLE->value);
        $allStatuses = array_map(
            fn ($s) => AvailabilityDomainStatus::from($s),
            $data['domain_statuses'] ?? [$status->value]
        );

        $schedule = isset($data['schedule']) ? new ResolvedSchedule(
            openTime: $data['schedule']['open_time'] ?? null,
            closeTime: $data['schedule']['close_time'] ?? null,
            breakStart: $data['schedule']['break_start'] ?? null,
            breakEnd: $data['schedule']['break_end'] ?? null,
            isWorkingDay: $data['schedule']['is_working_day'] ?? false,
            source: $data['schedule']['source'] ?? 'unknown',
        ) : null;

        return new AvailabilityResult(
            locationId: $data['location_id'] ?? $locationId,
            date: $data['date'] ?? $date,
            status: $status,
            allStatuses: $allStatuses,
            slots: collect($data['slots'] ?? []),
            schedule: $schedule,
            locationName: $data['location_name'] ?? null,
            timezone: $data['timezone'] ?? null,
            operatingHours: $data['operating_hours'] ?? null,
            isClosed: $data['is_closed'] ?? false,
            firstAvailableSlot: $data['first_available_slot'] ?? null,
            totalAvailableSlots: $data['total_available_slots'] ?? 0,
        );
    }

    /**
     * Core availability computation logic.
     * Operates on ProviderLocationContext — no Salon dependency.
     *
     * @return AvailabilityResult Computed availability with domain status
     */
    private function computeAvailableSlots(
        ProviderLocationContext $ctx,
        string $date,
        ?string $serviceId,
        ?string $specialistId,
        int $slotGranularity,
        array $sequence = [], ?string $exclude = null,
    ): AvailabilityResult {
        $provider = Provider::with('providerType')->findOrFail($ctx->providerId);
        $location = $ctx->locationId ? \App\Models\Location::find($ctx->locationId) : null;
        $service  = $serviceId   ? Service::findOrFail($serviceId)   : null;
        $specialist = $specialistId ? Specialist::findOrFail($specialistId) : null;

        // For independent_specialist providers without an explicit specialistId,
        // auto-resolve the primary assignment to use AssignmentSchedule
        $providerTypeKey = $provider->providerTypeKey();


        if ($providerTypeKey === Provider::TYPE_SPECIALIST && !$specialistId) {

            $primaryAssignment = \App\Models\SpecialistAssignment::where('provider_id', $ctx->providerId)
                ->where('is_primary', true)
                ->eligible()
                ->first();


            if ($primaryAssignment) {
                $specialistId = $primaryAssignment->specialist_id;
                $specialist = Specialist::find($specialistId);
            }
        }

        $this->validateBookingWindow($date, $service, $location?->timezone ?? $provider->timezone ?? 'Africa/Kampala');

        $preflight = $this->preflightByContext($ctx, $specialistId, $date);

        $locationSchedule = $this->getSchedule($ctx, $date, $specialistId);

        $ctxKey = $ctx->cacheKey();

        if (in_array(AvailabilityDomainStatus::PROVIDER_NOT_CONFIGURED, $preflight, true)) {
            return $this->buildEmptyResult(
                locationId: $ctxKey,
                date: $date,
                status: AvailabilityDomainStatus::PROVIDER_NOT_CONFIGURED,
                allStatuses: $preflight,
                isClosed: false,
            );
        }

        if (!$locationSchedule) {
            return $this->buildEmptyResult(
                locationId: $ctxKey,
                date: $date,
                status: AvailabilityDomainStatus::BRANCH_NOT_CONFIGURED,
                allStatuses: [...$preflight, AvailabilityDomainStatus::BRANCH_NOT_CONFIGURED],
                isClosed: false,
            );
        }

        if ($locationSchedule->isClosed) {
            return $this->buildEmptyResult(
                locationId: $ctxKey,
                date: $date,
                status: AvailabilityDomainStatus::BRANCH_CLOSED,
                allStatuses: [...$preflight, AvailabilityDomainStatus::BRANCH_CLOSED],
                isClosed: true,
            );
        }

        if ($specialistId) {
            // Assignment is looked up by provider + location (destination boundary)
            // For independent specialists with locationId=null, match the primary assignment regardless of location
            $assignment = \App\Models\SpecialistAssignment::where('specialist_id', $specialistId)
                ->where('provider_id', $ctx->providerId)
                ->when($ctx->locationId, fn($q) => $q->where('location_id', $ctx->locationId))
                ->eligible()
                ->first();

            if (!$assignment) {
                return $this->buildEmptyResult(
                    locationId: $ctxKey,
                    date: $date,
                    status: AvailabilityDomainStatus::ASSIGNMENT_NOT_CONFIGURED,
                    allStatuses: [...$preflight, AvailabilityDomainStatus::ASSIGNMENT_NOT_CONFIGURED],
                    isClosed: false,
                );
            }

            // getSchedule already resolved the eligible assignment for this date.
        }

        $existingBookings = $this->getExistingBookingsByContext($ctx, $date, $specialistId);

        if ($exclude) $existingBookings = array_filter($existingBookings, fn($b)=>($b['id'] ?? null) !== $exclude);

        $availableSpecialists = []; // Disabled legacy specialist_schedules query

        $timezone = $ctx->timezone ?? $location?->timezone ?? $provider->timezone ?? 'Africa/Kampala';

        $slots = $this->generateTimeSlots(
            schedule: $locationSchedule,
            existingBookings: $existingBookings,
            service: $service,
            availableSpecialists: $availableSpecialists,
            date: $date,
            timezone: $timezone,
            slotGranularity: $slotGranularity,
            sequence: $sequence,
            location: $location
        );

        // RLS correctly hides other organizations' booking rows, so it cannot
        // be used alone for global Specialist capacity. Ask the database's
        // boolean-only definer check for each candidate interval. It returns
        // no booking identifiers or customer information.
        if ($specialistId && $service) {
            $bufferBefore = (int) ($service->buffer_before ?? 0);
            $bufferAfter = (int) ($service->buffer_after ?? 0);
            if ($location) {
                $resolved = (new LocationServiceCatalogResolver())->queryAllServices($location)
                    ->where('services.id', $service->id)->first();
                $bufferBefore = (int) ($resolved?->pivot_buffer_before_override ?? $bufferBefore);
                $bufferAfter = (int) ($resolved?->pivot_buffer_after_override ?? $bufferAfter);
            }
            if ($bufferAfter === 0) {
                $bufferAfter = app(BookingConflictService::class)->resolveProviderBufferMinutes($ctx->providerId);
            }
            $slots = $slots->map(function (array $slot) use ($ctx, $specialistId, $service, $timezone, $bufferBefore, $bufferAfter) {
                $start = Carbon::parse($slot['start'], $timezone)->subMinutes($bufferBefore);
                $end = Carbon::parse($slot['start'], $timezone)->addMinutes(
                    (int) $service->duration + $bufferBefore + $bufferAfter
                );
                if (app(BookingConflictService::class)->hasGlobalSpecialistConflict(
                    $ctx->providerId,
                    $specialistId,
                    $start,
                    $end
                )) {
                    $slot['available'] = false;
                }
                return $slot;
            });
        }

        return $this->finalizeResult(
            [
                'location_id' => $ctxKey,
                'date' => $date,
                'timezone' => $timezone,
                'operating_hours' => [
                    'open' => $locationSchedule->openTime,
                    'close' => $locationSchedule->closeTime,
                ],
                'is_closed' => false,
            ],
            $locationSchedule,
            $slots,
            $preflight,
        );
    }

    public function getBatchAvailability(
        string $providerId,
        ?string $locationId,
        string $startDate,
        string $endDate,
        ?string $serviceId = null,
        ?string $specialistId = null
    ): array {
        $dates = [];
        $period = CarbonPeriod::create($startDate, $endDate);

        foreach ($period as $date) {
            $dateStr = $date->format('Y-m-d');
            $availability = $this->getAvailableSlots($providerId, $locationId, $dateStr, $serviceId, $specialistId);

            $dates[] = [
                'date'            => $dateStr,
                'is_closed'       => $availability->isClosed,
                'available_slots' => $availability->totalAvailableSlots,
                'first_slot'      => $availability->firstAvailableSlot['start'] ?? null,
                'status'          => $availability->status->value,
            ];
        }

        return [
            'provider_id' => $providerId,
            'location_id' => $locationId,
            'dates'       => $dates,
        ];
    }



    public function getFirstAvailableSlot(
        string $providerId,
        ?string $locationId,
        ?string $serviceId = null,
        ?string $specialistId = null,
        int $daysAhead = 30
    ): ?array {
        $startDate = Carbon::now()->format('Y-m-d');
        $endDate   = Carbon::now()->addDays($daysAhead)->format('Y-m-d');

        $batch = $this->getBatchAvailability($providerId, $locationId, $startDate, $endDate, $serviceId, $specialistId);

        foreach ($batch['dates'] as $date) {
            if (!$date['is_closed'] && $date['available_slots'] > 0) {
                $availability = $this->getAvailableSlots($providerId, $locationId, $date['date'], $serviceId, $specialistId);

                $first = $availability->firstAvailableSlot;
                if (!$first) {
                    continue;
                }

                return [
                    'date'       => $date['date'],
                    'start_time' => $first['start'],
                    'end_time'   => $first['end'],
                    'specialist' => $first['available_specialists'][0] ?? null,
                ];
            }
        }

        return null;
    }

    public function lockSlot(
        string $locationId,
        string $date,
        string $startTime,
        string $serviceId,
        ?string $specialistId = null
    ): array {
        $lockId = (string) Str::uuid();
        $expiresAt = Carbon::now()->addMinutes(self::SLOT_LOCK_MINUTES);

        // Resolve provider_id from location_id
        $location = \App\Models\Location::findOrFail($locationId);
        $providerId = $location->provider_id;

        $booking = Booking::create([
            'id' => $lockId,
            'location_id' => $locationId,
            'provider_id' => $providerId,
            'specialist_id' => $specialistId,
            'service_id' => $serviceId,
            'date' => $date,
            'start_time' => $startTime,
            'end_time' => $this->calculateEndTime($startTime, $serviceId),
            'status' => 'pending',
            'slot_locked_until' => $expiresAt,
        ]);

        $ctx = new ProviderLocationContext($providerId, $locationId);
        $this->clearAvailabilityCache($ctx, $date, $serviceId, $specialistId);

        return [
            'lock_id' => $lockId,
            'expires_at' => $expiresAt->toISOString(),
            'slot' => [
                'start' => $startTime,
                'end' => $booking->end_time,
            ],
        ];
    }

    public function releaseSlot(string $lockId): void
    {
        $booking = Booking::where('id', $lockId)
            ->where('status', 'pending')
            ->where('slot_locked_until', '>', Carbon::now())
            ->first();

        if ($booking) {
            if ($booking->location_id) {
                $location = \App\Models\Location::find($booking->location_id);
                if ($location) {
                    $ctx = new ProviderLocationContext($location->provider_id, $location->id);
                    $this->clearAvailabilityCache($ctx, $booking->date, $booking->service_id, $booking->specialist_id);
                }
            }

            $booking->delete();
        }
    }

    /**
     * Resolve operating schedule for a Provider+Location context on a given date.
     *
     * - Independent (locationId = null)  → ProviderSchedule only
     * - Branch     (locationId set)      → LocationSchedule CUSTOM, else ProviderSchedule
     * - Specialist specified             → AssignmentSchedule CUSTOM, else fall through
     */
    public function getSchedule(ProviderLocationContext $ctx, string $date, ?string $specialistId = null): ?ResolvedSchedule
    {
        $dayName      = Carbon::parse($date)->format('l');
        $dayOfWeekInt = Carbon::parse($date)->dayOfWeek;

        $providerSchedule = \App\Models\ProviderSchedule::where('provider_id', $ctx->providerId)
            ->where('day_of_week', $dayOfWeekInt)
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', 'ACTIVE'))
            ->where(fn ($q) => $q->whereNull('effective_date')->orWhereDate('effective_date', '<=', $date))
            ->where(fn ($q) => $q->whereNull('expires_date')->orWhereDate('expires_date', '>=', $date))
            ->orderByRaw('effective_date DESC NULLS LAST')->first();

        $locationSchedule = null;
        $branchMode = 'INHERIT';
        if ($ctx->locationId) {
            $location = \App\Models\Location::find($ctx->locationId);
            $branchMode = strtoupper((string) ($location?->schedule_mode ?? 'INHERIT'));
            if ($branchMode === 'CUSTOM') {
                $locationSchedule = \App\Models\LocationSchedule::where('location_id', $ctx->locationId)
                    ->where('day_of_week', $dayName)
                    ->first();
            }
        }

        $assignmentSchedule = null;
        $assignmentMode = 'INHERIT';
        if ($specialistId) {

            $assignment = \App\Models\SpecialistAssignment::where('specialist_id', $specialistId)
                ->where('provider_id', $ctx->providerId)
                ->when($ctx->locationId, fn($q) => $q->where('location_id', $ctx->locationId))
                ->eligible()
                ->first();


            if ($assignment) {
                $assignmentSchedule = \App\Models\AssignmentSchedule::where('assignment_id', $assignment->id)
                    ->where(function ($q) { $q->whereNull('status')->orWhere('status', 'ACTIVE'); })
                    ->where('day_of_week', $dayName)
                    ->first();


                $assignmentMode = $assignment->schedule_mode ?? 'INHERIT';
            }
        }

        // Respect location schedule_mode (INHERIT by default; CUSTOM only when explicitly set)
        $branchMode = $branchMode === 'CUSTOM' && $locationSchedule ? 'CUSTOM' : 'INHERIT';

        $resolver = new \App\Domain\Availability\Resolvers\ScheduleResolver();

        return $resolver->resolve(
            providerSchedule: $providerSchedule,
            locationSchedule: $locationSchedule,
            locationMode: $branchMode,
            assignmentSchedule: $assignmentSchedule,
            assignmentMode: $assignmentMode,
        );
    }

    private function getExistingBookingsByContext(
        ProviderLocationContext $ctx,
        string $date,
        ?string $specialistId = null
    ): array {

        $location = $ctx->locationId ? \App\Models\Location::find($ctx->locationId) : null;

        // Query BookingService to get start_time and end_time for availability checking
        // BookingService has a relationship to Booking which contains provider_id, location_id, etc.
        try {
            $loadBookingServices = function () use ($ctx, $date, $specialistId) {
                return \App\Models\BookingService::with(['booking', 'service'])
                    ->whereHas('booking', function ($q) use ($ctx, $date, $specialistId) {
                        $q->where('date', $date)
                          ->whereIn('status', ['confirmed', 'pending', 'reserved', 'pending_payment','arrived','waiting','in_progress'])
                          ->where(function ($query) {
                              // Lifecycle-aware check for reserved status
                              $query->where('status', '!=', 'reserved')
                                    ->orWhereNull('slot_locked_until')
                                    ->orWhere('slot_locked_until', '>', Carbon::now());
                          });

                        if ($specialistId) {
                            // FLOW-01: professional occupancy follows the GLOBAL
                            // specialist identity — the same professional is never
                            // treated as free at another location or provider just
                            // because the workplaces differ. Tenant visibility stays
                            // bounded by row-level security.
                            $q->where('specialist_id', $specialistId);
                        } else {
                            $q->where('provider_id', $ctx->providerId);

                            if ($ctx->locationId) {
                                $q->where('location_id', $ctx->locationId);
                            }
                        }
                    })
                    ->get();
            };

            $currentOrg = null;
            try {
                $currentOrg = \DB::selectOne("SELECT NULLIF(current_setting('app.current_organization_id', true), '') AS org_id")?->org_id;
            } catch (\Throwable) {
                $currentOrg = null;
            }

            $providerOrgId = $currentOrg ?: \App\Models\Provider::whereKey($ctx->providerId)->value('organization_id');
            if (!$currentOrg && $providerOrgId) {
                // Public availability requests have no org context; scope narrowly to this provider's org
                // to read occupied time intervals only (no PII leaves this method).
                $bookingServices = \App\Support\RlsContext::run($providerOrgId, $loadBookingServices);
            } else {
                $bookingServices = $loadBookingServices();
            }

            // One projection per Specialist queue keeps each slot check
            // consistent with the same cascading sequence. Only rows visible
            // under the current RLS context reach this API; cross-workplace
            // conflicts remain a boolean-only database check below.
            $projections = app(ServiceQueueProjectionService::class)->project($bookingServices);
            $result = $bookingServices->map(function ($bs) use ($projections) {
                $projection = $projections[$bs->id] ?? null;
                if (!$projection) {
                    return null;
                }
                return [
                    'id' => $bs->booking->id,
                    'start_time' => $projection['occupied_start']->format('Y-m-d H:i:s'),
                    'end_time' => $projection['occupied_finish']->format('Y-m-d H:i:s'),
                ];
            })->filter()->values()->toArray();

            // Inject ad-hoc SpecialistBreaks as blocked slots if a specialist is resolved
            if ($specialistId) {
                $breaks = \App\Models\SpecialistBreak::where('specialist_id', $specialistId)
                    ->whereDate('started_at', $date)
                    ->where(function ($q) {
                        $q->whereNull('actual_end_at') // Still active
                          ->orWhereRaw('actual_end_at > started_at'); // Already finished, but occupied time
                    })
                    ->get();
                    
                foreach ($breaks as $break) {
                    $endAt = $break->actual_end_at ?? $break->expected_end_at;
                    if ($endAt && $endAt->gt($break->started_at)) {
                        $result[] = [
                            'id' => 'break_' . $break->id,
                            'start_time' => $break->started_at->format('Y-m-d H:i:s'),
                            'end_time' => $endAt->format('Y-m-d H:i:s'),
                        ];
                    }
                }
            }


            return $result;
        } catch (\Exception $e) {
            \Log::error('getExistingBookingsByContext error', [
                'message' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            return [];
        }
    }

    /**
     * FLOW-01 — does this context have a session in OVERTIME?
     *
     * An overtime session occupies on a rolling, time-derived window, so its
     * availability must never be served from (or stored in) the timed cache
     * snapshot: the snapshot would freeze the window and advertise capacity
     * the uncertainty safeguard exists to protect.
     *
     * The expected finish is evaluated in SQL from the same canonical rule
     * the PHP resolver uses: revised estimate when present, otherwise actual
     * start + originally booked line interval.
     */
    private function hasOvertimeSession(
        ProviderLocationContext $ctx,
        string $date,
        ?string $specialistId = null
    ): bool {
        try {
            $load = function () use ($ctx, $date, $specialistId) {
                return \App\Models\BookingService::where('session_status', 'in_progress')
                    ->whereNotNull('started_at')
                    ->whereNull('actual_end_at')
                    ->whereHas('booking', function ($q) use ($ctx, $date, $specialistId) {
                        $q->where('date', $date)
                          ->where('status', 'in_progress');

                        if ($specialistId) {
                            // Global professional identity (FLOW-01).
                            $q->where('specialist_id', $specialistId);
                        } else {
                            $q->where('provider_id', $ctx->providerId);
                            if ($ctx->locationId) {
                                $q->where('location_id', $ctx->locationId);
                            }
                        }
                    })
                    ->whereRaw(
                        "COALESCE(expected_finish_at, started_at + COALESCE(end_time - start_time, interval '60 minutes')) < ?",
                        [now()]
                    )
                    ->exists();
            };

            $currentOrg = null;
            try {
                $currentOrg = \DB::selectOne("SELECT NULLIF(current_setting('app.current_organization_id', true), '') AS org_id")?->org_id;
            } catch (\Throwable) {
                $currentOrg = null;
            }

            $providerOrgId = $currentOrg ?: \App\Models\Provider::whereKey($ctx->providerId)->value('organization_id');
            if (!$currentOrg && $providerOrgId) {
                return (bool) \App\Support\RlsContext::run($providerOrgId, $load);
            }

            return (bool) $load();
        } catch (\Throwable $e) {
            \Log::warning('hasOvertimeSession fallback', ['error' => $e->getMessage()]);
            return false;
        }
    }

    private function getAvailableSpecialistsByContext(
        ProviderLocationContext $ctx,
        string $serviceId,
        string $date
    ): array {
        $dayOfWeek = Carbon::parse($date)->dayOfWeek;

        try {
            // Specialists resolved via provider_id + optional location_id
            $query = DB::table('specialists')
                ->join('specialist_service', 'specialists.id', '=', 'specialist_service.specialist_id')
                ->join('specialist_schedules', 'specialists.id', '=', 'specialist_schedules.specialist_id')
                ->join('specialist_assignments', 'specialists.id', '=', 'specialist_assignments.specialist_id')
                ->where('specialist_assignments.provider_id', $ctx->providerId)
                ->where('specialist_assignments.status', 'ACTIVE')
                ->where('specialists.active', true)
                ->where('specialist_service.service_id', $serviceId)
                ->where('specialist_schedules.day_of_week', $dayOfWeek)
                ->where('specialist_schedules.is_available', true)
                ->where('specialist_schedules.effective_date', '<=', $date)
                ->where(function ($q) use ($date) {
                    $q->whereNull('specialist_schedules.expires_date')
                      ->orWhere('specialist_schedules.expires_date', '>=', $date);
                });

            if ($ctx->locationId) {
                // Provider-wide assignments (location_id = NULL) are
                // branch-agnostic within THIS provider — same contract as
                // BookingOrchestrator and assignable-specialists.
                $query->where(fn ($q) => $q
                    ->whereNull('specialist_assignments.location_id')
                    ->orWhere('specialist_assignments.location_id', $ctx->locationId));
            }

            return $query->select(
                'specialists.id',
                'specialists.name',
                'specialist_service.skill_level',
                'specialist_service.is_primary',
                'specialist_service.price_override'
            )->get()->toArray();

        } catch (\Exception $e) {
            \Log::warning('getAvailableSpecialistsByContext fallback', ['error' => $e->getMessage()]);

            return DB::table('specialists')
                ->join('specialist_service', 'specialists.id', '=', 'specialist_service.specialist_id')
                ->join('specialist_assignments', 'specialists.id', '=', 'specialist_assignments.specialist_id')
                ->where('specialist_assignments.provider_id', $ctx->providerId)
                ->where('specialist_assignments.status', 'ACTIVE')
                ->where('specialists.active', true)
                ->where('specialist_service.service_id', $serviceId)
                ->select(
                    'specialists.id',
                    'specialists.name',
                    'specialist_service.skill_level',
                    'specialist_service.is_primary',
                    'specialist_service.price_override'
                )->get()->toArray();
        }
    }

    /**
     * Generate time slots from a resolved schedule.
     *
     * NOTE: Specialist-level schedule/hours/breaks are already incorporated
     * into the $schedule DTO upstream ("swap up" pattern), so we use the
     * schedule's open/close/break fields directly.
     */
    private function generateTimeSlots(
        ResolvedSchedule $schedule,
        array $existingBookings,
        ?Service $service,
        array $availableSpecialists,
        string $date,
        string $timezone,
        int $slotGranularity,
        ?\App\Models\Location $location = null,
        array $sequence = [],
    ): Collection {

        /** @var Collection<int, array> $slots */
        $slots = collect();

        $openTime  = Carbon::createFromFormat('Y-m-d H:i:s', "$date {$schedule->openTime}", $timezone);
        $closeTime = Carbon::createFromFormat('Y-m-d H:i:s', "$date {$schedule->closeTime}", $timezone);


        $serviceDuration = $service ? $service->duration : 60;

        // Resolve location-specific buffer overrides to match BookingConflictService behavior
        $bufferBefore = 0;
        $bufferAfter = 0;
        if ($service && $location) {
            $catalogResolver = new LocationServiceCatalogResolver();
            $resolvedService = $catalogResolver->queryAllServices($location)
                ->where('services.id', $service->id)
                ->first();
            $bufferBefore = $resolvedService?->pivot_buffer_before_override ?? $service->buffer_before ?? 0;
            $bufferAfter = $resolvedService?->pivot_buffer_after_override ?? $service->buffer_after ?? 0;
        } elseif ($service) {
            $bufferBefore = $service->buffer_before ?? 0;
            $bufferAfter = $service->buffer_after ?? 0;
        }
        // Apply Booking Rules "Time between appointments" when service buffer_after is unset (0)
        if ($service && (int) $bufferAfter === 0) {
            $providerBuffer = app(BookingConflictService::class)->resolveProviderBufferMinutes($service->provider_id);
            if ($providerBuffer > 0) {
                $bufferAfter = $providerBuffer;
            }
        }

        $totalDuration = $serviceDuration + $bufferBefore + $bufferAfter;
        if ($sequence) {
            $bufferBefore = $sequence[0]['before'];
            $totalDuration = array_sum(array_map(fn($s)=>$s['duration']+$s['before']+$s['after'],$sequence));
        }

        $breakStart = $schedule->breakStart
            ? Carbon::createFromFormat('Y-m-d H:i:s', "$date {$schedule->breakStart}", $timezone)
            : null;
        $breakEnd = $schedule->breakEnd
            ? Carbon::createFromFormat('Y-m-d H:i:s', "$date {$schedule->breakEnd}", $timezone)
            : null;

        $currentTime = $openTime->copy();
        while ($currentTime->addMinutes($slotGranularity)->lte($closeTime)) {
            $slotStart = $currentTime->copy()->subMinutes($slotGranularity);
            $occupiedStart = $slotStart->copy()->subMinutes($sequence ? $bufferBefore : 0);
            if ($occupiedStart->lt($openTime)) continue;
            $slotEnd = $occupiedStart->copy()->addMinutes($totalDuration);

            if ($slotEnd->gt($closeTime)) {
                continue;
            }

            if ($breakStart && $breakEnd
                && $occupiedStart->lt($breakEnd)
                && $slotEnd->gt($breakStart)) {
                continue;
            }

            $isAvailable = true;
            foreach ($existingBookings as $booking) {
                $bookingStart = Carbon::parse($booking['start_time'], $timezone);
                $bookingEnd   = Carbon::parse($booking['end_time'], $timezone);

                if ($occupiedStart->lt($bookingEnd) && $slotEnd->gt($bookingStart)) {
                    $isAvailable = false;
                    break;
                }
            }

            if ($service && $service->min_booking_notice > 0) {
                $minBookingTime = Carbon::now($timezone)->addHours($service->min_booking_notice);
                if ($slotStart->lt($minBookingTime)) {
                    $isAvailable = false;
                }
            }

            $slot = [
                'start' => $slotStart->format('H:i'),
                'end' => $slotEnd->format('H:i'),
                'duration' => $totalDuration,
                'available' => $isAvailable,
            ];

            if (!empty($availableSpecialists)) {
                $slot['available_specialists'] = array_map(function ($sp) use ($service) {
                    return [
                        'id' => $sp['id'],
                        'name' => $sp['name'],
                        'skill_level' => $sp['skill_level'],
                        'price' => $sp['price_override'] ?? $service->price,
                    ];
                }, $availableSpecialists);

                $slot['base_price'] = $service ? $service->price : null;
            }

            $slots->push($slot);
        }


        return $slots;
    }

    private function calculateEndTime(string $startTime, string $serviceId): string
    {
        $service = Service::findOrFail($serviceId);
        $start = Carbon::parse($startTime);
        $end = $start->addMinutes($service->duration + $service->buffer_before + $service->buffer_after);

        return $end->format('H:i:s');
    }

    private function validateBookingWindow(string $date, ?Service $service, string $timezone): void
    {
        $requestedDate = Carbon::parse($date, $timezone);
        $now = Carbon::now($timezone);

        if ($requestedDate->lt($now->startOfDay())) {
            throw new \InvalidArgumentException('Date must be today or in the future');
        }

        if ($service) {
            $maxDate = $now->addDays($service->max_booking_days_ahead);
            if ($requestedDate->gt($maxDate)) {
                throw new \InvalidArgumentException(
                    "Bookings can only be made {$service->max_booking_days_ahead} days in advance"
                );
            }
        }
    }

    private function getContextCacheKey(
        ProviderLocationContext $ctx,
        string $date,
        ?string $serviceId,
        ?string $specialistId
    ): string {
        $parts = ['availability', $ctx->cacheKey(), $date];

        // Always include serviceId and specialistId parts for consistent key structure
        // Use 'null' when not present to match invalidation logic
        $parts[] = $serviceId ?? 'null';
        $parts[] = $specialistId ?? 'null';

        return implode(':', $parts);
    }

    /** @deprecated use getContextCacheKey */
    private function getCacheKey(string $locationId, string $date, ?string $serviceId, ?string $specialistId): string
    {
        // Resolve provider_id from location_id for legacy compatibility
        $location = \App\Models\Location::find($locationId);
        $providerId = $location?->provider_id ?? $locationId;
        
        return $this->getContextCacheKey(
            new ProviderLocationContext($providerId, $locationId),
            $date, $serviceId, $specialistId
        );
    }

    /**
     * Clear availability cache for a session (start/complete/cancel).
     *
     * @param string|null $locationId  Location ID (preferred) or salon_id (legacy)
     * @param string $date
     * @param string|null $serviceId
     * @param string|null $specialistId
     */
    public function clearAvailabilityCacheForSession(
        ?string $locationId,
        string $date,
        ?string $serviceId,
        ?string $specialistId,
        ?string $providerId = null
    ): void {
        // Resolve provider context: from location when available, or from the
        // explicitly-passed providerId for location-less (independent) bookings.
        // This prevents the early-return from skipping cache invalidation when
        // a booking has no location, while preserving provider/specialist/location
        // isolation and avoiding broad global cache flushing.
        if ($locationId) {
            $location = \App\Models\Location::find($locationId);
            if ($location) {
                $ctx = new ProviderLocationContext($location->provider_id, $location->id);
                $this->clearAvailabilityCache($ctx, $date, $serviceId, $specialistId);
                return;
            }
        }

        if ($providerId) {
            $ctx = new ProviderLocationContext($providerId, null);
            $this->clearAvailabilityCache($ctx, $date, $serviceId, $specialistId);
            return;
        }

        // No resolvable context — nothing to clear.
    }

    private function clearAvailabilityCache(
        ProviderLocationContext $ctx,
        string $date,
        ?string $serviceId,
        ?string $specialistId
    ): void {
        $keys = [
            $this->getContextCacheKey($ctx, $date, $serviceId, $specialistId),
            $this->getContextCacheKey($ctx, $date, $serviceId, null),
            $this->getContextCacheKey($ctx, $date, null, $specialistId),
            $this->getContextCacheKey($ctx, $date, null, null),
        ];

        foreach ($keys as $key) {
            Cache::forget($key);
        }
    }

    /**
     * Build an AvailabilityResult for unavailable/no-slots cases.
     * Uses pickWinner() to select the highest-priority status from all contributing factors.
     *
     * @param array<int, AvailabilityDomainStatus> $allStatuses All contributing statuses
     * @return AvailabilityResult Empty result with appropriate status
     */
    private function buildEmptyResult(
        string $locationId,
        string $date,
        AvailabilityDomainStatus $status,
        array $allStatuses = [],
        bool $isClosed = false,
    ): AvailabilityResult {
        $unique = array_values(array_unique(array_merge([$status], $allStatuses), SORT_REGULAR));
        $winner = AvailabilityDomainStatus::pickWinner($unique, $status);

        return new AvailabilityResult(
            locationId: $locationId,
            date: $date,
            status: $winner,
            allStatuses: $unique,
            slots: collect(),
            schedule: null,
            locationName: null,
            timezone: null,
            operatingHours: null,
            isClosed: $isClosed,
            firstAvailableSlot: null,
            totalAvailableSlots: 0,
        );
    }

    /**
     * Build an AvailabilityResult for successful slot generation.
     * Determines final status based on slot count and preflight checks.
     *
     * @param array<string, mixed> $base Base context data
     * @param ResolvedSchedule $schedule Resolved schedule with hours
     * @param Collection<int, array> $slots Generated time slots
     * @param array<int, AvailabilityDomainStatus> $preflightStatuses Configuration checks
     * @return AvailabilityResult Finalized result with status
     */
    private function finalizeResult(
        array $base,
        ResolvedSchedule $schedule,
        Collection $slots,
        array $preflightStatuses,
    ): AvailabilityResult {
        $slotCount = $slots->count();

        if ($slotCount > 0) {
            $primary = AvailabilityDomainStatus::AVAILABLE;
        } else {
            $primary = AvailabilityDomainStatus::NO_WINDOWS;
        }

        $all = array_values(array_unique(array_merge($preflightStatuses, [$primary]), SORT_REGULAR));
        $winner = AvailabilityDomainStatus::pickWinner($all, $primary);

        return new AvailabilityResult(
            locationId: $base['location_id'],
            date: $base['date'],
            status: $winner,
            allStatuses: $all,
            slots: $slots,
            schedule: $schedule,
            locationName: $base['location_name'] ?? null,
            timezone: $base['timezone'] ?? null,
            operatingHours: $base['operating_hours'] ?? null,
            isClosed: (bool) ($base['is_closed'] ?? false),
            firstAvailableSlot: $slotCount > 0 ? $slots->first() : null,
            totalAvailableSlots: $slotCount,
        );
    }

    /**
     * Pre-flight configuration checks for provider, branch, assignment, subscription.
     * Returns array of any missing configuration statuses.
     *
     * @return array<int, AvailabilityDomainStatus> Configuration issues found
     */
    /**
     * Pre-flight checks operating on ProviderLocationContext — no Salon dependency.
     */
    private function preflightByContext(ProviderLocationContext $ctx, ?string $specialistId, string $date): array
    {
        $codes   = [];
        $dayName = Carbon::parse($date)->format('l');

        $provider = Provider::with('providerType')->find($ctx->providerId);
        $providerTypeKey = $provider?->providerTypeKey();


        // ── Provider-level gate: inactive or suspended provider cannot be booked ──
        if (!$provider->active || in_array($provider->status, ['inactive', 'suspended'], true)) {
            $codes[] = AvailabilityDomainStatus::PROVIDER_DISABLED;
            return $codes; // short-circuit — no further checks needed
        }

        // For independent_specialist providers, check AssignmentSchedule instead of ProviderSchedule
        if ($providerTypeKey === Provider::TYPE_SPECIALIST) {
            $primaryAssignment = \App\Models\SpecialistAssignment::where('provider_id', $ctx->providerId)
                ->where('is_primary', true)
                ->eligible()
                ->first();


            if ($primaryAssignment) {
                $assMode = $primaryAssignment->schedule_mode ?? 'INHERIT';
                if ($assMode === 'CUSTOM') {
                    $hasAssSched = \App\Models\AssignmentSchedule::where('assignment_id', $primaryAssignment->id)
                        ->where('day_of_week', $dayName)
                        ->where(function ($q) { $q->whereNull('status')->orWhere('status', 'ACTIVE'); })
                        ->exists();


                    if (!$hasAssSched) {
                        $codes[] = AvailabilityDomainStatus::PROVIDER_NOT_CONFIGURED;
                    }
                    // CUSTOM mode: skip ProviderSchedule check entirely
                    return $codes;
                }
                // INHERIT mode: fall through to ProviderSchedule check below
            } else {
                // No primary assignment - not configured
                $codes[] = AvailabilityDomainStatus::PROVIDER_NOT_CONFIGURED;
                return $codes;
            }
        }

        // For normal providers (or independent specialists in INHERIT mode), check ProviderSchedule
        $hasProviderSchedule = \App\Models\ProviderSchedule::where('provider_id', $ctx->providerId)
            ->where(function ($q) { $q->whereNull('status')->orWhere('status', 'ACTIVE'); })
            ->count() >= 1;


        if (!$hasProviderSchedule) {
            $codes[] = AvailabilityDomainStatus::PROVIDER_NOT_CONFIGURED;
        }


        // If a location is specified, check LocationSchedule when CUSTOM mode
        if ($ctx->locationId) {
            $locationHasCustom = \App\Models\LocationSchedule::where('location_id', $ctx->locationId)->exists();
            if (!$locationHasCustom && !$hasProviderSchedule) {
                $codes[] = AvailabilityDomainStatus::BRANCH_NOT_CONFIGURED;
            }
        }

        // Specialist assignment check (via provider+location boundary)
        if ($specialistId) {
            $assignment = \App\Models\SpecialistAssignment::where('specialist_id', $specialistId)
                ->where('provider_id', $ctx->providerId)
                ->when($ctx->locationId, fn($q) => $q->where('location_id', $ctx->locationId))
                ->first();

            if ($assignment) {
                $assMode = $assignment->schedule_mode ?? 'INHERIT';
                if ($assMode === 'CUSTOM') {
                    $hasAssSched = \App\Models\AssignmentSchedule::where('assignment_id', $assignment->id)
                        ->where('day_of_week', $dayName)
                        ->where(function ($q) { $q->whereNull('status')->orWhere('status', 'ACTIVE'); })
                        ->exists();
                    if (!$hasAssSched) {
                        $codes[] = AvailabilityDomainStatus::ASSIGNMENT_NOT_CONFIGURED;
                    }
                }
            }
        }

        // Subscription check is organization-level with provider fallback
        $provider = \App\Models\Provider::find($ctx->providerId);
        $subscriptionOk = \App\Models\Subscription::where(function ($q) use ($ctx, $provider) {
            if ($provider && $provider->organization_id) {
                $q->where('organization_id', $provider->organization_id)
                  ->orWhere('provider_id', $ctx->providerId);
            } else {
                $q->where('provider_id', $ctx->providerId);
            }
        })
            ->where(fn($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->where('status', '!=', 'cancelled')
            ->exists();
        if (!$subscriptionOk) {
            $codes[] = AvailabilityDomainStatus::SUBSCRIPTION_NOT_CONFIGURED;
        }

        return array_values(array_unique($codes, SORT_REGULAR));
    }
}
