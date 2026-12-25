<?php

namespace App\Services;

use App\Models\Profession;
use App\Models\Specialist;
use App\Models\SpecialistAssignment;
use App\Models\Staff;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Canonical relationship creation for service-delivering professionals.
 *
 * Shared by direct team-member creation (StaffController::store), invitation
 * acceptance (InvitationController) and the Team member details controls so
 * every path produces the SAME structure:
 *
 *   Staff ──(specialist_assignments.staff_id)──> SpecialistAssignment
 *              └──> Specialist (global identity) ──> Profession (registry)
 *
 * Boundaries (never crossed here):
 *  - NO ProviderUser access role and NO Organization membership is created
 *    (authority belongs to ProviderUser.role — see ProviderUserAccessService).
 *  - NO independent Specialist membership, trial, plan or billing state is
 *    touched (employed professionals are not independent operators).
 *  - Identity reuse is by VERIFIED identity only: an existing assignment
 *    linked to this Staff row, a SpecialistAccount linked to this Staff
 *    member's User, or a matching e-mail — never display-name matching.
 */
class WorkforceProfessionalService
{
    /**
     * Create or reuse the Specialist identity and the active SpecialistAssignment
     * linked to an existing Staff relationship. Idempotent.
     *
     * @return array{specialist: Specialist, assignment: SpecialistAssignment, created: bool}
     */
    public function ensureProfessional(Staff $staff, ?string $professionId = null): array
    {
        return DB::transaction(function () use ($staff, $professionId) {
            $specialist = $this->resolveSpecialist($staff);
            $created = false;

            if (!$specialist) {
                $specialist = Specialist::create([
                    'name'        => $staff->name,
                    'phone'       => $staff->phone ?? null,
                    'email'       => $staff->email ?? null,
                    'specialties' => [],
                    'active'      => true,
                ]);
                $created = true;
            } elseif (!$specialist->active) {
                // Reusing an existing global identity never deletes it — it is
                // simply reactivated for service delivery.
                $specialist->update(['active' => true]);
            }

            if ($professionId) {
                $this->attachProfession($specialist, $professionId);
            }

            // Reuse the existing workplace assignment before creating one.
            // Preference: linked to this Staff row → unlinked → any other at
            // this provider (legacy rows). The link is then repaired to the
            // canonical staff_id.
            $assignment = SpecialistAssignment::where('specialist_id', $specialist->id)
                ->where('provider_id', $staff->provider_id)
                ->orderByRaw('case when staff_id = ? then 0 when staff_id is null then 1 else 2 end', [$staff->id])
                ->first();

            if (!$assignment) {
                $assignment = SpecialistAssignment::create([
                    'specialist_id'   => $specialist->id,
                    'staff_id'        => $staff->id,
                    'provider_id'     => $staff->provider_id,
                    // Location authority: only the Staff member's own location
                    // (or provider-wide when none) — never widened here.
                    'location_id'     => $staff->location_id,
                    'role'            => 'SPECIALIST',
                    'employment_type' => 'EMPLOYEE',
                    'is_primary'      => false,
                    'status'          => 'ACTIVE',
                    'starts_at'       => now()->toDateString(),
                ]);
            } else {
                $update = [];
                if ((string) $assignment->staff_id !== (string) $staff->id) {
                    $update['staff_id'] = $staff->id;
                }
                if (strtoupper((string) $assignment->status) !== 'ACTIVE') {
                    $update['status'] = 'ACTIVE';
                    $update['starts_at'] = $assignment->starts_at ?? now()->toDateString();
                    $update['ends_at'] = null;
                }
                if ($update) {
                    $assignment->update($update);
                }
            }

            return ['specialist' => $specialist, 'assignment' => $assignment, 'created' => $created];
        });
    }

    /**
     * Attach a canonical-registry profession to a Specialist identity.
     * Never creates a profession; unknown ids are ignored (validated upstream).
     */
    public function attachProfession(Specialist $specialist, string $professionId): void
    {
        if (!Profession::whereKey($professionId)->exists()) {
            return;
        }

        $hasAny = DB::table('profession_specialist')
            ->where('specialist_id', $specialist->id)
            ->exists();

        DB::table('profession_specialist')->insertOrIgnore([
            'specialist_id' => $specialist->id,
            'profession_id' => $professionId,
            'is_primary' => !$hasAny,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Deactivate the workplace professional assignment only.
     *
     * Preserves: the Staff relationship, workspace access, the global
     * Specialist identity, every existing appointment and all financial
     * history. Removing service delivery eligibility never rewrites the past.
     *
     * @return int number of assignments deactivated
     */
    public function deactivateProfessional(Staff $staff): int
    {
        return SpecialistAssignment::where('provider_id', $staff->provider_id)
            ->where('staff_id', $staff->id)
            ->whereRaw("upper(status) = 'ACTIVE'")
            ->update(['status' => 'INACTIVE', 'updated_at' => now()]);
    }

    /**
     * Unresolved future appointments for this Staff member's professional
     * identity — surfaced by the UI BEFORE a deactivation is confirmed.
     *
     * @return array<int, array{date: string, time: ?string, status: string, customer: ?string}>
     */
    public function futureBookings(Staff $staff): array
    {
        $specialistIds = SpecialistAssignment::where('provider_id', $staff->provider_id)
            ->where('staff_id', $staff->id)
            ->pluck('specialist_id');

        if ($specialistIds->isEmpty()) {
            return [];
        }

        return DB::table('bookings')
            ->where('provider_id', $staff->provider_id)
            ->whereIn('specialist_id', $specialistIds)
            ->whereNotNull('date')
            ->where('date', '>=', now()->toDateString())
            ->whereNotIn('status', ['cancelled', 'canceled', 'rejected', 'completed', 'no_show', 'expired'])
            ->orderBy('date')
            ->orderBy('time')
            ->limit(20)
            ->get(['date', 'time', 'status', 'customer_id'])
            ->map(fn ($b) => [
                'date'     => (string) $b->date,
                'time'     => $b->time ?? null,
                'status'   => (string) $b->status,
                'customer' => $b->customer_id ? (string) $b->customer_id : null,
            ])
            ->all();
    }

    /**
     * Verified-identity resolution order — NEVER display name:
     *  1. An assignment already linked to this Staff row (any status).
     *  2. A SpecialistAccount linked to this Staff member's User account.
     *  3. A Specialist with the same verified e-mail (the e-mail is the
     *     canonical cross-account identity used by invitation acceptance).
     */
    private function resolveSpecialist(Staff $staff): ?Specialist
    {
        $byAssignment = SpecialistAssignment::where('provider_id', $staff->provider_id)
            ->where('staff_id', $staff->id)
            ->value('specialist_id');

        if ($byAssignment) {
            return Specialist::find($byAssignment);
        }

        if ($staff->email) {
            // Specialist accounts are e-mail-keyed (no user_id column); the
            // account e-mail is the verified identity link.
            $accountId = DB::table('specialist_accounts')
                ->whereRaw('lower(email) = ?', [mb_strtolower((string) $staff->email)])
                ->value('specialist_id');
            if ($accountId) {
                return Specialist::find($accountId);
            }
        }

        if ($staff->email) {
            $match = Specialist::whereRaw('lower(email) = ?', [mb_strtolower($staff->email)])
                ->orderByDesc('active')
                ->first();
            if ($match) {
                return $match;
            }
        }

        return null;
    }
}
