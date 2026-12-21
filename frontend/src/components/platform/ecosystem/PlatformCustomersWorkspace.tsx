'use client';

import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { Eye, Search, Shield, Users } from 'lucide-react';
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
  PlatformCustomerDetail,
  PlatformCustomerRow,
  PlatformPaginated,
} from './types';

function accountTone(status: string) {
  if (status === 'portal_verified') return 'ok' as const;
  if (status === 'portal_unverified') return 'warn' as const;
  return 'mute' as const;
}

export default function PlatformCustomersWorkspace() {
  const { platformCapabilities } = useRole();

  const canView = !!platformCapabilities?.can_view_ecosystem;

  const [search, setSearch] = useState('');
  const [accountFilter, setAccountFilter] = useState('');
  const [identityFilter, setIdentityFilter] = useState('');
  const [page, setPage] = useState(1);
  const [selectedId, setSelectedId] = useState<string | null>(null);

  const listQuery = useQuery<PlatformPaginated<PlatformCustomerRow>>({
    queryKey: ['platform-customers', search, accountFilter, identityFilter, page],
    queryFn: () =>
      apiClient.getPlatformCustomers({
        search: search || undefined,
        account_status: accountFilter || undefined,
        identity: identityFilter || undefined,
        page,
        per_page: 20,
      }),
    enabled: canView,
    retry: false,
  });

  const detailQuery = useQuery<PlatformCustomerDetail>({
    queryKey: ['platform-customer', selectedId],
    queryFn: () => apiClient.getPlatformCustomer(selectedId as string),
    enabled: !!selectedId,
    retry: false,
  });

  if (!canView) return <EcosystemForbidden module="Customers directory" />;

  const items = listQuery.data?.items ?? [];
  const meta = listQuery.data?.meta;
  const detail = detailQuery.data;

  return (
    <div className="space-y-6">
      <header className="flex flex-wrap items-start justify-between gap-4">
        <div>
          <div className="inline-flex items-center gap-2 px-3 py-1 rounded-full bg-brand/15 text-brand-ink text-xs font-semibold mb-2">
            <Users className="w-3.5 h-3.5" />
            <span>TYBUEL Ecosystem Directory</span>
          </div>
          <h1 className="font-display text-2xl sm:text-3xl font-bold text-ink">Customers</h1>
          <p className="text-sm text-ink-soft mt-1 max-w-3xl">
            Privacy-conscious portal directory. Contact details are always masked, private business
            notes are never exposed, and this module is read-only — no customer record can be edited
            or deleted from the platform workspace.
          </p>
        </div>
        <div className="inline-flex items-center gap-2 px-3 py-1.5 rounded-xl bg-panel border border-edge text-xs text-ink-soft">
          <Shield className="w-4 h-4 text-brand-ink" />
          <span>{meta ? `${meta.total} customer(s)` : 'Loading…'}</span>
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
              placeholder="Search name, email or phone…"
              className={`${inputClass} pl-9`}
            />
          </label>
          <select
            value={accountFilter}
            onChange={(e) => {
              setAccountFilter(e.target.value);
              setPage(1);
            }}
            className="px-3 py-2 rounded-xl bg-panel-2 border border-edge text-ink"
          >
            <option value="">All Portal States</option>
            <option value="portal">Has Portal Account</option>
            <option value="no_portal">No Portal Account</option>
          </select>
          <select
            value={identityFilter}
            onChange={(e) => {
              setIdentityFilter(e.target.value);
              setPage(1);
            }}
            className="px-3 py-2 rounded-xl bg-panel-2 border border-edge text-ink"
          >
            <option value="">All Identities</option>
            <option value="registered">Registered</option>
            <option value="guest">Guest</option>
          </select>
        </div>

        <div className="bg-panel border border-edge rounded-2xl overflow-hidden">
          {listQuery.isLoading ? (
            <LoadingRow label="Loading customers…" />
          ) : items.length === 0 ? (
            <EmptyRow label="No customers match the current filters." />
          ) : (
            <div className="divide-y divide-edge-soft">
              {items.map((c) => (
                <div
                  key={c.id}
                  className="p-4 flex flex-wrap items-start justify-between gap-4 text-xs"
                >
                  <div className="space-y-1.5 min-w-0">
                    <div className="flex flex-wrap items-center gap-2">
                      <span className="font-semibold text-ink text-sm">{c.name}</span>
                      <EcosystemBadge tone={accountTone(c.account_status)}>
                        {c.account_status.replace('_', ' ')}
                      </EcosystemBadge>
                      <EcosystemBadge tone={c.is_guest ? 'warn' : 'brand'}>
                        {c.is_guest ? 'guest' : 'registered'}
                      </EcosystemBadge>
                    </div>
                    <p className="text-ink-soft">
                      {c.email_masked ?? 'no email'}
                      {c.phone_masked && <> • {c.phone_masked}</>}
                    </p>
                    <p className="text-ink-soft">
                      Providers <span className="font-semibold text-ink">{c.providers_count}</span>{' '}
                      • Bookings <span className="font-semibold text-ink">{c.bookings_count}</span>
                    </p>
                  </div>

                  <button
                    type="button"
                    onClick={() => setSelectedId(c.id)}
                    className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-panel-2 border border-edge text-ink-soft hover:text-ink font-semibold cursor-pointer shrink-0"
                  >
                    <Eye className="w-3.5 h-3.5" />
                    <span>Details</span>
                  </button>
                </div>
              ))}
            </div>
          )}

          <PlatformPagination meta={meta} page={page} setPage={setPage} label="customer" />
        </div>
      </section>

      {selectedId && (
        <PlatformModal
          title={detail?.customer.name ?? 'Customer'}
          subtitle={detail ? (detail.customer.is_guest ? 'Guest identity' : 'Registered identity') : 'Loading…'}
          onClose={() => setSelectedId(null)}
          maxWidth="max-w-3xl"
        >
          {detailQuery.isLoading ? (
            <LoadingRow label="Loading customer detail…" />
          ) : !detail ? (
            <EmptyRow label="Customer not found." />
          ) : (
            <div className="space-y-4">
              <div className="bg-warn/10 border border-warn/30 rounded-xl p-3 text-[11px] text-warn">
                {detail.privacy_notice}
              </div>

              <DetailSection title="Identity">
                <KeyValue
                  label="Account status"
                  value={<EcosystemBadge tone={accountTone(detail.account_status)}>{detail.account_status.replace('_', ' ')}</EcosystemBadge>}
                />
                <KeyValue label="Email" value={detail.customer.email_masked ?? '—'} />
                <KeyValue label="Phone" value={detail.customer.phone_masked ?? '—'} />
                <KeyValue label="Registered" value={new Date(detail.customer.registered_at).toLocaleDateString()} />
                <KeyValue
                  label="Guest origin"
                  value={detail.customer.guest_provider_id ? `Guest of provider ${detail.customer.guest_provider_id}` : '—'}
                />
              </DetailSection>

              <DetailSection title="Portal Account">
                {detail.portal_account ? (
                  <>
                    <KeyValue label="Email" value={detail.portal_account.email_masked ?? '—'} />
                    <KeyValue
                      label="Verification"
                      value={
                        <span className="flex items-center justify-end gap-1.5">
                          <EcosystemBadge tone={detail.portal_account.email_verified ? 'ok' : 'warn'}>
                            email {detail.portal_account.email_verified ? 'verified' : 'unverified'}
                          </EcosystemBadge>
                          <EcosystemBadge tone={detail.portal_account.phone_verified ? 'ok' : 'mute'}>
                            phone {detail.portal_account.phone_verified ? 'verified' : 'unverified'}
                          </EcosystemBadge>
                        </span>
                      }
                    />
                  </>
                ) : (
                  <p className="text-ink-mute">No portal account is linked to this customer.</p>
                )}
              </DetailSection>

              <DetailSection title={`Provider Associations (${detail.providers_total})`}>
                {detail.providers.length === 0 ? (
                  <p className="text-ink-mute">No provider associations recorded.</p>
                ) : (
                  <div className="space-y-1.5">
                    {detail.providers.map((p) => (
                      <div key={p.id} className="flex items-center justify-between gap-2">
                        <span className="text-ink">{p.display_name}</span>
                        <span className="flex items-center gap-1.5">
                          <span className="text-ink-mute">{p.visits} visit(s)</span>
                          <EcosystemBadge tone={p.status === 'active' ? 'ok' : 'mute'}>{p.status}</EcosystemBadge>
                        </span>
                      </div>
                    ))}
                  </div>
                )}
              </DetailSection>

              <DetailSection title="Bookings">
                <KeyValue label="Total bookings" value={detail.bookings_count} />
              </DetailSection>
            </div>
          )}
        </PlatformModal>
      )}
    </div>
  );
}
