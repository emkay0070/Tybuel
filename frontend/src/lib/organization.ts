/**
 * Organization Console — shared, presentation-only helpers.
 *
 * These helpers *interpret* the Organization context the backend already
 * resolved for the caller. They never grant access: authorization is always
 * enforced server-side by the `organization.context` middleware, which answers
 * 403 / 404 / 409 when the caller has no unambiguous, authorized Organization
 * context. The Console route re-verifies this independently (see
 * `useOrganizationConsole`), so a hidden navigation link is never the control.
 */

export const ORGANIZATION_CONSOLE_ROUTE = '/console';
export const ORGANIZATION_LOCATIONS_ROUTE = '/console/locations';
export const ORGANIZATION_PEOPLE_ROUTE = '/console/people';
export const ORGANIZATION_SETTINGS_ROUTE = '/console/settings';
export const ORGANIZATION_SUBSCRIPTION_ROUTE = '/settings/membership';

/** Server-resolved organization context shape returned under `organization_context`. */
export interface OrganizationContextData {
  organization_id: string | null;
  name: string | null;
  slug: string | null;
  type: string | null;
  status: string | null;
  role?: string | null;
  is_owner: boolean;
  is_admin: boolean;
  provider_count?: number | null;
  error: string | null;
}

/** A single Provider belonging to the Organization (organization-owned). */
export interface OrganizationProvider {
  id: string;
  display_name?: string | null;
  slug?: string | null;
  status?: string | null;
  /** Canonical provider type key (appended accessor on the Provider model). */
  type?: string | null;
  organization_id?: string | null;
  logo_url?: string | null;
  /** Snake/camel tolerant: Eloquent relation serialization varies by config. */
  primary_location?: OrganizationLocation | null;
  primaryLocation?: OrganizationLocation | null;
  provider_type?: { key?: string | null; display_name?: string | null } | null;
  providerType?: { key?: string | null; display_name?: string | null } | null;
}

export interface OrganizationLocation {
  id: string;
  name?: string | null;
  is_primary?: boolean;
}

/**
 * A Location belonging to one of the Organization's Providers, as returned by
 * `GET /v1/organization/locations`. Carries its parent Provider so the UI can
 * group Locations by the business that owns them.
 */
export interface OrganizationLocationEntry {
  id: string;
  name?: string | null;
  slug?: string | null;
  address?: string | null;
  city?: string | null;
  country?: string | null;
  is_primary?: boolean;
  is_active?: boolean;
  is_open?: boolean;
  accepting_online_bookings?: boolean;
  provider_id?: string | null;
  /** Parent business (Eloquent relation serialization key is `provider`). */
  provider?: OrganizationProvider | null;
}

export interface OrganizationDetail {
  id: string;
  name?: string | null;
  slug?: string | null;
  type?: string | null;
  status?: string | null;
  email?: string | null;
  phone?: string | null;
  description?: string | null;
  providers?: OrganizationProvider[];
}

/** Payload of `GET /v1/organization`. */
export interface OrganizationConsolePayload {
  organization: OrganizationDetail;
  /** The caller's governance membership inside this Organization. */
  membership?: {
    id?: string;
    role?: string | null;
    status?: string | null;
  } | null;
  context: OrganizationContextData;
}

/**
 * True when the server-resolved context grants Organization Console authority.
 * Provider-level roles (owner/manager/employee/receptionist) never satisfy this
 * — only an Organization owner/admin membership does.
 */
export function isOrganizationAdmin(context?: OrganizationContextData | null): boolean {
  if (!context) return false;
  if (context.error) return false;
  if (!context.organization_id) return false;
  return context.is_owner === true || context.is_admin === true;
}

/**
 * Resolve the Provider's primary location, tolerant of Eloquent's relation
 * key casing.
 */
export function providerPrimaryLocation(
  provider?: OrganizationProvider | null
): OrganizationLocation | null {
  if (!provider) return null;
  return provider.primary_location ?? provider.primaryLocation ?? null;
}

