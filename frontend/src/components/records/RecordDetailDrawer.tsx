'use client';

import { useQuery } from '@tanstack/react-query';
import type { ReactNode } from 'react';
import { ArrowUpRight, Clock, FileText, ReceiptText, Scissors, Wallet } from 'lucide-react';
import { apiClient } from '@/lib/api-client';
import { formatCurrency } from '@/lib/currency';
import { Badge } from '@/components/ui/badge';
import { Drawer, DrawerBody, DrawerContent, DrawerDescription, DrawerHeader, DrawerTitle } from '@/components/ui/drawer';

export type DetailKind = 'booking' | 'financial' | 'service';

interface Obligations {
  currency?: string | null;
  total?: number | null;
  paid?: number | null;
  remaining?: number | null;
  advance?: number | null;
  due?: number | null;
  not_due?: number | null;
  payment?: string | null;
  status?: string | null;
}

interface TxnRow {
  id: string;
  type?: string | null;
  status?: string | null;
  currency?: string | null;
  gross_amount?: string | number | null;
  net_amount?: string | number | null;
  gateway_fee?: string | number | null;
  platform_fee?: string | number | null;
  tax_amount?: string | number | null;
  reference?: string | null;
  booking_id?: string | null;
  paid_at?: string | null;
  created_at?: string | null;
}

interface LedgerData {
  entries?: {
    id: string;
    direction?: string | null;
    amount?: string | number | null;
    account_type?: string | null;
    description?: string | null;
    at?: string | null;
  }[];
  recognized_revenue?: number;
  unapplied_advances?: number;
}

interface TimelineEvent {
  id: string;
  type?: string | null;
  title?: string | null;
  description?: string | null;
  actor_type?: string | null;
  at?: string | null;
}

interface ExecutionLine {
  id: string;
  service?: { id?: string | null; name?: string | null; duration?: number | null } | null;
  session_status?: string | null;
  start_time?: string | null;
  end_time?: string | null;
  started_at?: string | null;
  actual_end_at?: string | null;
  cancelled_at?: string | null;
  started_by?: string | null;
  completed_by?: string | null;
}

interface DocRow {
  id: string;
  mime_type?: string | null;
  size?: number | null;
  alt_text?: string | null;
  visibility?: string | null;
  created_at?: string | null;
}

interface BookingOverview {
  id?: string;
  status?: string | null;
  operational_state?: string | null;
  notes?: string | null;
  payment_status?: string | null;
  amount_paid?: string | number | null;
  amount_due?: string | number | null;
  amount_remaining?: string | number | null;
  customer?: { name?: string | null; phone?: string | null; email?: string | null } | null;
  service?: { name?: string | null; duration?: number | null } | null;
  staff?: { name?: string | null } | null;
  specialist?: { name?: string | null } | null;
  location?: { name?: string | null } | null;
  provider?: { name?: string | null } | null;
  scheduled?: { date?: string | null; start_time?: string | null; end_time?: string | null; timezone?: string | null } | null;
}

interface BookingRecord {
  record_type: 'booking';
  id: string;
  overview?: BookingOverview;
  reservation?: {
    scheduled?: { date?: string | null; start_time?: string | null };
    created_at?: string | null;
    cancelled_at?: string | null;
    cancelled_by?: string | null;
    rescheduled_from?: { id?: string; date?: string | null; time?: string | null; status?: string | null } | null;
    rescheduled_to?: { id?: string; date?: string | null; time?: string | null; status?: string | null } | null;
  };
  service_execution?: ExecutionLine[];
  delivery?: { state?: string; partial?: boolean; total_lines?: number; delivered_lines?: number; cancelled_lines?: number };
  timeline?: TimelineEvent[];
  financial?: { obligations?: Obligations; transactions?: TxnRow[]; refunds_total?: number; ledger?: LedgerData };
  documents?: DocRow[];
  actions?: { needs_resolution?: boolean; resolution?: { id?: string; outcome?: string | null; reason_code?: string | null } | null };
}

interface FinancialRecord {
  record_type: 'financial';
  id: string;
  transaction?: TxnRow;
  booking?: BookingOverview | null;
  booking_id?: string | null;
  customer?: { id?: string; name?: string | null; phone?: string | null } | null;
  payment_method?: { id?: string; display_name?: string | null } | null;
  obligations?: Obligations | null;
  related_transactions?: TxnRow[];
  ledger?: LedgerData;
  documents?: DocRow[];
}

