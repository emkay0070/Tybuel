import axios, { AxiosInstance, AxiosError, InternalAxiosRequestConfig } from 'axios';
import type {
  OrganizationAddMemberRequest,
  OrganizationPeopleProviderAccessPayload,
  OrganizationWorkforcePayload,
  GrantProviderAccessRequest,
  UpdateProviderAccessRequest,
  OrganizationProviderAccessMutationPayload,
  OrganizationInvitationsPayload,
  CreateOrganizationInvitationRequest,
  OrganizationInvitationMutationPayload,
  OrganizationInvitation,
  TransferOrganizationOwnershipRequest,
  TransferOrganizationOwnershipPayload,
  UpdateOrganizationRequest,
  UpdateOrganizationPayload,
} from './organization';

// Extend Axios config to include custom location context option
interface CustomAxiosRequestConfig extends InternalAxiosRequestConfig {
  mediaActor?: 'business'|'specialist'|'platform';
  includeLocationContext?: boolean;
}

const API_BASE_URL = process.env.NEXT_PUBLIC_API_URL || '/backend/api';

const UUID_REGEX = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;
const INVALID_ID_SEGMENTS = new Set(['null', 'undefined', '0', 'NaN', '']);

function isValidIdSegment(segment: string): boolean {
  if (!segment) return false;
  if (INVALID_ID_SEGMENTS.has(segment.toLowerCase())) return false;
  // If it's exactly 36 chars, check if it's a UUID
  if (segment.length === 36 && UUID_REGEX.test(segment)) return true;
  // Otherwise allow digits (IDs), UUIDs, and long alphanumeric tokens (invitations)
  return /^\d+$/.test(segment) || UUID_REGEX.test(segment) || /^[A-Za-z0-9\-_]+$/.test(segment);
}

function validateUrlPathSegments(url: string | undefined): { ok: true } | { ok: false; reason: string } {
  if (!url) return { ok: true };
  const pathOnly = url.split('?')[0];
  const segments = pathOnly.split('/').filter(Boolean);
  for (let i = 0; i < segments.length - 1; i++) {
    const current = segments[i];
    const next = segments[i + 1];
    const pluralResource = /^(salons|staff|customers|bookings|services|profiles|specialists|invitations|plans|invoices|schedules|schedule-exceptions|add-ons|methods|website-configurations|media)$/i;
    const singularOrSpecific = /^(schedules|health|booking-config|availability|specialists|staff|services|bookings|profiles|check-slug|create|upload|upload-base64)$/i;
    const looksLikeIdPosition =
      (pluralResource.test(current) && !singularOrSpecific.test(next)) ||
      (current === 'v1' && pluralResource.test(segments[i + 1] ?? '') && segments[i + 2] && !singularOrSpecific.test(segments[i + 2]));
    if (pluralResource.test(current) && next && !singularOrSpecific.test(next)) {
      if (!isValidIdSegment(next)) {
        return { ok: false, reason: `Invalid resource ID '${next}' in URL path '${url}'` };
      }
    }
  }
  return { ok: true };
}

class ApiClient {
  private client: AxiosInstance;

  constructor() {
    this.client = axios.create({
      baseURL: API_BASE_URL,
    });

    this.client.interceptors.request.use(
      (config: CustomAxiosRequestConfig) => {
        let token = localStorage.getItem('auth_token');
        const specialistToken = localStorage.getItem('specialist_auth_token');
        const isPlatformAdminRequest = !!config.url?.includes('/v1/admin/');
        const isOnPlatformRoute =
          typeof window !== 'undefined' && window.location.pathname.startsWith('/platform');

        // If the request explicitly targets the specialist portal, use the specialist token instead
        if (config.mediaActor) {
          token = config.mediaActor === 'specialist' ? specialistToken : token;
          if (!token) throw new Error('Sign in again to access media.');
        } else if (config.url?.includes('/specialist-portal/')) {
          token = specialistToken || token;
        } else if (!token && specialistToken && !isPlatformAdminRequest && !isOnPlatformRoute) {
          // Fallback to specialist token if no main auth token exists (e.g., for media uploads during onboarding)
          token = specialistToken;
        }

        if (token) {
          config.headers.Authorization = `Bearer ${token}`;
        }

        // --- Context headers propagation (TYBUEL Phase 1) ---
        // Commercial establishment owner requests: attach Organization, Provider, and Location headers
        // Specialist portal and Platform Administration requests are completely isolated and untouched
        const isSpecialistPortalRequest = config.url?.includes('/specialist-portal/');

        if (!isSpecialistPortalRequest && !isPlatformAdminRequest && (!config.mediaActor || config.mediaActor === 'business')) {
          // 1. Organization Context (governance layer)
          const organizationId = localStorage.getItem('organization_id');
          if (organizationId && isValidIdSegment(organizationId)) {
            config.headers['X-Organization-Id'] ??= organizationId;
          }

          // 2. Provider Context (business/tenant layer)
          const providerId = localStorage.getItem('provider_id');
          if (providerId && isValidIdSegment(providerId)) {
            config.headers['X-Provider-Id'] ??= providerId;
          }

          // 3. Location Context (physical operating context)
          // Attached when explicitly requested via includeLocationContext === true
          // or automatically for location-sensitive operational endpoints,
          // unless explicitly disabled (includeLocationContext === false).
          const locationId = localStorage.getItem('location_id');
          const isExplicitlyDisabled = config.includeLocationContext === false;
          const isExplicitlyEnabled = config.includeLocationContext === true;

          const isLocationSensitiveEndpoint = !!config.url && (
            config.url.includes('/bookings') ||
            config.url.includes('/transactions') ||
            config.url.includes('/floor/') ||
            config.url.includes('/analytics') ||
            config.url.includes('/pulse') ||
            config.url.includes('/schedule-exceptions') ||
            config.url.includes('/assignable-specialists')
          );

          if (!isExplicitlyDisabled && (isExplicitlyEnabled || isLocationSensitiveEndpoint)) {
            if (locationId && isValidIdSegment(locationId)) {
              config.headers['X-Location-Id'] = locationId;
            } else if (locationId === 'all') {
              config.headers['X-Location-Id'] = 'all';
            }
          }
        }
        
        // Don't set Content-Type for FormData - let axios set it with boundary
        if (config.data instanceof FormData) {
          delete config.headers['Content-Type'];
        }
        
        const check = validateUrlPathSegments(config.url);
        if (!check.ok) {
          const err = new Error(check.reason);
          (err as any).code = 'ERR_INVALID_RESOURCE_ID';
          console.error('[ApiClient] Blocked request:', check.reason);
          return Promise.reject(err);
        }
        return config;
      },
      (error) => Promise.reject(error)
    );

    this.client.interceptors.response.use(
      (response) => response,
      (error: AxiosError) => {
        if (error.response?.status === 401) {
          if (typeof window !== 'undefined') {
            // Only redirect if the failed request was explicitly for the specialist portal
            if ((error.config as CustomAxiosRequestConfig)?.mediaActor === 'specialist' || error.config?.url?.includes('/specialist-portal/')) {
              localStorage.removeItem('specialist_auth_token');
              if (!window.location.pathname.startsWith('/specialist-portal/login')) {
                window.location.href = '/specialist-portal/login';
              }
            } else {
              // Otherwise, it was a staff/admin request that failed
              localStorage.removeItem('auth_token');
              const path = window.location.pathname;
              const isAuthEntry =
                path.startsWith('/login') ||
                path.startsWith('/portal') ||
                path.startsWith('/specialist-portal') ||
                path.startsWith('/platform/login');
              // Don't interrupt if they are already on an authentication entry point.
              if (!isAuthEntry) {
                // Platform workspace failures return to the dedicated Platform
                // Gate; every other journey keeps the existing business login.
                window.location.href = path.startsWith('/platform')
                  ? '/platform/login'
                  : '/login';
              }
            }
          }
        }

        // ── Typed provider-context 403s (PR-2 D3) ──────────────────────────
        // ResolveProviderContext distinguishes four conditions with a `code`.
        // Two of them have an unambiguous recovery path (finish provisioning)
        // and are routed there exactly once; the two access/invalid-context
        // codes are deliberately NOT redirected here — they must surface the
        // page's own access-denied state and can never bounce the caller into
        // another workspace. The pathname guard prevents any redirect loop.
        if (error.response?.status === 403 && typeof window !== 'undefined') {
          const body = error.response.data as { code?: string; redirect?: string } | undefined;
          const code = body?.code;
          const path = window.location.pathname;
          const isRecoveryCode =
            code === 'ONBOARDING_REQUIRED' || code === 'PROVIDER_CONTEXT_MISSING';
          const alreadyThere = path.startsWith('/onboarding') || path.startsWith('/login');

          if (isRecoveryCode && !alreadyThere) {
            window.location.replace(body?.redirect && body.redirect.startsWith('/')
              ? body.redirect
              : '/onboarding');
          }
        }

        // ── CE-3: entitlement denials ─────────────────────────────────────
        // OrganizationCapabilityMiddleware (and the branding payload check)
        // return 403 with {capability, required_plan, upgrade_info}. Convert
        // them into a structured error so gated UI renders an upgrade prompt
        // instead of a broken page. No restricted data is ever present.
        if (error.response?.status === 403) {
          const body = error.response.data as
            | { capability?: string; required_plan?: string; message?: string; upgrade_info?: string }
            | undefined;
          if (body?.capability) {
            const denial = new Error(body.upgrade_info || body.message || 'This feature requires a higher plan.');
            (denial as any).code = 'ENTITLEMENT_DENIED';
            (denial as any).capability = body.capability;
            (denial as any).required_plan = body.required_plan;
            return Promise.reject(denial);
          }
        }

        return Promise.reject(error);
      }
    );
  }

