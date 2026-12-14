<?php

namespace App\Services;

use App\Domain\Specialist\VerificationStatus;
use App\Models\Organization;
use App\Models\PlatformEcosystemAuditLog;
use App\Models\SpecialistSubscription;
use App\Models\Subscription;
use App\Support\TenantBootstrap;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * PlatformEcosystemService
 *
 * Authoritative, cross-tenant (BYPASSRLS) read + safe lifecycle administration
 * for the PO-3 Ecosystem & Commercial modules:
 *
 *   - Organizations        (Platform -> Organizations -> Providers -> Locations)
 *   - Independent Specialists (global professional identities)
 *   - Customers            (privacy-conscious portal directory)
 *   - Ecosystem overview statistics
 *
 * Design constraints honoured here:
 *  - Aggregates are computed with SQL COUNT/GROUP BY — full tables are never
 *    loaded into memory.
 *  - A Specialist is one row in `specialists`; multiple assignments never
 *    produce duplicate directory entries.
 *  - Mutations are strictly non-destructive: no deletion, no ownership
 *    takeover, no silent reassignment, no cross-Provider customer merging.
 *  - Every mutation is recorded with actor identity, previous values, new
 *    values and reason. Passwords, hashes, tokens and payment secrets are never
 *    returned.
 */
class PlatformEcosystemService
{
    public function adminConnection(): string
    {
        return TenantBootstrap::connectionName();
    }

    // =========================================================================
    // Overview statistics
    // =========================================================================

    /**
     * Authoritative ecosystem totals using SQL aggregates only.
     */
    public function getOverviewStats(): array
    {
        $db = DB::connection($this->adminConnection());

        $totalOrganizations = (int) $db->table('organizations')->whereNull('deleted_at')->count();
        $totalProviders     = (int) $db->table('providers')->count();
        $totalLocations     = (int) $db->table('locations')->count();
        // One row per global Specialist identity; assignments are counted
        // separately and never inflate this figure.
        $totalSpecialists   = (int) $db->table('specialists')->count();
        $totalCustomers     = (int) $db->table('customers')->count();

        $now = Carbon::now();

        $orgActive  = (int) $db->table('subscriptions')->whereIn('status', Subscription::LIVE_STATUSES)->count();
        $specActive = (int) $db->table('specialist_subscriptions')->whereIn('status', SpecialistSubscription::LIVE_STATUSES)->count();

        $orgTrials = (int) $db->table('subscriptions')
            ->where('status', 'trialing')
            ->whereNotNull('trial_ends_at')
            ->where('trial_ends_at', '>', $now)
            ->count();
        $specTrials = (int) $db->table('specialist_subscriptions')
            ->where('status', 'trialing')
            ->whereNotNull('trial_ends_at')
            ->where('trial_ends_at', '>', $now)
            ->count();

        $orgExpired  = (int) $db->table('subscriptions')->where('status', 'expired')->count();
        $specExpired = (int) $db->table('specialist_subscriptions')->where('status', 'expired')->count();

        return [
            'totals' => [
                'organizations'           => $totalOrganizations,
                'providers'               => $totalProviders,
                'locations'               => $totalLocations,
                'independent_specialists' => $totalSpecialists,
                'customers'               => $totalCustomers,
            ],
            'subscriptions' => [
                'organization' => [
                    'active'   => $orgActive,
                    'trialing' => $orgTrials,
                    'expired'  => $orgExpired,
                ],
                'specialist' => [
                    'active'   => $specActive,
                    'trialing' => $specTrials,
                    'expired'  => $specExpired,
                ],
            ],
            'active_trials' => [
                'organization' => $orgTrials,
                'specialist'   => $specTrials,
                'total'        => $orgTrials + $specTrials,
            ],
            'package_distribution' => [
                'organization' => $this->planDistribution($db, 'subscriptions'),
                'specialist'   => $this->planDistribution($db, 'specialist_subscriptions'),
            ],
            'definitions' => [
                'independent_specialists' => 'Distinct global Specialist identities (specialists rows), not assignments.',
                'active_subscription'     => 'Status in trialing | active | past_due for the respective billing domain.',
                'active_trial'            => 'Status trialing with an unexpired trial_ends_at.',
            ],
        ];
    }

    /**
     * Live package distribution for a billing domain, grouped by plan.
     */
    private function planDistribution($db, string $table): array
    {
        $rows = $db->table($table . ' as s')
            ->join('plans as p', 'p.id', '=', 's.plan_id')
            ->whereIn('s.status', Subscription::LIVE_STATUSES)
            ->select('p.id as plan_id', 'p.name as plan_name', 'p.provider_type', 'p.currency')
            ->selectRaw('count(*) as subscriptions_count')
            ->groupBy('p.id', 'p.name', 'p.provider_type', 'p.currency')
            ->orderByDesc('subscriptions_count')
            ->get();

        return $rows->map(fn ($r) => [
            'plan_id'             => $r->plan_id,
            'plan_name'           => $r->plan_name,
            'provider_type'       => $r->provider_type,
            'currency'            => $r->currency,
            'subscriptions_count' => (int) $r->subscriptions_count,
        ])->all();
    }

    // =========================================================================
    // Organizations
    // =========================================================================

    public function listOrganizations(array $filters): array
    {
        $db = DB::connection($this->adminConnection());
        $perPage = $this->perPage($filters);
        $page = $this->page($filters);

        $query = $db->table('organizations as o')
            ->whereNull('o.deleted_at')
            ->select([
                'o.id', 'o.name', 'o.slug', 'o.type', 'o.status', 'o.email', 'o.created_at',
                'o.owner_user_id', 'o.owner_specialist_account_id',
            ])
            ->selectSub(fn ($sub) => $sub->from('providers')
                ->whereColumn('providers.organization_id', 'o.id')->selectRaw('count(*)'), 'providers_count')
            ->selectSub(fn ($sub) => $sub->from('locations')
                ->join('providers as lp', 'lp.id', '=', 'locations.provider_id')
                ->whereColumn('lp.organization_id', 'o.id')->selectRaw('count(*)'), 'locations_count')
            ->selectSub(fn ($sub) => $sub->from('organization_memberships')
                ->whereColumn('organization_memberships.organization_id', 'o.id')->selectRaw('count(*)'), 'memberships_count');

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $term = '%' . strtolower($search) . '%';
            $query->where(function ($w) use ($term) {
                $w->whereRaw('lower(o.name) like ?', [$term])
                    ->orWhereRaw('lower(o.slug) like ?', [$term])
                    ->orWhereRaw("lower(coalesce(o.email, '')) like ?", [$term]);
            });
        }

        $status = (string) ($filters['status'] ?? '');
        if (in_array($status, [Organization::STATUS_ACTIVE, Organization::STATUS_SUSPENDED, Organization::STATUS_INACTIVE], true)) {
            $query->where('o.status', $status);
        }

        $type = (string) ($filters['type'] ?? '');
        if (in_array($type, [Organization::TYPE_BUSINESS, Organization::TYPE_PERSONAL], true)) {
            $query->where('o.type', $type);
        }

        $paginator = $query->orderByDesc('o.created_at')->paginate($perPage, ['*'], 'page', $page);

