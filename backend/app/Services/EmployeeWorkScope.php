<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\ProviderUser;
use App\Models\SpecialistAssignment;
use App\Models\Staff;
use Illuminate\Database\Eloquent\Builder;

/**
 * EW-FINAL — Shared employee work ownership.
 *
 * The single backend authorization mechanism for the question "does this
 * authenticated employee own this work?". It consolidates the Staff/Specialist
 * ownership resolution so that booking list/detail, floor service execution,
 * personal booking/service records and authorized financial record access all
 * answer that question identically.
 *
 * Semantics (fail closed):
 *   - owner / manager / receptionist  → workspace-wide (never own-only)
 *   - any other, or unknown, role     → own assigned work only
 *
 * A booking is "owned" when either the booking's `staff_id` matches the
 * caller's Staff row, or — because this workspace attributes appointments by
 * `specialist_id` and never populates `staff_id` — an eligible (ACTIVE,
 * in-window) Specialist Assignment links the caller's Staff row to the
 * booking's specialist.
 *
 * Provider, Organization, Location, role and RLS restrictions remain enforced
 * upstream (middleware + queries); this mechanism only ever narrows access. It
 * is an authorization/resolution helper: it never grants execution of an
 * individual service line — that canonical check lives in {@see SessionService}.
 */
class EmployeeWorkScope
{
    /** Roles that hold provider-wide operational authority. */
    public const WORKSPACE_ROLES = ['owner', 'manager', 'receptionist'];

    private ?string $role;
    private ?string $staffId;
    private ?array $specialistIds = null;

    public function __construct(
        private readonly ?string $providerId,
        private readonly ?string $userId,
    ) {
        $this->role = ($this->providerId && $this->userId)
            ? ProviderUser::where('user_id', $this->userId)
                ->where('provider_id', $this->providerId)
                ->value('role')
            : null;

        $this->staffId = ($this->providerId && $this->userId)
            ? $this->resolveStaffId()
            : null;
    }

    public static function forProvider(?string $providerId, ?string $userId): self
    {
        return new self($providerId, $userId);
    }

    public function role(): ?string
    {
        return $this->role;
    }

    /** True when the caller holds no workspace-wide operational role. */
    public function isOrdinaryEmployee(): bool
    {
        return !in_array($this->role, self::WORKSPACE_ROLES, true);
    }

    /** The caller's canonical Staff row for this provider, if linked. */
    public function ownStaffId(): ?string
    {
        return $this->staffId;
    }

    /**
     * The specialists the caller's Staff membership is actively assigned to.
     *
     * @return array<int, string>
     */
    public function ownSpecialistIds(): array
    {
        if ($this->specialistIds !== null) {
            return $this->specialistIds;
        }

        if (!$this->providerId || !$this->staffId) {
            return $this->specialistIds = [];
        }

        return $this->specialistIds = SpecialistAssignment::query()
            ->where('provider_id', $this->providerId)
            ->where('staff_id', $this->staffId)
            ->eligible()
            ->pluck('specialist_id')
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    /** True when the booking belongs to the caller's own assigned work. */
    public function ownsBooking(Booking $booking): bool
    {
        if ($this->staffId === null) {
            return false;
        }

        return self::scopeOwnsBooking($booking, $this->toScopeArray());
    }

    /**
     * In-memory equivalent of the own-work predicate for a single booking,
     * evaluated against a scope array produced by {@see toScopeArray()}.
     *
     * Returns true when the caller is not own-only, or when the booking belongs
     * to the caller's Staff row or to one of the caller's active Specialist
     * Assignments. Fail closed: an own-only caller with neither linkage matches
     * nothing.
     */
    public static function scopeOwnsBooking(Booking $booking, array $scope): bool
    {
        if (empty($scope['own_only'])) {
            return true;
        }

        $own = $scope['own_staff_id'] ?? null;
        if ($own !== null && $booking->staff_id !== null && (string) $booking->staff_id === (string) $own) {
            return true;
        }

        $specialistIds = $scope['own_specialist_ids'] ?? [];
        if ($booking->specialist_id === null || $specialistIds === []) {
            return false;
        }

        return in_array((string) $booking->specialist_id, array_map('strval', $specialistIds), true);
    }

    /**
     * Restrict a bookings query to the caller's own assigned work (fail
     * closed).
     */
    public function applyToBookingsQuery(Builder $query): Builder
    {
        self::applyScopeToQuery($query, $this->toScopeArray());

        return $query;
    }

    /**
     * Scope array shared with the records aggregation layer.
     *
     * @return array{own_only:bool,own_staff_id:?string,own_specialist_ids:array<int,string>}
     */
    public function toScopeArray(): array
    {
        if (!$this->isOrdinaryEmployee()) {
            return ['own_only' => false, 'own_staff_id' => null, 'own_specialist_ids' => []];
        }

        return [
            'own_only' => true,
            'own_staff_id' => $this->staffId,
            'own_specialist_ids' => $this->ownSpecialistIds(),
        ];
    }

    /**
     * Apply an own-work scope (from {@see toScopeArray()}) to any query that
     * selects bookings — including aliased raw queries in the records feed.
     * Parameterised column names let the same predicate serve booking,
     * financial and service-line queries. Never widens access: when the caller
     * has neither a Staff row nor an active assignment the query matches
     * nothing.
     */
    public static function applyScopeToQuery(
        $query,
        array $scope,
        string $staffColumn = 'staff_id',
        string $specialistColumn = 'specialist_id',
    ): void {
        if (empty($scope['own_only'])) {
            return;
        }

        $own = $scope['own_staff_id'] ?? null;
        $specialistIds = $scope['own_specialist_ids'] ?? [];

        $query->where(function ($where) use ($own, $specialistIds, $staffColumn, $specialistColumn) {
            $matched = false;

            if ($own !== null) {
                $where->where($staffColumn, $own);
                $matched = true;
            }

            if ($specialistIds !== []) {
                if ($matched) {
                    $where->orWhereIn($specialistColumn, $specialistIds);
                } else {
                    $where->whereIn($specialistColumn, $specialistIds);
                }
                $matched = true;
            }

            if (!$matched) {
                $where->whereRaw('1 = 0');
            }
        });
    }

    private function resolveStaffId(): ?string
    {
        $staffId = Staff::where('provider_id', $this->providerId)
            ->where('user_id', $this->userId)
            ->value('id');

        return $staffId ? (string) $staffId : null;
    }
}