/** Human-readable provider type label, falling back to the type key. */
export function providerTypeLabel(provider?: OrganizationProvider | null): string | null {
  if (!provider) return null;
  const definition = provider.provider_type ?? provider.providerType ?? null;
  return definition?.display_name ?? definition?.key ?? provider.type ?? null;
}

/** Payload of `GET /v1/organization/locations`. */
export interface OrganizationLocationsPayload {
  organization_id?: string | null;
  locations: OrganizationLocationEntry[];
}

/**
 * Compose a Location's address line, tolerating any missing parts. Returns
 * null when no address information is available.
 */
export function formatLocationAddress(
  location?: OrganizationLocationEntry | null
): string | null {
  if (!location) return null;
  const parts = [location.address, location.city, location.country]
    .map((part) => (part ?? '').trim())
    .filter((part) => part.length > 0);
  return parts.length > 0 ? parts.join(', ') : null;
}

// -----------------------------------------------------------------------------
// Organization membership (People directory)
// -----------------------------------------------------------------------------

/** The User principal of a membership (dual-principal model). */
export interface OrganizationMemberUser {
  id?: number | string | null;
  name?: string | null;
  email?: string | null;
  status?: string | null;
}

/** The Specialist principal of a membership, nested under the account. */
export interface OrganizationMemberSpecialist {
  id?: string | null;
  name?: string | null;
  email?: string | null;
}

/** The SpecialistAccount principal of a membership (dual-principal model). */
export interface OrganizationMemberSpecialistAccount {
  id?: string | null;
  email?: string | null;
  specialist?: OrganizationMemberSpecialist | null;
}

/**
 * A single Organization membership as returned by `GET /v1/organization/members`.
 * References EITHER a User OR a SpecialistAccount — never both, never neither.
 * Role/status are Organization governance values, unrelated to Provider roles.
 */
export interface OrganizationMember {
  /** Membership row UUID — the only identifier used to mutate a membership. */
  id: string;
  organization_id?: string | null;
  user_id?: number | string | null;
  specialist_account_id?: string | null;
  role?: string | null;
  status?: string | null;
  invited_at?: string | null;
  accepted_at?: string | null;
  /**
   * Authoritative designation from the backend. Derived from the Organization's
   * owner identity columns, never from the role string. Designated owners
   * cannot be demoted or removed through ordinary membership management.
   */
  is_designated_owner?: boolean;
  user?: OrganizationMemberUser | null;
  /** Eloquent relation serialization key varies by config. */
  specialist_account?: OrganizationMemberSpecialistAccount | null;
  specialistAccount?: OrganizationMemberSpecialistAccount | null;
}

/**
 * The only Organization governance roles assignable through the ordinary
 * membership role endpoint. `org_owner` is intentionally excluded — ownership
 * changes exclusively through the transferOwnership workflow.
 */
export type OrganizationAssignableRole = 'org_admin' | 'org_member';

/**
 * Request body of `POST /v1/organization/members`.
 *
 * Identifies an **existing** TYBUEL account by email. The backend resolves it to
 * a User (preferred) or a Specialist sharing that address, so the client never
 * guesses or invents a principal identifier. Only the two ordinary roles are
 * accepted — `org_owner` is never assignable here.
 */
export interface OrganizationAddMemberRequest {
  email: string;
  role: OrganizationAssignableRole;
}

/** Payload of `GET /v1/organization/members`. */
export interface OrganizationMembersPayload {
  organization_id?: string | null;
  members: OrganizationMember[];
}

// -----------------------------------------------------------------------------
// Organization-wide operational access (M3-C2 read API)
// -----------------------------------------------------------------------------

export interface ProviderAccessLocation {
  id: string;
  name: string;
}

