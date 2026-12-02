<?php

namespace App\Support;

use App\Models\Provider;
use Illuminate\Support\Facades\DB;

/**
 * SeatLock — cross-path staff-seat allocation lock.
 *
 * STAFF_SEAT quota is owned and measured Organization-wide: a plan's seats are
 * shared across every Provider beneath the Organization. The seat check
 * (plan entitlement + purchased capacity versus eligible assignments) is a
 * read-then-write critical section, so every path that allocates a seat must
 * serialize on ONE shared lock or two concurrent allocations could each pass
 * the check and overshoot the shared limit.
 *
 * Because the quota is Organization-wide, the lock identity is the
 * Organization — not the Provider. Keying per Provider would let two Providers
 * under the same Organization allocate the last seat concurrently without
 * contending. Providers that do not belong to an Organization fall back to
 * their own identity.
 *
 * Advisory locks are transaction-scoped: acquire() is only meaningful inside an
 * open transaction and is released automatically when the transaction ends.
 */
class SeatLock
{
    /** Lock-key prefix; any seat-allocating path must derive the same key. */
    public const PREFIX = 'staff-seat:';

    /**
     * The advisory-lock key for a seat-allocation critical section. Derived from
     * the Organization when the Provider belongs to one, otherwise the Provider.
     */
    public static function key(Provider $provider): string
    {
        return self::PREFIX . ($provider->organization_id ?: $provider->id);
    }

    /**
     * Acquire the transaction-scoped seat lock for the given Provider's
     * Organization on the active (or named) connection. MUST be called inside an
     * open transaction so the lock spans the seat check and the insertion.
     */
    public static function acquire(Provider $provider, ?string $connection = null): void
    {
        DB::connection($connection)->selectOne(
            'SELECT pg_advisory_xact_lock(hashtextextended(?::text, 0))',
            [self::key($provider)]
        );
    }
}
