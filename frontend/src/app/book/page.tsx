'use client';

import { useState, useCallback, useSyncExternalStore, useEffect, Suspense } from 'react';
import { useRouter, useSearchParams } from 'next/navigation';
import { motion, AnimatePresence } from 'framer-motion';
import {
  Crown, Calendar, Clock, User, ArrowRight,
  CheckCircle2, Loader2, Star, Check, Info, Search, Phone, MapPin, Map as MapIcon, X, Ban, Lock, LockOpen
} from 'lucide-react';
import { apiClient } from '@/lib/api-client';
import { CursorGlow } from '@/components/ui/cursor-glow';
import { ProviderDiscoveryMap } from '@/components/discovery/ProviderDiscoveryMap';
import FindMyDetails from '@/components/booking/FindMyDetails';
import TybuelLogo, { TybuelMark } from '@/components/ui/TybuelLogo';
import { ThemeToggleButton } from '@/components/ui/ThemeToggleButton';

interface Service {
  id: string;
  name: string;
  category: string;
  price: number;
  duration: number | null; // Can be null from backend
  min_booking_notice?: number; // Hours notice required for booking
}

interface Specialist {
  id: string;
  name: string;
  role?: string; // Optional since it might not be provided
}

interface Provider {
  id: string;
  name?: string; // Fallback for display_name
  display_name?: string; // Backend returns display_name, not name
  slug: string;
  rating?: number | null; // Can be null from backend
  city?: string; // Optional location field
  provider_type?: string; // Canonical Provider Type key supplied by the server
  active?: boolean; // Whether the provider is accepting bookings
  status?: string; // 'active' | 'pending' | 'inactive' | 'suspended'
  primary_location_id?: string | null; // Server-resolved primary branch for this provider
  locations?: Array<{ id: string; name: string; address?: string | null; city?: string | null; is_primary?: boolean; timezone?: string | null }>;
}

interface PaymentMethod {
  id: string | number;
  provider: string;
  display_name?: string;
  name?: string;
}

interface PaymentInstruction {
  customerAction?: string;
  amountDueNow?: number;
  amountRemaining?: number;
  currency?: string;
  message?: string;
  eligibleMethods?: PaymentMethod[];
}

interface TimeSlot {
  time: string;
  end: string;
  duration: number;
  available: boolean;
  availableSpecialists?: Specialist[];
}

interface BookingPageContentProps {
  preloadedProvider?: Provider | null;
}

