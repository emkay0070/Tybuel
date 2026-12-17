<?php

namespace App\Services;

use App\Domain\Provider\ProviderTypeRegistry;
use App\Models\BillingResource;
use App\Models\PlatformEcosystemAuditLog;
use App\Models\SpecialistSubscription;
use App\Models\Subscription;
use App\Support\TenantBootstrap;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * PlatformPlanManagementService
 *
 * Authorized, validated management of the global commercial package catalogue
 * (Organizations + Independent Specialists) with explicit lifecycle safeguards:
 *
 *  - Capability keys are never invented: entitlements must reference an existing
 *    canonical `billing_resources.code`.
 *  - Currencies are restricted to those already configured on the platform
 *    (plans + collection accounts). Introducing a brand new currency is a
 *    commercial policy decision and is therefore not offered here.
 *  - Existing package values are preserved: nothing is mutated unless the
 *    operator explicitly supplies new values.
 *  - Plans referenced by subscriptions or billing history are never hard
 *    deleted. Availability is expressed through `is_active` only.
 *  - Chromatic changes (price change or entitlement reduction) affecting plans
 *    with live subscribers are refused unless explicitly acknowledged, because
 *    safe plan versioning / automatic grandfathering is not implemented in the
 *    current architecture.
 */
class PlatformPlanManagementService
{
    // Mirrors PlanService constants, which are declared private there and thus
    // cannot be referenced from outside that class.
    public const SPECIALIST_PROVIDER_TYPES = ['specialist', 'independent_specialist'];

    private const RETIRED_SLUGS = ['free', 'free-trial', 'spa-free-trial', 'specialist-free'];

    private const RESET_PERIODS = ['never', 'monthly'];

    public function adminConnection(): string
    {
        return TenantBootstrap::connectionName();
    }

    // =========================================================================
    // Catalogues (canonical definitions)
    // =========================================================================

    /**
     * Canonical reference data used by the Plans workspace.
     */
    public function getCatalogues(): array
    {
        $conn = $this->adminConnection();
        $db = DB::connection($conn);

        $providerTypes = $db->table('provider_types')
            ->select('id', 'key', 'name', 'is_active', 'is_independent')
            ->orderBy('name')
            ->get()
            ->map(fn ($t) => [
                'key'          => $t->key,
                'name'         => $t->name,
                'is_active'    => (bool) $t->is_active,
                'is_independent' => (bool) $t->is_independent,
                'billing_domain' => in_array($t->key, self::SPECIALIST_PROVIDER_TYPES, true) ? 'specialist' : 'organization',
            ])->all();

        $resources = BillingResource::on($conn)
            ->where('is_active', true)
            ->orderBy('code')
            ->get(['code', 'name', 'description', 'unit_label', 'is_metered', 'type'])
            ->map(fn ($r) => [
                'code'        => $r->code,
                'name'        => $r->name,
                'description' => $r->description,
                'unit_label'  => $r->unit_label,
                'is_metered'  => (bool) $r->is_metered,
                'type'        => $r->type,
            ])->all();

        return [
            'provider_types'      => $providerTypes,
            'capability_resources' => $resources,
            'reset_periods'       => $this->resetPeriods($db),
            'supported_currencies' => $this->supportedCurrencies($db),
            'billing_domains'     => [
                ['key' => 'organization', 'label' => 'Organization packages'],
                ['key' => 'specialist', 'label' => 'Independent Specialist packages'],
            ],
        ];
    }

    private function supportedCurrencies($db): array
    {
        $fromPlans = $db->table('plans')->whereNotNull('currency')->distinct()->pluck('currency')->all();
        $fromMethods = $db->table('platform_payment_methods')->whereNotNull('currency')->distinct()->pluck('currency')->all();

        $codes = array_values(array_unique(array_filter(array_map(
            fn ($c) => strtoupper(trim((string) $c)),
            array_merge($fromPlans, $fromMethods)
        ))));

        if (empty($codes)) {
            $codes = ['UGX'];
        }

        sort($codes);

        return $codes;
    }

