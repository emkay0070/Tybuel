'use client';

import { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Eye, Loader2, Search, Shield, UserCheck, BadgeCheck, KeyRound } from 'lucide-react';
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
  PlatformPaginated,
  PlatformSpecialistDetail,
  PlatformSpecialistRow,
} from './types';

const VERIFICATION_OPTIONS = [
  'unverified',
  'submitted',
  'under_review',
  'approved',
  'verified',
  'expired',
  'revoked',
  'rejected',
];

function verificationTone(status: string | null): Tone {
  if (status === 'verified' || status === 'approved') return 'ok';
  if (status === 'under_review' || status === 'submitted') return 'warn';
  if (status === 'revoked' || status === 'rejected' || status === 'expired') return 'bad';
  return 'mute';
}

export default function PlatformSpecialistsWorkspace() {
  const { platformCapabilities } = useRole();
  const queryClient = useQueryClient();

  const canView = !!platformCapabilities?.can_view_ecosystem;
  const canManage = !!platformCapabilities?.can_manage_ecosystem;

  const [search, setSearch] = useState('');
  const [verificationFilter, setVerificationFilter] = useState('');
  const [accountFilter, setAccountFilter] = useState('');
  const [independentOnly, setIndependentOnly] = useState(false);
  const [page, setPage] = useState(1);

  const [selectedId, setSelectedId] = useState<string | null>(null);
  const [action, setAction] = useState<{
    kind: 'verification' | 'account';
    row: PlatformSpecialistRow;
  } | null>(null);
  const [nextVerification, setNextVerification] = useState('verified');
  const [nextActive, setNextActive] = useState(false);
  const [reason, setReason] = useState('');
  const [notice, setNotice] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);

  const listQuery = useQuery<PlatformPaginated<PlatformSpecialistRow>>({
    queryKey: ['platform-specialists', search, verificationFilter, accountFilter, independentOnly, page],
    queryFn: () =>
      apiClient.getPlatformSpecialists({
        search: search || undefined,
        verification_status: verificationFilter || undefined,
        account_status: accountFilter || undefined,
        independent_only: independentOnly || undefined,
        page,
        per_page: 20,
      }),
    enabled: canView,
    retry: false,
  });

  const detailQuery = useQuery<PlatformSpecialistDetail>({
    queryKey: ['platform-specialist', selectedId],
    queryFn: () => apiClient.getPlatformSpecialist(selectedId as string),
    enabled: !!selectedId,
    retry: false,
  });

  const invalidate = () => {
    queryClient.invalidateQueries({ queryKey: ['platform-specialists'] });
    queryClient.invalidateQueries({ queryKey: ['platform-specialist'] });
    queryClient.invalidateQueries({ queryKey: ['platform-ecosystem-overview'] });
  };

  const verificationMutation = useMutation({
    mutationFn: (payload: { id: string; status: string; reason: string }) =>
      apiClient.updatePlatformSpecialistVerification(payload.id, {
        status: payload.status,
        reason: payload.reason,
      }),
    onSuccess: (res: { message?: string }) => {
      setNotice(res?.message || 'Verification status updated.');
      setError(null);
      setAction(null);
      setReason('');
      invalidate();
    },
    onError: (err) => setError(apiErrorMessage(err, 'Failed to update verification status.')),
  });

  const accountMutation = useMutation({
    mutationFn: (payload: { id: string; is_active: boolean; reason: string }) =>
      apiClient.updatePlatformSpecialistAccountStatus(payload.id, {
        is_active: payload.is_active,
        reason: payload.reason,
      }),
    onSuccess: (res: { message?: string }) => {
      setNotice(res?.message || 'Specialist account status updated.');
      setError(null);
      setAction(null);
      setReason('');
      invalidate();
    },
    onError: (err) => setError(apiErrorMessage(err, 'Failed to update specialist account.')),
  });

  if (!canView) return <EcosystemForbidden module="Independent Specialists directory" />;

  const items = listQuery.data?.items ?? [];
  const meta = listQuery.data?.meta;
  const detail = detailQuery.data;

  return (
    <div className="space-y-6">
      <header className="flex flex-wrap items-start justify-between gap-4">
        <div>
          <div className="inline-flex items-center gap-2 px-3 py-1 rounded-full bg-brand/15 text-brand-ink text-xs font-semibold mb-2">
            <UserCheck className="w-3.5 h-3.5" />
            <span>TYBUEL Ecosystem Directory</span>
          </div>
          <h1 className="font-display text-2xl sm:text-3xl font-bold text-ink">
            Independent Specialists
          </h1>
          <p className="text-sm text-ink-soft mt-1 max-w-3xl">
            One row per global Specialist identity regardless of how many Provider or Location
            assignments exist. Verification review and login-account lifecycle are the only
            mutations available; identity duplication is never introduced here.
          </p>
        </div>
        <div className="inline-flex items-center gap-2 px-3 py-1.5 rounded-xl bg-panel border border-edge text-xs text-ink-soft">
          <Shield className="w-4 h-4 text-brand-ink" />
          <span>{meta ? `${meta.total} specialist(s)` : 'Loading…'}</span>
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
              placeholder="Search name, handle, email or phone…"
              className={`${inputClass} pl-9`}
            />
          </label>
          <select
            value={verificationFilter}
            onChange={(e) => {
              setVerificationFilter(e.target.value);
              setPage(1);
            }}
            className="px-3 py-2 rounded-xl bg-panel-2 border border-edge text-ink"
          >
            <option value="">All Verification States</option>
            {VERIFICATION_OPTIONS.map((v) => (
              <option key={v} value={v}>
                {v.replace('_', ' ')}
              </option>
            ))}
          </select>
          <select
            value={accountFilter}
            onChange={(e) => {
              setAccountFilter(e.target.value);
              setPage(1);
            }}
            className="px-3 py-2 rounded-xl bg-panel-2 border border-edge text-ink"
          >
            <option value="">All Account States</option>
            <option value="linked">Linked Account</option>
            <option value="active">Account Active</option>
            <option value="inactive">Account Inactive</option>
            <option value="none">No Account</option>
          </select>
          <label className="inline-flex items-center gap-2 px-3 py-2 rounded-xl bg-panel-2 border border-edge cursor-pointer">
            <input
              type="checkbox"
              checked={independentOnly}
              onChange={(e) => {
                setIndependentOnly(e.target.checked);
                setPage(1);
              }}
              className="accent-brand"
            />
            <span className="text-ink">Independent only</span>
          </label>
        </div>

        {(notice || error) && (
          <ActionNotice kind={notice ? 'ok' : 'bad'}>{notice || error}</ActionNotice>
        )}

        <div className="bg-panel border border-edge rounded-2xl overflow-hidden">
          {listQuery.isLoading ? (
            <LoadingRow label="Loading specialists…" />
          ) : items.length === 0 ? (
            <EmptyRow label="No specialists match the current filters." />
          ) : (
            <div className="divide-y divide-edge-soft">
              {items.map((sp) => (
                <div
                  key={sp.id}
                  className="p-4 flex flex-wrap items-start justify-between gap-4 text-xs"
                >
                  <div className="space-y-1.5 min-w-0">
                    <div className="flex flex-wrap items-center gap-2">
                      <span className="font-semibold text-ink text-sm">{sp.name}</span>
                      {sp.handle && <span className="text-ink-mute font-mono">@{sp.handle}</span>}
                      <EcosystemBadge tone={verificationTone(sp.verification_status)}>
                        {(sp.verification_status ?? 'unverified').replace('_', ' ')}
                      </EcosystemBadge>
                      <EcosystemBadge tone={sp.account_status === 'active' ? 'ok' : sp.account_status === 'inactive' ? 'bad' : 'mute'}>
                        account: {sp.account_status}
                      </EcosystemBadge>
                      {sp.is_independent && <EcosystemBadge tone="brand">independent</EcosystemBadge>}
                    </div>
                    <p className="text-ink-soft">
                      {sp.professional_category ?? 'Specialist'}
                      {sp.provider_name && <> • linked to {sp.provider_name}</>}
                    </p>
                    <p className="text-ink-soft">
                      Assignments <span className="font-semibold text-ink">{sp.assignments_count}</span>{' '}
                      (active <span className="font-semibold text-ink">{sp.assignments_active_count}</span>)
                      {' '}• Providers <span className="font-semibold text-ink">{sp.assigned_providers_count}</span>
                      {' '}• Locations <span className="font-semibold text-ink">{sp.assigned_locations_count}</span>
                    </p>
                  </div>

                  <div className="flex items-center gap-2 shrink-0">
                    <button
                      type="button"
                      onClick={() => setSelectedId(sp.id)}
                      className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-panel-2 border border-edge text-ink-soft hover:text-ink font-semibold cursor-pointer"
                    >
                      <Eye className="w-3.5 h-3.5" />
                      <span>Details</span>
                    </button>
                    <button
                      type="button"
                      disabled={!canManage}
                      title={canManage ? 'Review verification' : 'Requires the ecosystem_manage capability'}
                      onClick={() => {
                        setAction({ kind: 'verification', row: sp });
                        setNextVerification(sp.verification_status ?? 'unverified');
                        setReason('');
                        setError(null);
                        setNotice(null);
                      }}
                      className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-brand/15 text-brand-ink border border-brand/25 font-semibold hover:bg-brand/25 transition-colors cursor-pointer disabled:opacity-40 disabled:cursor-not-allowed"
                    >
                      <BadgeCheck className="w-3.5 h-3.5" />
                      <span>Verify</span>
                    </button>
                    <button
                      type="button"
                      disabled={!canManage || !sp.account}
                      title={
                        !canManage
                          ? 'Requires the ecosystem_manage capability'
                          : sp.account
                            ? 'Toggle login account'
                            : 'No linked login account'
                      }
                      onClick={() => {
                        setAction({ kind: 'account', row: sp });
                        setNextActive(!(sp.account?.is_active ?? false));
                        setReason('');
                        setError(null);
                        setNotice(null);
                      }}
                      className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-panel-2 border border-edge text-ink-soft hover:text-ink font-semibold cursor-pointer disabled:opacity-40 disabled:cursor-not-allowed"
                    >
                      <KeyRound className="w-3.5 h-3.5" />
                      <span>Account</span>
                    </button>
                  </div>
                </div>
              ))}
            </div>
          )}

          <PlatformPagination meta={meta} page={page} setPage={setPage} label="specialist" />
        </div>
      </section>

      {selectedId && (
        <PlatformModal
          title={detail?.specialist.name ?? 'Specialist'}
          subtitle={detail ? `@${detail.specialist.handle ?? '—'} • ${detail.specialist.role ?? 'Specialist'}` : 'Loading…'}
          onClose={() => setSelectedId(null)}
          maxWidth="max-w-4xl"
        >
          {detailQuery.isLoading ? (
            <LoadingRow label="Loading specialist detail…" />
          ) : !detail ? (
            <EmptyRow label="Specialist not found." />
          ) : (
            <div className="space-y-4">
              <DetailSection title="Identity">
                <KeyValue
                  label="Verification"
                  value={<EcosystemBadge tone={verificationTone(detail.specialist.verification_status)}>{(detail.specialist.verification_status ?? 'unverified').replace('_', ' ')}</EcosystemBadge>}
                />
                <KeyValue label="Active" value={detail.specialist.active ? 'Yes' : 'No'} />
                <KeyValue label="Email" value={detail.specialist.email ?? '—'} />
                <KeyValue label="Phone" value={detail.specialist.phone ?? '—'} />
                <KeyValue label="Headline" value={detail.specialist.headline ?? '—'} />
                <KeyValue label="Specialties" value={detail.specialist.specialties.join(', ') || '—'} />
                <KeyValue label="Registered" value={new Date(detail.specialist.registered_at).toLocaleDateString()} />
              </DetailSection>

              <DetailSection title="Login Account">
                {detail.account ? (
                  <>
                    <KeyValue label="Email" value={detail.account.email} />
                    <KeyValue
                      label="State"
                      value={
                        <EcosystemBadge tone={detail.account.is_active ? 'ok' : 'bad'}>
                          {detail.account.is_active ? 'active' : 'inactive'}
                        </EcosystemBadge>
                      }
                    />
                    <KeyValue
                      label="Onboarding"
                      value={detail.account.onboarding_completed_at ? new Date(detail.account.onboarding_completed_at).toLocaleString() : 'Incomplete'}
                    />
                  </>
                ) : (
                  <p className="text-ink-mute">No login account linked to this Specialist.</p>
                )}
              </DetailSection>

              <DetailSection title="Provider & Assignments">
                {detail.provider ? (
                  <KeyValue label="Provider" value={`${detail.provider.display_name} (${detail.provider.status})`} />
                ) : (
                  <p className="text-ink-mute">Not linked to a Provider.</p>
                )}
                {detail.assignments.length === 0 ? (
                  <p className="text-ink-mute">No assignments recorded.</p>
                ) : (
                  <div className="space-y-1.5">
                    {detail.assignments.map((a) => (
                      <div key={a.id} className="flex items-center justify-between gap-2">
                        <span className="text-ink">
                          {a.provider_name}
                          {a.location_name && <span className="text-ink-mute"> • {a.location_name}</span>}
                        </span>
                        <span className="flex items-center gap-1.5">
                          {a.is_primary && <EcosystemBadge tone="brand">primary</EcosystemBadge>}
                          <EcosystemBadge tone={a.status === 'active' ? 'ok' : 'mute'}>{a.status}</EcosystemBadge>
                        </span>
                      </div>
                    ))}
                  </div>
                )}
              </DetailSection>

              <DetailSection title={`Subscriptions (${detail.subscriptions.length})`}>
                {detail.subscriptions.length === 0 ? (
                  <p className="text-ink-mute">No specialist subscription recorded.</p>
                ) : (
                  <div className="space-y-1.5">
                    {detail.subscriptions.map((s) => (
                      <div key={s.id} className="flex items-center justify-between gap-2">
                        <span className="text-ink">{s.plan_name ?? '—'}</span>
                        <EcosystemBadge tone={s.status === 'active' ? 'ok' : s.status === 'trialing' ? 'brand' : 'warn'}>
                          {s.status}
                        </EcosystemBadge>
                      </div>
                    ))}
                  </div>
                )}
              </DetailSection>

              <DetailSection title={`Trials (${detail.trials.length})`}>
                {detail.trials.length === 0 ? (
                  <p className="text-ink-mute">No trials recorded.</p>
                ) : (
                  <div className="space-y-1.5">
                    {detail.trials.map((t) => (
                      <div key={t.id} className="flex items-center justify-between gap-2">
                        <span className="text-ink">{t.plan_name ?? '—'}</span>
                        <span className="text-ink-mute">
                          ends {t.trial_ends_at ? new Date(t.trial_ends_at).toLocaleDateString() : '—'}
                        </span>
                      </div>
                    ))}
                  </div>
                )}
              </DetailSection>

              <DetailSection title={`Invoices (${detail.invoices.length})`}>
                {detail.invoices.length === 0 ? (
                  <p className="text-ink-mute">No specialist invoices recorded.</p>
                ) : (
                  <div className="space-y-1.5">
                    {detail.invoices.map((i) => (
                      <div key={i.id} className="flex items-center justify-between gap-2">
                        <span className="font-mono text-ink">{i.invoice_number}</span>
                        <span className="flex items-center gap-1.5">
                          <span className="text-ink-soft">
                            {i.currency} {i.total.toFixed(2)}
                          </span>
                          <EcosystemBadge tone={i.status === 'paid' ? 'ok' : 'warn'}>{i.status}</EcosystemBadge>
                        </span>
                      </div>
                    ))}
                  </div>
                )}
              </DetailSection>

              <DetailSection title={`Verification History (${detail.verifications.length})`}>
                {detail.verifications.length === 0 ? (
                  <p className="text-ink-mute">No verification reviews recorded.</p>
                ) : (
                  <div className="space-y-1.5">
                    {detail.verifications.map((v) => (
                      <div key={v.id} className="flex items-center justify-between gap-2">
                        <span className="text-ink">
                          {v.previous_status ? `${v.previous_status} → ` : ''}
                          {v.status}
                        </span>
                        <span className="text-ink-mute">
                          {v.reviewed_at ? new Date(v.reviewed_at).toLocaleString() : new Date(v.created_at).toLocaleString()}
                        </span>
                      </div>
                    ))}
                  </div>
                )}
              </DetailSection>

              <DetailSection title="Administrative Activity">
                {detail.administrative_activity.length === 0 ? (
                  <p className="text-ink-mute">No administrative actions recorded.</p>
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

      {action && (
        <PlatformModal
          title={action.kind === 'verification' ? 'Verification Review' : 'Login Account Lifecycle'}
          subtitle={`${action.row.name} • currently ${action.kind === 'verification' ? (action.row.verification_status ?? 'unverified').replace('_', ' ') : action.row.account_status}`}
          onClose={() => setAction(null)}
          maxWidth="max-w-lg"
        >
          <div className="space-y-3">
            <p className="text-ink-soft">
              {action.kind === 'verification'
                ? 'Updates the canonical verification state of this Specialist. It does not change assignments, identity or billing.'
                : 'Activates or deactivates the Specialist login account only. The account and its history are never deleted.'}
            </p>

            {action.kind === 'verification' ? (
              <label className="block space-y-1">
                <span className="text-ink-soft">New verification state</span>
                <select
                  value={nextVerification}
                  onChange={(e) => setNextVerification(e.target.value)}
                  className={inputClass}
                >
                  {VERIFICATION_OPTIONS.map((v) => (
                    <option key={v} value={v}>
                      {v.replace('_', ' ')}
                    </option>
                  ))}
                </select>
              </label>
            ) : (
              <label className="block space-y-1">
                <span className="text-ink-soft">Account state</span>
                <select
                  value={nextActive ? 'active' : 'inactive'}
                  onChange={(e) => setNextActive(e.target.value === 'active')}
                  className={inputClass}
                >
                  <option value="active">Active (can sign in)</option>
                  <option value="inactive">Inactive (sign-in blocked)</option>
                </select>
              </label>
            )}

            <label className="block space-y-1">
              <span className="text-ink-soft">Reason (required)</span>
              <textarea
                value={reason}
                onChange={(e) => setReason(e.target.value)}
                rows={3}
                maxLength={1000}
                placeholder="Record why this administrative decision is being made."
                className={inputClass}
              />
            </label>

            {error && <ActionNotice kind="bad">{error}</ActionNotice>}

            <div className="flex items-center justify-end gap-2">
              <button type="button" onClick={() => setAction(null)} className={ghostButtonClass}>
                Cancel
              </button>
              <button
                type="button"
                disabled={
                  (action.kind === 'verification'
                    ? verificationMutation.isPending
                    : accountMutation.isPending) || reason.trim() === ''
                }
                onClick={() => {
                  if (action.kind === 'verification') {
                    verificationMutation.mutate({
                      id: action.row.id,
                      status: nextVerification,
                      reason: reason.trim(),
                    });
                  } else {
                    accountMutation.mutate({
                      id: action.row.id,
                      is_active: nextActive,
                      reason: reason.trim(),
                    });
                  }
                }}
                className={primaryButtonClass}
              >
                {(action.kind === 'verification'
                  ? verificationMutation.isPending
                  : accountMutation.isPending) && <Loader2 className="w-4 h-4 animate-spin" />}
                <span>Apply Change</span>
              </button>
            </div>
          </div>
        </PlatformModal>
      )}
    </div>
  );
}