function BookingPageContent({ preloadedProvider }: BookingPageContentProps = {}) {
  const router = useRouter();
  const searchParams = useSearchParams();
  
  // Context from URL params
  const contextProviderSlug = searchParams.get('provider_slug');
  const contextServiceId = searchParams.get('service_id');
  const contextSpecialistId = searchParams.get('specialist_id');
  const contextProviderId = searchParams.get('provider_id');
  const contextLocationId = searchParams.get('location_id');

  // Check if we're on a /[slug]/book route by examining the current path
  const isSlugRoute = typeof window !== 'undefined' && window.location.pathname.match(/^\/[^/]+\/book$/);
  const slugFromPath = isSlugRoute ? window.location.pathname.split('/')[1] : null;

  const [step, setStep] = useState<'provider' | 'service' | 'staff' | 'time' | 'details' | 'payment' | 'confirm' | 'success'>(() => {
    if (preloadedProvider || contextProviderId || contextProviderSlug) return 'service';
    return 'provider';
  });
  const [selectedProvider, setSelectedProvider] = useState<Provider | null>(null);
  const [selectedLocationId, setSelectedLocationId] = useState<string | null>(contextLocationId);
  const [selectedServices, setSelectedServices] = useState<Service[]>([]);
  const [selectedSpecialist, setSelectedSpecialist] = useState<Specialist | null>(null);
  const [selectedTime, setSelectedTime] = useState<string | null>(null);
  const [selectedDate, setSelectedDate] = useState<string>(() => {
    const d = new Date();
    return [
      d.getFullYear(),
      String(d.getMonth() + 1).padStart(2, '0'),
      String(d.getDate()).padStart(2, '0'),
    ].join('-');
  });
  const [customerDetails, setCustomerDetails] = useState({
    name: '',
    phone: '',
    email: '',
  });
  const [isLoading, setIsLoading] = useState(false);
  const [error, setError] = useState('');
  const [paymentInstruction, setPaymentInstruction] = useState<PaymentInstruction | null>(null);
  const [selectedPaymentMethod, setSelectedPaymentMethod] = useState<{ id: string; provider: string } | null>(null);
  const [services, setServices] = useState<Service[]>([]);
  const [specialists, setSpecialists] = useState<Specialist[]>([]);
  const [providers, setProviders] = useState<Provider[]>([]);
  const [timeSlots, setTimeSlots] = useState<TimeSlot[]>([]);
  const [availabilityStatus, setAvailabilityStatus] = useState<{
    status: 'available' | 'closed' | 'configuration_required' | 'unavailable' | 'error';
    message?: string | null;
    reason?: string | null;
  } | null>(null);
  const mounted = useSyncExternalStore(() => () => {}, () => true, () => false);
  const [searchQuery, setSearchQuery] = useState('');
  const [viewMode, setViewMode] = useState<'list' | 'map'>('list');
  const [showInfoPopover, setShowInfoPopover] = useState(false);
  const [bookingStatus, setBookingStatus] = useState<string | null>(null);
  const [showFindDetails, setShowFindDetails] = useState(false);
  const [foundCustomer, setFoundCustomer] = useState<{ id: string; name: string; phone: string; email: string } | null>(null);

  const resolveProviderLocation = (provider: Provider) => {
    const requested = contextLocationId ? provider.locations?.find((row) => row.id === contextLocationId) : undefined;
    if (contextLocationId && !requested) return { locationId: null, invalid: true };
    const location = requested
      || (provider.locations?.length === 1 ? provider.locations[0] : provider.locations?.find((row) => row.is_primary));
    return {
      locationId: location?.id || (!provider.locations?.length ? provider.primary_location_id || null : null),
      invalid: false,
    };
  };

  // ── Helper data-loaders (defined before the useEffect that calls them) ──

  const loadAllProviders = useCallback(async () => {
    try {
      const response = await apiClient.get('/v1/salons');
      setProviders(Array.isArray(response) ? response : (response?.data || []));
    } catch (err) {
      console.error('Failed to load providers:', err);
    }
  }, []);

  const loadProviderData = useCallback(async (providerId: string, providerSlug?: string, locationId?: string | null) => {
    if (!providerId) {
      console.warn('loadProviderData called with empty providerId — skipping');
      return;
    }
    if (!locationId) {
      setServices([]);
      setSpecialists([]);
      setIsLoading(false);
      return;
    }
    setError('');
    setIsLoading(true);
    try {
      const [servicesData, specialistsData] = await Promise.all([
        apiClient.getPublicBranchServices(providerId, locationId),
        apiClient.getAssignableSpecialists(providerId, locationId, contextServiceId || undefined),
      ]);
      setServices(servicesData);
      setSpecialists(specialistsData);
      if (contextServiceId) {
        const service = servicesData.find((row: Service) => String(row.id) === String(contextServiceId));
        if (service) {
          setSelectedServices([service]);
          setStep(contextSpecialistId ? 'time' : 'staff');
        }
        else setError('That service is not available for online booking at this location.');
      }
      if (contextSpecialistId) {
        const preferred = specialistsData.find((row: Specialist) => String(row.id) === String(contextSpecialistId));
        if (preferred) setSelectedSpecialist(preferred);
        else setError('That professional is not available for the selected business and location.');
      }
    } catch (err) {
      console.error('Failed to load salon data:', err);
      setError('We couldn’t load services or professionals for this location. Please try again.');
    } finally {
      setIsLoading(false);
    }
  }, [contextServiceId, contextSpecialistId]);

  const loadSpecialistData = useCallback(async (specialistId: string) => {
    try {
      const specialist = await apiClient.get(`/specialists/${specialistId}`);
      if (specialist.services) {
        setServices(specialist.services);
      }
      if (specialist.provider) {
        setSelectedProvider(specialist.provider);
      }
    } catch (err) {
      console.error('Failed to load specialist data:', err);
    }
  }, []);

  // Load data based on context
  useEffect(() => {
    async function loadData() {
      // The public slug route is business-scoped and never falls back to
      // destination discovery if its context lookup fails.
      if (preloadedProvider || slugFromPath) {
        try {
          const provider: Provider = preloadedProvider || await apiClient.getPublicProviderExperience(slugFromPath!) as Provider;
          setSelectedProvider(provider);
          const { locationId, invalid } = resolveProviderLocation(provider);
          if (invalid) {
            setError('This location is not available for this business. Please choose a location from its storefront.');
            return;
          }
          setSelectedLocationId(locationId);
          setStep('service');
          loadProviderData(provider.id, provider.slug, locationId);
          return;
        } catch (err) {
          console.error('Failed to load salon from slug:', err);
          setError('This business could not be loaded for booking. Please return to the storefront and try again.');
          return;
        }
      }

      if (contextProviderSlug) {
        try {
          const provider: Provider = await apiClient.getPublicProviderExperience(contextProviderSlug) as Provider;
          setSelectedProvider(provider);
          const { locationId, invalid } = resolveProviderLocation(provider);
          if (invalid) {
            setError('This location is not available for this business. Please choose a location from its storefront.');
            return;
          }
          setSelectedLocationId(locationId);
          loadProviderData(provider.id, provider.slug, locationId);
        } catch (err) {
          console.error('Failed to load salon:', err);
          setError('This business could not be loaded for booking. Please try again.');
        }
      } else if (contextProviderId) {
        try {
          const provider = await apiClient.get(`/v1/providers/${contextProviderId}`);
          // Load provider's locations
          if (provider.salon) {
            setSelectedProvider(provider.salon);
            const locationId = contextLocationId || provider.salon?.primary_location_id || null;
            setSelectedLocationId(locationId);
            loadProviderData(contextProviderId, provider.salon?.slug, locationId);
          } else if (provider.locations && provider.locations.length > 0) {
            setProviders(provider.locations);
          } else {
            // Provider has no locations, load all providers
            loadAllProviders();
          }
        } catch (err) {
          console.error('Failed to load provider:', err);
        }
      } else if (contextServiceId) {
        try {
          const service = await apiClient.getPublicService(contextServiceId);
          const provider: Provider = await apiClient.getPublicProviderExperience(service.provider.slug) as Provider;
          if (provider.id !== service.provider.id) throw new Error('Service provider mismatch');
          setProviders([provider]);
          setSelectedProvider(provider);
          const { locationId, invalid } = resolveProviderLocation(provider);
          if (invalid) throw new Error('Invalid public booking location');
          setSelectedLocationId(locationId);
          const branchServices = locationId ? await apiClient.getPublicBranchServices(provider.id, locationId) : [];
          const branchService = branchServices.find((row: Service) => String(row.id) === String(contextServiceId));
          if (!branchService) throw new Error('Service unavailable at selected location');
          setSelectedServices([branchService]);
          setServices(branchServices);
          setSpecialists(await apiClient.getAssignableSpecialists(provider.id, locationId || undefined, contextServiceId));
          setStep(provider.provider_type === 'independent_specialist' ? 'time' : 'staff');
        } catch (err) {
          console.error('Failed to load service:', err);
          setError('This service is unavailable for online booking at the selected location.');
        }
      } else if (contextSpecialistId) {
        try {
          const specialist = await apiClient.get(`/v1/specialists/${contextSpecialistId}`);
          setSelectedSpecialist(specialist);
          const workplace = specialist.provider;
          if (workplace?.id && workplace?.slug) {
            const provider: Provider = await apiClient.getProviderBySlug(workplace.slug) as Provider;
            setSelectedProvider(provider);
            const { locationId: resolvedLocationId, invalid } = resolveProviderLocation(provider);
            if (invalid) throw new Error('Invalid public booking location');
            const locationId = resolvedLocationId || workplace.location_id || provider.primary_location_id || null;
            setSelectedLocationId(locationId);
            loadProviderData(provider.id, provider.slug, locationId);
            setStep('service');
          }
        } catch (err) {
          console.error('Failed to load specialist:', err);
          setError('This professional profile is unavailable for booking right now.');
        }
      } else {
        // No context, load all providers
        loadAllProviders();
      }
    }
    
    loadData();
  }, [contextServiceId, contextSpecialistId, contextLocationId, contextProviderSlug, contextProviderId, preloadedProvider, slugFromPath, loadProviderData, loadSpecialistData, loadAllProviders]);

  // ── Service allocation filter ──────────────────────────────────────────────
  // Only professionals allocated to the chosen service(s) may be offered as
  // performers (the server enforces the same rule on submit).
  useEffect(()=>{
    if(step!=='staff'||!selectedProvider||selectedServices.length===0)return;
    let cancelled=false;
    setIsLoading(true);
    apiClient.getAssignableSpecialists(selectedProvider.slug||selectedProvider.id,selectedLocationId || undefined,selectedServices[0].id)
      .then(rows=>{if(!cancelled&&Array.isArray(rows))setSpecialists(rows);})
      .catch((err)=>{if(!cancelled){console.error('Failed to load eligible professionals:',err);setSpecialists([]);setError('We couldn’t load eligible professionals for this service. Please try again.');}})
      .finally(()=>{if(!cancelled)setIsLoading(false);});
    return ()=>{cancelled=true};
  },[step,selectedProvider,selectedServices,selectedLocationId]);

  // Fetch availability when time step is active and date changes
  useEffect(() => {
    async function fetchAvailability() {
      if (step === 'time' && selectedProvider && selectedDate) {
        try {
          setIsLoading(true);
          const serviceId = selectedServices.length > 0 ? selectedServices[0].id : undefined;
          const specialistId = selectedSpecialist ? selectedSpecialist.id : undefined;
          
          console.log('Fetching availability:', {
            providerId: selectedProvider.id,
            providerName: selectedProvider.display_name,
            date: selectedDate,
            serviceId,
            specialistId,
            step
          });
          
          const availability = await apiClient.getProviderAvailability(selectedProvider.id, {
            date: selectedDate,
            service_id: serviceId,
            specialist_id: specialistId,
            location_id: selectedLocationId || undefined,
          });
          
          console.log('Availability response:', availability);
          
          if (availability && availability.slots) {
            type RawSlot = { start?: string; time?: string; end: string; duration: number; available?: boolean; availableSpecialists?: Specialist[]; available_specialists?: Specialist[] };
            const normalized: TimeSlot[] = (availability.slots as RawSlot[]).map((s) => ({
              time: s.start ?? s.time ?? '',
              end: s.end,
              duration: s.duration,
              available: s.available !== false,
              availableSpecialists: s.availableSpecialists ?? s.available_specialists,
            }));
            const rawStatus = (availability.status as string) || (availability.is_closed ? 'closed' : 'available');
            const lowerStatus = rawStatus.toLowerCase();

            const validPublicStatuses = ['available', 'closed', 'configuration_required', 'unavailable'] as const;
            type ValidStatus = typeof validPublicStatuses[number];
            const normalizedStatus: ValidStatus = (validPublicStatuses as readonly string[]).includes(lowerStatus)
              ? (lowerStatus as ValidStatus)
              : 'unavailable';

            const publicStatus: NonNullable<typeof availabilityStatus> = {
              status: normalizedStatus,
              message: availability.message ?? null,
              reason: availability.reason ?? availability.domain_status ?? null,
            };

            // The canonical engine can return candidate slots alongside a
            // configuration gate. Never present those candidates as bookable.
            setTimeSlots(normalizedStatus === 'available' ? normalized : []);
            setAvailabilityStatus(publicStatus);
          } else {
            console.log('No slots in availability response:', availability);
            setTimeSlots([]);
            setAvailabilityStatus({ status: 'error', message: 'Failed to load availability' });
          }
        } catch (err) {
          console.error('Failed to fetch availability:', err);
          setTimeSlots([]);
          setAvailabilityStatus({ status: 'error', message: 'Failed to connect to the server.' });
        } finally {
          setIsLoading(false);
        }
      }
    }
    
    fetchAvailability();
  }, [step, selectedProvider, selectedDate, selectedServices, selectedSpecialist, selectedLocationId]);

  const handleServiceSelect = (service: Service) => {
    const isSelected = selectedServices.some(s => s.id === service.id);
    if (isSelected) {
      setSelectedServices(selectedServices.filter(s => s.id !== service.id));
    } else {
      setSelectedServices([...selectedServices, service]);
    }
  };

  const handleServiceContinue = () => {
    // Skip staff step for independent_specialist providers
    if (selectedProvider?.provider_type === 'independent_specialist') {
      setStep('time');
    } else {
      setStep('staff');
    }
  };

  const handleStaffSelect = (specialist: Specialist | null) => {
    setSelectedSpecialist(specialist);
    setStep('time');
  };

  const handleTimeSelect = (time: string) => {
    setSelectedTime(time);
    setStep('details');
  };

  const handleProviderSelect = async (provider: Provider) => {
    setServices([]);
    setSpecialists([]);
    setSelectedServices([]);
    setSelectedSpecialist(null);
    setError('');
    setIsLoading(true);
    let resolvedProvider = provider;
    try {
      if (provider.slug) {
        resolvedProvider = await apiClient.getPublicProviderExperience(provider.slug) as Provider;
        if (!resolvedProvider?.id || resolvedProvider.id !== provider.id) throw new Error('Public business context mismatch');
      }
    } catch (err) {
      console.error('Could not resolve public business context:', err);
      setSelectedProvider(provider);
      setStep('service');
      setError('This business booking page is temporarily unavailable. Please try again from its storefront.');
      setIsLoading(false);
      return;
    }
    setSelectedProvider(resolvedProvider);
    const location = resolvedProvider.locations?.length === 1
      ? resolvedProvider.locations[0]
      : resolvedProvider.locations?.find((row) => row.is_primary);
    const locationId = location?.id || (!resolvedProvider.locations?.length ? resolvedProvider.primary_location_id || null : null);
    setSelectedLocationId(locationId);
    setStep('service');
    loadProviderData(resolvedProvider.id, resolvedProvider.slug, locationId);
  };

  const handleLocationSelect = (locationId: string) => {
    setSelectedLocationId(locationId);
    setServices([]);
    setSpecialists([]);
    setSelectedServices([]);
    setSelectedSpecialist(null);
    setError('');
    if (selectedProvider) loadProviderData(selectedProvider.id, selectedProvider.slug, locationId);
  };

  /** Returns true when the provider's own record flags it as closed for bookings. */
  const isProviderClosed = (provider: Provider | null): boolean => {
    if (!provider) return false;
    if (provider.active === false) return true;
    if (provider.status && ['inactive', 'suspended'].includes(provider.status)) return true;
    return false;
  };

  const getNoAvailabilityMessage = () => {
    const service = selectedServices[0];
    const duration = service?.duration || 0;
    const minNotice = service?.min_booking_notice || 0;

    if (duration > 0 && minNotice > 0) {
      return `This service takes ${duration} minutes and requires ${minNotice} hours' advance notice. There isn't enough time remaining today to fit it.`;
    }
    if (minNotice > 0) {
      return `Appointments require ${minNotice} hours' notice. The earliest available time has passed for today.`;
    }
    if (duration > 0) {
      return `This service takes ${duration} minutes. There isn't enough remaining time today to fit it.`;
    }
    return 'No appointments available on this date.';
  };

  const stepColors = {
    provider: 'var(--brand)',
    service: 'var(--brand-2)',
    staff: 'var(--focus)',
    time: 'var(--ok)',
    details: 'var(--accent-gold)',
    payment: 'var(--brand)',
    confirm: 'var(--ok)',
    success: 'var(--ok)',
  };

  if (!mounted) {
    return (
      <div className="min-h-screen bg-canvas flex items-center justify-center">
        <Loader2 className="w-10 h-10 text-brand-ink animate-spin" />
      </div>
    );
  }

  return (
    <div className="min-h-screen bg-canvas text-ink overflow-x-hidden font-sans relative selection:bg-brand/30 selection:text-ink pb-16 transition-colors duration-300">
      {/* Dynamic Cursor Glow */}
      <CursorGlow color={stepColors[step] || 'var(--brand)'} intensity={0.32} radius={350} />

      {/* Premium Header */}
      <div className="backdrop-blur-xl bg-panel/85 border-b border-edge-soft sticky top-0 z-50">
        <div className="max-w-4xl mx-auto px-4 py-4 flex items-center justify-between">
          <div className="flex items-center cursor-pointer" onClick={() => router.push('/')}>
            <TybuelLogo size="sm" animated />
          </div>
          <div className="flex items-center gap-3">
            <ThemeToggleButton size="sm" />
            <button
              onClick={() => router.push('/portal/login')}
              className="text-ink-soft hover:text-brand-ink text-xs transition-colors duration-300 font-medium font-mono cursor-pointer"
            >
              Portal Sign In
            </button>
          </div>
        </div>
      </div>

      {/* Progress Steps */}
      <div className="max-w-4xl mx-auto px-4 py-8 relative z-10">
        <div className="flex items-center justify-between mb-12 bg-panel/75 border border-edge-soft rounded-2xl p-4 backdrop-blur-md">
          {['provider', 'service', 'staff', 'time', 'details'].filter(s => {
            // Hide provider step if already selected
            if (s === 'provider' && selectedProvider) return false;
            // Hide staff step for independent_specialist providers
            if (s === 'staff' && selectedProvider?.provider_type === 'independent_specialist') return false;
            return true;
          }).map((s, index) => {
            const visibleSteps = ['provider', 'service', 'staff', 'time', 'details'].filter(st => {
              if (st === 'provider' && selectedProvider) return false;
              if (st === 'staff' && selectedProvider?.provider_type === 'independent_specialist') return false;
              return true;
            });
            const stepIndex = visibleSteps.indexOf(step);
            const currentIndex = visibleSteps.indexOf(s);
            const isCompleted = stepIndex > currentIndex || step === 'confirm' || step === 'success';
            const isActive = step === s;
            const stepNames = {
              provider: 'Destination',
              service: 'Treatment',
              staff: 'Specialist',
              time: 'Reserve Slot',
              details: 'Your Info',
              payment: 'Payment',
            };
            const stepSummaries = {
              provider: selectedProvider ? selectedProvider.display_name : 'Select Venue',
              service: selectedServices.length > 0 ? selectedServices.map(s => s.name).join(', ') : 'Select Treatment',
              staff: selectedSpecialist ? selectedSpecialist.name : 'Preferred Specialist',
              time: selectedTime ? `${selectedDate} @ ${selectedTime}` : 'Choose Time',
              details: customerDetails.name ? customerDetails.name : 'Your Info',
              payment: paymentInstruction?.customerAction === 'pay_now' ? 'Payment' : '',
            };

            return (
              <div key={s} className="flex items-center flex-1 last:flex-none">
                <div className="flex items-center gap-3">
                  <div
                    className={`w-7 h-7 rounded-lg flex items-center justify-center text-xs font-semibold font-mono transition-all duration-500 border ${
                      isActive
                        ? 'bg-gradient-to-br from-brand to-brand-2 text-on-brand border-brand shadow-md shadow-brand/15'
                        : isCompleted
                        ? 'bg-brand/15 text-brand-ink border-brand/30'
                        : 'bg-panel-2 text-ink-mute border-edge-soft'
                    }`}
                  >
                    {isCompleted ? (
                      <Check className="w-3.5 h-3.5" />
                    ) : (
                      currentIndex + 1
                    )}
                  </div>
                  <div className="hidden sm:flex flex-col text-left">
                    <span className={`text-[10px] font-semibold tracking-wider font-mono uppercase ${isActive ? 'text-brand-ink' : 'text-ink-mute'}`}>
                      {stepNames[s as keyof typeof stepNames]}
                    </span>
                    <span className="text-[11px] text-ink-soft max-w-[120px] truncate font-medium">
                      {stepSummaries[s as keyof typeof stepSummaries]}
                    </span>
                  </div>
                </div>
                {currentIndex < visibleSteps.length - 1 && (
                  <div
                    className={`flex-grow h-px mx-4 transition-all duration-700 ${
                      isCompleted
                        ? 'bg-gradient-to-r from-brand/50 to-edge'
                        : 'bg-edge-soft'
                    }`}
                  />
                )}
              </div>
            );
          })}
        </div>

        {error && step !== 'confirm' && (
          <div role="alert" className="mb-6 rounded-2xl border border-bad/30 bg-bad/10 px-4 py-3 text-sm text-bad">
            {error}
          </div>
        )}

        {/* Dynamic content rendering */}
        <AnimatePresence mode="wait">
          {step === 'provider' && (
            <motion.div
              key="salon-step"
              initial={{ opacity: 0, y: 15 }}
              animate={{ opacity: 1, y: 0 }}
              exit={{ opacity: 0, y: -15 }}
              transition={{ type: 'spring', stiffness: 200, damping: 20 }}
            >
              <div className="text-left mb-8">
                <h2 className="font-display text-2xl md:text-3xl font-extrabold tracking-tight text-ink mb-2">Discover Destinations</h2>
                <p className="text-ink-soft text-sm">Find your ideal salon, spa, or wellness studio on TYBUEL</p>
              </div>

              {/* View mode toggle */}
              <div className="flex items-center gap-2 mb-6">
                <button
                  onClick={() => setViewMode('list')}
                  className={`flex items-center gap-2 px-4 py-2 rounded-xl text-sm font-medium transition-all cursor-pointer ${
                    viewMode === 'list'
                      ? 'bg-brand text-on-brand shadow-md shadow-brand/15'
                      : 'bg-panel-2 text-ink-soft hover:text-ink border border-edge-soft'
                  }`}
                >
                  <Search className="w-4 h-4" />
                  List View
                </button>
                <button
                  onClick={() => setViewMode('map')}
                  className={`flex items-center gap-2 px-4 py-2 rounded-xl text-sm font-medium transition-all cursor-pointer ${
                    viewMode === 'map'
                      ? 'bg-brand text-on-brand shadow-md shadow-brand/15'
                      : 'bg-panel-2 text-ink-soft hover:text-ink border border-edge-soft'
                  }`}
                >
                  <MapIcon className="w-4 h-4" />
                  Map View
                </button>
              </div>

              {viewMode === 'list' ? (
                <>
                  {/* Search bar */}
                  <div className="relative mb-6">
                    <Search className="absolute left-4 top-1/2 -translate-y-1/2 w-5 h-5 text-ink-mute" />
                    <input
                      type="text"
                      placeholder="Search destinations by name or location..."
                      value={searchQuery || ''}
                      onChange={(e) => setSearchQuery(e.target.value)}
                      className="w-full pl-12 pr-4 py-4 bg-field border border-field-border hover:border-field-border-hover rounded-2xl text-ink placeholder:text-ink-mute focus:outline-none focus:border-brand focus:ring-2 focus:ring-brand/20 transition-all shadow-sm"
                    />
                  </div>

                  <div className="grid md:grid-cols-2 gap-4">
                    {providers
                      .filter(p => !searchQuery || (p.display_name || p.name || '').toLowerCase().includes(searchQuery.toLowerCase()))
                      .map((provider) => {
                        const closed = isProviderClosed(provider);
                        return (
                        <motion.button
                          key={provider.id}
                          whileHover={!closed ? { scale: 1.02 } : {}}
                          whileTap={!closed ? { scale: 0.98 } : {}}
                          onClick={() => handleProviderSelect(provider)}
                          className={`p-6 rounded-2xl border border-edge-soft text-left transition-all cursor-pointer group relative ${
                            closed
                              ? 'bg-panel/40 opacity-60'
                              : 'bg-panel/80 hover:bg-panel-2 hover:border-brand/45'
                          }`}
                        >
                          {closed && (
                            <div className="absolute top-3 right-3 flex items-center gap-1 px-2 py-0.5 bg-bad/15 border border-bad/30 rounded-full">
                              <Ban className="w-2.5 h-2.5 text-bad" />
                              <span className="text-[9px] font-mono font-bold text-bad uppercase tracking-wider">Closed</span>
                            </div>
                          )}
                          <div className="flex items-start gap-4">
                            <div className="w-16 h-16 rounded-xl bg-gradient-to-br from-brand/25 to-brand-2/10 border border-brand/25 flex items-center justify-center text-ink text-xl font-display font-bold flex-shrink-0 group-hover:from-brand/35 group-hover:to-brand-2/20 transition-all">
                              {(provider.display_name || provider.name || 'P').charAt(0)}
                            </div>
                            <div className="flex-1 min-w-0">
                              <h3 className="text-ink font-display font-semibold text-lg mb-1 truncate">{provider.display_name}</h3>
                              <div className="flex items-center gap-2 text-xs text-ink-soft mb-2">
                                <MapPin className="w-3 h-3 text-brand-ink" />
                                <span className="truncate">{provider.city || 'Kampala'}</span>
                              </div>
                              <div className="flex items-center gap-3">
                                {provider.rating && typeof provider.rating === 'number' && (
                                  <div className="flex items-center gap-1">
                                    <Star className="w-3 h-3 text-accent-gold fill-accent-gold" />
                                    <span className="text-xs text-ink-soft">{provider.rating.toFixed(1)}</span>
                                  </div>
                                )}
                                <span className="text-xs text-ink-mute">•</span>
                                <span className={`text-xs ${closed ? 'text-bad/80' : 'text-brand-ink font-medium'}`}>
                                  {closed ? 'Not accepting bookings' : 'Reserve visit'}
                                </span>
                              </div>
                            </div>
                          </div>
                        </motion.button>
                        );
                      })}

                  </div>

                  {providers.length === 0 && (
                    <div className="text-center py-12">
                      <p className="text-ink-soft">No destinations found</p>
                    </div>
                  )}
                </>
              ) : (
                <div className="h-[500px] rounded-2xl overflow-hidden border border-edge">
                  <ProviderDiscoveryMap onProviderSelect={handleProviderSelect} />
                </div>
              )}
            </motion.div>
          )}

          {step === 'service' && (
            <motion.div
              key="service-step"
              initial={{ opacity: 0, y: 15 }}
              animate={{ opacity: 1, y: 0 }}
              exit={{ opacity: 0, y: -15 }}
              transition={{ type: 'spring', stiffness: 200, damping: 20 }}
            >
              <div className="text-left mb-8">
                <h2 className="font-display text-2xl md:text-3xl font-extrabold tracking-tight text-ink mb-2">Choose Treatment</h2>
                <p className="text-ink-soft text-sm">Select the experience you&apos;d like to reserve</p>
              </div>

              {!!selectedProvider?.locations?.length && selectedProvider.locations.length > 1 && (
                <section aria-labelledby="booking-location-heading" className="mb-6 rounded-2xl border border-edge-soft bg-panel/80 p-4">
                  <h3 id="booking-location-heading" className="mb-3 text-sm font-semibold text-ink">Choose a location</h3>
                  <div className="flex flex-wrap gap-2">
                    {selectedProvider.locations.map((location) => (
                      <button key={location.id} type="button" onClick={() => handleLocationSelect(location.id)}
                        aria-pressed={selectedLocationId === location.id}
                        className={`rounded-xl border px-4 py-2 text-sm transition-colors ${selectedLocationId === location.id ? 'border-brand bg-brand/10 text-brand-ink' : 'border-edge bg-panel-2 text-ink-soft hover:text-ink'}`}>
                        {location.name}{location.city ? ` · ${location.city}` : ''}
                      </button>
                    ))}
                  </div>
                </section>
              )}

              {/* ── Provider Closed Banner ── */}
              {isProviderClosed(selectedProvider) ? (
                <div className="text-center py-16 px-8 rounded-2xl bg-panel/60 border border-edge-soft">
                  <div className="w-20 h-20 mx-auto mb-6 rounded-full bg-bad/10 border border-bad/25 flex items-center justify-center">
                    <Ban className="w-10 h-10 text-bad" />
                  </div>
                  <h3 className="text-ink font-display font-semibold text-xl mb-3">
                    {selectedProvider?.display_name || 'This provider'} is not accepting bookings
                  </h3>
                  <p className="text-ink-soft text-sm max-w-md mx-auto mb-2">
                    This location is currently closed or temporarily unavailable for online booking.
                  </p>
                  <p className="text-ink-mute text-xs max-w-sm mx-auto mb-8">
                    Please contact {selectedProvider?.display_name || 'the provider'} directly, or check back later.
                  </p>
                  <button
                    onClick={() => setStep('provider')}
                    className="px-6 py-2.5 bg-panel-2 hover:bg-panel border border-edge rounded-xl text-ink text-xs font-mono font-semibold transition-all cursor-pointer"
                  >
                    ← Browse Other Destinations
                  </button>
                </div>
              ) : isLoading ? (
                <div role="status" className="flex items-center justify-center gap-3 rounded-2xl border border-edge-soft bg-panel/80 px-6 py-10 text-sm text-ink-soft"><Loader2 className="h-5 w-5 animate-spin text-brand-ink" />Loading services and professionals for this location…</div>
              ) : !!selectedProvider?.locations?.length && !selectedLocationId ? (
                <div className="rounded-2xl border border-edge-soft bg-panel/80 px-6 py-8 text-center">
                  <MapPin className="mx-auto mb-3 h-7 w-7 text-brand-ink" />
                  <h3 className="font-display text-lg font-semibold text-ink">Choose a location to continue</h3>
                  <p className="mt-1 text-sm text-ink-soft">Services and appointment times depend on the business location.</p>
                </div>
              ) : services.length === 0 ? (
                <div className="text-center py-16 px-8 rounded-2xl bg-panel/60 border border-edge-soft">
                  <div className="w-20 h-20 mx-auto mb-6 rounded-full bg-panel-2 border border-edge flex items-center justify-center">
                    <Info className="w-10 h-10 text-brand-ink" />
                  </div>
                  <h3 className="text-ink font-display font-semibold text-xl mb-3">No Services Available</h3>
                  <p className="text-ink-soft text-sm max-w-md mx-auto mb-6">
                    {selectedProvider?.display_name || 'This provider'} hasn&apos;t added any services yet. Please check back later or contact them directly.
                  </p>
                  <button
                    onClick={() => setStep('provider')}
                    className="px-6 py-2.5 bg-panel-2 hover:bg-panel border border-edge rounded-xl text-ink text-xs font-mono font-semibold transition-all cursor-pointer"
                  >
                    ← Browse Other Destinations
                  </button>
                </div>
              ) : (
                <>
                  <div className="grid md:grid-cols-2 gap-4">
                    {services.map((service) => {
                      const isSelected = selectedServices.some(s => s.id === service.id);
                      return (
                        <motion.button
                          key={service.id}
                          whileHover={{ scale: 1.01 }}
                          whileTap={{ scale: 0.99 }}
                          onClick={() => handleServiceSelect(service)}
                          className={`p-6 rounded-2xl border text-left transition-all cursor-pointer ${
                            isSelected
                              ? 'border-brand bg-brand/12 shadow-lg shadow-brand/10'
                              : 'border-edge-soft bg-panel/80 hover:bg-panel-2 hover:border-edge'
                          }`}
                        >
                          <div className="flex justify-between items-start gap-4 mb-2">
                            <h3 className="text-ink font-display font-semibold text-base">{service.name}</h3>
                            <span className="text-brand-ink font-display font-bold text-sm whitespace-nowrap">
                              {service.price.toLocaleString('en-UG', { minimumFractionDigits: 0, maximumFractionDigits: 0 })} UGX
                            </span>
                          </div>
                          <div className="flex items-center gap-1.5 text-ink-soft text-xs mt-2">
                            <Clock className="w-3.5 h-3.5 text-brand-ink" />
                            <span>{service.duration || 0} min</span>
                          </div>
                        </motion.button>
                      );
                    })}
                  </div>

                  {selectedServices.length > 0 && (
                    <div className="flex justify-end mt-6">
                      <button
                        onClick={handleServiceContinue}
                        className="px-8 py-3 bg-gradient-to-r from-brand to-brand-2 hover:brightness-110 transition-all text-on-brand font-semibold rounded-xl text-sm shadow-lg shadow-brand/20 flex items-center justify-center gap-2 cursor-pointer"
                      >
                        Continue
                        <ArrowRight className="w-4 h-4" />
                      </button>
                    </div>
                  )}
                </>
              )}
            </motion.div>
          )}

          {step === 'staff' && (
            <motion.div
              key="staff-step"
              initial={{ opacity: 0, y: 15 }}
              animate={{ opacity: 1, y: 0 }}
              exit={{ opacity: 0, y: -15 }}
              transition={{ type: 'spring', stiffness: 200, damping: 20 }}
            >
              <div className="text-left mb-8">
                <h2 className="font-display text-2xl md:text-3xl font-extrabold tracking-tight text-ink mb-2">Choose Specialist</h2>
                <p className="text-ink-soft text-sm">Select your preferred specialist or skip to assign automatically</p>
              </div>

              {/* ── Guard: provider closed → no staff shown ── */}
              {isProviderClosed(selectedProvider) ? (
                <div className="text-center py-12 px-8 rounded-2xl bg-panel/60 border border-edge-soft">
                  <div className="w-16 h-16 mx-auto mb-5 rounded-full bg-bad/10 border border-bad/25 flex items-center justify-center">
                    <Ban className="w-8 h-8 text-bad" />
                  </div>
                  <h3 className="text-ink font-display font-semibold text-lg mb-2">
                    {selectedProvider?.display_name || 'This provider'} is currently closed
                  </h3>
                  <p className="text-ink-soft text-sm max-w-sm mx-auto mb-6">
                    This location is not accepting bookings at the moment. Specialists are listed here but cannot be booked.
                  </p>
                  <button
                    onClick={() => setStep('provider')}
                    className="px-6 py-2.5 bg-panel-2 hover:bg-panel border border-edge rounded-xl text-ink text-xs font-mono font-semibold transition-all cursor-pointer"
                  >
                    ← Browse Other Destinations
                  </button>
                </div>
              ) : (
                <>
                  {isLoading ? (
                    <div className="flex items-center justify-center gap-3 rounded-2xl border border-edge-soft bg-panel/80 px-5 py-8 text-sm text-ink-soft"><Loader2 className="h-5 w-5 animate-spin text-brand-ink" />Loading eligible professionals…</div>
                  ) : specialists.length === 0 ? (
                    <div className="rounded-2xl border border-edge-soft bg-panel/80 px-5 py-8 text-center text-sm text-ink-soft">No professionals are currently eligible for this service at this location. You can continue only if the business permits automatic assignment.</div>
                  ) : (
                  <div className="grid md:grid-cols-3 gap-4">
                    {Array.isArray(specialists) && specialists.map((specialist) => (
                      <motion.button
                        key={specialist.id}
                        whileHover={{ scale: 1.01 }}
                        whileTap={{ scale: 0.99 }}
                        onClick={() => handleStaffSelect(specialist)}
                        className={`p-6 rounded-2xl border text-center transition-all cursor-pointer ${
                          selectedSpecialist?.id === specialist.id
                            ? 'border-brand bg-brand/12 shadow-lg shadow-brand/10'
                            : 'border-edge-soft bg-panel/80 hover:bg-panel-2 hover:border-edge'
                        }`}
                      >
                        <div className="w-14 h-14 mx-auto rounded-full bg-gradient-to-tr from-brand/25 to-brand-2/15 border border-brand/30 text-brand-ink flex items-center justify-center text-sm font-display font-bold mb-3">
                          {specialist.name.split(' ').map(n => n[0]).join('')}
                        </div>
                        <h3 className="text-ink font-display font-semibold text-base mb-1">{specialist.name}</h3>
                        <span className="text-ink-mute text-xs font-mono uppercase tracking-wider">{specialist.role || 'Specialist'}</span>
                      </motion.button>
                    ))}
                  </div>
                  )}

                  <div className="flex justify-between items-center mt-6">
                    <button
                      onClick={() => setStep('service')}
                      className="text-ink-soft hover:text-ink text-xs font-mono font-medium transition-colors cursor-pointer"
                    >
                      ← Back to treatments
                    </button>
                    <button
                      onClick={() => handleStaffSelect(null)}
                      className="px-5 py-2.5 bg-panel-2 hover:bg-panel border border-edge rounded-xl text-ink text-xs font-mono font-semibold transition-all cursor-pointer"
                    >
                      Skip specialist selection →
                    </button>
                  </div>
                </>
              )}
            </motion.div>
          )}

          {step === 'time' && (
            <motion.div
              key="time-step"
              initial={{ opacity: 0, y: 15 }}
              animate={{ opacity: 1, y: 0 }}
              exit={{ opacity: 0, y: -15 }}
              transition={{ type: 'spring', stiffness: 200, damping: 20 }}
            >
              <div className="text-left mb-8">
                <h2 className="font-display text-2xl md:text-3xl font-extrabold tracking-tight text-ink mb-2">Reserve Slot</h2>
                <p className="text-ink-soft text-sm">Select your preferred appointment date and time</p>
              </div>

              <div className="flex flex-col md:flex-row gap-6 mb-8">
                <div className="flex flex-col text-left p-5 bg-panel/80 border border-edge-soft rounded-2xl backdrop-blur-md w-full md:w-1/3">
                  <span className="text-[9px] font-bold tracking-wider font-mono text-ink-mute uppercase mb-3">SELECT DATE</span>
                  <input
                    type="date"
                    value={selectedDate}
                    onChange={(e) => setSelectedDate(e.target.value)}
                    className="w-full px-4 py-3 bg-field border border-field-border hover:border-field-border-hover rounded-xl text-ink font-mono text-sm focus:outline-none focus:border-brand focus:ring-2 focus:ring-brand/20 transition-colors cursor-pointer shadow-sm"
                    min={new Date().toISOString().split('T')[0]}
                  />
                </div>

                <div className="flex-1 text-left p-5 bg-panel/80 border border-edge-soft rounded-2xl backdrop-blur-md">
                  <div className="flex items-center gap-2 mb-4">
                    <span className="text-[9px] font-bold tracking-wider font-mono text-ink-mute uppercase">AVAILABLE TIMESLOTS</span>
                    <button
                      onClick={() => setShowInfoPopover(!showInfoPopover)}
                      className="text-ink-mute hover:text-brand-ink transition-colors cursor-pointer"
                    >
                      <Info className="w-3.5 h-3.5" />
                    </button>
                  </div>

                  {/* Info Popover */}
                  <AnimatePresence>
                    {showInfoPopover && (
                      <motion.div
                        initial={{ opacity: 0, y: -10 }}
                        animate={{ opacity: 1, y: 0 }}
                        exit={{ opacity: 0, y: -10 }}
                        className="mb-4 p-4 bg-panel-2 border border-edge rounded-xl"
                      >
                        <div className="flex justify-between items-start mb-3">
                          <h4 className="text-ink font-display font-semibold text-sm">Booking information</h4>
                          <button
                            onClick={() => setShowInfoPopover(false)}
                            className="text-ink-mute hover:text-ink transition-colors cursor-pointer"
                          >
                            <X className="w-4 h-4" />
                          </button>
                        </div>
                        <ul className="space-y-2 text-xs text-ink-soft">
                          {selectedServices.length > 0 && selectedServices[0].duration && (
                            <li className="flex items-start gap-2">
                              <span className="text-brand-ink">•</span>
                              <span>This service takes <strong>{selectedServices[0].duration} minutes</strong>.</span>
                            </li>
                          )}
                          {selectedServices.length > 0 && (selectedServices[0].min_booking_notice || 0) > 0 && (
                            <li className="flex items-start gap-2">
                              <span className="text-brand-ink">•</span>
                              <span>Appointments require <strong>{selectedServices[0].min_booking_notice} hours&apos; notice</strong>.</span>
                            </li>
                          )}
                          <li className="flex items-start gap-2">
                            <span className="text-brand-ink">•</span>
                            <span>Available times depend on the specialist&apos;s working hours and existing appointments.</span>
                          </li>
                        </ul>
                      </motion.div>
                    )}
                  </AnimatePresence>

                  <div className="grid grid-cols-2 sm:grid-cols-4 md:grid-cols-5 gap-3">
                    {isLoading ? (
                      <div className="col-span-full py-8 flex justify-center">
                        <Loader2 className="w-6 h-6 text-brand-ink animate-spin" />
                      </div>
                    ) : timeSlots.length > 0 ? (
                      timeSlots.map((slot) => (
                        <motion.button
                          key={slot.time}
                          whileHover={{ scale: 1.02 }}
                          whileTap={{ scale: 0.98 }}
                          onClick={() => slot.available && handleTimeSelect(slot.time)}
                          disabled={!slot.available}
                          className={`p-3.5 rounded-xl border font-mono text-xs transition-all flex flex-col items-center justify-center gap-1 ${
                            selectedTime === slot.time
                              ? 'border-brand bg-brand/15 text-brand-ink shadow-md shadow-brand/10 cursor-pointer'
                              : slot.available
                              ? 'border-edge-soft bg-panel-2 hover:border-brand/40 text-ink cursor-pointer'
                              : 'border-edge-soft bg-panel-2/40 text-ink-mute cursor-not-allowed opacity-50'
                          }`}
                        >
                          <span className="font-medium">{slot.time}</span>
                          {slot.available ? (
                            <LockOpen className="w-3 h-3 text-ok" />
                          ) : (
                            <Lock className="w-3 h-3 text-bad" />
                          )}
                          <span className="text-[9px] opacity-75">
                            {slot.available ? 'Available' : 'Unavailable'}
                          </span>
                        </motion.button>
                      ))
                    ) : (
                      <div className="col-span-full py-8 text-center flex flex-col items-center justify-center">
                        {availabilityStatus?.status === 'configuration_required' ? (
                          <>
                            {/* Could be PROVIDER_DISABLED or setup missing */}
                            {availabilityStatus.reason === 'provider_disabled' ? (
                              <>
                                <Ban className="w-8 h-8 text-bad/75 mb-3" />
                                <p className="text-ink font-medium text-sm max-w-sm">
                                  <strong>{selectedProvider?.display_name || 'This provider'}</strong> is not currently accepting bookings.
                                </p>
                                <p className="text-ink-mute text-xs mt-2">
                                  Please contact them directly or check back later.
                                </p>
                              </>
                            ) : (
                              <>
                                <Info className="w-8 h-8 text-warn/80 mb-3" />
                                <p className="text-ink font-medium text-sm max-w-sm">
                                  {availabilityStatus.message || "Online booking isn't currently set up for this provider."}
                                </p>
                                <p className="text-ink-mute text-xs mt-2">Please contact {selectedProvider?.display_name || 'the provider'} directly or try again later.</p>
                              </>
                            )}
                          </>
                        ) : availabilityStatus?.status === 'closed' ? (
                          <>
                            <Info className="w-8 h-8 text-ink-mute mb-3" />
                            <p className="text-ink font-medium text-sm">
                              {selectedProvider?.display_name
                                ? <><strong>{selectedProvider.display_name}</strong> is closed on this day.</>
                                : availabilityStatus.message || 'No appointments available on this date.'}
                            </p>
                            <p className="text-ink-mute text-xs mt-2">Please select another date.</p>
                          </>
                        ) : (
                          <>
                            <Info className="w-8 h-8 text-ink-mute mb-3" />
                            <p className="text-ink font-medium text-sm max-w-sm">
                              {getNoAvailabilityMessage()}
                            </p>
                            <p className="text-ink-mute text-xs mt-2">Try another date.</p>
                          </>
                        )}
                      </div>
                    )}

                  </div>
                </div>
              </div>

              <div className="flex justify-between items-center">
                <button
                  onClick={() => selectedProvider?.provider_type === 'independent_specialist' ? setStep('service') : setStep('staff')}
                  className="text-ink-soft hover:text-ink text-xs font-mono font-medium transition-colors cursor-pointer"
                >
                  ← Back to {selectedProvider?.provider_type === 'independent_specialist' ? 'treatments' : 'specialist'}
                </button>
              </div>
            </motion.div>
          )}

          {step === 'details' && (
            <motion.div
              key="details-step"
              initial={{ opacity: 0, y: 15 }}
              animate={{ opacity: 1, y: 0 }}
              exit={{ opacity: 0, y: -15 }}
              transition={{ type: 'spring', stiffness: 200, damping: 20 }}
            >
              <div className="text-left mb-8">
                <h2 className="font-display text-2xl md:text-3xl font-extrabold tracking-tight text-ink mb-2">Your Details</h2>
                <p className="text-ink-soft text-sm">Provide your contact information</p>
              </div>

              {!showFindDetails && !foundCustomer && (
                <div className="bg-panel/80 border border-edge-soft rounded-2xl p-4 mb-6">
                  <p className="text-ink-soft text-sm mb-3">Have you visited us before?</p>
                  <div className="flex gap-3">
                    <button
                      onClick={() => setShowFindDetails(true)}
                      className="flex-1 py-2.5 rounded-lg bg-brand/15 text-brand-ink font-medium hover:bg-brand/25 transition-colors text-sm cursor-pointer"
                    >
                      Find my details
                    </button>
                    <button
                      onClick={() => setShowFindDetails(false)}
                      className="flex-1 py-2.5 rounded-lg bg-panel-2 text-ink-soft font-medium hover:text-ink border border-edge-soft transition-colors text-sm cursor-pointer"
                    >
                      I&apos;m new here
                    </button>
                  </div>
                </div>
              )}

              {showFindDetails && !foundCustomer && (
                <FindMyDetails
                  providerId={selectedProvider?.id}
                  locationId={undefined}
                  onCustomerFound={(customer) => {
                    setFoundCustomer(customer);
                    setCustomerDetails({
                      name: customer.name,
                      phone: customer.phone,
                      email: customer.email || '',
                    });
                  }}
                  onCancel={() => setShowFindDetails(false)}
                />
              )}

              {foundCustomer && (
                <div className="bg-ok/10 border border-ok/30 rounded-2xl p-4 mb-6">
                  <div className="flex items-center gap-3 mb-3">
                    <div className="w-8 h-8 rounded-full bg-ok/20 flex items-center justify-center flex-shrink-0">
                      <span className="text-ok text-lg">👋</span>
                    </div>
                    <div className="flex-1 min-w-0">
                      <p className="text-ok font-semibold text-sm">Welcome back, {foundCustomer.name.split(' ')[0]}!</p>
                      <p className="text-ink-soft text-xs">
                        We found your details from a previous visit.
                      </p>
                    </div>
                  </div>
                  <button
                    onClick={() => {
                      setFoundCustomer(null);
                      setCustomerDetails({ name: '', phone: '', email: '' });
                    }}
                    className="w-full py-2 rounded-lg bg-panel-2 text-ink-soft font-medium hover:text-ink transition-colors text-sm cursor-pointer"
                  >
                    Not you? Find again
                  </button>
                </div>
              )}

              <div className="space-y-4 max-w-md">
                <div>
                  <label className="block text-sm font-medium text-ink-soft mb-2">Full Name *</label>
                  <input
                    type="text"
                    value={customerDetails.name}
                    onChange={(e) => setCustomerDetails({ ...customerDetails, name: e.target.value })}
                    placeholder="Enter your name"
                    className="w-full px-4 py-3 bg-field border border-field-border hover:border-field-border-hover rounded-xl text-ink placeholder:text-ink-mute focus:outline-none focus:border-brand focus:ring-2 focus:ring-brand/20 transition-colors shadow-sm"
                  />
                </div>
                <div>
                  <label className="block text-sm font-medium text-ink-soft mb-2">Phone Number *</label>
                  <input
                    type="tel"
                    value={customerDetails.phone}
                    onChange={(e) => setCustomerDetails({ ...customerDetails, phone: e.target.value })}
                    placeholder="Enter your phone"
                    className="w-full px-4 py-3 bg-field border border-field-border hover:border-field-border-hover rounded-xl text-ink placeholder:text-ink-mute focus:outline-none focus:border-brand focus:ring-2 focus:ring-brand/20 transition-colors shadow-sm"
                  />
                </div>
                <div>
                  <label className="block text-sm font-medium text-ink-soft mb-2">Email (optional)</label>
                  <input
                    type="email"
                    value={customerDetails.email}
                    onChange={(e) => setCustomerDetails({ ...customerDetails, email: e.target.value })}
                    placeholder="Enter your email"
                    className="w-full px-4 py-3 bg-field border border-field-border hover:border-field-border-hover rounded-xl text-ink placeholder:text-ink-mute focus:outline-none focus:border-brand focus:ring-2 focus:ring-brand/20 transition-colors shadow-sm"
                  />
                </div>
              </div>

              <div className="flex justify-between items-center mt-8">
                <button
                  onClick={() => setStep('time')}
                  className="text-ink-soft hover:text-ink text-xs font-mono font-medium transition-colors cursor-pointer"
                >
                  ← Back to time
                </button>
                <button
                  onClick={async () => {
                    if (!selectedProvider || selectedServices.length === 0) return;
                    setIsLoading(true);
                    setError('');
                    try {
                      const instructions = await apiClient.getProviderServicePaymentInstructions(
                        selectedProvider.id, 
                        selectedServices[0].id
                      );
                      setPaymentInstruction(instructions);
                      if (instructions.customerAction === 'pay_now') {
                        setStep('payment');
                      } else {
                        setStep('confirm');
                      }
                    } catch (err: unknown) {
                      console.error('Failed to get payment instructions:', err);
                      const message = (err as { response?: { data?: { message?: string } } })?.response?.data?.message;
                      setError(
                        message
                          ? `Failed to fetch payment details: ${message}`
                          : 'Failed to fetch payment details. Please try again.'
                      );
                    } finally {
                      setIsLoading(false);
                    }
                  }}
                  disabled={isLoading}
                  className="px-8 py-3 bg-gradient-to-r from-brand to-brand-2 hover:brightness-110 transition-all text-on-brand font-semibold rounded-xl text-sm shadow-lg shadow-brand/20 flex items-center justify-center gap-2 disabled:opacity-50 cursor-pointer"
                >
                  {isLoading ? <Loader2 className="w-4 h-4 animate-spin" /> : 'Continue'}
                  {!isLoading && <ArrowRight className="w-4 h-4" />}
                </button>
              </div>
            </motion.div>
          )}

          {step === 'payment' && (
            <motion.div
              key="payment-step"
              initial={{ opacity: 0, y: 15 }}
              animate={{ opacity: 1, y: 0 }}
              exit={{ opacity: 0, y: -15 }}
              transition={{ type: 'spring', stiffness: 200, damping: 20 }}
            >
              <div className="text-left mb-8">
                <h2 className="font-display text-2xl md:text-3xl font-extrabold tracking-tight text-ink mb-2">Payment</h2>
                <p className="text-ink-soft text-sm">Complete payment to secure your booking</p>
              </div>

              {paymentInstruction && (
                <div className="bg-panel/80 border border-edge-soft rounded-2xl p-6 mb-8">
                  <div className="flex justify-between items-center mb-4">
                    <span className="text-ink-soft font-medium">Amount Due Now</span>
                    <span className="text-brand-ink font-display font-bold text-xl">{paymentInstruction.amountDueNow?.toLocaleString('en-UG', { minimumFractionDigits: 0, maximumFractionDigits: 0 })} {paymentInstruction.currency || 'UGX'}</span>
                  </div>
                  <p className="text-ink-soft text-sm mb-6">{paymentInstruction.message}</p>
                  
                  <div className="space-y-3">
                    <span className="text-[10px] font-bold tracking-wider font-mono text-ink-mute uppercase block mb-2">Select Payment Method</span>
                    {paymentInstruction.eligibleMethods?.map((method: PaymentMethod) => (
                      <button
                        key={method.id}
                        onClick={() => setSelectedPaymentMethod({ id: method.id.toString(), provider: method.provider })}
                        className={`w-full p-4 rounded-xl border flex items-center justify-between transition-all cursor-pointer ${
                          selectedPaymentMethod?.id === method.id.toString()
                            ? 'border-brand bg-brand/12 text-ink'
                            : 'border-edge bg-panel-2 hover:border-edge-strong text-ink-soft'
                        }`}
                      >
                        <span className="font-medium">{method.display_name || method.name || method.provider}</span>
                        {selectedPaymentMethod?.id === method.id.toString() && <CheckCircle2 className="w-5 h-5 text-brand-ink" />}
                      </button>
                    ))}
                  </div>
                </div>
              )}

              <div className="flex justify-between items-center mt-8">
                <button
                  onClick={() => setStep('details')}
                  className="text-ink-soft hover:text-ink text-xs font-mono font-medium transition-colors cursor-pointer"
                >
                  ← Back to details
                </button>
                <button
                  onClick={() => setStep('confirm')}
                  disabled={!selectedPaymentMethod}
                  className="px-8 py-3 bg-gradient-to-r from-brand to-brand-2 hover:brightness-110 transition-all text-on-brand font-semibold rounded-xl text-sm shadow-lg shadow-brand/20 flex items-center justify-center gap-2 disabled:opacity-50 cursor-pointer"
                >
                  Continue to Confirm
                  <ArrowRight className="w-4 h-4" />
                </button>
              </div>
            </motion.div>
          )}

          {step === 'confirm' && (
            <motion.div
              key="confirm-step"
              initial={{ opacity: 0, y: 15 }}
              animate={{ opacity: 1, y: 0 }}
              exit={{ opacity: 0, y: -15 }}
              transition={{ type: 'spring', stiffness: 200, damping: 20 }}
            >
              <div className="text-left mb-8">
                <h2 className="font-display text-2xl md:text-3xl font-extrabold tracking-tight text-ink mb-2">Confirm Booking</h2>
                <p className="text-ink-soft text-sm">Review your appointment details</p>
              </div>

              <div className="bg-panel/80 border border-edge-soft rounded-2xl p-6 space-y-4">
                {selectedProvider && (
                  <div>
                    <span className="text-ink-mute text-xs font-mono uppercase">Location</span>
                    <p className="text-ink font-semibold">{selectedProvider.display_name}</p>
                  </div>
                )}
                {selectedServices.length > 0 && (
                  <div>
                    <span className="text-ink-mute text-xs font-mono uppercase">Services</span>
                    <p className="text-ink font-semibold">{selectedServices.map(s => s.name).join(', ')}</p>
                  </div>
                )}
                {selectedSpecialist && (
                  <div>
                    <span className="text-ink-mute text-xs font-mono uppercase">Specialist</span>
                    <p className="text-ink font-semibold">{selectedSpecialist.name}</p>
                  </div>
                )}
                <div>
                  <span className="text-ink-mute text-xs font-mono uppercase">Date & Time</span>
                  <p className="text-ink font-semibold">{selectedDate} @ {selectedTime}</p>
                </div>
                <div>
                  <span className="text-ink-mute text-xs font-mono uppercase">Contact</span>
                  <p className="text-ink font-semibold">{customerDetails.name} - {customerDetails.phone}</p>
                </div>
                {paymentInstruction && (
                  <div className="pt-4 mt-4 border-t border-edge-soft">
                    <span className="text-ink-mute text-xs font-mono uppercase">Payment Summary</span>
                    <div className="flex justify-between mt-2">
                      <span className="text-ink-soft">Amount Due Now</span>
                      <span className="text-ink font-bold">{paymentInstruction.amountDueNow?.toLocaleString('en-UG', { minimumFractionDigits: 0, maximumFractionDigits: 0 })} {paymentInstruction.currency || 'UGX'}</span>
                    </div>
                    {(paymentInstruction.amountRemaining ?? 0) > 0 && (
                      <div className="flex justify-between mt-1">
                        <span className="text-ink-soft">Pay at Venue</span>
                        <span className="text-ink font-medium">{paymentInstruction.amountRemaining?.toLocaleString('en-UG', { minimumFractionDigits: 0, maximumFractionDigits: 0 })} {paymentInstruction.currency || 'UGX'}</span>
                      </div>
                    )}
                  </div>
                )}
              </div>

              {error && (
                <div className="mt-4 px-4 py-3 rounded-xl bg-bad/10 border border-bad/30 text-bad text-sm">
                  {error}
                </div>
              )}

              <div className="flex justify-between items-center mt-8">
                <button
                  onClick={() => setStep(paymentInstruction?.customerAction === 'pay_now' ? 'payment' : 'details')}
                  className="text-ink-soft hover:text-ink text-xs font-mono font-medium transition-colors cursor-pointer"
                >
                  ← Back
                </button>
                <button
                  onClick={async () => {
                    setIsLoading(true);
                    setError('');
                    try {
                      const response = await apiClient.createBookingWithAccount({
                        provider_id: selectedProvider?.id,
                        // Explicit branch so the booking is visible in the owner's
                        // location-scoped dashboard. Backend resolves a fallback if absent.
                        location_id: selectedLocationId || selectedProvider?.primary_location_id || undefined,
                        service_id: selectedServices.map(s => s.id),
                        specialist_id: selectedSpecialist?.id || null,
                        date: selectedDate,
                        time: selectedTime,
                        customer_name: customerDetails.name,
                        customer_phone: customerDetails.phone,
                        customer_email: customerDetails.email,
                        create_account: false, // For now, just a guest booking
                        payment_method_id: selectedPaymentMethod ? parseInt(selectedPaymentMethod.id) : null,
                        idempotency_key: crypto.randomUUID()
                      });
                      // Capture booking status from response
                      setBookingStatus(response.booking?.status || null);

                      // If Flutterwave was selected, redirect to Flutterwave checkout instead of success page
                      const isFlutterwave = selectedPaymentMethod?.provider === 'flutterwave';
                      if (isFlutterwave && response.booking?.id) {
                        const callbackUrl = `${window.location.origin}/payment/flutterwave/callback?booking_id=${encodeURIComponent(response.booking.id)}`;
                        const params = new URLSearchParams({
                          booking_id: response.booking.id,
                          payment_method_id: selectedPaymentMethod.id,
                          email: customerDetails.email,
                          customer_name: customerDetails.name,
                          customer_phone: customerDetails.phone,
                          redirect_url: callbackUrl,
                        });
                        router.push(`/payment/flutterwave?${params.toString()}`);
                      } else {
                        setStep('success');
                      }
                    } catch (err: unknown) {
                      const bookingErr = err as { response?: { data?: { message?: string } } };
                      console.error('Booking failed:', err);
                      setError(bookingErr.response?.data?.message || 'Failed to create booking. Please try again.');
                    } finally {
                      setIsLoading(false);
                    }
                  }}
                  disabled={isLoading}
                  className="px-8 py-3 bg-gradient-to-r from-brand to-brand-2 hover:brightness-110 transition-all text-on-brand font-semibold rounded-xl text-sm shadow-lg shadow-brand/20 flex items-center justify-center gap-2 disabled:opacity-50 cursor-pointer"
                >
                  {isLoading ? <Loader2 className="w-4 h-4 animate-spin" /> : 'Confirm Booking'}
                  {!isLoading && <CheckCircle2 className="w-4 h-4" />}
                </button>
              </div>
            </motion.div>
          )}

          {step === 'success' && (
            <motion.div
              key="success-step"
              initial={{ opacity: 0, y: 15 }}
              animate={{ opacity: 1, y: 0 }}
              exit={{ opacity: 0, y: -15 }}
              transition={{ type: 'spring', stiffness: 200, damping: 20 }}
              className="text-center py-12"
            >
              <div className={`w-20 h-20 mx-auto rounded-full bg-gradient-to-br ${bookingStatus === 'pending' ? 'from-warn/20 to-accent-gold/10 border border-warn/30' : 'from-ok/20 to-ok/10 border border-ok/30'} flex items-center justify-center mb-6`}>
                {bookingStatus === 'pending' ? (
                  <Clock className="w-10 h-10 text-warn" />
                ) : (
                  <CheckCircle2 className="w-10 h-10 text-ok" />
                )}
              </div>
              <h2 className="font-display text-3xl font-extrabold tracking-tight text-ink mb-4">
                {bookingStatus === 'pending' ? 'Booking Submitted!' : 'Booking Confirmed!'}
              </h2>
              <p className="text-ink-soft text-sm mb-8">
                {bookingStatus === 'pending' 
                  ? 'Your appointment request has been submitted and is awaiting approval. You will be notified once it is confirmed.'
                  : 'Your appointment has been successfully booked. You will receive a confirmation shortly.'}
              </p>
              <button
                onClick={() => router.push('/')}
                className="px-8 py-3 bg-gradient-to-r from-brand to-brand-2 hover:brightness-110 transition-all text-on-brand font-semibold rounded-xl text-sm shadow-lg shadow-brand/20 cursor-pointer"
              >
                Return Home
              </button>
            </motion.div>
          )}
        </AnimatePresence>
      </div>
    </div>
  );
}

export default function BookingPage() {
  return (
    <Suspense fallback={<div className="min-h-screen bg-canvas flex items-center justify-center"><Loader2 className="w-8 h-8 animate-spin text-brand-ink" /></div>}>
      <BookingPageContent />
    </Suspense>
  );
}

export { BookingPageContent };
