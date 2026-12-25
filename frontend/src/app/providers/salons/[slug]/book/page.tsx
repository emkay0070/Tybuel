'use client';

import { useState, useEffect, useSyncExternalStore, Suspense } from 'react';
import { useRouter, useSearchParams } from 'next/navigation';
import { motion, AnimatePresence } from 'framer-motion';
import { 
  Crown, Calendar, Clock, User, ArrowRight, 
  CheckCircle2, Loader2, Star, Check, Shield, Info, Search, Phone, MapPin
} from 'lucide-react';
import { apiClient } from '@/lib/api-client';
import { portalApiClient } from '@/lib/portal-api-client';
import { usePortalAuth } from '@/contexts/PortalAuthContext';
import { CursorGlow } from '@/components/ui/cursor-glow';
import { ProviderDiscoveryMap } from '@/components/discovery/ProviderDiscoveryMap';
import AvailabilityCalendar from '@/components/booking/AvailabilityCalendar';
import TybuelLogo, { TybuelMark } from '@/components/ui/TybuelLogo';
import { ThemeToggleButton } from '@/components/ui/ThemeToggleButton';

interface Service {
  id: string;
  name: string;
  category: string;
  price: number;
  duration: number;
}

interface StaffMember {
  id: string;
  name: string;
  role: string;
}

interface PaymentMethod {
  id: string | number;
  provider: string;
  display_name?: string;
  name?: string;
}

interface PaymentInstruction {
  services?: {id:string;price:number;duration:number;before:number;after:number}[];
  customerAction?: string;
  amountDueNow?: number;
  amountRemaining?: number;
  currency?: string;
  message?: string;
  eligibleMethods?: PaymentMethod[];
}

interface BookingResult {
  booking?: {
    id: string;
    status?: string;
  };
  portal_account?: unknown;
}

interface TimeSlot {
  start: string;
  end: string;
  duration: number;
  available_specialists?: Array<{
    id: string;
    name: string;
    skill_level: string;
    price: number;
  }>;
  base_price?: number;
}

