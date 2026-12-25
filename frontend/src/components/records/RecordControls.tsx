'use client';

import { useSyncExternalStore, useState, type ReactNode } from 'react';
import { ArrowUpDown, CalendarDays, Check, Search, SlidersHorizontal, X } from 'lucide-react';
import { SearchInput } from '@/components/ui/search-input';
import { WorkspaceSheet } from '@/components/ui/WorkspaceSheets';
import { cn } from '@/lib/utils';
import type { FilterOption, RecordFilterState } from './types';

const iconBtn =
  'grid size-10 shrink-0 place-items-center rounded-xl text-ink-soft transition-colors hover:bg-panel-2 hover:text-ink focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand';

const field =
  'optical-clear min-h-10 w-full rounded-xl border border-edge px-3 text-sm text-ink focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand';

function subscribe(fn: () => void) {
  const media = window.matchMedia('(max-width: 767px)');
  media.addEventListener('change', fn);
  return () => media.removeEventListener('change', fn);
}
const isCompact = () => window.matchMedia('(max-width: 767px)').matches;

type Panel = 'filter' | 'sort' | 'date' | null;

export interface RecordControlsProps {
  value: RecordFilterState;
  onChange: (next: RecordFilterState) => void;
  statusOptions?: FilterOption[];
  typeOptions?: FilterOption[];
  sortOptions?: FilterOption[];
  defaultSort?: string;
  placeholder?: string;
  /** Label announced on the search field, e.g. "Search booking records". */
  searchLabel?: string;
}

/**
 * Shared compact record controls.
 *
 * Icon-triggered expandable search, a filter popover on desktop / bottom sheet
 * on mobile, removable active-filter chips and compact sort / date-range
 * controls. Closing a control never clears the active search or filters — the
 * state lives in the parent so it survives control close and re-open.
 */
