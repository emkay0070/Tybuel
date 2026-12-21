'use client';

import { AlertCircle, CheckCircle2, Loader2, X } from 'lucide-react';
import type { PlatformPageMeta } from './types';

export type Tone = 'ok' | 'warn' | 'bad' | 'brand' | 'mute';

const TONE_CLASSES: Record<Tone, string> = {
  ok: 'bg-ok/10 text-ok border-ok/30',
  warn: 'bg-warn/10 text-warn border-warn/30',
  bad: 'bg-bad/10 text-bad border-bad/30',
  brand: 'bg-brand/15 text-brand-ink border-brand/25',
  mute: 'bg-panel-2 text-ink-soft border-edge',
};

export function EcosystemBadge({
  children,
  tone = 'mute',
  title,
}: {
  children: React.ReactNode;
  tone?: Tone;
  title?: string;
}) {
  return (
    <span
      title={title}
      className={`inline-block px-2 py-0.5 rounded-full border text-[10px] font-semibold uppercase tracking-wide ${TONE_CLASSES[tone]}`}
    >
      {children}
    </span>
  );
}

export function PlatformPagination({
  meta,
  page,
  setPage,
  label = 'entry',
}: {
  meta?: PlatformPageMeta;
  page: number;
  setPage: (page: number) => void;
  label?: string;
}) {
  if (!meta || meta.last_page <= 1) return null;

  return (
    <div className="px-4 py-3 border-t border-edge flex items-center justify-between text-xs text-ink-soft">
      <span>
        Page {meta.current_page} of {meta.last_page} ({meta.total} {label}
        {meta.total === 1 ? '' : 's'} total)
      </span>
      <div className="flex items-center gap-2">
        <button
          type="button"
          disabled={meta.current_page <= 1}
          onClick={() => setPage(Math.max(1, page - 1))}
          className="px-3 py-1 rounded-lg border border-edge disabled:opacity-40 cursor-pointer"
        >
          Previous
        </button>
        <button
          type="button"
          disabled={meta.current_page >= meta.last_page}
          onClick={() => setPage(page + 1)}
          className="px-3 py-1 rounded-lg border border-edge disabled:opacity-40 cursor-pointer"
        >
          Next
        </button>
      </div>
    </div>
  );
}

export function PlatformModal({
  title,
  subtitle,
  onClose,
  children,
  maxWidth = 'max-w-3xl',
}: {
  title: string;
  subtitle?: string;
  onClose: () => void;
  children: React.ReactNode;
  maxWidth?: string;
}) {
  return (
    <div
      className="fixed inset-0 z-50 bg-black/60 flex items-start justify-center overflow-y-auto p-4"
      role="dialog"
      aria-modal="true"
    >
      <div className={`bg-panel border border-edge rounded-2xl w-full ${maxWidth} my-8`}>
        <div className="flex items-start justify-between gap-4 p-4 border-b border-edge">
          <div>
            <h2 className="text-lg font-bold text-ink">{title}</h2>
            {subtitle && <p className="text-xs text-ink-soft mt-0.5">{subtitle}</p>}
          </div>
          <button
            type="button"
            onClick={onClose}
            className="p-1.5 rounded-lg border border-edge text-ink-soft hover:text-ink cursor-pointer"
            aria-label="Close"
          >
            <X className="w-4 h-4" />
          </button>
        </div>
        <div className="p-4 space-y-4 text-xs">{children}</div>
      </div>
    </div>
  );
}

export function DetailSection({
  title,
  children,
}: {
  title: string;
  children: React.ReactNode;
}) {
  return (
    <div className="bg-panel-2 border border-edge rounded-xl p-3 space-y-2">
      <p className="text-ink-mute uppercase tracking-wider text-[10px] font-semibold">{title}</p>
      {children}
    </div>
  );
}

export function KeyValue({ label, value }: { label: string; value: React.ReactNode }) {
  return (
    <div className="flex items-start justify-between gap-3">
      <span className="text-ink-mute shrink-0">{label}</span>
      <span className="text-ink text-right break-words">{value ?? '—'}</span>
    </div>
  );
}

export function EcosystemForbidden({ module }: { module: string }) {
  return (
    <div className="bg-panel border border-bad/30 rounded-2xl p-6 flex items-start gap-3 text-sm text-bad">
      <AlertCircle className="w-5 h-5 shrink-0 mt-0.5" />
      <div>
        <p className="font-semibold text-ink">Administrator Authorization Required</p>
        <p className="text-xs text-ink-soft mt-1">
          Your account does not hold the required platform permission to use the {module} module.
          Access is enforced authoritatively by the backend.
        </p>
      </div>
    </div>
  );
}

export function LoadingRow({ label }: { label: string }) {
  return (
    <div className="p-10 flex items-center justify-center gap-2 text-sm text-ink-soft">
      <Loader2 className="w-5 h-5 animate-spin text-brand-ink" />
      <span>{label}</span>
    </div>
  );
}

export function EmptyRow({ label }: { label: string }) {
  return (
    <div className="p-10 text-center space-y-2">
      <p className="text-sm text-ink-soft">{label}</p>
    </div>
  );
}

export function ActionNotice({
  kind,
  children,
}: {
  kind: 'ok' | 'bad';
  children: React.ReactNode;
}) {
  const classes =
    kind === 'ok'
      ? 'bg-ok/10 border border-ok/30 text-ok'
      : 'bg-bad/10 border border-bad/30 text-bad';

  return (
    <div className={`rounded-xl p-3 flex items-center gap-2 text-xs ${classes}`}>
      {kind === 'ok' ? (
        <CheckCircle2 className="w-4 h-4 shrink-0" />
      ) : (
        <AlertCircle className="w-4 h-4 shrink-0" />
      )}
      <span>{children}</span>
    </div>
  );
}

/** Extract the first useful message from an axios/axios-like error. */
export function apiErrorMessage(err: unknown, fallback: string): string {
  const apiErr = err as {
    response?: { data?: { message?: string; errors?: Record<string, string[]> } };
    message?: string;
  };
  const firstValidation = apiErr?.response?.data?.errors
    ? Object.values(apiErr.response.data.errors).flat()[0]
    : null;

  return firstValidation || apiErr?.response?.data?.message || apiErr?.message || fallback;
}

export const inputClass =
  'w-full px-3 py-2 rounded-xl bg-panel-2 border border-edge text-ink text-xs';

export const primaryButtonClass =
  'inline-flex items-center gap-2 px-3 py-2 rounded-xl bg-brand text-on-brand font-semibold disabled:opacity-40 cursor-pointer';

export const ghostButtonClass =
  'px-3 py-2 rounded-xl border border-edge text-ink-soft hover:text-ink cursor-pointer';
