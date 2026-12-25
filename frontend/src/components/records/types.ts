/**
 * BRX — Business Records Experience (shared types).
 *
 * These mirror the read-only payloads produced by the backend RecordsService.
 * Nothing here is authoritative: every field is a projection of an existing
 * booking, service session, transaction, ledger entry or Media document.
 */

export type RecordKind = 'all' | 'booking' | 'financial' | 'service' | 'document';

/** A single row in any record list (unified feed or a typed list). */
export interface RecordRow {
  id: string;
  record_type: 'booking' | 'financial' | 'service';
  title: string;
  subtitle: string | null;
  status: string | null;
  occurred_at: string | null;
  amount: string | number | null;
  currency: string | null;
}

/** A supporting document row, sourced from the shared Media system. */
export interface RecordDocument {
  id: string;
  mime_type: string | null;
  size: number | null;
  alt_text: string | null;
  visibility: string | null;
  created_at: string | null;
}

export interface Paginated<T> {
  data: T[];
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
  from: number | null;
  to: number | null;
}

/** Normalised, reusable filter state for every compact record toolbar. */
export interface RecordFilterState {
  q: string;
  statuses: string[];
  types: string[];
  from: string;
  to: string;
  sort: string;
  direction: 'asc' | 'desc';
}

export const emptyRecordFilters: RecordFilterState = {
  q: '',
  statuses: [],
  types: [],
  from: '',
  to: '',
  sort: '',
  direction: 'desc',
};

export interface FilterOption {
  value: string;
  label: string;
}

/**
 * Convert the shared filter state into the query params the records
 * endpoints accept. `statusKey` lets each record type map its own
 * status field (booking status vs. session status vs. transaction type).
 */
export function recordParams(
  filters: RecordFilterState,
  mapping: { statusKey?: string; typeKey?: string; defaultSort?: string },
): Record<string, unknown> {
  const params: Record<string, unknown> = {};
  if (filters.q) params.q = filters.q;
  if (filters.statuses.length) params[mapping.statusKey ?? 'status'] = filters.statuses;
  if (filters.types.length && mapping.typeKey) params[mapping.typeKey] = filters.types;
  if (filters.from) params.from = filters.from;
  if (filters.to) params.to = filters.to;
  if (filters.sort && filters.sort !== mapping.defaultSort) {
    params.sort = filters.sort;
    params.direction = filters.direction;
  }
  return params;
}
