'use client';

import { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Building2, Eye, Loader2, Search, Shield, UserCheck } from 'lucide-react';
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
  type Tone,
} from './shared';
import type {
  PlatformOrganizationDetail,
  PlatformOrganizationRow,
  PlatformPaginated,
} from './types';

function statusTone(status: string): Tone {
  if (status === 'active') return 'ok';
  if (status === 'suspended') return 'warn';
  return 'mute';
}

function trialTone(status: string): Tone {
  if (status === 'trialing') return 'brand';
  if (status === 'trial_expired') return 'warn';
  if (status === 'converted') return 'ok';
  return 'mute';
}

const STATUS_LABELS: Record<string, string> = {
  active: 'Active',
  suspended: 'Suspended',
  inactive: 'Inactive',
};

export default function PlatformOrganizationsWorkspace() {
  const { platformCapabilities } = useRole();
  const queryClient = useQueryClient();

  const canView = !!platformCapabilities?.can_view_ecosystem;
  const canManage = !!platformCapabilities?.can_manage_ecosystem;

  const [search, setSearch] = useState('');
  const [statusFilter, setStatusFilter] = useState('');
  const [typeFilter, setTypeFilter] = useState('');
  const [page, setPage] = useState(1);

  const [selectedId, setSelectedId] = useState<string | null>(null);
  const [statusTarget, setStatusTarget] = useState<PlatformOrganizationRow | null>(null);
  const [nextStatus, setNextStatus] = useState('suspended');
  const [reason, setReason] = useState('');
  const [notice, setNotice] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);

  const listQuery = useQuery<PlatformPaginated<PlatformOrganizationRow>>({
    queryKey: ['platform-organizations', search, statusFilter, typeFilter, page],
    queryFn: () =>
      apiClient.getPlatformOrganizations({
        search: search || undefined,
        status: statusFilter || undefined,
        type: typeFilter || undefined,
        page,
        per_page: 20,
      }),
    enabled: canView,
    retry: false,
  });

  const detailQuery = useQuery<PlatformOrganizationDetail>({
    queryKey: ['platform-organization', selectedId],
    queryFn: () => apiClient.getPlatformOrganization(selectedId as string),
    enabled: !!selectedId,
    retry: false,
  });

  const statusMutation = useMutation({
    mutationFn: (payload: { id: string; status: string; reason: string }) =>
      apiClient.updatePlatformOrganizationStatus(payload.id, {
        status: payload.status,
        reason: payload.reason,
      }),
    onSuccess: (res: { message?: string }) => {
      setNotice(res?.message || 'Organization status updated.');
      setError(null);
      setStatusTarget(null);
      setReason('');
      queryClient.invalidateQueries({ queryKey: ['platform-organizations'] });
      queryClient.invalidateQueries({ queryKey: ['platform-organization'] });
      queryClient.invalidateQueries({ queryKey: ['platform-ecosystem-overview'] });
    },
    onError: (err) => setError(apiErrorMessage(err, 'Failed to update organization status.')),
  });

  if (!canView) return <EcosystemForbidden module="Organizations directory" />;

  const items = listQuery.data?.items ?? [];
  const meta = listQuery.data?.meta;
  const detail = detailQuery.data;

  return (
    <div className="space-y-6">
      <header className="flex flex-wrap items-start justify-between gap-4">
        <div>
          <div className="inline-flex items-center gap-2 px-3 py-1 rounded-full bg-brand/15 text-brand-ink text-xs font-semibold mb-2">
            <Building2 className="w-3.5 h-3.5" />
            <span>TYBUEL Ecosystem Directory</span>
          </div>
          <h1 className="font-display text-2xl sm:text-3xl font-bold text-ink">Organizations</h1>
          <p className="text-sm text-ink-soft mt-1 max-w-3xl">
            Cross-tenant view of Organizations with their owners, Providers, Locations and current
            subscription. Administration is restricted to non-destructive lifecycle status changes;
            ownership, membership and structure are never modified from here.
          </p>
        </div>
        <div className="inline-flex items-center gap-2 px-3 py-1.5 rounded-xl bg-panel border border-edge text-xs text-ink-soft">
          <Shield className="w-4 h-4 text-brand-ink" />
          <span>{meta ? `${meta.total} organization(s)` : 'Loading…'}</span>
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
              placeholder="Search name, slug or email…"
              className={`${inputClass} pl-9`}
            />
          </label>
          <select
            value={statusFilter}
            onChange={(e) => {
              setStatusFilter(e.target.value);
              setPage(1);
            }}
            className="px-3 py-2 rounded-xl bg-panel-2 border border-edge text-ink"
          >
            <option value="">All Statuses</option>
            <option value="active">Active</option>
            <option value="suspended">Suspended</option>
            <option value="inactive">Inactive</option>
          </select>
          <select
            value={typeFilter}
            onChange={(e) => {
              setTypeFilter(e.target.value);
              setPage(1);
            }}
            className="px-3 py-2 rounded-xl bg-panel-2 border border-edge text-ink"
          >
            <option value="">All Types</option>
            <option value="business">Business</option>
            <option value="personal">Personal</option>
          </select>
        </div>

        {(notice || error) && (
          <ActionNotice kind={notice ? 'ok' : 'bad'}>{notice || error}</ActionNotice>
        )}

        <div className="bg-panel border border-edge rounded-2xl overflow-hidden">
          {listQuery.isLoading ? (
            <LoadingRow label="Loading organizations…" />
          ) : items.length === 0 ? (
            <EmptyRow label="No organizations match the current filters." />
          ) : (
            <div className="divide-y divide-edge-soft">
              {items.map((org) => (
                <div
                  key={org.id}
                  className="p-4 flex flex-wrap items-start justify-between gap-4 text-xs"
                >
                  <div className="space-y-1.5 min-w-0">
                    <div className="flex flex-wrap items-center gap-2">
                      <span className="font-semibold text-ink text-sm">{org.name}</span>
                      <EcosystemBadge tone={statusTone(org.status)}>
                        {STATUS_LABELS[org.status] ?? org.status}
                      </EcosystemBadge>
                      <EcosystemBadge>{org.type}</EcosystemBadge>
                      {org.trial_status !== 'none' && (
                        <EcosystemBadge tone={trialTone(org.trial_status)}>
                          {org.trial_status.replace('_', ' ')}
                        </EcosystemBadge>
                      )}
                    </div>
                    <p className="text-ink-mute font-mono">{org.slug}</p>
                    <p className="text-ink-soft">
                      Owner:{' '}
                      <span className="text-ink">
                        {org.owner.kind === 'unassigned' || !org.owner.name
                          ? 'Unassigned'
                          : `${org.owner.name} (${org.owner.kind})`}
                      </span>
                    </p>
                    <p className="text-ink-soft">
                      Providers <span className="font-semibold text-ink">{org.providers_count}</span>{' '}
                      • Locations <span className="font-semibold text-ink">{org.locations_count}</span>{' '}
                      • Members <span className="font-semibold text-ink">{org.memberships_count}</span>
                      {org.subscription && (
                        <>
                          {' '}
                          • Plan{' '}
                          <span className="text-ink">
                            {org.subscription.plan_name ?? '—'} ({org.subscription.status})
                          </span>
                        </>
                      )}
                    </p>
                  </div>

                  <div className="flex items-center gap-2 shrink-0">
                    <button
                      type="button"
                      onClick={() => setSelectedId(org.id)}
                      className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-panel-2 border border-edge text-ink-soft hover:text-ink font-semibold cursor-pointer"
                    >
                      <Eye className="w-3.5 h-3.5" />
                      <span>Details</span>
                    </button>
                    <button
                      type="button"
                      disabled={!canManage}
                      title={
                        canManage
                          ? 'Change lifecycle status'
                          : 'Requires the ecosystem_manage capability'
                      }
                      onClick={() => {
                        setStatusTarget(org);
                        setNextStatus(org.status === 'suspended' ? 'active' : 'suspended');
                        setReason('');
                        setError(null);
                        setNotice(null);
                      }}
                      className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-brand/15 text-brand-ink border border-brand/25 font-semibold hover:bg-brand/25 transition-colors cursor-pointer disabled:opacity-40 disabled:cursor-not-allowed"
                    >
                      <UserCheck className="w-3.5 h-3.5" />
                      <span>Status</span>
                    </button>
                  </div>
                </div>
              ))}
            </div>
          )}

          <PlatformPagination meta={meta} page={page} setPage={setPage} label="organization" />
        </div>
      </section>

      {selectedId && (
        <PlatformModal
          title={detail?.organization.name ?? 'Organization'}
          subtitle={detail ? `${detail.organization.slug} • ${detail.organization.type}` : 'Loading…'}
          onClose={() => setSelectedId(null)}
          maxWidth="max-w-4xl"
        >
          {detailQuery.isLoading ? (
            <LoadingRow label="Loading organization detail…" />
          ) : !detail ? (
            <EmptyRow label="Organization not found." />
          ) : (
            <div className="space-y-4">
              <DetailSection title="Identity">
                <KeyValue label="Status" value={<EcosystemBadge tone={statusTone(detail.organization.status)}>{STATUS_LABELS[detail.organization.status] ?? detail.organization.status}</EcosystemBadge>} />
                <KeyValue label="Email" value={detail.organization.email ?? '—'} />
                <KeyValue label="Phone" value={detail.organization.phone ?? '—'} />
                <KeyValue label="Owner" value={`${detail.organization.owner.name ?? 'Unassigned'} (${detail.organization.owner.kind})`} />
                <KeyValue label="Registered" value={new Date(detail.organization.registered_at).toLocaleDateString()} />
                <KeyValue label="Description" value={detail.organization.description ?? '—'} />
              </DetailSection>

              <DetailSection title={`Memberships (${detail.memberships.length})`}>
                {detail.memberships.length === 0 ? (
                  <p className="text-ink-mute">No memberships recorded.</p>
                ) : (
                  <div className="space-y-1.5">
                    {detail.memberships.map((m) => (
                      <div key={m.id} className="flex items-center justify-between gap-2">
                        <span className="text-ink">
                          {m.name ?? '—'} <span className="text-ink-mute">({m.email ?? '—'})</span>
                        </span>
                        <span className="flex items-center gap-1.5">
                          <EcosystemBadge tone={m.role === 'org_owner' ? 'brand' : 'mute'}>
                            {m.role}
                          </EcosystemBadge>
                          <EcosystemBadge tone={m.status === 'accepted' ? 'ok' : 'warn'}>
                            {m.status}
                          </EcosystemBadge>
                        </span>
                      </div>
                    ))}
                  </div>
                )}
              </DetailSection>

              <DetailSection title={`Providers (${detail.providers.length})`}>
                {detail.providers.length === 0 ? (
                  <p className="text-ink-mute">No Providers under this Organization.</p>
                ) : (
                  <div className="space-y-1.5">
                    {detail.providers.map((p) => (
                      <div key={p.id} className="flex items-center justify-between gap-2">
                        <span className="text-ink">{p.display_name}</span>
                        <span className="flex items-center gap-1.5">
                          <span className="text-ink-mute">{p.locations_count} location(s)</span>
                          <EcosystemBadge tone={p.active ? 'ok' : 'mute'}>{p.status}</EcosystemBadge>
                        </span>
                      </div>
                    ))}
                  </div>
                )}
              </DetailSection>

              <DetailSection title={`Locations (${detail.locations.length} of ${detail.locations_total})`}>
                {detail.locations.length === 0 ? (
                  <p className="text-ink-mute">No Locations recorded.</p>
                ) : (
                  <div className="space-y-1.5">
                    {detail.locations.map((l) => (
                      <div key={l.id} className="flex items-center justify-between gap-2">
                        <span className="text-ink">
                          {l.name}
                          {l.is_primary && <span className="text-brand-ink"> • primary</span>}
                        </span>
                        <span className="text-ink-mute">
                          {[l.city, l.country].filter(Boolean).join(', ') || '—'}
                        </span>
                      </div>
                    ))}
                  </div>
                )}
              </DetailSection>

              <DetailSection title={`Subscriptions (${detail.subscriptions_total})`}>
                {detail.subscriptions.length === 0 ? (
                  <p className="text-ink-mute">No subscription recorded.</p>
                ) : (
                  <div className="space-y-1.5">
                    {detail.subscriptions.map((s) => (
                      <div key={s.id} className="flex items-center justify-between gap-2">
                        <span className="text-ink">
                          {s.plan_name ?? '—'} <span className="text-ink-mute">({s.billing_cycle ?? '—'})</span>
                        </span>
                        <EcosystemBadge tone={s.status === 'active' ? 'ok' : s.status === 'trialing' ? 'brand' : 'warn'}>
                          {s.status}
                        </EcosystemBadge>
                      </div>
                    ))}
                  </div>
                )}
              </DetailSection>

              <DetailSection title={`Recent Invoices (${detail.invoices.length})`}>
                {detail.invoices.length === 0 ? (
                  <p className="text-ink-mute">No invoices recorded.</p>
                ) : (
                  <div className="space-y-1.5">
                    {detail.invoices.map((i) => (
                      <div key={i.id} className="flex items-center justify-between gap-2">
                        <span className="font-mono text-ink">{i.invoice_number}</span>
                        <span className="flex items-center gap-1.5">
                          <span className="text-ink-soft">
                            {i.currency} {i.total.toFixed(2)}
                          </span>
                          <EcosystemBadge tone={i.status === 'paid' ? 'ok' : i.status === 'pending' ? 'warn' : 'mute'}>
                            {i.status}
                          </EcosystemBadge>
                        </span>
                      </div>
                    ))}
                  </div>
                )}
              </DetailSection>

              <DetailSection title="Administrative Activity">
                {detail.administrative_activity.length === 0 ? (
                  <p className="text-ink-mute">No administrative actions recorded for this Organization.</p>
                ) : (
                  <div className="space-y-1.5">
                    {detail.administrative_activity.map((a) => (
                      <div key={a.id} className="flex items-start justify-between gap-2">
                        <div className="min-w-0">
                          <p className="font-mono text-brand-ink">{a.action}</p>
                          <p className="text-ink-mute">
                            {a.actor_name ?? 'System'} • {a.reason ?? 'No reason recorded'}
                          </p>
                        </div>
                        <span className="text-ink-mute shrink-0">
                          {new Date(a.created_at).toLocaleString()}
                        </span>
                      </div>
                    ))}
                  </div>
                )}
              </DetailSection>
            </div>
          )}
        </PlatformModal>
      )}

      {statusTarget && (
        <PlatformModal
          title="Change Organization Status"
          subtitle={`${statusTarget.name} • currently ${statusTarget.status}`}
          onClose={() => setStatusTarget(null)}
          maxWidth="max-w-lg"
        >
          <div className="space-y-3">
            <p className="text-ink-soft">
              This only toggles the Organization lifecycle flag. Ownership, memberships, Providers,
              Locations and billing history are untouched, and nothing is deleted.
            </p>

            <label className="block space-y-1">
              <span className="text-ink-soft">New status</span>
              <select
                value={nextStatus}
                onChange={(e) => setNextStatus(e.target.value)}
                className={inputClass}
              >
                <option value="active">Active</option>
                <option value="suspended">Suspended</option>
                <option value="inactive">Inactive</option>
              </select>
            </label>

            <label className="block space-y-1">
              <span className="text-ink-soft">Reason (required)</span>
              <textarea
                value={reason}
                onChange={(e) => setReason(e.target.value)}
                rows={3}
                maxLength={1000}
                placeholder="Why is this lifecycle change being applied?"
                className={inputClass}
              />
            </label>

            {error && <ActionNotice kind="bad">{error}</ActionNotice>}

            <div className="flex items-center justify-end gap-2">
              <button type="button" onClick={() => setStatusTarget(null)} className={ghostButtonClass}>
                Cancel
              </button>
              <button
                type="button"
                disabled={statusMutation.isPending || reason.trim() === ''}
                onClick={() =>
                  statusMutation.mutate({
                    id: statusTarget.id,
                    status: nextStatus,
                    reason: reason.trim(),
                  })
                }
                className={primaryButtonClass}
              >
                {statusMutation.isPending && <Loader2 className="w-4 h-4 animate-spin" />}
                <span>Apply Status</span>
              </button>
            </div>
          </div>
        </PlatformModal>
      )}
    </div>
  );
}
