'use client';

import { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import {
  AlertTriangle,
  Database,
  Eye,
  Play,
  Search,
  Server,
  Terminal,
} from 'lucide-react';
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
  apiErrorMessage,
  ghostButtonClass,
  inputClass,
  primaryButtonClass,
} from '../ecosystem/shared';
import type { SystemOperationItem, SystemOperationRun } from './types';
import type { PlatformPaginated } from '../ecosystem/types';

function riskTone(risk: string) {
  if (risk === 'high') return 'bad' as const;
  if (risk === 'medium') return 'warn' as const;
  return 'ok' as const;
}

function runTone(status: string) {
  if (status === 'succeeded') return 'ok' as const;
  if (status === 'failed' || status === 'refused') return 'bad' as const;
  if (status === 'running') return 'warn' as const;
  return 'mute' as const;
}

function executionStatusLabel(status: string) {
  switch (status) {
    case 'available':
      return 'Available';
    case 'blocked_environment':
      return 'Blocked in this environment';
    case 'blocked_disabled':
      return 'Disabled by platform settings';
    case 'blocked_permission':
      return 'Missing permission';
    case 'running':
      return 'Currently running';
    default:
      return status;
  }
}

function formatDate(value?: string | null) {
  return value ? new Date(value).toLocaleString() : '—';
}

