<?php

namespace App\Domain\Specialist\Services;

use App\Models\Specialist;
use App\Models\Provider;
use App\Models\ProviderType;

use App\Models\SpecialistAssignment;
use App\Services\LocationService;
use App\Support\TenantBootstrap;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class IndependentWorkspaceProvisioner
{
    private LocationService $locationService;

    public function __construct(?LocationService $locationService = null)
    {
        $this->locationService = $locationService ?? app(LocationService::class);
    }

    /**
     * Ensures that an independent specialist has a corresponding Provider,
     * Location (workspace), and Primary Assignment.
     * This operation is idempotent and transactional.
     *
     * Phase 2 hardening:
     *  - The early-return schedule_mode repair now establishes the OWNING
     *    PROVIDER'S organization context first — previously it ran with no
     *    context and was a silent no-op under RLS (0 rows).
     *  - The full provisioning path relies on the transaction-local context
     *    published by createOrganizationUnderRls() and never clears it, so every
     *    subsequent protected write (provider, location, assignment, specialist)
     *    is authorized by RLS in the same transaction.
     *  - No SpecialistAccount credentials are ever created here: principals are
     *    resolved from existing rows only, and a missing principal fails closed.
     *  - Every protected write is verified by affected rows + resulting state;
     *    a failed verification throws so the transaction rolls back.
     */
    public function ensureIndependentWorkspace(Specialist $specialist): void
    {
        DB::transaction(function () use ($specialist) {
            // 1. Check if the specialist already has an independent workspace assignment.
            // We look for a primary assignment where the Provider Type key is
            // independent_specialist, resolved through the canonical FK.
            $existingAssignment = $specialist->assignments()
                ->where('is_primary', true)
                ->whereHas('provider.providerType', function ($query) {
                    $query->where('key', Provider::TYPE_SPECIALIST);
                })
                ->first();

            if ($existingAssignment) {
                // If it already exists, ensure schedule_mode is CUSTOM and return early.
                if ($existingAssignment->schedule_mode !== 'CUSTOM') {
                    $this->repairScheduleModeUnderOwningOrganization($existingAssignment);
                }
                return;
            }

            // 2. Resolve the owning principal from EXISTING rows only.
            //    Credential creation is NOT performed by the provisioner —
            //    accounts are established by registration/invitation flows.
            $specialistAccount = \App\Models\SpecialistAccount::where('specialist_id', $specialist->id)->first()
                ?? \App\Models\SpecialistAccount::where('email', $specialist->email)->first();

            $principal = $specialistAccount;
            if (!$principal) {
                $principal = \App\Models\User::where('email', $specialist->email)->first();
            }

            if (!$principal) {
                throw new \RuntimeException(
                    'No SpecialistAccount or User principal exists for specialist "' . $specialist->email
                    . '" — the provisioner never creates credentials.'
                );
            }

            // 3. Ensure lightweight personal Organization exists first for independent specialist.
            //    createOrganizationUnderRls() publishes app.current_organization_id
            //    transaction-locally on this connection — that context is
            //    PRESERVED for every protected write below.
            $org = app(\App\Services\OrganizationService::class)->createPersonalForSpecialistPrincipal($principal, [
                'name'  => $specialist->name,
                'email' => $specialist->email,
                'phone' => $specialist->phone,
            ]);

            // 4. Ensure Provider exists or create it.
            // We'll tie it to the specialist's email as a unique identifier for
            // self-onboarded ones. The FK is the canonical classification; the
            // legacy type column is derived by the Provider model.
            $providerTypeRecord = ProviderType::active()
                ->byKey(Provider::TYPE_SPECIALIST)
                ->first();

            if (!$providerTypeRecord) {
                throw new \RuntimeException(
                    'The independent_specialist Provider Type is not active or not registered.'
                );
            }

            $provider = Provider::firstOrCreate(
                [
                    'email' => $specialist->email,
                    'provider_type_id' => $providerTypeRecord->id,
                ],
                [
                    'organization_id'   => $org->id,
                    'status'            => 'active',
                    'display_name'      => $specialist->name,
                    'slug'              => $this->generateUniqueProviderSlug($specialist->name),
                    'active'            => true,
                ]
            );

            if (!$provider->organization_id) {
                $affected = Provider::whereKey($provider->id)
                    ->update(['organization_id' => $org->id]);

                if ($affected !== 1) {
                    throw new \RuntimeException(
                        'Provider organization link affected ' . $affected . ' row(s); expected 1.'
                    );
                }

                $provider->refresh();
            }

            // Verify the provider now sits in the personal organization.
            $verifiedProvider = Provider::find($provider->id);
            if (!$verifiedProvider
                || (string) $verifiedProvider->organization_id !== (string) $org->id
            ) {
                throw new \RuntimeException('Provider organization state could not be verified.');
            }

            // 5. Ensure Location (Workspace) exists or create it. The first
            // Location for the Provider becomes primary; later ones do not.
            $location = $this->locationService->firstOrCreateForProvider(
                $provider,
                [
                    'name' => $specialist->name . "'s Workspace",
                    'slug' => $this->generateUniqueLocationSlug($specialist->name . ' Workspace'),
                    'email' => $specialist->email,
                    'is_active' => true,
                ]
            );

            if (!$location || (string) $location->provider_id !== (string) $provider->id) {
                throw new \RuntimeException('Provider workspace location could not be verified.');
            }

            // 6. Ensure Primary Assignment exists or create it
            $assignment = SpecialistAssignment::firstOrCreate(
                [
                    'specialist_id' => $specialist->id,
                    'provider_id' => $provider->id,
                    'location_id' => $location->id,
                ],
                [
                    'is_primary' => true,
                    'status' => 'active',
                    'schedule_mode' => 'CUSTOM',
                    'starts_at' => now(),
                ]
            );

            // Verify the assignment row's resulting state under the org context.
            $verifiedAssignment = SpecialistAssignment::where('specialist_id', $specialist->id)
                ->where('provider_id', $provider->id)
                ->first();

            if (!$verifiedAssignment
                || (string) $verifiedAssignment->id !== (string) $assignment->id
                || !$verifiedAssignment->is_primary
                || $verifiedAssignment->schedule_mode !== 'CUSTOM'
            ) {
                throw new \RuntimeException('Primary assignment state could not be verified.');
            }

            // 7. Update the specialist's provider_id to link back (self policy /
            //    RLS-off environments; verified by affected rows + state).
            if ($specialist->provider_id !== $provider->id) {
                $affected = Specialist::whereKey($specialist->id)
                    ->update(['provider_id' => $provider->id]);

                if ($affected !== 1) {
                    throw new \RuntimeException(
                        'Specialist provider link affected ' . $affected . ' row(s); expected 1.'
                    );
                }

                $freshSpecialist = Specialist::find($specialist->id);
                if (!$freshSpecialist
                    || (string) $freshSpecialist->provider_id !== (string) $provider->id
                ) {
                    throw new \RuntimeException('Specialist provider link state could not be verified.');
                }

                $specialist->setRawAttributes($freshSpecialist->getAttributes());
            }
        });
    }

    /**
     * Repair schedule_mode on an existing primary assignment.
     *
     * The owning provider's organization is resolved on the privileged
     * bootstrap connection (pre-context trusted read — the assignment itself
     * may be invisible without context), then published transaction-locally so
     * the UPDATE is authorized by the assignment tenant policy. Verified by
     * affected rows + resulting state; any failure throws and rolls back.
     */
    private function repairScheduleModeUnderOwningOrganization(SpecialistAssignment $assignment): void
    {
        $organizationId = Provider::on(TenantBootstrap::connectionName())
            ->whereKey($assignment->provider_id)
            ->value('organization_id');

        if (!$organizationId) {
            throw new \RuntimeException(
                'Owning provider has no organization; cannot authorize assignment update.'
            );
        }

        DB::connection()->statement(
            "SELECT set_config('app.current_organization_id', ?, true)",
            [(string) $organizationId]
        );

        $affected = SpecialistAssignment::whereKey($assignment->id)
            ->update(['schedule_mode' => 'CUSTOM']);

        if ($affected !== 1) {
            throw new \RuntimeException(
                'Assignment schedule_mode update affected ' . $affected . ' row(s); expected 1.'
            );
        }

        $fresh = SpecialistAssignment::find($assignment->id);
        if (!$fresh || $fresh->schedule_mode !== 'CUSTOM') {
            throw new \RuntimeException('Assignment schedule_mode state could not be verified.');
        }

        $assignment->setRawAttributes($fresh->getAttributes());
    }

    protected function generateUniqueProviderSlug(string $name): string
    {
        $slug = Str::slug($name);
        if (empty($slug)) {
            $slug = 'provider-' . time();
        }

        $originalSlug = $slug;
        $counter = 1;

        while (Provider::where('slug', $slug)->exists()) {
            $slug = $originalSlug . '-' . $counter++;
        }

        return $slug;
    }

    protected function generateUniqueLocationSlug(string $name): string
    {
        $slug = Str::slug($name);
        if (empty($slug)) {
            $slug = 'workspace-' . time();
        }

        $originalSlug = $slug;
        $counter = 1;

        while (\App\Models\Location::where('slug', $slug)->exists()) {
            $slug = $originalSlug . '-' . $counter++;
        }

        return $slug;
    }
}
