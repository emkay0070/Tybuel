/**
 * PO-3 — Ecosystem & Commercial Management response types.
 *
 * These mirror the shapes produced by:
 *   - App\Services\PlatformEcosystemService
 *   - App\Services\PlatformPlanManagementService
 *   - Admin\PlatformEcosystemController / PlatformPlanController /
 *     PlatformSubscriptionController
 *
 * Read-only modules never invent fields the backend does not return; optional
 * fields mark values that only exist for a specific billing domain or record.
 */

export interface PlatformPageMeta {
  current_page: number;
  per_page: number;
  total: number;
  last_page: number;
}

export interface PlatformPaginated<T> {
  items: T[];
  meta: PlatformPageMeta;
}

// ── Overview ─────────────────────────────────────────────────────────────────

export interface PlatformPlanDistributionRow {
  plan_id: string;
  plan_name: string;
  provider_type: string;
  currency: string;
  subscriptions_count: number;
}

export interface PlatformEcosystemOverview {
  totals: {
    organizations: number;
    providers: number;
    locations: number;
    independent_specialists: number;
    customers: number;
  };
  subscriptions: {
    organization: { active: number; trialing: number; expired: number };
    specialist: { active: number; trialing: number; expired: number };
  };
  active_trials: { organization: number; specialist: number; total: number };
  package_distribution: {
    organization: PlatformPlanDistributionRow[];
    specialist: PlatformPlanDistributionRow[];
  };
  definitions: Record<string, string>;
}

// ── Subscriptions ────────────────────────────────────────────────────────────

export type PlatformBillingDomain = 'organization' | 'specialist';

export interface PlatformSubscriptionRow {
  id: string;
  plan_id: string | null;
  plan_name: string | null;
  plan_provider_type: string | null;
  status: string;
  billing_cycle: string | null;
  trial_ends_at: string | null;
  starts_at?: string | null;
  renews_at: string | null;
  ends_at: string | null;
  cancelled_at: string | null;
  created_at: string;
  is_grandfathered: boolean;
  scheduled_plan_id?: string | null;
  domain: PlatformBillingDomain;
  subscriber_id: string | null;
  subscriber_name: string | null;
  subscriber_status?: string | null;
}

export interface PlatformSubscriptionInvoice {
  id: string;
  invoice_number: string;
  status: string;
  billing_purpose?: string | null;
  billing_cycle?: string | null;
  currency: string;
  total: number;
  due_date?: string | null;
  period_starts_at?: string | null;
  period_ends_at?: string | null;
  expires_at: string | null;
  paid_at: string | null;
  payment_attempts?: number;
  created_at: string;
}

export interface PlatformSubscriptionDetail {
  subscription: PlatformSubscriptionRow;
  subscriber:
    | {
        kind: 'organization';
        id: string;
        name: string;
        slug: string;
        type: string;
        status: string;
        registered_at: string;
      }
    | {
        kind: 'specialist';
        id: string;
        name: string;
        handle: string | null;
        verification_status: string | null;
        active: boolean;
        registered_at: string;
      }
    | null;
  plan: {
    id: string;
    name: string;
    slug: string;
    provider_type: string;
    billing_domain: PlatformBillingDomain;
    monthly_price: number;
    yearly_price: number;
    currency: string;
    is_active: boolean;
  } | null;
  invoices: PlatformSubscriptionInvoice[];
  invoices_total: number;
  access: 'read-only';
}

// ── Organizations ────────────────────────────────────────────────────────────

export interface PlatformOrganizationRow {
  id: string;
  name: string;
  slug: string;
  type: string;
  status: string;
  email: string | null;
  owner: {
    kind: 'user' | 'specialist' | 'unassigned';
    id: string | null;
    name: string | null;
    email: string | null;
  };
  memberships_count: number;
  providers_count: number;
  locations_count: number;
  registered_at: string;
  subscription: PlatformSubscriptionRow | null;
  trial_status: 'none' | 'trialing' | 'trial_expired' | 'converted';
}

export interface PlatformAuditEntry {
  id: string;
  action: string;
  actor_name?: string | null;
  actor_email?: string | null;
  previous_values?: Record<string, unknown> | null;
  new_values?: Record<string, unknown> | null;
  reason?: string | null;
  created_at: string;
}

export interface PlatformOrganizationDetail {
  organization: {
    id: string;
    name: string;
    slug: string;
    type: string;
    status: string;
    email: string | null;
    phone: string | null;
    description: string | null;
    registered_at: string;
    owner: PlatformOrganizationRow['owner'] & { status?: string | null };
  };
  memberships: Array<{
    id: string;
    principal: 'user' | 'specialist';
    name: string | null;
    email: string | null;
    role: string;
    status: string;
    invited_at?: string | null;
    accepted_at?: string | null;
  }>;
  providers: Array<{
    id: string;
    display_name: string;
    slug: string;
    status: string;
    active: boolean;
    provider_type_key: string | null;
    provider_type_name: string | null;
    locations_count: number;
    created_at: string;
  }>;
  locations: Array<{
    id: string;
    name: string;
    city: string | null;
    country: string | null;
    is_primary: boolean;
    is_active: boolean;
    provider_id: string;
    provider_name: string;
  }>;
  locations_total: number;
  subscriptions: PlatformSubscriptionRow[];
  subscriptions_total: number;
  invoices: Array<{
    id: string;
    invoice_number: string;
    status: string;
    billing_purpose?: string | null;
    currency: string;
    total: number;
    due_date?: string | null;
    paid_at?: string | null;
    payment_attempts: number;
    created_at: string;
  }>;
  administrative_activity: PlatformAuditEntry[];
}