  // Auth endpoints
  async login(email: string, password: string) {
    const response = await this.client.post('/v1/auth/login', { email, password });
    const { token } = response.data;
    // A new principal must never inherit the previous account's workspace
    // context — stale provider/organization/location ids would be sent as
    // X-Provider-Id / X-Organization-Id headers and get denied (403) until
    // RoleContext repopulates them for THIS account.
    localStorage.removeItem('provider_id');
    localStorage.removeItem('organization_id');
    localStorage.removeItem('location_id');
    localStorage.setItem('auth_token', token);
    // Return full payload so callers can use next_route, status, etc.
    return response.data;
  }

  /**
   * Dedicated TYBUEL Platform Administration sign-in.
   *
   * Backed by a stricter endpoint than the ordinary business login: the
   * identity must have a verified email and an authorized platform governance
   * role, otherwise the server rejects the attempt (403/422) and no token is
   * issued. Reuses the same `auth_token` store because the principal is the
   * same User identity.
   */
  async platformLogin(email: string, password: string) {
    const response = await this.client.post('/v1/platform/login', { email, password });
    const { token } = response.data;
    localStorage.setItem('auth_token', token);
    return response.data;
  }

  async register(data: {
    email: string;
    password: string;
    name: string;
    journey?: 'customer' | 'specialist' | 'business' | 'salon';
  }) {
    const response = await this.client.post('/v1/auth/register', data);
    const { token } = response.data;

    // Same rule as login: never inherit a previous account's workspace context.
    localStorage.removeItem('provider_id');
    localStorage.removeItem('organization_id');
    localStorage.removeItem('location_id');

    if (data.journey === 'specialist') {
      localStorage.setItem('specialist_auth_token', token);
    } else if (data.journey === 'customer') {
      localStorage.setItem('portal_auth_token', token);
    } else {
      localStorage.setItem('auth_token', token);
    }

    // Return full payload so callers can use next_route, status, etc.
    return response.data;
  }

  async logout() {
    try {
      await this.client.post('/v1/auth/logout');
    } finally {
      localStorage.removeItem('auth_token');
    }
  }

  async forgotPassword(email: string) {
    const response = await this.client.post('/v1/auth/forgot-password', { email });
    return response.data;
  }

  // Business categories (public - for onboarding)
  // `launch` restricts results to the business types enabled for the current
  // launch (the Business entry), keeping registered-but-unreleased types hidden.
  async getBusinessCategories(options?: { providerType?: string; launch?: boolean }) {
    const params: Record<string, string | number> = {};
    if (options?.providerType) params.provider_type = options.providerType;
    if (options?.launch) params.launch = 1;
    const response = await this.client.get('/v1/business-categories', { params });
    return response.data;
  }

  // Professions (public reference — the craft list used by the team step)
  async getProfessions() {
    const response = await this.client.get('/v1/professions');
    return response.data;
  }

  // Returns { user, status, current_step, next_route, provider_authorities, provider_type_context }
  async getCurrentUser() {
    const response = await this.client.get('/v1/auth/user');
    return response.data;
  }

  // Organization (commercial governance) endpoints.
  // Ownership/authorization is resolved server-side from the authenticated
  // membership context — never from a client-supplied Organization id.
  async getOrganization() {
    const response = await this.client.get('/v1/organization');
    return response.data;
  }

  async updateOrganization(
    payload: UpdateOrganizationRequest,
  ): Promise<UpdateOrganizationPayload> {
    const response = await this.client.patch('/v1/organization', payload);
    return response.data;
  }

  async getOrganizationProviders() {
    const response = await this.client.get('/v1/organization/providers');
    return response.data;
  }

  async createOrganizationProvider(data: {
    name: string;
    category_slug: string;
    address: string;
    location_name?: string;
    city?: string;
    country?: string;
    phone?: string;
    email?: string;
    description?: string;
    timezone?: string;
  }) {
    const response = await this.client.post('/v1/organization/providers', data);
    return response.data;
  }

  async getOrganizationLocations() {
    const response = await this.client.get('/v1/organization/locations');
    return response.data;
  }

  async updateOrganizationLocation(
    locationId: string,
    data: {
      name?: string;
      address?: string;
      city?: string | null;
      country?: string | null;
      phone?: string | null;
      email?: string | null;
      timezone?: string | null;
      description?: string | null;
      is_active?: boolean;
      is_open?: boolean;
      accepting_online_bookings?: boolean;
    }
  ) {
    const response = await this.client.patch(`/v1/organization/locations/${locationId}`, data);
    return response.data;
  }

  async getOrganizationLocationSchedules(locationId: string) {
    const response = await this.client.get(`/v1/organization/locations/${locationId}/schedules`);
    return response.data;
  }

  async updateOrganizationLocationSchedules(
    locationId: string,
    schedules: Array<{
      day_of_week: string;
      open_time: string | null;
      close_time: string | null;
      is_closed: boolean;
    }>
  ) {
    const response = await this.client.put(`/v1/organization/locations/${locationId}/schedules`, { schedules });
    return response.data;
  }

  async getOrganizationMembers() {
    const response = await this.client.get('/v1/organization/members');
    return response.data;
  }

  /**
   * Read-only Provider operational access and Specialist assignments for
   * Organization members, keyed by `membership_id`.
   */
  async getOrganizationPeopleProviderAccess(): Promise<OrganizationPeopleProviderAccessPayload> {
    const response = await this.client.get<OrganizationPeopleProviderAccessPayload>('/v1/organization/people/provider-access');
    return response.data;
  }

  /**
   * Unified Organization workforce directory across all owned Providers.
   */
  async getOrganizationWorkforce(): Promise<OrganizationWorkforcePayload> {
    const response = await this.client.get<OrganizationWorkforcePayload>('/v1/organization/people/workforce');
    return response.data;
  }

  /**
   * Grant an active Organization member User operational access to a Provider.
   */
  async grantOrganizationProviderAccess(providerId: string, payload: GrantProviderAccessRequest): Promise<OrganizationProviderAccessMutationPayload> {
    const response = await this.client.post<OrganizationProviderAccessMutationPayload>('/v1/organization/providers/' + providerId + '/users', payload);
    return response.data;
  }

  /**
   * Update a ProviderUser's operational role and/or authority_scope.
   */
  async updateOrganizationProviderAccess(providerId: string, providerUserId: string, payload: UpdateProviderAccessRequest): Promise<OrganizationProviderAccessMutationPayload> {
    const response = await this.client.patch<OrganizationProviderAccessMutationPayload>('/v1/organization/providers/' + providerId + '/users/' + providerUserId, payload);
    return response.data;
  }

  /**
   * Synchronize Location assignments for a location_scoped ProviderUser.
   */
  async syncOrganizationProviderAccessLocations(providerId: string, providerUserId: string, locationIds: string[]): Promise<OrganizationProviderAccessMutationPayload> {
    const response = await this.client.put<OrganizationProviderAccessMutationPayload>('/v1/organization/providers/' + providerId + '/users/' + providerUserId + '/locations', { location_ids: locationIds });
    return response.data;
  }

  /**
   * Revoke a ProviderUser's operational access.
   */
  async revokeOrganizationProviderAccess(providerId: string, providerUserId: string): Promise<{ message: string }> {
    const response = await this.client.delete<{ message: string }>('/v1/organization/providers/' + providerId + '/users/' + providerUserId);
    return response.data;
  }

  async getOrganizationInvitations(): Promise<OrganizationInvitationsPayload> {
    const response = await this.client.get<OrganizationInvitationsPayload>('/v1/organization/invitations');
    return response.data;
  }

  async createOrganizationInvitation(payload: CreateOrganizationInvitationRequest): Promise<OrganizationInvitationMutationPayload> {
    const response = await this.client.post<OrganizationInvitationMutationPayload>('/v1/organization/invitations', payload);
    return response.data;
  }

  async resendOrganizationInvitation(invitationId: string): Promise<OrganizationInvitationMutationPayload> {
    const response = await this.client.post<OrganizationInvitationMutationPayload>('/v1/organization/invitations/' + invitationId + '/resend');
    return response.data;
  }

  async revokeOrganizationInvitation(invitationId: string): Promise<{ message: string; invitation: OrganizationInvitation }> {
    const response = await this.client.delete<{ message: string; invitation: OrganizationInvitation }>('/v1/organization/invitations/' + invitationId);
    return response.data;
  }

  async transferOrganizationOwnership(payload: TransferOrganizationOwnershipRequest): Promise<TransferOrganizationOwnershipPayload> {
    const response = await this.client.post<TransferOrganizationOwnershipPayload>('/v1/organization/transfer-ownership', payload);
    return response.data;
  }

  /**
   * Add an existing User or Specialist to the Organization.
   *
   * The backend resolves the principal from `email` (a User is preferred over a
   * Specialist sharing the same address) and records an active Organization
   * membership. This adds an **existing** TYBUEL account only — no new account is
   * created and no invitation is sent. `org_owner` is not assignable here;
   * ownership changes exclusively through the transferOwnership workflow.
   */
  async addOrganizationMember(payload: OrganizationAddMemberRequest) {
    const response = await this.client.post('/v1/organization/members', payload);
    return response.data;
  }

  /**
   * Change an Organization member's governance role.
   *
   * Keyed strictly by the membership UUID (`OrganizationMember.id`) — never a
   * user_id, specialist_account_id, email or other principal identifier. The
   * backend resolves the membership within the server-resolved Organization;
   * `org_owner` is not an assignable role (ownership changes only via transfer).
   */
  async updateOrganizationMemberRole(
    membershipId: string,
    role: 'org_admin' | 'org_member',
  ) {
    const response = await this.client.patch(
      `/v1/organization/members/${membershipId}/role`,
      { role },
    );
    return response.data;
  }

  /**
   * Revoke an Organization membership (hard delete).
   *
   * Keyed strictly by the membership UUID (`OrganizationMember.id`). Removes the
   * Organization membership only — a member's global User or Specialist identity
   * is untouched.
   */
  async removeOrganizationMember(membershipId: string) {
    const response = await this.client.delete(`/v1/organization/members/${membershipId}`);
    return response.data;
  }

  // Provider endpoints
  async getProviders() {
    const response = await this.client.get('/v1/providers');
    return response.data;
  }

