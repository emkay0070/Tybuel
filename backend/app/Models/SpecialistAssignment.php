<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SpecialistAssignment extends Model
{
    use HasFactory, HasUuids;

    /**
     * THE single assignment-eligibility predicate (Phase 2, D-corrected).
     *
     * Source of truth mirrors the RLS policies installed by
     * 2026_12_01_000001_specialist_identity_security_foundation:
     *
     *   upper(status) = 'ACTIVE'
     *   AND (starts_at IS NULL OR starts_at <= CURRENT_DATE)
     *   AND (ends_at   IS NULL OR ends_at   >= CURRENT_DATE)
     *
     * Evaluated by PostgreSQL (CURRENT_DATE) so application checks and RLS
     * policies can never drift apart. Status comparison is case-insensitive;
     * future-dated and expired assignments are ineligible; eligibility never
     * reads specialists.provider_id.
     */
    public const ELIGIBLE_SQL = "upper(status) = 'ACTIVE'"
        . ' AND (starts_at IS NULL OR starts_at <= CURRENT_DATE)'
        . ' AND (ends_at IS NULL OR ends_at >= CURRENT_DATE)';

    protected $guarded = [];

    protected $casts = [
        'is_primary' => 'boolean',
        'starts_at' => 'date',
        'ends_at' => 'date',
        'commission_rate' => 'decimal:2',
        'hourly_rate' => 'decimal:2',
        'services' => 'array',
    ];

    /**
     * Scope every eligibility-constrained query through the ONE predicate.
     */
    public function scopeEligible($query)
    {
        return $query->whereRaw(self::ELIGIBLE_SQL);
    }

    /**
     * Instance check evaluated by PostgreSQL against this row's stored values —
     * same single predicate, no PHP-side reimplementation.
     */
    public function isEligible(): bool
    {
        return $this->getConnection()
            ->table($this->getTable())
            ->where($this->getKeyName(), $this->getKey())
            ->whereRaw(self::ELIGIBLE_SQL)
            ->exists();
    }

    public function specialist()
    {
        return $this->belongsTo(Specialist::class);
    }

    public function provider()
    {
        return $this->belongsTo(Provider::class);
    }


    public function location()
    {
        return $this->belongsTo(Location::class);
    }

    public function schedules()
    {
        return $this->hasMany(AssignmentSchedule::class, 'assignment_id');
    }

    public function timeOff()
    {
        return $this->hasMany(SpecialistTimeOff::class, 'assignment_id');
    }

    public function availabilityWindows()
    {
        return $this->hasMany(AvailabilityWindow::class, 'assignment_id');
    }

    /**
     * Journey domain relationships
     */
    public function journeyMetrics()
    {
        return $this->hasMany(\App\Models\JourneyMetric::class, 'specialist_assignment_id');
    }

    public function goals()
    {
        return $this->hasMany(\App\Models\JourneyGoal::class, 'specialist_assignment_id');
    }

    public function growthOpportunities()
    {
        return $this->hasMany(\App\Models\JourneyGrowthOpportunity::class, 'specialist_assignment_id');
    }
}