function BookPageContent({ slug }: { slug: string }) {
  const router = useRouter();
  const searchParams = useSearchParams();
  const { login } = usePortalAuth();
  const salonSlug = slug;

  console.log('=== BookPageContent mounted ===');
  console.log('Slug:', salonSlug);

  const [step, setStep] = useState<'service' | 'staff' | 'time' | 'details' | 'payment' | 'confirm' | 'success'>('service');
  const [selectedServices, setSelectedServices] = useState<Service[]>([]);
  const [selectedStaff, setSelectedStaff] = useState<StaffMember | null>(null);
  const [selectedSlot, setSelectedSlot] = useState<TimeSlot | null>(null);
  const [selectedDate, setSelectedDate] = useState<Date>(new Date());
  const [customerDetails, setCustomerDetails] = useState({
    name: '',
    phone: '',
    email: '',
  });
  const [createAccount, setCreateAccount] = useState(false);
  const [accountDetails, setAccountDetails] = useState({
    email: '',
    password: '',
    confirmPassword: '',
  });
  const [isLoading, setIsLoading] = useState(false);
  const [error, setError] = useState('');
  const [isLookingUp, setIsLookingUp] = useState(false);
  const [lookupMessage, setLookupMessage] = useState('');
  const [bookingResult, setBookingResult] = useState<BookingResult | null>(null);
  const [services, setServices] = useState<Service[]>([]);
  const [performer, setPerformer] = useState('Specialist');
  const [staff, setStaff] = useState<StaffMember[]>([]);
  const [providerId, setProviderId] = useState<string>('');
  const [primaryLocationId, setPrimaryLocationId] = useState<string>('');
  const mounted = useSyncExternalStore(() => () => {}, () => true, () => false);
  const [showNearbySalons, setShowNearbySalons] = useState(false);
  const [paymentInstruction, setPaymentInstruction] = useState<PaymentInstruction | null>(null);
  const [selectedPaymentMethod, setSelectedPaymentMethod] = useState<{ id: string; provider: string } | null>(null);

  // Fetch salon data from slug
  useEffect(() => {
    if (salonSlug && salonSlug.length > 0) {
      console.log('Fetching salon data for slug:', salonSlug);
      
      apiClient.getProviderBySlug(salonSlug)
        .then((provider) => {
          console.log('Provider fetched:', provider);
          setProviderId(provider.id);
          // Server-resolved primary branch — submitted with the booking so it appears
          // in the owner's location-scoped dashboard.
          if (provider.primary_location_id) {
            setPrimaryLocationId(provider.primary_location_id);
          }
          setPerformer(provider.business_category?.default_specialist_label || 'Specialist');
          return Promise.all([
            provider.services ?? [],
            apiClient.getAssignableSpecialists(salonSlug, provider.primary_location_id),
          ]);
        })
        .then(([servicesData, staffData]) => {
          console.log('Services:', servicesData);
          console.log('Staff:', staffData);
          setServices(servicesData);
          setStaff(staffData);
        })
        .catch((err) => {
          console.error('Failed to fetch salon data:', err);
          setServices([]);
          setStaff([]);
        });
    } else {
      console.log('Skipping fetch - slug is empty:', salonSlug);
    }
  }, [salonSlug]);

  // Service allocation: once services are chosen, only professionals
  // allocated to them are offered as performers (server enforces the same).
  useEffect(()=>{
    if(step!=='staff'||!salonSlug||selectedServices.length===0)return;
    let cancelled=false;
    apiClient.getAssignableSpecialists(salonSlug,primaryLocationId||undefined,selectedServices[0].id)
      .then(rows=>{if(!cancelled&&Array.isArray(rows))setStaff(rows);})
      .catch(()=>{});
    return ()=>{cancelled=true};
  },[step,salonSlug,primaryLocationId,selectedServices]);

  const handleServiceSelect = (service: Service) => {
    // Toggle service selection (allow multiple)
    const isSelected = selectedServices.some(s => s.id === service.id);
    if (isSelected) {
      setSelectedServices(selectedServices.filter(s => s.id !== service.id));
    } else {
      setSelectedServices([...selectedServices, service]);
    }
  };

  const handleContinueToStaff = () => {
    if (selectedServices.length > 0) {
      setStep('staff');
    }
  };

  const handleStaffSelect = (staffMember: StaffMember) => {
    setSelectedStaff(staffMember);
    setStep('time');
  };

  const handleSlotSelect = (slot: TimeSlot) => {
    setSelectedSlot(slot);
    setStep('details');
  };

  const handleDetailsSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    setError('');

    if (!customerDetails.name || !customerDetails.phone) {
      setError('Please fill in all required fields');
      return;
    }

    // Fetch payment instructions to determine if payment is required
    if (!providerId || selectedServices.length === 0) return;
    setIsLoading(true);
    try {
      const instructions = await apiClient.getProviderServicePaymentInstructions(
        providerId,
        selectedServices[0].id,
        selectedServices.length > 1 ? selectedServices.map(s=>s.id) : undefined,
        selectedServices.length > 1 ? primaryLocationId || undefined : undefined
      );
      setPaymentInstruction(instructions);
      if (instructions.services) setSelectedServices(selectedServices.map((service,i)=>({
        ...service,price:instructions.services[i].price,duration:instructions.services[i].duration,
      })));
      if (instructions.customerAction === 'pay_now') {
        setStep('payment');
      } else {
        setStep('confirm');
      }
    } catch (err: unknown) {
      // Surface configuration problems instead of silently creating an
      // unpaid booking when a deposit is required.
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
  };

  const handleLookupCustomer = async () => {
    if (!customerDetails.phone) return;
    setIsLookingUp(true);
    setLookupMessage('');
    try {
      const res = await apiClient.lookupCustomer(customerDetails.phone, providerId);
      if (res.found && res.customer) {
        setCustomerDetails(prev => ({
          ...prev,
          name: res.customer.name || prev.name,
          email: res.customer.email || prev.email,
        }));
        setLookupMessage('Welcome back! We found your details.');
      } else {
        setLookupMessage('New customer? Please fill in your details.');
      }
    } catch (err) {
      // Ignore errors for lookup
    } finally {
      setIsLookingUp(false);
    }
  };

  const handleConfirmBooking = async () => {
    if (!selectedSlot || selectedServices.length === 0) {
      setError('Please select a service and time slot');
      return;
    }

    setIsLoading(true);
    setError('');

    try {
      if (createAccount) {
        if (accountDetails.password !== accountDetails.confirmPassword) {
          setError('Passwords do not match');
          setIsLoading(false);
          return;
        }
        if (accountDetails.password.length < 8) {
          setError('Password must be at least 8 characters');
          setIsLoading(false);
          return;
        }
      }

      const formattedDate = selectedDate.toISOString().split('T')[0];
      
      const result = await apiClient.createBookingWithAccount({
        provider_id: providerId,
        location_id: primaryLocationId || undefined,
        customer_name: customerDetails.name,
        customer_phone: customerDetails.phone,
        customer_email: customerDetails.email || undefined,
        service_id: selectedServices.map(s => s.id),
        specialist_id: selectedStaff?.id,
        date: formattedDate,
        time: selectedSlot.start,
        create_account: createAccount,
        account_email: createAccount ? (accountDetails.email || customerDetails.email) : undefined,
        account_password: createAccount ? accountDetails.password : undefined,
      });

      setBookingResult(result);

                      // If Flutterwave was selected, redirect to Flutterwave checkout instead of success page
                      const isFlutterwave = selectedPaymentMethod?.provider === 'flutterwave';
                      if (isFlutterwave && result.booking?.id) {
                        const callbackUrl = `${window.location.origin}/payment/flutterwave/callback?booking_id=${encodeURIComponent(result.booking.id)}`;
                        const params = new URLSearchParams({
                          booking_id: result.booking.id,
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
      setError(bookingErr.response?.data?.message || 'Failed to create booking. Please try again.');
    } finally {
      setIsLoading(false);
    }
  };

  const stepColors = {
    service: 'var(--brand)',
    staff: 'var(--brand-2)',
    time: 'var(--focus)',
    details: 'var(--ok)',
    payment: 'var(--accent-gold)',
    confirm: 'var(--ok)',
    success: 'var(--ok)',
  };

  return (
    <div className="min-h-screen bg-canvas text-ink overflow-x-hidden font-sans relative selection:bg-brand/30 selection:text-ink pb-16 transition-colors duration-300">
      {/* Dynamic Cursor Glow */}
      {mounted && <CursorGlow color={stepColors[step] || 'var(--brand)'} intensity={0.35} radius={350} />}

      {/* Floating Ambient Background Blobs */}
      <div className="absolute inset-0 overflow-hidden pointer-events-none z-0">
        <motion.div
          animate={{
            x: [0, 60, -30, 0],
            y: [0, -80, 40, 0],
            scale: [1, 1.15, 0.9, 1],
          }}
          transition={{ duration: 25, repeat: Infinity, ease: 'easeInOut' }}
          className="absolute w-[400px] h-[400px] bg-brand/10 rounded-full blur-[120px] -top-60 -left-20"
        />
        <motion.div
          animate={{
            x: [0, -80, 40, 0],
            y: [0, 60, -60, 0],
            scale: [1, 0.9, 1.1, 1],
          }}
          transition={{ duration: 28, repeat: Infinity, ease: 'easeInOut' }}
          className="absolute w-[500px] h-[500px] bg-brand-2/10 rounded-full blur-[140px] top-1/3 -right-60"
        />
      </div>

      {/* Premium Header */}
      <div className="backdrop-blur-xl bg-panel/85 border-b border-edge-soft sticky top-0 z-50">
        <div className="max-w-4xl mx-auto px-4 py-4 flex items-center justify-between">
          <div className="flex items-center cursor-pointer" onClick={() => router.push('/')}>
            <TybuelLogo size="sm" animated />
          </div>
          <div className="flex items-center gap-2.5">
            <ThemeToggleButton size="sm" />
            <button
              onClick={() => setShowNearbySalons(!showNearbySalons)}
              className="flex items-center gap-2 px-3 py-2 bg-panel-2 border border-edge rounded-xl hover:border-brand/40 transition-all text-sm cursor-pointer"
            >
              <MapPin className="w-4 h-4 text-brand-ink" />
              <span className="text-ink-soft">Nearby Destinations</span>
            </button>
          </div>
        </div>
      </div>

      {/* Nearby Salons Map Modal */}
      {showNearbySalons && (
        <motion.div
          initial={{ opacity: 0 }}
          animate={{ opacity: 1 }}
          exit={{ opacity: 0 }}
          className="fixed inset-0 z-50 bg-black/70 backdrop-blur-sm flex items-center justify-center p-4"
          onClick={() => setShowNearbySalons(false)}
        >
          <motion.div
            initial={{ scale: 0.95, y: 20 }}
            animate={{ scale: 1, y: 0 }}
            exit={{ scale: 0.95, y: 20 }}
            className="w-full max-w-6xl h-[80vh] bg-panel rounded-2xl overflow-hidden border border-edge"
            onClick={(e) => e.stopPropagation()}
          >
            <div className="flex items-center justify-between p-4 border-b border-edge-soft">
              <div>
                <h2 className="font-display text-xl font-bold text-ink">Nearby Destinations</h2>
                <p className="text-ink-soft text-sm">Discover beauty and wellness destinations in your area</p>
              </div>
              <button
                onClick={() => setShowNearbySalons(false)}
                className="w-8 h-8 rounded-lg bg-panel-2 border border-edge flex items-center justify-center hover:border-brand/40 transition-all cursor-pointer"
              >
                <span className="text-ink-soft">×</span>
              </button>
            </div>
            <div className="h-[calc(80vh-73px)]">
              <ProviderDiscoveryMap />
            </div>
          </motion.div>
        </motion.div>
      )}

      {/* Progress Steps */}
      <div className="max-w-4xl mx-auto px-4 py-8 relative z-10">
        <div className="flex items-center justify-between mb-12 bg-panel/75 border border-edge-soft rounded-2xl p-4 backdrop-blur-md">
          {['service', 'staff', 'time', 'details', 'payment'].map((s, index) => {
            const stepIndex = ['service', 'staff', 'time', 'details', 'payment'].indexOf(step);
            const isCompleted = stepIndex > index || step === 'confirm' || step === 'success';
            const isActive = step === s;
            const stepNames = {
              service: 'Treatment',
              staff: performer,
              time: 'Reserve Slot',
              details: 'Profile Details',
              payment: 'Payment',
            };
            const stepSummaries = {
              service: selectedServices.length > 0 ? selectedServices.map(s => s.name).join(', ') : 'Select Treatment',
              staff: selectedStaff ? selectedStaff.name : 'Preferred ' + performer,
              time: selectedSlot ? `${selectedDate.toLocaleDateString()} @ ${selectedSlot.start}` : 'Choose Time',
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
                      index + 1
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
                {index < 4 && (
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

        {/* Dynamic content rendering with step transitions */}
        <AnimatePresence mode="wait">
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

              {services.length === 0 ? (
                <div className="flex flex-col items-center justify-center p-12 bg-panel/70 border border-edge-soft rounded-2xl">
                  <Loader2 className="w-8 h-8 text-brand-ink animate-spin mb-4" />
                  <p className="text-ink-soft text-sm">Loading service menu...</p>
                </div>
              ) : (
                <>
                  <div className="flex overflow-x-auto pb-4 snap-x snap-mandatory hide-scrollbar -mx-4 px-4 md:mx-0 md:px-0 md:grid md:grid-cols-2 md:overflow-visible flex-nowrap space-x-4 md:space-x-0 gap-0 md:gap-4">
                    {services.map((service) => {
                      const isSelected = selectedServices.some(s => s.id === service.id);
                      return (
                        <motion.button
                          key={service.id}
                          whileHover={{ scale: 1.01 }}
                          whileTap={{ scale: 0.99 }}
                          onClick={() => handleServiceSelect(service)}
                          className={`min-w-[85vw] snap-center md:min-w-0 p-6 rounded-2xl border text-left transition-all duration-300 backdrop-blur-md cursor-pointer relative overflow-hidden flex flex-col justify-between h-36 shrink-0 md:shrink ${
                            isSelected
                              ? 'border-brand bg-brand/12 shadow-lg shadow-brand/10'
                              : 'border-edge-soft bg-panel/80 hover:bg-panel-2 hover:border-brand/45'
                          }`}
                        >
                          <div className="absolute top-3 right-3">
                            <div className={`w-5 h-5 rounded-full border-2 flex items-center justify-center ${
                              isSelected ? 'border-brand bg-brand' : 'border-edge-strong'
                            }`}>
                              {isSelected && (
                                <div className="w-2.5 h-2.5 rounded-full bg-on-brand" />
                              )}
                            </div>
                          </div>
                          <div>
                            <div className="flex justify-between items-start gap-4 mb-2 pr-6">
                              <h3 className="text-ink font-display font-semibold text-base tracking-tight leading-snug">{service.name}</h3>
                              <span className="text-brand-ink font-display font-bold text-sm tracking-wide whitespace-nowrap bg-brand/10 px-2.5 py-0.5 rounded-lg border border-brand/20">
                                {service.price.toLocaleString('en-UG', { minimumFractionDigits: 0, maximumFractionDigits: 0 })} UGX
                              </span>
                            </div>
                            <span className="text-[10px] uppercase font-bold tracking-widest font-mono text-ink-mute">
                              {service.category}
                            </span>
                          </div>
                          
                          <div className="flex items-center gap-1.5 text-ink-soft text-xs mt-4">
                            <Clock className="w-3.5 h-3.5 text-brand-ink" />
                            <span>{service.duration} min duration</span>
                          </div>
                        </motion.button>
                      );
                    })}
                  </div>

                  {selectedServices.length > 0 && (
                    <div className="flex justify-between items-center pt-4">
                      <div className="text-ink-soft text-sm">
                        {selectedServices.length} service{selectedServices.length > 1 ? 's' : ''} selected
                      </div>
                      <button
                        onClick={handleContinueToStaff}
                        className="px-8 py-3 bg-gradient-to-r from-brand to-brand-2 hover:brightness-110 active:scale-98 transition-all text-on-brand font-semibold rounded-xl text-sm shadow-lg shadow-brand/20 flex items-center justify-center gap-2 cursor-pointer"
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
                <h2 className="font-display text-2xl md:text-3xl font-extrabold tracking-tight text-ink mb-2">Choose {performer}</h2>
                <p className="text-ink-soft text-sm">Select your preferred {performer.toLowerCase()} or skip to assign automatically</p>
              </div>

              {staff.length === 0 ? (
                <div className="flex flex-col items-center justify-center p-12 bg-panel/70 border border-edge-soft rounded-2xl">
                  <Loader2 className="w-8 h-8 text-brand-ink animate-spin mb-4" />
                  <p className="text-ink-soft text-sm">Loading team...</p>
                </div>
              ) : (
                <div className="flex overflow-x-auto pb-4 snap-x snap-mandatory hide-scrollbar -mx-4 px-4 md:mx-0 md:px-0 sm:grid sm:grid-cols-2 md:grid-cols-3 sm:overflow-visible flex-nowrap space-x-4 sm:space-x-0 mb-8 gap-0 sm:gap-4">
                  {staff.map((staffMember) => {
                    const stylistThemes: Record<string, { gradient: string, border: string, text: string }> = {
                      julian: { gradient: 'from-blue-500/20 to-cyan-500/10', border: 'border-blue-500/20', text: 'text-blue-400' },
                      sophia: { gradient: 'from-purple-500/20 to-pink-500/10', border: 'border-purple-500/20', text: 'text-purple-400' },
                      emma: { gradient: 'from-emerald-500/20 to-teal-500/10', border: 'border-emerald-500/20', text: 'text-emerald-400' }
                    };
                    const nameKey = staffMember.name.toLowerCase();
                    const stylistTheme = stylistThemes[nameKey] || { gradient: 'from-brand/20 to-brand-2/10', border: 'border-brand/25', text: 'text-brand-ink' };
                    const initial = staffMember.name.split(' ').map(n => n[0]).join('');

                    return (
                      <motion.button
                        key={staffMember.id}
                        whileHover={{ scale: 1.01 }}
                        whileTap={{ scale: 0.99 }}
                        onClick={() => handleStaffSelect(staffMember)}
                        className={`min-w-[70vw] snap-center sm:min-w-0 shrink-0 sm:shrink p-6 rounded-2xl border text-center transition-all duration-300 backdrop-blur-md cursor-pointer flex flex-col items-center justify-between h-48 ${
                          selectedStaff?.id === staffMember.id
                            ? 'border-brand bg-brand/12 shadow-lg shadow-brand/10'
                            : 'border-edge-soft bg-panel/80 hover:bg-panel-2 hover:border-brand/45'
                        }`}
                      >
                        <div className="flex flex-col items-center">
                          <div className={`w-14 h-14 rounded-full bg-gradient-to-tr ${stylistTheme.gradient} ${stylistTheme.border} ${stylistTheme.text} border flex items-center justify-center text-sm font-display font-bold shadow-inner mb-4`}>
                            {initial}
                          </div>
                          <h3 className="text-ink font-display font-semibold text-base mb-1">{staffMember.name}</h3>
                          <span className="text-ink-mute text-xs font-mono uppercase tracking-wider">{staffMember.role}</span>
                        </div>
                        
                        <div className="flex items-center gap-1 mt-3">
                          <Star className="w-3.5 h-3.5 text-accent-gold fill-accent-gold" />
                          <span className="text-[10px] text-accent-gold font-semibold">Featured {performer}</span>
                        </div>
                      </motion.button>
                    );
                  })}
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
                  onClick={() => {
                    setSelectedStaff(null);
                    setStep('time');
                  }}
                  className="px-5 py-2.5 bg-panel-2 hover:bg-panel border border-edge rounded-xl text-ink text-xs font-mono font-semibold transition-all cursor-pointer"
                >
                  Skip {performer.toLowerCase()} selection →
                </button>
              </div>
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

              <AvailabilityCalendar
                providerId={providerId}
                serviceId={selectedServices[0]?.id}
                serviceIds={selectedServices.length > 1 ? selectedServices.map(s=>s.id) : undefined}
                locationId={primaryLocationId || undefined}
                specialistId={selectedStaff?.id}
                onSlotSelect={handleSlotSelect}
                selectedSlot={selectedSlot}
              />

              <div className="flex justify-between items-center mt-6">
                <button
                  onClick={() => setStep('staff')}
                  className="text-ink-soft hover:text-ink text-xs font-mono font-medium transition-colors cursor-pointer"
                >
                  ← Back to specialists
                </button>
              </div>
            </motion.div>
          )}

          {step === 'details' && (
            <motion.div
              key="details-step"
              initial={{ opacity: 0, y: "100%" }}
              animate={{ opacity: 1, y: 0 }}
              exit={{ opacity: 0, y: "100%" }}
              transition={{ type: 'spring', stiffness: 300, damping: 30 }}
            >
              <div className="fixed inset-x-0 bottom-0 z-50 bg-panel border-t border-edge rounded-t-3xl p-6 pt-8 h-[90vh] overflow-y-auto custom-scrollbar md:static md:bg-transparent md:border-none md:p-0 md:h-auto md:overflow-visible md:rounded-none">
                <div className="w-12 h-1.5 bg-edge-strong rounded-full mx-auto mb-6 md:hidden" />
                <div className="text-left mb-8">
                  <h2 className="font-display text-2xl md:text-3xl font-extrabold tracking-tight text-ink mb-2">Your Details</h2>
                  <p className="text-ink-soft text-sm">Please input your contact information to finalize the booking</p>
                </div>

              <form onSubmit={handleDetailsSubmit} className="space-y-6 text-left max-w-2xl mx-auto">
                <div className="bg-panel/80 border border-edge-soft rounded-2xl p-6 space-y-4 backdrop-blur-md">
                  <div>
                    <label className="block text-[10px] font-bold font-mono tracking-wider text-ink-mute uppercase mb-2">PHONE NUMBER *</label>
                    <div className="flex gap-2">
                      <input
                        type="tel"
                        value={customerDetails.phone}
                        onChange={(e) => setCustomerDetails(prev => ({ ...prev, phone: e.target.value }))}
                        className="flex-1 px-4 py-3 bg-field border border-field-border hover:border-field-border-hover rounded-xl text-ink placeholder:text-ink-mute focus:outline-none focus:border-brand focus:ring-2 focus:ring-brand/20 transition-colors text-sm shadow-sm"
                        placeholder="Enter phone number"
                        required
                      />
                      <button
                        type="button"
                        onClick={handleLookupCustomer}
                        disabled={!customerDetails.phone || isLookingUp}
                        className="px-4 py-3 bg-panel-2 hover:bg-panel disabled:opacity-50 border border-edge rounded-xl text-ink text-xs font-semibold transition-colors flex items-center justify-center min-w-[80px] cursor-pointer"
                      >
                        {isLookingUp ? <Loader2 className="w-4 h-4 animate-spin" /> : 'Lookup'}
                      </button>
                    </div>
                    {lookupMessage && <p className="text-brand-ink text-xs mt-2">{lookupMessage}</p>}
                  </div>

                  <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div>
                      <label className="block text-[10px] font-bold font-mono tracking-wider text-ink-mute uppercase mb-2">FULL NAME *</label>
                      <input
                        type="text"
                        value={customerDetails.name}
                        onChange={(e) => setCustomerDetails(prev => ({ ...prev, name: e.target.value }))}
                        className="w-full px-4 py-3 bg-field border border-field-border hover:border-field-border-hover rounded-xl text-ink placeholder:text-ink-mute focus:outline-none focus:border-brand focus:ring-2 focus:ring-brand/20 transition-colors text-sm shadow-sm"
                        placeholder="Enter your name"
                        required
                      />
                    </div>

                    <div>
                      <label className="block text-[10px] font-bold font-mono tracking-wider text-ink-mute uppercase mb-2">EMAIL ADDRESS</label>
                      <input
                        type="email"
                        value={customerDetails.email}
                        onChange={(e) => setCustomerDetails(prev => ({ ...prev, email: e.target.value }))}
                        className="w-full px-4 py-3 bg-field border border-field-border hover:border-field-border-hover rounded-xl text-ink placeholder:text-ink-mute focus:outline-none focus:border-brand focus:ring-2 focus:ring-brand/20 transition-colors text-sm shadow-sm"
                        placeholder="Enter your email"
                      />
                    </div>
                  </div>
                </div>

                {/* Create Account Option glass container */}
                <div className="bg-panel/80 border border-edge-soft rounded-2xl p-5 backdrop-blur-md">
                  <label className="flex items-start gap-4 cursor-pointer select-none">
                    <input
                      type="checkbox"
                      checked={createAccount}
                      onChange={(e) => setCreateAccount(e.target.checked)}
                      className="w-5 h-5 rounded border-field-border text-brand-ink focus:ring-brand bg-field mt-1 cursor-pointer accent-brand"
                    />
                    <div className="flex flex-col gap-0.5">
                      <span className="text-ink font-semibold text-sm font-display">Create a Client Portal Account</span>
                      <p className="text-ink-mute text-xs leading-normal">Create a client account to manage your appointments, track payment wallets, and view history.</p>
                    </div>
                  </label>

                  {createAccount && (
                    <motion.div 
                      initial={{ height: 0, opacity: 0 }}
                      animate={{ height: 'auto', opacity: 1 }}
                      transition={{ type: 'spring', stiffness: 200, damping: 20 }}
                      className="space-y-4 pt-5 mt-5 border-t border-edge-soft"
                    >
                      <div>
                        <label className="block text-[9px] font-bold font-mono tracking-wider text-ink-mute uppercase mb-2">ACCOUNT EMAIL *</label>
                        <input
                          type="email"
                          value={accountDetails.email}
                          onChange={(e) => setAccountDetails(prev => ({ ...prev, email: e.target.value }))}
                          className="w-full px-4 py-3 bg-field border border-field-border hover:border-field-border-hover rounded-xl text-ink placeholder:text-ink-mute focus:outline-none focus:border-brand focus:ring-2 focus:ring-brand/20 transition-colors text-sm shadow-sm"
                          placeholder="Enter your account email"
                          required={createAccount}
                        />
                      </div>
                      <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <div>
                          <label className="block text-[9px] font-bold font-mono tracking-wider text-ink-mute uppercase mb-2">PASSWORD *</label>
                          <input
                            type="password"
                            value={accountDetails.password}
                            onChange={(e) => setAccountDetails(prev => ({ ...prev, password: e.target.value }))}
                            className="w-full px-4 py-3 bg-field border border-field-border hover:border-field-border-hover rounded-xl text-ink placeholder:text-ink-mute focus:outline-none focus:border-brand focus:ring-2 focus:ring-brand/20 transition-colors text-sm shadow-sm"
                            placeholder="Min 8 characters"
                            required={createAccount}
                          />
                        </div>
                        <div>
                          <label className="block text-[9px] font-bold font-mono tracking-wider text-ink-mute uppercase mb-2">CONFIRM PASSWORD *</label>
                          <input
                            type="password"
                            value={accountDetails.confirmPassword}
                            onChange={(e) => setAccountDetails(prev => ({ ...prev, confirmPassword: e.target.value }))}
                            className="w-full px-4 py-3 bg-field border border-field-border hover:border-field-border-hover rounded-xl text-ink placeholder:text-ink-mute focus:outline-none focus:border-brand focus:ring-2 focus:ring-brand/20 transition-colors text-sm shadow-sm"
                            placeholder="Confirm your password"
                            required={createAccount}
                          />
                        </div>
                      </div>
                    </motion.div>
                  )}
                </div>

                {error && (
                  <div className="p-4 bg-bad/10 border border-bad/30 rounded-2xl text-bad text-xs font-mono">
                    {error}
                  </div>
                )}

                <div className="flex justify-between items-center pt-4">
                  <button
                    type="button"
                    onClick={() => setStep('time')}
                    className="text-ink-soft hover:text-ink text-xs font-mono font-medium transition-colors cursor-pointer"
                  >
                    ← Back to scheduling
                  </button>
                  <button
                    type="submit"
                    className="w-full md:w-auto px-8 py-3.5 bg-gradient-to-r from-brand to-brand-2 hover:brightness-110 active:scale-98 transition-all text-on-brand font-semibold rounded-xl text-sm shadow-lg shadow-brand/20 flex items-center justify-center gap-2 cursor-pointer"
                  >
                    Continue
                    <ArrowRight className="w-4 h-4" />
                  </button>
                </div>
              </form>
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
              <div className="fixed inset-x-0 bottom-0 z-50 bg-panel border-t border-edge rounded-t-3xl p-6 pt-8 h-[90vh] overflow-y-auto custom-scrollbar md:static md:bg-transparent md:border-none md:p-0 md:h-auto md:overflow-visible md:rounded-none">
                <div className="w-12 h-1.5 bg-edge-strong rounded-full mx-auto mb-6 md:hidden" />
                <div className="text-left mb-8">
                  <h2 className="font-display text-2xl md:text-3xl font-extrabold tracking-tight text-ink mb-2">Payment</h2>
                  <p className="text-ink-soft text-sm">Complete payment to secure your booking</p>
                </div>

                {paymentInstruction && (
                  <div className="bg-panel/80 border border-edge-soft rounded-2xl p-6 mb-8">
                    <div className="flex justify-between items-center mb-4">
                      <span className="text-ink-soft font-medium">Amount Due Now</span>
                      <span className="text-brand-ink font-display font-bold text-xl">
                        {paymentInstruction.amountDueNow?.toLocaleString('en-UG', { minimumFractionDigits: 0, maximumFractionDigits: 0 })} {paymentInstruction.currency || 'UGX'}
                      </span>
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
                    type="button"
                    onClick={() => setStep('details')}
                    className="text-ink-soft hover:text-ink text-xs font-mono font-medium transition-colors cursor-pointer"
                  >
                    ← Back to details
                  </button>
                  <button
                    onClick={() => setStep('confirm')}
                    disabled={!selectedPaymentMethod}
                    className="px-8 py-3 bg-gradient-to-r from-brand to-brand-2 hover:brightness-110 transition-all text-on-brand font-semibold rounded-xl text-sm shadow-lg shadow-brand/20 flex items-center justify-center gap-2 disabled:opacity-50 disabled:cursor-not-allowed cursor-pointer"
                  >
                    Continue to Confirm
                    <ArrowRight className="w-4 h-4" />
                  </button>
                </div>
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
              <div className="fixed inset-x-0 bottom-0 z-50 bg-panel border-t border-edge rounded-t-3xl p-6 pt-8 h-[90vh] overflow-y-auto custom-scrollbar md:static md:bg-transparent md:border-none md:p-0 md:h-auto md:overflow-visible md:rounded-none flex flex-col justify-between">
                <div>
                  <div className="w-12 h-1.5 bg-edge-strong rounded-full mx-auto mb-6 md:hidden" />
                  <div className="text-left mb-8">
                    <h2 className="font-display text-2xl md:text-3xl font-extrabold tracking-tight text-ink mb-2">Confirm Booking</h2>
                    <p className="text-ink-soft text-sm">Please review your appointment summary and payment details</p>
                  </div>

              <div className="max-w-2xl mx-auto flex flex-col gap-6">
                <div className="bg-panel/80 border border-edge-soft rounded-3xl p-6 backdrop-blur-md text-left shadow-xl">
                  <span className="text-[9px] font-bold font-mono tracking-widest text-ink-mute uppercase border-b border-edge-soft pb-3 block">APPOINTMENT SUMMARY RECEIPT</span>
                  
                  <div className="space-y-4 mt-4 text-sm">
                    {selectedServices.map((service, index) => (
                      <div key={service.id} className="flex justify-between items-center py-2.5 border-b border-edge-soft">
                        <span className="text-ink-soft">{index + 1}. {service.name}</span>
                        <span className="text-ink font-semibold font-display">{service.price.toLocaleString('en-UG', { minimumFractionDigits: 0, maximumFractionDigits: 0 })} UGX</span>
                      </div>
                    ))}
                    {selectedStaff && (
                      <div className="flex justify-between items-center py-2.5 border-b border-edge-soft">
                        <span className="text-ink-soft">{performer} assigned</span>
                        <span className="text-ink font-semibold font-display">{selectedStaff.name}</span>
                      </div>
                    )}
                    <div className="flex justify-between items-center py-2.5 border-b border-edge-soft">
                      <span className="text-ink-soft">Scheduled Date</span>
                      <span className="text-ink font-mono font-medium">{selectedDate.toLocaleDateString()}</span>
                    </div>
                    <div className="flex justify-between items-center py-2.5 border-b border-edge-soft">
                      <span className="text-ink-soft">Reservation Time</span>
                      <span className="text-ink font-mono font-medium">{selectedSlot?.start || 'Not selected'}</span>
                    </div>
                    <div className="flex justify-between items-center py-2.5 border-b border-edge-soft">
                      <span className="text-ink-soft">Total Duration</span>
                      <span className="text-ink font-mono font-medium">{paymentInstruction?.services?.reduce((sum,s,i,rows)=>sum+s.duration+(i?s.before:0)+(i<rows.length-1?s.after:0),0) ?? selectedServices.reduce((sum, s) => sum + Number(s.duration), 0)} minutes</span>
                    </div>
                    
                    {/* Invoice Split total */}
                    <div className="flex justify-between items-center pt-4">
                      <span className="text-ink-soft font-medium">Grand Total</span>
                      <span className="text-brand-ink font-display font-extrabold text-2xl bg-brand/10 px-3 py-1 rounded-xl border border-brand/25 shadow-md">
                        {selectedServices.reduce((sum, s) => sum + Number(s.price), 0).toLocaleString('en-UG', { minimumFractionDigits: 0, maximumFractionDigits: 0 })} UGX
                      </span>
                    </div>
                  </div>
                </div>

                {error && (
                  <div className="p-4 bg-bad/10 border border-bad/30 rounded-2xl text-bad text-xs font-mono text-left">
                    {error}
                  </div>
                )}

                <div className="flex justify-between items-center pt-2 sticky bottom-0 bg-panel pb-4 pt-4 border-t border-edge-soft md:border-none md:bg-transparent md:pb-0 md:pt-2">
                  <button
                    onClick={() => setStep('details')}
                    disabled={isLoading}
                    className="text-ink-soft hover:text-ink text-xs font-mono font-medium transition-colors cursor-pointer hidden md:block"
                  >
                    ← Back to details
                  </button>
                  
                  <button
                    onClick={handleConfirmBooking}
                    disabled={isLoading}
                    className="w-full md:w-auto px-8 py-3.5 bg-gradient-to-r from-brand to-brand-2 hover:brightness-110 disabled:opacity-50 disabled:cursor-not-allowed transition-all text-on-brand font-semibold rounded-xl text-sm shadow-lg shadow-brand/25 flex items-center justify-center gap-2 cursor-pointer"
                  >
                    {isLoading ? (
                      <>
                        <Loader2 className="w-4 h-4 animate-spin" />
                        Processing...
                      </>
                    ) : (
                      <>
                        Confirm & Reserve Spot
                        <ArrowRight className="w-4 h-4" />
                      </>
                    )}
                  </button>
                </div>
              </div>
              </div>
              </div>
            </motion.div>
          )}

          {step === 'success' && (
            <motion.div
              key="success-step"
              initial={{ opacity: 0, scale: 0.95 }}
              animate={{ opacity: 1, scale: 1 }}
              transition={{ type: 'spring', stiffness: 200, damping: 20 }}
              className="text-center py-16 max-w-md mx-auto"
            >
              <div className="w-20 h-20 rounded-full bg-gradient-to-br from-brand to-brand-2 flex items-center justify-center mx-auto mb-6 shadow-xl shadow-brand/25 border border-brand/30">
                <CheckCircle2 className="w-10 h-10 text-on-brand" />
              </div>
              <h2 className="font-display text-3xl font-extrabold text-ink mb-2 tracking-tight">Booking Confirmed!</h2>
              <p className="text-ink-soft text-sm leading-relaxed mb-8">
                Your appointment slot is reserved. A confirmation has been dispatched.
              </p>

              <div className="bg-panel/80 border border-edge-soft rounded-2xl p-6 mb-8 text-left shadow-lg backdrop-blur-md text-sm space-y-3.5">
                <div className="flex justify-between items-center py-2 border-b border-edge-soft">
                  <span className="text-ink-soft">Treatment</span>
                  <span className="text-ink font-semibold font-display text-right">{selectedServices.length > 0 ? selectedServices.map(s => s.name).join(', ') : 'Not selected'}</span>
                </div>
                <div className="flex justify-between items-center py-2 border-b border-edge-soft">
                  <span className="text-ink-soft">Date</span>
                  <span className="text-ink font-mono">{selectedDate.toLocaleDateString()}</span>
                </div>
                <div className="flex justify-between items-center py-2">
                  <span className="text-ink-soft">Time</span>
                  <span className="text-ink font-mono">{selectedSlot?.start || 'Not selected'}</span>
                </div>
              </div>
              
              {bookingResult?.portal_account ? (
                <div className="space-y-4">
                  <p className="text-ink-soft text-xs leading-normal">
                    Your Client Portal workspace is ready! Signing you in...
                  </p>
                  <button
                    onClick={async () => {
                      try {
                        await login(accountDetails.email || customerDetails.email, accountDetails.password);
                        router.push('/portal/home');
                      } catch (err) {
                        setError('Failed to auto-login. Please login manually.');
                      }
                    }}
                    className="w-full py-3 bg-gradient-to-r from-brand to-brand-2 hover:brightness-110 active:scale-98 transition-all text-on-brand rounded-xl font-semibold shadow-lg shadow-brand/20 flex items-center justify-center gap-2 cursor-pointer"
                  >
                    Go to Portal Dashboard
                    <ArrowRight className="w-5 h-5" />
                  </button>
                </div>
              ) : (
                <div className="bg-gradient-to-br from-brand/15 to-brand-2/5 border border-brand/25 rounded-2xl p-6 text-left shadow-lg mb-8">
                  <div className="flex gap-4 items-start mb-4">
                    <TybuelMark size={32} className="shrink-0" />
                    <div>
                      <h3 className="text-ink font-display font-bold text-lg mb-1">Join TYBUEL Client Portal</h3>
                      <p className="text-ink-soft text-xs leading-relaxed">
                        Create a Client Portal account to manage bookings, view your timeline, and stay connected with your favorite wellness destinations.
                      </p>
                    </div>
                  </div>
                  <button 
                    onClick={() => router.push('/portal/create-account')}
                    className="w-full py-3 bg-panel-2 hover:bg-panel border border-brand/30 hover:border-brand/50 transition-all text-brand-ink rounded-xl font-semibold shadow-inner flex items-center justify-center gap-2 cursor-pointer"
                  >
                    Create Account Now <ArrowRight className="w-4 h-4" />
                  </button>
                  <button
                    onClick={() => router.push('/')}
                    className="w-full py-2 text-ink-mute hover:text-ink transition-colors text-xs font-mono mt-2 cursor-pointer"
                  >
                    Return to home
                  </button>
                </div>
              )}
            </motion.div>
          )}
        </AnimatePresence>
      </div>
    </div>
  );
}

export default function BookPage({ params }: { params: Promise<{ slug: string }> }) {
  const [slug, setSlug] = useState<string>('');

  useEffect(() => {
    params.then(resolved => setSlug(resolved.slug));
  }, [params]);

  if (!slug || slug.length === 0) {
    return <div className="min-h-screen flex items-center justify-center bg-canvas"><Loader2 className="w-8 h-8 text-brand-ink animate-spin" /></div>;
  }

  return (
    <Suspense fallback={<div className="min-h-screen flex items-center justify-center bg-canvas"><Loader2 className="w-8 h-8 text-brand-ink animate-spin" /></div>}>
      <BookPageContent slug={slug} />
    </Suspense>
  );
}