  async getProvider(id: string) {
    const response = await this.client.get(`/v1/providers/${id}`);
    return response.data;
  }

  /**
   * CE-3: authoritative capability summary for a provider the current user
   * is attached to (CapabilityResolver — single source of truth).
   */
  async getProviderCapabilities(providerId: string) {
    const response = await this.client.get(`/v1/providers/${providerId}/capabilities`);
    return response.data;
  }

  async getProviderBySlug(slug: string) {
    const response = await this.client.get(`/v1/providers/${slug}`);
    return response.data;
  }

  async getPublicProviderExperience(slug: string) {
    const response = await this.client.get(`/v1/providers/${slug}/website`);
    return response.data?.provider;
  }

  async checkSlug(slug: string) {
    // Returns { available: boolean, slug: string, suggestions?: string[] }
    try {
      const response = await this.client.get('/v1/slug-availability', { params: { slug } });
      return response.data;
    } catch (e: any) {
      // Swallow 404/405 during development (route not yet available)
      if (e.response?.status === 404 || e.response?.status === 405) {
        return { available: true, slug };
      }
      throw e;
    }
  }

  async createProvider(data: any) {
    const response = await this.client.post('/v1/providers', data);
    return response.data;
  }

  async updateProvider(id: string, data: any) {
    const response = await this.client.put(`/v1/providers/${id}`, data);
    return response.data;
  }

  async deleteProvider(id: string) {
    await this.client.delete(`/v1/providers/${id}`);
  }

  async getProviderServices(slug: string) {
    const response = await this.client.get(`/v1/providers/${slug}/services`);
    // The show endpoint returns the full provider object with services nested
    return response.data?.services || response.data || [];
  }

  async getPublicBranchServices(providerIdOrSlug: string, locationId: string) {
    const response = await this.client.get(`/v1/providers/${providerIdOrSlug}/locations/${locationId}/public-services`);
    return Array.isArray(response.data) ? response.data : [];
  }

  async getProviderStaff(slug: string) {
    const response = await this.client.get(`/v1/providers/${slug}/staff`);
    // The show endpoint returns the full provider object with specialists nested
    return response.data?.specialists || response.data || [];
  }

  // Customer endpoints
  async clientDirectory(providerId: string, scope: string, id?: string) {
    const response = await this.client.get('/v1/client-directory' + (id ? '/' + encodeURIComponent(id) : ''), {
      headers: { 'X-Provider-Id': providerId, 'X-Location-Id': scope === 'unassigned' ? 'all' : scope },
      params: scope === 'unassigned' ? { scope } : undefined,
    });
    return response.data;
  }

  async getCustomers(params?: Record<string, any>) {
    // Customers endpoint uses explicit query parameters for filtering
    // No X-Location-Id header needed - controller validates location_id from query params
    const config: CustomAxiosRequestConfig = { includeLocationContext: false } as any;
    const response = await this.client.get('/v1/customers', { params, ...config });
    // Response structure: { customers: [], metadata: {} }
    // For backward compatibility, return customers array directly if metadata not present
    return response.data?.customers || response.data;
  }

  async getCustomer(id: string) {
    const config: CustomAxiosRequestConfig = { includeLocationContext: true } as any;
    const response = await this.client.get(`/v1/customers/${id}`, config);
    return response.data;
  }

  async createCustomer(data: any) {
    const config: CustomAxiosRequestConfig = { includeLocationContext: true } as any;
    const response = await this.client.post('/v1/customers', data, config);
    return response.data;
  }

  async updateCustomer(id: string, data: any) {
    const config: CustomAxiosRequestConfig = { includeLocationContext: true } as any;
    const response = await this.client.put(`/v1/customers/${id}`, data, config);
    return response.data;
  }

  async deleteCustomer(id: string) {
    const config: CustomAxiosRequestConfig = { includeLocationContext: true } as any;
    await this.client.delete(`/v1/customers/${id}`, config);
  }

  // Booking endpoints
  async getBookings(params?: Record<string, any>) {
    const response = await this.client.get('/v1/bookings', { params });
    return response.data;
  }

  async getBooking(id: string) {
    const response = await this.client.get(`/v1/bookings/${id}`);
    return response.data;
  }

  async createBooking(data: any) {
    const response = await this.client.post('/v1/bookings', data);
    return response.data;
  }

  async createBookingWithAccount(data: any) {
    const response = await this.client.post('/v1/bookings/with-account', data);
    return response.data;
  }

  async updateBooking(id: string, data: any) {
    const response = await this.client.put(`/v1/bookings/${id}`, data);
    return response.data;
  }

  async deleteBooking(id: string) {
    await this.client.delete(`/v1/bookings/${id}`);
  }

  async resolveBooking(id: string, data: any) {
    const response = await this.client.post(`/v1/bookings/${id}/resolve`, data);
    return response.data;
  }

  // Operational floor session lifecycle — employee self-execution (start /
  // complete / end-early) plus manager intervention. Authorization is enforced
  // server-side by SessionService against the active Specialist Assignment.
  async startBookingServiceSession(bookingId: string, bookingServiceId: string) {
    const response = await this.client.post(`/v1/bookings/${bookingId}/services/${bookingServiceId}/start`);
    return response.data;
  }

  async completeBookingServiceSession(bookingId: string, bookingServiceId: string) {
    const response = await this.client.post(`/v1/bookings/${bookingId}/services/${bookingServiceId}/complete`);
    return response.data;
  }

  async endBookingServiceSessionEarly(bookingId: string, bookingServiceId: string, reason: string) {
    const response = await this.client.post(
      `/v1/bookings/${bookingId}/services/${bookingServiceId}/end-early`,
      { reason },
    );
    return response.data;
  }

  async getBookingsNeedingResolution(params?: Record<string, any>) {
    const response = await this.client.get('/v1/bookings/needs-resolution', { params });
    return response.data;
  }

  async getProviderBookings(providerId: string) {
    const response = await this.client.get(`/v1/providers/${providerId}/bookings`);
    return response.data;
  }

  async getCustomerBookings(customerId: string) {
    const response = await this.client.get(`/v1/customers/${customerId}/bookings`);
    return response.data;
  }

  // Service endpoints
  async getServices(params?: Record<string, any>) {
    const response = await this.client.get('/v1/services', { params });
    return response.data;
  }

  async getPublicService(id: string) {
    const response = await this.client.get(`/v1/public/services/${encodeURIComponent(id)}`);
    return response.data;
  }

  async getService(id: string) {
    const response = await this.client.get(`/v1/services/${id}`);
    return response.data;
  }

  async createService(data: any | FormData) {
    const config = data instanceof FormData 
      ? { headers: { 'Content-Type': 'multipart/form-data' } } 
      : undefined;
    const response = await this.client.post('/v1/services', data, config);
    return response.data;
  }

  async updateService(id: string, data: any | FormData) {
    const config = data instanceof FormData 
      ? { headers: { 'Content-Type': 'multipart/form-data' } } 
      : undefined;
    
    // Note: Laravel can be tricky with PUT and multipart/form-data. 
    // It is often safer to send a POST request with a _method=PUT field when uploading files,
    // but we will try standard PUT first, or explicitly send as POST if FormData.
    if (data instanceof FormData) {
      data.append('_method', 'PUT');
      const response = await this.client.post(`/v1/services/${id}`, data, config);
      return response.data;
    }

    const response = await this.client.put(`/v1/services/${id}`, data, config);
    return response.data;
  }

  async deleteService(id: string) {
    await this.client.delete(`/v1/services/${id}`);
  }

  async getProviderServicesById(providerId: string) {
    const response = await this.client.get(`/v1/providers/${providerId}/services`);
    return response.data;
  }

  // Staff endpoints
  async getStaff(params?: Record<string, any>) {
    const response = await this.client.get('/v1/staff', { params });
    return response.data;
  }

  async getStaffMember(id: string) {
    const response = await this.client.get(`/v1/staff/${id}`);
    return response.data;
  }

  async createStaffMember(data: any) {
    const response = await this.client.post('/v1/staff', data);
    return response.data;
  }

  async updateStaffMember(id: string, data: any) {
    const response = await this.client.put(`/v1/staff/${id}`, data);
    return response.data;
  }

  async deleteStaffMember(id: string) {
    await this.client.delete(`/v1/staff/${id}`);
  }

  async getProviderStaffById(providerId: string) {
    const response = await this.client.get(`/v1/staff/by-provider/${providerId}`);
    return response.data;
  }

  // Profile endpoints
  async getProfiles() {
    const response = await this.client.get('/v1/profiles');
    return response.data;
  }

  async getProfile(id: string) {
    const response = await this.client.get(`/v1/profiles/${id}`);
    return response.data;
  }

  async createProfile(data: any) {
    const response = await this.client.post('/v1/profiles', data);
    return response.data;
  }

  async updateProfile(id: string, data: any) {
    const response = await this.client.put(`/v1/profiles/${id}`, data);
    return response.data;
  }

  async updateMe(data: any) {
    const response = await this.client.patch('/v1/me', data);
    return response.data;
  }

  async getMe() {
    const response = await this.client.get('/v1/me');
    return response.data;
  }

  async getPersonalPreferences() {
    const response = await this.client.get('/v1/me/preferences');
    return response.data;
  }

  async updatePersonalPreferences(data: Record<string, unknown>) {
    const response = await this.client.patch('/v1/me/preferences', data);
    return response.data;
  }

  async uploadProfilePhoto(file: File) {
    const formData = new FormData();
    formData.append('file', file);
    const response = await this.client.post('/v1/me/profile-photo', formData, {
      headers: {
        'Content-Type': 'multipart/form-data',
      },
    });
    return response.data;
  }

  async removeProfilePhoto() {
    const response = await this.client.delete('/v1/me/profile-photo');
    return response.data;
  }

  async changeMyPassword(data: { current_password: string; password: string; password_confirmation: string }) {
    const response = await this.client.post('/v1/me/password', data);
    return response.data;
  }

  async resendMyEmailVerification() {
    const response = await this.client.post('/v1/me/email/verification-notification');
    return response.data;
  }

