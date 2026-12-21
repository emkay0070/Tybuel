'use client';

import { useMemo, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { Eye, FileText, Search, ShieldCheck } from 'lucide-react';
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
  inputClass,
} from '../ecosystem/shared';
import type { AuditEvent } from './types';
import type { PlatformPaginated } from '../ecosystem/types';

const DOMAIN_OPTIONS = [
  { value: '', label: 'All domains' },
  { value: 'financial', label: 'Financial' },
  { value: 'ecosystem', label: 'Ecosystem' },
  { value: 'administrator', label: 'Administrators & permissions' },
  { value: 'settings', label: 'Platform settings' },
  { value: 'system_operation', label: 'System operations' },
];

const SENSITIVE_KEY_PATTERN =
  /password|secret|token|credential|private_key|api_key|authorization|cookie|ssn|card_number|cvv/i;

/**
 * Defence in depth: the server already strips credential material before it is
 * persisted, but the viewer must never render one either.
 */
function sanitizeValues(values: Record<string, unknown> | null | undefined) {
  if (!values) return null;

  const out: Record<string, unknown> = {};
  for (const [key, value] of Object.entries(values)) {
    out[key] = SENSITIVE_KEY_PATTERN.test(key) ? '[redacted]' : value;
  }
  return out;
}

function domainTone(domain: string) {
  if (domain === 'financial') return 'brand' as const;
  if (domain === 'administrator') return 'warn' as const;
  if (domain === 'system_operation') return 'bad' as const;
  return 'mute' as const;
}

function formatDate(value?: string | null) {
  return value ? new Date(value).toLocaleString() : '—';
}

