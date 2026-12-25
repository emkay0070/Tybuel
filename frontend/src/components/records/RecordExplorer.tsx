'use client';

import { useEffect, useMemo, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { ChevronLeft, ChevronRight, FileText, Inbox } from 'lucide-react';
import { apiClient } from '@/lib/api-client';
import { formatCurrency } from '@/lib/currency';
import { Badge } from '@/components/ui/badge';
import { cn } from '@/lib/utils';
import { RecordControls } from './RecordControls';
import {
  emptyRecordFilters,
  recordParams,
  type FilterOption,
  type Paginated,
  type RecordDocument,
  type RecordFilterState,
  type RecordKind,
  type RecordRow,
} from './types';

const BOOKING_STATUSES: FilterOption[] = [
  { value: 'pending', label: 'Pending' },
  { value: 'confirmed', label: 'Confirmed' },
  { value: 'completed', label: 'Completed' },
  { value: 'cancelled', label: 'Cancelled' },
  { value: 'no_show', label: 'No-show' },
  { value: 'in_progress', label: 'In service' },
];

const SESSION_STATUSES: FilterOption[] = [
  { value: 'scheduled', label: 'Scheduled' },
  { value: 'in_progress', label: 'In progress' },
  { value: 'completed', label: 'Completed' },
  { value: 'cancelled', label: 'Cancelled' },
];

const TRANSACTION_TYPES: FilterOption[] = [
  { value: 'payment', label: 'Payment' },
  { value: 'advance', label: 'Advance' },
  { value: 'refund', label: 'Refund' },
  { value: 'reversal', label: 'Reversal' },
  { value: 'adjustment', label: 'Adjustment' },
];

const TRANSACTION_STATUSES: FilterOption[] = [
  { value: 'pending', label: 'Pending' },
  { value: 'completed', label: 'Completed' },
  { value: 'failed', label: 'Failed' },
  { value: 'reversed', label: 'Reversed' },
  { value: 'refunded', label: 'Refunded' },
];

const RECORD_TYPES: FilterOption[] = [
  { value: 'booking', label: 'Booking' },
  { value: 'financial', label: 'Financial' },
  { value: 'service', label: 'Service' },
];

const BOOKING_SORTS: FilterOption[] = [
  { value: 'date', label: 'Appointment date' },
  { value: 'created_at', label: 'Created' },
  { value: 'updated_at', label: 'Last updated' },
  { value: 'status', label: 'Status' },
];

type Config = {
  statuses: FilterOption[];
  types: FilterOption[];
  sorts: FilterOption[];
  defaultSort: string;
  mapping: { statusKey?: string; typeKey?: string; defaultSort?: string };
  placeholder: string;
};

const CONFIG: Record<Exclude<RecordKind, 'document'>, Config> = {
  all: {
    statuses: [...BOOKING_STATUSES, ...TRANSACTION_STATUSES.filter((s) => !BOOKING_STATUSES.some((b) => b.value === s.value))],
    types: RECORD_TYPES,
    sorts: [],
    defaultSort: '',
    mapping: { statusKey: 'status', typeKey: 'record_type' },
    placeholder: 'Search all records',
  },
  booking: {
    statuses: BOOKING_STATUSES,
    types: SESSION_STATUSES,
    sorts: BOOKING_SORTS,
    defaultSort: 'date',
    mapping: { statusKey: 'status', typeKey: 'session_status', defaultSort: 'date' },
    placeholder: 'Search bookings',
  },
  financial: {
    statuses: TRANSACTION_STATUSES,
    types: TRANSACTION_TYPES,
    sorts: [],
    defaultSort: '',
    mapping: { statusKey: 'status', typeKey: 'txn_type' },
    placeholder: 'Search financial records',
  },
  service: {
    statuses: SESSION_STATUSES,
    types: [],
    sorts: [],
    defaultSort: '',
    mapping: { statusKey: 'session_status' },
    placeholder: 'Search service records',
  },
};

function badgeVariant(status: string | null): 'success' | 'warning' | 'danger' | 'default' {
  switch ((status ?? '').toLowerCase()) {
    case 'completed':
    case 'paid':
    case 'resolved':
      return 'success';
    case 'cancelled':
    case 'no_show':
    case 'failed':
    case 'reversed':
    case 'refunded':
      return 'danger';
    case 'pending':
    case 'pending_payment':
    case 'scheduled':
    case 'in_progress':
    case 'needs_resolution':
      return 'warning';
    default:
      return 'default';
  }
}

function relative(iso: string | null): string {
  if (!iso) return '—';
  const date = new Date(iso);
  if (Number.isNaN(date.getTime())) return '—';
  return date.toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' });
}

function kindFor(row: RecordRow): RecordKind {
  return row.record_type;
}

export interface RecordExplorerProps {
  kind: RecordKind;
  enabled?: boolean;
  onOpen?: (kind: RecordKind, id: string) => void;
  /** Base path used to link supporting documents to the Media library. */
  documentsBase?: string;
}

/** Keystroke-to-request debounce: the input stays immediate, the request waits. */
const SEARCH_DEBOUNCE_MS = 300;

/**
 * Shared record list experience used by Bookings, Payments and the central
 * Records workspace. One component, one set of compact controls, server-side
 * pagination — never loads a whole dataset or polls in the background.
 */
export function RecordExplorer({ kind, enabled = true, onOpen, documentsBase }: RecordExplorerProps) {
  const [filters, setFilters] = useState<RecordFilterState>(emptyRecordFilters);
  // Live search text is kept separate from the committed filters so typing feels
  // instant while server requests are debounced: `search` renders in the input,
  // `filters.q` is the value that reaches the query key and the endpoint.
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);

  // Debounce the committed search term so a burst of keystrokes produces a
  // single server-side request. Clearing a search (search === '') likewise waits
  // for the debounce, unless another control commits it first.
  useEffect(() => {
    if (search === filters.q) return;
    const timer = setTimeout(() => {
      setFilters((current) => ({ ...current, q: search }));
      setPage(1);
    }, SEARCH_DEBOUNCE_MS);
    return () => clearTimeout(timer);
  }, [search, filters.q]);

  // A filter change always returns to the first page (kept out of an effect to
  // avoid a cascading render; the page reset accompanies the filter update).
  // Committing folds in the live search text so an in-flight keystroke is never
  // dropped when a non-search control is used.
  const updateFilters = (next: RecordFilterState) => {
    setFilters(next);
    setSearch(next.q);
    setPage(1);
  };

  const config = kind === 'document' ? null : CONFIG[kind];

  // The controls render the live (immediate) search text; only `filters` drives
  // the debounced server request.
  const controlsValue = useMemo<RecordFilterState>(
    () => ({ ...filters, q: search }),
    [filters, search],
  );

  const params = useMemo(() => {
    if (!config) return { page };
    return { ...recordParams(filters, config.mapping), page, per_page: 25 };
  }, [config, filters, page]);

  const query = useQuery({
    queryKey: ['records', kind, params],
    enabled,
    queryFn: async () => {
      const data = await (kind === 'all'
        ? apiClient.getRecords(params)
        : kind === 'booking'
          ? apiClient.getRecordBookings(params)
          : kind === 'financial'
            ? apiClient.getFinancialRecords(params)
            : kind === 'service'
              ? apiClient.getServiceRecords(params)
              : apiClient.getRecordDocuments(params));
      return data as Paginated<RecordRow | RecordDocument>;
    },
  });

  const rows = query.data?.data ?? [];
  const lastPage = query.data?.last_page ?? 1;
  const total = query.data?.total ?? 0;

  return (
    <div className="min-w-0 space-y-3">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <RecordControls
          value={controlsValue}
          onChange={updateFilters}
          statusOptions={config?.statuses}
          typeOptions={config?.types}
          sortOptions={config?.sorts}
          defaultSort={config?.defaultSort}
          placeholder={config?.placeholder ?? 'Search documents'}
          searchLabel={config?.placeholder ?? 'Search documents'}
        />
        <span className="text-xs text-ink-soft" aria-live="polite">
          {query.isLoading ? 'Loading…' : `${total} ${total === 1 ? 'record' : 'records'}`}
        </span>
      </div>

      {query.isError ? (
        <p role="alert" className="rounded-2xl bg-panel p-5 text-sm">
          Records unavailable.{' '}
          <button className="underline" onClick={() => query.refetch()}>
            Retry
          </button>
        </p>
      ) : query.isLoading ? (
        <ul className="space-y-2" aria-busy="true">
          {Array.from({ length: 5 }).map((_, i) => (
            <li key={i} className="h-16 animate-pulse rounded-2xl bg-panel" />
          ))}
        </ul>
      ) : rows.length === 0 ? (
        <div className="grid place-items-center gap-2 rounded-2xl bg-panel px-5 py-10 text-center">
          <Inbox className="text-ink-soft" size={26} />
          <p className="text-sm text-ink-soft">No records match these filters.</p>
        </div>
      ) : kind === 'document' ? (
        <ul className="divide-y divide-edge-soft overflow-hidden rounded-2xl bg-panel">
          {(rows as RecordDocument[]).map((doc) => (
            <li key={doc.id}>
              <a
                href={documentsBase ? `${documentsBase}` : undefined}
                className="flex min-h-14 items-center gap-3 px-4 py-3 hover:bg-panel-2"
              >
                <FileText className="shrink-0 text-brand-ink" size={18} />
                <span className="min-w-0 flex-1">
                  <strong className="block truncate text-sm font-medium">{doc.alt_text || doc.mime_type || 'Document'}</strong>
                  <span className="text-xs text-ink-soft">
                    {doc.visibility ? doc.visibility + ' · ' : ''}
                    {relative(doc.created_at)}
                  </span>
                </span>
              </a>
            </li>
          ))}
        </ul>
      ) : (
        <ul className="divide-y divide-edge-soft overflow-hidden rounded-2xl bg-panel">
          {(rows as RecordRow[]).map((row) => (
            <li key={`${row.record_type}:${row.id}`}>
              <button
                type="button"
                onClick={() => onOpen?.(kindFor(row), row.id)}
                className="flex w-full min-h-16 items-center gap-3 px-4 py-3 text-left transition-colors hover:bg-panel-2"
              >
                <span className="min-w-0 flex-1">
                  <strong className="block truncate text-sm font-semibold text-ink">{row.title || 'Untitled record'}</strong>
                  <span className="block truncate text-xs text-ink-soft">
                    {[row.subtitle, relative(row.occurred_at)].filter(Boolean).join(' · ')}
                  </span>
                </span>
                {kind === 'all' && (
                  <Badge variant="outline" className="hidden capitalize sm:inline-flex">
                    {row.record_type}
                  </Badge>
                )}
                {row.amount != null && (
                  <span className="shrink-0 text-sm font-semibold tabular-nums">
                    {formatCurrency(row.amount, row.currency || undefined)}
                  </span>
                )}
                {row.status && (
                  <Badge variant={badgeVariant(row.status)} className="shrink-0 capitalize">
                    {row.status.replaceAll('_', ' ')}
                  </Badge>
                )}
              </button>
            </li>
          ))}
        </ul>
      )}

      {lastPage > 1 && (
        <div className="flex items-center justify-between gap-2">
          <button
            type="button"
            disabled={page <= 1}
            onClick={() => setPage((p) => Math.max(1, p - 1))}
            className={cn(
              'inline-flex min-h-10 items-center gap-1 rounded-xl border border-edge px-3 text-sm font-medium disabled:opacity-40',
            )}
          >
            <ChevronLeft size={16} /> Previous
          </button>
          <span className="text-xs text-ink-soft">
            Page {query.data?.current_page ?? page} of {lastPage}
          </span>
          <button
            type="button"
            disabled={page >= lastPage}
            onClick={() => setPage((p) => Math.min(lastPage, p + 1))}
            className="inline-flex min-h-10 items-center gap-1 rounded-xl border border-edge px-3 text-sm font-medium disabled:opacity-40"
          >
            Next <ChevronRight size={16} />
          </button>
        </div>
      )}
    </div>
  );
}