    private function resetPeriods($db): array
    {
        $existing = $db->table('plan_entitlements')->whereNotNull('reset_period')->distinct()->pluck('reset_period')->all();
        $codes = array_values(array_unique(array_filter(array_merge($existing, self::RESET_PERIODS))));
        sort($codes);
        return $codes;
    }

    // =========================================================================
    // Read
    // =========================================================================

    public function listPlans(array $filters): array
    {
        $conn = $this->adminConnection();
        $db = DB::connection($conn);
        $perPage = min(max((int) ($filters['per_page'] ?? 20), 1), 50);
        $page = max((int) ($filters['page'] ?? 1), 1);

        $query = $db->table('plans as p')
            ->select([
                'p.id', 'p.name', 'p.slug', 'p.description', 'p.provider_type',
                'p.monthly_price', 'p.yearly_price', 'p.currency', 'p.is_active',
                'p.sort_order', 'p.support_level', 'p.staff_limit', 'p.branches_limit',
                'p.storage_limit_gb', 'p.created_at',
            ])
            ->selectSub(fn ($sub) => $sub->from('plan_entitlements')
                ->whereColumn('plan_entitlements.plan_id', 'p.id')
                ->where('plan_entitlements.is_active', true)->selectRaw('count(*)'), 'entitlements_count')
            ->selectSub(fn ($sub) => $sub->from('subscriptions')
                ->whereColumn('subscriptions.plan_id', 'p.id')
                ->whereIn('status', Subscription::LIVE_STATUSES)->selectRaw('count(*)'), 'org_live_subscribers')
            ->selectSub(fn ($sub) => $sub->from('specialist_subscriptions')
                ->whereColumn('specialist_subscriptions.plan_id', 'p.id')
                ->whereIn('status', SpecialistSubscription::LIVE_STATUSES)->selectRaw('count(*)'), 'spec_live_subscribers');

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $term = '%' . strtolower($search) . '%';
            $query->where(fn ($w) => $w
                ->whereRaw('lower(p.name) like ?', [$term])
                ->orWhereRaw('lower(p.slug) like ?', [$term]));
        }

        $domain = (string) ($filters['billing_domain'] ?? '');
        if ($domain === 'specialist') {
            $query->whereIn('p.provider_type', self::SPECIALIST_PROVIDER_TYPES);
        } elseif ($domain === 'organization') {
            $query->whereNotIn('p.provider_type', self::SPECIALIST_PROVIDER_TYPES);
        }

        $providerType = (string) ($filters['provider_type'] ?? '');
        if ($providerType !== '') {
            $query->where('p.provider_type', $providerType);
        }

