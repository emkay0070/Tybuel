'use client';

import { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import {
  CheckCircle2,
  Lock,
  Pencil,
  Server,
  Settings,
  ShieldCheck,
  SlidersHorizontal,
} from 'lucide-react';
import { useRole } from '@/contexts/RoleContext';
import { apiClient } from '@/lib/api-client';
import {
  ActionNotice,
  EcosystemBadge,
  EcosystemForbidden,
  EmptyRow,
  LoadingRow,
  PlatformModal,
  apiErrorMessage,
  ghostButtonClass,
  inputClass,
  primaryButtonClass,
} from '../ecosystem/shared';
import type { PlatformSettingDefinition, PlatformSettingsPayload } from './types';

function statusTone(status: string) {
  if (status === 'ok') return 'ok' as const;
  if (status === 'error') return 'bad' as const;
  return 'mute' as const;
}

function formatDate(value?: string | null) {
  return value ? new Date(value).toLocaleString() : '—';
}

export default function PlatformSettingsWorkspace() {
  const { platformCapabilities } = useRole();
  const queryClient = useQueryClient();

  const canView = !!platformCapabilities?.can_view_settings;
  const canManage = !!platformCapabilities?.can_manage_settings;

  const [editing, setEditing] = useState<PlatformSettingDefinition | null>(null);

  const query = useQuery<PlatformSettingsPayload>({
    queryKey: ['platform-settings'],
    queryFn: () => apiClient.getPlatformSettings(),
    enabled: canView,
    retry: false,
  });

  const updateMutation = useMutation({
    mutationFn: ({ key, value, reason }: { key: string; value: string | boolean | null; reason: string }) =>
      apiClient.updatePlatformSetting(key, { value, reason }),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['platform-settings'] });
      setEditing(null);
    },
  });

  if (!canView) return <EcosystemForbidden module="Platform Settings" />;

  const payload = query.data;
  const editable = payload?.editable ?? [];
  const environment = payload?.environment ?? [];
  const operational = payload?.operational ?? [];
  const serverAccess = payload?.server_access ?? { note: '', keys: [] };
  const notes = payload?.read_only_notes ?? [];

  return (
    <div className="space-y-6">
      <header className="flex flex-wrap items-start justify-between gap-4">
        <div>
          <div className="inline-flex items-center gap-2 px-3 py-1 rounded-full bg-brand/15 text-brand-ink text-xs font-semibold mb-2">
            <Settings className="w-3.5 h-3.5" />
            <span>TYBUEL Platform Governance</span>
          </div>
          <h1 className="font-display text-2xl sm:text-3xl font-bold text-ink">Platform Settings</h1>
          <p className="text-sm text-ink-soft mt-1 max-w-3xl">
            Only allowlisted application settings are editable. Environment configuration and
            operational status are read-only, and anything requiring server access is reported by
            name only. There is no generic environment editor and no secret is ever displayed.
          </p>
        </div>
        <div className="inline-flex items-center gap-2 px-3 py-1.5 rounded-xl bg-panel border border-edge text-xs text-ink-soft">
          <SlidersHorizontal className="w-4 h-4 text-brand-ink" />
          <span>{editable.length} editable • {environment.length} read-only</span>
        </div>
      </header>

      <div className="rounded-xl p-3 flex items-center gap-2 text-xs bg-panel-2 border border-edge text-ink-soft">
        <ShieldCheck className="w-4 h-4 shrink-0 text-brand-ink" />
        <span>
          Commercial policy, pricing and trial duration are deliberately not configurable from this
          workspace.
        </span>
      </div>

      {query.isLoading ? (
        <LoadingRow label="Loading platform settings…" />
      ) : !payload ? (
        <EmptyRow label="Platform settings could not be loaded." />
      ) : (
        <>
          {/* ── Editable application settings ───────────────────────────── */}
          <section className="space-y-4">
            <div>
              <h2 className="font-display text-base font-semibold text-ink">
                Editable application settings
              </h2>
              <p className="text-xs text-ink-mute">
                Stored in the platform settings table and written to the audit log on every change.
              </p>
            </div>

            {editable.length === 0 ? (
              <EmptyRow label="No application settings are allowlisted for editing." />
            ) : (
              <div className="bg-panel border border-edge rounded-2xl overflow-hidden divide-y divide-edge-soft">
                {editable.map((setting) => (
                  <div
                    key={setting.key}
                    className="p-4 flex flex-wrap items-start justify-between gap-4 text-xs"
                  >
                    <div className="space-y-1 min-w-0">
                      <div className="flex flex-wrap items-center gap-2">
                        <span className="font-semibold text-ink text-sm">{setting.label}</span>
                        <EcosystemBadge tone="mute">{setting.type}</EcosystemBadge>
                        <EcosystemBadge tone="brand">allowlisted</EcosystemBadge>
                      </div>
                      <p className="text-ink-soft">{setting.description}</p>
                      <p className="text-ink-mute font-mono break-all">
                        {setting.key} ={' '}
                        <span className="text-ink">
                          {setting.value === null || setting.value === ''
                            ? '(not set)'
                            : String(setting.value)}
                        </span>
                        {setting.updated_at && <> • updated {formatDate(setting.updated_at)}</>}
                      </p>
                    </div>

                    <button
                      type="button"
                      disabled={!canManage}
                      onClick={() => {
                        updateMutation.reset();
                        setEditing(setting);
                      }}
                      className={`${primaryButtonClass} text-xs shrink-0`}
                      title={canManage ? undefined : 'Missing platform_settings_manage permission'}
                    >
                      <Pencil className="w-3.5 h-3.5" />
                      <span>Edit</span>
                    </button>
                  </div>
                ))}
              </div>
            )}
          </section>

          {/* ── Read-only environment ──────────────────────────────────── */}
          <section className="space-y-4">
            <div>
              <h2 className="font-display text-base font-semibold text-ink">
                Environment configuration (read-only)
              </h2>
              <p className="text-xs text-ink-mute">
                Reported for diagnosis. No credential, key or secret is ever returned here.
              </p>
            </div>

            <div className="bg-panel border border-edge rounded-2xl p-4 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-x-6 gap-y-2 text-xs">
              {environment.map((entry) => (
                <div key={entry.key} className="flex items-start justify-between gap-3">
                  <span className="text-ink-mute shrink-0">{entry.label}</span>
                  <span className="text-ink text-right break-all">
                    {entry.value === null || entry.value === undefined
                      ? '—'
                      : String(entry.value)}
                  </span>
                </div>
              ))}
            </div>
          </section>

          {/* ── Operational status ─────────────────────────────────────── */}
          <section className="space-y-4">
            <div>
              <h2 className="font-display text-base font-semibold text-ink">Operational status</h2>
              <p className="text-xs text-ink-mute">Live probes executed when this page loads.</p>
            </div>

            <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
              {operational.map((probe) => (
                <div key={probe.key} className="bg-panel border border-edge rounded-2xl p-4 space-y-2">
                  <div className="flex items-center justify-between gap-2">
                    <span className="font-semibold text-ink text-sm">{probe.label}</span>
                    <EcosystemBadge tone={statusTone(probe.status)}>{probe.status}</EcosystemBadge>
                  </div>
                  <p className="text-xs text-ink-soft font-mono break-all">{probe.detail}</p>
                </div>
              ))}
            </div>
          </section>

          {/* ── Server access required ─────────────────────────────────── */}
          <section className="space-y-4">
            <div>
              <h2 className="font-display text-base font-semibold text-ink">
                Requires server access
              </h2>
              <p className="text-xs text-ink-mute">
                These configuration values exist but are deliberately never read, displayed or
                edited from this workspace.
              </p>
            </div>

            <div className="bg-panel border border-edge rounded-2xl p-4 space-y-3">
              <div className="flex items-start gap-2 text-xs text-ink-soft">
                <Lock className="w-4 h-4 shrink-0 mt-0.5 text-warn" />
                <span>{serverAccess.note}</span>
              </div>
              <div className="flex flex-wrap gap-1.5">
                {serverAccess.keys.length === 0 ? (
                  <span className="text-ink-mute text-xs">None declared.</span>
                ) : (
                  serverAccess.keys.map((key) => (
                    <EcosystemBadge key={key} tone="warn">
                      {key}
                    </EcosystemBadge>
                  ))
                )}
              </div>
            </div>
          </section>

          {/* ── Read-only notes ────────────────────────────────────────── */}
          <section className="bg-panel-2 border border-edge-soft rounded-2xl p-4 space-y-2">
            <p className="text-ink-mute uppercase tracking-wider text-[10px] font-semibold">
              Scope of this workspace
            </p>
            <ul className="space-y-1.5 text-xs text-ink-soft">
              {notes.map((note) => (
                <li key={note} className="flex items-start gap-2">
                  <Server className="w-3.5 h-3.5 shrink-0 mt-0.5 text-ink-mute" />
                  <span>{note}</span>
                </li>
              ))}
            </ul>
          </section>
        </>
      )}

      {editing && (
        <EditSettingModal
          setting={editing}
          pending={updateMutation.isPending}
          error={updateMutation.error ? apiErrorMessage(updateMutation.error, 'Update failed.') : null}
          onClose={() => setEditing(null)}
          onConfirm={(value, reason) =>
            updateMutation.mutate({ key: editing.key, value, reason })
          }
        />
      )}
    </div>
  );
}

