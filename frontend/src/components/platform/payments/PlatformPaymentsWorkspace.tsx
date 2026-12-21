'use client';

import { useState } from 'react';
import { useSearchParams } from 'next/navigation';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import {
  AlertCircle,
  AlertTriangle,
  CheckCircle2,
  Clock,
  Eye,
  FileCheck2,
  Filter,
  FlaskConical,
  Loader2,
  Search,
  Settings2,
  Shield,
  Wallet,
  XCircle,
} from 'lucide-react';
import { apiClient } from '@/lib/api-client';
import { formatCurrency } from '@/lib/currency';
import { getInvoiceStatusMeta } from '@/lib/manual-deposit';
import { PaymentMethodsManager } from '@/components/admin/platform-payments/PaymentMethodsManager';
import { PaymentReviewModal } from '@/components/admin/platform-payments/PaymentReviewModal';
import type {
  AdminAuditLogItem,
  AdminOverviewMetrics,
  AdminPaymentDetailPayload,
  AdminPaymentMethod,
  AdminPermissions,
  AdminReviewQueueItem,
} from '@/components/admin/platform-payments/types';

type AdminTab = 'queue' | 'history' | 'methods';
type WorkspaceMode = 'full' | 'collection-accounts' | 'audit-logs';

const VALID_TABS = new Set<AdminTab>(['queue', 'history', 'methods']);
const VALID_STATUSES = new Set([
  'pending_verification',
  'pending_gateway',
  'gateway_verified',
  'gateway_failed',
  'verified',
  'rejected',
  'requires_resolution',
  'all',
]);

interface PlatformPaymentsWorkspaceProps {
  mode?: WorkspaceMode;
}