  mediaRequest<T>(actor: 'business'|'specialist'|'platform', url: string, options: import('axios').AxiosRequestConfig) {
    const config = { ...options, url: '/v1'+url, mediaActor: actor, includeLocationContext: actor === 'business' };
    return this.client.request<T>(config).then(response => response.data);
  }

  async uploadProviderLogo(providerId: string, file: File) {
    const formData = new FormData();
    formData.append('_method', 'PUT');
    formData.append('logo', file);
    const response = await this.client.post(`/v1/providers/${providerId}`, formData);
    return response.data;
  }

  async removeProviderLogo(providerId: string) {
    const response = await this.client.delete(`/v1/providers/${providerId}/logo`);
    return response.data;
  }

  async uploadProviderCoverImage(providerId: string, file: File) {
    const formData = new FormData();
    formData.append('_method', 'PUT');
    formData.append('cover_image', file);
    const response = await this.client.post(`/v1/providers/${providerId}`, formData);
    return response.data;
  }

  async uploadBrandBackgroundImage(file: File) {
    const formData = new FormData();
    formData.append('background_image', file);
    const response = await this.client.put('/v1/brand-experience', formData, {
      headers: {
        'Content-Type': 'multipart/form-data',
      },
    });
    return response.data;
  }

  async galleryPreview(id: string) {
    const response = await this.client.get<Blob>('/v1/media/' + encodeURIComponent(id) + '/file', { responseType: 'blob' });
    return response.data;
  }

  async getGallery() {
    const response = await this.client.get('/v1/gallery');
    return response.data;
  }

  async uploadGalleryImage(file: File, altText?: string, caption?: string) {
    const formData = new FormData();
    formData.append('file', file);
    if (altText) formData.append('alt_text', altText);
    if (caption) formData.append('caption', caption);
    const response = await this.client.post('/v1/gallery', formData, {
      headers: {
        'Content-Type': 'multipart/form-data',
      },
    });
    return response.data;
  }

  async deleteGalleryImage(id: string) {
    const response = await this.client.delete(`/v1/gallery/${id}`);
    return response.data;
  }

  async deleteProfile(id: string) {
    await this.client.delete(`/v1/profiles/${id}`);
  }

  async getProviderProfiles(providerId: string) {
    const response = await this.client.get(`/v1/providers/${providerId}/profiles`);
    return response.data;
  }

  // Payments endpoints
  async getPaymentMethods(params?: Record<string, any>) {
    const response = await this.client.get('/v1/payment-methods', { params, headers:params?.provider_id?{'X-Provider-Id':params.provider_id}:{} });
    return response.data;
  }

  async editBusinessMethod(providerId: string, id: string, data: {display_name:string; is_primary?:boolean}) {
    await this.client.put('/v1/payment-methods/'+encodeURIComponent(id), data, {headers:{'X-Provider-Id':providerId}});
  }

  async bookingObligations(providerId:string, locationId:string|null, booking?:string) {
    const config = {includeLocationContext:false, params:{booking},
      headers:{'X-Provider-Id':providerId,'X-Location-Id':locationId || 'all'}};
    return (await this.client.get('/v1/transactions/obligations',config)).data;
  }

  async collectBooking(providerId:string, locationId:string|null, request:boolean,
    data:{booking_id:string;amount:string;currency:string;payment_method_id:string;idempotency_key:string}) {
    const config = {includeLocationContext:false,
      headers:{'X-Provider-Id':providerId,'X-Location-Id':locationId || 'all'}};
    return (await this.client.post(request?'/v1/payment-requests':'/v1/transactions',
      {...data,type:'payment',collection:true},config)).data;
  }

  async paymentPeriod(providerId:string, locationId:string | null | undefined, range?:{from:string;to:string}) {
    const config = {
      includeLocationContext:false,
      params: {workspace:1,...range},
      headers: {'X-Provider-Id':providerId,'X-Location-Id':locationId || 'all'},
    };
    const response = await this.client.get('/v1/transactions',config);
    return response.data;
  }

  async addPaymentMethod(data: any) {
    const response = await this.client.post('/v1/payment-methods', data, {headers:data.provider_id?{'X-Provider-Id':data.provider_id}:{}});
    return response.data;
  }

  async getOperationalDashboard(organizationId: string, providerId: string, locationId: string | null): Promise<import('./dashboard').OperationalDashboardPayload> {
    const response = await this.client.get('/v1/dashboard/operations', {
      headers: { 'X-Organization-Id': organizationId, 'X-Provider-Id': providerId, 'X-Location-Id': locationId || 'all' },
    });
    return response.data;
  }

  async getTransactions(params?: Record<string, any>) {
    const response = await this.client.get('/v1/transactions', { params });
    return response.data;
  }

  async getTransactionSummary(params?: Record<string, any>) {
    const response = await this.client.get('/v1/transactions/summary', { params });
    return response.data;
  }

  // BRX — Business Records Experience (read-only aggregation).
  // These endpoints never introduce new authoritative data; they expose the
  // same bookings, service sessions, transactions, ledger entries and
  // documents already reachable from their own workspaces, assembled into one
  // shared record experience. Server-side authorization is identical.
  private recordsConfig(params?: Record<string, any>) {
    const config: CustomAxiosRequestConfig = { includeLocationContext: true, params } as any;
    return config;
  }

  async getRecords(params?: Record<string, any>) {
    const response = await this.client.get('/v1/records', this.recordsConfig(params));
    return response.data;
  }

  async getRecordBookings(params?: Record<string, any>) {
    const response = await this.client.get('/v1/records/bookings', this.recordsConfig(params));
    return response.data;
  }

  async getBookingRecord(id: string) {
    const response = await this.client.get(`/v1/records/bookings/${id}`, this.recordsConfig());
    return response.data;
  }

  async getFinancialRecords(params?: Record<string, any>) {
    const response = await this.client.get('/v1/records/financial', this.recordsConfig(params));
    return response.data;
  }

  async getFinancialRecord(id: string) {
    const response = await this.client.get(`/v1/records/financial/${id}`, this.recordsConfig());
    return response.data;
  }

  async getServiceRecords(params?: Record<string, any>) {
    const response = await this.client.get('/v1/records/services', this.recordsConfig(params));
    return response.data;
  }

  async getServiceRecord(id: string) {
    const response = await this.client.get(`/v1/records/services/${id}`, this.recordsConfig());
    return response.data;
  }

  async getRecordDocuments(params?: Record<string, any>) {
    const response = await this.client.get('/v1/records/documents', this.recordsConfig(params));
    return response.data;
  }

  async getSettlements(params?: Record<string, any>) {
    const response = await this.client.get('/v1/settlements', { params, headers:params?.provider_id?{'X-Provider-Id':params.provider_id}:{} });
    return response.data;
  }

  async requestPayment(data: any) {
    const response = await this.client.post('/v1/payment-requests', data);
    return response.data;
  }

  async verifySalonPayment(reference: string) {
    const response = await this.client.post('/v1/payments/salon/verify', { reference });
    return response.data;
  }

  async getCustomerPaymentStatus(bookingId: string) {
    const response = await this.client.get('/payments/customer/status', {
      params: { booking_id: bookingId },
    });
    return response.data;
  }

  async recordManualTransaction(data: any, scope?:{providerId:string;locationId?:string|null}) {
    const config=scope?{includeLocationContext:false,headers:{'X-Provider-Id':scope.providerId,'X-Location-Id':scope.locationId || 'all'}}:undefined;
    const response = await this.client.post('/v1/transactions', data, config);
    return response.data;
  }

  // Analytics endpoints
  async getAnalytics(params?: Record<string, any>) {
    const config = { params, includeLocationContext:false,
      headers:{'X-Provider-Id':params?.provider_id,'X-Location-Id':params?.location_id || 'all'} };
    const response = await this.client.get('/v1/analytics', config);
    return response.data;
  }

  async getIntelligence(scope?:{providerId?:string|null;locationId?:string|null}) {
    const config = scope ? {includeLocationContext:false,
      headers:{'X-Provider-Id':scope.providerId,'X-Location-Id':scope.locationId || 'all'}} : undefined;
    const response = await this.client.get('/v1/analytics/intelligence', config);
    return response.data;
  }

  async getLocationHealth(locationId: string) {
    const response = await this.client.get(`/v1/locations/${locationId}/health`);
    return response.data;
  }

  async copilotChat(message: string, context?: any) {
    const response = await this.client.post('/v1/copilot/chat', { message, context });
    return response.data;
  }

  // Platform Admin endpoints
  async getPlatformStats() {
    const response = await this.client.get('/v1/admin/platform-stats');
    return response.data;
  }

  async getHealthMetrics() {
    const response = await this.client.get('/v1/admin/health-metrics');
    return response.data;
  }

  async getRevenueData() {
    const response = await this.client.get('/v1/admin/revenue-data');
    return response.data;
  }

  async getSupportTickets() {
    const response = await this.client.get('/v1/admin/support-tickets');
    return response.data;
  }

  async getRecentActivity() {
    const response = await this.client.get('/v1/admin/recent-activity');
    return response.data;
  }

  async getSystemAlerts() {
    const response = await this.client.get('/v1/admin/system-alerts');
    return response.data;
  }

  // Membership endpoints
  async getMembership() {
    const response = await this.client.get('/v1/membership');
    return response.data;
  }

  async getMembershipPlans(providerType: string) {
    const response = await this.client.get('/v1/membership/plans', {
      params: { provider_type: providerType }
    });
    return response.data;
  }

  async getMembershipPlan(id: string) {
    const response = await this.client.get(`/v1/membership/plans/${id}`);
    return response.data;
  }

  async getMembershipUsage() {
    const response = await this.client.get('/v1/membership/usage');
    return response.data;
  }

  async getMembershipInvoices() {
    const response = await this.client.get('/v1/membership/invoices');
    return response.data;
  }

  async getMembershipInvoice(id: string) {
    const response = await this.client.get(`/v1/membership/invoices/${id}`);
    return response.data;
  }