export interface MemberProviderAccess {
  provider_id: string;
  provider_name: string | null;
  provider_slug: string | null;
  role: string;
  authority_scope: string;
  locations: ProviderAccessLocation[];
}

export interface MemberSpecialistAssignment {
  provider_id: string;
  provider_name: string | null;
  provider_slug: string | null;
  role: string;
  status: string;
}

export interface OrganizationPersonProviderAccess {
  membership_id: string;
  provider_access: MemberProviderAccess[];
  specialist_assignments: MemberSpecialistAssignment[];
}

/** Payload of `GET /v1/organization/people/provider-access`. */
export interface OrganizationPeopleProviderAccessPayload {
  organization_id: string;
  people: OrganizationPersonProviderAccess[];
}

// -----------------------------------------------------------------------------
// Unified Organization Workforce Directory (M3-C4A / M3-C4B / M3-C5)
// -----------------------------------------------------------------------------

export type WorkforceIdentityType = 'user' | 'specialist' | 'staff_only';

export type ProviderOperationalRole = 'owner' | 'manager' | 'staff' | 'receptionist';

export type ProviderAuthorityScope = 'provider_wide' | 'location_scoped';

export interface WorkforceOrganizationMembership {
  membership_id: string;
  role: string;
  status: string;
  is_designated_owner: boolean;
}

export interface WorkforceProviderAccess extends MemberProviderAccess {
  provider_user_id: string;
}

export interface WorkforceStaffProfile {
  staff_id: string;
  provider_id: string;
  provider_name: string | null;
  provider_slug: string | null;
  name: string;
  email: string | null;
  phone: string | null;
  active: boolean;
  location: ProviderAccessLocation | null;
}

export interface WorkforceSpecialistAssignment {
  assignment_id: string;
  provider_id: string;
  provider_name: string | null;
  provider_slug: string | null;
  role: string;
  status: string;
}

export interface WorkforcePerson {
  id: string;
  identity_type: WorkforceIdentityType;
  name: string | null;
  email: string | null;
  organization_membership: WorkforceOrganizationMembership | null;
  provider_access: WorkforceProviderAccess[];
  staff_profiles: WorkforceStaffProfile[];
  specialist_assignments: WorkforceSpecialistAssignment[];
}

/** Payload of `GET /v1/organization/people/workforce`. */
export interface OrganizationWorkforcePayload {
  organization_id: string;
  people: WorkforcePerson[];
}

export interface GrantProviderAccessRequest {
  user_id: number;
  role: ProviderOperationalRole;
  authority_scope: ProviderAuthorityScope;
  location_ids?: string[];
}

export interface UpdateProviderAccessRequest {
  role?: ProviderOperationalRole;
  authority_scope?: ProviderAuthorityScope;
  location_ids?: string[];
}

export interface OrganizationProviderUserRecord {
  id: string;
  user_id: number;
  provider_id: string;
  role: ProviderOperationalRole;
  authority_scope: ProviderAuthorityScope;
  user?: OrganizationMemberUser | null;
  locations: ProviderAccessLocation[];
}

export interface OrganizationProviderAccessMutationPayload {
  message: string;
  provider_user: OrganizationProviderUserRecord;
}

export function workforceIdentityLabel(type: WorkforceIdentityType): string {
  switch (type) {
    case 'user':
      return 'User';
    case 'specialist':
      return 'Specialist';
    case 'staff_only':
      return 'Staff profile';
  }
}

export function extractUserIdFromWorkforceKey(id: string): number | null {
  if (!id.startsWith('user:')) return null;
  const parsed = Number(id.slice(5));
  return Number.isInteger(parsed) && parsed > 0 ? parsed : null;
}

// -----------------------------------------------------------------------------
// Organization Invitations (M3-E1 / M3-E2)
// -----------------------------------------------------------------------------

export type InvitationStatus = 'pending' | 'accepted' | 'expired' | 'revoked';

