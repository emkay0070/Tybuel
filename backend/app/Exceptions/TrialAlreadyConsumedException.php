<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Thrown when an Organization attempts to start a free trial it has already
 * consumed. Consumption is recorded durably in `organization_trials` and is
 * independent of the Subscription row, so expiring or deleting a subscription
 * never restores trial eligibility.
 */
class TrialAlreadyConsumedException extends RuntimeException
{
    public static function forOrganization(string $organizationId): self
    {
        return new self(sprintf(
            'Organization %s has already consumed its one-time free trial.',
            $organizationId
        ));
    }
}