interface ServiceRecord {
  record_type: 'service';
  id: string;
  service?: { id?: string | null; name?: string | null; duration?: number | null } | null;
  session_status?: string | null;
  start_time?: string | null;
  end_time?: string | null;
  started_at?: string | null;
  actual_end_at?: string | null;
  cancelled_at?: string | null;
  booking?: BookingOverview | null;
  booking_id?: string | null;
}

const surface = 'rounded-2xl bg-panel p-4';

function when(iso?: string | null): string {
  if (!iso) return '—';
  const date = new Date(iso);
  return Number.isNaN(date.getTime())
    ? iso
    : date.toLocaleString('en-GB', { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' });
}

function Field({ label, children }: { label: string; children: ReactNode }) {
  return (
    <div className="flex items-baseline justify-between gap-3 py-1.5">
      <dt className="shrink-0 text-xs text-ink-soft">{label}</dt>
      <dd className="min-w-0 text-right text-sm font-medium text-ink">{children}</dd>
    </div>
  );
}

function statusBadge(status?: string | null) {
  if (!status) return null;
  const variant = ['completed', 'paid', 'resolved'].includes(status)
    ? 'success'
    : ['cancelled', 'no_show', 'failed', 'reversed', 'refunded'].includes(status)
      ? 'danger'
      : 'warning';
  return (
    <Badge variant={variant} className="capitalize">
      {status.replaceAll('_', ' ')}
    </Badge>
  );
}

function Ledger({ ledger }: { ledger?: LedgerData }) {
  if (!ledger) return null;
  return (
    <section className={surface}>
      <h3 className="mb-3 flex items-center gap-2 font-display text-sm font-semibold">
        <Wallet size={16} className="text-brand-ink" /> Recognised ledger position
      </h3>
      <dl className="divide-y divide-edge-soft">
        <Field label="Recognised revenue">{formatCurrency(ledger.recognized_revenue ?? 0)}</Field>
        <Field label="Unapplied advances">{formatCurrency(ledger.unapplied_advances ?? 0)}</Field>
      </dl>
      {!!ledger.entries?.length && (
        <ul className="mt-3 space-y-1 border-t border-edge-soft pt-3 text-xs">
          {ledger.entries.map((entry) => (
            <li key={entry.id} className="flex items-center justify-between gap-2">
              <span className="min-w-0 truncate text-ink-soft">
                {entry.account_type?.replaceAll('_', ' ')} · {entry.direction}
              </span>
              <span className="shrink-0 tabular-nums">{formatCurrency(entry.amount ?? 0)}</span>
            </li>
          ))}
        </ul>
      )}
    </section>
  );
}

function ObligationsCard({ obligations }: { obligations?: Obligations | null }) {
  if (!obligations) return null;
  return (
    <section className={surface}>
      <h3 className="mb-3 flex items-center gap-2 font-display text-sm font-semibold">
        <ReceiptText size={16} className="text-brand-ink" /> Financial position
      </h3>
      <dl className="divide-y divide-edge-soft">
        <Field label="Booking value">{formatCurrency(obligations.total ?? 0, obligations.currency || undefined)}</Field>
        <Field label="Cash received">{formatCurrency(obligations.paid ?? 0, obligations.currency || undefined)}</Field>
        <Field label="Outstanding due">{formatCurrency(obligations.due ?? 0, obligations.currency || undefined)}</Field>
        <Field label="Remaining (not yet due)">{formatCurrency(obligations.not_due ?? 0, obligations.currency || undefined)}</Field>
        <Field label="Advances outstanding">{formatCurrency(obligations.advance ?? 0, obligations.currency || undefined)}</Field>
        <Field label="Payment status">{obligations.payment ?? obligations.status ?? 'review'}</Field>
      </dl>
    </section>
  );
}

function TransactionList({ rows, title }: { rows?: TxnRow[]; title: string }) {
  if (!rows?.length) return null;
  return (
    <section className={surface}>
      <h3 className="mb-3 font-display text-sm font-semibold">{title}</h3>
      <ul className="space-y-2">
        {rows.map((t) => (
          <li key={t.id} className="flex items-center justify-between gap-3 border-b border-edge-soft pb-2 last:border-0 last:pb-0">
            <span className="min-w-0">
              <strong className="block text-sm capitalize">{t.type?.replaceAll('_', ' ') || 'Transaction'}</strong>
              <span className="text-xs text-ink-soft">
                {when(t.paid_at ?? t.created_at)}
                {t.reference ? ` · ${t.reference}` : ''}
              </span>
            </span>
            <span className="shrink-0 text-sm font-semibold tabular-nums">
              {formatCurrency(t.gross_amount ?? 0, t.currency || undefined)}
            </span>
          </li>
        ))}
      </ul>
    </section>
  );
}

function DocumentList({ documents }: { documents?: DocRow[] }) {
  if (!documents?.length) return null;
  return (
    <section className={surface}>
      <h3 className="mb-3 font-display text-sm font-semibold">Supporting documents</h3>
      <ul className="space-y-2">
        {documents.map((doc) => (
          <li key={doc.id} className="flex items-center gap-3">
            <FileText size={16} className="shrink-0 text-brand-ink" />
            <span className="min-w-0 flex-1">
              <strong className="block truncate text-sm">{doc.alt_text || doc.mime_type || 'Document'}</strong>
              <span className="text-xs text-ink-soft">{when(doc.created_at)}</span>
            </span>
          </li>
        ))}
      </ul>
    </section>
  );
}

export interface RecordDetailDrawerProps {
  kind: DetailKind | null;
  id: string | null;
  onClose: () => void;
  onOpenRelated?: (kind: DetailKind, id: string) => void;
  /**
   * Least-privilege view for ordinary employees: hides business financial
   * positions, transactions, ledger figures and customer documents. The
   * lifecycle / execution detail that IS theirs stays visible.
   */
  restricted?: boolean;
}

/**
 * Reusable full-record view. One component renders every record type from the
 * authoritative payload the backend assembles — no per-page duplication.
 */
export function RecordDetailDrawer({ kind, id, onClose, onOpenRelated, restricted = false }: RecordDetailDrawerProps) {
  const open = !!kind && !!id;

  const query = useQuery({
    queryKey: ['record', kind, id],
    enabled: open,
    queryFn: async () => {
      if (kind === 'booking') return (await apiClient.getBookingRecord(id!)) as BookingRecord;
      if (kind === 'financial') return (await apiClient.getFinancialRecord(id!)) as FinancialRecord;
      return (await apiClient.getServiceRecord(id!)) as ServiceRecord;
    },
  });

  const data = query.data;

  return (
    <Drawer open={open} onOpenChange={(next) => !next && onClose()}>
      <DrawerContent side="right" className="w-full max-w-lg">
        <DrawerHeader>
          <DrawerTitle>
            {kind === 'booking' ? 'Booking record' : kind === 'financial' ? 'Financial record' : 'Service record'}
          </DrawerTitle>
          <DrawerDescription>Permanent, read-only history.</DrawerDescription>
        </DrawerHeader>
        <DrawerBody className="space-y-3 text-sm">
          {query.isError ? (
            <p role="alert" className="rounded-2xl bg-panel p-4">
              Record unavailable.{' '}
              <button className="underline" onClick={() => query.refetch()}>
                Retry
              </button>
            </p>
          ) : query.isLoading || !data ? (
            <div className="space-y-2" aria-busy="true">
              {Array.from({ length: 4 }).map((_, i) => (
                <div key={i} className="h-20 animate-pulse rounded-2xl bg-panel" />
              ))}
            </div>
          ) : kind === 'booking' && 'overview' in data ? (
            <BookingRecordBody record={data as BookingRecord} onOpenRelated={onOpenRelated} restricted={restricted} />
          ) : kind === 'financial' && 'transaction' in data ? (
            <FinancialRecordBody record={data as FinancialRecord} onOpenRelated={onOpenRelated} />
          ) : (
            <ServiceRecordBody record={data as ServiceRecord} onOpenRelated={onOpenRelated} />
          )}
        </DrawerBody>
      </DrawerContent>
    </Drawer>
  );
}

function RelatedButton({ label, onClick }: { label: string; onClick?: () => void }) {
  if (!onClick) return null;
  return (
    <button
      type="button"
      onClick={onClick}
      className="mt-2 inline-flex min-h-9 items-center gap-1 text-sm font-semibold text-brand-ink hover:underline"
    >
      {label} <ArrowUpRight size={14} />
    </button>
  );
}

function BookingRecordBody({ record, onOpenRelated, restricted = false }: { record: BookingRecord; onOpenRelated?: (k: DetailKind, id: string) => void; restricted?: boolean }) {
  const o = record.overview ?? {};
  const r = record.reservation ?? {};
  return (
    <>
      <section className={surface}>
        <div className="flex items-start justify-between gap-3">
          <h3 className="font-display text-base font-semibold">{o.customer?.name || 'Anonymous customer'}</h3>
          {statusBadge(o.status)}
        </div>
        <dl className="mt-2 divide-y divide-edge-soft">
          <Field label="Service">{o.service?.name || '—'}</Field>
          <Field label="Crew">{o.staff?.name || o.specialist?.name || 'Unassigned'}</Field>
          <Field label="Location">{o.location?.name || '—'}</Field>
          <Field label="Scheduled">{o.scheduled?.date ? `${o.scheduled.date} · ${o.scheduled.start_time ?? ''}` : '—'}</Field>
          <Field label="Operational state">{(o.operational_state || '—').replaceAll('_', ' ')}</Field>
          {o.customer?.phone && <Field label="Phone">{o.customer.phone}</Field>}
        </dl>
        {o.notes && <p className="mt-3 whitespace-pre-wrap border-t border-edge-soft pt-3 text-ink-soft">{o.notes}</p>}
      </section>

      <section className={surface}>
        <h3 className="mb-3 font-display text-sm font-semibold">Original reservation &amp; changes</h3>
        <dl className="divide-y divide-edge-soft">
          <Field label="Created">{when(r.created_at)}</Field>
          {r.cancelled_at && <Field label="Cancelled">{when(r.cancelled_at)}</Field>}
          {r.cancelled_by && <Field label="Cancelled by">{r.cancelled_by.replaceAll('_', ' ')}</Field>}
          {r.rescheduled_from && (
            <Field label="Rescheduled from">
              <button
                type="button"
                className="underline"
                onClick={() => r.rescheduled_from?.id && onOpenRelated?.('booking', r.rescheduled_from.id)}
              >
                {r.rescheduled_from.date} · {r.rescheduled_from.time} ({r.rescheduled_from.status})
              </button>
            </Field>
          )}
          {r.rescheduled_to && (
            <Field label="Rescheduled to">
              <button
                type="button"
                className="underline"
                onClick={() => r.rescheduled_to?.id && onOpenRelated?.('booking', r.rescheduled_to.id)}
              >
                {r.rescheduled_to.date} · {r.rescheduled_to.time} ({r.rescheduled_to.status})
              </button>
            </Field>
          )}
        </dl>
      </section>

      {!!record.service_execution?.length && (
        <section className={surface}>
          <h3 className="mb-3 flex items-center gap-2 font-display text-sm font-semibold">
            <Scissors size={16} className="text-brand-ink" /> Service execution
          </h3>
          <ul className="space-y-3">
            {record.service_execution.map((line) => (
              <li key={line.id} className="rounded-xl bg-canvas p-3">
                <div className="flex items-center justify-between gap-2">
                  <strong className="text-sm">{line.service?.name || 'Service'}</strong>
                  {statusBadge(line.session_status)}
                </div>
                <dl className="mt-1 divide-y divide-edge-soft/60">
                  {line.start_time && <Field label="Planned">{when(line.start_time)}</Field>}
                  {line.started_at && <Field label="Started">{when(line.started_at)}</Field>}
                  {line.actual_end_at && <Field label="Ended">{when(line.actual_end_at)}</Field>}
                  {line.cancelled_at && <Field label="Cancelled">{when(line.cancelled_at)}</Field>}
                </dl>
              </li>
            ))}
          </ul>
        </section>
      )}

      {record.delivery && (
        <section className={surface}>
          <h3 className="mb-3 font-display text-sm font-semibold">Delivery outcome</h3>
          <dl className="divide-y divide-edge-soft">
            <Field label="State">{record.delivery.state?.replaceAll('_', ' ') || 'pending'}</Field>
            <Field label="Service lines">{record.delivery.total_lines ?? 0}</Field>
            <Field label="Delivered">{record.delivery.delivered_lines ?? 0}</Field>
            <Field label="Cancelled">{record.delivery.cancelled_lines ?? 0}</Field>
          </dl>
        </section>
      )}

      {!!record.timeline?.length && (
        <section className={surface}>
          <h3 className="mb-3 flex items-center gap-2 font-display text-sm font-semibold">
            <Clock size={16} className="text-brand-ink" /> Lifecycle timeline
          </h3>
          <ol className="relative space-y-3 border-l border-edge-soft pl-4">
            {record.timeline.map((event) => (
              <li key={event.id} className="relative">
                <span className="absolute -left-[21px] top-1.5 size-2.5 rounded-full bg-brand" aria-hidden />
                <strong className="block text-sm">{event.title || event.type?.replaceAll('_', ' ')}</strong>
                <span className="text-xs text-ink-soft">
                  {when(event.at)}
                  {event.actor_type ? ` · ${event.actor_type}` : ''}
                </span>
                {event.description && <p className="mt-0.5 text-xs text-ink-soft">{event.description}</p>}
              </li>
            ))}
          </ol>
        </section>
      )}

      {!restricted && <ObligationsCard obligations={record.financial?.obligations} />}
      {!restricted && <TransactionList rows={record.financial?.transactions} title="Related transactions" />}
      {!restricted && <Ledger ledger={record.financial?.ledger} />}
      {!restricted && <DocumentList documents={record.documents} />}

      {record.actions?.resolution?.outcome && (
        <section className={surface}>
          <h3 className="mb-2 font-display text-sm font-semibold">Resolution</h3>
          <p className="capitalize">
            {record.actions.resolution.outcome.replaceAll('_', ' ')}
            {record.actions.resolution.reason_code ? ` · ${record.actions.resolution.reason_code.replaceAll('_', ' ')}` : ''}
          </p>
        </section>
      )}
    </>
  );
}

function FinancialRecordBody({ record, onOpenRelated }: { record: FinancialRecord; onOpenRelated?: (k: DetailKind, id: string) => void }) {
  const t = record.transaction ?? { id: record.id };
  return (
    <>
      <section className={surface}>
        <div className="flex items-start justify-between gap-3">
          <h3 className="font-display text-base font-semibold capitalize">{t.type?.replaceAll('_', ' ') || 'Transaction'}</h3>
          {statusBadge(t.status)}
        </div>
        <dl className="mt-2 divide-y divide-edge-soft">
          <Field label="Gross">{formatCurrency(t.gross_amount ?? 0, t.currency || undefined)}</Field>
          <Field label="Net">{formatCurrency(t.net_amount ?? 0, t.currency || undefined)}</Field>
          <Field label="Gateway fee">{formatCurrency(t.gateway_fee ?? 0, t.currency || undefined)}</Field>
          <Field label="Platform fee">{formatCurrency(t.platform_fee ?? 0, t.currency || undefined)}</Field>
          <Field label="Tax">{formatCurrency(t.tax_amount ?? 0, t.currency || undefined)}</Field>
          {t.reference && <Field label="Reference">{t.reference}</Field>}
          <Field label="Paid">{when(t.paid_at)}</Field>
          <Field label="Recorded">{when(t.created_at)}</Field>
          {record.payment_method?.display_name && <Field label="Method">{record.payment_method.display_name}</Field>}
          {record.customer?.name && <Field label="Customer">{record.customer.name}</Field>}
        </dl>
      </section>

      {record.booking && (
        <section className={surface}>
          <h3 className="mb-2 font-display text-sm font-semibold">Linked booking</h3>
          <dl className="divide-y divide-edge-soft">
            <Field label="Customer">{record.booking.customer?.name || '—'}</Field>
            <Field label="Service">{record.booking.service?.name || '—'}</Field>
            <Field label="Scheduled">
              {record.booking.scheduled?.date ? `${record.booking.scheduled.date} · ${record.booking.scheduled.start_time ?? ''}` : '—'}
            </Field>
          </dl>
          <RelatedButton label="Open booking record" onClick={record.booking_id && onOpenRelated ? () => onOpenRelated('booking', record.booking_id!) : undefined} />
        </section>
      )}

      <ObligationsCard obligations={record.obligations} />
      <TransactionList rows={record.related_transactions?.filter((rt) => rt.id !== record.id)} title="Other transactions on this booking" />
      <Ledger ledger={record.ledger} />
      <DocumentList documents={record.documents} />
    </>
  );
}

function ServiceRecordBody({ record, onOpenRelated }: { record: ServiceRecord; onOpenRelated?: (k: DetailKind, id: string) => void }) {
  return (
    <>
      <section className={surface}>
        <div className="flex items-start justify-between gap-3">
          <h3 className="flex items-center gap-2 font-display text-base font-semibold">
            <Scissors size={17} className="text-brand-ink" /> {record.service?.name || 'Service'}
          </h3>
          {statusBadge(record.session_status)}
        </div>
        <dl className="mt-2 divide-y divide-edge-soft">
          <Field label="Planned start">{when(record.start_time)}</Field>
          <Field label="Planned end">{when(record.end_time)}</Field>
          <Field label="Started">{when(record.started_at)}</Field>
          <Field label="Ended">{when(record.actual_end_at)}</Field>
          {record.cancelled_at && <Field label="Cancelled">{when(record.cancelled_at)}</Field>}
        </dl>
      </section>

      {record.booking && (
        <section className={surface}>
          <h3 className="mb-2 font-display text-sm font-semibold">Booking</h3>
          <dl className="divide-y divide-edge-soft">
            <Field label="Customer">{record.booking.customer?.name || '—'}</Field>
            <Field label="Status">{(record.booking.status || '—').replaceAll('_', ' ')}</Field>
          </dl>
          <RelatedButton label="Open booking record" onClick={record.booking_id && onOpenRelated ? () => onOpenRelated('booking', record.booking_id!) : undefined} />
        </section>
      )}
    </>
  );
}