export interface OrganizationInvitation {
  id: string;
  organization_id?: string | null;
  provider_id?: string | null;
  location_id?: string | null;
  location_ids?: string[] | null;
  email: string | null;
  role: string;
  organization_role?: string | null;
  authority_scope?: string | null;
  status: InvitationStatus | string;
  expires_at?: string | null;
  accepted_at?: string | null;
  created_at?: string | null;
  provider?: {
    id: string;
    display_name?: string | null;
    slug?: string | null;
  } | null;
  location?: {
    id: string;
    name?: string | null;
  } | null;
}

export interface OrganizationInvitationsPayload {
  organization_id: string;
  invitations: OrganizationInvitation[];
}

export interface CreateOrganizationInvitationRequest {
  email: string;
  organization_role: OrganizationAssignableRole;
  provider_id?: string | null;
  provider_role?: ProviderOperationalRole | null;
  authority_scope?: ProviderAuthorityScope | null;
  location_ids?: string[];
}

export interface OrganizationInvitationMutationPayload {
  message: string;
  invitation: OrganizationInvitation;
  join_url: string;
  raw_token: string;
}

export interface TransferOrganizationOwnershipRequest {
  membership_id: string;
}

export interface TransferOrganizationOwnershipPayload {
  message: string;
  organization: OrganizationDetail;
}

export interface UpdateOrganizationRequest {
  name?: string;
  email?: string | null;
  phone?: string | null;
  description?: string | null;
}

export interface UpdateOrganizationPayload {
  message: string;
  organization: OrganizationDetail;
}

/** Human label for a Provider operational role (distinct from Organization roles). */
export function providerRoleLabel(role?: string | null): string {
  switch ((role ?? '').toLowerCase()) {
    case 'owner':
      return 'Provider Owner';
    case 'manager':
      return 'Manager';
    case 'staff':
      return 'Staff';
    case 'receptionist':
      return 'Receptionist';
    case 'admin':
      return 'Provider Admin';
    case 'specialist':
      return 'Specialist';
    default:
      return role ? role.charAt(0).toUpperCase() + role.slice(1) : 'Unknown';
  }
}

/** Human label for a ProviderUser authority_scope. */
export function authorityScopeLabel(scope?: string | null): string {
  switch (scope) {
    case 'provider_wide':
      return 'Provider-wide';
    case 'location_scoped':
      return 'Location-scoped';
    default:
      return scope ? scope : 'Unknown';
  }
}

/** Human label for a SpecialistAssignment role. */
export function specialistAssignmentRoleLabel(role?: string | null): string {
  switch ((role ?? '').toUpperCase()) {
    case 'OWNER':
      return 'Owner';
    case 'MANAGER':
      return 'Manager';
    case 'SENIOR_SPECIALIST':
      return 'Senior Specialist';
    case 'SPECIALIST':
      return 'Specialist';
    case 'TRAINEE':
      return 'Trainee';
    default:
      return role ? role : 'Unknown';
  }
}

/** Human label for a SpecialistAssignment status. */
export function specialistAssignmentStatusLabel(status?: string | null): string {
  switch ((status ?? '').toUpperCase()) {
    case 'ACTIVE':
      return 'Active';
    case 'INACTIVE':
      return 'Inactive';
    case 'TERMINATED':
      return 'Terminated';
    default:
      return status ? status : 'Unknown';
  }
}

/** Human label for an Organization governance role (never inferred from Provider roles). */
export function organizationRoleLabel(role?: string | null): string {
  switch (role) {
    case 'org_owner':
      return 'Owner';
    case 'org_admin':
      return 'Admin';
    case 'org_member':
      return 'Member';
    default:
      return role ? role : 'Unknown';
  }
}

/**
 * Resolve a membership's human-facing principal regardless of type.
 *
 * Decides the principal by which foreign key is populated, then reads the
 * matching relation — so a Specialist membership is never dropped and a
 * missing name/email degrades gracefully instead of assuming a User exists.
 */
