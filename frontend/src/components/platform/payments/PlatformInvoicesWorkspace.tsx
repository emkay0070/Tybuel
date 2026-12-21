'use client';

import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import {
  AlertCircle,
  CheckCircle2,
  Eye,
  Filter,
  Loader2,
  ReceiptText,
  Search,
  Shield,
  X,
} from 'lucide-react';
import { apiClient } from '@/lib/api-client';
import { formatCurrency } from '@/lib/currency';
import {
  formatBillingPurpose,
  getInvoiceStatusMeta,
} from '@/lib/manual-deposit';
import type {
  AdminInvoiceDetail,
  AdminInvoiceListItem,
} from '@/components/admin/platform-payments/types';

const INVOICE_STATUSES = [
  { value: 'all', label: 'All Statuses' },
  { value: 'pending', label: 'Awaiting Payment' },
  { value: 'awaiting_payment', label: 'Awaiting Payment (Specialist)' },
  { value: 'pending_verification', label: 'Pending Verification' },
  { value: 'paid', label: 'Paid / Settled' },
  { value: 'rejected', label: 'Rejected' },
  { value: 'failed', label: 'Failed' },
  { value: 'cancelled', label: 'Cancelled' },
  { value: 'expired', label: 'Expired' },
];

function activationBadge(status: string): { label: string; className: string } {
  switch (status) {
    case 'activated':
      return { label: 'Activated', className: 'bg-emerald-500/10 text-emerald-400 border-emerald-500/25' };
    case 'activation_blocked':
      return { label: 'Activation Blocked', className: 'bg-amber-500/10 text-amber-300 border-amber-500/30' };
    default:
      return { label: 'Not Activated', className: 'bg-panel-2 text-ink-soft border-edge' };
  }
}