function EditSettingModal({
  setting,
  pending,
  error,
  onClose,
  onConfirm,
}: {
  setting: PlatformSettingDefinition;
  pending: boolean;
  error: string | null;
  onClose: () => void;
  onConfirm: (value: string | boolean | null, reason: string) => void;
}) {
  const initial =
    setting.type === 'boolean'
      ? setting.value === null
        ? true
        : Boolean(setting.value)
      : setting.value === null
        ? ''
        : String(setting.value);

  const [value, setValue] = useState<string | boolean>(initial);
  const [reason, setReason] = useState('');
  const [confirmed, setConfirmed] = useState(false);

  const ready = reason.trim().length >= 3 && confirmed;

  return (
    <PlatformModal
      title={`Edit: ${setting.label}`}
      subtitle={`${setting.key} • allowlisted application setting`}
      onClose={onClose}
      maxWidth="max-w-xl"
    >
      {error && <ActionNotice kind="bad">{error}</ActionNotice>}

      <div className="space-y-3">
        <div className="bg-panel-2 border border-edge-soft rounded-xl p-3 space-y-1 text-[11px] text-ink-soft">
          <p>{setting.description}</p>
          <p>
            Current value:{' '}
            <span className="text-ink font-mono">
              {setting.value === null || setting.value === '' ? '(not set)' : String(setting.value)}
            </span>
          </p>
          <p>
            Default: <span className="text-ink font-mono">{String(setting.default ?? '—')}</span>
          </p>
          <p>Only this allowlisted key can be written — there is no generic configuration editor.</p>
        </div>

        <label className="block space-y-1">
          <span className="text-ink-mute">New value</span>
          {setting.type === 'boolean' ? (
            <select
              value={String(value)}
              onChange={(e) => setValue(e.target.value === 'true')}
              className={inputClass}
            >
              <option value="true">Enabled</option>
              <option value="false">Disabled</option>
            </select>
          ) : setting.type === 'email' ? (
            <input
              type="email"
              value={String(value)}
              onChange={(e) => setValue(e.target.value)}
              placeholder="name@example.com"
              className={inputClass}
            />
          ) : (
            <input
              value={String(value)}
              onChange={(e) => setValue(e.target.value)}
              maxLength={setting.max ?? undefined}
              className={inputClass}
            />
          )}
        </label>

        <label className="block space-y-1">
          <span className="text-ink-mute">Reason (recorded in the audit log)</span>
          <textarea
            value={reason}
            onChange={(e) => setReason(e.target.value)}
            rows={2}
            placeholder="Why is this setting changing?"
            className={inputClass}
          />
        </label>

        <label className="flex items-start gap-2 text-ink-soft cursor-pointer">
          <input
            type="checkbox"
            checked={confirmed}
            onChange={(e) => setConfirmed(e.target.checked)}
            className="accent-brand mt-0.5"
          />
          <span>
            I understand this writes an auditable change to an allowlisted application setting. No
            pricing, trial or commercial policy value is affected.
          </span>
        </label>

        <div className="flex justify-end gap-2">
          <button type="button" onClick={onClose} className={ghostButtonClass}>
            Cancel
          </button>
          <button
            type="button"
            disabled={!ready || pending}
            onClick={() =>
              onConfirm(
                setting.type === 'boolean' ? Boolean(value) : String(value).trim() || null,
                reason.trim()
              )
            }
            className={primaryButtonClass}
          >
            <CheckCircle2 className="w-4 h-4" />
            <span>{pending ? 'Saving…' : 'Save setting'}</span>
          </button>
        </div>
      </div>
    </PlatformModal>
  );
}
