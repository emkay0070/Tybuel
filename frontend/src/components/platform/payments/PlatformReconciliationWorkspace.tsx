'use client';

import { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import {
  AlertCircle,
  CheckCircle2,
  FileText,
  Filter,
  GitCompareArrows,
  Loader2,
  Shield,
  X,
} from 'lucide-react';
import { apiClient } from '@/lib/api-client';
import { formatCurrency } from '@/lib/currency';
import type {
  AdminOverviewMetrics,
  AdminPermissions,
  AdminReconciliationItem,
} from '@/components/admin/platform-payments/types';

function resolutionBadge(status: string): { label: string; className: string } {
  if (status === 'resolution_recorded') {
    return { label: 'Resolution Recorded', className: 'bg-emerald-500/10 text-emerald-400 border-emerald-500/25' };
  }
  return { label: 'Requires Resolution', className: 'bg-amber-500/10 text-amber-300 border-amber-500/30' };
}

export default function PlatformReconciliationWorkspace() {
  const queryClient = useQueryClient();

  const [domainFilter, setDomainFilter] = useState('all');
  const [statusFilter, setStatusFilter] = useState('outstanding');
  const [page, setPage] = useState(1);

  const [resolving, setResolving] = useState<AdminReconciliationItem | null>(null);
  const [outcome, setOutcome] = useState<'resolved' | 'dismissed'>('resolved');
  const [notes, setNotes] = useState('');
  const [actionError, setActionError] = useState<string | null>(null);
  const [actionNotice, setActionNotice] = useState<string | null>(null);

  const overviewQuery = useQuery<{ overview: AdminOverviewMetrics; permissions: AdminPermissions }>({
    queryKey: ['admin-platform-overview'],
    queryFn: () => apiClient.getAdminPlatformOverview(),
    retry: false,
  });

  const queueQuery = useQuery<{
    items: AdminReconciliationItem[];
    meta: { current_page: number; per_page: number; total: number; last_page: number };
  }>({
    queryKey: ['admin-reconciliation', domainFilter, statusFilter, page],
    queryFn: () =>
      apiClient.getAdminReconciliationQueue({
        domain: domainFilter,
        status: statusFilter,
        page,
        per_page: 20,
      }),
    retry: false,
  });

  const resolveMutation = useMutation({
    mutationFn: (payload: { domain: string; id: string; resolution_outcome: 'resolved' | 'dismissed'; resolution_notes: string }) =>
      apiClient.resolveAdminReconciliation(payload.domain, payload.id, {
        resolution_outcome: payload.resolution_outcome,
        resolution_notes: payload.resolution_notes,
      }),
    onSuccess: (res: { message?: string }) => {
      setActionError(null);
      setActionNotice(res?.message || 'Reconciliation outcome recorded.');
      setResolving(null);
      setNotes('');
      queryClient.invalidateQueries({ queryKey: ['admin-reconciliation'] });
      queryClient.invalidateQueries({ queryKey: ['admin-platform-overview'] });
    },
    onError: (err: unknown) => {
      const apiErr = err as {
        response?: { data?: { message?: string; errors?: Record<string, string[]> } };
        message?: string;
      };
      const firstValidation = apiErr?.response?.data?.errors
        ? Object.values(apiErr.response.data.errors).flat()[0]
        : null;
      setActionError(
        firstValidation ||
          apiErr?.response?.data?.message ||
          apiErr?.message ||
          'Failed to record reconciliation outcome.'
      );
    },
  });

  const permissions = overviewQuery.data?.permissions;
  const canResolve = !!permissions?.can_verify_reject;
  const items = queueQuery.data?.items ?? [];
  const meta = queueQuery.data?.meta;
  const overview = overviewQuery.data?.overview;
  const isForbidden = queueQuery.isError && overviewQuery.isError;

  return (
    <div className="space-y-6">
      <header className="flex flex-wrap items-start justify-between gap-4">
        <div>
          <div className="inline-flex items-center gap-2 px-3 py-1 rounded-full bg-brand/15 text-brand-ink text-xs font-semibold mb-2">
            <Shield className="w-3.5 h-3.5" />
            <span>TYBUEL Platform Finance Governance</span>
          </div>
          <h1 className="font-display text-2xl sm:text-3xl font-bold text-ink">Reconciliation</h1>
          <p className="text-sm text-ink-soft mt-1 max-w-3xl">
            Received funds that could not be matched to a single entitlement activation are held
            here, separate from subscription activation, until an authorized administrator records a
            resolution. No automatic refunds, credits, wallets or balance transfers are performed.
          </p>
        </div>
        <div className="inline-flex items-center gap-2 px-3 py-1.5 rounded-xl bg-panel border border-edge text-xs text-ink-soft">
          <GitCompareArrows className="w-4 h-4 text-brand-ink" />
          <span>{meta ? `${meta.total} entr(ies)` : 'Loading…'}</span>
        </div>
      </header>

      {isForbidden ? (
        <div className="bg-panel border border-bad/30 rounded-2xl p-6 flex items-start gap-3 text-sm text-bad">
          <AlertCircle className="w-5 h-5 shrink-0 mt-0.5" />
          <div>
            <p className="font-semibold text-ink">Administrator Authorization Required</p>
            <p className="text-xs text-ink-soft mt-1">
              Your account does not hold the required TYBUEL platform finance permissions for this
              view. Access is enforced authoritatively by the backend.
            </p>
          </div>
        </div>
      ) : (
        <>
          {(overview?.resolution_required_count ?? 0) > 0 &&
            (overview?.unresolved_funds_by_currency ?? []).length > 0 && (
              <div className="bg-warn/10 border border-warn/30 rounded-2xl p-4 flex flex-wrap items-center gap-3">
                <GitCompareArrows className="w-5 h-5 text-warn shrink-0" />
                <span className="text-xs font-semibold uppercase tracking-wider text-warn">
                  Unresolved Received Funds (kept separate from activation)
                </span>
                {(overview?.unresolved_funds_by_currency ?? []).map((c) => (
                  <span
                    key={`rec-${c.currency}`}
                    className="px-3 py-1.5 rounded-xl bg-panel border border-warn/25 text-xs"
                  >
                    <span className="font-bold text-warn">
                      {formatCurrency(c.total, c.currency)}
                    </span>{' '}
                    <span className="text-ink-mute">
                      (Org {formatCurrency(c.organization_total, c.currency)} • Spec{' '}
                      {formatCurrency(c.specialist_total, c.currency)})
                    </span>
                  </span>
                ))}
              </div>
            )}

          <section className="space-y-4">
            <div className="bg-panel border border-edge rounded-2xl p-4 flex flex-wrap gap-3 text-xs">
              <select
                value={domainFilter}
                onChange={(e) => {
                  setDomainFilter(e.target.value);
                  setPage(1);
                }}
                className="px-3 py-2 rounded-xl bg-panel-2 border border-edge text-ink"
              >
                <option value="all">All Billing Domains</option>
                <option value="organization">Organizations</option>
                <option value="specialist">Independent Specialists</option>
              </select>

              <select
                value={statusFilter}
                onChange={(e) => {
                  setStatusFilter(e.target.value);
                  setPage(1);
                }}
                className="px-3 py-2 rounded-xl bg-panel-2 border border-edge text-ink"
              >
                <option value="outstanding">Outstanding (Requires Resolution)</option>
                <option value="resolved">Resolved</option>
                <option value="all">All</option>
              </select>
            </div>

            {actionNotice && (
              <div className="bg-ok/10 border border-ok/30 rounded-xl p-3 flex items-center gap-2 text-xs text-ok">
                <CheckCircle2 className="w-4 h-4 shrink-0" />
                <span>{actionNotice}</span>
              </div>
            )}
            {actionError && (
              <div className="bg-bad/10 border border-bad/30 rounded-xl p-3 flex items-center gap-2 text-xs text-bad">
                <AlertCircle className="w-4 h-4 shrink-0" />
                <span>{actionError}</span>
              </div>
            )}

            <div className="bg-panel border border-edge rounded-2xl overflow-hidden">
              {queueQuery.isLoading ? (
                <div className="p-10 flex items-center justify-center gap-2 text-sm text-ink-soft">
                  <Loader2 className="w-5 h-5 animate-spin text-brand-ink" />
                  <span>Loading reconciliation queue…</span>
                </div>
              ) : items.length === 0 ? (
                <div className="p-10 text-center space-y-2">
                  <Filter className="w-8 h-8 text-ink-mute mx-auto opacity-60" />
                  <p className="text-sm text-ink-soft">
                    No reconciliation entries match the current filters.
                  </p>
                </div>
              ) : (
                <div className="divide-y divide-edge-soft">
                  {items.map((item) => {
                    const badge = resolutionBadge(item.resolution_status);
                    const resolved = item.resolution_status === 'resolution_recorded';
                    return (
                      <div
                        key={`${item.billing_domain}-${item.id}`}
                        className="p-4 flex flex-wrap items-start justify-between gap-4 text-xs"
                      >
                        <div className="space-y-1.5 max-w-2xl">
                          <div className="flex items-center gap-2">
                            <span
                              className={`inline-block px-2 py-0.5 rounded-full text-[10px] font-semibold uppercase ${
                                item.billing_domain === 'organization'
                                  ? 'bg-indigo-500/15 text-indigo-300'
                                  : 'bg-brand/15 text-brand-ink'
                              }`}
                            >
                              {item.billing_domain}
                            </span>
                            <span
                              className={`inline-block px-2.5 py-0.5 rounded-full text-[10px] font-semibold border ${badge.className}`}
                            >
                              {badge.label}
                            </span>
                            <span className="font-mono text-ink">{item.invoice_number}</span>
                          </div>

                          <p className="text-ink font-semibold">{item.owner_name}</p>
                          {item.owner_email && <p className="text-ink-mute">{item.owner_email}</p>}

                          <p className="text-warn">{item.reason ?? 'Received funds require review.'}</p>

                          <p className="text-ink-soft">
                            Method: {item.payment_method_name ?? '—'} • Ref:{' '}
                            <span className="font-mono text-ink">
                              {item.external_reference ?? item.transaction_id ?? '—'}
                            </span>
                          </p>
                          <p className="text-ink-soft">
                            Dest: {item.destination_snapshot ?? '—'} • Env:{' '}
                            <span className="uppercase font-semibold">
                              {item.payment_gateway ? 'gateway' : 'manual_deposit'}
                            </span>
                          </p>

                          {resolved && (
                            <p className="text-ok">
                              {item.resolution_outcome ?? 'resolved'} by{' '}
                              {item.resolved_by_name ?? 'administrator'}
                              {item.resolved_at
                                ? ` on ${new Date(item.resolved_at).toLocaleString()}`
                                : ''}
                              {item.resolution_notes ? ` — ${item.resolution_notes}` : ''}
                            </p>
                          )}
                        </div>

                        <div className="text-right space-y-1.5">
                          <p className="text-lg font-bold text-ink">
                            {formatCurrency(item.amount, item.currency)}
                          </p>
                          <p className="text-ink-mute">
                            Expected {formatCurrency(item.expected_amount, item.currency)}
                            {item.verified_amount !== null
                              ? ` • Verified ${formatCurrency(item.verified_amount, item.currency)}`
                              : ''}
                          </p>
                          <p className="text-ink-mute">
                            {item.submitted_at ? new Date(item.submitted_at).toLocaleString() : '—'}
                          </p>
                          {!resolved && (
                            <button
                              type="button"
                              disabled={!canResolve}
                              onClick={() => {
                                setResolving(item);
                                setOutcome('resolved');
                                setNotes('');
                                setActionError(null);
                                setActionNotice(null);
                              }}
                              className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-brand/15 text-brand-ink border border-brand/25 font-semibold hover:bg-brand/25 transition-colors cursor-pointer disabled:opacity-40 disabled:cursor-not-allowed"
                            >
                              <FileText className="w-3.5 h-3.5" />
                              <span>Record Resolution</span>
                            </button>
                          )}
                        </div>
                      </div>
                    );
                  })}
                </div>
              )}

              {meta && meta.last_page > 1 && (
                <div className="px-4 py-3 border-t border-edge flex items-center justify-between text-xs text-ink-soft">
                  <span>
                    Page {meta.current_page} of {meta.last_page} ({meta.total} total)
                  </span>
                  <div className="flex items-center gap-2">
                    <button
                      type="button"
                      disabled={meta.current_page <= 1}
                      onClick={() => setPage((p) => Math.max(1, p - 1))}
                      className="px-3 py-1 rounded-lg border border-edge disabled:opacity-40 cursor-pointer"
                    >
                      Previous
                    </button>
                    <button
                      type="button"
                      disabled={meta.current_page >= meta.last_page}
                      onClick={() => setPage((p) => p + 1)}
                      className="px-3 py-1 rounded-lg border border-edge disabled:opacity-40 cursor-pointer"
                    >
                      Next
                    </button>
                  </div>
                </div>
              )}
            </div>
          </section>
        </>
      )}

      {resolving && (
        <div
          className="fixed inset-0 z-50 bg-black/60 flex items-start justify-center overflow-y-auto p-4"
          role="dialog"
          aria-modal="true"
        >
          <div className="bg-panel border border-edge rounded-2xl w-full max-w-lg my-8">
            <div className="flex items-start justify-between gap-4 p-4 border-b border-edge">
              <div>
                <h2 className="text-lg font-bold text-ink">Record Reconciliation Outcome</h2>
                <p className="text-xs text-ink-soft">
                  {resolving.invoice_number} • {formatCurrency(resolving.amount, resolving.currency)}
                </p>
              </div>
              <button
                type="button"
                onClick={() => setResolving(null)}
                className="p-1.5 rounded-lg border border-edge text-ink-soft hover:text-ink cursor-pointer"
                aria-label="Close"
              >
                <X className="w-4 h-4" />
              </button>
            </div>

            <div className="p-4 space-y-3 text-xs">
              <div className="bg-panel-2 border border-edge rounded-xl p-3">
                <p className="text-ink-mute uppercase tracking-wider text-[10px] mb-1">
                  Received funds reason
                </p>
                <p className="text-warn">{resolving.reason ?? 'Received funds require review.'}</p>
              </div>

              <label className="block space-y-1">
                <span className="text-ink-soft">Outcome</span>
                <select
                  value={outcome}
                  onChange={(e) => setOutcome(e.target.value as 'resolved' | 'dismissed')}
                  className="w-full px-3 py-2 rounded-xl bg-panel-2 border border-edge text-ink"
                >
                  <option value="resolved">Resolved</option>
                  <option value="dismissed">Dismissed</option>
                </select>
              </label>

              <label className="block space-y-1">
                <span className="text-ink-soft">Resolution notes (required)</span>
                <textarea
                  value={notes}
                  onChange={(e) => setNotes(e.target.value)}
                  rows={4}
                  maxLength={2000}
                  placeholder="Describe the financial resolution decision. No money movement is performed by this action."
                  className="w-full px-3 py-2 rounded-xl bg-panel-2 border border-edge text-ink"
                />
              </label>

              <p className="text-ink-mute">
                This records an immutable audit decision only. It does not refund, credit, transfer
                balances, or activate entitlements automatically.
              </p>

              {actionError && (
                <div className="bg-bad/10 border border-bad/30 rounded-xl p-3 flex items-center gap-2 text-bad">
                  <AlertCircle className="w-4 h-4 shrink-0" />
                  <span>{actionError}</span>
                </div>
              )}

              <div className="flex items-center justify-end gap-2 pt-1">
                <button
                  type="button"
                  onClick={() => setResolving(null)}
                  className="px-3 py-2 rounded-xl border border-edge text-ink-soft hover:text-ink cursor-pointer"
                >
                  Cancel
                </button>
                <button
                  type="button"
                  disabled={resolveMutation.isPending || notes.trim() === ''}
                  onClick={() =>
                    resolveMutation.mutate({
                      domain: resolving.billing_domain,
                      id: resolving.id,
                      resolution_outcome: outcome,
                      resolution_notes: notes.trim(),
                    })
                  }
                  className="inline-flex items-center gap-2 px-3 py-2 rounded-xl bg-brand text-on-brand font-semibold disabled:opacity-40 cursor-pointer"
                >
                  {resolveMutation.isPending && <Loader2 className="w-4 h-4 animate-spin" />}
                  <span>Record Outcome</span>
                </button>
              </div>
            </div>
          </div>
        </div>
      )}
    </div>
  );
}
