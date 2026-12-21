'use client';

import { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import {
  Edit3,
  Eye,
  Layers,
  Loader2,
  Plus,
  Search,
  Shield,
  ToggleLeft,
  Trash2,
} from 'lucide-react';
import { useRole } from '@/contexts/RoleContext';
import { apiClient } from '@/lib/api-client';
import {
  ActionNotice,
  DetailSection,
  EcosystemBadge,
  EcosystemForbidden,
  EmptyRow,
  KeyValue,
  LoadingRow,
  PlatformModal,
  PlatformPagination,
  apiErrorMessage,
  ghostButtonClass,
  inputClass,
  primaryButtonClass,
} from './shared';
import type {
  PlatformPlanCatalogues,
  PlatformPlanDetail,
  PlatformPlanEntitlement,
  PlatformPlanRow,
  PlatformPaginated,
} from './types';

interface EntitlementDraft {
  resource_code: string;
  limit: string;
  reset_period: string;
}

interface PlanForm {
  name: string;
  provider_type: string;
  currency: string;
  monthly_price: string;
  yearly_price: string;
  description: string;
  sort_order: string;
  reason: string;
  acknowledge: boolean;
  /** null = not hydrated from the plan detail yet (derived during render). */
  entitlements: EntitlementDraft[] | null;
}

const EMPTY_FORM: PlanForm = {
  name: '',
  provider_type: '',
  currency: 'UGX',
  monthly_price: '',
  yearly_price: '0',
  description: '',
  sort_order: '0',
  reason: '',
  acknowledge: false,
  entitlements: null,
};

function toEntitlementDrafts(entitlements: PlatformPlanEntitlement[]): EntitlementDraft[] {
  return entitlements
    .filter((e) => e.is_active)
    .map((e) => ({
      resource_code: e.resource_code,
      limit: String(e.limit),
      reset_period: e.reset_period ?? 'never',
    }));
}

function planTone(row: PlatformPlanRow) {
  return row.is_active ? ('ok' as const) : ('mute' as const);
}

export default function PlatformPlansWorkspace() {
  const { platformCapabilities } = useRole();
  const queryClient = useQueryClient();

  const canView = !!platformCapabilities?.can_view_plans;
  const canManage = !!platformCapabilities?.can_manage_plans;

  const [search, setSearch] = useState('');
  const [domainFilter, setDomainFilter] = useState('');
  const [activeFilter, setActiveFilter] = useState('');
  const [page, setPage] = useState(1);

  const [selectedId, setSelectedId] = useState<string | null>(null);
  const [mode, setMode] = useState<'create' | 'edit' | 'availability' | null>(null);
  const [target, setTarget] = useState<PlatformPlanRow | null>(null);
  const [form, setForm] = useState<PlanForm>(EMPTY_FORM);
  const [notice, setNotice] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);

  const listQuery = useQuery<PlatformPaginated<PlatformPlanRow>>({
    queryKey: ['platform-plans', search, domainFilter, activeFilter, page],
    queryFn: () =>
      apiClient.getPlatformPlans({
        search: search || undefined,
        billing_domain: domainFilter || undefined,
        is_active: activeFilter === '' ? undefined : activeFilter === 'active',
        page,
        per_page: 20,
      }),
    enabled: canView,
    retry: false,
  });

  const cataloguesQuery = useQuery<PlatformPlanCatalogues>({
    queryKey: ['platform-plan-catalogues'],
    queryFn: () => apiClient.getPlatformPlanCatalogues(),
    enabled: canManage,
    retry: false,
  });

  const detailQuery = useQuery<PlatformPlanDetail>({
    queryKey: ['platform-plan', selectedId],
    queryFn: () => apiClient.getPlatformPlan(selectedId as string),
    enabled: !!selectedId,
    retry: false,
  });

  const invalidate = () => {
    queryClient.invalidateQueries({ queryKey: ['platform-plans'] });
    queryClient.invalidateQueries({ queryKey: ['platform-plan'] });
    queryClient.invalidateQueries({ queryKey: ['platform-ecosystem-overview'] });
  };

  const failure = (err: unknown, fallback: string) => {
    setError(apiErrorMessage(err, fallback));
  };

  const saveMutation = useMutation({
    mutationFn: (payload: { id?: string; body: Record<string, unknown> }) =>
      payload.id
        ? apiClient.updatePlatformPlan(payload.id, payload.body)
        : apiClient.createPlatformPlan(payload.body),
    onSuccess: (res: { message?: string }) => {
      setNotice(res?.message || 'Package saved.');
      setError(null);
      setMode(null);
      setTarget(null);
      setForm(EMPTY_FORM);
      invalidate();
    },
    onError: (err) => failure(err, 'Failed to save the package.'),
  });

  const availabilityMutation = useMutation({
    mutationFn: (payload: { id: string; is_active: boolean; reason: string }) =>
      apiClient.updatePlatformPlanAvailability(payload.id, {
        is_active: payload.is_active,
        reason: payload.reason,
      }),
    onSuccess: (res: { message?: string }) => {
      setNotice(res?.message || 'Package availability updated.');
      setError(null);
      setMode(null);
      setTarget(null);
      invalidate();
    },
    onError: (err) => failure(err, 'Failed to update availability.'),
  });

  const openCreate = () => {
    setTarget(null);
    setForm({ ...EMPTY_FORM });
    setError(null);
    setNotice(null);
    setMode('create');
  };

  const openEdit = (row: PlatformPlanRow) => {
    setTarget(row);
    setForm({
      name: row.name,
      provider_type: row.provider_type,
      currency: row.currency,
      monthly_price: String(row.monthly_price),
      yearly_price: String(row.yearly_price),
      description: row.description ?? '',
      sort_order: String(row.sort_order),
      reason: '',
      acknowledge: false,
      entitlements: null,
    });
    setError(null);
    setNotice(null);
    setMode('edit');
    setSelectedId(row.id);
  };

  const submitForm = () => {
    const entitlements = effectiveEntitlements
      .filter((e) => e.resource_code !== '')
      .map((e) => ({
        resource_code: e.resource_code,
        limit: Number(e.limit || 0),
        reset_period: e.reset_period || 'never',
      }));

    if (mode === 'create') {
      saveMutation.mutate({
        body: {
          name: form.name.trim(),
          provider_type: form.provider_type,
          currency: form.currency,
          monthly_price: Number(form.monthly_price || 0),
          yearly_price: Number(form.yearly_price || 0),
          description: form.description.trim() || null,
          sort_order: Number(form.sort_order || 0),
          reason: form.reason.trim(),
        },
      });
      return;
    }

    if (mode === 'edit' && target) {
      saveMutation.mutate({
        id: target.id,
        body: {
          name: form.name.trim(),
          provider_type: form.provider_type,
          currency: form.currency,
          monthly_price: Number(form.monthly_price || 0),
          yearly_price: Number(form.yearly_price || 0),
          description: form.description.trim() || null,
          sort_order: Number(form.sort_order || 0),
          reason: form.reason.trim(),
          acknowledge_existing_subscribers: form.acknowledge,
          entitlements,
        },
      });
    }
  };

  if (!canView) return <EcosystemForbidden module="Plans & Packages" />;

  const items = listQuery.data?.items ?? [];
  const meta = listQuery.data?.meta;
  const detail = detailQuery.data;
  const catalogues = cataloguesQuery.data;
  const providerTypes = catalogues?.provider_types ?? [];
  const resources = catalogues?.capability_resources ?? [];
  const liveTotal = target?.live_subscribers.total ?? 0;
  const effectiveEntitlements: EntitlementDraft[] =
    form.entitlements ??
    (mode === 'edit' && detail && target && detail.plan.id === target.id
      ? toEntitlementDrafts(detail.entitlements)
      : []);

  return (
    <div className="space-y-6">
      <header className="flex flex-wrap items-start justify-between gap-4">
        <div>
          <div className="inline-flex items-center gap-2 px-3 py-1 rounded-full bg-brand/15 text-brand-ink text-xs font-semibold mb-2">
            <Layers className="w-3.5 h-3.5" />
            <span>TYBUEL Commercial Catalogue</span>
          </div>
          <h1 className="font-display text-2xl sm:text-3xl font-bold text-ink">Plans &amp; Packages</h1>
          <p className="text-sm text-ink-soft mt-1 max-w-3xl">
            Global package catalogue for Organizations and Independent Specialists. Packages are
            never hard-deleted, price and entitlement changes require an explicit reason, and any
            change affecting live subscribers additionally requires acknowledgement.
          </p>
        </div>
        <div className="flex items-center gap-2">
          <div className="inline-flex items-center gap-2 px-3 py-1.5 rounded-xl bg-panel border border-edge text-xs text-ink-soft">
            <Shield className="w-4 h-4 text-brand-ink" />
            <span>{meta ? `${meta.total} package(s)` : 'Loading…'}</span>
          </div>
          <button
            type="button"
            disabled={!canManage}
            title={canManage ? 'Create a package' : 'Requires the plans_manage capability'}
            onClick={openCreate}
            className="inline-flex items-center gap-2 px-4 py-2.5 rounded-xl bg-brand text-on-brand text-xs font-semibold hover:opacity-95 transition-opacity cursor-pointer disabled:opacity-40 disabled:cursor-not-allowed"
          >
            <Plus className="w-4 h-4" />
            <span>New Package</span>
          </button>
        </div>
      </header>

      <section className="space-y-4">
        <div className="bg-panel border border-edge rounded-2xl p-4 flex flex-wrap gap-3 text-xs">
          <label className="relative flex-1 min-w-56">
            <Search className="w-4 h-4 absolute left-3 top-1/2 -translate-y-1/2 text-ink-mute" />
            <input
              value={search}
              onChange={(e) => {
                setSearch(e.target.value);
                setPage(1);
              }}
              placeholder="Search package name or slug…"
              className={`${inputClass} pl-9`}
            />
          </label>
          <select
            value={domainFilter}
            onChange={(e) => {
              setDomainFilter(e.target.value);
              setPage(1);
            }}
            className="px-3 py-2 rounded-xl bg-panel-2 border border-edge text-ink"
          >
            <option value="">All Billing Domains</option>
            <option value="organization">Organizations</option>
            <option value="specialist">Independent Specialists</option>
          </select>
          <select
            value={activeFilter}
            onChange={(e) => {
              setActiveFilter(e.target.value);
              setPage(1);
            }}
            className="px-3 py-2 rounded-xl bg-panel-2 border border-edge text-ink"
          >
            <option value="">All Availability</option>
            <option value="active">Available</option>
            <option value="inactive">Disabled</option>
          </select>
        </div>

        {(notice || error) && <ActionNotice kind={notice ? 'ok' : 'bad'}>{notice || error}</ActionNotice>}

        <div className="bg-panel border border-edge rounded-2xl overflow-hidden">
          {listQuery.isLoading ? (
            <LoadingRow label="Loading packages…" />
          ) : items.length === 0 ? (
            <EmptyRow label="No packages match the current filters." />
          ) : (
            <div className="divide-y divide-edge-soft">
              {items.map((row) => (
                <div
                  key={row.id}
                  className="p-4 flex flex-wrap items-start justify-between gap-4 text-xs"
                >
                  <div className="space-y-1.5 min-w-0">
                    <div className="flex flex-wrap items-center gap-2">
                      <span className="font-semibold text-ink text-sm">{row.name}</span>
                      <EcosystemBadge tone={row.billing_domain === 'specialist' ? 'brand' : 'mute'}>
                        {row.billing_domain}
                      </EcosystemBadge>
                      <EcosystemBadge tone={planTone(row)}>
                        {row.is_active ? 'available' : 'disabled'}
                      </EcosystemBadge>
                    </div>
                    <p className="text-ink-mute font-mono">{row.slug}</p>
                    <p className="text-ink-soft">
                      <span className="font-semibold text-ink">
                        {row.currency} {row.monthly_price.toLocaleString()}
                      </span>
                      /month • {row.currency} {row.yearly_price.toLocaleString()}/year •{' '}
                      {row.entitlements_count} entitlement(s)
                    </p>
                    <p className="text-ink-soft">
                      Live subscribers{' '}
                      <span className="font-semibold text-ink">{row.live_subscribers.total}</span>{' '}
                      (org {row.live_subscribers.organization} • spec{' '}
                      {row.live_subscribers.specialist})
                    </p>
                  </div>

                  <div className="flex items-center gap-2 shrink-0">
                    <button
                      type="button"
                      onClick={() => setSelectedId(row.id)}
                      className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-panel-2 border border-edge text-ink-soft hover:text-ink font-semibold cursor-pointer"
                    >
                      <Eye className="w-3.5 h-3.5" />
                      <span>Details</span>
                    </button>
                    <button
                      type="button"
                      disabled={!canManage}
                      title={canManage ? 'Edit package' : 'Requires the plans_manage capability'}
                      onClick={() => openEdit(row)}
                      className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-brand/15 text-brand-ink border border-brand/25 font-semibold hover:bg-brand/25 transition-colors cursor-pointer disabled:opacity-40 disabled:cursor-not-allowed"
                    >
                      <Edit3 className="w-3.5 h-3.5" />
                      <span>Edit</span>
                    </button>
                    <button
                      type="button"
                      disabled={!canManage}
                      title={canManage ? 'Toggle availability' : 'Requires the plans_manage capability'}
                      onClick={() => {
                        setTarget(row);
                        setForm({ ...EMPTY_FORM });
                        setError(null);
                        setNotice(null);
                        setMode('availability');
                      }}
                      className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-panel-2 border border-edge text-ink-soft hover:text-ink font-semibold cursor-pointer disabled:opacity-40 disabled:cursor-not-allowed"
                    >
                      <ToggleLeft className="w-3.5 h-3.5" />
                      <span>Availability</span>
                    </button>
                  </div>
                </div>
              ))}
            </div>
          )}

          <PlatformPagination meta={meta} page={page} setPage={setPage} label="package" />
        </div>
      </section>

      {selectedId && (
        <PlatformModal
          title={detail?.plan.name ?? 'Package'}
          subtitle={detail ? `${detail.plan.slug} • ${detail.plan.provider_type}` : 'Loading…'}
          onClose={() => setSelectedId(null)}
          maxWidth="max-w-4xl"
        >
          {detailQuery.isLoading ? (
            <LoadingRow label="Loading package detail…" />
          ) : !detail ? (
            <EmptyRow label="Package not found." />
          ) : (
            <div className="space-y-4">
              <DetailSection title="Package">
                <KeyValue
                  label="Availability"
                  value={
                    <EcosystemBadge tone={detail.plan.is_active ? 'ok' : 'mute'}>
                      {detail.plan.is_active ? 'available' : 'disabled'}
                    </EcosystemBadge>
                  }
                />
                <KeyValue label="Billing domain" value={detail.plan.billing_domain} />
                <KeyValue
                  label="Price"
                  value={`${detail.plan.currency} ${detail.plan.monthly_price.toLocaleString()}/month • ${detail.plan.currency} ${detail.plan.yearly_price.toLocaleString()}/year`}
                />
                <KeyValue label="Staff limit" value={detail.plan.staff_limit} />
                <KeyValue label="Branch limit" value={detail.plan.branches_limit} />
                <KeyValue label="Storage (GB)" value={detail.plan.storage_limit_gb} />
                <KeyValue label="Support level" value={detail.plan.support_level ?? '—'} />
                <KeyValue label="Description" value={detail.plan.description ?? '—'} />
              </DetailSection>

              <DetailSection title={`Entitlements (${detail.entitlements.filter((e) => e.is_active).length} active)`}>
                {detail.entitlements.length === 0 ? (
                  <p className="text-ink-mute">No capability entitlements configured.</p>
                ) : (
                  <div className="space-y-1.5">
                    {detail.entitlements.map((e) => (
                      <div key={e.id ?? e.resource_code} className="flex items-center justify-between gap-2">
                        <span className="text-ink">
                          {e.resource_name ?? e.resource_code}
                          <span className="text-ink-mute font-mono"> ({e.resource_code})</span>
                        </span>
                        <span className="flex items-center gap-1.5">
                          <span className="text-ink-soft">
                            limit {e.limit} • {e.reset_period ?? 'never'}
                          </span>
                          <EcosystemBadge tone={e.is_active ? 'ok' : 'mute'}>
                            {e.is_active ? 'active' : 'inactive'}
                          </EcosystemBadge>
                        </span>
                      </div>
                    ))}
                  </div>
                )}
              </DetailSection>

              <DetailSection title="Live Subscribers">
                <KeyValue label="Organizations" value={detail.live_subscribers.organization} />
                <KeyValue label="Independent Specialists" value={detail.live_subscribers.specialist} />
                <KeyValue label="Total" value={detail.live_subscribers.total} />
              </DetailSection>

              <div className="bg-warn/10 border border-warn/30 rounded-xl p-3 text-[11px] text-warn leading-relaxed">
                {detail.lifecycle_note}
              </div>
            </div>
          )}
        </PlatformModal>
      )}

      {(mode === 'create' || mode === 'edit') && (
        <PlatformModal
          title={mode === 'create' ? 'Create Package' : `Edit ${target?.name ?? 'Package'}`}
          subtitle={
            mode === 'edit' && liveTotal > 0
              ? `${liveTotal} live subscriber(s) affected by future renewals`
              : 'Values are validated by the backend before anything is written'
          }
          onClose={() => setMode(null)}
          maxWidth="max-w-3xl"
        >
          <div className="space-y-3">
            {cataloguesQuery.isLoading && (
              <p className="text-ink-mute">Loading catalogue reference data…</p>
            )}

            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
              <label className="block space-y-1">
                <span className="text-ink-soft">Name (required)</span>
                <input
                  value={form.name}
                  onChange={(e) => setForm({ ...form, name: e.target.value })}
                  className={inputClass}
                  maxLength={120}
                />
              </label>
              <label className="block space-y-1">
                <span className="text-ink-soft">Applicable Provider type (required)</span>
                <select
                  value={form.provider_type}
                  onChange={(e) => setForm({ ...form, provider_type: e.target.value })}
                  className={inputClass}
                >
                  <option value="">Select…</option>
                  {providerTypes.map((t) => (
                    <option key={t.key} value={t.key}>
                      {t.name} — {t.billing_domain}
                    </option>
                  ))}
                </select>
              </label>
              <label className="block space-y-1">
                <span className="text-ink-soft">Monthly price (required)</span>
                <input
                  type="number"
                  min={0}
                  step="0.01"
                  value={form.monthly_price}
                  onChange={(e) => setForm({ ...form, monthly_price: e.target.value })}
                  className={inputClass}
                />
              </label>
              <label className="block space-y-1">
                <span className="text-ink-soft">Annual price</span>
                <input
                  type="number"
                  min={0}
                  step="0.01"
                  value={form.yearly_price}
                  onChange={(e) => setForm({ ...form, yearly_price: e.target.value })}
                  className={inputClass}
                />
              </label>
              <label className="block space-y-1">
                <span className="text-ink-soft">Currency (configured on the platform only)</span>
                <select
                  value={form.currency}
                  onChange={(e) => setForm({ ...form, currency: e.target.value })}
                  className={inputClass}
                >
                  {(catalogues?.supported_currencies ?? ['UGX']).map((c) => (
                    <option key={c} value={c}>
                      {c}
                    </option>
                  ))}
                </select>
              </label>
              <label className="block space-y-1">
                <span className="text-ink-soft">Display order</span>
                <input
                  type="number"
                  min={0}
                  value={form.sort_order}
                  onChange={(e) => setForm({ ...form, sort_order: e.target.value })}
                  className={inputClass}
                />
              </label>
            </div>

            <label className="block space-y-1">
              <span className="text-ink-soft">Description</span>
              <textarea
                value={form.description}
                onChange={(e) => setForm({ ...form, description: e.target.value })}
                rows={2}
                maxLength={1000}
                className={inputClass}
              />
            </label>

            {mode === 'edit' && (
              <DetailSection title="Capability entitlements">
                <p className="text-ink-mute">
                  Only canonical capability codes are accepted. Rows removed here are deactivated,
                  never deleted, so billing history stays intact.
                </p>
                {effectiveEntitlements.map((ent, index) => (
                  <div key={`ent-${index}`} className="flex flex-wrap items-center gap-2">
                    <select
                      value={ent.resource_code}
                      onChange={(e) => {
                        const next = [...effectiveEntitlements];
                        next[index] = { ...ent, resource_code: e.target.value };
                        setForm({ ...form, entitlements: next });
                      }}
                      className={`${inputClass} flex-1 min-w-44`}
                    >
                      <option value="">Select capability…</option>
                      {resources.map((r) => (
                        <option key={r.code} value={r.code}>
                          {r.name}
                        </option>
                      ))}
                    </select>
                    <input
                      type="number"
                      value={ent.limit}
                      onChange={(e) => {
                        const next = [...effectiveEntitlements];
                        next[index] = { ...ent, limit: e.target.value };
                        setForm({ ...form, entitlements: next });
                      }}
                      className={`${inputClass} w-24`}
                      title="Limit (-1 = unlimited)"
                    />
                    <select
                      value={ent.reset_period}
                      onChange={(e) => {
                        const next = [...effectiveEntitlements];
                        next[index] = { ...ent, reset_period: e.target.value };
                        setForm({ ...form, entitlements: next });
                      }}
                      className={`${inputClass} w-32`}
                    >
                      {(catalogues?.reset_periods ?? ['never']).map((r) => (
                        <option key={r} value={r}>
                          {r}
                        </option>
                      ))}
                    </select>
                    <button
                      type="button"
                      onClick={() =>
                        setForm({
                          ...form,
                          entitlements: effectiveEntitlements.filter((_, i) => i !== index),
                        })
                      }
                      className="p-2 rounded-lg border border-edge text-ink-soft hover:text-bad cursor-pointer"
                      aria-label="Remove entitlement"
                    >
                      <Trash2 className="w-3.5 h-3.5" />
                    </button>
                  </div>
                ))}
                <button
                  type="button"
                  onClick={() =>
                    setForm({
                      ...form,
                      entitlements: [
                        ...effectiveEntitlements,
                        { resource_code: '', limit: '0', reset_period: 'never' },
                      ],
                    })
                  }
                  className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-panel border border-edge text-ink-soft hover:text-ink cursor-pointer"
                >
                  <Plus className="w-3.5 h-3.5" />
                  <span>Add entitlement</span>
                </button>
              </DetailSection>
            )}

            {mode === 'edit' && liveTotal > 0 && (
              <label className="flex items-start gap-2 bg-warn/10 border border-warn/30 rounded-xl p-3 cursor-pointer">
                <input
                  type="checkbox"
                  checked={form.acknowledge}
                  onChange={(e) => setForm({ ...form, acknowledge: e.target.checked })}
                  className="mt-0.5 accent-brand"
                />
                <span className="text-warn">
                  I understand this package has {liveTotal} live subscriber(s). Automatic plan
                  versioning / grandfathering is not implemented, so price or entitlement
                  reductions apply on their next renewal.
                </span>
              </label>
            )}

            <label className="block space-y-1">
              <span className="text-ink-soft">Reason (required)</span>
              <textarea
                value={form.reason}
                onChange={(e) => setForm({ ...form, reason: e.target.value })}
                rows={2}
                maxLength={1000}
                placeholder="Why is this catalogue change being made?"
                className={inputClass}
              />
            </label>

            {error && <ActionNotice kind="bad">{error}</ActionNotice>}

            <div className="flex items-center justify-end gap-2">
              <button type="button" onClick={() => setMode(null)} className={ghostButtonClass}>
                Cancel
              </button>
              <button
                type="button"
                disabled={
                  saveMutation.isPending ||
                  form.name.trim() === '' ||
                  form.provider_type === '' ||
                  form.monthly_price === '' ||
                  form.reason.trim() === ''
                }
                onClick={submitForm}
                className={primaryButtonClass}
              >
                {saveMutation.isPending && <Loader2 className="w-4 h-4 animate-spin" />}
                <span>{mode === 'create' ? 'Create Package' : 'Save Changes'}</span>
              </button>
            </div>
          </div>
        </PlatformModal>
      )}

      {mode === 'availability' && target && (
        <PlatformModal
          title="Package Availability"
          subtitle={`${target.name} • currently ${target.is_active ? 'available' : 'disabled'}`}
          onClose={() => setMode(null)}
          maxWidth="max-w-lg"
        >
          <div className="space-y-3">
            <p className="text-ink-soft">
              Disabling a package stops new purchases only. Existing subscriptions, invoices and
              billing history are untouched, and the package is never deleted.
            </p>
            <label className="block space-y-1">
              <span className="text-ink-soft">Reason (required)</span>
              <textarea
                value={form.reason}
                onChange={(e) => setForm({ ...form, reason: e.target.value })}
                rows={3}
                maxLength={1000}
                className={inputClass}
              />
            </label>

            {error && <ActionNotice kind="bad">{error}</ActionNotice>}

            <div className="flex items-center justify-end gap-2">
              <button type="button" onClick={() => setMode(null)} className={ghostButtonClass}>
                Cancel
              </button>
              <button
                type="button"
                disabled={availabilityMutation.isPending || form.reason.trim() === ''}
                onClick={() =>
                  availabilityMutation.mutate({
                    id: target.id,
                    is_active: !target.is_active,
                    reason: form.reason.trim(),
                  })
                }
                className={primaryButtonClass}
              >
                {availabilityMutation.isPending && <Loader2 className="w-4 h-4 animate-spin" />}
                <span>{target.is_active ? 'Disable Package' : 'Enable Package'}</span>
              </button>
            </div>
          </div>
        </PlatformModal>
      )}
    </div>
  );
}
