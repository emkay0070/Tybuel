import axios, { AxiosInstance, AxiosError, InternalAxiosRequestConfig } from 'axios';

const API_BASE_URL = process.env.NEXT_PUBLIC_API_URL 
  ? `${process.env.NEXT_PUBLIC_API_URL}/v1` 
  : '/backend/api/v1';

const PROVIDER_STORAGE_KEY = 'portal_active_provider_id';

const UUID_REGEX = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;
const INVALID_ID_SET = new Set(['null', 'undefined', '0', 'nan', '']);

function sanitizePortalId(value: string | null): string | null {
  if (!value) return null;
  const trimmed = value.trim();
  if (INVALID_ID_SET.has(trimmed.toLowerCase())) return null;
  if (!UUID_REGEX.test(trimmed)) return null;
  return trimmed;
}

class PortalApiClient {
  private client: AxiosInstance;

  constructor() {
    this.client = axios.create({
      baseURL: API_BASE_URL,
      headers: {
        'Content-Type': 'application/json',
      },
    });

    this.client.interceptors.request.use(
      (config: InternalAxiosRequestConfig) => {
        const token = localStorage.getItem('portal_auth_token');
        if (token) {
          config.headers.Authorization = `Bearer ${token}`;
        }

        return config;
      },
      (error) => Promise.reject(error)
    );

    // Add response interceptor for error handling
    this.client.interceptors.response.use(
      (response) => response,
      (error: AxiosError) => {
        // Don't auto-redirect for follow/favorite endpoints - let UI handle auth errors
        const isFollowOrFavorite = error.config?.url?.includes('/specialists/') &&
          (error.config.url?.includes('/follow') || error.config.url?.includes('/favorite'));

        if (error.response?.status === 401 && !isFollowOrFavorite) {
          // Only hard-redirect on protected routes — not on public pages like /login
          // where the login page is handling auth fallback itself.
          const publicPaths = ['/login', '/portal/login', '/register', '/book', '/welcome', '/providers', '/forgot-password'];
          const isPublicPage = publicPaths.some(p => window.location.pathname.startsWith(p));
          if (!isPublicPage) {
            localStorage.removeItem('portal_auth_token');
            localStorage.removeItem(PROVIDER_STORAGE_KEY);
            window.location.href = '/portal/login';
          }
        }

        // Log 500 errors for debugging
        if (error.response?.status === 500) {
          console.error('Server Error (500):', {
            url: error.config?.url,
            message: error.message,
            response: error.response?.data
          });
        }

        return Promise.reject(error);
      }
    );
  }

  setActiveProviderId(providerId: string) {
    const clean = sanitizePortalId(providerId);
    if (clean) {
      localStorage.setItem(PROVIDER_STORAGE_KEY, clean);
    } else {
      localStorage.removeItem(PROVIDER_STORAGE_KEY);
      if (providerId) {
        console.warn('[PortalApiClient] Rejected invalid provider_id in setActiveProviderId:', JSON.stringify(providerId));
      }
    }
  }

  getActiveProviderId(): string | null {
    return sanitizePortalId(localStorage.getItem(PROVIDER_STORAGE_KEY));
  }

  clearActiveProviderId() {
    localStorage.removeItem(PROVIDER_STORAGE_KEY);
  }

  // Auth endpoints
  async register(data: {
    email: string;
    password: string;
    phone: string;
    provider_id: string;
    name?: string;
  }) {
    const response = await this.client.post('/portal/create', data);
    const { portal_account, customer, token } = response.data;
    if (token) {
      localStorage.setItem('portal_auth_token', token);
    }
    return { portal_account, customer, is_new_customer: response.data.is_new_customer };
  }

  async login(email: string, password: string) {
    const response = await this.client.post('/portal/login', { email, password });
    const { token, context } = response.data;
    localStorage.setItem('portal_auth_token', token);

    // Store the active provider from context
    if (context?.active_provider?.id) {
      this.setActiveProviderId(context.active_provider.id);
    }

    return { context, token };
  }

  async logout() {
    try {
      await this.client.post('/portal/logout');
    } finally {
      localStorage.removeItem('portal_auth_token');
      this.clearActiveProviderId();
    }
  }

  async getMe() {
    const response = await this.client.get('/portal/me');
    return response.data;
  }

  async privateImage(id: string) {
    if (!UUID_REGEX.test(id)) throw new Error('Invalid media reference');
    const response = await this.client.get<Blob>('/media/' + id + '/file', { responseType: 'blob' });
    return response.data;
  }

  async uploadTimelinePhoto(id: string, type: 'before' | 'after', file: File) {
    if (!UUID_REGEX.test(id)) throw new Error('Invalid timeline entry');
    const data = new FormData();
    data.append('photo', file);
    data.append('type', type);
    await this.client.post('/portal/timeline/' + id + '/photos', data, {
      headers: { 'Content-Type': 'multipart/form-data' },
    });
  }

  // Generic methods for flexibility
  mediaRequest<T>(url: string, options: import('axios').AxiosRequestConfig) {
    return this.client.request<T>({ ...options, url, headers: options.data instanceof FormData ? { 'Content-Type': 'multipart/form-data' } : options.headers }).then(response => response.data);
  }

  async get(url: string, params?: Record<string, any>) {
    const response = await this.client.get(url, { params: params || {} });
    return response.data;
  }

  async post(url: string, data?: any) {
    const response = await this.client.post(url, data);
    return response.data;
  }

  async put(url: string, data?: any) {
    const response = await this.client.put(url, data);
    return response.data;
  }

  async patch(url: string, data?: any) {
    const response = await this.client.patch(url, data);
    return response.data;
  }

  async delete(url: string) {
    const response = await this.client.delete(url);
    return response.data;
  }

  // Booking — creates a portal booking using the portal booking endpoint
  async createPortalBooking(data: {
    service_id: string;
    provider_id: string;
    location_id?: string;
    specialist_id?: string;
    date: string;
    time: string;
    notes?: string;
    idempotency_key?: string;
  }) {
    const payload = {
      ...data,
      idempotency_key: data.idempotency_key ?? crypto.randomUUID(),
    };
    // Use the portal booking endpoint which has proper auth middleware
    const response = await this.client.post('/portal/bookings', payload);
    return response.data;
  }

  // Booking Context / Payments
  async getPaymentInstructions(providerId: string, serviceId: string) {
    const response = await this.client.get('/booking-context/payment', {
      params: { provider_id: providerId, service_id: serviceId }
    });
    return response.data;
  }



  // Booking Rules methods
  async validateBookingRules(data: {
    service_id: string;
    provider_id: string;
    date: string;
    time?: string;
    customer_id?: string;
    specialist_id?: string;
  }) {
    const response = await this.client.post('/booking-rules/validate', data);
    return response.data;
  }



  async getCancellationPolicy(params: {
    service_id: string;
    provider_id: string;
  }) {
    const response = await this.client.get('/booking-rules/cancellation-policy', { params });
    return response.data;
  }

  async checkCancellation(data: {
    service_id: string;
    provider_id: string;
    booking_time: string;
    deposit_amount: number;
  }) {
    const response = await this.client.post('/booking-rules/check-cancellation', data);
    return response.data;
  }

  async getBookingRequirements(params: {
    service_id: string;
    provider_id: string;
  }) {
    const response = await this.client.get('/booking-rules/requirements', { params });
    return response.data;
  }
}

export const portalApiClient = new PortalApiClient();