  async getMembershipTimeline() {
    const response = await this.client.get('/v1/membership/timeline');
    return response.data;
  }

  async changeMembershipPlan(planId: string, billingCycle?: 'monthly' | 'yearly') {
    const response = await this.client.post('/v1/membership/change-plan', { plan_id: planId, ...(billingCycle ? { billing_cycle: billingCycle } : {}) });
    return response.data;
  }

  async cancelMembership(reason?: string) {
    const response = await this.client.post('/v1/membership/cancel', { reason });
    return response.data;
  }

  async resumeMembership() {
    const response = await this.client.post('/v1/membership/resume');
    return response.data;
  }

  async startMembershipTrial(planId: string) {
    const response = await this.client.post('/v1/membership/start-trial', { plan_id: planId });
    return response.data;
  }

  /**
   * Start a paid-plan checkout for the caller's Organization.
   *
   * Ownership is resolved server-side from the authenticated membership
   * context — a client-supplied Organization or Provider id is never used for
   * payment ownership. The response carries the gateway `payment_link` (the
   * hand-off) and the `reference` that must be used to verify the payment.
   */
  async startMembershipCheckout(payload: {
    plan_id: string;
    billing_cycle: 'monthly' | 'yearly';
    email: string;
    customer_name?: string;
    customer_phone?: string;
    intent?: 'upgrade' | 'renewal' | 'cycle_change' | 'reactivation' | 'trial_conversion' | 'initial_paid';
    gateway_channel?: 'mtn_momo' | 'airtel_money' | string;
  }) {
    const response = await this.client.post('/v1/membership/checkout', payload);
    return response.data;
  }

  /**
   * Server-side verification of a subscription payment by reference.
   *
   * This is the ONLY path that can activate a paid subscription. A redirect or
   * a success query parameter is never treated as proof of payment.
   */
  async verifyMembershipPayment(reference: string) {
    const response = await this.client.post('/v1/payments/platform/verify', { reference });
    return response.data;
  }

  /**
   * The Organization's resumable unpaid checkout, if any.
   *
   * Backend-backed recovery for an interrupted checkout: the Organization is
   * resolved server-side, so this works after the browser/session is lost.
   * Returns `{ has_pending_checkout, checkout }` (checkout is null when there is
   * nothing to continue).
   */
  async getPendingCheckout() {
    const response = await this.client.get('/v1/membership/checkout/pending');
    return response.data;
  }

  /**
   * Resume the Organization's existing pending checkout.
   *
   * Re-initialises a fresh gateway link for the SAME pending invoice (no new
   * subscription or invoice is created) and returns the hand-off link so the
   * buyer can complete the interrupted payment.
   */
  async resumeMembershipCheckout(payload: {
    invoiceId: string;
    email: string;
    customerName: string;
    customerPhone?: string;
    gatewayChannel?: 'mtn_momo' | 'airtel_money' | string;
  }) {
    const response = await this.client.post('/v1/payments/platform/initialize', {
      invoice_id: payload.invoiceId,
      email: payload.email,
      customer_name: payload.customerName,
      customer_phone: payload.customerPhone,
      gateway_channel: payload.gatewayChannel,
    });
    return response.data;
  }

  // Portal account endpoints
  async createPortalAccount(data: { email: string; password: string; phone: string; provider_id: string; name?: string }) {
    const response = await this.client.post('/v1/portal/create', data);
    return response.data;
  }

  async portalLogin(data: { email: string; password: string }) {
    const response = await this.client.post('/v1/portal/login', data);
    return response.data;
  }

  async sendPortalInvitation(customerId: string) {
    const response = await this.client.post('/v1/portal/send-invitation', { customer_id: customerId });
    return response.data;
  }

  async acceptPortalInvitation(data: { invitation_token: string; email: string; password: string }) {
    const response = await this.client.post('/v1/portal/accept-invitation', data);
    return response.data;
  }

  // Onboarding endpoints
  async getOnboardingSession() {
    const response = await this.client.get('/v1/onboarding');
    return response.data;
  }

  async saveOnboardingDraft(step: string, data: any) {
    const response = await this.client.post('/v1/onboarding/draft', { step, data });
    return response.data;
  }

  /**
   * Persist the canonical wizard scene so a refresh resumes on the same
   * scene (PR-2 D9). The cursor is independent of draft_data.
   */
  async saveOnboardingScene(scene: string) {
    const response = await this.client.post('/v1/onboarding/scene', { scene });
    return response.data;
  }

  async completeOnboarding() {
    const response = await this.client.post('/v1/onboarding/complete');
    return response.data;
  }

  /**
   * Create an additional Location (branch) for a Provider through the
   * Organization Console (PR-2 D7). Enforces Organization ownership, admin
   * authority and the plan's BRANCH entitlement server-side; on capacity
   * exhaustion the 403 carries `error: 'BRANCH_LIMIT_EXCEEDED'` plus the
   * authoritative limit/usage numbers and the entered details stay in the
   * caller's form.
   */
  async createLocation(data: {
    provider_id: string;
    name: string;
    address: string;
    city?: string;
    country?: string;
    lat?: number;
    lng?: number;
    phone?: string;
    email?: string;
    timezone?: string;
  }) {
    const response = await this.client.post('/v1/organization/locations', data);
    return response.data;
  }

  // Notification preferences endpoints
  async getNotificationPreferences() {
    const response = await this.client.get('/v1/notification-preferences');
    return response.data;
  }

  async updateNotificationPreferences(preferences: any) {
    const response = await this.client.put('/v1/notification-preferences', preferences);
    return response.data;
  }

  // Add-ons endpoints
  async getAddOns() {
    const response = await this.client.get('/v1/add-ons');
    return response.data;
  }

  // Public catalogue (no auth) — pricing page
  async getPublicPlans(providerType: string = 'salon') {
    const response = await this.client.get('/v1/public/plans', {
      params: { provider_type: providerType },
    });
    return response.data;
  }

  async purchaseAddOn(data: {
    product_code: string;
    payment_method_id?: string;
    payment_channel?: 'gateway' | 'manual_deposit';
    quantity?: number;
  }) {
    const response = await this.client.post('/v1/add-ons/purchase', data);
    return response.data;
  }

  // Booking config endpoints
  async getBookingConfig(providerId: string) {
    const response = await this.client.get(`/v1/providers/${providerId}/booking-config`);
    return response.data;
  }

  async updateBookingConfig(providerId: string, config: any) {
    const response = await this.client.put(`/v1/providers/${providerId}/booking-config`, config);
    return response.data;
  }

  async getLocationBookingConfig(locationId: string) {
    const response = await this.client.get(`/v1/locations/${locationId}/booking-config`);
    return response.data;
  }

  async updateLocationBookingConfig(locationId: string, config: any) {
    const response = await this.client.put(`/v1/locations/${locationId}/booking-config`, config);
    return response.data;
  }

  async getLocationBranchServices(locationId: string) {
    const response = await this.client.get(`/v1/locations/${locationId}/branch-services`);
    return response.data;
  }

  async attachLocationBranchService(
    locationId: string,
    serviceId: string,
    payload?: { price_override?: number | null; duration_override?: number | null; notes?: string | null }
  ) {
    const response = await this.client.post(`/v1/locations/${locationId}/branch-services/${serviceId}`, payload ?? {});
    return response.data;
  }

  async updateLocationBranchService(
    locationId: string,
    serviceId: string,
    payload: { price_override?: number | null; duration_override?: number | null; notes?: string | null }
  ) {
    const response = await this.client.patch(`/v1/locations/${locationId}/branch-services/${serviceId}`, payload);
    return response.data;
  }

  async detachLocationBranchService(locationId: string, serviceId: string) {
    const response = await this.client.delete(`/v1/locations/${locationId}/branch-services/${serviceId}`);
    return response.data;
  }

  // Provider schedules endpoints
  async getProviderSchedules(providerId: string) {
    const response = await this.client.get(`/v1/providers/${providerId}/schedules`);
    return response.data;
  }

  async updateProviderSchedules(providerId: string, scheduleMode: string, schedules?: any) {
    const response = await this.client.put(`/v1/providers/${providerId}/schedules`, { schedule_mode: scheduleMode, schedules });
    return response.data;
  }

  async publishProviderSchedules(providerId: string) {
    const response = await this.client.post(`/v1/providers/${providerId}/schedules/publish`);
    return response.data;
  }

  // Schedule exceptions endpoints (location-scoped)
  async getScheduleExceptions(locationId: string, scope?: string, assignmentId?: string) {
    const params: any = {};
    if (scope) params.scope = scope;
    if (assignmentId) params.assignment_id = assignmentId;
    const response = await this.client.get(`/v1/locations/${locationId}/schedule-exceptions`, { params });
    return response.data;
  }

  async createScheduleException(locationId: string, payload: any) {
    const response = await this.client.post(`/v1/locations/${locationId}/schedule-exceptions`, payload);
    return response.data;
  }

  async updateScheduleException(locationId: string, id: string, data: any) {
    const response = await this.client.put(`/v1/locations/${locationId}/schedule-exceptions/${id}`, data);
    return response.data;
  }

  async deleteScheduleException(locationId: string, id: string) {
    await this.client.delete(`/v1/locations/${locationId}/schedule-exceptions/${id}`);
  }

  // Assignment schedule endpoints (location-scoped)
  async getAssignmentSchedule(locationId: string, specialistId: string) {
    const response = await this.client.get(`/v1/locations/${locationId}/specialists/${specialistId}/schedule`);
    return response.data;
  }

  async updateAssignmentSchedule(locationId: string, specialistId: string, scheduleMode: string, schedules?: any) {
    const response = await this.client.put(`/v1/locations/${locationId}/specialists/${specialistId}/schedule`, { schedule_mode: scheduleMode, schedules });
    return response.data;
  }

  // Provider specialists endpoints
  async getProviderById(providerId: string) {
    const response = await this.client.get(`/v1/providers/id/${providerId}`);
    return response.data;
  }