export default function PlatformSystemWorkspace() {
  const { platformCapabilities } = useRole();
  const queryClient = useQueryClient();

  const canView = !!platformCapabilities?.can_view_system_operations;
  const canExecute = !!platformCapabilities?.can_execute_system_operations;

  const [historyPage, setHistoryPage] = useState(1);
  const [historySearch, setHistorySearch] = useState('');
  const [selectedRun, setSelectedRun] = useState<SystemOperationRun | null>(null);
  const [executing, setExecuting] = useState<SystemOperationItem | null>(null);

  const registryQuery = useQuery({
    queryKey: ['platform-system-operations'],
    queryFn: () => apiClient.getPlatformSystemOperations(),
    enabled: canView,
    retry: false,
  });

  const historyQuery = useQuery<PlatformPaginated<SystemOperationRun>>({
    queryKey: ['platform-system-operation-history', historySearch, historyPage],
    queryFn: () =>
      apiClient.getPlatformSystemOperationHistory({
        search: historySearch || undefined,
        page: historyPage,
        per_page: 10,
      }),
    enabled: canView,
    retry: false,
  });

  const executeMutation = useMutation({
    mutationFn: ({ key, confirmation, reason }: { key: string; confirmation: string; reason: string }) =>
      apiClient.executePlatformSystemOperation(key, { confirmation, reason }),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['platform-system-operations'] });
      queryClient.invalidateQueries({ queryKey: ['platform-system-operation-history'] });
      setExecuting(null);
    },
  });

  if (!canView) return <EcosystemForbidden module="System & Operations" />;

  const operations = (registryQuery.data?.items ?? []) as SystemOperationItem[];
  const meta = registryQuery.data?.meta;
  const historyItems = historyQuery.data?.items ?? [];
  const historyMeta = historyQuery.data?.meta;

  return (
    <div className="space-y-6">
      <header className="flex flex-wrap items-start justify-between gap-4">
        <div>
          <div className="inline-flex items-center gap-2 px-3 py-1 rounded-full bg-brand/15 text-brand-ink text-xs font-semibold mb-2">
            <Terminal className="w-3.5 h-3.5" />
            <span>TYBUEL Platform Governance</span>
          </div>
          <h1 className="font-display text-2xl sm:text-3xl font-bold text-ink">
            System &amp; Operations
          </h1>
          <p className="text-sm text-ink-soft mt-1 max-w-3xl">
            Only explicitly registered operations exist here. No arbitrary Artisan command, PHP,
            SQL, shell input or user-supplied seeder class can be executed, database resets and
            unrestricted migrations are never offered, and no registered operation runs in
            production.
          </p>
        </div>
        <div className="inline-flex items-center gap-2 px-3 py-1.5 rounded-xl bg-panel border border-edge text-xs text-ink-soft">
          <Server className="w-4 h-4 text-brand-ink" />
          <span>
            {meta
              ? `${meta.total} registered operation(s) • ${meta.environment}`
              : 'Loading…'}
          </span>
        </div>
      </header>

      {meta && !meta.execution_enabled && (
        <ActionNotice kind="bad">
          System operations are currently disabled for this platform.
        </ActionNotice>
      )}
      {meta && meta.production_blocked && (
        <ActionNotice kind="ok">
          Execution is hard-blocked in the production environment.
        </ActionNotice>
      )}

      <section className="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-4">
        {registryQuery.isLoading ? (
          <div className="md:col-span-2 xl:col-span-3">
            <LoadingRow label="Loading system operation registry…" />
          </div>
        ) : operations.length === 0 ? (
          <div className="md:col-span-2 xl:col-span-3">
            <EmptyRow label="No system operations are registered." />
          </div>
        ) : (
          operations.map((op) => (
            <div key={op.key} className="bg-panel border border-edge rounded-2xl p-4 space-y-3">
              <div className="flex items-start justify-between gap-2">
                <div className="min-w-0 space-y-1">
                  <div className="flex flex-wrap items-center gap-2">
                    <span className="font-semibold text-ink text-sm">{op.name}</span>
                    <EcosystemBadge tone={riskTone(op.risk)}>{op.risk} risk</EcosystemBadge>
                    <EcosystemBadge tone="mute">{op.type}</EcosystemBadge>
                  </div>
                  <p className="text-xs text-ink-soft">{op.description}</p>
                </div>
                <Database className="w-4 h-4 text-ink-mute shrink-0" />
              </div>

              <div className="space-y-1 text-[11px] text-ink-soft">
                <p>
                  Purpose: <span className="text-ink">{op.purpose || '—'}</span>
                </p>
                <p>
                  Required permission: <span className="font-mono text-ink">{op.required_permission}</span>
                </p>
                <p>
                  Allowed environments:{' '}
                  <span className="text-ink">{op.environments.join(', ') || 'none'}</span>
                  {!op.allowed_here && (
                    <span className="text-warn"> • blocked here ({op.environment})</span>
                  )}
                </p>
                <p>
                  Executed {op.execution_count} time(s)
                  {op.last_run && (
                    <>
                      {' '}
                      • last {formatDate(op.last_run.started_at)} (
                      {op.last_run.status})
                    </>
                  )}
                </p>
              </div>

              <div className="flex items-center justify-between gap-2">
                <EcosystemBadge
                  tone={
                    op.execution_status === 'available'
                      ? 'ok'
                      : op.execution_status === 'running'
                        ? 'warn'
                        : 'mute'
                  }
                >
                  {executionStatusLabel(op.execution_status)}
                </EcosystemBadge>

                <button
                  type="button"
                  disabled={!canExecute || !op.can_execute}
                  onClick={() => {
                    executeMutation.reset();
                    setExecuting(op);
                  }}
                  className={`${primaryButtonClass} text-xs`}
                  title={
                    !canExecute
                      ? 'Missing system_operations_execute permission'
                      : op.can_execute
                        ? undefined
                        : executionStatusLabel(op.execution_status)
                  }
                >
                  <Play className="w-3.5 h-3.5" />
                  <span>Execute</span>
                </button>
              </div>
            </div>
          ))
        )}
      </section>

      <section className="space-y-4">
        <div className="flex flex-wrap items-end justify-between gap-3">
          <div>
            <h2 className="font-display text-base font-semibold text-ink">Execution history</h2>
            <p className="text-xs text-ink-mute">
              Actor, environment, timing, outcome and sanitised output for every run.
            </p>
          </div>
          <label className="relative">
            <Search className="w-4 h-4 absolute left-3 top-1/2 -translate-y-1/2 text-ink-mute" />
            <input
              value={historySearch}
              onChange={(e) => {
                setHistorySearch(e.target.value);
                setHistoryPage(1);
              }}
              placeholder="Search actor, operation or reason…"
              className={`${inputClass} pl-9 min-w-64`}
            />
          </label>
        </div>

        <div className="bg-panel border border-edge rounded-2xl overflow-hidden">
          {historyQuery.isLoading ? (
            <LoadingRow label="Loading execution history…" />
          ) : historyItems.length === 0 ? (
            <EmptyRow label="No system operation has been executed yet." />
          ) : (
            <div className="divide-y divide-edge-soft">
              {historyItems.map((run) => (
                <div
                  key={run.id}
                  className="p-4 flex flex-wrap items-start justify-between gap-4 text-xs"
                >
                  <div className="space-y-1 min-w-0">
                    <div className="flex flex-wrap items-center gap-2">
                      <span className="font-semibold text-ink text-sm">{run.operation_name}</span>
                      <EcosystemBadge tone={runTone(run.status)}>{run.status}</EcosystemBadge>
                      <EcosystemBadge tone="mute">{run.environment}</EcosystemBadge>
                      <EcosystemBadge tone={riskTone(run.risk)}>{run.risk}</EcosystemBadge>
                    </div>
                    <p className="text-ink-soft">
                      by <span className="text-ink">{run.actor_email ?? 'unknown'}</span> • started{' '}
                      {formatDate(run.started_at)}
                      {run.completed_at && <> • completed {formatDate(run.completed_at)}</>}
                      {run.duration_ms !== null && <> • {run.duration_ms} ms</>}
                      {run.exit_code !== null && <> • exit {run.exit_code}</>}
                    </p>
                    {run.reason && <p className="text-ink-mute">Reason: {run.reason}</p>}
                  </div>

                  <button
                    type="button"
                    onClick={() => setSelectedRun(run)}
                    className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-panel-2 border border-edge text-ink-soft hover:text-ink font-semibold cursor-pointer shrink-0"
                  >
                    <Eye className="w-3.5 h-3.5" />
                    <span>Output</span>
                  </button>
                </div>
              ))}
            </div>
          )}

          <PlatformPagination
            meta={historyMeta}
            page={historyPage}
            setPage={setHistoryPage}
            label="run"
          />
        </div>
      </section>

      {executing && (
        <ExecuteModal
          operation={executing}
          pending={executeMutation.isPending}
          error={executeMutation.error ? apiErrorMessage(executeMutation.error, 'Execution failed.') : null}
          onClose={() => setExecuting(null)}
          onConfirm={(confirmation, reason) =>
            executeMutation.mutate({ key: executing.key, confirmation, reason })
          }
        />
      )}

      {selectedRun && (
        <PlatformModal
          title={selectedRun.operation_name}
          subtitle={`${selectedRun.status} • ${selectedRun.environment} • ${formatDate(selectedRun.started_at)}`}
          onClose={() => setSelectedRun(null)}
          maxWidth="max-w-3xl"
        >
          <DetailSection title="Execution record">
            <KeyValue label="Operation key" value={<span className="font-mono">{selectedRun.operation_key}</span>} />
            <KeyValue label="Actor" value={selectedRun.actor_email ?? '—'} />
            <KeyValue label="Environment" value={selectedRun.environment} />
            <KeyValue label="Risk" value={selectedRun.risk} />
            <KeyValue label="Status" value={<EcosystemBadge tone={runTone(selectedRun.status)}>{selectedRun.status}</EcosystemBadge>} />
            <KeyValue label="Started" value={formatDate(selectedRun.started_at)} />
            <KeyValue label="Completed" value={formatDate(selectedRun.completed_at)} />
            <KeyValue label="Exit code" value={selectedRun.exit_code ?? '—'} />
            <KeyValue label="Reason" value={selectedRun.reason ?? '—'} />
            {selectedRun.error && <KeyValue label="Error" value={selectedRun.error} />}
          </DetailSection>

          <DetailSection title="Sanitised output">
            {selectedRun.output ? (
              <pre className="whitespace-pre-wrap break-all font-mono text-[11px] text-ink-soft max-h-80 overflow-y-auto">
                {selectedRun.output}
              </pre>
            ) : (
              <p className="text-ink-mute">No output was recorded.</p>
            )}
          </DetailSection>

          <div className="bg-panel-2 border border-edge-soft rounded-xl p-3 text-[11px] text-ink-mute">
            Output is sanitised before storage: terminal escape sequences are stripped, absolute
            filesystem paths are redacted and the text is truncated. This surface is read-only.
          </div>
        </PlatformModal>
      )}
    </div>
  );
}