// ── Independent Specialists ──────────────────────────────────────────────────

export interface PlatformSpecialistRow {
  id: string;
  name: string;
  email: string | null;
  phone: string | null;
  handle: string | null;
  professional_category: string | null;
  specialties: string[];
  verification_status: string | null;
  verified_at: string | null;
  active: boolean;
  account: { id: string; email: string; is_active: boolean } | null;
  account_status: 'none' | 'active' | 'inactive';
  provider_id: string | null;
  provider_name: string | null;
  provider_type: string | null;
  is_independent: boolean;
  assignments_count: number;
  assignments_active_count: number;
  assigned_providers_count: number;
  assigned_locations_count: number;
  registered_at: string;
}

export interface PlatformSpecialistDetail {
  specialist: {
    id: string;
    name: string;
    email: string | null;
    phone: string | null;
    handle: string | null;
    headline: string | null;
    role: string | null;
    specialties: string[];
    verification_status: string | null;
    verified_at: string | null;
    active: boolean;
    registered_at: string;
  };
  account: {
    id: string;
    email: string;
    phone?: string | null;
    is_active: boolean;
    onboarding_completed_at?: string | null;
    created_at: string;
  } | null;
  provider: {
    id: string;
    display_name: string;
    slug: string;
    status: string;
    active: boolean;
    provider_type: string;
    provider_type_name: string | null;
  } | null;
  assignments: Array<{
    id: string;
    status: string;
    is_primary: boolean;
    starts_at?: string | null;
    ends_at?: string | null;
    provider_id: string;
    provider_name: string;
    provider_status: string;
    location_id: string | null;
    location_name: string | null;
    location_city: string | null;
  }>;
  subscriptions: PlatformSubscriptionRow[];
  trials: Array<{
    id: string;
    plan_id: string;
    plan_name: string | null;
    started_at?: string | null;
    trial_ends_at?: string | null;
    created_at: string;
  }>;
  invoices: PlatformSubscriptionInvoice[];
  verifications: Array<{
    id: string;
    status: string;
    previous_status?: string | null;
    reason?: string | null;
    reviewed_at?: string | null;
    expires_at?: string | null;
    created_at: string;
  }>;
  administrative_activity: PlatformAuditEntry[];
}

// ── Customers (privacy-conscious) ────────────────────────────────────────────

export interface PlatformCustomerRow {
  id: string;
  name: string;
  is_guest: boolean;
  email_masked: string | null;
  phone_masked: string | null;
  has_email: boolean;
  has_phone: boolean;
  has_portal_account: boolean;
  portal_email_verified: boolean;
  account_status: 'portal_verified' | 'portal_unverified' | 'no_portal_account';
  providers_count: number;
  bookings_count: number;
  registered_at: string;
}

export interface PlatformCustomerDetail {
  customer: {
    id: string;
    name: string;
    is_guest: boolean;
    guest_provider_id?: string | null;
    registered_at: string;
    email_masked: string | null;
    phone_masked: string | null;
    has_email: boolean;
    has_phone: boolean;
    contact_visibility: 'masked';
  };
  portal_account: {
    id: string;
    email_masked: string | null;
    email_verified: boolean;
    phone_verified: boolean;
    created_at?: string | null;
  } | null;
  account_status: 'portal_verified' | 'portal_unverified' | 'no_portal_account';
  providers: Array<{
    id: string;
    display_name: string;
    slug: string;
    status: string;
    provider_type_key?: string | null;
    visits: number;
    joined_at?: string | null;
  }>;
  providers_total: number;
  bookings_count: number;
  privacy_notice: string;
}

// ── Plans & Packages ─────────────────────────────────────────────────────────

export interface PlatformPlanRow {
  id: string;
  name: string;
  slug: string;
  description: string | null;
  provider_type: string;
  billing_domain: PlatformBillingDomain;
  monthly_price: number;
  yearly_price: number;
  currency: string;
  is_active: boolean;
  sort_order: number;
  support_level?: string | null;
  staff_limit: number;
  branches_limit: number;
  storage_limit_gb: number;
  entitlements_count: number;
  live_subscribers: { organization: number; specialist: number; total: number };
  created_at: string;
}

export interface PlatformPlanEntitlement {
  id?: string;
  resource_code: string;
  resource_name?: string | null;
  unit_label?: string | null;
  is_metered?: boolean | null;
  resource_type?: string | null;
  limit: number;
  reset_period: string | null;
  is_active: boolean;
}

export interface PlatformPlanDetail {
  plan: PlatformPlanRow;
  entitlements: PlatformPlanEntitlement[];
  live_subscribers: { organization: number; specialist: number; total: number };
  lifecycle_note: string;
}

export interface PlatformPlanCatalogues {
  provider_types: Array<{
    key: string;
    name: string;
    is_active: boolean;
    is_independent: boolean;
    billing_domain: PlatformBillingDomain;
  }>;
  capability_resources: Array<{
    code: string;
    name: string;
    description?: string | null;
    unit_label?: string | null;
    is_metered: boolean;
    type: string;
  }>;
  reset_periods: string[];
  supported_currencies: string[];
  billing_domains: Array<{ key: PlatformBillingDomain; label: string }>;
}