  async getProviderSpecialists(providerId: string): Promise<any> {
    // Use the authenticated route for providerId (UUID) - requires auth:sanctum
    try {
      const response = await this.client.get(`/v1/providers/${providerId}/specialists`);
      // The show endpoint returns the full provider object with specialists nested
      return response.data?.specialists || response.data || [];
    } catch (error: any) {
      console.warn('[getProviderSpecialists] UUID endpoint failed, this may be expected if providerId is invalid or endpoint requires provider context');
      throw error;
    }
  }

  async getProviderSpecialistsBySlug(slug: string): Promise<any> {
    // Use the public route for slug - no auth required
    const response = await this.client.get(`/v1/providers/${slug}/specialists`);
    // The show endpoint returns the full provider object with specialists nested
    return response.data?.specialists || response.data || [];
  }

  async getAssignableSpecialists(providerIdOrSlug: string, locationId?: string, serviceId?: string): Promise<any> {
    // Get operationally assignable specialists (requires active SpecialistAssignment)
    // This endpoint filters out dangling specialists without active assignments.
    // serviceId narrows the list to professionals allocated to that service
    // (canonical specialist_service relationship) — the booking eligibility
    // endpoint, not a general workforce directory.
    const params: any = {};
    if (locationId) {
      params.location_id = locationId;
    }
    if (serviceId) {
      params.service_id = serviceId;
    }
    const response = await this.client.get(`/v1/providers/${providerIdOrSlug}/assignable-specialists`, { params });
    return response.data || [];
  }

  async getProviderSpecialistsWithFallback(providerId?: string, slug?: string | null | undefined): Promise<any> {
    // Convert null to undefined for consistency
    const slugValue = slug === null ? undefined : slug;
    
    // Try UUID endpoint first if providerId is available (authenticated, more data)
    if (providerId) {
      try {
        return await this.getProviderSpecialists(providerId);
      } catch (error: any) {
        console.warn('[getProviderSpecialistsWithFallback] UUID endpoint failed, falling back to slug:', error.message);
        // Continue to slug fallback
      }
    }
    
    // Fallback to slug endpoint if available
    if (slugValue) {
      try {
        return await this.getProviderSpecialistsBySlug(slugValue);
      } catch (error: any) {
        console.error('[getProviderSpecialistsWithFallback] Slug endpoint also failed:', error.message);
        throw error;
      }
    }
    
    throw new Error('Either providerId or slug must be provided');
  }

  async updateProviderSpecialist(providerId: string, id: string, data: any) {
    const response = await this.client.put(`/v1/providers/${providerId}/specialists/${id}`, data);
    return response.data;
  }

  async removeProviderSpecialist(providerId: string, id: string) {
    await this.client.delete(`/v1/providers/${providerId}/specialists/${id}`);
  }

  // Invitation endpoints
  async createInvitation(data: { role: 'customer' | 'staff' | 'specialist' | 'manager' | 'receptionist', email?: string, target_id?: string, location_id?: string, profession_id?: string }) {
    const response = await this.client.post('/v1/invitations', data);
    return response.data;
  }

  async getInvitation(token: string) {
    const response = await this.client.get(`/v1/invitations/${token}`);
    return response.data;
  }

  async acceptInvitation(token: string, data: { name?: string; email?: string; password?: string }) {
    const response = await this.client.post(`/v1/invitations/${token}/accept`, data);
    return response.data;
  }

  // Customer lookup
  async lookupCustomer(phone: string, providerId?: string) {
    const payload: any = { phone };
    if (providerId) payload.provider_id = providerId;
    const response = await this.client.post('/v1/customers/lookup', payload);
    return response.data;
  }

  // Find customer details for booking prefill (booking-safe data only)
  async findCustomerDetails(phone: string, providerId?: string, locationId?: string) {
    const params: any = { phone };
    if (providerId) params.provider_id = providerId;
    if (locationId) params.location_id = locationId;
    const response = await this.client.post('/v1/customers/find-details', params);
    return response.data;
  }

  // Platform payments
  // Admin Platform Payments (MD-3)
  async getPendingInvoices() {
    const response = await this.client.get('/v1/admin/platform-payments/pending-invoices');
    return response.data;
  }

  async updatePlatformPaymentMethod(id: string, data: Record<string, unknown>) {
    const response = await this.client.put(`/v1/admin/platform-payments/payment-methods/${id}`, data);
    return response.data;
  }

  async createPlatformPaymentMethod(data: Record<string, unknown>) {
    const response = await this.client.post('/v1/admin/platform-payments/payment-methods', data);
    return response.data;
  }

  async getAdminPlatformOverview() {
    const response = await this.client.get('/v1/admin/platform-payments/overview');
    return response.data;
  }

  async getAdminPaymentQueue(params: {
    status?: string;
    domain?: string;
    payment_method_id?: string;
    currency?: string;
    environment?: string;
    date_from?: string;
    date_to?: string;
    search?: string;
    page?: number;
    per_page?: number;
  }) {
    const response = await this.client.get('/v1/admin/platform-payments/submissions', { params });
    return response.data;
  }

  async getAdminPaymentDetail(domain: string, paymentId: string) {
    const response = await this.client.get(`/v1/admin/platform-payments/submissions/${domain}/${paymentId}`);
    return response.data;
  }

  async approveAdminPayment(
    domain: string,
    paymentId: string,
    payload: {
      verified_amount: number;
      confirmed_funds_received: boolean;
      verification_notes?: string;
    }
  ) {
    const response = await this.client.post(
      `/v1/admin/platform-payments/submissions/${domain}/${paymentId}/approve`,
      payload
    );
    return response.data;
  }

  async rejectAdminPayment(
    domain: string,
    paymentId: string,
    payload: {
      rejection_reason: string;
      verification_notes?: string;
    }
  ) {
    const response = await this.client.post(
      `/v1/admin/platform-payments/submissions/${domain}/${paymentId}/reject`,
      payload
    );
    return response.data;
  }

  async getAdminPaymentAuditLogs(params: {
    domain?: string;
    action?: string;
    page?: number;
    per_page?: number;
  }) {
    const response = await this.client.get('/v1/admin/platform-payments/audit-logs', { params });
    return response.data;
  }

  async downloadAdminPaymentProof(domain: string, paymentId: string): Promise<Blob> {
    const response = await this.client.get(`/v1/admin/platform-payments/proofs/${domain}/${paymentId}`, {
      responseType: 'blob',
    });
    return response.data;
  }

  // PO-2: Unified invoice management (both billing domains)
  async getAdminInvoices(params: {
    domain?: string;
    status?: string;
    currency?: string;
    search?: string;
    date_from?: string;
    date_to?: string;
    page?: number;
    per_page?: number;
  }) {
    const response = await this.client.get('/v1/admin/platform-payments/invoices', { params });
    return response.data;
  }

  async getAdminInvoiceDetail(domain: string, invoiceId: string) {
    const response = await this.client.get(
      `/v1/admin/platform-payments/invoices/${domain}/${invoiceId}`
    );
    return response.data;
  }

  // PO-2: Financial reconciliation queue (received funds separate from activation)
  async getAdminReconciliationQueue(params: {
    domain?: string;
    status?: string;
    page?: number;
    per_page?: number;
  }) {
    const response = await this.client.get('/v1/admin/platform-payments/reconciliation', { params });
    return response.data;
  }

  async resolveAdminReconciliation(
    domain: string,
    paymentId: string,
    payload: { resolution_outcome: 'resolved' | 'dismissed'; resolution_notes: string }
  ) {
    const response = await this.client.post(
      `/v1/admin/platform-payments/reconciliation/${domain}/${paymentId}/resolve`,
      payload
    );
    return response.data;
  }

  // ── PO-3: Ecosystem & Commercial Management ────────────────────────────────

  async getPlatformEcosystemOverview() {
    const response = await this.client.get('/v1/admin/platform-ecosystem/overview');
    return response.data.data;
  }

  async getPlatformOrganizations(params: {
    search?: string;
    status?: string;
    type?: string;
    page?: number;
    per_page?: number;
  }) {
    const response = await this.client.get('/v1/admin/platform-ecosystem/organizations', { params });
    return response.data;
  }

  async getPlatformOrganization(id: string) {
    const response = await this.client.get(`/v1/admin/platform-ecosystem/organizations/${id}`);
    return response.data.data;
  }

  async updatePlatformOrganizationStatus(id: string, payload: { status: string; reason: string }) {
    const response = await this.client.patch(
      `/v1/admin/platform-ecosystem/organizations/${id}/status`,
      payload
    );
    return response.data;
  }

  async getPlatformSpecialists(params: {
    search?: string;
    verification_status?: string;
    account_status?: string;
    independent_only?: boolean;
    page?: number;
    per_page?: number;
  }) {
    const response = await this.client.get('/v1/admin/platform-ecosystem/specialists', { params });
    return response.data;
  }

  async getPlatformSpecialist(id: string) {
    const response = await this.client.get(`/v1/admin/platform-ecosystem/specialists/${id}`);
    return response.data.data;
  }

  async updatePlatformSpecialistVerification(id: string, payload: { status: string; reason: string }) {
    const response = await this.client.patch(
      `/v1/admin/platform-ecosystem/specialists/${id}/verification`,
      payload
    );
    return response.data;
  }

  async updatePlatformSpecialistAccountStatus(id: string, payload: { is_active: boolean; reason: string }) {
    const response = await this.client.patch(
      `/v1/admin/platform-ecosystem/specialists/${id}/account-status`,
      payload
    );
    return response.data;
  }

  async getPlatformCustomers(params: {
    search?: string;
    account_status?: string;
    identity?: string;
    page?: number;
    per_page?: number;
  }) {
    const response = await this.client.get('/v1/admin/platform-ecosystem/customers', { params });
    return response.data;
  }

  async getPlatformCustomer(id: string) {
    const response = await this.client.get(`/v1/admin/platform-ecosystem/customers/${id}`);
    return response.data.data;
  }

  async getPlatformPlanCatalogues() {
    const response = await this.client.get('/v1/admin/platform-plans/catalogues');
    return response.data.data;
  }