export function RecordControls({
  value,
  onChange,
  statusOptions = [],
  typeOptions = [],
  sortOptions = [],
  defaultSort = '',
  placeholder = 'Search records',
  searchLabel = 'Search records',
}: RecordControlsProps) {
  const compact = useSyncExternalStore(subscribe, isCompact, () => false);
  const [searchOpen, setSearchOpen] = useState(false);
  const [panel, setPanel] = useState<Panel>(null);
  const [sheet, setSheet] = useState(false);

  const set = (patch: Partial<RecordFilterState>) => onChange({ ...value, ...patch });
  const toggleIn = (key: 'statuses' | 'types', option: string) => {
    const next = value[key].includes(option)
      ? value[key].filter((v) => v !== option)
      : [...value[key], option];
    set({ [key]: next } as Partial<RecordFilterState>);
  };

  const labelFor = (options: FilterOption[], v: string) =>
    options.find((o) => o.value === v)?.label ?? v.replaceAll('_', ' ');

  const activeCount =
    value.statuses.length + value.types.length + (value.from ? 1 : 0) + (value.to ? 1 : 0);

  const chips: { key: string; label: string; clear: () => void }[] = [];
  if (value.q) chips.push({ key: 'q', label: `“${value.q}”`, clear: () => set({ q: '' }) });
  value.statuses.forEach((s) =>
    chips.push({ key: 's:' + s, label: labelFor(statusOptions, s), clear: () => toggleIn('statuses', s) }),
  );
  value.types.forEach((t) =>
    chips.push({ key: 't:' + t, label: labelFor(typeOptions, t), clear: () => toggleIn('types', t) }),
  );
  if (value.from) chips.push({ key: 'from', label: `From ${value.from}`, clear: () => set({ from: '' }) });
  if (value.to) chips.push({ key: 'to', label: `To ${value.to}`, clear: () => set({ to: '' }) });
  const dirty = activeCount > 0 || !!value.q;

  const openPanel = (next: Panel) => {
    if (compact) {
      setSheet(true);
      return;
    }
    setPanel((current) => (current === next ? null : next));
  };

  const sortLabel = labelFor(sortOptions, value.sort || defaultSort);
  const directionLabel = value.direction === 'asc' ? 'Ascending' : 'Descending';

  const filterBody = (
    <div className="space-y-4">
      {statusOptions.length > 0 && (
        <fieldset>
          <legend className="mb-2 text-xs font-semibold uppercase tracking-wide text-ink-mute">Status</legend>
          <div className="flex flex-wrap gap-1.5">
            {statusOptions.map((option) => (
              <button
                key={option.value}
                type="button"
                aria-pressed={value.statuses.includes(option.value)}
                onClick={() => toggleIn('statuses', option.value)}
                className={cn(
                  'inline-flex min-h-9 items-center gap-1.5 rounded-full border px-3 text-sm transition-colors',
                  value.statuses.includes(option.value)
                    ? 'border-brand/40 bg-brand/15 font-semibold text-brand-ink'
                    : 'border-edge text-ink-soft hover:text-ink',
                )}
              >
                {value.statuses.includes(option.value) && <Check size={13} aria-hidden />}
                {option.label}
              </button>
            ))}
          </div>
        </fieldset>
      )}
      {typeOptions.length > 0 && (
        <fieldset>
          <legend className="mb-2 text-xs font-semibold uppercase tracking-wide text-ink-mute">
            {typeOptions.length && statusOptions.length ? 'Type' : 'Filter'}
          </legend>
          <div className="flex flex-wrap gap-1.5">
            {typeOptions.map((option) => (
              <button
                key={option.value}
                type="button"
                aria-pressed={value.types.includes(option.value)}
                onClick={() => toggleIn('types', option.value)}
                className={cn(
                  'inline-flex min-h-9 items-center gap-1.5 rounded-full border px-3 text-sm transition-colors',
                  value.types.includes(option.value)
                    ? 'border-brand/40 bg-brand/15 font-semibold text-brand-ink'
                    : 'border-edge text-ink-soft hover:text-ink',
                )}
              >
                {value.types.includes(option.value) && <Check size={13} aria-hidden />}
                {option.label}
              </button>
            ))}
          </div>
        </fieldset>
      )}
    </div>
  );

  const sortBody = (
    <div className="space-y-3">
      {sortOptions.length > 0 && (
        <label className="block space-y-1.5">
          <span className="text-xs font-semibold uppercase tracking-wide text-ink-mute">Sort by</span>
          <select className={field} value={value.sort || defaultSort} onChange={(e) => set({ sort: e.target.value })}>
            {sortOptions.map((o) => (
              <option key={o.value} value={o.value}>
                {o.label}
              </option>
            ))}
          </select>
        </label>
      )}
      <label className="block space-y-1.5">
        <span className="text-xs font-semibold uppercase tracking-wide text-ink-mute">Direction</span>
        <select
          className={field}
          value={value.direction}
          onChange={(e) => set({ direction: e.target.value as RecordFilterState['direction'] })}
        >
          <option value="desc">Descending</option>
          <option value="asc">Ascending</option>
        </select>
      </label>
    </div>
  );

  const dateBody = (
    <div className="grid grid-cols-2 gap-3">
      <label className="space-y-1.5">
        <span className="text-xs font-semibold uppercase tracking-wide text-ink-mute">From</span>
        <input type="date" className={field} value={value.from} max={value.to || undefined} onChange={(e) => set({ from: e.target.value })} />
      </label>
      <label className="space-y-1.5">
        <span className="text-xs font-semibold uppercase tracking-wide text-ink-mute">To</span>
        <input type="date" className={field} value={value.to} min={value.from || undefined} onChange={(e) => set({ to: e.target.value })} />
      </label>
    </div>
  );

  const popover = (title: string, body: ReactNode) => (
    <div
      role="dialog"
      aria-label={title}
      className="spatial-dialog absolute right-0 top-full z-30 mt-2 w-72 max-w-[calc(100vw-2rem)] rounded-2xl p-4 text-ink"
    >
      {body}
    </div>
  );

  return (
    <div className="relative">
      <div className="flex flex-wrap items-center gap-1.5">
        {searchOpen ? (
          <div className="flex min-w-0 flex-1 items-center gap-1">
            <SearchInput
              autoFocus
              value={value.q}
              onValueChange={(q) => set({ q })}
              placeholder={placeholder}
              aria-label={searchLabel}
              className="min-w-0 flex-1 sm:max-w-xs"
            />
            <button type="button" aria-label="Close search" className={iconBtn} onClick={() => setSearchOpen(false)}>
              <X size={16} />
            </button>
          </div>
        ) : (
          <button type="button" aria-label={searchLabel} className={cn(iconBtn, value.q && 'text-brand-ink')} onClick={() => setSearchOpen(true)}>
            <Search size={17} />
          </button>
        )}

        <button
          type="button"
          aria-label="Filters"
          aria-expanded={panel === 'filter' || sheet}
          className={cn(iconBtn, 'relative', activeCount > 0 && 'text-brand-ink')}
          onClick={() => openPanel('filter')}
        >
          <SlidersHorizontal size={17} />
          {activeCount > 0 && (
            <span className="absolute -right-0.5 -top-0.5 grid size-4 place-items-center rounded-full bg-brand text-[10px] font-bold text-on-brand">
              {activeCount}
            </span>
          )}
        </button>

        <button
          type="button"
          aria-label={`Sort, currently ${sortLabel} ${directionLabel}`}
          aria-expanded={panel === 'sort' || sheet}
          className={cn(iconBtn, sortOptions.length === 0 && 'hidden')}
          onClick={() => openPanel('sort')}
        >
          <ArrowUpDown size={16} />
        </button>

        <button
          type="button"
          aria-label="Date range"
          aria-expanded={panel === 'date' || sheet}
          className={cn(iconBtn, (value.from || value.to) && 'text-brand-ink')}
          onClick={() => openPanel('date')}
        >
          <CalendarDays size={17} />
        </button>

        {dirty && (
          <button
            type="button"
            className="min-h-10 rounded-xl px-2 text-sm font-semibold text-brand-ink hover:underline"
            onClick={() => onChange({ ...value, q: '', statuses: [], types: [], from: '', to: '' })}
          >
            Clear
          </button>
        )}
      </div>

      {chips.length > 0 && (
        <div className="mt-2 flex flex-wrap gap-1.5">
          {chips.map((chip) => (
            <button
              key={chip.key}
              type="button"
              onClick={chip.clear}
              className="inline-flex min-h-8 items-center gap-1.5 rounded-full border border-edge bg-panel-2 px-2.5 text-xs font-medium text-ink"
            >
              {chip.label}
              <X size={12} className="text-ink-soft" aria-hidden />
              <span className="sr-only">Remove filter</span>
            </button>
          ))}
        </div>
      )}

      {!compact && panel === 'filter' && popover('Filters', filterBody)}
      {!compact && panel === 'sort' && popover('Sort', sortBody)}
      {!compact && panel === 'date' && popover('Date range', dateBody)}

      {compact && sheet && (
        <WorkspaceSheet
          title="Search and filters"
          close={() => setSheet(false)}
          footer={
            <div className="flex gap-2">
              <button
                type="button"
                className="min-h-12 flex-1 rounded-2xl bg-panel-2 px-4 text-sm font-semibold text-ink"
                onClick={() => onChange({ ...value, q: '', statuses: [], types: [], from: '', to: '', sort: defaultSort, direction: 'desc' })}
              >
                Reset
              </button>
              <button
                type="button"
                className="min-h-12 flex-1 rounded-2xl bg-brand px-4 text-sm font-semibold text-on-brand"
                onClick={() => setSheet(false)}
              >
                Show records
              </button>
            </div>
          }
        >
          <div className="space-y-5">
            <SearchInput value={value.q} onValueChange={(q) => set({ q })} placeholder={placeholder} aria-label={searchLabel} />
            {filterBody}
            {sortBody}
            {dateBody}
          </div>
        </WorkspaceSheet>
      )}
    </div>
  );
}