function ExecuteModal({
  operation,
  pending,
  error,
  onClose,
  onConfirm,
}: {
  operation: SystemOperationItem;
  pending: boolean;
  error: string | null;
  onClose: () => void;
  onConfirm: (confirmation: string, reason: string) => void;
}) {
  const [confirmation, setConfirmation] = useState('');
  const [reason, setReason] = useState('');
  const [acknowledged, setAcknowledged] = useState(false);

  const ready =
    confirmation.trim() === operation.key && reason.trim().length >= 3 && acknowledged;

  return (
    <PlatformModal
      title={`Execute: ${operation.name}`}
      subtitle={`${operation.risk} risk • ${operation.type} • allowed in ${operation.environments.join(', ')}`}
      onClose={onClose}
      maxWidth="max-w-xl"
    >
      {error && <ActionNotice kind="bad">{error}</ActionNotice>}

      <div className="bg-warn/10 border border-warn/30 rounded-xl p-3 flex items-start gap-2 text-xs text-warn">
        <AlertTriangle className="w-4 h-4 shrink-0 mt-0.5" />
        <span>
          This runs <span className="font-semibold">{operation.name}</span> in the{' '}
          <span className="font-semibold">{operation.environment}</span> environment. The execution,
          its actor, timing and outcome are recorded in the audit log. Registered operations never
          run in production.
        </span>
      </div>

      <div className="space-y-3">
        <div className="bg-panel-2 border border-edge-soft rounded-xl p-3 space-y-1 text-[11px] text-ink-soft">
          <p>
            Purpose: <span className="text-ink">{operation.purpose || '—'}</span>
          </p>
          <p>
            Execution target is resolved server-side from the registry — no command, class name or
            query can be supplied here.
          </p>
        </div>

        <label className="block space-y-1">
          <span className="text-ink-mute">
            Type <span className="font-mono text-ink">{operation.key}</span> to confirm
          </span>
          <input
            value={confirmation}
            onChange={(e) => setConfirmation(e.target.value)}
            placeholder={operation.key}
            className={inputClass}
          />
        </label>

        <label className="block space-y-1">
          <span className="text-ink-mute">Reason (recorded in the audit log)</span>
          <textarea
            value={reason}
            onChange={(e) => setReason(e.target.value)}
            rows={2}
            placeholder="Why is this operation being executed?"
            className={inputClass}
          />
        </label>

        <label className="flex items-start gap-2 text-ink-soft cursor-pointer">
          <input
            type="checkbox"
            checked={acknowledged}
            onChange={(e) => setAcknowledged(e.target.checked)}
            className="accent-brand mt-0.5"
          />
          <span>I understand this executes a registered system operation and is fully audited.</span>
        </label>

        <div className="flex justify-end gap-2">
          <button type="button" onClick={onClose} className={ghostButtonClass}>
            Cancel
          </button>
          <button
            type="button"
            disabled={!ready || pending}
            onClick={() => onConfirm(confirmation.trim(), reason.trim())}
            className={primaryButtonClass}
          >
            <Play className="w-4 h-4" />
            <span>{pending ? 'Executing…' : 'Execute operation'}</span>
          </button>
        </div>
      </div>
    </PlatformModal>
  );
}
