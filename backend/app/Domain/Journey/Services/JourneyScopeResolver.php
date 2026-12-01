<?php

namespace App\Domain\Journey\Services;

use App\Models\Specialist;
use App\Models\SpecialistAssignment;

class JourneyScopeResolver
{
    /**
     * Resolve scope based on assignment eligibility.
     * Only currently-eligible assignments represent a workplace context
     * (central predicate: case-insensitive ACTIVE + start/end dates).
     */
    public function resolve(Specialist $specialist, ?SpecialistAssignment $assignment): string
    {
        if ($assignment && $assignment->isEligible()) {
            return 'WORKPLACE';
        }
        return 'SPECIALIST';
    }

    /**
     * Validate access to workplace journey
     * Ensures specialist has an ELIGIBLE assignment to provider
     */
    public function validateAccess(Specialist $specialist, string $providerSlug): ?SpecialistAssignment
    {
        return $specialist->assignments()
            ->eligible()
            ->whereHas('provider', fn($q) => $q->where('slug', $providerSlug))
            ->first();
    }

    /**
     * Check if assignment is currently eligible
     * Prevents treating old/ended/future assignments as current workplace
     */
    public function isCurrentAssignment(?SpecialistAssignment $assignment): bool
    {
        return $assignment && $assignment->isEligible();
    }
}