export default function PlatformAuditLogsWorkspace() {
  const { platformCapabilities } = useRole();

  const canView = !!platformCapabilities?.can_view_audit_logs;

  const [domain, setDomain] = useState('');
  const [action, setAction] = useState('');
  const [search, setSearch] = useState('');
  const [from, setFrom] = useState('');
  const [to, setTo] = useState('');
  const [page, setPage] = useState(1);

  const [selected, setSelected] = useState<AuditEvent | null>(null);

  const query = useQuery<PlatformPaginated<AuditEvent>>({
    queryKey: ['platform-audit-logs', domain, action, search, from, to, page],
    queryFn: () =>
      apiClient.getPlatformAuditLogs({
        domain: domain || undefined,
        action: action || undefined,
        search: search || undefined,
        from: from || undefined,
        to: to || undefined,
        page,
        per_page: 25,
      }),
    enabled: canView,
    retry: false,
  });

  const actionOptions = useMemo(() => {
    const set = new Set<string>();
    (query.data?.items ?? []).forEach((item) => item.action && set.add(item.action));
    return Array.from(set).sort();
  }, [query.data]);

  if (!canView) return <EcosystemForbidden module="Audit Logs" />;

  const items = query.data?.items ?? [];
  const meta = query.data?.meta;
  const hasFilters = !!(domain || action || search || from || to);

  return (
    <div className="space-y-6">
      <header className="flex flex-wrap items-start justify-between gap-4">
        <div>
          <div className="inline-flex items-center gap-2 px-3 py-1 rounded-full bg-brand/15 text-brand-ink text-xs font-semibold mb-2">
            <ShieldCheck className="w-3.5 h-3.5" />
            <span>TYBUEL Platform Governance</span>
          </div>
          <h1 className="font-display text-2xl sm:text-3xl font-bold text-ink">Audit Logs</h1>
          <p className="text-sm text-ink-soft mt-1 max-w-3xl">
            Read-only, centralised audit trail across financial, ecosystem, administrator,
            permission, access, system-operation and configuration records. Events are immutable:
            there is no edit or delete capability anywhere in this surface.
          </p>
        </div>
        <div className="inline-flex items-center gap-2 px-3 py-1.5 rounded-xl bg-panel border border-edge text-xs text-ink-soft">
          <FileText className="w-4 h-4 text-brand-ink" />
          <span>{meta ? `${meta.total} events` : 'Loading…'}</span>
        </div>
      </header>

      <div className="rounded-xl p-3 flex items-center gap-2 text-xs bg-panel-2 border border-edge text-ink-soft">
        <ShieldCheck className="w-4 h-4 shrink-0 text-brand-ink" />
        <span>
          Credentials, tokens and secrets are never written to the audit log. If a legacy record
          contains a sensitive field it is redacted before display.
        </span>
      </div>

      <section className="bg-panel border border-edge rounded-2xl p-4 space-y-3">
        <div className="flex flex-wrap gap-3 text-xs">
          <label className="relative flex-1 min-w-56">
            <Search className="w-4 h-4 absolute left-3 top-1/2 -translate-y-1/2 text-ink-mute" />
            <input
              value={search}
              onChange={(e) => {
                setSearch(e.target.value);
                setPage(1);
              }}
              placeholder="Search subject, actor or action…"
              className={`${inputClass} pl-9`}
            />
          </label>

          <select
            value={domain}
            onChange={(e) => {
              setDomain(e.target.value);
              setPage(1);
            }}
            className="px-3 py-2 rounded-xl bg-panel-2 border border-edge text-ink"
          >
            {DOMAIN_OPTIONS.map((option) => (
              <option key={option.value} value={option.value}>
                {option.label}
              </option>
            ))}
          </select>

          <select
            value={action}
            onChange={(e) => {
              setAction(e.target.value);
              setPage(1);
            }}
            className="px-3 py-2 rounded-xl bg-panel-2 border border-edge text-ink"
          >
            <option value="">All actions</option>
            {actionOptions.map((option) => (
              <option key={option} value={option}>
                {option.replace(/_/g, ' ')}
              </option>
            ))}
          </select>

          <label className="flex items-center gap-2 text-ink-mute">
            <span>From</span>
            <input
              type="date"
              value={from}
              onChange={(e) => {
                setFrom(e.target.value);
                setPage(1);
              }}
              className="px-3 py-2 rounded-xl bg-panel-2 border border-edge text-ink"
            />
          </label>

          <label className="flex items-center gap-2 text-ink-mute">
            <span>To</span>
            <input
              type="date"
              value={to}
              onChange={(e) => {
                setTo(e.target.value);
                setPage(1);
              }}
              className="px-3 py-2 rounded-xl bg-panel-2 border border-edge text-ink"
            />
          </label>

          {hasFilters && (
            <button
              type="button"
              onClick={() => {
                setDomain('');
                setAction('');
                setSearch('');
                setFrom('');
                setTo('');
                setPage(1);
              }}
              className="px-3 py-2 rounded-xl bg-panel-2 border border-edge text-ink-soft hover:text-ink font-semibold cursor-pointer"
            >
              Clear
            </button>
          )}
        </div>

        {query.isError && (
          <ActionNotice kind="bad">
            The audit log could not be loaded. This surface is read-only — no mutation is possible.
          </ActionNotice>
        )}
      </section>

      <section className="bg-panel border border-edge rounded-2xl overflow-hidden">
        {query.isLoading ? (
          <LoadingRow label="Loading audit events…" />
        ) : items.length === 0 ? (
          <EmptyRow label="No audit events match the current filters." />
        ) : (
          <div className="divide-y divide-edge-soft">
            {items.map((event) => (
              <div
                key={`${event.domain}:${event.id}`}
                className="p-4 flex flex-wrap items-start justify-between gap-4 text-xs"
              >
                <div className="space-y-1.5 min-w-0">
                  <div className="flex flex-wrap items-center gap-2">
                    <EcosystemBadge tone={domainTone(event.domain)}>{event.domain}</EcosystemBadge>
                    <span className="font-semibold text-ink text-sm">
                      {event.action.replace(/_/g, ' ')}
                    </span>
                    <span className="text-ink-soft">
                      {event.subject_type ?? 'record'}
                      {event.subject_label ? ` • ${event.subject_label}` : ''}
                    </span>
                  </div>
                  <p className="text-ink-soft">
                    by <span className="text-ink">{event.actor_email ?? 'system'}</span> •{' '}
                    {formatDate(event.occurred_at)} • source {event.source}
                  </p>
                  {event.reason && <p className="text-ink-mute">Reason: {event.reason}</p>}
                </div>

                <button
                  type="button"
                  onClick={() => setSelected(event)}
                  className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-panel-2 border border-edge text-ink-soft hover:text-ink font-semibold cursor-pointer shrink-0"
                >
                  <Eye className="w-3.5 h-3.5" />
                  <span>Detail</span>
                </button>
              </div>
            ))}
          </div>
        )}

        <PlatformPagination meta={meta} page={page} setPage={setPage} label="event" />
      </section>

      {selected && (
        <PlatformModal
          title={selected.action.replace(/_/g, ' ')}
          subtitle={`${selected.domain} • ${formatDate(selected.occurred_at)}`}
          onClose={() => setSelected(null)}
          maxWidth="max-w-3xl"
        >
          <DetailSection title="Record">
            <KeyValue label="Domain" value={selected.domain} />
            <KeyValue label="Action" value={<span className="font-mono">{selected.action}</span>} />
            <KeyValue label="Subject type" value={selected.subject_type ?? '—'} />
            <KeyValue label="Subject ID" value={<span className="font-mono">{selected.subject_id ?? '—'}</span>} />
            <KeyValue label="Subject" value={selected.subject_label ?? '—'} />
            <KeyValue label="Actor" value={selected.actor_email ?? 'system'} />
            <KeyValue label="Occurred" value={formatDate(selected.occurred_at)} />
            <KeyValue label="Source" value={selected.source} />
            <KeyValue label="Reason" value={selected.reason ?? '—'} />
          </DetailSection>

          <DetailSection title="Recorded values (read-only)">
            {(() => {
              const previous = sanitizeValues(selected.previous_values);
              const next = sanitizeValues(selected.new_values);

              if (!previous && !next) {
                return <p className="text-ink-mute">No field-level values were recorded.</p>;
              }

              return (
                <div className="space-y-3">
                  {previous && (
                    <div>
                      <p className="text-ink-mute uppercase tracking-wider text-[10px] font-semibold mb-1">
                        Previous
                      </p>
                      <pre className="whitespace-pre-wrap break-all font-mono text-[11px] text-ink-soft bg-panel-2 border border-edge-soft rounded-lg p-2 max-h-56 overflow-y-auto">
                        {JSON.stringify(previous, null, 2)}
                      </pre>
                    </div>
                  )}
                  {next && (
                    <div>
                      <p className="text-ink-mute uppercase tracking-wider text-[10px] font-semibold mb-1">
                        New
                      </p>
                      <pre className="whitespace-pre-wrap break-all font-mono text-[11px] text-ink-soft bg-panel-2 border border-edge-soft rounded-lg p-2 max-h-56 overflow-y-auto">
                        {JSON.stringify(next, null, 2)}
                      </pre>
                    </div>
                  )}
                </div>
              );
            })()}
          </DetailSection>

          <div className="bg-panel-2 border border-edge-soft rounded-xl p-3 text-[11px] text-ink-mute">
            This surface is strictly read-only. Audit events cannot be edited or deleted, and no
            credential material is ever persisted or displayed here.
          </div>
        </PlatformModal>
      )}
    </div>
  );
}
