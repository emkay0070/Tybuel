'use client';

import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { CreditCard, Eye, Search, Shield } from 'lucide-react';
import { useRole } from '@/contexts/RoleContext';
import { apiClient } from '@/lib/api-client';
import {
  DetailSection,
  EcosystemBadge,
  EcosystemForbidden,
  EmptyRow,
  KeyValue,
  LoadingRow,
  PlatformModal,
  PlatformPagination,
  inputClass,
} from './shared';
import type {
  PlatformBillingDomain,
  PlatformPaginated,
  PlatformSubscriptionDetail,
  PlatformSubscriptionRow,
} from './types';

const STATUS_OPTIONS = [
  'trialing',
  'active',
  'past_due',
  'pending_payment',
  'abandoned',
  'cancelled',
  'expired',
];

function statusTone(status: string) {
  if (status === 'active') return 'ok' as const;
  if (status === 'trialing') return 'brand' as const;
  if (status === 'past_due' || status === 'pending_payment') return 'warn' as const;
  if (status === 'cancelled' || status === 'expired' || status === 'abandoned') return 'bad' as const;
  return 'mute' as const;
}

function formatDate(value?: string | null) {
  return value ? new Date(value).toLocaleDateString() : '—';
}

export default function PlatformSubscriptionsWorkspace() {
  const { platformCapabilities } = useRole();

  const canView = !!platformCapabilities?.can_view_subscriptions;

  const [domainFilter, setDomainFilter] = useState('');
  const [statusFilter, setStatusFilter] = useState('');
  const [onlyLive, setOnlyLive] = useState(false);
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);

  const [selected, setSelected] = useState<PlatformSubscriptionRow | null>(null);

  const listQuery = useQuery<PlatformPaginated<PlatformSubscriptionRow>>({
    queryKey: ['platform-subscriptions', domainFilter, statusFilter, onlyLive, search, page],
    queryFn: () =>
      apiClient.getPlatformSubscriptions({
        domain: domainFilter || undefined,
        status: statusFilter || undefined,
        only_live: onlyLive || undefined,
        search: search || undefined,
        page,
        per_page: 20,
      }),
    enabled: canView,
    retry: false,
  });

  const detailQuery = useQuery<PlatformSubscriptionDetail>({
    queryKey: ['platform-subscription', selected?.domain, selected?.id],
    queryFn: () =>
      apiClient.getPlatformSubscription(
        selected?.domain as PlatformBillingDomain,
        selected?.id as string
      ),
    enabled: !!selected,
    retry: false,
  });

  if (!canView) return <EcosystemForbidden module="Subscriptions" />;

  const items = listQuery.data?.items ?? [];
  const meta = listQuery.data?.meta;
  const detail = detailQuery.data;

  return (
    <div className="space-y-6">
      <header className="flex flex-wrap items-start justify-between gap-4">
        <div>
          <div className="inline-flex items-center gap-2 px-3 py-1 rounded-full bg-brand/15 text-brand-ink text-xs font-semibold mb-2">
            <CreditCard className="w-3.5 h-3.5" />
            <span>TYBUEL Commercial Governance</span>
          </div>
          <h1 className="font-display text-2xl sm:text-3xl font-bold text-ink">Subscriptions</h1>
          <p className="text-sm text-ink-soft mt-1 max-w-3xl">
            Unified visibility across both billing domains. This module is strictly read-only —
            subscription state is changed by invoices, payments and renewals, never by platform
            governance.
          </p>
        </div>
        <div className="inline-flex items-center gap-2 px-3 py-1.5 rounded-xl bg-panel border border-edge text-xs text-ink-soft">
          <Shield className="w-4 h-4 text-brand-ink" />
          <span>{meta ? `${meta.total} subscription(s)` : 'Loading…'}</span>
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
              placeholder="Search subscriber, plan or subscription id…"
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
            value={statusFilter}
            onChange={(e) => {
              setStatusFilter(e.target.value);
              setPage(1);
            }}
            className="px-3 py-2 rounded-xl bg-panel-2 border border-edge text-ink"
          >
            <option value="">All Statuses</option>
            {STATUS_OPTIONS.map((s) => (
              <option key={s} value={s}>
                {s.replace('_', ' ')}
              </option>
            ))}
          </select>
          <label className="inline-flex items-center gap-2 px-3 py-2 rounded-xl bg-panel-2 border border-edge cursor-pointer">
            <input
              type="checkbox"
              checked={onlyLive}
              onChange={(e) => {
                setOnlyLive(e.target.checked);
                setPage(1);
              }}
              className="accent-brand"
            />
            <span className="text-ink">Live only</span>
          </label>
        </div>

        <div className="bg-panel border border-edge rounded-2xl overflow-hidden">
          {listQuery.isLoading ? (
            <LoadingRow label="Loading subscriptions…" />
          ) : items.length === 0 ? (
            <EmptyRow label="No subscriptions match the current filters." />
          ) : (
            <div className="divide-y divide-edge-soft">
              {items.map((sub) => (
                <div
                  key={`${sub.domain}-${sub.id}`}
                  className="p-4 flex flex-wrap items-start justify-between gap-4 text-xs"
                >
                  <div className="space-y-1.5 min-w-0">
                    <div className="flex flex-wrap items-center gap-2">
                      <EcosystemBadge tone={sub.domain === 'organization' ? 'brand' : 'mute'}>
                        {sub.domain}
                      </EcosystemBadge>
                      <span className="font-semibold text-ink text-sm">
                        {sub.subscriber_name ?? 'Unknown subscriber'}
                      </span>
                      <EcosystemBadge tone={statusTone(sub.status)}>
                        {sub.status.replace('_', ' ')}
                      </EcosystemBadge>
                      {sub.is_grandfathered && <EcosystemBadge tone="warn">grandfathered</EcosystemBadge>}
                    </div>
                    <p className="text-ink-soft">
                      Plan <span className="text-ink">{sub.plan_name ?? '—'}</span>
                      {sub.billing_cycle && <> • {sub.billing_cycle}</>}
                      {sub.plan_provider_type && <> • {sub.plan_provider_type}</>}
                    </p>
                    <p className="text-ink-soft">
                      Renews {formatDate(sub.renews_at)} • Ends {formatDate(sub.ends_at)}
                      {sub.status === 'trialing' && sub.trial_ends_at && (
                        <> • Trial ends {formatDate(sub.trial_ends_at)}</>
                      )}
                      {sub.scheduled_plan_id && (
                        <span className="text-warn"> • scheduled plan change pending</span>
                      )}
                    </p>
                  </div>

                  <button
                    type="button"
                    onClick={() => setSelected(sub)}
                    className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-panel-2 border border-edge text-ink-soft hover:text-ink font-semibold cursor-pointer shrink-0"
                  >
                    <Eye className="w-3.5 h-3.5" />
                    <span>Details</span>
                  </button>
                </div>
              ))}
            </div>
          )}

          <PlatformPagination meta={meta} page={page} setPage={setPage} label="subscription" />
        </div>
      </section>

      {selected && (
        <PlatformModal
          title={detail?.subscriber?.name ?? 'Subscription'}
          subtitle={
            detail
              ? `${detail.subscription.domain} • ${detail.subscription.status.replace('_', ' ')} • ${detail.subscription.billing_cycle ?? '—'}`
              : 'Loading…'
          }
          onClose={() => setSelected(null)}
          maxWidth="max-w-4xl"
        >
          {detailQuery.isLoading ? (
            <LoadingRow label="Loading subscription detail…" />
          ) : !detail ? (
            <EmptyRow label="Subscription not found." />
          ) : (
            <div className="space-y-4">
              <DetailSection title="Subscription">
                <KeyValue label="Status" value={<EcosystemBadge tone={statusTone(detail.subscription.status)}>{detail.subscription.status.replace('_', ' ')}</EcosystemBadge>} />
                <KeyValue label="Billing cycle" value={detail.subscription.billing_cycle ?? '—'} />
                <KeyValue label="Started" value={formatDate(detail.subscription.starts_at)} />
                <KeyValue label="Renews" value={formatDate(detail.subscription.renews_at)} />
                <KeyValue label="Ends" value={formatDate(detail.subscription.ends_at)} />
                <KeyValue label="Trial ends" value={formatDate(detail.subscription.trial_ends_at)} />
                <KeyValue label="Cancelled" value={formatDate(detail.subscription.cancelled_at)} />
                <KeyValue label="Grandfathered" value={detail.subscription.is_grandfathered ? 'Yes' : 'No'} />
              </DetailSection>

              <DetailSection title={detail.subscriber?.kind === 'specialist' ? 'Independent Specialist' : 'Organization'}>
                {detail.subscriber ? (
                  <>
                    <KeyValue label="Name" value={detail.subscriber.name} />
                    {'slug' in detail.subscriber && <KeyValue label="Slug" value={detail.subscriber.slug} />}
                    {'handle' in detail.subscriber && <KeyValue label="Handle" value={detail.subscriber.handle ?? '—'} />}
                    <KeyValue label="State" value={'status' in detail.subscriber ? detail.subscriber.status : (detail.subscriber as { verification_status?: string | null }).verification_status ?? '—'} />
                    <KeyValue label="Registered" value={formatDate(detail.subscriber.registered_at)} />
                  </>
                ) : (
                  <p className="text-ink-mute">Subscriber record no longer exists.</p>
                )}
              </DetailSection>

              <DetailSection title="Plan">
                {detail.plan ? (
                  <>
                    <KeyValue label="Name" value={`${detail.plan.name} (${detail.plan.slug})`} />
                    <KeyValue
                      label="Price"
                      value={`${detail.plan.currency} ${detail.plan.monthly_price.toLocaleString()}/month • ${detail.plan.currency} ${detail.plan.yearly_price.toLocaleString()}/year`}
                    />
                    <KeyValue
                      label="Availability"
                      value={
                        <EcosystemBadge tone={detail.plan.is_active ? 'ok' : 'mute'}>
                          {detail.plan.is_active ? 'available' : 'disabled'}
                        </EcosystemBadge>
                      }
                    />
                  </>
                ) : (
                  <p className="text-ink-mute">Plan record no longer exists.</p>
                )}
              </DetailSection>

              <DetailSection title={`Billing History (${detail.invoices_total})`}>
                {detail.invoices.length === 0 ? (
                  <p className="text-ink-mute">No invoices recorded against this subscription.</p>
                ) : (
                  <div className="space-y-1.5">
                    {detail.invoices.map((i) => (
                      <div key={i.id} className="flex items-center justify-between gap-2">
                        <div className="min-w-0">
                          <p className="font-mono text-ink">{i.invoice_number}</p>
                          <p className="text-ink-mute">
                            {i.billing_purpose ?? '—'}
                            {i.payment_attempts !== undefined && <> • {i.payment_attempts} attempt(s)</>}
                          </p>
                        </div>
                        <span className="flex items-center gap-1.5 shrink-0">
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

              <div className="bg-panel-2 border border-edge-soft rounded-xl p-3 text-[11px] text-ink-mute">
                Read-only view. Plan changes, cancellations and entitlement activation are performed
                exclusively by the billing flows.
              </div>
            </div>
          )}
        </PlatformModal>
      )}
    </div>
  );
}
