'use client';

/** Effective permission overrides held by a delegated assignment. */
export interface AdministratorRow {
  id: string;
  assignment_id: string | null;
  name: string;
  email: string;
  email_verified: boolean;
  account_status: string;
  source: 'bootstrap' | 'database';
  is_protected_owner: boolean;
  role: string;
  role_label: string;
  access_status: string;
  access_status_label: string;
  granted_permissions: string[];
  revoked_permissions: string[];
  effective_permissions: string[];
  invited_at?: string | null;
  accepted_at?: string | null;
  activated_at?: string | null;
  suspended_at?: string | null;
  revoked_at?: string | null;
  last_reason?: string | null;
  assigned_at?: string | null;
  created_at?: string;
}

export interface AdministratorHistoryEntry {
  id: string;
  action: string;
  domain: string;
  subject_type: string;
  subject_id: string | null;
  subject_label: string | null;
  actor_id: string | null;
  actor_email: string | null;
  previous_values?: Record<string, unknown> | null;
  new_values?: Record<string, unknown> | null;
  reason?: string | null;
  created_at?: string | null;
}

export interface AdministratorDetail extends AdministratorRow {
  history: AdministratorHistoryEntry[];
  activity: AdministratorHistoryEntry[];
}

export interface PermissionCatalogue {
  groups: Array<{
    key: string;
    label: string;
    capabilities: Array<{
      key: string;
      label: string;
      description: string;
      baseline_roles: string[];
      grantable_roles: string[];
    }>;
  }>;
  roles: string[];
  delegatable_roles: string[];
  grantable: Record<string, string[]>;
}

export interface GovernanceOverview {
  protected_owners: number;
  assignments: {
    total: number;
    invited: number;
    active: number;
    suspended: number;
    revoked: number;
    awaiting_verification: number;
  };
  by_role: Record<string, number>;
  recent_activity: AdministratorHistoryEntry[];
}

export type SystemOperationStatus =
  | 'available'
  | 'blocked_environment'
  | 'blocked_disabled'
  | 'blocked_permission'
  | 'running';

export interface SystemOperationItem {
  key: string;
  name: string;
  description: string;
  purpose: string;
  risk: 'low' | 'medium' | 'high';
  type: 'seeder' | 'artisan';
  required_permission: string;
  execution_status: SystemOperationStatus;
  running: boolean;
  can_execute: boolean;
  environments: string[];
  environment: string;
  allowed_here: boolean;
  execution_count: number;
  last_run: SystemOperationRun | null;
}

export interface SystemOperationRun {
  id: string;
  operation_key: string;
  operation_name: string;
  risk: string;
  environment: string;
  actor_id: string | null;
  actor_email: string | null;
  status: 'queued' | 'running' | 'succeeded' | 'failed' | 'refused';
  started_at: string | null;
  completed_at: string | null;
  duration_ms: number | null;
  exit_code: number | null;
  output: string | null;
  error: string | null;
  reason: string | null;
}

export type AuditDomain =
  | 'financial'
  | 'ecosystem'
  | 'administrator'
  | 'settings'
  | 'system_operation';

export interface AuditEvent {
  id: string;
  domain: string;
  action: string;
  subject_type: string | null;
  subject_id: string | null;
  subject_label: string | null;
  actor_id: string | null;
  actor_email: string | null;
  previous_values?: Record<string, unknown> | null;
  new_values?: Record<string, unknown> | null;
  reason?: string | null;
  occurred_at: string | null;
  source: string;
}

export interface PlatformSettingDefinition {
  key: string;
  label: string;
  type: 'string' | 'boolean' | 'email';
  description: string;
  max?: number | null;
  value: string | boolean | null;
  default: string | boolean | null;
  updated_at?: string | null;
}

export interface PlatformSettingsPayload {
  editable: PlatformSettingDefinition[];
  environment: Array<{ key: string; label: string; value: unknown; editable: boolean }>;
  operational: Array<{ key: string; label: string; status: string; detail: string }>;
  server_access: { note: string; keys: string[] };
  read_only_notes: string[];
}