export default function PlatformPaymentsWorkspace({
  mode = 'full',
}: PlatformPaymentsWorkspaceProps) {
  const queryClient = useQueryClient();
  const searchParams = useSearchParams();

  const searchKey = searchParams.toString();
  const initialTabFromUrl = searchParams.get('tab') as AdminTab | null;
  const initialStatusFromUrl = searchParams.get('status');

  const [tabState, setTabState] = useState<{ key: string; value: AdminTab } | null>(null);
  const [statusState, setStatusState] = useState<{ key: string; value: string } | null>(null);

  const activeTab: AdminTab =
    mode === 'collection-accounts'
      ? 'methods'
      : mode === 'audit-logs'
        ? 'history'
        : tabState?.key === searchKey
          ? tabState.value
          : initialTabFromUrl && VALID_TABS.has(initialTabFromUrl)
            ? initialTabFromUrl
            : 'queue';

  const statusFilter =
    statusState?.key === searchKey
      ? statusState.value
      : initialStatusFromUrl && VALID_STATUSES.has(initialStatusFromUrl)
        ? initialStatusFromUrl
        : 'pending_verification';

  const setActiveTab = (nextTab: AdminTab) => {
    setTabState({ key: searchKey, value: nextTab });
  };

  const setStatusFilter = (nextStatus: string) => {
    setStatusState({ key: searchKey, value: nextStatus });
  };

  const [domainFilter, setDomainFilter] = useState('all');
  const [methodFilter, setMethodFilter] = useState('');
  const [currencyFilter, setCurrencyFilter] = useState('');
  const [environmentFilter, setEnvironmentFilter] = useState('all');
  const [dateFrom, setDateFrom] = useState('');
  const [dateTo, setDateTo] = useState('');
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);

  const [auditDomain, setAuditDomain] = useState('all');
  const [auditPage, setAuditPage] = useState(1);

  const [selectedItem, setSelectedItem] = useState<{
    domain: 'organization' | 'specialist';
    id: string;
  } | null>(null);
  const [actionError, setActionError] = useState<string | null>(null);
  const [actionNotice, setActionNotice] = useState<string | null>(null);
  const [methodError, setMethodError] = useState<string | null>(null);

  const overviewQuery = useQuery<{
    overview: AdminOverviewMetrics;
    permissions: AdminPermissions;
  }>({
    queryKey: ['admin-platform-overview'],
    queryFn: () => apiClient.getAdminPlatformOverview(),
    retry: false,
  });

  const methodsQuery = useQuery<{
    payment_methods: AdminPaymentMethod[];
    permissions?: AdminPermissions;
  }>({
    queryKey: ['platform-payment-methods'],
    queryFn: () => apiClient.getPlatformPaymentMethods(),
    enabled: mode !== 'audit-logs',
    retry: false,
  });

  const queueQuery = useQuery<{
    items: AdminReviewQueueItem[];
    meta: { current_page: number; per_page: number; total: number; last_page: number };
  }>({
    queryKey: [
      'admin-payment-queue',
      statusFilter,
      domainFilter,
      methodFilter,
      currencyFilter,
      environmentFilter,
      dateFrom,
      dateTo,
      search,
      page,
    ],
    queryFn: () =>
      apiClient.getAdminPaymentQueue({
        status: statusFilter,
        domain: domainFilter,
        payment_method_id: methodFilter || undefined,
        currency: currencyFilter || undefined,
        environment: environmentFilter !== 'all' ? environmentFilter : undefined,
        date_from: dateFrom || undefined,
        date_to: dateTo || undefined,
        search: search.trim() || undefined,
        page,
        per_page: 15,
      }),
    enabled: mode === 'full' && activeTab === 'queue',
    retry: false,
  });

  const auditQuery = useQuery<{
    items: AdminAuditLogItem[];
    meta: { current_page: number; per_page: number; total: number; last_page: number };
  }>({
    queryKey: ['admin-payment-audit', auditDomain, auditPage],
    queryFn: () =>
      apiClient.getAdminPaymentAuditLogs({
        domain: auditDomain,
        page: auditPage,
        per_page: 20,
      }),
    enabled: mode === 'audit-logs' || activeTab === 'history',
    retry: false,
  });

  const detailQuery = useQuery<AdminPaymentDetailPayload>({
    queryKey: ['admin-payment-detail', selectedItem?.domain, selectedItem?.id],
    queryFn: () => apiClient.getAdminPaymentDetail(selectedItem!.domain, selectedItem!.id),
    enabled: !!selectedItem,
    retry: false,
  });

  const invalidateAdminData = () => {
    queryClient.invalidateQueries({ queryKey: ['admin-platform-overview'] });
    queryClient.invalidateQueries({ queryKey: ['admin-payment-queue'] });
    queryClient.invalidateQueries({ queryKey: ['admin-payment-audit'] });
    if (selectedItem) {
      queryClient.invalidateQueries({
        queryKey: ['admin-payment-detail', selectedItem.domain, selectedItem.id],
      });
    }
  };

  const approveMutation = useMutation({
    mutationFn: (payload: {
      verified_amount: number;
      confirmed_funds_received: boolean;
      verification_notes?: string;
    }) => apiClient.approveAdminPayment(selectedItem!.domain, selectedItem!.id, payload),
    onSuccess: (res: { message?: string }) => {
      setActionError(null);
      setActionNotice(res?.message || 'Payment verified and subscription activated.');
      invalidateAdminData();
    },
    onError: (err: unknown) => {
      setActionNotice(null);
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
          'Failed to approve payment.'
      );
    },
  });

  const rejectMutation = useMutation({
    mutationFn: (payload: { rejection_reason: string; verification_notes?: string }) =>
      apiClient.rejectAdminPayment(selectedItem!.domain, selectedItem!.id, payload),
    onSuccess: (res: { message?: string }) => {
      setActionError(null);
      setActionNotice(res?.message || 'Payment submission rejected.');
      invalidateAdminData();
    },
    onError: (err: unknown) => {
      setActionNotice(null);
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
          'Failed to reject payment.'
      );
    },
  });

  const createMethodMutation = useMutation({
    mutationFn: (payload: Record<string, unknown>) => apiClient.createPlatformPaymentMethod(payload),
    onSuccess: () => {
      setMethodError(null);
      queryClient.invalidateQueries({ queryKey: ['platform-payment-methods'] });
      queryClient.invalidateQueries({ queryKey: ['admin-payment-audit'] });
    },
    onError: (err: unknown) => {
      const apiErr = err as { response?: { data?: { message?: string } }; message?: string };
      setMethodError(
        apiErr?.response?.data?.message || apiErr?.message || 'Could not create payment method.'
      );
    },
  });

  const updateMethodMutation = useMutation({
    mutationFn: ({ id, data }: { id: string; data: Record<string, unknown> }) =>
      apiClient.updatePlatformPaymentMethod(id, data),
    onSuccess: () => {
      setMethodError(null);
      queryClient.invalidateQueries({ queryKey: ['platform-payment-methods'] });
      queryClient.invalidateQueries({ queryKey: ['admin-payment-audit'] });
    },
    onError: (err: unknown) => {
      const apiErr = err as { response?: { data?: { message?: string } }; message?: string };
      setMethodError(
        apiErr?.response?.data?.message || apiErr?.message || 'Could not update payment method.'
      );
    },
  });

  const overview = overviewQuery.data?.overview;
  const permissions: AdminPermissions =
    overviewQuery.data?.permissions ??
    methodsQuery.data?.permissions ?? {
      can_view_invoices: false,
      can_verify_reject: false,
      can_manage_payment_methods: false,
      can_view_method_details: false,
    };
  const methods = methodsQuery.data?.payment_methods ?? [];
  const queueItems = queueQuery.data?.items ?? [];
  const queueMeta = queueQuery.data?.meta;

  const isForbidden =
    mode === 'collection-accounts'
      ? methodsQuery.isError && overviewQuery.isError
      : mode === 'audit-logs'
        ? auditQuery.isError && overviewQuery.isError
        : overviewQuery.isError && methodsQuery.isError;

  const headerMeta =
    mode === 'collection-accounts'
      ? {
          badge: 'TYBUEL Commercial Treasury',
          title: 'Collection Accounts',
          description:
            'Manage authorized TYBUEL manual deposit channels (MTN MoMo, Airtel Money, and bank accounts) used across Organization and Specialist checkouts.',
        }
      : mode === 'audit-logs'
        ? {
            badge: 'TYBUEL Governance Trail',
            title: 'Payment & Collection Audit Logs',
            description:
              'Immutable administrative history of manual deposit reviews, subscription activations, rejections, and collection channel updates.',
          }
        : {
            badge: 'TYBUEL Platform Finance Governance',
            title: 'Payments & Revenue',
            description:
              'Review manual subscription deposits and Flutterwave settlements across Organization and Specialist billing, verify funds, and inspect collection accounts.',
          };

  const sandboxRevenue = overview?.sandbox_verified_revenue_by_currency ?? [];
  const hasSandboxGateway = !!overview?.is_sandbox_gateway || sandboxRevenue.length > 0;

  return (
    <div className="space-y-6">
      {/* Header */}
      <header className="flex flex-wrap items-start justify-between gap-4">
        <div>
          <div className="inline-flex items-center gap-2 px-3 py-1 rounded-full bg-brand/15 text-brand-ink text-xs font-semibold mb-2">
            <Shield className="w-3.5 h-3.5" />
            <span>{headerMeta.badge}</span>
          </div>
          <h1 className="font-display text-2xl sm:text-3xl font-bold text-ink">
            {headerMeta.title}
          </h1>
          <p className="text-sm text-ink-soft mt-1 max-w-3xl">{headerMeta.description}</p>
        </div>

        {hasSandboxGateway && (
          <div className="inline-flex items-center gap-2 px-3 py-1.5 rounded-xl bg-warn/15 border border-warn/30 text-warn text-xs font-semibold">
            <FlaskConical className="w-4 h-4 shrink-0" />
            <span>Sandbox Gateway Active</span>
          </div>
        )}
      </header>

      {isForbidden ? (
        <div className="bg-panel border border-bad/30 rounded-2xl p-6 flex items-start gap-3 text-sm text-bad">
          <AlertCircle className="w-5 h-5 shrink-0 mt-0.5" />
          <div>
            <p className="font-semibold text-ink">Administrator Authorization Required</p>
            <p className="text-xs text-ink-soft mt-1">
              Your account does not hold the required TYBUEL platform finance permissions for this view. Access is enforced authoritatively by the backend.
            </p>
          </div>
        </div>
      ) : (
        <>
          {/* Overview Metrics (shown on full Payments & Revenue view) */}
          {mode === 'full' && overview && (
            <section className="space-y-4">
              <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                <div className="bg-panel border border-edge rounded-2xl p-4 space-y-2">
                  <div className="flex items-center justify-between text-xs text-ink-soft">
                    <span>Pending Verification</span>
                    <Clock className="w-4 h-4 text-warn" />
                  </div>
                  <p className="text-2xl font-bold text-ink">{overview.pending_count}</p>
                  <p className="text-xs text-ink-mute">
                    Org: {overview.organization_pending_count} • Specialist:{' '}
                    {overview.specialist_pending_count}
                  </p>
                </div>

                <div className="bg-panel border border-edge rounded-2xl p-4 space-y-2">
                  <div className="flex items-center justify-between text-xs text-ink-soft">
                    <span>Pending Expected (Not Revenue)</span>
                    <Wallet className="w-4 h-4 text-brand-ink" />
                  </div>
                  {overview.pending_expected_by_currency.length === 0 ? (
                    <p className="text-2xl font-bold text-ink">{formatCurrency(0, 'UGX')}</p>
                  ) : (
                    overview.pending_expected_by_currency.map((c) => (
                      <div key={c.currency}>
                        <p className="text-xl font-bold text-ink">
                          {formatCurrency(c.total, c.currency)}
                        </p>
                        <p className="text-xs text-ink-mute">
                          Org: {formatCurrency(c.organization_total, c.currency)} • Spec:{' '}
                          {formatCurrency(c.specialist_total, c.currency)}
                        </p>
                      </div>
                    ))
                  )}
                </div>

                <div className="bg-panel border border-edge rounded-2xl p-4 space-y-2">
                  <div className="flex items-center justify-between text-xs text-ink-soft">
                    <span>Verified Subscription Revenue</span>
                    <CheckCircle2 className="w-4 h-4 text-ok" />
                  </div>
                  {overview.verified_revenue_by_currency.length === 0 ? (
                    <p className="text-2xl font-bold text-ok">{formatCurrency(0, 'UGX')}</p>
                  ) : (
                    overview.verified_revenue_by_currency.map((c) => (
                      <div key={c.currency}>
                        <p className="text-xl font-bold text-ok">
                          {formatCurrency(c.total, c.currency)}
                        </p>
                        <p className="text-xs text-ink-mute">
                          Org: {formatCurrency(c.organization_total, c.currency)} • Spec:{' '}
                          {formatCurrency(c.specialist_total, c.currency)}
                        </p>
                      </div>
                    ))
                  )}
                  <p className="text-[11px] text-ink-mute">
                    Excludes Sandbox test gateway settlements
                  </p>
                </div>

                <div className="bg-panel border border-edge rounded-2xl p-4 space-y-2">
                  <div className="flex items-center justify-between text-xs text-ink-soft">
                    <span>Rejected / Reconciliation</span>
                    <XCircle className="w-4 h-4 text-bad" />
                  </div>
                  <p className="text-2xl font-bold text-ink">{overview.rejected_count}</p>
                  <p className="text-xs text-ink-mute">
                    Needs resolution: {overview.resolution_required_count}
                    {typeof overview.pending_gateway_count === 'number'
                      ? ` • Awaiting gateway: ${overview.pending_gateway_count}`
                      : ''}
                  </p>
                </div>
              </div>

              {/* Explicit Sandbox Test Funds Banner / Card */}
              {hasSandboxGateway && (
                <div className="bg-warn/10 border border-warn/30 rounded-2xl p-4 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                  <div className="flex items-start gap-3">
                    <AlertTriangle className="w-5 h-5 text-warn shrink-0 mt-0.5" />
                    <div className="space-y-0.5">
                      <p className="text-xs font-semibold uppercase tracking-wider text-warn">
                        Sandbox Test Funds (Not Actual Production Revenue)
                      </p>
                      <p className="text-xs text-ink-soft">
                        Flutterwave is running in Sandbox mode. Gateway settlements below are test transactions kept strictly separate from verified revenue.
                      </p>
                    </div>
                  </div>
                  <div className="flex flex-wrap gap-3 shrink-0">
                    {sandboxRevenue.length === 0 ? (
                      <span className="px-3 py-1.5 rounded-xl bg-panel border border-warn/25 text-xs font-mono text-ink-soft">
                        {formatCurrency(0, 'UGX')} (Sandbox)
                      </span>
                    ) : (
                      sandboxRevenue.map((c) => (
                        <div
                          key={`sbx-${c.currency}`}
                          className="px-3 py-1.5 rounded-xl bg-panel border border-warn/25 text-xs"
                        >
                          <p className="font-bold text-warn">
                            {formatCurrency(c.total, c.currency)}
                          </p>
                          <p className="text-[11px] text-ink-mute">
                            Org: {formatCurrency(c.organization_total, c.currency)} • Spec:{' '}
                            {formatCurrency(c.specialist_total, c.currency)}
                          </p>
                        </div>
                      ))
                    )}
                  </div>
                </div>
              )}
            </section>
          )}

          {/* Navigation Tabs (shown on full Payments & Revenue view) */}
          {mode === 'full' && (
            <div className="flex flex-wrap items-center gap-2 border-b border-edge pb-3">
              <button
                type="button"
                onClick={() => setActiveTab('queue')}
                className={`inline-flex items-center gap-2 px-4 py-2 rounded-xl text-xs font-semibold transition-colors cursor-pointer ${
                  activeTab === 'queue'
                    ? 'bg-brand text-on-brand'
                    : 'bg-panel border border-edge text-ink-soft hover:text-ink'
                }`}
              >
                <FileCheck2 className="w-4 h-4" />
                <span>Review Queue &amp; Payments</span>
              </button>

              <button
                type="button"
                onClick={() => setActiveTab('history')}
                className={`inline-flex items-center gap-2 px-4 py-2 rounded-xl text-xs font-semibold transition-colors cursor-pointer ${
                  activeTab === 'history'
                    ? 'bg-brand text-on-brand'
                    : 'bg-panel border border-edge text-ink-soft hover:text-ink'
                }`}
              >
                <Clock className="w-4 h-4" />
                <span>Verification &amp; Audit History</span>
              </button>

              <button
                type="button"
                onClick={() => setActiveTab('methods')}
                className={`inline-flex items-center gap-2 px-4 py-2 rounded-xl text-xs font-semibold transition-colors cursor-pointer ${
                  activeTab === 'methods'
                    ? 'bg-brand text-on-brand'
                    : 'bg-panel border border-edge text-ink-soft hover:text-ink'
                }`}
              >
                <Settings2 className="w-4 h-4" />
                <span>Collection Accounts</span>
              </button>
            </div>
          )}

          {/* Tab Content: Review Queue */}
          {mode === 'full' && activeTab === 'queue' && (
            <section className="space-y-4">
              {/* Filter Bar */}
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
                    placeholder="Search invoice #, tx ref, payer, customer…"
                    className="w-full pl-8 pr-3 py-2 rounded-xl bg-panel-2 border border-edge text-ink"
                  />
                </div>

                <select
                  value={statusFilter}
                  onChange={(e) => {
                    setStatusFilter(e.target.value);
                    setPage(1);
                  }}
                  className="px-3 py-2 rounded-xl bg-panel-2 border border-edge text-ink"
                >
                  <option value="pending_verification">Pending Verification</option>
                  <option value="pending_gateway">Awaiting Gateway Payment</option>
                  <option value="gateway_verified">Verified via Flutterwave</option>
                  <option value="gateway_failed">Gateway Payment Failed</option>
                  <option value="verified">Verified Payments</option>
                  <option value="rejected">Rejected Payments</option>
                  <option value="requires_resolution">Needs Manual Resolution</option>
                  <option value="all">All Statuses</option>
                </select>

                <select
                  value={domainFilter}
                  onChange={(e) => {
                    setDomainFilter(e.target.value);
                    setPage(1);
                  }}
                  className="px-3 py-2 rounded-xl bg-panel-2 border border-edge text-ink"
                >
                  <option value="all">All Customers</option>
                  <option value="organization">Organizations</option>
                  <option value="specialist">Specialists</option>
                </select>

                <select
                  value={methodFilter}
                  onChange={(e) => {
                    setMethodFilter(e.target.value);
                    setPage(1);
                  }}
                  className="px-3 py-2 rounded-xl bg-panel-2 border border-edge text-ink"
                >
                  <option value="">All Payment Methods</option>
                  {methods.map((m) => (
                    <option key={m.id} value={m.id}>
                      {m.name}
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
                  title="Currency"
                >
                  <option value="">All Currencies</option>
                  <option value="UGX">UGX</option>
                </select>

                <select
                  value={environmentFilter}
                  onChange={(e) => {
                    setEnvironmentFilter(e.target.value);
                    setPage(1);
                  }}
                  className="px-3 py-2 rounded-xl bg-panel-2 border border-edge text-ink"
                  title="Payment environment"
                >
                  <option value="all">All Environments</option>
                  <option value="manual">Manual Deposit</option>
                  <option value="sandbox">Sandbox Gateway</option>
                  <option value="production">Production Gateway</option>
                  <option value="unclassified">Unclassified</option>
                </select>

                <div className="grid grid-cols-2 gap-2">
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

              {/* Queue List */}
              <div className="bg-panel border border-edge rounded-2xl overflow-hidden">
                {queueQuery.isLoading ? (
                  <div className="p-10 flex items-center justify-center gap-2 text-sm text-ink-soft">
                    <Loader2 className="w-5 h-5 animate-spin text-brand-ink" />
                    <span>Loading payment review queue…</span>
                  </div>
                ) : queueQuery.isError ? (
                  <div className="p-8 text-center text-sm text-bad">
                    Failed to load payment queue. Check permissions and retry.
                  </div>
                ) : queueItems.length === 0 ? (
                  <div className="p-10 text-center space-y-2">
                    <Filter className="w-8 h-8 text-ink-mute mx-auto opacity-60" />
                    <p className="text-sm text-ink-soft">
                      No payment submissions match the current filters.
                    </p>
                  </div>
                ) : (
                  <div className="overflow-x-auto">
                    <table className="w-full text-left border-collapse text-xs">
                      <thead>
                        <tr className="border-b border-edge bg-panel-2/40 text-ink-mute uppercase tracking-wider text-[10px]">
                          <th className="py-3 px-4">Domain / Customer</th>
                          <th className="py-3 px-4">Invoice &amp; Plan</th>
                          <th className="py-3 px-4">Amount</th>
                          <th className="py-3 px-4">Channel &amp; Ref</th>
                          <th className="py-3 px-4">Submitted</th>
                          <th className="py-3 px-4">Status</th>
                          <th className="py-3 px-4 text-right">Action</th>
                        </tr>
                      </thead>
                      <tbody className="divide-y divide-edge-soft">
                        {queueItems.map((item) => {
                          const meta = getInvoiceStatusMeta(
                            item.verification_status,
                            item.resolution_status,
                            item.payment_gateway
                          );
                          return (
                            <tr
                              key={`${item.billing_domain}-${item.id}`}
                              className="hover:bg-panel-2/25"
                            >
                              <td className="py-3.5 px-4">
                                <span
                                  className={`inline-block px-2 py-0.5 rounded-full text-[10px] font-semibold uppercase mb-1 ${
                                    item.billing_domain === 'organization'
                                      ? 'bg-indigo-500/15 text-indigo-300'
                                      : 'bg-brand/15 text-brand-ink'
                                  }`}
                                >
                                  {item.billing_domain}
                                </span>
                                <p className="font-semibold text-ink">{item.customer_name}</p>
                                {item.customer_email && (
                                  <p className="text-ink-mute">{item.customer_email}</p>
                                )}
                              </td>
                              <td className="py-3.5 px-4">
                                <p className="font-mono font-semibold text-ink">
                                  {item.invoice_number}
                                </p>
                                <p className="text-ink-soft">
                                  {item.current_package_name ? `${item.current_package_name} → ` : ''}
                                  <span className="text-ink font-medium">
                                    {item.requested_package_name ?? 'Subscription'}
                                  </span>{' '}
                                  ({item.billing_cycle})
                                </p>
                              </td>
                              <td className="py-3.5 px-4 font-bold text-ink">
                                {formatCurrency(item.expected_amount, item.currency)}
                              </td>
                              <td className="py-3.5 px-4">
                                <p className="text-ink font-medium">
                                  {item.payment_method_name ?? '—'}
                                  {item.payment_channel_kind === 'gateway' && (
                                    <span className="ml-1.5 inline-block px-1.5 py-0.5 rounded text-[9px] font-bold uppercase bg-sky-500/15 text-sky-300 border border-sky-500/30">
                                      Gateway
                                    </span>
                                  )}
                                </p>
                                <p className="font-mono text-brand-ink font-semibold">
                                  {item.external_reference ?? '—'}
                                </p>
                                <p className="text-ink-mute">
                                  Dest: {item.destination_snapshot ?? '—'}
                                  {item.has_proof ? ' • Proof attached' : ''}
                                </p>
                                <p className="text-ink-mute">
                                  Env:{' '}
                                  <span className="uppercase font-semibold">
                                    {item.payment_environment ?? 'unclassified'}
                                  </span>{' '}
                                  • {item.currency}
                                </p>
                              </td>
                              <td className="py-3.5 px-4 text-ink-soft">
                                {item.submitted_at
                                  ? new Date(item.submitted_at).toLocaleString()
                                  : '—'}
                              </td>
                              <td className="py-3.5 px-4">
                                <span
                                  className={`inline-block px-2.5 py-0.5 rounded-full text-[11px] font-semibold border ${meta.className}`}
                                >
                                  {meta.label}
                                </span>
                                {item.resolution_status === 'requires_manual_resolution' && (
                                  <p className="text-[10px] text-warn mt-1">Needs resolution</p>
                                )}
                              </td>
                              <td className="py-3.5 px-4 text-right">
                                <button
                                  type="button"
                                  onClick={() => {
                                    setActionError(null);
                                    setActionNotice(null);
                                    setSelectedItem({
                                      domain: item.billing_domain,
                                      id: item.id,
                                    });
                                  }}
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

                {queueMeta && queueMeta.last_page > 1 && (
                  <div className="px-4 py-3 border-t border-edge flex items-center justify-between text-xs text-ink-soft">
                    <span>
                      Page {queueMeta.current_page} of {queueMeta.last_page} ({queueMeta.total}{' '}
                      total)
                    </span>
                    <div className="flex items-center gap-2">
                      <button
                        type="button"
                        disabled={queueMeta.current_page <= 1}
                        onClick={() => setPage((p) => Math.max(1, p - 1))}
                        className="px-3 py-1 rounded-lg border border-edge disabled:opacity-40 cursor-pointer"
                      >
                        Previous
                      </button>
                      <button
                        type="button"
                        disabled={queueMeta.current_page >= queueMeta.last_page}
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
          )}

          {/* Tab Content: Verification & Audit History */}
          {(mode === 'audit-logs' || activeTab === 'history') && (
            <section className="space-y-4">
              <div className="flex items-center justify-between gap-4">
                <h2 className="text-lg font-bold text-ink">Administrative Audit Log</h2>
                <select
                  value={auditDomain}
                  onChange={(e) => {
                    setAuditDomain(e.target.value);
                    setAuditPage(1);
                  }}
                  className="px-3 py-2 rounded-xl bg-panel border border-edge text-xs text-ink"
                >
                  <option value="all">All Domains</option>
                  <option value="organization">Organization</option>
                  <option value="specialist">Specialist</option>
                  <option value="platform">Platform Config</option>
                </select>
              </div>

              <div className="bg-panel border border-edge rounded-2xl overflow-hidden">
                {auditQuery.isLoading ? (
                  <div className="p-8 text-center text-sm text-ink-soft flex items-center justify-center gap-2">
                    <Loader2 className="w-4 h-4 animate-spin text-brand-ink" />
                    <span>Loading audit records…</span>
                  </div>
                ) : (auditQuery.data?.items ?? []).length === 0 ? (
                  <div className="p-8 text-center text-sm text-ink-soft">
                    No payment audit events recorded yet.
                  </div>
                ) : (
                  <div className="divide-y divide-edge-soft text-xs">
                    {(auditQuery.data?.items ?? []).map((log) => (
                      <div
                        key={log.id}
                        className="p-4 flex flex-wrap items-start justify-between gap-3"
                      >
                        <div className="space-y-1">
                          <div className="flex items-center gap-2">
                            <span className="font-mono font-bold text-brand-ink">{log.action}</span>
                            {log.billing_domain && (
                              <span className="px-2 py-0.5 rounded-full bg-panel-2 border border-edge text-[10px] uppercase text-ink-soft">
                                {log.billing_domain}
                              </span>
                            )}
                          </div>
                          <p className="text-ink-soft">
                            Actor: <span className="text-ink">{log.actor_name ?? 'System'}</span>{' '}
                            {log.actor_email ? `(${log.actor_email})` : ''}
                          </p>
                          {log.metadata && (
                            <p className="font-mono text-[11px] text-ink-mute break-all">
                              {JSON.stringify(log.metadata)}
                            </p>
                          )}
                        </div>
                        <span className="text-ink-mute">
                          {log.created_at ? new Date(log.created_at).toLocaleString() : ''}
                        </span>
                      </div>
                    ))}
                  </div>
                )}

                {auditQuery.data?.meta && auditQuery.data.meta.last_page > 1 && (
                  <div className="px-4 py-3 border-t border-edge flex items-center justify-between text-xs text-ink-soft">
                    <span>
                      Page {auditQuery.data.meta.current_page} of{' '}
                      {auditQuery.data.meta.last_page}
                    </span>
                    <div className="flex items-center gap-2">
                      <button
                        type="button"
                        disabled={auditQuery.data.meta.current_page <= 1}
                        onClick={() => setAuditPage((p) => Math.max(1, p - 1))}
                        className="px-3 py-1 rounded-lg border border-edge disabled:opacity-40 cursor-pointer"
                      >
                        Previous
                      </button>
                      <button
                        type="button"
                        disabled={
                          auditQuery.data.meta.current_page >= auditQuery.data.meta.last_page
                        }
                        onClick={() => setAuditPage((p) => p + 1)}
                        className="px-3 py-1 rounded-lg border border-edge disabled:opacity-40 cursor-pointer"
                      >
                        Next
                      </button>
                    </div>
                  </div>
                )}
              </div>
            </section>
          )}

          {/* Tab Content: Collection Accounts */}
          {(mode === 'collection-accounts' || (mode === 'full' && activeTab === 'methods')) && (
            <PaymentMethodsManager
              methods={methods}
              canManage={permissions.can_manage_payment_methods}
              isSaving={createMethodMutation.isPending || updateMethodMutation.isPending}
              error={methodError}
              onCreateMethod={(payload, onDone) =>
                createMethodMutation.mutate(payload, { onSuccess: onDone })
              }
              onUpdateMethod={(id, payload, onDone) =>
                updateMethodMutation.mutate({ id, data: payload }, { onSuccess: onDone })
              }
            />
          )}
        </>
      )}

      {selectedItem && (
        <PaymentReviewModal
          key={`${selectedItem.domain}-${selectedItem.id}`}
          domain={selectedItem.domain}
          paymentId={selectedItem.id}
          canVerifyReject={permissions.can_verify_reject}
          isLoading={detailQuery.isLoading}
          detail={detailQuery.data ?? null}
          actionError={actionError}
          actionNotice={actionNotice}
          isApproving={approveMutation.isPending}
          isRejecting={rejectMutation.isPending}
          onApprove={(payload) => approveMutation.mutate(payload)}
          onReject={(payload) => rejectMutation.mutate(payload)}
          onClose={() => {
            setSelectedItem(null);
            setActionError(null);
            setActionNotice(null);
          }}
        />
      )}
    </div>
  );
}