  async getPlatformPlans(params: {
    search?: string;
    billing_domain?: string;
    provider_type?: string;
    is_active?: boolean | string;
    page?: number;
    per_page?: number;
  }) {
    const response = await this.client.get('/v1/admin/platform-plans/plans', { params });
    return response.data;
  }

  async getPlatformPlan(id: string) {
    const response = await this.client.get(`/v1/admin/platform-plans/plans/${id}`);
    return response.data.data;
  }

  async createPlatformPlan(payload: Record<string, unknown>) {
    const response = await this.client.post('/v1/admin/platform-plans/plans', payload);
    return response.data;
  }

  async updatePlatformPlan(id: string, payload: Record<string, unknown>) {
    const response = await this.client.patch(`/v1/admin/platform-plans/plans/${id}`, payload);
    return response.data;
  }

  async updatePlatformPlanAvailability(id: string, payload: { is_active: boolean; reason: string }) {
    const response = await this.client.patch(
      `/v1/admin/platform-plans/plans/${id}/availability`,
      payload
    );
    return response.data;
  }

  async getPlatformSubscriptions(params: {
    domain?: string;
    status?: string;
    plan_id?: string;
    subscriber_id?: string;
    search?: string;
    only_live?: boolean;
    page?: number;
    per_page?: number;
  }) {
    const response = await this.client.get('/v1/admin/platform-subscriptions', { params });
    return response.data;
  }

  async getPlatformSubscription(domain: 'organization' | 'specialist', id: string) {
    const response = await this.client.get(`/v1/admin/platform-subscriptions/${domain}/${id}`);
    return response.data.data;
  }

  // ── PO-4: Administrative Delegation & Governance ───────────────────────────

  async getPlatformAdministratorOverview() {
    const response = await this.client.get('/v1/admin/platform-administrators/overview');
    return response.data.data;
  }

  async getPlatformPermissionCatalogue() {
    const response = await this.client.get('/v1/admin/platform-administrators/catalogue');
    return response.data.data;
  }

  async getPlatformAdministrators(params: {
    search?: string;
    role?: string;
    status?: string;
    page?: number;
    per_page?: number;
  }) {
    const response = await this.client.get('/v1/admin/platform-administrators', { params });
    return response.data;
  }

  async getPlatformAdministrator(userId: string) {
    const response = await this.client.get(`/v1/admin/platform-administrators/${userId}`);
    return response.data.data;
  }

  async invitePlatformAdministrator(payload: {
    email: string;
    role: string;
    reason: string;
    granted_permissions?: string[];
    revoked_permissions?: string[];
  }) {
    const response = await this.client.post('/v1/admin/platform-administrators', payload);
    return response.data;
  }

  async updatePlatformAdministratorRole(
    userId: string,
    payload: { role: string; reason: string }
  ) {
    const response = await this.client.patch(
      `/v1/admin/platform-administrators/${userId}/role`,
      payload
    );
    return response.data;
  }

  async updatePlatformAdministratorPermissions(
    userId: string,
    payload: { granted_permissions: string[]; revoked_permissions: string[]; reason: string }
  ) {
    const response = await this.client.patch(
      `/v1/admin/platform-administrators/${userId}/permissions`,
      payload
    );
    return response.data;
  }

  async suspendPlatformAdministrator(userId: string, payload: { reason: string }) {
    const response = await this.client.post(
      `/v1/admin/platform-administrators/${userId}/suspend`,
      payload
    );
    return response.data;
  }

  async reinstatePlatformAdministrator(userId: string, payload: { reason: string }) {
    const response = await this.client.post(
      `/v1/admin/platform-administrators/${userId}/reinstate`,
      payload
    );
    return response.data;
  }

  async revokePlatformAdministrator(userId: string, payload: { reason: string }) {
    const response = await this.client.post(
      `/v1/admin/platform-administrators/${userId}/revoke`,
      payload
    );
    return response.data;
  }

  async getPlatformSystemOperations() {
    const response = await this.client.get('/v1/admin/platform-system');
    return response.data;
  }

  async getPlatformSystemOperationHistory(params: {
    operation?: string;
    status?: string;
    search?: string;
    page?: number;
    per_page?: number;
  }) {
    const response = await this.client.get('/v1/admin/platform-system/history', { params });
    return response.data;
  }

  async executePlatformSystemOperation(
    key: string,
    payload: { confirmation: string; reason: string }
  ) {
    const response = await this.client.post(
      `/v1/admin/platform-system/${encodeURIComponent(key)}/execute`,
      payload
    );
    return response.data;
  }

  async getPlatformAuditLogs(params: {
    domain?: string;
    action?: string;
    search?: string;
    from?: string;
    to?: string;
    page?: number;
    per_page?: number;
  }) {
    const response = await this.client.get('/v1/admin/platform-audit', { params });
    return response.data;
  }

  async getPlatformAuditLog(domain: string, id: string) {
    const response = await this.client.get(
      `/v1/admin/platform-audit/${encodeURIComponent(domain)}/${encodeURIComponent(id)}`
    );
    return response.data.data;
  }

  async getPlatformSettings() {
    const response = await this.client.get('/v1/admin/platform-settings');
    return response.data.data;
  }

  async updatePlatformSetting(
    key: string,
    payload: { value: string | boolean | null; reason: string }
  ) {
    const response = await this.client.patch(
      `/v1/admin/platform-settings/${encodeURIComponent(key)}`,
      payload
    );
    return response.data;
  }

  // Pulse data
  async getPulseData(params?: Record<string, any>) {
    const response = await this.client.get('/v1/pulse', { params });
    return response.data;
  }

  // ── Floor operational endpoints ─────────────────────────────────────────────
  // These map to FloorController which delegates to BookingService / SessionService.

  /** GET /floor/snapshot — confirmed + arrived + waiting + in_progress for today */
  async getFloorSnapshot() {
    const config: CustomAxiosRequestConfig = { includeLocationContext: true } as any;
    const response = await this.client.get('/v1/floor/snapshot', config);
    return response.data;
  }

  /** POST /bookings/{id}/arrive — confirmed → arrived */
  async bookingArrive(bookingId: string) {
    const config: CustomAxiosRequestConfig = { includeLocationContext: true } as any;
    const response = await this.client.post(`/v1/bookings/${bookingId}/arrive`, {}, config);
    return response.data;
  }

  /** POST /bookings/{id}/wait — arrived → waiting */
  async bookingWait(bookingId: string) {
    const config: CustomAxiosRequestConfig = { includeLocationContext: true } as any;
    const response = await this.client.post(`/v1/bookings/${bookingId}/wait`, {}, config);
    return response.data;
  }

  /** POST /bookings/{id}/services/{bookingServiceId}/start — start service session */
  async floorStartSession(bookingId: string, bookingServiceId: string) {
    const config: CustomAxiosRequestConfig = { includeLocationContext: true } as any;
    const response = await this.client.post(
      `/v1/bookings/${bookingId}/services/${bookingServiceId}/start`,
      {},
      config
    );
    return response.data;
  }

  /** POST /bookings/{id}/services/{bookingServiceId}/complete — complete service session */
  async floorCompleteSession(bookingId: string, bookingServiceId: string) {
    const config: CustomAxiosRequestConfig = { includeLocationContext: true } as any;
    const response = await this.client.post(
      `/v1/bookings/${bookingId}/services/${bookingServiceId}/complete`,
      {},
      config
    );
    return response.data;
  }

  /** POST /bookings/{id}/services/{bookingServiceId}/end-early — end an active service session with a reason */
  async floorEndSessionEarly(bookingId: string, bookingServiceId: string, reason: string) {
    const config = { includeLocationContext: true } as unknown as CustomAxiosRequestConfig;
    const response = await this.client.post(
      `/v1/bookings/${bookingId}/services/${bookingServiceId}/end-early`,
      { reason },
      config
    );
    return response.data;
  }

  /** POST /floor/recovery/{id}/assign — safely move waiting customer into released slot */
  async assignFloorRecovery(recommendationId: string) {
    const config: CustomAxiosRequestConfig = { includeLocationContext: true } as any;
    const response = await this.client.post(
      `/v1/floor/recovery/${recommendationId}/assign`,
      {},
      config
    );
    return response.data;
  }

  /** POST /floor/recovery/{id}/dismiss — leave released slot available normally */
  async dismissFloorRecovery(recommendationId: string) {
    const config: CustomAxiosRequestConfig = { includeLocationContext: true } as any;
    const response = await this.client.post(
      `/v1/floor/recovery/${recommendationId}/dismiss`,
      {},
      config
    );
    return response.data;
  }

  // Provider availability
  async getProviderAvailability(providerId: string, params?: Record<string, any>) {
    const response = await this.client.get(`/providers/${providerId}/availability`, { params });
    return response.data;
  }

  // Payment instructions
  async getPaymentInstructions(bookingId: string) {
    const response = await this.client.get(`/v1/bookings/${bookingId}/payment-instructions`);
    return response.data;
  }

  async getProviderServicePaymentInstructions(providerId: string, serviceId: string, serviceIds?: string[], locationId?: string) {
    const response = await this.client.get('/v1/booking-context/payment', {
      params: { provider_id: providerId, service_id: serviceId, service_ids: serviceIds, location_id: locationId }
    });
    return response.data;
  }

  // Platform payment methods
  async getPlatformPaymentMethods() {
    const response = await this.client.get('/v1/admin/platform-payments/payment-methods');
    return response.data;
  }

  // Generic GET/POST methods for flexibility
  async get(url: string, params?: Record<string, any>) {
    const response = await this.client.get(url, { params });
    return response.data;
  }

  async post(url: string, data?: any) {
    const response = await this.client.post(url, data);
    return response.data;
  }

  async put(url: string, data?: any, params?: Record<string, any>) {
    const response = await this.client.put(url, data, { params });
    return response.data;
  }

  async patch(url: string, data?: any, params?: Record<string, any>) {
    const response = await this.client.patch(url, data, { params });
    return response.data;
  }

