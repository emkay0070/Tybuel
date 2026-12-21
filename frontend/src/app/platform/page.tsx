'use client';

import Link from 'next/link';
import { useQuery } from '@tanstack/react-query';
import {
  Activity,
  AlertTriangle,
  ArrowRight,
  Building2,
  CheckCircle2,
  Clock,
  CreditCard,
  FileCheck2,
  FlaskConical,
  GitCompareArrows,
  Layers,
  Loader2,
  ReceiptText,
  Shield,
  UserCheck,
  Users,
  Wallet,
  XCircle,
} from 'lucide-react';
import { useRole } from '@/contexts/RoleContext';
import { apiClient } from '@/lib/api-client';
import { formatCurrency } from '@/lib/currency';
import { getInvoiceStatusMeta } from '@/lib/manual-deposit';
import { PLATFORM_ROUTES, formatPlatformRoleLabel } from '@/lib/platform';
import type { PlatformEcosystemOverview } from '@/components/platform/ecosystem/types';
import type { GovernanceOverview } from '@/components/platform/governance/types';
import type {
  AdminAuditLogItem,
  AdminOverviewMetrics,
  AdminPermissions,
  AdminReviewQueueItem,
} from '@/components/admin/platform-payments/types';

export default function PlatformOverviewPage() {
  const { user, userName, platformCapabilities } = useRole();
  const canViewInvoices = !!platformCapabilities?.can_view_invoices;
  const canManageMethods = !!platformCapabilities?.can_manage_payment_methods;
  const canViewEcosystem = !!platformCapabilities?.can_view_ecosystem;
  const canViewPlans = !!platformCapabilities?.can_view_plans;
  const canViewSubscriptions = !!platformCapabilities?.can_view_subscriptions;
  const hasEcosystemAccess = canViewEcosystem || canViewPlans || canViewSubscriptions;

  const canViewAdministrators = !!platformCapabilities?.can_view_administrators;
  const canViewSystemOperations = !!platformCapabilities?.can_view_system_operations;
  const canViewAuditLogs = !!platformCapabilities?.can_view_audit_logs;
  const canViewSettings = !!platformCapabilities?.can_view_settings;
  const hasGovernanceAccess =
    canViewAdministrators || canViewSystemOperations || canViewAuditLogs || canViewSettings;

  const governanceQuery = useQuery<GovernanceOverview>({
    queryKey: ['platform-administrator-overview'],
    queryFn: () => apiClient.getPlatformAdministratorOverview(),
    enabled: canViewAdministrators,
    retry: false,
  });

  const ecosystemQuery = useQuery<PlatformEcosystemOverview>({
    queryKey: ['platform-ecosystem-overview'],
    queryFn: () => apiClient.getPlatformEcosystemOverview(),
    enabled: canViewEcosystem,
    retry: false,
  });

  const overviewQuery = useQuery<{
    overview: AdminOverviewMetrics;
    permissions: AdminPermissions;
  }>({
    queryKey: ['admin-platform-overview'],
    queryFn: () => apiClient.getAdminPlatformOverview(),
    enabled: canViewInvoices,
    retry: false,
  });

  const pendingQueueQuery = useQuery<{
    items: AdminReviewQueueItem[];
    meta: { total: number };
  }>({
    queryKey: ['admin-platform-overview-pending-queue'],
    queryFn: () =>
      apiClient.getAdminPaymentQueue({
        status: 'pending_verification',
        page: 1,
        per_page: 5,
      }),
    enabled: canViewInvoices,
    retry: false,
  });

  const auditLogsQuery = useQuery<{
    items: AdminAuditLogItem[];
    meta: { total: number };
  }>({
    queryKey: ['admin-platform-overview-audit-logs'],
    queryFn: () =>
      apiClient.getAdminPaymentAuditLogs({
        domain: 'all',
        page: 1,
        per_page: 6,
      }),
    enabled: canViewInvoices,
    retry: false,
  });

  const overview = overviewQuery.data?.overview;
  const ecosystem = ecosystemQuery.data;
  const pendingItems = pendingQueueQuery.data?.items ?? [];
  const auditItems = auditLogsQuery.data?.items ?? [];

  const verifiedRevenue = overview?.verified_revenue_by_currency ?? [];
  const sandboxRevenue = overview?.sandbox_verified_revenue_by_currency ?? [];
  const pendingExpected = overview?.pending_expected_by_currency ?? [];
  const isSandboxGateway = !!overview?.is_sandbox_gateway || sandboxRevenue.length > 0;

  const reconciliationTotal =
    (overview?.resolution_required_count ?? 0) + (overview?.pending_gateway_count ?? 0);

  const displayName = (user?.name || userName || 'Administrator').trim();
  const roleLabel = formatPlatformRoleLabel(platformCapabilities?.role);

  return (
    <div className="space-y-6">
      {/* Header Banner */}
      <section className="bg-panel border border-edge rounded-2xl p-5 sm:p-6 flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4">
        <div className="space-y-1.5">
          <div className="inline-flex items-center gap-2 px-3 py-1 rounded-full bg-brand/15 border border-brand/25 text-brand-ink text-xs font-semibold">
            <Shield className="w-3.5 h-3.5" />
            <span>TYBUEL Platform Administration • {roleLabel}</span>
          </div>
          <h1 className="font-display text-2xl sm:text-3xl font-bold text-ink">
            Welcome, {displayName}
          </h1>
          <p className="text-sm text-ink-soft max-w-2xl">
            Application-level governance workspace for TYBUEL commercial operations, payment verification, and audit oversight. Independent of any Organization, Provider, or Location membership.
          </p>
        </div>

        <div className="flex flex-wrap items-center gap-2.5 shrink-0">
          {canViewInvoices && (
            <Link
              href={PLATFORM_ROUTES.payments}
              className="inline-flex items-center gap-2 px-4 py-2.5 rounded-xl bg-brand text-on-brand text-xs font-semibold hover:opacity-95 transition-opacity"
            >
              <FileCheck2 className="w-4 h-4" />
              <span>Payment Operations</span>
              <ArrowRight className="w-3.5 h-3.5" />
            </Link>
          )}
          {(canViewInvoices || canManageMethods) && (
            <Link
              href={PLATFORM_ROUTES.collectionAccounts}
              className="inline-flex items-center gap-2 px-4 py-2.5 rounded-xl bg-panel-2 border border-edge text-xs font-semibold text-ink hover:border-edge-strong transition-colors"
            >
              <Wallet className="w-4 h-4 text-brand-ink" />
              <span>Collection Accounts</span>
            </Link>
          )}
        </div>
      </section>

      {/* Sandbox Mode Advisory (Never present Sandbox test funds as production revenue) */}
      {isSandboxGateway && (
        <section className="bg-warn/10 border border-warn/30 rounded-2xl p-4 sm:p-5 flex items-start gap-3">
          <FlaskConical className="w-5 h-5 text-warn shrink-0 mt-0.5" />
          <div className="space-y-1">
            <p className="text-xs font-semibold uppercase tracking-wider text-warn">
              Flutterwave Sandbox Mode Active — Test Funds Segregated
            </p>
            <p className="text-xs text-ink-soft leading-relaxed">
              Verified Flutterwave gateway settlements below are Sandbox test transactions and are strictly separated from Verified Platform Revenue. Totals are always grouped by currency and never combined across currencies.
            </p>
          </div>
        </section>
      )}

      {!canViewInvoices ? (
        <section className="bg-panel border border-edge rounded-2xl p-6 text-sm text-ink-soft">
          Your current platform role ({roleLabel}) does not include invoice and revenue visibility (`invoices_view`). Use the navigation sidebar to access modules permitted for your role.
        </section>
      ) : overviewQuery.isLoading ? (
        <section className="bg-panel border border-edge rounded-2xl p-10 flex items-center justify-center gap-3 text-sm text-ink-soft">
          <Loader2 className="w-5 h-5 animate-spin text-brand-ink" />
          <span>Loading authoritative platform metrics…</span>
        </section>
      ) : overviewQuery.isError ? (
        <section className="bg-panel border border-bad/30 rounded-2xl p-6 flex items-start gap-3 text-sm text-bad">
          <AlertTriangle className="w-5 h-5 shrink-0 mt-0.5" />
          <div>
            <p className="font-semibold text-ink">Unable to load overview metrics</p>
            <p className="text-xs text-ink-soft mt-1">
              The platform payment overview endpoint rejected or failed this request. Check backend connectivity and permissions.
            </p>
          </div>
        </section>
      ) : (
        <>
          {/* Primary Financial & Operational Cards */}
          <section className="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-4 gap-4">
            {/* 1. Verified Platform Revenue by Currency (Excluding Sandbox) */}
            <div className="bg-panel border border-edge rounded-2xl p-5 space-y-3">
              <div className="flex items-center justify-between text-xs text-ink-soft">
                <span className="font-medium">Verified Platform Revenue</span>
                <CheckCircle2 className="w-4 h-4 text-ok shrink-0" />
              </div>

              {verifiedRevenue.length === 0 ? (
                <div className="space-y-1">
                  <p className="text-2xl font-bold text-ok">{formatCurrency(0, 'UGX')}</p>
                  <p className="text-[11px] text-ink-mute">
                    No non-sandbox verified settlements recorded.
                  </p>
                </div>
              ) : (
                <div className="space-y-2.5">
                  {verifiedRevenue.map((row) => (
                    <div
                      key={`rev-${row.currency}`}
                      className="p-2.5 rounded-xl bg-panel-2 border border-edge-soft space-y-1"
                    >
                      <div className="flex items-baseline justify-between gap-2">
                        <span className="text-[10px] font-mono uppercase text-ink-mute">
                          {row.currency}
                        </span>
                        <span className="text-lg font-bold text-ok">
                          {formatCurrency(row.total, row.currency)}
                        </span>
                      </div>
                      <div className="flex items-center justify-between text-[11px] text-ink-soft">
                        <span className="inline-flex items-center gap-1">
                          <Building2 className="w-3 h-3 text-indigo-300" />
                          Org: {formatCurrency(row.organization_total, row.currency)}
                        </span>
                        <span className="inline-flex items-center gap-1">
                          <UserCheck className="w-3 h-3 text-brand-ink" />
                          Spec: {formatCurrency(row.specialist_total, row.currency)}
                        </span>
                      </div>
                    </div>
                  ))}
                </div>
              )}

              <p className="text-[11px] text-ink-mute">
                Live &amp; verified manual settlements only; grouped by currency.
              </p>
            </div>

            {/* 2. Pending Payment Reviews */}
            <div className="bg-panel border border-edge rounded-2xl p-5 space-y-3 flex flex-col justify-between">
              <div className="space-y-3">
                <div className="flex items-center justify-between text-xs text-ink-soft">
                  <span className="font-medium">Pending Payment Reviews</span>
                  <Clock className="w-4 h-4 text-warn shrink-0" />
                </div>
                <p className="text-3xl font-bold text-ink">{overview?.pending_count ?? 0}</p>
                <p className="text-xs text-ink-soft">
                  Organizations: <span className="font-semibold text-ink">{overview?.organization_pending_count ?? 0}</span>{' '}
                  • Specialists: <span className="font-semibold text-ink">{overview?.specialist_pending_count ?? 0}</span>
                </p>

                {pendingExpected.length > 0 && (
                  <div className="space-y-1 pt-1 border-t border-edge-soft">
                    <p className="text-[10px] font-mono uppercase text-ink-mute">
                      Pending Expected (Not Revenue)
                    </p>
                    {pendingExpected.map((row) => (
                      <p key={`pend-${row.currency}`} className="text-xs font-semibold text-ink-soft">
                        {formatCurrency(row.total, row.currency)}
                      </p>
                    ))}
                  </div>
                )}
              </div>

              <Link
                href={`${PLATFORM_ROUTES.payments}?status=pending_verification`}
                className="inline-flex items-center gap-1.5 text-xs font-semibold text-brand-ink hover:underline pt-1"
              >
                <span>Inspect review queue</span>
                <ArrowRight className="w-3.5 h-3.5" />
              </Link>
            </div>

            {/* 3. Payments Requiring Reconciliation */}
            <div className="bg-panel border border-edge rounded-2xl p-5 space-y-3 flex flex-col justify-between">
              <div className="space-y-3">
                <div className="flex items-center justify-between text-xs text-ink-soft">
                  <span className="font-medium">Reconciliation Queue</span>
                  <GitCompareArrows className="w-4 h-4 text-warn shrink-0" />
                </div>
                <p className="text-3xl font-bold text-ink">{reconciliationTotal}</p>
                <div className="space-y-1 text-xs text-ink-soft">
                  <p>
                    Manual resolution required:{' '}
                    <span className="font-semibold text-warn">
                      {overview?.resolution_required_count ?? 0}
                    </span>
                  </p>
                  <p>
                    Awaiting gateway attempts:{' '}
                    <span className="font-semibold text-ink">
                      {overview?.pending_gateway_count ?? 0}
                    </span>
                  </p>
                  <p>
                    Rejected submissions:{' '}
                    <span className="font-semibold text-bad">
                      {overview?.rejected_count ?? 0}
                    </span>
                  </p>
                </div>
              </div>

              <div className="flex flex-wrap items-center gap-3 pt-1">
                <Link
                  href={PLATFORM_ROUTES.reconciliation}
                  className="inline-flex items-center gap-1 text-xs font-semibold text-brand-ink hover:underline"
                >
                  <span>Open reconciliation queue</span>
                  <ArrowRight className="w-3.5 h-3.5" />
                </Link>
                <Link
                  href={`${PLATFORM_ROUTES.payments}?status=pending_gateway`}
                  className="inline-flex items-center gap-1 text-xs font-semibold text-ink-soft hover:text-ink hover:underline"
                >
                  <span>Gateway pending</span>
                </Link>
              </div>
            </div>

            {/* 4. Sandbox Test Settlements (or Quick Operations) */}
            <div className="bg-panel border border-edge rounded-2xl p-5 space-y-3 flex flex-col justify-between">
              <div className="space-y-3">
                <div className="flex items-center justify-between text-xs text-ink-soft">
                  <span className="font-medium">Sandbox Test Settlements</span>
                  <FlaskConical className="w-4 h-4 text-warn shrink-0" />
                </div>

                {sandboxRevenue.length === 0 ? (
                  <p className="text-2xl font-bold text-ink-soft">
                    {formatCurrency(0, 'UGX')}
                  </p>
                ) : (
                  <div className="space-y-2">
                    {sandboxRevenue.map((row) => (
                      <div
                        key={`sbx-card-${row.currency}`}
                        className="p-2.5 rounded-xl bg-warn/10 border border-warn/25 space-y-1"
                      >
                        <div className="flex items-baseline justify-between gap-2">
                          <span className="text-[10px] font-mono uppercase text-warn">
                            {row.currency} • Sandbox
                          </span>
                          <span className="text-lg font-bold text-warn">
                            {formatCurrency(row.total, row.currency)}
                          </span>
                        </div>
                        <div className="flex items-center justify-between text-[11px] text-ink-soft">
                          <span>Org: {formatCurrency(row.organization_total, row.currency)}</span>
                          <span>Spec: {formatCurrency(row.specialist_total, row.currency)}</span>
                        </div>
                      </div>
                    ))}
                  </div>
                )}

                <p className="text-[11px] text-ink-mute">
                  Non-production gateway test volume (FW-3 Sandbox). Excluded from verified revenue.
                </p>
              </div>

              <Link
                href={`${PLATFORM_ROUTES.payments}?status=gateway_verified`}
                className="inline-flex items-center gap-1.5 text-xs font-semibold text-warn hover:underline pt-1"
              >
                <span>View gateway settlements</span>
                <ArrowRight className="w-3.5 h-3.5" />
              </Link>
            </div>
          </section>

          {/* PO-3: Ecosystem & Commercial Management */}
          {hasEcosystemAccess && (
            <section className="space-y-4">
              <div className="flex flex-wrap items-end justify-between gap-3">
                <div>
                  <h2 className="font-display text-base font-semibold text-ink">
                    Ecosystem &amp; Commercial
                  </h2>
                  <p className="text-xs text-ink-mute">
                    Authoritative cross-tenant estate and subscription posture
                  </p>
                </div>
                <span className="text-[11px] text-ink-mute">
                  {ecosystemQuery.isLoading
                    ? 'Loading…'
                    : 'Aggregated with SQL COUNT / GROUP BY — full tables are never loaded'}
                </span>
              </div>

              {canViewEcosystem && (
                <div className="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-5 gap-4">
                  {[
                    {
                      label: 'Organizations',
                      value: ecosystem?.totals.organizations ?? 0,
                      href: PLATFORM_ROUTES.organizations,
                      icon: Building2,
                      tone: 'text-indigo-300',
                    },
                    {
                      label: 'Providers',
                      value: ecosystem?.totals.providers ?? 0,
                      href: PLATFORM_ROUTES.organizations,
                      icon: Layers,
                      tone: 'text-brand-ink',
                    },
                    {
                      label: 'Locations',
                      value: ecosystem?.totals.locations ?? 0,
                      href: PLATFORM_ROUTES.organizations,
                      icon: Activity,
                      tone: 'text-ok',
                    },
                    {
                      label: 'Independent Specialists',
                      value: ecosystem?.totals.independent_specialists ?? 0,
                      href: PLATFORM_ROUTES.specialists,
                      icon: UserCheck,
                      tone: 'text-brand-ink',
                    },
                    {
                      label: 'Customers',
                      value: ecosystem?.totals.customers ?? 0,
                      href: PLATFORM_ROUTES.customers,
                      icon: Users,
                      tone: 'text-warn',
                    },
                  ].map((card) => {
                    const Icon = card.icon;
                    return (
                      <Link
                        key={card.label}
                        href={card.href}
                        className="bg-panel border border-edge hover:border-brand/40 rounded-2xl p-5 space-y-2 transition-colors group"
                      >
                        <div className="flex items-center justify-between gap-2 text-xs text-ink-soft">
                          <span className="font-medium">{card.label}</span>
                          <Icon className={`w-4 h-4 ${card.tone} shrink-0`} />
                        </div>
                        <p className="text-3xl font-bold text-ink">
                          {ecosystemQuery.isLoading ? '—' : card.value}
                        </p>
                        <p className="text-[11px] text-ink-mute group-hover:text-brand-ink">
                          Open directory →
                        </p>
                      </Link>
                    );
                  })}
                </div>
              )}

              {canViewSubscriptions && (
                <div className="bg-panel border border-edge rounded-2xl p-5 space-y-3">
                  <div className="flex items-center justify-between text-xs text-ink-soft">
                    <span className="font-medium">Subscription Posture (both billing domains)</span>
                    <CreditCard className="w-4 h-4 text-brand-ink shrink-0" />
                  </div>

                  {ecosystemQuery.isLoading ? (
                    <p className="text-xs text-ink-soft">Loading subscription posture…</p>
                  ) : (
                    <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-3">
                      {[
                        { label: 'Org active', value: ecosystem?.subscriptions.organization.active ?? 0, tone: 'text-ok' },
                        { label: 'Org trialing', value: ecosystem?.subscriptions.organization.trialing ?? 0, tone: 'text-brand-ink' },
                        { label: 'Org expired', value: ecosystem?.subscriptions.organization.expired ?? 0, tone: 'text-bad' },
                        { label: 'Spec active', value: ecosystem?.subscriptions.specialist.active ?? 0, tone: 'text-ok' },
                        { label: 'Spec trialing', value: ecosystem?.subscriptions.specialist.trialing ?? 0, tone: 'text-brand-ink' },
                        { label: 'Spec expired', value: ecosystem?.subscriptions.specialist.expired ?? 0, tone: 'text-bad' },
                      ].map((cell) => (
                        <div
                          key={cell.label}
                          className="p-2.5 rounded-xl bg-panel-2 border border-edge-soft space-y-1"
                        >
                          <p className="text-[10px] uppercase tracking-wide text-ink-mute">
                            {cell.label}
                          </p>
                          <p className={`text-lg font-bold ${cell.tone}`}>{cell.value}</p>
                        </div>
                      ))}
                    </div>
                  )}

                  <p className="text-[11px] text-ink-mute">
                    Active = trialing | active | past_due •{' '}
                    {ecosystem?.active_trials.total ?? 0} unexpired trial(s) running •{' '}
                    {(ecosystem?.package_distribution.organization.length ?? 0) +
                      (ecosystem?.package_distribution.specialist.length ?? 0)}{' '}
                    live package(s) in use.
                  </p>
                </div>
              )}

              {(canViewPlans || canViewSubscriptions) && (
                <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                  {canViewPlans && (
                    <Link
                      href={PLATFORM_ROUTES.plans}
                      className="bg-panel border border-edge hover:border-brand/40 rounded-2xl p-4 flex items-center justify-between gap-3 transition-colors group"
                    >
                      <div className="flex items-center gap-3 min-w-0">
                        <div className="w-10 h-10 rounded-xl bg-brand/15 text-brand-ink flex items-center justify-center shrink-0">
                          <Layers className="w-5 h-5" />
                        </div>
                        <div className="min-w-0">
                          <p className="text-sm font-semibold text-ink truncate">Plans &amp; Packages</p>
                          <p className="text-xs text-ink-mute truncate">
                            Catalogue, entitlements &amp; availability
                          </p>
                        </div>
                      </div>
                      <ArrowRight className="w-4 h-4 text-ink-mute group-hover:text-brand-ink shrink-0" />
                    </Link>
                  )}

                  {canViewSubscriptions && (
                    <Link
                      href={PLATFORM_ROUTES.subscriptions}
                      className="bg-panel border border-edge hover:border-brand/40 rounded-2xl p-4 flex items-center justify-between gap-3 transition-colors group"
                    >
                      <div className="flex items-center gap-3 min-w-0">
                        <div className="w-10 h-10 rounded-xl bg-panel-2 border border-edge text-brand-ink flex items-center justify-center shrink-0">
                          <CreditCard className="w-5 h-5" />
                        </div>
                        <div className="min-w-0">
                          <p className="text-sm font-semibold text-ink truncate">Subscriptions</p>
                          <p className="text-xs text-ink-mute truncate">
                            Read-only across both billing domains
                          </p>
                        </div>
                      </div>
                      <ArrowRight className="w-4 h-4 text-ink-mute group-hover:text-brand-ink shrink-0" />
                    </Link>
                  )}
                </div>
              )}
            </section>
          )}

          {/* Quick Access Operations */}
          <section className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
            <Link
              href={PLATFORM_ROUTES.payments}
              className="bg-panel border border-edge hover:border-brand/40 rounded-2xl p-4 flex items-center justify-between gap-3 transition-colors group"
            >
              <div className="flex items-center gap-3 min-w-0">
                <div className="w-10 h-10 rounded-xl bg-brand/15 text-brand-ink flex items-center justify-center shrink-0">
                  <FileCheck2 className="w-5 h-5" />
                </div>
                <div className="min-w-0">
                  <p className="text-sm font-semibold text-ink truncate">Review Queue</p>
                  <p className="text-xs text-ink-mute truncate">Manual &amp; gateway payments</p>
                </div>
              </div>
              <ArrowRight className="w-4 h-4 text-ink-mute group-hover:text-brand-ink shrink-0" />
            </Link>

            <Link
              href={PLATFORM_ROUTES.invoices}
              className="bg-panel border border-edge hover:border-brand/40 rounded-2xl p-4 flex items-center justify-between gap-3 transition-colors group"
            >
              <div className="flex items-center gap-3 min-w-0">
                <div className="w-10 h-10 rounded-xl bg-panel-2 border border-edge text-brand-ink flex items-center justify-center shrink-0">
                  <ReceiptText className="w-5 h-5" />
                </div>
                <div className="min-w-0">
                  <p className="text-sm font-semibold text-ink truncate">Invoices</p>
                  <p className="text-xs text-ink-mute truncate">
                    Organization &amp; Specialist invoices
                  </p>
                </div>
              </div>
              <ArrowRight className="w-4 h-4 text-ink-mute group-hover:text-brand-ink shrink-0" />
            </Link>

            <Link
              href={PLATFORM_ROUTES.reconciliation}
              className="bg-panel border border-edge hover:border-brand/40 rounded-2xl p-4 flex items-center justify-between gap-3 transition-colors group"
            >
              <div className="flex items-center gap-3 min-w-0">
                <div className="w-10 h-10 rounded-xl bg-panel-2 border border-edge text-warn flex items-center justify-center shrink-0">
                  <GitCompareArrows className="w-5 h-5" />
                </div>
                <div className="min-w-0">
                  <p className="text-sm font-semibold text-ink truncate">Reconciliation</p>
                  <p className="text-xs text-ink-mute truncate">
                    Received funds awaiting resolution
                  </p>
                </div>
              </div>
              <ArrowRight className="w-4 h-4 text-ink-mute group-hover:text-brand-ink shrink-0" />
            </Link>

            <Link
              href={PLATFORM_ROUTES.collectionAccounts}
              className="bg-panel border border-edge hover:border-brand/40 rounded-2xl p-4 flex items-center justify-between gap-3 transition-colors group"
            >
              <div className="flex items-center gap-3 min-w-0">
                <div className="w-10 h-10 rounded-xl bg-panel-2 border border-edge text-brand-ink flex items-center justify-center shrink-0">
                  <Wallet className="w-5 h-5" />
                </div>
                <div className="min-w-0">
                  <p className="text-sm font-semibold text-ink truncate">Collection Accounts</p>
                  <p className="text-xs text-ink-mute truncate">
                    {canManageMethods ? 'Manage deposit channels' : 'View deposit channels'}
                  </p>
                </div>
              </div>
              <ArrowRight className="w-4 h-4 text-ink-mute group-hover:text-brand-ink shrink-0" />
            </Link>

            <Link
              href={PLATFORM_ROUTES.auditLogs}
              className="bg-panel border border-edge hover:border-brand/40 rounded-2xl p-4 flex items-center justify-between gap-3 transition-colors group"
            >
              <div className="flex items-center gap-3 min-w-0">
                <div className="w-10 h-10 rounded-xl bg-panel-2 border border-edge text-ok flex items-center justify-center shrink-0">
                  <Activity className="w-5 h-5" />
                </div>
                <div className="min-w-0">
                  <p className="text-sm font-semibold text-ink truncate">Audit Logs</p>
                  <p className="text-xs text-ink-mute truncate">Verification &amp; method trail</p>
                </div>
              </div>
              <ArrowRight className="w-4 h-4 text-ink-mute group-hover:text-brand-ink shrink-0" />
            </Link>

            <Link
              href={`${PLATFORM_ROUTES.payments}?status=rejected`}
              className="bg-panel border border-edge hover:border-brand/40 rounded-2xl p-4 flex items-center justify-between gap-3 transition-colors group"
            >
              <div className="flex items-center gap-3 min-w-0">
                <div className="w-10 h-10 rounded-xl bg-bad/15 text-bad flex items-center justify-center shrink-0">
                  <XCircle className="w-5 h-5" />
                </div>
                <div className="min-w-0">
                  <p className="text-sm font-semibold text-ink truncate">Rejected Submissions</p>
                  <p className="text-xs text-ink-mute truncate">
                    {overview?.rejected_count ?? 0} total recorded
                  </p>
                </div>
              </div>
              <ArrowRight className="w-4 h-4 text-ink-mute group-hover:text-brand-ink shrink-0" />
            </Link>
          </section>

          {/* Two-column Live Data: Pending Reviews + Administrative Activity */}
          <section className="grid grid-cols-1 lg:grid-cols-2 gap-6">
            {/* Pending Payment Reviews */}
            <div className="bg-panel border border-edge rounded-2xl overflow-hidden flex flex-col">
              <div className="px-5 py-4 border-b border-edge-soft flex items-center justify-between gap-3">
                <div>
                  <h2 className="font-display text-base font-semibold text-ink">
                    Pending Payment Reviews
                  </h2>
                  <p className="text-xs text-ink-mute">
                    Latest submissions awaiting verification
                  </p>
                </div>
                <Link
                  href={PLATFORM_ROUTES.payments}
                  className="text-xs font-semibold text-brand-ink hover:underline"
                >
                  Open queue
                </Link>
              </div>

              {pendingQueueQuery.isLoading ? (
                <div className="p-8 flex items-center justify-center gap-2 text-xs text-ink-soft">
                  <Loader2 className="w-4 h-4 animate-spin text-brand-ink" />
                  <span>Loading pending submissions…</span>
                </div>
              ) : pendingItems.length === 0 ? (
                <div className="p-8 text-center text-xs text-ink-soft">
                  No manual deposit submissions are currently pending verification.
                </div>
              ) : (
                <div className="divide-y divide-edge-soft">
                  {pendingItems.map((item) => {
                    const meta = getInvoiceStatusMeta(
                      item.verification_status,
                      item.resolution_status,
                      item.payment_gateway
                    );
                    return (
                      <div
                        key={`${item.billing_domain}-${item.id}`}
                        className="p-4 flex items-center justify-between gap-3 hover:bg-panel-2/30 transition-colors"
                      >
                        <div className="min-w-0 space-y-0.5">
                          <div className="flex items-center gap-2">
                            <span className="px-2 py-0.5 rounded-full bg-panel-2 border border-edge text-[10px] font-semibold uppercase text-ink-soft">
                              {item.billing_domain}
                            </span>
                            <span className="font-mono text-xs font-semibold text-ink truncate">
                              {item.invoice_number}
                            </span>
                          </div>
                          <p className="text-xs font-medium text-ink truncate">
                            {item.customer_name}
                          </p>
                          <p className="text-[11px] text-ink-mute truncate">
                            {item.payment_method_name ?? 'Manual'} • Ref:{' '}
                            {item.external_reference ?? '—'}
                          </p>
                        </div>

                        <div className="text-right shrink-0 space-y-1">
                          <p className="text-xs font-bold text-ink">
                            {formatCurrency(item.expected_amount, item.currency)}
                          </p>
                          <span
                            className={`inline-block px-2 py-0.5 rounded-full text-[10px] font-semibold border ${meta.className}`}
                          >
                            {meta.label}
                          </span>
                        </div>
                      </div>
                    );
                  })}
                </div>
              )}
            </div>

            {/* Recent Administrative Activity */}
            <div className="bg-panel border border-edge rounded-2xl overflow-hidden flex flex-col">
              <div className="px-5 py-4 border-b border-edge-soft flex items-center justify-between gap-3">
                <div>
                  <h2 className="font-display text-base font-semibold text-ink">
                    Administrative Activity
                  </h2>
                  <p className="text-xs text-ink-mute">
                    Authoritative platform payment &amp; channel audit log
                  </p>
                </div>
                <Link
                  href={PLATFORM_ROUTES.auditLogs}
                  className="text-xs font-semibold text-brand-ink hover:underline"
                >
                  View all
                </Link>
              </div>

              {auditLogsQuery.isLoading ? (
                <div className="p-8 flex items-center justify-center gap-2 text-xs text-ink-soft">
                  <Loader2 className="w-4 h-4 animate-spin text-brand-ink" />
                  <span>Loading administrative activity…</span>
                </div>
              ) : auditItems.length === 0 ? (
                <div className="p-8 text-center text-xs text-ink-soft">
                  No administrative audit events recorded yet.
                </div>
              ) : (
                <div className="divide-y divide-edge-soft">
                  {auditItems.map((log) => (
                    <div
                      key={log.id}
                      className="p-4 flex items-start justify-between gap-3 hover:bg-panel-2/30 transition-colors"
                    >
                      <div className="min-w-0 space-y-1">
                        <div className="flex flex-wrap items-center gap-2">
                          <span className="font-mono text-xs font-bold text-brand-ink">
                            {log.action}
                          </span>
                          {log.billing_domain && (
                            <span className="px-2 py-0.5 rounded-full bg-panel-2 border border-edge text-[10px] uppercase text-ink-soft">
                              {log.billing_domain}
                            </span>
                          )}
                        </div>
                        <p className="text-xs text-ink-soft truncate">
                          Actor: <span className="text-ink">{log.actor_name ?? 'System'}</span>
                          {log.actor_email ? ` (${log.actor_email})` : ''}
                        </p>
                      </div>
                      <span className="text-[11px] text-ink-mute shrink-0">
                        {log.created_at ? new Date(log.created_at).toLocaleString() : ''}
                      </span>
                    </div>
                  ))}
                </div>
              )}
            </div>
          </section>
        </>
      )}

      {/* PO-4: Administrative Delegation & Governance */}
      {hasGovernanceAccess && (
        <section className="space-y-4">
          <div className="flex flex-wrap items-end justify-between gap-3">
            <div>
              <h2 className="font-display text-base font-semibold text-ink">
                Delegation &amp; Governance
              </h2>
              <p className="text-xs text-ink-mute">
                Database-managed platform authority, approved system operations and centralised
                audit — enforced server-side on every request
              </p>
            </div>
            <span className="text-[11px] text-ink-mute">
              {governanceQuery.isLoading
                ? 'Loading…'
                : 'Revocation takes effect on the next request — no logout required'}
            </span>
          </div>

          {canViewAdministrators && governanceQuery.data && (
            <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-3">
              {[
                { label: 'Protected owners', value: governanceQuery.data.protected_owners, tone: 'text-brand-ink' },
                { label: 'Active admins', value: governanceQuery.data.assignments.active, tone: 'text-ok' },
                { label: 'Invitations pending', value: governanceQuery.data.assignments.invited, tone: 'text-indigo-300' },
                { label: 'Awaiting verification', value: governanceQuery.data.assignments.awaiting_verification, tone: 'text-warn' },
                { label: 'Access suspended', value: governanceQuery.data.assignments.suspended, tone: 'text-warn' },
                { label: 'Access removed', value: governanceQuery.data.assignments.revoked, tone: 'text-bad' },
              ].map((cell) => (
                <div key={cell.label} className="bg-panel border border-edge rounded-2xl p-4 space-y-1">
                  <p className="text-[10px] uppercase tracking-wide text-ink-mute">{cell.label}</p>
                  <p className={`text-xl font-bold ${cell.tone}`}>{cell.value}</p>
                </div>
              ))}
            </div>
          )}

          <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
            {canViewAdministrators && (
              <Link
                href={PLATFORM_ROUTES.administrators}
                className="bg-panel border border-edge hover:border-brand/40 rounded-2xl p-4 flex items-center justify-between gap-3 transition-colors group"
              >
                <div className="flex items-center gap-3 min-w-0">
                  <div className="w-10 h-10 rounded-xl bg-brand/15 text-brand-ink flex items-center justify-center shrink-0">
                    <UserCheck className="w-5 h-5" />
                  </div>
                  <div className="min-w-0">
                    <p className="text-sm font-semibold text-ink truncate">
                      Administrators &amp; Permissions
                    </p>
                    <p className="text-xs text-ink-mute truncate">
                      Appointments, roles, grants, revocations &amp; access
                    </p>
                  </div>
                </div>
                <ArrowRight className="w-4 h-4 text-ink-mute group-hover:text-brand-ink shrink-0" />
              </Link>
            )}

            {canViewSystemOperations && (
              <Link
                href={PLATFORM_ROUTES.seeders}
                className="bg-panel border border-edge hover:border-brand/40 rounded-2xl p-4 flex items-center justify-between gap-3 transition-colors group"
              >
                <div className="flex items-center gap-3 min-w-0">
                  <div className="w-10 h-10 rounded-xl bg-warn/15 text-warn flex items-center justify-center shrink-0">
                    <Clock className="w-5 h-5" />
                  </div>
                  <div className="min-w-0">
                    <p className="text-sm font-semibold text-ink truncate">System &amp; Operations</p>
                    <p className="text-xs text-ink-mute truncate">
                      Approved operation registry &amp; execution history
                    </p>
                  </div>
                </div>
                <ArrowRight className="w-4 h-4 text-ink-mute group-hover:text-brand-ink shrink-0" />
              </Link>
            )}

            {canViewAuditLogs && (
              <Link
                href={PLATFORM_ROUTES.auditLogs}
                className="bg-panel border border-edge hover:border-brand/40 rounded-2xl p-4 flex items-center justify-between gap-3 transition-colors group"
              >
                <div className="flex items-center gap-3 min-w-0">
                  <div className="w-10 h-10 rounded-xl bg-ok/15 text-ok flex items-center justify-center shrink-0">
                    <Activity className="w-5 h-5" />
                  </div>
                  <div className="min-w-0">
                    <p className="text-sm font-semibold text-ink truncate">Audit Logs</p>
                    <p className="text-xs text-ink-mute truncate">
                      Read-only across every governance domain
                    </p>
                  </div>
                </div>
                <ArrowRight className="w-4 h-4 text-ink-mute group-hover:text-brand-ink shrink-0" />
              </Link>
            )}

            {canViewSettings && (
              <Link
                href={PLATFORM_ROUTES.settings}
                className="bg-panel border border-edge hover:border-brand/40 rounded-2xl p-4 flex items-center justify-between gap-3 transition-colors group"
              >
                <div className="flex items-center gap-3 min-w-0">
                  <div className="w-10 h-10 rounded-xl bg-panel-2 border border-edge text-brand-ink flex items-center justify-center shrink-0">
                    <FileCheck2 className="w-5 h-5" />
                  </div>
                  <div className="min-w-0">
                    <p className="text-sm font-semibold text-ink truncate">Platform Settings</p>
                    <p className="text-xs text-ink-mute truncate">
                      Allowlisted app settings, read-only environment
                    </p>
                  </div>
                </div>
                <ArrowRight className="w-4 h-4 text-ink-mute group-hover:text-brand-ink shrink-0" />
              </Link>
            )}
          </div>
        </section>
      )}

      {/* Platform Workspace Scope Notice */}
      <section className="bg-panel-2/60 border border-edge-soft rounded-2xl p-4 flex items-start gap-3">
        <Layers className="w-4 h-4 text-brand-ink shrink-0 mt-0.5" />
        <div className="text-xs text-ink-soft space-y-1">
          <p className="font-semibold text-ink">
            Platform Administration Workspace (PO-1 → PO-4)
          </p>
          <p>
            Active modules: Platform Overview, Ecosystem Directories (Organizations, Independent
            Specialists, Customers), Commercial Catalogue (Plans &amp; Packages, Subscriptions),
            Payments &amp; Revenue, Invoices, Collection Accounts, Reconciliation, Payment
            Verification, Audit History, Administrative Delegation, Approved System Operations and
            Platform Settings. The founding Platform Owner is a protected bootstrap identity and
            cannot be reassigned, suspended or removed from any workspace.
          </p>
        </div>
      </section>
    </div>
  );
}