export function memberPrincipal(member?: OrganizationMember | null): {
  type: 'user' | 'specialist';
  typeLabel: string;
  name: string;
  email: string | null;
} {
  if (!member) {
    return { type: 'user', typeLabel: 'User', name: 'Unknown member', email: null };
  }

  const specialistAccount = member.specialist_account ?? member.specialistAccount ?? null;
  const isSpecialist = member.specialist_account_id != null || specialistAccount != null;

  if (isSpecialist) {
    const specialist = specialistAccount?.specialist ?? null;
    const email = (specialist?.email || specialistAccount?.email || '').trim() || null;
    const name = (specialist?.name || '').trim() || email || 'Unnamed specialist';
    return { type: 'specialist', typeLabel: 'Specialist', name, email };
  }

  const email = (member.user?.email || '').trim() || null;
  const name = (member.user?.name || '').trim() || email || 'Unnamed member';
  return { type: 'user', typeLabel: 'User', name, email };
}

/** Initials for an avatar, derived from a display name. */
export function memberInitials(name: string): string {
  const parts = name.trim().split(/\s+/).filter(Boolean);
  if (parts.length === 0) return '?';
  if (parts.length === 1) return parts[0].slice(0, 2).toUpperCase();
  return (parts[0][0] + parts[parts.length - 1][0]).toUpperCase();
}

/** Subset of the `GET /v1/auth/user` payload that landing resolution needs. */
export interface AuthLandingPayload {
  next_route?: string | null;
  organization_context?: OrganizationContextData | null;
  platform_capabilities?: {
    role?: string | null;
    can_view_invoices?: boolean;
    can_verify_reject?: boolean;
    can_manage_payment_methods?: boolean;
  } | null;
  user?: {
    organizations?: Array<{ id?: string | null }>;
    providers?: Array<{ id?: string | null; organization_id?: string | null }>;
  } | null;
}

/**
 * Decide where an authenticated business principal should land.
 *
 * Verified platform administrators land in the dedicated `/platform` workspace.
 * Organization owners/admins land in the Console ONLY when their Organization
 * has multiple Providers (`provider_count > 1`). Single-Provider Organizations
 * default to the Business Workspace, regardless of Location count.
 *
 * This is gated to an unambiguous, server-authorized Organization context:
 *  - multiple Organization memberships never silently resolve to the first one;
 *    they require an explicit, persisted selection (`organization_id`).
 *  - a missing/errored context falls through to the backend's `next_route`.
 *
 * Provider-level users without Organization authority always fall through, so
 * existing Provider Workspace and onboarding routing is unchanged.
 */
export function resolveLandingRoute(
  payload: AuthLandingPayload | null | undefined
): string {
  const fallback: string = payload?.next_route || '/dashboard';

  if (payload?.platform_capabilities?.role) {
    return '/platform';
  }

  const context = payload?.organization_context;

  if (!isOrganizationAdmin(context)) return fallback;

  const providerCount =
    typeof context?.provider_count === 'number' && Number.isFinite(context.provider_count)
      ? context.provider_count
      : (() => {
          const providers = payload?.user?.providers ?? [];
          if (context?.organization_id) {
            const scoped = providers.filter((p) => p?.organization_id === context.organization_id);
            if (scoped.length > 0) return scoped.length;
          }
          return providers.length;
        })();

  if (providerCount <= 1) {
    return fallback;
  }

  const organizations = payload?.user?.organizations ?? [];

  // Multiple memberships: only route to the Console when the caller has made
  // an explicit selection that matches the resolved context.
  if (organizations.length > 1) {
    let selected: string | null = null;
    try {
      selected = localStorage.getItem('organization_id');
    } catch {
      selected = null;
    }
    if (!selected || selected !== context?.organization_id) {
      return fallback;
    }
  }

  return ORGANIZATION_CONSOLE_ROUTE;
}