        if (array_key_exists('is_active', $filters) && $filters['is_active'] !== '' && $filters['is_active'] !== null) {
            $query->where('p.is_active', filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN));
        }

        $paginator = $query->orderBy('p.sort_order')->orderBy('p.name')
            ->paginate($perPage, ['*'], 'page', $page);

        $paginator->setCollection(collect($paginator->items())->map(fn ($row) => $this->presentPlanRow($row)));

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

    public function getPlan(string $id): ?array
    {
        $conn = $this->adminConnection();
        $db = DB::connection($conn);

        $plan = $db->table('plans')->where('id', $id)->first();
        if (!$plan) {
            return null;
        }

        $entitlements = $db->table('plan_entitlements as pe')
            ->leftJoin('billing_resources as br', 'br.code', '=', 'pe.resource_code')
            ->where('pe.plan_id', $id)
            ->select(
                'pe.id', 'pe.resource_code', 'pe.limit', 'pe.reset_period', 'pe.is_active',
                'br.name as resource_name', 'br.unit_label', 'br.is_metered', 'br.type as resource_type'
            )
            ->orderBy('pe.resource_code')
            ->get()
            ->map(fn ($e) => [
                'id'            => $e->id,
                'resource_code' => $e->resource_code,
                'resource_name' => $e->resource_name,
                'unit_label'    => $e->unit_label,
                'is_metered'    => $e->is_metered !== null ? (bool) $e->is_metered : null,
                'resource_type' => $e->resource_type,
                'limit'         => (int) $e->limit,
                'reset_period'  => $e->reset_period,
                'is_active'     => (bool) $e->is_active,
            ])->all();

        return [
            'plan' => $this->presentPlanRowFromModel($plan, collect($entitlements)->where('is_active', true)->count()),
            'entitlements' => $entitlements,
            'live_subscribers' => $this->liveSubscriberCounts($db, $id),
            'lifecycle_note'   => 'Changing price or reducing entitlements does not retroactively alter historical invoices. '
                . 'Because automatic plan versioning / grandfathering is not implemented, such changes require explicit acknowledgement when live subscribers exist.',
        ];
    }

    // =========================================================================
    // Mutations
    // =========================================================================

    public function createPlan(array $data, $actor): array
    {
        $conn = $this->adminConnection();
        $db = DB::connection($conn);

        $validated = $this->validatePlanPayload($db, $data, null);

        if (in_array($validated['slug'], self::RETIRED_SLUGS, true)) {
            throw ValidationException::withMessages(['slug' => ['This slug is retired and cannot be reused.']]);
        }

        if ($db->table('plans')->where('slug', $validated['slug'])->exists()) {
            throw ValidationException::withMessages(['slug' => ['A plan with this slug already exists.']]);
        }

        $planId = (string) Str::uuid();

        $db->transaction(function () use ($db, $planId, $validated) {
            $db->table('plans')->insert([
                'id'                => $planId,
                'provider_type'     => $validated['provider_type'],
                'name'              => $validated['name'],
                'slug'              => $validated['slug'],
                'description'       => $validated['description'],
                'monthly_price'     => $validated['monthly_price'],
                'yearly_price'      => $validated['yearly_price'],
                'currency'          => $validated['currency'],
                'features'          => json_encode($validated['features'] ?? []),
                'staff_limit'       => $validated['staff_limit'],
                'branches_limit'    => $validated['branches_limit'],
                'storage_limit_gb'  => $validated['storage_limit_gb'],
                'support_level'     => $validated['support_level'],
                'is_active'         => $validated['is_active'],
                'sort_order'        => $validated['sort_order'],
                'created_at'        => now(),
                'updated_at'        => now(),
            ]);

            $this->syncEntitlements($db, $planId, $validated['entitlements'] ?? [], true);
        });

        $this->recordAudit($conn, [
            'action'         => PlatformEcosystemAuditLog::ACTION_PLAN_CREATED,
            'subject_domain' => PlatformEcosystemAuditLog::DOMAIN_PLAN,
            'subject_type'   => 'plan',
            'subject_id'     => $planId,
            'subject_label'  => $validated['name'],
            'previous_values' => null,
            'new_values'     => $this->planAuditSnapshot($validated),
            'reason'         => $data['reason'],
        ], $actor);

        return $this->getPlan($planId) ?? [];
    }

    public function updatePlan(string $id, array $data, $actor): array
    {
        $conn = $this->adminConnection();
        $db = DB::connection($conn);

        $existing = $db->table('plans')->where('id', $id)->first();
        if (!$existing) {
            return ['found' => false];
        }

        $validated = $this->validatePlanPayload($db, $data, $existing);

        // A plan referenced by live subscribers must not be moved between
        // billing domains.
        $liveCounts = $this->liveSubscriberCounts($db, $id);
        $hasLiveSubscribers = $liveCounts['total'] > 0;

        if ($hasLiveSubscribers && $existing->provider_type !== $validated['provider_type']) {
            throw ValidationException::withMessages([
                'provider_type' => ['A plan with live subscribers cannot change its applicable Provider type.'],
            ]);
        }

        $priceChanged = (float) $existing->monthly_price !== (float) $validated['monthly_price']
            || (float) $existing->yearly_price !== (float) $validated['yearly_price'];

        $entitlementChanges = $this->diffEntitlements($db, $id, $validated['entitlements'] ?? []);

        $requiresAck = $hasLiveSubscribers && ($priceChanged || $entitlementChanges['has_reduction']);
        $acknowledged = (bool) ($data['acknowledge_existing_subscribers'] ?? false);

        if ($requiresAck && !$acknowledged) {
            throw ValidationException::withMessages([
                'acknowledge_existing_subscribers' => [
                    'This package has ' . $liveCounts['total'] . ' live subscriber(s). Changing pricing or reducing '
                    . 'entitlements would affect them on their next renewal. Automatic plan versioning / grandfathering '
                    . 'is not implemented, so this change requires explicit acknowledgement '
                    . '(acknowledge_existing_subscribers = true) and a reason.',
                ],
            ]);
        }

        $previousSnapshot = $this->planSnapshot($db, $existing);

        $db->transaction(function () use ($db, $id, $validated, $data) {
            $db->table('plans')->where('id', $id)->update([
                'provider_type'    => $validated['provider_type'],
                'name'             => $validated['name'],
                'slug'             => $validated['slug'],
                'description'      => $validated['description'],
                'monthly_price'    => $validated['monthly_price'],
                'yearly_price'     => $validated['yearly_price'],
                'currency'         => $validated['currency'],
                'features'         => json_encode($validated['features'] ?? []),
                'staff_limit'      => $validated['staff_limit'],
                'branches_limit'   => $validated['branches_limit'],
                'storage_limit_gb' => $validated['storage_limit_gb'],
                'support_level'    => $validated['support_level'],
                'is_active'        => $validated['is_active'],
                'sort_order'       => $validated['sort_order'],
                'updated_at'       => now(),
            ]);

            if (array_key_exists('entitlements', $data)) {
                $this->syncEntitlements($db, $id, $validated['entitlements'] ?? [], false);
            }
        });

        $this->recordAudit($conn, [
            'action'         => PlatformEcosystemAuditLog::ACTION_PLAN_UPDATED,
            'subject_domain' => PlatformEcosystemAuditLog::DOMAIN_PLAN,
            'subject_type'   => 'plan',
            'subject_id'     => $id,
            'subject_label'  => $validated['name'],
            'previous_values' => $previousSnapshot,
            'new_values'     => $this->planSnapshot($db, $db->table('plans')->where('id', $id)->first()),
            'reason'         => $data['reason'] . ($requiresAck ? ' [acknowledged impact on ' . $liveCounts['total'] . ' live subscriber(s)]' : ''),
        ], $actor);

        $plan = $this->getPlan($id);

        // `found` tells the controller the subject existed; without it a
        // successful update would be misreported as a 404.
        return array_merge(['found' => true], $plan ?? []);
    }

    /**
     * Toggle commercial availability. Never hard-deletes a referenced plan.
     */
    public function updateAvailability(string $id, bool $isActive, string $reason, $actor): array
    {
        $conn = $this->adminConnection();
        $db = DB::connection($conn);

        $plan = $db->table('plans')->where('id', $id)->first();
        if (!$plan) {
            return ['found' => false];
        }

        $previous = (bool) $plan->is_active;
        if ($previous === $isActive) {
            throw ValidationException::withMessages([
                'is_active' => ['Plan availability is already ' . ($isActive ? 'enabled' : 'disabled') . '.'],
            ]);
        }

        $db->table('plans')->where('id', $id)->update([
            'is_active'  => $isActive,
            'updated_at' => now(),
        ]);

        $this->recordAudit($conn, [
            'action'         => PlatformEcosystemAuditLog::ACTION_PLAN_UPDATED,
            'subject_domain' => PlatformEcosystemAuditLog::DOMAIN_PLAN,
            'subject_type'   => 'plan',
            'subject_id'     => $id,
            'subject_label'  => $plan->name,
            'previous_values' => ['is_active' => $previous],
            'new_values'     => ['is_active' => $isActive],
            'reason'         => $reason,
        ], $actor);

        return ['found' => true, 'previous' => $previous, 'is_active' => $isActive];
    }

    // =========================================================================
    // Validation & synchronisation internals
    // =========================================================================

    private function validatePlanPayload($db, array $data, $existing): array
    {
        $supportedCurrencies = $this->supportedCurrencies($db);

        $name = trim((string) ($data['name'] ?? ($existing->name ?? '')));
        if ($name === '') {
            throw ValidationException::withMessages(['name' => ['A package name is required.']]);
        }

        $providerType = (string) ($data['provider_type'] ?? ($existing->provider_type ?? ''));
        if ($providerType === '' || !app(ProviderTypeRegistry::class)->isSupported($providerType)) {
            throw ValidationException::withMessages([
                'provider_type' => ['The applicable Provider type must be a registered Provider type key.'],
            ]);
        }

        $currency = strtoupper(trim((string) ($data['currency'] ?? ($existing->currency ?? 'UGX'))));
        if (!in_array($currency, $supportedCurrencies, true)) {
            throw ValidationException::withMessages([
                'currency' => ['Unsupported currency. Currently configured currencies: ' . implode(', ', $supportedCurrencies) . '.'],
            ]);
        }

        $monthly = $data['monthly_price'] ?? ($existing->monthly_price ?? null);
        if ($monthly === null || !is_numeric($monthly) || (float) $monthly < 0) {
            throw ValidationException::withMessages(['monthly_price' => ['Monthly price must be a non-negative number.']]);
        }

        $yearly = $data['yearly_price'] ?? ($existing->yearly_price ?? 0);
        if ($yearly === null || $yearly === '') {
            $yearly = 0;
        }
        if (!is_numeric($yearly) || (float) $yearly < 0) {
            throw ValidationException::withMessages(['yearly_price' => ['Annual price must be a non-negative number.']]);
        }

        $slug = trim((string) ($data['slug'] ?? ($existing->slug ?? '')));
        if ($slug === '') {
            $slug = Str::slug($name);
        } else {
            $slug = Str::slug($slug);
        }
        if ($slug === '') {
            throw ValidationException::withMessages(['slug' => ['A valid slug could not be derived from the package name.']]);
        }

        $sortOrder = $data['sort_order'] ?? ($existing->sort_order ?? 0);
        if (!is_numeric($sortOrder) || (int) $sortOrder < 0) {
            throw ValidationException::withMessages(['sort_order' => ['Display ordering must be a non-negative integer.']]);
        }

        // plans.support_level is NOT NULL; newly created packages that do not
        // state a tier default to the entry-level support tier.
        $supportLevel = $data['support_level'] ?? ($existing->support_level ?? null);
        if ($supportLevel === null || trim((string) $supportLevel) === '') {
            $supportLevel = 'email';
        }

        $entitlements = [];
        if (array_key_exists('entitlements', $data) && is_array($data['entitlements'])) {
            $canonicalCodes = $db->table('billing_resources')->where('is_active', true)->pluck('code')->all();
            $allowedReset = $this->resetPeriods($db);
            $seen = [];
            foreach ($data['entitlements'] as $index => $ent) {
                $code = trim((string) ($ent['resource_code'] ?? ''));
                if ($code === '') {
                    throw ValidationException::withMessages(["entitlements.{$index}.resource_code" => ['A capability resource code is required.']]);
                }
                if (!in_array($code, $canonicalCodes, true)) {
                    throw ValidationException::withMessages([
                        "entitlements.{$index}.resource_code" => ["'{$code}' is not a canonical capability resource code."],
                    ]);
                }
                if (isset($seen[$code])) {
                    throw ValidationException::withMessages([
                        "entitlements.{$index}.resource_code" => ["Duplicate entitlement for '{$code}'."],
                    ]);
                }
                $seen[$code] = true;

                $limit = $ent['limit'] ?? 0;
                if (!is_numeric($limit) || (int) $limit < -1) {
                    throw ValidationException::withMessages([
                        "entitlements.{$index}.limit" => ['Entitlement limit must be an integer of at least -1 (unlimited).'],
                    ]);
                }

                $reset = (string) ($ent['reset_period'] ?? 'never');
                if (!in_array($reset, $allowedReset, true)) {
                    throw ValidationException::withMessages([
                        "entitlements.{$index}.reset_period" => ['Unsupported reset period.'],
                    ]);
                }

                $entitlements[] = [
                    'resource_code' => $code,
                    'limit'         => (int) $limit,
                    'reset_period'  => $reset,
                ];
            }
        }

        return [
            'name'             => $name,
            'slug'             => $slug,
            'description'      => $data['description'] ?? ($existing->description ?? null),
            'provider_type'    => $providerType,
            'currency'         => $currency,
            'monthly_price'    => (float) $monthly,
            'yearly_price'     => (float) $yearly,
            'features'         => array_key_exists('features', $data) && is_array($data['features'])
                ? array_values(array_filter($data['features'], 'is_string'))
                : (json_decode($existing->features ?? '[]', true) ?: []),
            'staff_limit'      => (int) ($data['staff_limit'] ?? ($existing->staff_limit ?? 0)),
            'branches_limit'   => (int) ($data['branches_limit'] ?? ($existing->branches_limit ?? 0)),
            'storage_limit_gb' => (int) ($data['storage_limit_gb'] ?? ($existing->storage_limit_gb ?? 0)),
            'support_level'    => $supportLevel,
            'is_active'        => array_key_exists('is_active', $data)
                ? filter_var($data['is_active'], FILTER_VALIDATE_BOOLEAN)
                : (bool) ($existing->is_active ?? true),
            'sort_order'       => (int) $sortOrder,
            'entitlements'     => $entitlements,
        ];
    }

    /**
     * Upsert entitlements. Existing rows for omitted resources are deactivated
     * (never deleted) so historical references remain intact.
     */
    private function syncEntitlements($db, string $planId, array $entitlements, bool $isNew): void
    {
        $existing = $db->table('plan_entitlements')->where('plan_id', $planId)
            ->get(['id', 'resource_code', 'limit', 'is_active'])
            ->keyBy('resource_code');

        $provided = [];
        foreach ($entitlements as $ent) {
            $provided[$ent['resource_code']] = $ent;
        }

        foreach ($provided as $code => $ent) {
            if (isset($existing[$code])) {
                $db->table('plan_entitlements')->where('id', $existing[$code]->id)->update([
                    'limit'        => $ent['limit'],
                    'reset_period' => $ent['reset_period'],
                    'is_active'    => true,
                    'updated_at'   => now(),
                ]);
            } else {
                $db->table('plan_entitlements')->insert([
                    'id'            => (string) Str::uuid(),
                    'plan_id'       => $planId,
                    'resource_code' => $code,
                    'limit'         => $ent['limit'],
                    'reset_period'  => $ent['reset_period'],
                    'is_active'     => true,
                    'created_at'    => now(),
                    'updated_at'    => now(),
                ]);
            }
        }

        if (!$isNew) {
            foreach ($existing as $code => $row) {
                if (!isset($provided[$code]) && (bool) $row->is_active) {
                    $db->table('plan_entitlements')->where('id', $row->id)->update([
                        'is_active'  => false,
                        'updated_at' => now(),
                    ]);
                }
            }
        }
    }

    /**
     * Detect entitlement reductions (limit lowered or entitlement disabled).
     */
    private function diffEntitlements($db, string $planId, array $entitlements): array
    {
        $existing = $db->table('plan_entitlements')->where('plan_id', $planId)
            ->get(['resource_code', 'limit', 'is_active'])
            ->keyBy('resource_code');

        $hasReduction = false;
        foreach ($entitlements as $ent) {
            $code = $ent['resource_code'];
            if (isset($existing[$code])) {
                $old = $existing[$code];
                if ((bool) $old->is_active && (int) $ent['limit'] < (int) $old->limit) {
                    $hasReduction = true;
                }
            }
        }
        // Disabling an existing active entitlement is also a reduction.
        $provided = collect($entitlements)->pluck('resource_code')->all();
        foreach ($existing as $code => $row) {
            if (!in_array($code, $provided, true) && (bool) $row->is_active) {
                $hasReduction = true;
            }
        }

        return ['has_reduction' => $hasReduction];
    }

    private function liveSubscriberCounts($db, string $planId): array
    {
        $org = (int) $db->table('subscriptions')->where('plan_id', $planId)
            ->whereIn('status', Subscription::LIVE_STATUSES)->count();
        $spec = (int) $db->table('specialist_subscriptions')->where('plan_id', $planId)
            ->whereIn('status', SpecialistSubscription::LIVE_STATUSES)->count();

        return ['organization' => $org, 'specialist' => $spec, 'total' => $org + $spec];
    }

    private function presentPlanRow($row): array
    {
        return [
            'id'                  => $row->id,
            'name'                => $row->name,
            'slug'                => $row->slug,
            'description'         => $row->description,
            'provider_type'       => $row->provider_type,
            'billing_domain'      => in_array($row->provider_type, self::SPECIALIST_PROVIDER_TYPES, true) ? 'specialist' : 'organization',
            'monthly_price'       => (float) $row->monthly_price,
            'yearly_price'        => (float) $row->yearly_price,
            'currency'            => $row->currency,
            'is_active'           => (bool) $row->is_active,
            'sort_order'          => (int) $row->sort_order,
            'support_level'       => $row->support_level,
            'staff_limit'         => (int) $row->staff_limit,
            'branches_limit'      => (int) $row->branches_limit,
            'storage_limit_gb'    => (int) $row->storage_limit_gb,
            'entitlements_count'  => (int) $row->entitlements_count,
            'live_subscribers'    => [
                'organization' => (int) $row->org_live_subscribers,
                'specialist'   => (int) $row->spec_live_subscribers,
                'total'        => (int) $row->org_live_subscribers + (int) $row->spec_live_subscribers,
            ],
            'created_at'          => $row->created_at,
        ];
    }

    private function presentPlanRowFromModel($row, int $entitlementsCount): array
    {
        return [
            'id'                 => $row->id,
            'name'               => $row->name,
            'slug'               => $row->slug,
            'description'        => $row->description,
            'provider_type'      => $row->provider_type,
            'billing_domain'     => in_array($row->provider_type, self::SPECIALIST_PROVIDER_TYPES, true) ? 'specialist' : 'organization',
            'monthly_price'      => (float) $row->monthly_price,
            'yearly_price'       => (float) $row->yearly_price,
            'currency'           => $row->currency,
            'is_active'          => (bool) $row->is_active,
            'sort_order'         => (int) $row->sort_order,
            'support_level'      => $row->support_level,
            'staff_limit'        => (int) $row->staff_limit,
            'branches_limit'     => (int) $row->branches_limit,
            'storage_limit_gb'   => (int) $row->storage_limit_gb,
            'entitlements_count' => $entitlementsCount,
            'created_at'         => $row->created_at,
        ];
    }

    private function planSnapshot($db, $plan): array
    {
        $entitlements = $db->table('plan_entitlements')->where('plan_id', $plan->id)
            ->where('is_active', true)
            ->get(['resource_code', 'limit', 'reset_period'])
            ->map(fn ($e) => ['resource_code' => $e->resource_code, 'limit' => (int) $e->limit, 'reset_period' => $e->reset_period])
            ->all();

        return [
            'name'           => $plan->name,
            'provider_type'  => $plan->provider_type,
            'monthly_price'  => (float) $plan->monthly_price,
            'yearly_price'   => (float) $plan->yearly_price,
            'currency'       => $plan->currency,
            'is_active'      => (bool) $plan->is_active,
            'entitlements'   => $entitlements,
        ];
    }

    private function planAuditSnapshot(array $validated): array
    {
        return [
            'name'           => $validated['name'],
            'provider_type'  => $validated['provider_type'],
            'monthly_price'  => (float) $validated['monthly_price'],
            'yearly_price'   => (float) $validated['yearly_price'],
            'currency'       => $validated['currency'],
            'is_active'      => (bool) $validated['is_active'],
            'entitlements'   => array_map(
                fn ($e) => ['resource_code' => $e['resource_code'], 'limit' => $e['limit'], 'reset_period' => $e['reset_period']],
                $validated['entitlements'] ?? []
            ),
        ];
    }

    private function recordAudit(string $connection, array $data, $actor): void
    {
        DB::connection($connection)->table('platform_ecosystem_audit_logs')->insert([
            'id'              => (string) Str::uuid(),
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
}