        $items = collect($paginator->items());
        $ownerMap = $this->resolveOwnerMap($db, $items);
        $subsMap = $this->resolveOrganizationSubscriptions($db, $items->pluck('id')->all());

        $paginator->setCollection(
            $items->map(fn ($row) => $this->presentOrganizationRow($row, $ownerMap, $subsMap))
        );

        return $this->presentPaginator($paginator);
    }

    /**
     * Full Organization detail with clearly separated sections.
     */
    public function getOrganizationDetail(string $id): ?array
    {
        $db = DB::connection($this->adminConnection());

        $org = $db->table('organizations')->where('id', $id)->whereNull('deleted_at')->first();
        if (!$org) {
            return null;
        }

        // Owner principal (exactly one of User / SpecialistAccount)
        $owner = ['kind' => 'unassigned', 'id' => null, 'name' => null, 'email' => null, 'status' => null];
        if ($org->owner_user_id) {
            $u = $db->table('users')->where('id', $org->owner_user_id)
                ->select('id', 'name', 'email', 'status')->first();
            if ($u) {
                $owner = ['kind' => 'user', 'id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'status' => $u->status];
            }
        } elseif ($org->owner_specialist_account_id) {
            $a = $db->table('specialist_accounts as sa')
                ->leftJoin('specialists as sp', 'sp.id', '=', 'sa.specialist_id')
                ->where('sa.id', $org->owner_specialist_account_id)
                ->select('sa.id', 'sa.email', 'sa.is_active', 'sp.name as specialist_name')
                ->first();
            if ($a) {
                $owner = [
                    'kind'   => 'specialist',
                    'id'     => $a->id,
                    'name'   => $a->specialist_name,
                    'email'  => $a->email,
                    'status' => $a->is_active ? 'active' : 'inactive',
                ];
            }
        }

        $memberships = $db->table('organization_memberships as m')
            ->leftJoin('users as u', 'u.id', '=', 'm.user_id')
            ->leftJoin('specialist_accounts as sa', 'sa.id', '=', 'm.specialist_account_id')
            ->leftJoin('specialists as sp', 'sp.id', '=', 'sa.specialist_id')
            ->where('m.organization_id', $id)
            ->select(
                'm.id', 'm.role', 'm.status', 'm.invited_at', 'm.accepted_at',
                'm.user_id', 'm.specialist_account_id',
                'u.name as user_name', 'u.email as user_email',
                'sp.name as specialist_name', 'sa.email as specialist_email'
            )
            ->orderByRaw("CASE m.role WHEN 'org_owner' THEN 0 WHEN 'org_admin' THEN 1 ELSE 2 END")
            ->orderBy('m.created_at')
            ->get()
            ->map(fn ($m) => [
                'id'          => $m->id,
                'principal'   => $m->user_id ? 'user' : 'specialist',
                'name'        => $m->user_id ? $m->user_name : $m->specialist_name,
                'email'       => $m->user_id ? $m->user_email : $m->specialist_email,
                'role'        => $m->role,
                'status'      => $m->status,
                'invited_at'  => $m->invited_at,
                'accepted_at' => $m->accepted_at,
            ])->all();

        $providers = $db->table('providers as p')
            ->leftJoin('provider_types as pt', 'pt.id', '=', 'p.provider_type_id')
            ->where('p.organization_id', $id)
            ->select(
                'p.id', 'p.display_name', 'p.slug', 'p.status', 'p.active', 'p.created_at',
                'pt.key as provider_type_key', 'pt.name as provider_type_name'
            )
            ->selectSub(fn ($sub) => $sub->from('locations')
                ->whereColumn('locations.provider_id', 'p.id')->selectRaw('count(*)'), 'locations_count')
            ->orderBy('p.created_at')
            ->get()
            ->map(fn ($p) => [
                'id'                => $p->id,
                'display_name'      => $p->display_name,
                'slug'              => $p->slug,
                'status'            => $p->status,
                'active'            => (bool) $p->active,
                'provider_type_key' => $p->provider_type_key,
                'provider_type_name' => $p->provider_type_name,
                'locations_count'   => (int) $p->locations_count,
                'created_at'        => $p->created_at,
            ])->all();

        $locationsTotal = (int) $db->table('locations as l')
            ->join('providers as p', 'p.id', '=', 'l.provider_id')
            ->where('p.organization_id', $id)->count();

        $locations = $db->table('locations as l')
            ->join('providers as p', 'p.id', '=', 'l.provider_id')
            ->where('p.organization_id', $id)
            ->select(
                'l.id', 'l.name', 'l.slug', 'l.city', 'l.country', 'l.is_primary', 'l.is_active',
                'p.id as provider_id', 'p.display_name as provider_name'
            )
            ->orderBy('p.display_name')->orderByDesc('l.is_primary')
            ->limit(200)
            ->get()
            ->map(fn ($l) => [
                'id'            => $l->id,
                'name'          => $l->name,
                'slug'          => $l->slug,
                'city'          => $l->city,
                'country'       => $l->country,
                'is_primary'    => (bool) $l->is_primary,
                'is_active'     => (bool) $l->is_active,
                'provider_id'   => $l->provider_id,
                'provider_name' => $l->provider_name,
            ])->all();

        $subscriptions = $db->table('subscriptions as s')
            ->leftJoin('plans as p', 'p.id', '=', 's.plan_id')
            ->where('s.organization_id', $id)
            ->select(
                's.id', 's.plan_id', 'p.name as plan_name', 'p.provider_type as plan_provider_type',
                's.status', 's.billing_cycle', 's.trial_ends_at', 's.starts_at', 's.ends_at',
                's.renews_at', 's.cancelled_at', 's.created_at', 's.metadata', 's.is_grandfathered'
            )
            ->orderByDesc('s.created_at')
            ->limit(50)
            ->get()
            ->map(fn ($s) => $this->presentSubscriptionRow($s, 'organization'))->all();

        $invoices = $db->table('invoices as i')
            ->join('subscriptions as s', 's.id', '=', 'i.subscription_id')
            ->where('s.organization_id', $id)
            ->select(
                'i.id', 'i.invoice_number', 'i.status', 'i.billing_purpose', 'i.currency',
                'i.total', 'i.due_date', 'i.expires_at', 'i.paid_at', 'i.created_at'
            )
            ->selectSub(fn ($sub) => $sub->from('invoice_payments')
                ->whereColumn('invoice_payments.invoice_id', 'i.id')->selectRaw('count(*)'), 'payment_attempts')
            ->orderByDesc('i.created_at')
            ->limit(50)
            ->get()
            ->map(fn ($i) => [
                'id'               => $i->id,
                'invoice_number'   => $i->invoice_number,
                'status'           => $i->status,
                'billing_purpose'  => $i->billing_purpose,
                'currency'         => $i->currency,
                'total'            => (float) $i->total,
                'due_date'         => $i->due_date,
                'expires_at'       => $i->expires_at,
                'paid_at'          => $i->paid_at,
                'payment_attempts' => (int) $i->payment_attempts,
                'created_at'       => $i->created_at,
            ])->all();

        $subscriptionCount = (int) $db->table('subscriptions')->where('organization_id', $id)->count();

        return [
            'organization' => [
                'id'             => $org->id,
                'name'           => $org->name,
                'slug'           => $org->slug,
                'type'           => $org->type,
                'status'         => $org->status,
                'email'          => $org->email,
                'phone'          => $org->phone,
                'description'    => $org->description,
                'registered_at'  => $org->created_at,
                'owner'          => $owner,
            ],
            'memberships'  => $memberships,
            'providers'    => $providers,
            'locations'    => $locations,
            'locations_total' => $locationsTotal,
            'subscriptions' => $subscriptions,
            'subscriptions_total' => $subscriptionCount,
            'invoices'     => $invoices,
            'administrative_activity' => $this->administrativeActivity(
                $db, PlatformEcosystemAuditLog::DOMAIN_ORGANIZATION, $id
            ),
        ];
    }

    /**
     * Safe, non-destructive Organization lifecycle status change.
     *
     * Never changes ownership, never reassigns Providers and never deletes.
     */
    public function updateOrganizationStatus(string $id, string $status, string $reason, $actor): array
    {
        $allowed = [Organization::STATUS_ACTIVE, Organization::STATUS_SUSPENDED, Organization::STATUS_INACTIVE];
        if (!in_array($status, $allowed, true)) {
            throw ValidationException::withMessages(['status' => ['Unsupported organization status.']]);
        }

        $conn = $this->adminConnection();
        $db = DB::connection($conn);

        $org = $db->table('organizations')->where('id', $id)->whereNull('deleted_at')->first();
        if (!$org) {
            return ['found' => false];
        }

        $previous = $org->status;
        if ($previous === $status) {
            throw ValidationException::withMessages([
                'status' => ["Organization is already {$status}."],
            ]);
        }

        $db->table('organizations')->where('id', $id)->update([
            'status'     => $status,
            'updated_at' => now(),
        ]);

        $this->recordAudit($conn, [
            'action'         => PlatformEcosystemAuditLog::ACTION_ORGANIZATION_STATUS_CHANGED,
            'subject_domain' => PlatformEcosystemAuditLog::DOMAIN_ORGANIZATION,
            'subject_type'   => 'organization',
            'subject_id'     => $id,
            'subject_label'  => $org->name,
            'previous_values' => ['status' => $previous],
            'new_values'     => ['status' => $status],
            'reason'         => $reason,
        ], $actor);

        return ['found' => true, 'previous' => $previous, 'status' => $status];
    }

    // =========================================================================
    // Independent Specialists
    // =========================================================================

    /**
     * Searchable, paginated directory of global Specialist identities.
     * Each specialist appears exactly once regardless of assignment count.
     */
    public function listSpecialists(array $filters): array
    {
        $db = DB::connection($this->adminConnection());
        $perPage = $this->perPage($filters);
        $page = $this->page($filters);

        $query = $db->table('specialists as sp')
            ->leftJoin('specialist_accounts as sa', 'sa.specialist_id', '=', 'sp.id')
            ->leftJoin('providers as p', 'p.id', '=', 'sp.provider_id')
            ->leftJoin('provider_types as pt', 'pt.id', '=', 'p.provider_type_id')
            ->select([
                'sp.id', 'sp.name', 'sp.email', 'sp.phone', 'sp.handle', 'sp.specialties',
                'sp.verification_status', 'sp.verified_at', 'sp.active', 'sp.created_at',
                'sa.id as account_id', 'sa.email as account_email', 'sa.is_active as account_is_active',
                'sa.onboarding_completed_at',
                'p.id as provider_id', 'p.display_name as provider_name', 'pt.key as provider_type',
                'pt.is_independent as provider_type_is_independent',
            ])
            // The specialists table has no `role` column; a specialist's role
            // comes from their primary (most recent) Provider assignment.
            ->selectSub(fn ($sub) => $sub->from('specialist_assignments')
                ->whereColumn('specialist_assignments.specialist_id', 'sp.id')
                ->orderByDesc('is_primary')->orderByDesc('created_at')
                ->limit(1)->select('role'), 'assignment_role')
            ->selectSub(fn ($sub) => $sub->from('specialist_assignments')
                ->whereColumn('specialist_assignments.specialist_id', 'sp.id')->selectRaw('count(*)'), 'assignments_count')
            ->selectSub(fn ($sub) => $sub->from('specialist_assignments')
                ->whereColumn('specialist_assignments.specialist_id', 'sp.id')
                ->whereRaw(\App\Models\SpecialistAssignment::ELIGIBLE_SQL)->selectRaw('count(*)'), 'assignments_active_count')
            ->selectSub(fn ($sub) => $sub->from('specialist_assignments')
                ->whereColumn('specialist_assignments.specialist_id', 'sp.id')
                ->selectRaw('count(distinct provider_id)'), 'assigned_providers_count')
            ->selectSub(fn ($sub) => $sub->from('specialist_assignments')
                ->whereColumn('specialist_assignments.specialist_id', 'sp.id')
                ->selectRaw('count(distinct location_id)'), 'assigned_locations_count');

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $term = '%' . strtolower($search) . '%';
            $query->where(function ($w) use ($term) {
                $w->whereRaw('lower(sp.name) like ?', [$term])
                    ->orWhereRaw("lower(coalesce(sp.email, '')) like ?", [$term])
                    ->orWhereRaw("lower(coalesce(sp.handle, '')) like ?", [$term])
                    ->orWhereRaw("coalesce(sp.phone, '') like ?", ['%' . $search . '%'])
                    ->orWhereRaw("lower(coalesce(sa.email, '')) like ?", [$term]);
            });
        }

        $verification = (string) ($filters['verification_status'] ?? '');
        if ($verification !== '' && VerificationStatus::tryFrom($verification) !== null) {
            $query->where('sp.verification_status', $verification);
        }

        $accountStatus = (string) ($filters['account_status'] ?? '');
        if ($accountStatus === 'linked') {
            $query->whereNotNull('sa.id');
        } elseif ($accountStatus === 'active') {
            $query->where('sa.is_active', true);
        } elseif ($accountStatus === 'inactive') {
            $query->where('sa.is_active', false);
        } elseif ($accountStatus === 'none') {
            $query->whereNull('sa.id');
        }

        if (($filters['independent_only'] ?? false)) {
            $query->where(function ($w) {
                $w->where('pt.is_independent', true)
                    ->orWhereIn('pt.key', ['independent_specialist', 'specialist']);
            });
        }

        $paginator = $query->orderByDesc('sp.created_at')->paginate($perPage, ['*'], 'page', $page);
        $paginator->setCollection(collect($paginator->items())->map(fn ($row) => $this->presentSpecialistRow($row)));

        return $this->presentPaginator($paginator);
    }

    public function getSpecialistDetail(string $id): ?array
    {
        $db = DB::connection($this->adminConnection());

        $sp = $db->table('specialists')->where('id', $id)->first();
        if (!$sp) {
            return null;
        }

        $account = $db->table('specialist_accounts')
            ->where('specialist_id', $id)
            ->select('id', 'email', 'phone', 'is_active', 'onboarding_completed_at', 'created_at')
            ->first();

        $provider = null;
        if ($sp->provider_id) {
            $p = $db->table('providers as p')
                ->leftJoin('provider_types as pt', 'pt.id', '=', 'p.provider_type_id')
                ->where('p.id', $sp->provider_id)
                ->select('p.id', 'p.display_name', 'p.slug', 'p.status', 'p.active', 'pt.key as provider_type', 'pt.name as provider_type_name')
                ->first();
            if ($p) {
                $provider = [
                    'id'                 => $p->id,
                    'display_name'       => $p->display_name,
                    'slug'               => $p->slug,
                    'status'             => $p->status,
                    'active'             => (bool) $p->active,
                    'provider_type'      => $p->provider_type,
                    'provider_type_name' => $p->provider_type_name,
                ];
            }
        }

        $assignments = $db->table('specialist_assignments as a')
            ->leftJoin('providers as p', 'p.id', '=', 'a.provider_id')
            ->leftJoin('locations as l', 'l.id', '=', 'a.location_id')
            ->where('a.specialist_id', $id)
            ->select(
                'a.id', 'a.status', 'a.is_primary', 'a.starts_at', 'a.ends_at',
                'p.id as provider_id', 'p.display_name as provider_name', 'p.status as provider_status',
                'l.id as location_id', 'l.name as location_name', 'l.city as location_city'
            )
            ->orderByDesc('a.is_primary')
            ->orderBy('p.display_name')
            ->limit(200)
            ->get()
            ->map(fn ($a) => [
                'id'              => $a->id,
                'status'          => $a->status,
                'is_primary'      => (bool) $a->is_primary,
                'starts_at'       => $a->starts_at,
                'ends_at'         => $a->ends_at,
                'provider_id'     => $a->provider_id,
                'provider_name'   => $a->provider_name,
                'provider_status' => $a->provider_status,
                'location_id'     => $a->location_id,
                'location_name'   => $a->location_name,
                'location_city'   => $a->location_city,
            ])->all();

        $subscriptions = $db->table('specialist_subscriptions as s')
            ->leftJoin('plans as p', 'p.id', '=', 's.plan_id')
            ->where('s.specialist_id', $id)
            ->select(
                's.id', 's.plan_id', 'p.name as plan_name', 'p.provider_type as plan_provider_type',
                's.status', 's.billing_cycle', 's.trial_ends_at', 's.starts_at', 's.ends_at',
                's.renews_at', 's.cancelled_at', 's.created_at', 's.metadata', 's.is_grandfathered'
            )
            ->orderByDesc('s.created_at')
            ->limit(50)
            ->get()
            ->map(fn ($s) => $this->presentSubscriptionRow($s, 'specialist'))->all();

        $trials = $db->table('specialist_trials as t')
            ->leftJoin('plans as p', 'p.id', '=', 't.plan_id')
            ->where('t.specialist_id', $id)
            ->select('t.id', 't.plan_id', 'p.name as plan_name', 't.started_at', 't.trial_ends_at', 't.created_at')
            ->orderByDesc('t.created_at')
            ->limit(20)
            ->get()
            ->map(fn ($t) => [
                'id'            => $t->id,
                'plan_id'       => $t->plan_id,
                'plan_name'     => $t->plan_name,
                'started_at'    => $t->started_at,
                'trial_ends_at' => $t->trial_ends_at,
                'created_at'    => $t->created_at,
            ])->all();

        $invoices = $db->table('specialist_invoices as i')
            ->where('i.specialist_id', $id)
            ->select(
                'i.id', 'i.invoice_number', 'i.status', 'i.billing_purpose', 'i.billing_cycle',
                'i.currency', 'i.total', 'i.period_starts_at', 'i.period_ends_at',
                'i.expires_at', 'i.paid_at', 'i.created_at'
            )
            ->orderByDesc('i.created_at')
            ->limit(50)
            ->get()
            ->map(fn ($i) => [
                'id'               => $i->id,
                'invoice_number'   => $i->invoice_number,
                'status'           => $i->status,
                'billing_purpose'  => $i->billing_purpose,
                'billing_cycle'    => $i->billing_cycle,
                'currency'         => $i->currency,
                'total'            => (float) $i->total,
                'period_starts_at' => $i->period_starts_at,
                'period_ends_at'   => $i->period_ends_at,
                'expires_at'       => $i->expires_at,
                'paid_at'          => $i->paid_at,
                'created_at'       => $i->created_at,
            ])->all();

        $verifications = $db->table('specialist_verifications as v')
            ->where('v.specialist_id', $id)
            ->select('v.id', 'v.status', 'v.previous_status', 'v.reason', 'v.reviewed_at', 'v.expires_at', 'v.created_at')
            ->orderByDesc('v.created_at')
            ->limit(30)
            ->get()
            ->map(fn ($v) => [
                'id'              => $v->id,
                'status'          => $v->status,
                'previous_status' => $v->previous_status,
                'reason'          => $v->reason,
                'reviewed_at'     => $v->reviewed_at,
                'expires_at'      => $v->expires_at,
                'created_at'      => $v->created_at,
            ])->all();

        return [
            'specialist' => [
                'id'                  => $sp->id,
                'name'                => $sp->name,
                'email'               => $sp->email,
                'phone'               => $sp->phone,
                'handle'              => $sp->handle,
                'headline'            => $sp->headline,
                // No `role` column exists on specialists — derive it from the
                // primary Provider assignment (see listSpecialists).
                'role'                => $db->table('specialist_assignments')
                    ->where('specialist_id', $id)
                    ->orderByDesc('is_primary')
                    ->orderByDesc('created_at')
                    ->value('role'),
                'specialties'         => $this->decodeJson($sp->specialties) ?? [],
                'verification_status' => $this->verificationValue($sp->verification_status),
                'verified_at'         => $sp->verified_at,
                'active'              => (bool) $sp->active,
                'registered_at'       => $sp->created_at,
            ],
            'account' => $account ? [
                'id'                      => $account->id,
                'email'                   => $account->email,
                'phone'                   => $account->phone,
                'is_active'               => (bool) $account->is_active,
                'onboarding_completed_at' => $account->onboarding_completed_at,
                'created_at'              => $account->created_at,
            ] : null,
            'provider'      => $provider,
            'assignments'   => $assignments,
            'subscriptions' => $subscriptions,
            'trials'        => $trials,
            'invoices'      => $invoices,
            'verifications' => $verifications,
            'administrative_activity' => $this->administrativeActivity(
                $db, PlatformEcosystemAuditLog::DOMAIN_SPECIALIST, $id
            ),
        ];
    }

    /**
     * Update a Specialist's professional verification status.
     * Reuses the canonical VerificationStatus domain enum; never invents states.
     */
    public function updateSpecialistVerification(string $id, string $status, string $reason, $actor): array
    {
        $statusEnum = VerificationStatus::tryFrom($status);
        if ($statusEnum === null) {
            throw ValidationException::withMessages(['status' => ['Unsupported verification status.']]);
        }

        $conn = $this->adminConnection();
        $db = DB::connection($conn);

        $sp = $db->table('specialists')->where('id', $id)->first();
        if (!$sp) {
            return ['found' => false];
        }

        $previous = $this->verificationValue($sp->verification_status);
        if ($previous === $status) {
            throw ValidationException::withMessages(['status' => ["Specialist verification is already {$status}."]]);
        }

        $update = [
            'verification_status' => $status,
            'updated_at'          => now(),
        ];
        if ($statusEnum->isVerified()) {
            $update['verified_at'] = $sp->verified_at ?: now();
        }

        $db->table('specialists')->where('id', $id)->update($update);

        $this->recordAudit($conn, [
            'action'          => PlatformEcosystemAuditLog::ACTION_SPECIALIST_VERIFICATION_UPDATED,
            'subject_domain'  => PlatformEcosystemAuditLog::DOMAIN_SPECIALIST,
            'subject_type'    => 'specialist',
            'subject_id'      => $id,
            'subject_label'   => $sp->name,
            'previous_values' => ['verification_status' => $previous],
            'new_values'      => ['verification_status' => $status],
            'reason'          => $reason,
        ], $actor);

        return ['found' => true, 'previous' => $previous, 'status' => $status];
    }

    /**
     * Activate or deactivate the Specialist's login account.
     * Purely a lifecycle flag — never deletes the account or its history.
     */
    public function updateSpecialistAccountStatus(string $specialistId, bool $isActive, string $reason, $actor): array
    {
        $conn = $this->adminConnection();
        $db = DB::connection($conn);

        $account = $db->table('specialist_accounts')->where('specialist_id', $specialistId)
            ->select('id', 'email', 'is_active')->first();
        if (!$account) {
            return ['found' => false, 'account' => null];
        }

        $previous = (bool) $account->is_active;
        if ($previous === $isActive) {
            throw ValidationException::withMessages([
                'is_active' => ['Specialist account is already ' . ($isActive ? 'active' : 'inactive') . '.'],
            ]);
        }

        $db->table('specialist_accounts')->where('id', $account->id)->update([
            'is_active'  => $isActive,
            'updated_at' => now(),
        ]);

        $this->recordAudit($conn, [
            'action'          => PlatformEcosystemAuditLog::ACTION_SPECIALIST_ACCOUNT_STATUS_CHANGED,
            'subject_domain'  => PlatformEcosystemAuditLog::DOMAIN_SPECIALIST,
            'subject_type'    => 'specialist_account',
            'subject_id'      => $specialistId,
            'subject_label'   => $account->email,
            'previous_values' => ['is_active' => $previous],
            'new_values'      => ['is_active' => $isActive],
            'reason'          => $reason,
        ], $actor);

        return ['found' => true, 'account' => $account->id, 'previous' => $previous, 'is_active' => $isActive];
    }

    // =========================================================================
    // Customers (privacy-conscious)
    // =========================================================================

    public function listCustomers(array $filters): array
    {
        $db = DB::connection($this->adminConnection());
        $perPage = $this->perPage($filters);
        $page = $this->page($filters);

        $query = $db->table('customers as c')
            ->leftJoin('portal_accounts as pa', 'pa.customer_id', '=', 'c.id')
            ->select([
                'c.id', 'c.name', 'c.email', 'c.phone', 'c.is_guest', 'c.guest_provider_id', 'c.created_at',
                'pa.id as portal_account_id', 'pa.email as portal_email', 'pa.email_verified_at',
            ])
            ->selectSub(fn ($sub) => $sub->from('customer_providers')
                ->whereColumn('customer_providers.customer_id', 'c.id')->selectRaw('count(*)'), 'providers_count')
            ->selectSub(fn ($sub) => $sub->from('bookings')
                ->whereColumn('bookings.customer_id', 'c.id')->selectRaw('count(*)'), 'bookings_count');

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $term = '%' . strtolower($search) . '%';
            $query->where(function ($w) use ($term) {
                $w->whereRaw('lower(c.name) like ?', [$term])
                    ->orWhereRaw("lower(coalesce(c.email, '')) like ?", [$term])
                    ->orWhereRaw("coalesce(c.phone, '') like ?", ['%' . $search . '%']);
            });
        }

        $accountStatus = (string) ($filters['account_status'] ?? '');
        if ($accountStatus === 'portal') {
            $query->whereNotNull('pa.id');
        } elseif ($accountStatus === 'no_portal') {
            $query->whereNull('pa.id');
        }

        $identity = (string) ($filters['identity'] ?? '');
        if ($identity === 'guest') {
            $query->where('c.is_guest', true);
        } elseif ($identity === 'registered') {
            $query->where('c.is_guest', false);
        }

        $paginator = $query->orderByDesc('c.created_at')->paginate($perPage, ['*'], 'page', $page);
        $paginator->setCollection(collect($paginator->items())->map(fn ($row) => $this->presentCustomerRow($row)));

        return $this->presentPaginator($paginator);
    }

    public function getCustomerDetail(string $id): ?array
    {
        $db = DB::connection($this->adminConnection());

        $c = $db->table('customers as c')
            ->leftJoin('portal_accounts as pa', 'pa.customer_id', '=', 'c.id')
            ->where('c.id', $id)
            ->select(
                'c.id', 'c.name', 'c.email', 'c.phone', 'c.is_guest', 'c.guest_provider_id', 'c.created_at',
                'pa.id as portal_account_id', 'pa.email as portal_email',
                'pa.email_verified_at', 'pa.phone_verified_at', 'pa.created_at as portal_created_at'
            )
            ->first();
        if (!$c) {
            return null;
        }

        $providers = $db->table('customer_providers as cp')
            ->join('providers as p', 'p.id', '=', 'cp.provider_id')
            ->leftJoin('provider_types as pt', 'pt.id', '=', 'p.provider_type_id')
            ->where('cp.customer_id', $id)
            ->select('p.id', 'p.display_name', 'p.slug', 'p.status', 'pt.key as provider_type_key', 'cp.visits', 'cp.joined_at')
            ->orderBy('p.display_name')
            ->limit(100)
            ->get()
            ->map(fn ($p) => [
                'id'                => $p->id,
                'display_name'      => $p->display_name,
                'slug'              => $p->slug,
                'status'            => $p->status,
                'provider_type_key' => $p->provider_type_key,
                'visits'            => (int) $p->visits,
                'joined_at'         => $p->joined_at,
            ])->all();

        $bookingsCount = (int) $db->table('bookings')->where('customer_id', $id)->count();

        return [
            'customer' => [
                'id'                 => $c->id,
                'name'               => $c->name,
                'is_guest'           => (bool) $c->is_guest,
                'guest_provider_id'  => $c->guest_provider_id,
                'registered_at'      => $c->created_at,
                // Privacy-conscious: personal contact data is masked by default.
                'email_masked'       => $this->maskEmail($c->email),
                'phone_masked'       => $this->maskPhone($c->phone),
                'has_email'          => !empty($c->email),
                'has_phone'          => !empty($c->phone),
                'contact_visibility' => 'masked',
            ],
            'portal_account' => $c->portal_account_id ? [
                'id'                 => $c->portal_account_id,
                'email_masked'       => $this->maskEmail($c->portal_email),
                'email_verified'     => !empty($c->email_verified_at),
                'phone_verified'     => !empty($c->phone_verified_at),
                'created_at'         => $c->portal_created_at,
            ] : null,
            'account_status'   => $c->portal_account_id
                ? (!empty($c->email_verified_at) ? 'portal_verified' : 'portal_unverified')
                : 'no_portal_account',
            'providers'        => $providers,
            'providers_total'  => count($providers),
            'bookings_count'   => $bookingsCount,
            'privacy_notice'   => 'Customer contact details are masked. Private business notes are never exposed.',
        ];
    }

    // =========================================================================
    // Subscriptions (dual billing domain: organization + specialist)
    // =========================================================================

    /**
     * Unified, cross-domain subscription directory.
     *
     * Both billing domains are unioned into a single paginated result set so
     * the operator can reason about the commercial estate as a whole, while
     * every row still declares its own `domain` so downstream code can never
     * confuse an Organization subscription with an Independent Specialist one.
     */
    public function listSubscriptions(array $filters): array
    {
        $db = DB::connection($this->adminConnection());
        $perPage = $this->perPage($filters);
        $page = $this->page($filters);

        $columns = [
            's.id', 's.plan_id', 's.status', 's.billing_cycle', 's.trial_ends_at',
            's.starts_at', 's.renews_at', 's.ends_at', 's.cancelled_at', 's.created_at',
            // Cast to text: PostgreSQL UNION requires an equality operator for
            // every selected column, and the plain `json` type has none.
            DB::raw('s.metadata::text as metadata'),
            's.is_grandfathered',
        ];

        $organizationSub = $db->table('subscriptions as s')
            ->leftJoin('organizations as o', 'o.id', '=', 's.organization_id')
            ->leftJoin('plans as p', 'p.id', '=', 's.plan_id')
            ->select(array_merge($columns, [
                'o.id as subscriber_id',
                'o.name as subscriber_name',
                'o.status as subscriber_status',
                'p.name as plan_name',
                'p.provider_type as plan_provider_type',
            ]))
            ->selectRaw("'organization' as domain");

        $specialistSub = $db->table('specialist_subscriptions as s')
            ->leftJoin('specialists as sp', 'sp.id', '=', 's.specialist_id')
            ->leftJoin('plans as p', 'p.id', '=', 's.plan_id')
            ->select(array_merge($columns, [
                'sp.id as subscriber_id',
                'sp.name as subscriber_name',
                'sp.verification_status as subscriber_status',
                'p.name as plan_name',
                'p.provider_type as plan_provider_type',
            ]))
            ->selectRaw("'specialist' as domain");

        $query = $db->query()->fromSub($organizationSub->union($specialistSub), 's');

        $domain = (string) ($filters['domain'] ?? '');
        if (in_array($domain, ['organization', 'specialist'], true)) {
            $query->where('s.domain', $domain);
        }

        $status = trim((string) ($filters['status'] ?? ''));
        if ($status !== '') {
            $query->where('s.status', $status);
        }

        if (!empty($filters['only_live'])) {
            $query->whereIn('s.status', array_values(array_unique(array_merge(
                Subscription::LIVE_STATUSES,
                SpecialistSubscription::LIVE_STATUSES
            ))));
        }

        $planId = trim((string) ($filters['plan_id'] ?? ''));
        if ($planId !== '') {
            $query->where('s.plan_id', $planId);
        }

        $subscriberId = trim((string) ($filters['subscriber_id'] ?? ''));
        if ($subscriberId !== '') {
            $query->where('s.subscriber_id', $subscriberId);
        }

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $term = '%' . strtolower($search) . '%';
            $query->where(function ($w) use ($term) {
                $w->whereRaw('lower(coalesce(s.subscriber_name, \'\')) like ?', [$term])
                    ->orWhereRaw('lower(coalesce(s.plan_name, \'\')) like ?', [$term])
                    ->orWhereRaw('lower(coalesce(s.id, \'\')) like ?', [$term]);
            });
        }

        $paginator = $query->orderByDesc('s.created_at')->paginate($perPage, ['*'], 'page', $page);
        $paginator->setCollection(collect($paginator->items())->map(function ($row) {
            $presented = $this->presentSubscriptionRow($row, (string) $row->domain);
            $presented['domain'] = (string) $row->domain;
            $presented['subscriber_id'] = $row->subscriber_id;
            $presented['subscriber_name'] = $row->subscriber_name;
            $presented['subscriber_status'] = $row->subscriber_status;

            return $presented;
        }));

        return $this->presentPaginator($paginator);
    }

    /**
     * Read-only subscription detail: the subscription itself, its subscriber,
     * its plan and the billing history recorded against it.
     *
     * There are deliberately no subscription mutation endpoints: plan changes
     * and cancellations belong to the billing flows, not to platform governance.
     */
    public function getSubscriptionDetail(string $domain, string $id): ?array
    {
        if (!in_array($domain, ['organization', 'specialist'], true)) {
            return null;
        }

        $db = DB::connection($this->adminConnection());

        if ($domain === 'organization') {
            $row = $db->table('subscriptions as s')
                ->leftJoin('organizations as o', 'o.id', '=', 's.organization_id')
                ->leftJoin('plans as p', 'p.id', '=', 's.plan_id')
                ->where('s.id', $id)
                ->select(
                    's.id', 's.plan_id', 's.status', 's.billing_cycle', 's.trial_ends_at',
                    's.starts_at', 's.renews_at', 's.ends_at', 's.cancelled_at', 's.created_at',
                    's.metadata', 's.is_grandfathered', 's.organization_id',
                    'o.name as subscriber_name', 'o.status as subscriber_status',
                    'p.name as plan_name', 'p.provider_type as plan_provider_type'
                )
                ->first();
        } else {
            $row = $db->table('specialist_subscriptions as s')
                ->leftJoin('specialists as sp', 'sp.id', '=', 's.specialist_id')
                ->leftJoin('plans as p', 'p.id', '=', 's.plan_id')
                ->where('s.id', $id)
                ->select(
                    's.id', 's.plan_id', 's.status', 's.billing_cycle', 's.trial_ends_at',
                    's.starts_at', 's.renews_at', 's.ends_at', 's.cancelled_at', 's.created_at',
                    's.metadata', 's.is_grandfathered', 's.specialist_id',
                    'sp.name as subscriber_name', 'sp.verification_status as subscriber_status',
                    'p.name as plan_name', 'p.provider_type as plan_provider_type'
                )
                ->first();
        }

        if (!$row) {
            return null;
        }

        $subscription = $this->presentSubscriptionRow($row, $domain);
        $subscription['domain'] = $domain;
        $subscription['subscriber_id'] = $row->subscriber_id ?? ($row->organization_id ?? $row->specialist_id);
        $subscription['subscriber_name'] = $row->subscriber_name;
        $subscription['subscriber_status'] = $row->subscriber_status;

        $plan = $db->table('plans')->where('id', $row->plan_id)->first();

        if ($domain === 'organization') {
            $org = $db->table('organizations')->where('id', $row->organization_id)
                ->select('id', 'name', 'slug', 'type', 'status', 'created_at')->first();

            $subscriber = $org ? [
                'kind'          => 'organization',
                'id'            => $org->id,
                'name'          => $org->name,
                'slug'          => $org->slug,
                'type'          => $org->type,
                'status'        => $org->status,
                'registered_at' => $org->created_at,
            ] : null;

            $invoices = $db->table('invoices as i')
                ->where('i.subscription_id', $id)
                ->select(
                    'i.id', 'i.invoice_number', 'i.status', 'i.billing_purpose', 'i.currency',
                    'i.total', 'i.due_date', 'i.expires_at', 'i.paid_at', 'i.created_at'
                )
                ->selectSub(fn ($sub) => $sub->from('invoice_payments')
                    ->whereColumn('invoice_payments.invoice_id', 'i.id')->selectRaw('count(*)'), 'payment_attempts')
                ->orderByDesc('i.created_at')
                ->limit(50)
                ->get()
                ->map(fn ($i) => [
                    'id'               => $i->id,
                    'invoice_number'   => $i->invoice_number,
                    'status'           => $i->status,
                    'billing_purpose'  => $i->billing_purpose,
                    'currency'         => $i->currency,
                    'total'            => (float) $i->total,
                    'due_date'         => $i->due_date,
                    'expires_at'       => $i->expires_at,
                    'paid_at'          => $i->paid_at,
                    'payment_attempts' => (int) $i->payment_attempts,
                    'created_at'       => $i->created_at,
                ])->all();
        } else {
            $sp = $db->table('specialists')->where('id', $row->specialist_id)
                ->select('id', 'name', 'handle', 'verification_status', 'active', 'created_at')->first();

            $subscriber = $sp ? [
                'kind'                => 'specialist',
                'id'                  => $sp->id,
                'name'                => $sp->name,
                'handle'              => $sp->handle,
                'verification_status' => $this->verificationValue($sp->verification_status),
                'active'              => (bool) $sp->active,
                'registered_at'       => $sp->created_at,
            ] : null;

            $invoices = $db->table('specialist_invoices as i')
                ->where('i.specialist_subscription_id', $id)
                ->select(
                    'i.id', 'i.invoice_number', 'i.status', 'i.billing_purpose', 'i.billing_cycle',
                    'i.currency', 'i.total', 'i.period_starts_at', 'i.period_ends_at',
                    'i.expires_at', 'i.paid_at', 'i.created_at'
                )
                ->orderByDesc('i.created_at')
                ->limit(50)
                ->get()
                ->map(fn ($i) => [
                    'id'               => $i->id,
                    'invoice_number'   => $i->invoice_number,
                    'status'           => $i->status,
                    'billing_purpose'  => $i->billing_purpose,
                    'billing_cycle'    => $i->billing_cycle,
                    'currency'         => $i->currency,
                    'total'            => (float) $i->total,
                    'period_starts_at' => $i->period_starts_at,
                    'period_ends_at'   => $i->period_ends_at,
                    'expires_at'       => $i->expires_at,
                    'paid_at'          => $i->paid_at,
                    'created_at'       => $i->created_at,
                ])->all();
        }

        return [
            'subscription' => $subscription,
            'subscriber'   => $subscriber,
            'plan'         => $plan ? [
                'id'                 => $plan->id,
                'name'               => $plan->name,
                'slug'               => $plan->slug,
                'provider_type'      => $plan->provider_type,
                'billing_domain'     => in_array($plan->provider_type, PlatformPlanManagementService::SPECIALIST_PROVIDER_TYPES, true)
                    ? 'specialist' : 'organization',
                'monthly_price'      => (float) $plan->monthly_price,
                'yearly_price'       => (float) $plan->yearly_price,
                'currency'           => $plan->currency,
                'is_active'          => (bool) $plan->is_active,
            ] : null,
            'invoices'      => $invoices,
            'invoices_total' => count($invoices),
            'access'        => 'read-only',
        ];
    }

    // =========================================================================
    // Internal helpers
    // =========================================================================

    private function perPage(array $filters): int
    {
        return min(max((int) ($filters['per_page'] ?? 20), 1), 50);
    }

    private function page(array $filters): int
    {
        return max((int) ($filters['page'] ?? 1), 1);
    }

    private function presentPaginator(LengthAwarePaginator $paginator): array
    {
        return [
            'items' => collect($paginator->items())->values()->all(),
            'meta'  => [
                'current_page' => $paginator->currentPage(),
                'per_page'     => $paginator->perPage(),
                'total'        => $paginator->total(),
                'last_page'    => $paginator->lastPage(),
            ],
        ];
    }

    /**
     * @param \Illuminate\Support\Collection $items
     */
    private function resolveOwnerMap($db, $items): array
    {
        $userIds = $items->pluck('owner_user_id')->filter()->unique()->values()->all();
        $accountIds = $items->pluck('owner_specialist_account_id')->filter()->unique()->values()->all();

        $users = !empty($userIds)
            ? $db->table('users')->whereIn('id', $userIds)->select('id', 'name', 'email')->get()->keyBy('id')
            : collect();

        $accounts = !empty($accountIds)
            ? $db->table('specialist_accounts as sa')
                ->leftJoin('specialists as sp', 'sp.id', '=', 'sa.specialist_id')
                ->whereIn('sa.id', $accountIds)
                ->select('sa.id', 'sa.email', 'sp.name as specialist_name')
                ->get()->keyBy('id')
            : collect();

        return ['users' => $users, 'accounts' => $accounts];
    }

    private function resolveOrganizationSubscriptions($db, array $orgIds): array
    {
        if (empty($orgIds)) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count(Subscription::LIVE_STATUSES), '?'));

        $rows = $db->table('subscriptions as s')
            ->leftJoin('plans as p', 'p.id', '=', 's.plan_id')
            ->whereIn('s.organization_id', $orgIds)
            ->whereNotIn('s.status', [Subscription::STATUS_PENDING_PAYMENT, Subscription::STATUS_ABANDONED])
            ->orderByRaw("CASE WHEN s.status IN ({$placeholders}) THEN 0 ELSE 1 END", Subscription::LIVE_STATUSES)
            ->orderByDesc('s.created_at')
            ->select(
                's.id', 's.organization_id', 's.plan_id', 'p.name as plan_name',
                's.status', 's.billing_cycle', 's.trial_ends_at', 's.renews_at', 's.ends_at',
                's.cancelled_at', 's.metadata',
                // presentSubscriptionRow() reads these unguarded; every other
                // subscription projection selects the same column set.
                's.starts_at', 's.created_at', 's.is_grandfathered'
            )
            ->get();

        $map = [];
        foreach ($rows as $r) {
            if (isset($map[$r->organization_id])) {
                continue; // canonical row already captured
            }
            $map[$r->organization_id] = $this->presentSubscriptionRow($r, 'organization');
        }

        return $map;
    }

    private function presentSubscriptionRow($row, string $domain): array
    {
        $metadata = $this->decodeJson($row->metadata) ?? [];
        $scheduledPlanId = null;
        if ($domain === 'organization') {
            $scheduledPlanId = $metadata['paid_pending_downgrade']['plan_id'] ?? null;
        } else {
            $scheduledPlanId = $metadata['scheduled_plan_id'] ?? null;
        }

        return [
            'id'                  => $row->id,
            'plan_id'             => $row->plan_id,
            'plan_name'           => $row->plan_name,
            'plan_provider_type'  => $row->plan_provider_type ?? null,
            'status'              => $row->status,
            'billing_cycle'       => $row->billing_cycle,
            'trial_ends_at'       => $row->trial_ends_at,
            'starts_at'           => $row->starts_at ?? null,
            'renews_at'           => $row->renews_at,
            'ends_at'             => $row->ends_at,
            'cancelled_at'        => $row->cancelled_at,
            'created_at'          => $row->created_at,
            'is_grandfathered'    => (bool) ($row->is_grandfathered ?? false),
            'scheduled_plan_id'   => $scheduledPlanId,
        ];
    }

    private function presentOrganizationRow($row, array $ownerMap, array $subsMap): array
    {
        $owner = ['kind' => 'unassigned', 'id' => null, 'name' => null, 'email' => null];
        if ($row->owner_user_id && isset($ownerMap['users'][$row->owner_user_id])) {
            $u = $ownerMap['users'][$row->owner_user_id];
            $owner = ['kind' => 'user', 'id' => $u->id, 'name' => $u->name, 'email' => $u->email];
        } elseif ($row->owner_specialist_account_id && isset($ownerMap['accounts'][$row->owner_specialist_account_id])) {
            $a = $ownerMap['accounts'][$row->owner_specialist_account_id];
            $owner = ['kind' => 'specialist', 'id' => $a->id, 'name' => $a->specialist_name, 'email' => $a->email];
        }

        $sub = $subsMap[$row->id] ?? null;

        return [
            'id'                => $row->id,
            'name'              => $row->name,
            'slug'              => $row->slug,
            'type'              => $row->type,
            'status'            => $row->status,
            'email'             => $row->email,
            'owner'             => $owner,
            'memberships_count' => (int) $row->memberships_count,
            'providers_count'   => (int) $row->providers_count,
            'locations_count'   => (int) $row->locations_count,
            'registered_at'     => $row->created_at,
            'subscription'      => $sub,
            'trial_status'      => $this->trialStatusFromSubscription($sub),
        ];
    }

    private function presentSpecialistRow($row): array
    {
        $accountStatus = 'none';
        if ($row->account_id) {
            $accountStatus = $row->account_is_active ? 'active' : 'inactive';
        }

        return [
            'id'                       => $row->id,
            'name'                     => $row->name,
            'email'                    => $row->email,
            'phone'                    => $row->phone,
            'handle'                   => $row->handle,
            'professional_category'    => $row->assignment_role ?? null,
            'specialties'              => $this->decodeJson($row->specialties) ?? [],
            'verification_status'      => $this->verificationValue($row->verification_status),
            'verified_at'              => $row->verified_at,
            'active'                   => (bool) $row->active,
            'account'                  => $row->account_id ? [
                'id'        => $row->account_id,
                'email'     => $row->account_email,
                'is_active' => (bool) $row->account_is_active,
            ] : null,
            'account_status'           => $accountStatus,
            'provider_id'              => $row->provider_id,
            'provider_name'            => $row->provider_name,
            'provider_type'            => $row->provider_type,
            'is_independent'           => (bool) ($row->provider_type_is_independent ?? false)
                || in_array($row->provider_type, ['independent_specialist', 'specialist'], true),
            'assignments_count'        => (int) $row->assignments_count,
            'assignments_active_count' => (int) $row->assignments_active_count,
            'assigned_providers_count' => (int) $row->assigned_providers_count,
            'assigned_locations_count' => (int) $row->assigned_locations_count,
            'registered_at'            => $row->created_at,
        ];
    }

    private function presentCustomerRow($row): array
    {
        return [
            'id'               => $row->id,
            'name'             => $row->name,
            'is_guest'         => (bool) $row->is_guest,
            'email_masked'     => $this->maskEmail($row->email),
            'phone_masked'     => $this->maskPhone($row->phone),
            'has_email'        => !empty($row->email),
            'has_phone'        => !empty($row->phone),
            'has_portal_account' => !empty($row->portal_account_id),
            'portal_email_verified' => !empty($row->email_verified_at),
            'account_status'   => $row->portal_account_id
                ? (!empty($row->email_verified_at) ? 'portal_verified' : 'portal_unverified')
                : 'no_portal_account',
            'providers_count'  => (int) $row->providers_count,
            'bookings_count'   => (int) $row->bookings_count,
            'registered_at'    => $row->created_at,
        ];
    }

    private function trialStatusFromSubscription(?array $sub): string
    {
        if (!$sub) {
            return 'none';
        }
        if ($sub['status'] === 'trialing' && !empty($sub['trial_ends_at'])) {
            return Carbon::parse($sub['trial_ends_at'])->isFuture() ? 'trialing' : 'trial_expired';
        }
        if (in_array($sub['status'], ['active', 'past_due'], true)) {
            return 'converted';
        }
        return 'none';
    }

    private function administrativeActivity($db, string $domain, string $subjectId): array
    {
        return $db->table('platform_ecosystem_audit_logs as a')
            ->leftJoin('users as u', 'u.id', '=', 'a.actor_user_id')
            ->where('a.subject_domain', $domain)
            ->where('a.subject_id', $subjectId)
            ->select(
                'a.id', 'a.action', 'a.subject_label', 'a.previous_values', 'a.new_values',
                'a.reason', 'a.actor_email', 'a.created_at', 'u.name as actor_name'
            )
            ->orderByDesc('a.created_at')
            ->limit(50)
            ->get()
            ->map(fn ($a) => [
                'id'              => $a->id,
                'action'          => $a->action,
                'actor_name'      => $a->actor_name,
                'actor_email'     => $a->actor_email,
                'previous_values' => $this->decodeJson($a->previous_values),
                'new_values'      => $this->decodeJson($a->new_values),
                'reason'          => $a->reason,
                'created_at'      => $a->created_at,
            ])->all();
    }

    private function recordAudit(string $connection, array $data, $actor): void
    {
        DB::connection($connection)->table('platform_ecosystem_audit_logs')->insert([
            'id'              => (string) \Illuminate\Support\Str::uuid(),
            'actor_user_id'   => $actor?->id,
            'actor_email'     => $actor?->email,
            'action'          => $data['action'],
            'subject_domain'  => $data['subject_domain'],
            'subject_type'    => $data['subject_type'],
            'subject_id'      => $data['subject_id'],
            'subject_label'   => $data['subject_label'] ?? null,
            'previous_values' => json_encode($data['previous_values'] ?? null),
            'new_values'      => json_encode($data['new_values'] ?? null),
            'reason'          => $data['reason'] ?? null,
            'created_at'      => now(),
            'updated_at'      => now(),
        ]);
    }

    private function decodeJson($value): ?array
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_array($value)) {
            return $value;
        }
        $decoded = json_decode((string) $value, true);
        return is_array($decoded) ? $decoded : null;
    }

    private function verificationValue($value): ?string
    {
        if ($value instanceof VerificationStatus) {
            return $value->value;
        }
        return $value !== null ? (string) $value : null;
    }

    private function maskEmail(?string $email): ?string
    {
        if ($email === null || trim($email) === '') {
            return null;
        }
        $parts = explode('@', $email, 2);
        $local = $parts[0];
        $domain = $parts[1] ?? '';
        $visible = mb_substr($local, 0, 1);
        $maskedLocal = $visible . str_repeat('•', max(mb_strlen($local) - 1, 1));
        if ($domain === '') {
            return $maskedLocal;
        }
        $dot = strrpos($domain, '.');
        $maskedDomain = mb_substr($domain, 0, 1) . str_repeat('•', 3) . ($dot !== false ? substr($domain, $dot) : '');
        return $maskedLocal . '@' . $maskedDomain;
    }

    private function maskPhone(?string $phone): ?string
    {
        if ($phone === null || trim($phone) === '') {
            return null;
        }
        $len = strlen($phone);
        if ($len <= 3) {
            return str_repeat('•', $len);
        }
        return str_repeat('•', $len - 2) . substr($phone, -2);
    }
}
