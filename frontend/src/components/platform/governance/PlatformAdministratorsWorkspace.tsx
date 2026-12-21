'use client';

import { useMemo, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import {
  CheckCircle2,
  Eye,
  Pencil,
  Plus,
  Search,
  Shield,
  ShieldAlert,
  ShieldOff,
  UserPlus,
} from 'lucide-react';
import { useRole } from '@/contexts/RoleContext';
import { apiClient } from '@/lib/api-client';
import { formatPlatformRoleLabel } from '@/lib/platform';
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
import type {
  AdministratorDetail,
  AdministratorRow,
  GovernanceOverview,
  PermissionCatalogue,
} from './types';
import type { PlatformPaginated } from '../ecosystem/types';

const ROLE_OPTIONS = ['platform_super_admin', 'developer', 'support'];

const STATUS_OPTIONS = ['', 'active', 'invited', 'suspended', 'revoked', 'none'];

function accessTone(status: string) {
  if (status === 'active' || status === 'protected') return 'ok' as const;
  if (status === 'invited') return 'brand' as const;
  if (status === 'suspended') return 'warn' as const;
  if (status === 'revoked') return 'bad' as const;
  return 'mute' as const;
}

function roleTone(role: string) {
  if (role === 'platform_owner') return 'brand' as const;
  if (role === 'platform_super_admin') return 'warn' as const;
  return 'mute' as const;
}

function formatDate(value?: string | null) {
  return value ? new Date(value).toLocaleString() : '—';
}

const SENSITIVE_KEY_PATTERN =
  /password|secret|token|credential|private_key|api_key|authorization|cookie|ssn|card_number|cvv/i;

/** Never render credential material, even if a legacy record contains it. */
function sanitizeValues(values: Record<string, unknown>) {
  const out: Record<string, unknown> = {};
  for (const [key, value] of Object.entries(values)) {
    out[key] = SENSITIVE_KEY_PATTERN.test(key) ? '[redacted]' : value;
  }
  return out;
}

/** Tri-state permission choice for one capability. */
type PermissionState = 'default' | 'grant' | 'revoke' | 'none';

export default function PlatformAdministratorsWorkspace() {
  const { platformCapabilities } = useRole();
  const queryClient = useQueryClient();

  const canView = !!platformCapabilities?.can_view_administrators;
  const canManage = !!platformCapabilities?.can_manage_administrators;
  const canViewOverview = !!platformCapabilities?.can_view_overview;

  const [search, setSearch] = useState('');
  const [roleFilter, setRoleFilter] = useState('');
  const [statusFilter, setStatusFilter] = useState('');
  const [page, setPage] = useState(1);

  const [selectedId, setSelectedId] = useState<string | null>(null);
  const [inviteOpen, setInviteOpen] = useState(false);

  const listQuery = useQuery<PlatformPaginated<AdministratorRow>>({
    queryKey: ['platform-administrators', search, roleFilter, statusFilter, page],
    queryFn: () =>
      apiClient.getPlatformAdministrators({
        search: search || undefined,
        role: roleFilter || undefined,
        status: statusFilter || undefined,
        page,
        per_page: 20,
      }),
    enabled: canView,
    retry: false,
  });

  const overviewQuery = useQuery<GovernanceOverview>({
    queryKey: ['platform-administrator-overview'],
    queryFn: () => apiClient.getPlatformAdministratorOverview(),
    enabled: canViewOverview,
    retry: false,
  });

  const catalogueQuery = useQuery<PermissionCatalogue>({
    queryKey: ['platform-permission-catalogue'],
    queryFn: () => apiClient.getPlatformPermissionCatalogue(),
    enabled: canView,
    retry: false,
  });

  const detailQuery = useQuery<AdministratorDetail>({
    queryKey: ['platform-administrator', selectedId],
    queryFn: () => apiClient.getPlatformAdministrator(selectedId as string),
    enabled: !!selectedId,
    retry: false,
  });

  const invalidate = () => {
    queryClient.invalidateQueries({ queryKey: ['platform-administrators'] });
    queryClient.invalidateQueries({ queryKey: ['platform-administrator'] });
    queryClient.invalidateQueries({ queryKey: ['platform-administrator-overview'] });
    queryClient.invalidateQueries({ queryKey: ['platform-administrator-invitation'] });
  };

  const inviteMutation = useMutation({
    mutationFn: apiClient.invitePlatformAdministrator.bind(apiClient),
    onSuccess: invalidate,
  });

  if (!canView) return <EcosystemForbidden module="Administrators & Permissions" />;

  const items = listQuery.data?.items ?? [];
  const meta = listQuery.data?.meta;
  const overview = overviewQuery.data;
  const detail = detailQuery.data;
  const catalogue = catalogueQuery.data;

  return (
    <div className="space-y-6">
      <header className="flex flex-wrap items-start justify-between gap-4">
        <div>
          <div className="inline-flex items-center gap-2 px-3 py-1 rounded-full bg-brand/15 text-brand-ink text-xs font-semibold mb-2">
            <Shield className="w-3.5 h-3.5" />
            <span>TYBUEL Platform Governance</span>
          </div>
          <h1 className="font-display text-2xl sm:text-3xl font-bold text-ink">
            Administrators &amp; Permissions
          </h1>
          <p className="text-sm text-ink-soft mt-1 max-w-3xl">
            Database-managed delegation of platform authority. The founding Platform Owner is a
            protected bootstrap identity and can never be reassigned, suspended or removed from
            here. Every change requires a reason and is written to the immutable audit log.
          </p>
        </div>
        <div className="flex flex-wrap items-center gap-2">
          <div className="inline-flex items-center gap-2 px-3 py-1.5 rounded-xl bg-panel border border-edge text-xs text-ink-soft">
            <Shield className="w-4 h-4 text-brand-ink" />
            <span>{meta ? `${meta.total} identities` : 'Loading…'}</span>
          </div>
          {canManage && (
            <button
              type="button"
              onClick={() => setInviteOpen(true)}
              className={`${primaryButtonClass} text-xs`}
            >
              <UserPlus className="w-4 h-4" />
              <span>Invite administrator</span>
            </button>
          )}
        </div>
      </header>

      {overview && (
        <section className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-3">
          {[
            { label: 'Protected owners', value: overview.protected_owners, tone: 'text-brand-ink' },
            { label: 'Active', value: overview.assignments.active, tone: 'text-ok' },
            { label: 'Invitations pending', value: overview.assignments.invited, tone: 'text-indigo-300' },
            { label: 'Awaiting verification', value: overview.assignments.awaiting_verification, tone: 'text-warn' },
            { label: 'Access suspended', value: overview.assignments.suspended, tone: 'text-warn' },
            { label: 'Access removed', value: overview.assignments.revoked, tone: 'text-bad' },
          ].map((cell) => (
            <div key={cell.label} className="bg-panel border border-edge rounded-2xl p-4 space-y-1">
              <p className="text-[10px] uppercase tracking-wide text-ink-mute">{cell.label}</p>
              <p className={`text-xl font-bold ${cell.tone}`}>{cell.value}</p>
            </div>
          ))}
        </section>
      )}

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
              placeholder="Search name or email…"
              className={`${inputClass} pl-9`}
            />
          </label>
          <select
            value={roleFilter}
            onChange={(e) => {
              setRoleFilter(e.target.value);
              setPage(1);
            }}
            className="px-3 py-2 rounded-xl bg-panel-2 border border-edge text-ink"
          >
            <option value="">All Roles</option>
            <option value="platform_owner">Platform Owner</option>
            {ROLE_OPTIONS.map((role) => (
              <option key={role} value={role}>
                {formatPlatformRoleLabel(role)}
              </option>
            ))}
          </select>
          <select
            value={statusFilter}
            onChange={(e) => {
              setStatusFilter(e.target.value);
              setPage(1);
            }}
            className="px-3 py-2 rounded-xl bg-panel-2 border border-edge text-ink"
          >
            <option value="">All Access States</option>
            {STATUS_OPTIONS.filter(Boolean).map((status) => (
              <option key={status} value={status}>
                {status === 'none' ? 'No assignment' : status}
              </option>
            ))}
          </select>
        </div>

        <div className="bg-panel border border-edge rounded-2xl overflow-hidden">
          {listQuery.isLoading ? (
            <LoadingRow label="Loading administrators…" />
          ) : items.length === 0 ? (
            <EmptyRow label="No administrators match the current filters." />
          ) : (
            <div className="divide-y divide-edge-soft">
              {items.map((row) => (
                <div
                  key={row.id}
                  className="p-4 flex flex-wrap items-start justify-between gap-4 text-xs"
                >
                  <div className="space-y-1.5 min-w-0">
                    <div className="flex flex-wrap items-center gap-2">
                      <span className="font-semibold text-ink text-sm">{row.name}</span>
                      <span className="text-ink-soft">{row.email}</span>
                      <EcosystemBadge tone={roleTone(row.role)}>{row.role_label}</EcosystemBadge>
                      <EcosystemBadge tone={accessTone(row.access_status)}>
                        {row.access_status_label}
                      </EcosystemBadge>
                      {!row.email_verified && <EcosystemBadge tone="warn">unverified</EcosystemBadge>}
                    </div>
                    <p className="text-ink-soft">
                      Effective permissions: <span className="text-ink">{row.effective_permissions.length}</span>
                      {row.granted_permissions.length > 0 && (
                        <> • {row.granted_permissions.length} granted</>
                      )}
                      {row.revoked_permissions.length > 0 && (
                        <> • {row.revoked_permissions.length} revoked</>
                      )}
                      <> • business account: {row.account_status}</>
                    </p>
                    {row.is_protected_owner && (
                      <p className="text-brand-ink">
                        Founding Platform Owner — protected bootstrap identity, never delegable.
                      </p>
                    )}
                  </div>

                  <div className="flex items-center gap-2 shrink-0">
                    <button
                      type="button"
                      onClick={() => setSelectedId(row.id)}
                      className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-panel-2 border border-edge text-ink-soft hover:text-ink font-semibold cursor-pointer"
                    >
                      <Eye className="w-3.5 h-3.5" />
                      <span>Details</span>
                    </button>
                  </div>
                </div>
              ))}
            </div>
          )}

          <PlatformPagination meta={meta} page={page} setPage={setPage} label="administrator" />
        </div>
      </section>

      {inviteOpen && (
        <InviteModal
          catalogue={catalogue}
          onClose={() => setInviteOpen(false)}
          onSubmit={(payload) => inviteMutation.mutateAsync(payload)}
          error={inviteMutation.error ? apiErrorMessage(inviteMutation.error, 'Invitation failed.') : null}
          resetting={() => inviteMutation.reset()}
        />
      )}

      {selectedId && (
        <PlatformModal
          title={detail?.name ?? 'Administrator'}
          subtitle={detail ? `${detail.email} • ${detail.role_label}` : 'Loading…'}
          onClose={() => setSelectedId(null)}
          maxWidth="max-w-4xl"
        >
          {detailQuery.isLoading ? (
            <LoadingRow label="Loading administrator detail…" />
          ) : !detail ? (
            <EmptyRow label="Administrator not found." />
          ) : (
            <AdministratorDetailBody
              detail={detail}
              catalogue={catalogue}
              canManage={canManage}
              onDone={invalidate}
            />
          )}
        </PlatformModal>
      )}
    </div>
  );
}

// ---------------------------------------------------------------------------
// Invite
// ---------------------------------------------------------------------------

function InviteModal({
  catalogue,
  onClose,
  onSubmit,
  error,
  resetting,
}: {
  catalogue?: PermissionCatalogue;
  onClose: () => void;
  onSubmit: (payload: {
    email: string;
    role: string;
    reason: string;
  }) => Promise<unknown>;
  error: string | null;
  resetting: () => void;
}) {
  const [email, setEmail] = useState('');
  const [role, setRole] = useState('support');
  const [reason, setReason] = useState('');
  const [confirmed, setConfirmed] = useState(false);
  const [submitting, setSubmitting] = useState(false);
  const [token, setToken] = useState<string | null>(null);
  const [localError, setLocalError] = useState<string | null>(null);

  const delegatable = catalogue?.delegatable_roles ?? ROLE_OPTIONS;

  const submit = async () => {
    setLocalError(null);
    if (!email.trim() || reason.trim().length < 3) {
      setLocalError('An email address and a reason (3+ characters) are required.');
      return;
    }
    if (!confirmed) {
      setLocalError('Confirm the appointment before sending the invitation.');
      return;
    }

    setSubmitting(true);
    try {
      const result = (await onSubmit({ email: email.trim(), role, reason: reason.trim() })) as {
        invitation_token?: string;
      };
      setToken(result?.invitation_token ?? null);
      resetting();
    } catch (err) {
      setLocalError(apiErrorMessage(err, 'Invitation failed.'));
    } finally {
      setSubmitting(false);
    }
  };

  if (token) {
    return (
      <PlatformModal title="Invitation created" onClose={onClose} maxWidth="max-w-xl">
        <ActionNotice kind="ok">
          The invitation is pending. Deliver the token to the invitee out of band — it is shown
          exactly once and is never stored in plain text.
        </ActionNotice>
        <div className="bg-panel-2 border border-edge rounded-xl p-3 space-y-2">
          <p className="text-ink-mute uppercase tracking-wider text-[10px] font-semibold">
            Single-use invitation token
          </p>
          <p className="font-mono text-ink break-all select-all">{token}</p>
        </div>
        <p className="text-[11px] text-ink-mute">
          The invitee accepts from their own authenticated session. Access activates only when
          their email address is verified — no password is ever generated or shared.
        </p>
        <div className="flex justify-end">
          <button type="button" onClick={onClose} className={ghostButtonClass}>
            Done
          </button>
        </div>
      </PlatformModal>
    );
  }

  return (
    <PlatformModal
      title="Invite an administrator"
      subtitle="Only existing TYBUEL accounts can be appointed — registration never grants platform authority."
      onClose={onClose}
      maxWidth="max-w-xl"
    >
      {(localError || error) && <ActionNotice kind="bad">{localError ?? error}</ActionNotice>}

      <div className="space-y-3">
        <label className="block space-y-1">
          <span className="text-ink-mute">Account email</span>
          <input
            value={email}
            onChange={(e) => setEmail(e.target.value)}
            placeholder="person@company.com"
            className={inputClass}
          />
        </label>

        <label className="block space-y-1">
          <span className="text-ink-mute">Delegated role</span>
          <select value={role} onChange={(e) => setRole(e.target.value)} className={inputClass}>
            {delegatable.map((r) => (
              <option key={r} value={r}>
                {formatPlatformRoleLabel(r)}
              </option>
            ))}
          </select>
        </label>

        <label className="block space-y-1">
          <span className="text-ink-mute">Reason (recorded in the audit log)</span>
          <textarea
            value={reason}
            onChange={(e) => setReason(e.target.value)}
            rows={2}
            placeholder="Why is this access being granted?"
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
            I understand this appoints a delegated administrator. The Platform Owner role cannot be
            delegated, and no password is created for the invitee.
          </span>
        </label>

        <div className="flex justify-end gap-2">
          <button type="button" onClick={onClose} className={ghostButtonClass}>
            Cancel
          </button>
          <button type="button" onClick={submit} disabled={submitting} className={primaryButtonClass}>
            <Plus className="w-4 h-4" />
            <span>{submitting ? 'Creating…' : 'Create invitation'}</span>
          </button>
        </div>
      </div>
    </PlatformModal>
  );
}

// ---------------------------------------------------------------------------
// Detail + management
// ---------------------------------------------------------------------------

function AdministratorDetailBody({
  detail,
  catalogue,
  canManage,
  onDone,
}: {
  detail: AdministratorDetail;
  catalogue?: PermissionCatalogue;
  canManage: boolean;
  onDone: () => void;
}) {
  const queryClient = useQueryClient();
  const [notice, setNotice] = useState<{ kind: 'ok' | 'bad'; text: string } | null>(null);
  const [editingPermissions, setEditingPermissions] = useState(false);

  const capabilityLabels = useMemo(() => {
    const map = new Map<string, { label: string; group: string }>();
    catalogue?.groups.forEach((group) =>
      group.capabilities.forEach((cap) =>
        map.set(cap.key, { label: cap.label, group: group.label })
      )
    );
    return map;
  }, [catalogue]);

  const invalidate = () => {
    queryClient.invalidateQueries({ queryKey: ['platform-administrators'] });
    queryClient.invalidateQueries({ queryKey: ['platform-administrator'] });
    queryClient.invalidateQueries({ queryKey: ['platform-administrator-overview'] });
    onDone();
  };

  const roleMutation = useMutation({
    mutationFn: (payload: { role: string; reason: string }) =>
      apiClient.updatePlatformAdministratorRole(detail.id, payload),
    onSuccess: () => {
      setNotice({ kind: 'ok', text: 'Role updated.' });
      invalidate();
    },
    onError: (err) => setNotice({ kind: 'bad', text: apiErrorMessage(err, 'Role update failed.') }),
  });

  const accessMutation = useMutation({
    mutationFn: (payload: { action: 'suspend' | 'reinstate' | 'revoke'; reason: string }) => {
      if (payload.action === 'suspend') {
        return apiClient.suspendPlatformAdministrator(detail.id, { reason: payload.reason });
      }
      if (payload.action === 'reinstate') {
        return apiClient.reinstatePlatformAdministrator(detail.id, { reason: payload.reason });
      }
      return apiClient.revokePlatformAdministrator(detail.id, { reason: payload.reason });
    },
    onSuccess: () => {
      setNotice({ kind: 'ok', text: 'Administrative access updated.' });
      invalidate();
    },
    onError: (err) =>
      setNotice({ kind: 'bad', text: apiErrorMessage(err, 'Access update failed.') }),
  });

  const permissionsMutation = useMutation({
    mutationFn: (payload: {
      granted_permissions: string[];
      revoked_permissions: string[];
      reason: string;
    }) => apiClient.updatePlatformAdministratorPermissions(detail.id, payload),
    onSuccess: () => {
      setNotice({ kind: 'ok', text: 'Permissions updated — effective on the next request.' });
      setEditingPermissions(false);
      invalidate();
    },
    onError: (err) =>
      setNotice({ kind: 'bad', text: apiErrorMessage(err, 'Permission update failed.') }),
  });

  const manageBlocked = !canManage || detail.is_protected_owner;

  return (
    <div className="space-y-4">
      {notice && <ActionNotice kind={notice.kind}>{notice.text}</ActionNotice>}

      <DetailSection title="Identity">
        <KeyValue label="Name" value={detail.name} />
        <KeyValue label="Email" value={detail.email} />
        <KeyValue
          label="Email verified"
          value={detail.email_verified ? 'Yes' : 'No — activation blocked'}
        />
        <KeyValue
          label="Business account status"
          value={
            <>
              {detail.account_status}{' '}
              <span className="text-ink-mute">
                (independent of administrative access)
              </span>
            </>
          }
        />
        <KeyValue label="Source" value={detail.source === 'bootstrap' ? 'PLATFORM_OWNERS bootstrap' : 'Database-managed assignment'} />
        <KeyValue label="Access state" value={<EcosystemBadge tone={accessTone(detail.access_status)}>{detail.access_status_label}</EcosystemBadge>} />
        <KeyValue label="Role" value={<EcosystemBadge tone={roleTone(detail.role)}>{detail.role_label}</EcosystemBadge>} />
        <KeyValue label="Invited" value={formatDate(detail.invited_at)} />
        <KeyValue label="Accepted" value={formatDate(detail.accepted_at)} />
        <KeyValue label="Activated" value={formatDate(detail.activated_at)} />
        <KeyValue label="Suspended" value={formatDate(detail.suspended_at)} />
        <KeyValue label="Removed" value={formatDate(detail.revoked_at)} />
        <KeyValue label="Last reason" value={detail.last_reason ?? '—'} />
      </DetailSection>

      <DetailSection
        title={`Effective permissions (${detail.effective_permissions.length})`}
      >
        {detail.effective_permissions.length === 0 ? (
          <p className="text-ink-mute">No platform permissions are currently effective.</p>
        ) : (
          <div className="flex flex-wrap gap-1.5">
            {detail.effective_permissions.map((cap) => (
              <EcosystemBadge key={cap} tone="ok" title={capabilityLabels.get(cap)?.group}>
                {capabilityLabels.get(cap)?.label ?? cap}
              </EcosystemBadge>
            ))}
          </div>
        )}
        {detail.revoked_permissions.length > 0 && (
          <div className="flex flex-wrap gap-1.5 pt-1">
            {detail.revoked_permissions.map((cap) => (
              <EcosystemBadge key={cap} tone="bad">
                revoked: {capabilityLabels.get(cap)?.label ?? cap}
              </EcosystemBadge>
            ))}
          </div>
        )}
        {detail.granted_permissions.length > 0 && (
          <div className="flex flex-wrap gap-1.5 pt-1">
            {detail.granted_permissions.map((cap) => (
              <EcosystemBadge key={cap} tone="brand">
                granted: {capabilityLabels.get(cap)?.label ?? cap}
              </EcosystemBadge>
            ))}
          </div>
        )}
      </DetailSection>

      {manageBlocked && (
        <div className="bg-panel-2 border border-edge-soft rounded-xl p-3 text-[11px] text-ink-mute">
          {detail.is_protected_owner
            ? 'The founding Platform Owner is protected: role, permissions and access cannot be changed from this workspace.'
            : 'Read-only view — managing administrators requires Platform Owner authority.'}
        </div>
      )}

      {!manageBlocked && (
        <ManagementPanel
          detail={detail}
          catalogue={catalogue}
          capabilityLabels={capabilityLabels}
          editingPermissions={editingPermissions}
          setEditingPermissions={setEditingPermissions}
          roleMutation={roleMutation}
          accessMutation={accessMutation}
          permissionsMutation={permissionsMutation}
        />
      )}

      <DetailSection title={`Assignment & activity history (${detail.history.length})`}>
        {detail.history.length === 0 ? (
          <p className="text-ink-mute">No administrative events recorded for this identity.</p>
        ) : (
          <div className="space-y-2">
            {detail.history.map((entry) => (
              <div key={entry.id} className="border-t border-edge-soft pt-2 first:border-0 first:pt-0">
                <div className="flex flex-wrap items-center justify-between gap-2">
                  <span className="font-semibold text-ink">{entry.action.replace(/_/g, ' ')}</span>
                  <span className="text-ink-mute">{formatDate(entry.created_at)}</span>
                </div>
                <p className="text-ink-soft">
                  by {entry.actor_email ?? 'system'}
                  {entry.reason ? ` • ${entry.reason}` : ''}
                </p>
                {entry.previous_values && (
                  <pre className="mt-1 text-[10px] text-ink-mute overflow-x-auto">
                    {JSON.stringify(sanitizeValues(entry.previous_values), null, 2)}
                  </pre>
                )}
                {entry.new_values && (
                  <pre className="mt-1 text-[10px] text-ink-mute overflow-x-auto">
                    {JSON.stringify(sanitizeValues(entry.new_values), null, 2)}
                  </pre>
                )}
              </div>
            ))}
          </div>
        )}
      </DetailSection>
    </div>
  );
}

/** Structural view of a react-query mutation — avoids brittle generic inference. */
interface RoleMutation {
  mutate: (payload: { role: string; reason: string }) => void;
  isPending: boolean;
}

interface AccessMutation {
  mutate: (payload: { action: 'suspend' | 'reinstate' | 'revoke'; reason: string }) => void;
  isPending: boolean;
}

interface PermissionsMutation {
  mutate: (payload: {
    granted_permissions: string[];
    revoked_permissions: string[];
    reason: string;
  }) => void;
  isPending: boolean;
}

function ManagementPanel({
  detail,
  catalogue,
  capabilityLabels,
  editingPermissions,
  setEditingPermissions,
  roleMutation,
  accessMutation,
  permissionsMutation,
}: {
  detail: AdministratorDetail;
  catalogue?: PermissionCatalogue;
  capabilityLabels: Map<string, { label: string; group: string }>;
  editingPermissions: boolean;
  setEditingPermissions: (value: boolean) => void;
  roleMutation: RoleMutation;
  accessMutation: AccessMutation;
  permissionsMutation: PermissionsMutation;
}) {
  const [role, setRole] = useState(detail.role);
  const [roleReason, setRoleReason] = useState('');
  const [roleConfirmed, setRoleConfirmed] = useState(false);

  const [accessAction, setAccessAction] = useState<'suspend' | 'reinstate' | 'revoke'>('suspend');
  const [accessReason, setAccessReason] = useState('');
  const [accessConfirmed, setAccessConfirmed] = useState(false);

  const [permissionReason, setPermissionReason] = useState('');
  const [permissionConfirmed, setPermissionConfirmed] = useState(false);

  /**
   * Only explicit user edits are stored. Everything else is derived from the
   * server-provided detail, so the panel stays correct even when the
   * catalogue resolves after the modal has opened.
   */
  const [overrides, setOverrides] = useState<Record<string, PermissionState>>({});

  const defaultState = (capKey: string): PermissionState => {
    if (detail.revoked_permissions.includes(capKey)) return 'revoke';
    if (detail.granted_permissions.includes(capKey)) return 'grant';
    return 'default';
  };

  const stateFor = (capKey: string) => overrides[capKey] ?? defaultState(capKey);

  const isActive = detail.access_status === 'active';
  const isSuspended = detail.access_status === 'suspended';

  const savePermissions = () => {
    const granted: string[] = [];
    const revoked: string[] = [];

    catalogue?.groups.forEach((group) =>
      group.capabilities.forEach((cap) => {
        const state = stateFor(cap.key);
        const inBaseline = cap.baseline_roles.includes(detail.role);
        const wasGranted = detail.granted_permissions.includes(cap.key);
        const wasRevoked = detail.revoked_permissions.includes(cap.key);

        if (state === 'grant') granted.push(cap.key);
        if (state === 'revoke' && (inBaseline || wasGranted || wasRevoked)) {
          revoked.push(cap.key);
        }
      })
    );

    permissionsMutation.mutate({
      granted_permissions: granted,
      revoked_permissions: revoked,
      reason: permissionReason.trim(),
    });
  };

  return (
    <div className="space-y-3">
      {/* Role */}
      <div className="bg-panel-2 border border-edge-soft rounded-xl p-3 space-y-2">
        <p className="text-ink-mute uppercase tracking-wider text-[10px] font-semibold">
          Change delegated role
        </p>
        <div className="flex flex-wrap gap-2">
          <select
            value={role}
            onChange={(e) => {
              setRole(e.target.value);
              setRoleConfirmed(false);
            }}
            className={`${inputClass} flex-1 min-w-40`}
          >
            {(catalogue?.delegatable_roles ?? ROLE_OPTIONS).map((r) => (
              <option key={r} value={r}>
                {formatPlatformRoleLabel(r)}
              </option>
            ))}
          </select>
          <input
            value={roleReason}
            onChange={(e) => setRoleReason(e.target.value)}
            placeholder="Reason (required)"
            className={`${inputClass} flex-1 min-w-40`}
          />
          <button
            type="button"
            disabled={
              roleMutation.isPending ||
              roleReason.trim().length < 3 ||
              !roleConfirmed ||
              role === detail.role
            }
            onClick={() => roleMutation.mutate({ role, reason: roleReason.trim() })}
            className={primaryButtonClass}
          >
            <Pencil className="w-3.5 h-3.5" />
            <span>Apply role</span>
          </button>
        </div>

        <label className="flex items-start gap-2 text-ink-soft cursor-pointer">
          <input
            type="checkbox"
            checked={roleConfirmed}
            onChange={(e) => setRoleConfirmed(e.target.checked)}
            className="accent-brand mt-0.5"
          />
          <span>
            I confirm this reassigns the delegated role from{' '}
            <span className="text-ink">{detail.role_label}</span> to{' '}
            <span className="text-ink">{formatPlatformRoleLabel(role)}</span>. The Platform Owner
            role cannot be assigned here.
          </span>
        </label>

        <p className="text-[11px] text-ink-mute">
          Grants outside the approved boundary for the new role are dropped automatically.
        </p>
      </div>

      {/* Permissions */}
      <div className="bg-panel-2 border border-edge-soft rounded-xl p-3 space-y-2">
        <div className="flex items-center justify-between gap-2">
          <p className="text-ink-mute uppercase tracking-wider text-[10px] font-semibold">
            Permission overrides
          </p>
          {!editingPermissions && (
            <button
              type="button"
              onClick={() => setEditingPermissions(true)}
              className={ghostButtonClass}
            >
              Edit permissions
            </button>
          )}
        </div>

        {!editingPermissions ? (
          <p className="text-[11px] text-ink-soft">
            {detail.revoked_permissions.length} revoked • {detail.granted_permissions.length} granted
            relative to the {detail.role_label} baseline.
          </p>
        ) : (
          <div className="space-y-2">
            <div className="max-h-72 overflow-y-auto space-y-1.5 pr-1">
              {catalogue?.groups.map((group) => (
                <div key={group.key} className="space-y-1">
                  <p className="text-[10px] uppercase tracking-wide text-ink-mute">{group.label}</p>
                  {group.capabilities.map((cap) => {
                    const state = stateFor(cap.key);
                    const inBaseline = cap.baseline_roles.includes(detail.role);
                    const grantable = cap.grantable_roles.includes(detail.role);

                    return (
                      <div
                        key={cap.key}
                        className="flex items-center justify-between gap-2 bg-panel border border-edge-soft rounded-lg px-2 py-1.5"
                      >
                        <div className="min-w-0">
                          <p className="text-ink truncate">
                            {capabilityLabels.get(cap.key)?.label ?? cap.key}
                          </p>
                          <p className="text-[10px] text-ink-mute truncate">
                            {cap.key}
                            {inBaseline && ' • in role baseline'}
                            {grantable && ' • grantable'}
                          </p>
                        </div>
                        <select
                          value={state}
                          onChange={(e) =>
                            setOverrides((prev) => ({
                              ...prev,
                              [cap.key]: e.target.value as PermissionState,
                            }))
                          }
                          className="px-2 py-1 rounded-lg bg-panel-2 border border-edge text-ink text-[11px]"
                        >
                          <option value="default">
                            {inBaseline ? 'Role default (allowed)' : 'Not granted'}
                          </option>
                          {(grantable || state === 'grant') && !inBaseline && (
                            <option value="grant">Grant</option>
                          )}
                          {(inBaseline ||
                            detail.granted_permissions.includes(cap.key) ||
                            detail.revoked_permissions.includes(cap.key) ||
                            state === 'revoke') && <option value="revoke">Revoke</option>}
                          {state === 'grant' && !grantable && !inBaseline && (
                            <option value="grant">Grant (not allowed)</option>
                          )}
                        </select>
                      </div>
                    );
                  })}
                </div>
              ))}
            </div>

            <label className="block space-y-1">
              <span className="text-ink-mute">Reason (required)</span>
              <input
                value={permissionReason}
                onChange={(e) => setPermissionReason(e.target.value)}
                placeholder="Why are these permissions changing?"
                className={inputClass}
              />
            </label>

            <label className="flex items-start gap-2 text-ink-soft cursor-pointer">
              <input
                type="checkbox"
                checked={permissionConfirmed}
                onChange={(e) => setPermissionConfirmed(e.target.checked)}
                className="accent-brand mt-0.5"
              />
              <span>
                I understand these changes take effect on the administrator&apos;s next protected
                request — no logout is required.
              </span>
            </label>

            <div className="flex justify-end gap-2">
              <button
                type="button"
                onClick={() => setEditingPermissions(false)}
                className={ghostButtonClass}
              >
                Cancel
              </button>
              <button
                type="button"
                disabled={
                  permissionsMutation.isPending ||
                  permissionReason.trim().length < 3 ||
                  !permissionConfirmed
                }
                onClick={savePermissions}
                className={primaryButtonClass}
              >
                <CheckCircle2 className="w-3.5 h-3.5" />
                <span>Save permissions</span>
              </button>
            </div>
          </div>
        )}
      </div>

      {/* Access lifecycle */}
      <div className="bg-panel-2 border border-edge-soft rounded-xl p-3 space-y-2">
        <p className="text-ink-mute uppercase tracking-wider text-[10px] font-semibold">
          Administrative access
        </p>
        <div className="flex flex-wrap gap-2">
          <select
            value={accessAction}
            onChange={(e) => {
              setAccessAction(e.target.value as 'suspend' | 'reinstate' | 'revoke');
              setAccessConfirmed(false);
            }}
            className={`${inputClass} flex-1 min-w-40`}
          >
            <option value="suspend" disabled={!isActive}>
              Suspend access {!isActive && '(active only)'}
            </option>
            <option value="reinstate" disabled={!isSuspended}>
              Reinstate access {!isSuspended && '(suspended only)'}
            </option>
            <option value="revoke">Remove access entirely</option>
          </select>
          <input
            value={accessReason}
            onChange={(e) => setAccessReason(e.target.value)}
            placeholder="Reason (required)"
            className={`${inputClass} flex-1 min-w-40`}
          />
        </div>

        <label className="flex items-start gap-2 text-ink-soft cursor-pointer">
          <input
            type="checkbox"
            checked={accessConfirmed}
            onChange={(e) => setAccessConfirmed(e.target.checked)}
            className="accent-brand mt-0.5"
          />
          <span>
            {accessAction === 'revoke'
              ? 'I understand this removes the delegated access immediately (the underlying user account is untouched).'
              : 'I understand this changes administrative access only — the person’s business account is unaffected.'}
          </span>
        </label>

        <div className="flex justify-end">
          <button
            type="button"
            disabled={
              accessMutation.isPending || accessReason.trim().length < 3 || !accessConfirmed
            }
            onClick={() =>
              accessMutation.mutate({ action: accessAction, reason: accessReason.trim() })
            }
            className={
              accessAction === 'revoke'
                ? 'inline-flex items-center gap-2 px-3 py-2 rounded-xl bg-bad/15 border border-bad/40 text-bad font-semibold disabled:opacity-40 cursor-pointer'
                : primaryButtonClass
            }
          >
            {accessAction === 'revoke' ? (
              <ShieldOff className="w-4 h-4" />
            ) : accessAction === 'suspend' ? (
              <ShieldAlert className="w-4 h-4" />
            ) : (
              <Shield className="w-4 h-4" />
            )}
            <span>
              {accessAction === 'suspend'
                ? 'Suspend access'
                : accessAction === 'reinstate'
                  ? 'Reinstate access'
                  : 'Remove access'}
            </span>
          </button>
        </div>
      </div>
    </div>
  );
}