  async delete(url: string) {
    const response = await this.client.delete(url);
    return response.data;
  }

  // Media endpoints
  async uploadMedia(file: File, options?: { directory?: string; alt_text?: string }) {
    const formData = new FormData();
    formData.append('file', file);
    if (options?.directory) formData.append('directory', options.directory);
    if (options?.alt_text) formData.append('alt_text', options.alt_text);
    
    const config = { headers: { 'Content-Type': 'multipart/form-data' } };
    const response = await this.client.post('/v1/media/upload', formData, config);
    return response.data;
  }

  async uploadMediaBase64(base64Data: string, options?: { directory?: string; alt_text?: string }) {
    const response = await this.client.post('/v1/media/upload-base64', {
      data: base64Data,
      ...options,
    });
    return response.data;
  }

  async getMedia(mediaId: string) {
    const response = await this.client.get(`/v1/media/${mediaId}`);
    return response.data;
  }

  async deleteMedia(mediaId: string) {
    await this.client.delete(`/v1/media/${mediaId}`);
  }

  // Capability endpoints
  async getCapabilities(providerId: string) {
    const response = await this.client.get(`/v1/providers/${providerId}/capabilities`);
    return response.data;
  }

  async checkFeature(providerId: string, featureCode: string) {
    const response = await this.client.get(`/v1/providers/${providerId}/capabilities/feature/${featureCode}`);
    return response.data;
  }

  async getQuota(providerId: string, resourceCode: string) {
    const response = await this.client.get(`/v1/providers/${providerId}/capabilities/quota/${resourceCode}`);
    return response.data;
  }

  async getCredits(providerId: string, creditCode: string) {
    const response = await this.client.get(`/v1/providers/${providerId}/capabilities/credits/${creditCode}`);
    return response.data;
  }

  // Specialist capabilities endpoint
  async getSpecialistCapabilities() {
    const response = await this.client.get('/v1/specialist-portal/capabilities');
    return response.data;
  }

  async getSpecialistPlans() {
    const response = await this.client.get('/v1/specialist-portal/plans');
    return response.data;
  }

  async getSpecialistPaymentMethods() {
    const response = await this.client.get('/v1/specialist-portal/payment-methods');
    return response.data;
  }

  async startSpecialistCheckout(payload: {
    plan_id: string;
    billing_cycle: 'monthly' | 'yearly';
    intent?: 'renewal' | 'upgrade' | 'cycle_change' | 'reactivation' | 'initial_paid' | 'trial_conversion';
  }) {
    const response = await this.client.post('/v1/specialist-portal/checkout', payload);
    return response.data;
  }

  async requestSpecialistPlanChange(planId: string, billingCycle?: 'monthly' | 'yearly') {
    const response = await this.client.post('/v1/specialist-portal/plans/change', {
      plan_id: planId,
      ...(billingCycle ? { billing_cycle: billingCycle } : {}),
    });
    return response.data;
  }

  async getSpecialistInvoices() {
    const response = await this.client.get('/v1/specialist-portal/invoices');
    return response.data;
  }

  async submitSpecialistManualDeposit(invoiceId: string, payload: FormData) {
    const response = await this.client.post(`/v1/specialist-portal/invoices/${invoiceId}/manual-deposit`, payload);
    return response.data;
  }

  async cancelSpecialistInvoice(invoiceId: string) {
    const response = await this.client.post(`/v1/specialist-portal/invoices/${invoiceId}/cancel`);
    return response.data;
  }

  async downloadSpecialistPaymentProof(paymentId: string): Promise<Blob> {
    const response = await this.client.get(`/v1/specialist-portal/payments/${paymentId}/proof`, {
      responseType: 'blob',
    });
    return response.data;
  }

  // Specialist Flutterwave gateway checkout (FW-2)

  async startSpecialistGatewayCheckout(
    invoiceId: string,
    payload: { gateway_channel: string; customer_phone?: string },
  ) {
    const response = await this.client.post(
      `/v1/specialist-portal/invoices/${invoiceId}/gateway-checkout`,
      payload,
    );
    return response.data;
  }

  async verifySpecialistGatewayPayment(reference?: string) {
    const response = await this.client.post('/v1/specialist-portal/checkout/verify', {
      ...(reference ? { reference } : {}),
    });
    return response.data;
  }

  async getSpecialistPendingGatewayCheckout() {
    const response = await this.client.get('/v1/specialist-portal/checkout/pending');
    return response.data;
  }

  async getMembershipPaymentMethods() {
    const response = await this.client.get('/v1/membership/payment-methods');
    return response.data;
  }

  async startMembershipManualCheckout(payload: {
    plan_id: string;
    billing_cycle: 'monthly' | 'yearly';
    intent?: 'renewal' | 'upgrade' | 'cycle_change' | 'reactivation' | 'initial_paid' | 'trial_conversion';
  }) {
    const response = await this.client.post('/v1/membership/manual-checkout', payload);
    return response.data;
  }

  async submitMembershipManualDeposit(invoiceId: string, payload: FormData) {
    const response = await this.client.post(`/v1/membership/invoices/${invoiceId}/manual-deposit`, payload);
    return response.data;
  }

  async cancelMembershipInvoice(invoiceId: string) {
    const response = await this.client.post(`/v1/membership/invoices/${invoiceId}/cancel`);
    return response.data;
  }

  async downloadMembershipPaymentProof(paymentId: string): Promise<Blob> {
    const response = await this.client.get(`/v1/membership/payments/${paymentId}/proof`, {
      responseType: 'blob',
    });
    return response.data;
  }

  // Compensation Management Endpoints
  async getCompensationPolicies(providerId: string) {
    const response = await this.client.get(`/v1/providers/${providerId}/compensation/policies`);
    return response.data;
  }

  async createCompensationPolicy(providerId: string, data: any) {
    const response = await this.client.post(`/v1/providers/${providerId}/compensation/policies`, data);
    return response.data;
  }

  async getCompensationEarnings(providerId: string, params?: any) {
    const response = await this.client.get(`/v1/providers/${providerId}/compensation/earnings`, { params });
    return response.data;
  }

  async getCompensationPeriods(providerId: string, params?: any) {
    const response = await this.client.get(`/v1/providers/${providerId}/compensation/periods`, { params });
    return response.data;
  }

  async getCompensationPeriod(providerId: string, periodId: string) {
    const response = await this.client.get(`/v1/providers/${providerId}/compensation/periods/${periodId}`);
    return response.data;
  }

  async closeCompensationPeriod(providerId: string, periodId: string) {
    const response = await this.client.post(`/v1/providers/${providerId}/compensation/periods/${periodId}/close`);
    return response.data;
  }

  async addCompensationAdjustment(providerId: string, periodId: string, data: any) {
    const response = await this.client.post(`/v1/providers/${providerId}/compensation/periods/${periodId}/adjustments`, data);
    return response.data;
  }

  async getCompensationPayables(providerId: string) {
    const response = await this.client.get(`/v1/providers/${providerId}/compensation/payables`);
    return response.data;
  }

  async initiateCompensationPayout(providerId: string, settlementId: string, data: any) {
    const response = await this.client.post(`/v1/providers/${providerId}/compensation/settlements/${settlementId}/payout`, data);
    return response.data;
  }

  // Payment Profiles (Specialist Portal)
  async getSpecialistPaymentProfiles() {
    const response = await this.client.get('/v1/specialist-portal/payment-profiles');
    return response.data;
  }

  async createSpecialistPaymentProfile(data: any) {
    const response = await this.client.post('/v1/specialist-portal/payment-profiles', data);
    return response.data;
  }

  async updateSpecialistPaymentProfile(id: string, data: any) {
    const response = await this.client.put(`/v1/specialist-portal/payment-profiles/${id}`, data);
    return response.data;
  }

  async deleteSpecialistPaymentProfile(id: string) {
    await this.client.delete(`/v1/specialist-portal/payment-profiles/${id}`);
  }

  // Payment Profiles & Payout Readiness (Manager)
  async getTeamMemberPaymentProfile(providerId: string, memberId: string) {
    const response = await this.client.get(`/v1/providers/${providerId}/team/${memberId}/payment-profile`);
    return response.data;
  }

  async getPayoutReadiness(providerId: string, settlementId: string) {
    const response = await this.client.get(`/v1/providers/${providerId}/compensation/settlements/${settlementId}/payout-readiness`);
    return response.data;
  }

  // ── Ledger ─────────────────────────────────────────────────────────────────
  // Financial truth: double-entry journal, LedgerEntry records.
  // NOT the same as getTransactions() — transactions are payment-rail events.
  async getProviderLedger(providerId: string, params?: Record<string, any>) {
    const response = await this.client.get(`/v1/providers/${providerId}/ledger`, { params });
    return response.data;
  }

  // ── Team ───────────────────────────────────────────────────────────────────
  // Unified identity: Staff + employed specialists + independent specialists
  // Each member includes their active compensation policy and outstanding payable
  // sourced from the Settlement table — never from booking prices.
  async getProviderTeam(providerId: string) {
    const response = await this.client.get(`/v1/providers/${providerId}/team`);
    return response.data;
  }

  // Schedule Migration Endpoints
  async checkScheduleMigration() {
    const response = await this.client.get('/v1/schedule-migration/status');
    return response.data;
  }

  async migrateSchedule() {
    const response = await this.client.post('/v1/schedule-migration/migrate');
    return response.data;
  }
  // ── Floor Operations (Break Management) ─────────────────────────────────────
  async startSpecialistBreak(specialistId: string, durationMinutes: number, locationId?: string) {
    const response = await this.client.post(`/v1/specialists/${specialistId}/breaks`, {
      duration_minutes: durationMinutes,
      location_id: locationId,
    });
    return response.data;
  }

  async endSpecialistBreak(specialistId: string, locationId?: string) {
    const response = await this.client.post(`/v1/specialists/${specialistId}/breaks/end`, {
      location_id: locationId,
    });
    return response.data;
  }
}

export const apiClient = new ApiClient();