export default function PlatformInvoicesWorkspace() {
  const [domainFilter, setDomainFilter] = useState('all');
  const [statusFilter, setStatusFilter] = useState('all');
  const [currencyFilter, setCurrencyFilter] = useState('');
  const [search, setSearch] = useState('');
  const [dateFrom, setDateFrom] = useState('');
  const [dateTo, setDateTo] = useState('');
  const [page, setPage] = useState(1);

  const [selected, setSelected] = useState<{ domain: string; id: string } | null>(null);

  const listQuery = useQuery<{
    items: AdminInvoiceListItem[];
    meta: { current_page: number; per_page: number; total: number; last_page: number };
  }>({
    queryKey: ['admin-invoices', domainFilter, statusFilter, currencyFilter, search, dateFrom, dateTo, page],
    queryFn: () =>
      apiClient.getAdminInvoices({
        domain: domainFilter,
        status: statusFilter,
        currency: currencyFilter || undefined,
        search: search.trim() || undefined,
        date_from: dateFrom || undefined,
        date_to: dateTo || undefined,
        page,
        per_page: 20,
      }),
    retry: false,
  });

  const detailQuery = useQuery<AdminInvoiceDetail>({
    queryKey: ['admin-invoice-detail', selected?.domain, selected?.id],
    queryFn: () => apiClient.getAdminInvoiceDetail(selected!.domain, selected!.id),
    enabled: !!selected,
    retry: false,
  });

  const items = listQuery.data?.items ?? [];
  const meta = listQuery.data?.meta;

  return (
    <div className="space-y-6">
      <header className="flex flex-wrap items-start justify-between gap-4">
        <div>
          <div className="inline-flex items-center gap-2 px-3 py-1 rounded-full bg-brand/15 text-brand-ink text-xs font-semibold mb-2">
            <Shield className="w-3.5 h-3.5" />
            <span>TYBUEL Platform Finance Governance</span>
          </div>
          <h1 className="font-display text-2xl sm:text-3xl font-bold text-ink">Invoices</h1>
          <p className="text-sm text-ink-soft mt-1 max-w-3xl">
            Unified invoice management across both billing domains. Organization and Independent
            Specialist invoices retain their separate ownership models and row-level security.
          </p>
        </div>
        <div className="inline-flex items-center gap-2 px-3 py-1.5 rounded-xl bg-panel border border-edge text-xs text-ink-soft">
          <ReceiptText className="w-4 h-4 text-brand-ink" />
          <span>{meta ? `${meta.total} invoice(s)` : 'Loading…'}</span>
        </div>
      </header>

      <section className="space-y-4">
        <div className="bg-panel border border-edge rounded-2xl p-4 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3 text-xs">
          <div className="lg:col-span-2 relative">
            <Search className="w-3.5 h-3.5 text-ink-mute absolute left-3 top-1/2 -translate-y-1/2" />
            <input
              type="text"
              value={search}
              onChange={(e) => {
                setSearch(e.target.value);
                setPage(1);
              }}
              placeholder="Search invoice #, owner name or email…"
              className="w-full pl-8 pr-3 py-2 rounded-xl bg-panel-2 border border-edge text-ink"
            />
          </div>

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
            {INVOICE_STATUSES.map((s) => (
              <option key={s.value} value={s.value}>
                {s.label}
              </option>
            ))}
          </select>

          <select
            value={currencyFilter}
            onChange={(e) => {
              setCurrencyFilter(e.target.value);
              setPage(1);
            }}
            className="px-3 py-2 rounded-xl bg-panel-2 border border-edge text-ink"
          >
            <option value="">All Currencies</option>
            <option value="UGX">UGX</option>
          </select>

          <div className="grid grid-cols-2 gap-2 lg:col-span-2">
            <input
              type="date"
              value={dateFrom}
              onChange={(e) => {
                setDateFrom(e.target.value);
                setPage(1);
              }}
              className="px-2 py-2 rounded-xl bg-panel-2 border border-edge text-ink"
              title="From date"
            />
            <input
              type="date"
              value={dateTo}
              onChange={(e) => {
                setDateTo(e.target.value);
                setPage(1);
              }}
              className="px-2 py-2 rounded-xl bg-panel-2 border border-edge text-ink"
              title="To date"
            />
          </div>
        </div>

        <div className="bg-panel border border-edge rounded-2xl overflow-hidden">
          {listQuery.isLoading ? (
            <div className="p-10 flex items-center justify-center gap-2 text-sm text-ink-soft">
              <Loader2 className="w-5 h-5 animate-spin text-brand-ink" />
              <span>Loading invoices…</span>
            </div>
          ) : listQuery.isError ? (
            <div className="p-8 flex items-start justify-center gap-2 text-sm text-bad">
              <AlertCircle className="w-5 h-5 shrink-0" />
              <span>Failed to load invoices. Check platform permissions and retry.</span>
            </div>
          ) : items.length === 0 ? (
            <div className="p-10 text-center space-y-2">
              <Filter className="w-8 h-8 text-ink-mute mx-auto opacity-60" />
              <p className="text-sm text-ink-soft">No invoices match the current filters.</p>
            </div>
          ) : (
            <div className="overflow-x-auto">
              <table className="w-full text-left border-collapse text-xs">
                <thead>
                  <tr className="border-b border-edge bg-panel-2/40 text-ink-mute uppercase tracking-wider text-[10px]">
                    <th className="py-3 px-4">Domain / Owner</th>
                    <th className="py-3 px-4">Invoice</th>
                    <th className="py-3 px-4">Purpose / Package</th>
                    <th className="py-3 px-4">Amount</th>
                    <th className="py-3 px-4">Attempts</th>
                    <th className="py-3 px-4">Settlement</th>
                    <th className="py-3 px-4">Activation</th>
                    <th className="py-3 px-4 text-right">Action</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-edge-soft">
                  {items.map((inv) => {
                    const statusMeta = getInvoiceStatusMeta(inv.settlement_status, inv.resolution_status, null);
                    const activation = activationBadge(inv.activation_status);
                    return (
                      <tr key={`${inv.billing_domain}-${inv.id}`} className="hover:bg-panel-2/25">
                        <td className="py-3.5 px-4">
                          <span
                            className={`inline-block px-2 py-0.5 rounded-full text-[10px] font-semibold uppercase mb-1 ${
                              inv.billing_domain === 'organization'
                                ? 'bg-indigo-500/15 text-indigo-300'
                                : 'bg-brand/15 text-brand-ink'
                            }`}
                          >
                            {inv.billing_domain}
                          </span>
                          <p className="font-semibold text-ink">{inv.owner_name}</p>
                          {inv.owner_email && <p className="text-ink-mute">{inv.owner_email}</p>}
                        </td>
                        <td className="py-3.5 px-4">
                          <p className="font-mono font-semibold text-ink">{inv.invoice_number}</p>
                          <p className="text-ink-mute">
                            {inv.created_at ? new Date(inv.created_at).toLocaleDateString() : '—'}
                          </p>
                        </td>
                        <td className="py-3.5 px-4">
                          <p className="text-ink font-medium">
                            {formatBillingPurpose(inv.billing_purpose)}
                          </p>
                          <p className="text-ink-soft">
                            {inv.requested_package_name ?? 'Subscription'}
                            {inv.billing_cycle ? ` (${inv.billing_cycle})` : ''}
                          </p>
                        </td>
                        <td className="py-3.5 px-4 font-bold text-ink">
                          {formatCurrency(inv.total, inv.currency)}
                        </td>
                        <td className="py-3.5 px-4 text-ink-soft">
                          {inv.payment_attempts} attempt(s)
                          <p className="text-ink-mute">{inv.verified_payments} verified</p>
                        </td>
                        <td className="py-3.5 px-4">
                          <span
                            className={`inline-block px-2.5 py-0.5 rounded-full text-[11px] font-semibold border ${statusMeta.className}`}
                          >
                            {statusMeta.label}
                          </span>
                        </td>
                        <td className="py-3.5 px-4">
                          <span
                            className={`inline-block px-2.5 py-0.5 rounded-full text-[11px] font-semibold border ${activation.className}`}
                          >
                            {activation.label}
                          </span>
                        </td>
                        <td className="py-3.5 px-4 text-right">
                          <button
                            type="button"
                            onClick={() => setSelected({ domain: inv.billing_domain, id: inv.id })}
                            className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-brand/15 text-brand-ink border border-brand/25 font-semibold hover:bg-brand/25 transition-colors cursor-pointer"
                          >
                            <Eye className="w-3.5 h-3.5" />
                            <span>Inspect</span>
                          </button>
                        </td>
                      </tr>
                    );
                  })}
                </tbody>
              </table>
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

      {selected && (
        <div
          className="fixed inset-0 z-50 bg-black/60 flex items-start justify-center overflow-y-auto p-4"
          role="dialog"
          aria-modal="true"
        >
          <div className="bg-panel border border-edge rounded-2xl w-full max-w-3xl my-8">
            <div className="flex items-start justify-between gap-4 p-4 border-b border-edge">
              <div>
                <h2 className="text-lg font-bold text-ink">Invoice Detail</h2>
                <p className="text-xs text-ink-soft">
                  {detailQuery.data?.invoice.invoice_number ?? selected.id}
                </p>
              </div>
              <button
                type="button"
                onClick={() => setSelected(null)}
                className="p-1.5 rounded-lg border border-edge text-ink-soft hover:text-ink cursor-pointer"
                aria-label="Close"
              >
                <X className="w-4 h-4" />
              </button>
            </div>

            <div className="p-4 space-y-4 text-xs">
              {detailQuery.isLoading ? (
                <div className="p-8 flex items-center justify-center gap-2 text-ink-soft">
                  <Loader2 className="w-5 h-5 animate-spin text-brand-ink" />
                  <span>Loading invoice detail…</span>
                </div>
              ) : detailQuery.isError ? (
                <div className="p-6 flex items-center gap-2 text-bad">
                  <AlertCircle className="w-5 h-5 shrink-0" />
                  <span>
                    This invoice could not be resolved for the requested billing domain (404).
                  </span>
                </div>
              ) : detailQuery.data ? (
                <>
                  <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div className="bg-panel-2 border border-edge rounded-xl p-3 space-y-1">
                      <p className="text-ink-mute uppercase tracking-wider text-[10px]">Owner</p>
                      <p className="font-semibold text-ink">{detailQuery.data.owner.name}</p>
                      <p className="text-ink-soft">{detailQuery.data.owner.email ?? '—'}</p>
                      <span className="inline-block mt-1 px-2 py-0.5 rounded-full bg-brand/15 text-brand-ink text-[10px] font-semibold uppercase">
                        {detailQuery.data.billing_domain}
                      </span>
                    </div>
                    <div className="bg-panel-2 border border-edge rounded-xl p-3 space-y-1">
                      <p className="text-ink-mute uppercase tracking-wider text-[10px]">Billing</p>
                      <p className="text-ink">
                        {formatBillingPurpose(detailQuery.data.invoice.billing_purpose)}
                      </p>
                      <p className="text-ink-soft">
                        Package: {detailQuery.data.invoice.requested_package_name ?? 'Subscription'}
                      </p>
                      <p className="text-ink-soft">
                        Cycle: {detailQuery.data.invoice.billing_cycle ?? '—'}
                      </p>
                      <p className="text-ink-soft">
                        Period:{' '}
                        {detailQuery.data.invoice.period_starts_at
                          ? `${new Date(detailQuery.data.invoice.period_starts_at).toLocaleDateString()} → ${
                              detailQuery.data.invoice.period_ends_at
                                ? new Date(detailQuery.data.invoice.period_ends_at).toLocaleDateString()
                                : '—'
                            }`
                          : '—'}
                      </p>
                    </div>
                    <div className="bg-panel-2 border border-edge rounded-xl p-3 space-y-1">
                      <p className="text-ink-mute uppercase tracking-wider text-[10px]">Amount</p>
                      <p className="text-xl font-bold text-ink">
                        {formatCurrency(detailQuery.data.invoice.total, detailQuery.data.invoice.currency)}
                      </p>
                      <p className="text-ink-soft">
                        Subtotal:{' '}
                        {formatCurrency(detailQuery.data.invoice.subtotal, detailQuery.data.invoice.currency)}
                      </p>
                      <p className="text-ink-soft">
                        Settled:{' '}
                        {detailQuery.data.invoice.paid_at
                          ? new Date(detailQuery.data.invoice.paid_at).toLocaleString()
                          : 'Not settled'}
                      </p>
                    </div>
                    <div className="bg-panel-2 border border-edge rounded-xl p-3 space-y-1">
                      <p className="text-ink-mute uppercase tracking-wider text-[10px]">Status</p>
                      <p className="text-ink">
                        Settlement:{' '}
                        <span className="font-semibold">{detailQuery.data.settlement_status}</span>
                      </p>
                      <p className="text-ink">
                        Activation:{' '}
                        <span className="font-semibold">
                          {activationBadge(detailQuery.data.activation_status).label}
                        </span>
                      </p>
                      <p className="text-ink">
                        Resolution:{' '}
                        <span className="font-semibold">
                          {detailQuery.data.resolution_status ?? 'none'}
                        </span>
                      </p>
                      {detailQuery.data.resolution_reason && (
                        <p className="text-warn">{detailQuery.data.resolution_reason}</p>
                      )}
                    </div>
                  </div>

                  <div>
                    <h3 className="font-semibold text-ink mb-2">Payment Attempts</h3>
                    {detailQuery.data.attempts.length === 0 ? (
                      <p className="text-ink-soft">No payment attempts recorded.</p>
                    ) : (
                      <div className="divide-y divide-edge-soft border border-edge rounded-xl overflow-hidden">
                        {detailQuery.data.attempts.map((a) => (
                          <div key={a.id} className="p-3 flex flex-wrap items-start justify-between gap-2">
                            <div className="space-y-0.5">
                              <p className="font-mono text-ink">
                                {a.external_reference ?? a.id.slice(0, 8)}
                                {a.payment_channel_kind === 'gateway' && (
                                  <span className="ml-2 inline-block px-1.5 py-0.5 rounded text-[9px] font-bold uppercase bg-sky-500/15 text-sky-300 border border-sky-500/30">
                                    Gateway
                                  </span>
                                )}
                              </p>
                              <p className="text-ink-soft">
                                {a.payment_method_name ?? '—'} •{' '}
                                {formatCurrency(a.expected_amount, a.currency)}
                                {a.verified_amount !== null
                                  ? ` (verified ${formatCurrency(a.verified_amount, a.currency)})`
                                  : ''}
                              </p>
                              {a.rejection_reason && <p className="text-bad">{a.rejection_reason}</p>}
                              {a.resolution_reason && <p className="text-warn">{a.resolution_reason}</p>}
                            </div>
                            <div className="text-right">
                              <span className="inline-block px-2 py-0.5 rounded-full bg-panel-2 border border-edge text-[10px] uppercase text-ink-soft">
                                {a.status}
                              </span>
                              <p className="text-ink-mute mt-1">
                                {a.submitted_at ? new Date(a.submitted_at).toLocaleString() : '—'}
                              </p>
                            </div>
                          </div>
                        ))}
                      </div>
                    )}
                  </div>

                  <div>
                    <h3 className="font-semibold text-ink mb-2">Audit History</h3>
                    {detailQuery.data.audit_logs.length === 0 ? (
                      <p className="text-ink-soft">No audit events recorded for this invoice.</p>
                    ) : (
                      <div className="divide-y divide-edge-soft border border-edge rounded-xl overflow-hidden">
                        {detailQuery.data.audit_logs.map((log) => (
                          <div key={log.id} className="p-3 flex items-start justify-between gap-2">
                            <div className="space-y-0.5">
                              <p className="font-mono font-bold text-brand-ink">{log.action}</p>
                              <p className="text-ink-soft">Actor: {log.actor_name ?? 'System'}</p>
                              {log.metadata && (
                                <p className="font-mono text-[10px] text-ink-mute break-all">
                                  {JSON.stringify(log.metadata)}
                                </p>
                              )}
                            </div>
                            <span className="text-ink-mute shrink-0">
                              {log.created_at ? new Date(log.created_at).toLocaleString() : ''}
                            </span>
                          </div>
                        ))}
                      </div>
                    )}
                  </div>

                  <div className="flex items-center gap-2 text-ink-mute">
                    <CheckCircle2 className="w-4 h-4 text-ok" />
                    <span>
                      Invoice ownership, settlement and activation are enforced by the backend for
                      the resolved billing domain.
                    </span>
                  </div>
                </>
              ) : null}
            </div>
          </div>
        </div>
      )}
    </div>
  );
}

