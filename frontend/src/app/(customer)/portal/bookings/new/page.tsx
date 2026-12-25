'use client';

import { MediaImage } from '@/components/ui/MediaImage';
import { motion, AnimatePresence } from 'framer-motion';
import { Calendar, Clock, User, ArrowRight, ChevronLeft, Sparkles, MessageCircle, CheckCircle, Lock, LockOpen } from 'lucide-react';
import { usePortalAuth } from '@/contexts/PortalAuthContext';
import { usePortalBrand } from '@/contexts/PortalBrandContext';
import { portalApiClient } from '@/lib/portal-api-client';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import Link from 'next/link';
import { useState, useEffect, Suspense } from 'react';
import { useRouter, useSearchParams } from 'next/navigation';

type ProviderOption = {
  id: string;
  name: string;
  display_name?: string | null;
  visits?: number | null;
  business_category?: { name: string } | null;
};

type SpecialistOption = { photo_url?: string | null; id: string; name: string; role?: string | null };

function NewBookingPageInner() {
  // We only need `customer` and `salons` (for the multi-salon picker).
  // `salon` (auth active salon) is intentionally NOT used — the booking context
  // is always derived from the explicit URL param or the user's in-flow selection.
  const { customer, salons } = usePortalAuth();
  const { brand } = usePortalBrand();
  const searchParams = useSearchParams();
  const router = useRouter();
  const queryClient = useQueryClient();

  // ── Booking context: URL is the single source of truth ──────────────────────
  // When the customer arrives from Discover:  ?service_id=Y&provider_id=X
  // When the customer books directly:         no provider_id  (they pick below)
  // The auth-context salon is NEVER used here — customers are platform-global.
  const urlProviderId   = searchParams.get('provider_id');
  const urlServiceId = searchParams.get('service_id');

  // bookingProviderId: explicit URL param ONLY. No auth-context fallback.
  const bookingProviderId = urlProviderId ?? null;

  const [selectedService, setSelectedService] = useState<any>(null);
  const [selectedDate, setSelectedDate] = useState<string>('');
  const [selectedTime, setSelectedTime] = useState<string>('');
  const [selectedSpecialist, setSelectedSpecialist] = useState<any>(null);
  const [selectedProvider, setSelectedProvider] = useState<any>(null);   // only set by multi-provider picker
  const [currentStepIndex, setCurrentStepIndex] = useState(0);
  const [bookingSuccess, setBookingSuccess] = useState<any>(null);
  const [bookingError, setBookingError] = useState<string>('');
  const [providerContextError, setProviderContextError] = useState<string>('');

  // ── Provider options for the "pick a salon" screen ──────────────────────────
  // The customer's linked salons when they have any; otherwise every bookable
  // provider. Customers are platform-global, so the flow must work with zero
  // linked salons — previously a customer with no auth-context salons got the
  // service screen with no provider context, and every subordinate query
  // (services, availability, staff) stayed disabled: an empty dead end.
  const { data: allSalonsData, isLoading: allSalonsLoading, isError: providersFailed, refetch: retryProviders } = useQuery({
    queryKey: ['portal-booking-providers'],
    queryFn: () => portalApiClient.get('/salons'),
    enabled: !bookingProviderId && !selectedProvider && salons.length === 0,
    staleTime: 5 * 60 * 1000,
  });

  const providerOptions = salons.length > 0 ? salons : (allSalonsData?.data || []);
  const providerOptionsLoading = salons.length === 0 && allSalonsLoading;

  // Exactly one option: use it implicitly instead of dead-ending on the picker.
  const autoSelectedProvider =
    !bookingProviderId && !selectedProvider && providerOptions.length === 1
      ? providerOptions[0]
      : null;
  const providerSelection = selectedProvider ?? autoSelectedProvider;

  // ── Load the real salon object for the active booking context ───────────────
  // Keyed by whichever provider id is in play (URL param or picker selection)
  // so a picker-chosen salon also gets its full object — ConfirmationStep and
  // the payment instructions call need operating hours and specialists, and
  // the specialist_id deep link resolves against fetchedSalon.specialists.
  const pickedProviderId = bookingProviderId ?? providerSelection?.id ?? null;
  const { data: fetchedSalon, isLoading: salonLoading } = useQuery({
    queryKey: ['booking-salon', pickedProviderId],
    queryFn: () => portalApiClient.get(`/providers/${pickedProviderId}`),
    enabled: !!pickedProviderId,
    staleTime: 5 * 60 * 1000,
  });

  // resolvedProvider: the authoritative provider for this booking context.
  // Priority: URL-driven fetched provider > multi-provider picker selection > null.
  // Auth-context provider is intentionally excluded.
  const resolvedProvider = fetchedSalon ?? providerSelection ?? null;

  // Active provider ID for all subordinate queries (services, availability, staff)
  const activeProviderId = resolvedProvider?.id ?? bookingProviderId ?? providerSelection?.id ?? null;

  // ── Services for the active provider ───────────────────────────────────────────
  const { data: services, isLoading: servicesLoading } = useQuery({
    queryKey: ['portal-services', activeProviderId],
    queryFn: () => portalApiClient.get('/portal/services', { provider_id: activeProviderId }),
    enabled: !!customer && !!activeProviderId,
  });

  // Auto-select service when arriving from Discover via URL param.
  // Also validate that the service's embedded provider matches the URL provider_id —
  // a mismatch means the Discover data or URL is stale/wrong.
  useEffect(() => {
    if (!urlServiceId || !services) return;
    const servicesArr = Array.isArray(services) ? services : (services as any)?.data || [];
    const match = servicesArr.find((s: any) => s.id === urlServiceId);

    if (!match) return;

    // Integrity check: if the service carries a provider_id, it must match the URL.
    const serviceProviderId = match.provider_id ?? match.salon?.id;
    if (serviceProviderId && bookingProviderId && serviceProviderId !== bookingProviderId) {
      setProviderContextError(
        `Booking context mismatch: the requested service belongs to a different salon. ` +
        `Please go back to Discover and select the service again.`
      );
      return;
    }

    if (!selectedService) {
      setSelectedService(match);
      setCurrentStepIndex(1);
    }
  }, [urlServiceId, services, bookingProviderId]);

  // ── Specialist deep link (Discover → "Book with {name}") ────────────────────
  // Resolved during render against the provider payload (no effect needed);
  // the SpecialistStep renders it as a chosen card even though the availability
  // staff list (RLS-scoped) may not include it.
  const urlSpecialistId = searchParams.get('specialist_id');
  const urlSpecialist =
    urlSpecialistId && fetchedSalon
      ? (fetchedSalon.specialists || []).find(
          (s: { id: string }) => s.id === urlSpecialistId
        ) ?? null
      : null;
  const effectiveSpecialist = selectedSpecialist ?? urlSpecialist;

  const steps = ['specialist', 'datetime', 'confirm'];

  const createBooking = useMutation({
    mutationFn: (data: any) => portalApiClient.createPortalBooking(data),
    onSuccess: (response) => {
      queryClient.invalidateQueries({ queryKey: ['portal-home'] });
      queryClient.invalidateQueries({ queryKey: ['upcoming-bookings'] });
      setBookingSuccess(response.booking);
      setBookingError('');
    },
    onError: (err: any) => {
      setBookingError(err.response?.data?.message || 'Booking failed. Please try again.');
    },
  });


  const { data: availability, isLoading: availabilityLoading } = useQuery({
    queryKey: ['availability', selectedDate, selectedService?.id, activeProviderId],
    queryFn: async () => {
      const result = await portalApiClient.get('/portal/availability', {
        service_id: selectedService?.id,
        date: selectedDate,
        provider_id: activeProviderId,
        location_id: selectedService?.location_id ?? selectedService?.location?.id,
      });
      return result;
    },
    enabled: !!selectedDate && !!selectedService && !!activeProviderId,
  });

  const { data: availableSpecialists, isLoading: specialistLoading } = useQuery({
    queryKey: ['available-specialists', selectedService?.id, selectedDate, selectedTime, activeProviderId],
    queryFn: () => portalApiClient.get('/portal/availability/staff', {
      service_id: selectedService?.id,
      date: selectedDate,
      time: selectedTime,
      provider_id: activeProviderId,
      location_id: selectedService?.location_id ?? selectedService?.location?.id,
    }),
    enabled: !!selectedService && !!activeProviderId,
  });

  const currentStepId = steps[currentStepIndex];
  const isLastStep = currentStepIndex === steps.length - 1;

  const handleNext = () => {
    if (!isLastStep) {
      setCurrentStepIndex(prev => prev + 1);
    }
  };

  const handleBack = () => {
    if (currentStepIndex > 0) {
      setCurrentStepIndex(prev => prev - 1);
    } else {
      // Go back to service selection if at first step
      setSelectedService(null);
      setCurrentStepIndex(0);
    }
  };

  const handleConfirm = (methodId?: string | null) => {
    if (!selectedTime) {
      alert('Please select a time for your appointment');
      return;
    }

    setBookingError('');
    createBooking.mutate({
      service_id:        selectedService.id,
      provider_id:       activeProviderId,
      location_id:       selectedService.location_id ?? selectedService.location?.id,
      specialist_id:     effectiveSpecialist?.id,
      date:              selectedDate,
      time:              selectedTime,
      notes:             '',
      payment_method_id: methodId || null,
    });
  };

  if (salonLoading || servicesLoading || providerOptionsLoading) {
    return (
      <div className="min-h-screen flex items-center justify-center bg-background">
        <div className="text-text-primary">Loading...</div>
      </div>
    );
  }

  if (!bookingProviderId && !selectedProvider && providerOptions.length === 0) {
    return (
      <div className="py-12 text-center space-y-4 text-text-primary">
        <p role="status">{providersFailed ? 'Could not load businesses.' : 'No businesses are available for booking right now.'}</p>
        <button className="underline" onClick={() => void retryProviders()}>Try again</button>
        <Link className="block underline" href="/portal/discover">Back to Discover</Link>
      </div>
    );
  }

  // Surface booking context mismatch (service belongs to a different salon than URL)
  if (providerContextError) {
    return (
      <div className="max-w-2xl mx-auto space-y-6 py-12 text-center">
        <div className="bg-surface border border-red-500/30 rounded-2xl p-8" style={{ borderRadius: 'var(--brand-border-radius, 16px)' }}>
          <h2 className="text-xl font-bold text-text-primary mb-2">Booking Context Error</h2>
          <p className="text-text-secondary mb-6">{providerContextError}</p>
          <button
            onClick={() => router.push('/portal/discover')}
            className="px-6 py-3 text-white font-semibold rounded-full"
            style={{ backgroundColor: 'var(--brand-primary, var(--brand))', borderRadius: 'var(--brand-border-radius, 16px)' }}
          >
            Back to Discover
          </button>
        </div>
      </div>
    );
  }

  // Show booking success confirmation
  if (bookingSuccess) {
    return (
      <div className="max-w-2xl mx-auto space-y-6">
        <motion.div
          initial={{ opacity: 0, y: 20 }}
          animate={{ opacity: 1, y: 0 }}
          className="text-center py-12"
        >
          <div className="w-20 h-20 rounded-full mx-auto mb-6 flex items-center justify-center"
            style={{ backgroundColor: 'var(--brand-primary, var(--brand))20' }}
          >
            <CheckCircle className="w-10 h-10" style={{ color: 'var(--brand-primary, var(--brand))' }} />
          </div>
          <h1 className="text-3xl font-bold text-text-primary mb-2">Booking Confirmed!</h1>
          <p className="text-text-secondary mb-8">Your appointment has been successfully booked.</p>

          <div className="bg-surface border border-border-light rounded-2xl p-6 text-left"
            style={{ borderRadius: 'var(--brand-border-radius, 16px)' }}
          >
            <div className="flex items-center gap-3 mb-4 pb-4 border-b border-border-light">
              <div className="w-10 h-10 rounded-xl flex items-center justify-center"
                style={{ backgroundColor: 'var(--brand-primary, var(--brand))20', borderRadius: 'var(--brand-border-radius, 16px)' }}
              >
                <User className="w-5 h-5" style={{ color: 'var(--brand-primary, var(--brand))' }} />
              </div>
              <div>
                <p className="text-sm text-text-secondary">Service</p>
                <p className="font-semibold text-text-primary">{selectedService?.name}</p>
              </div>
              <span className="ml-auto font-semibold" style={{ color: 'var(--brand-primary, var(--brand))' }}>${selectedService?.price}</span>
            </div>

            <div className="flex items-center gap-3 mb-4 pb-4 border-b border-border-light">
              <div className="w-10 h-10 rounded-xl bg-blue-500/10 flex items-center justify-center"
                style={{ borderRadius: 'var(--brand-border-radius, 16px)' }}
              >
                <Calendar className="w-5 h-5 text-blue-500" />
              </div>
              <div>
                <p className="text-sm text-text-secondary">Date & Time</p>
                <p className="font-semibold text-text-primary">
                  {new Date(selectedDate).toLocaleDateString('en-US', { weekday: 'long', month: 'long', day: 'numeric' })}
                </p>
                <p className="text-sm text-text-secondary">{selectedTime}</p>
              </div>
            </div>

            {effectiveSpecialist && (
              <div className="flex items-center gap-3">
                <div className="w-10 h-10 rounded-xl bg-purple-500/10 flex items-center justify-center"
                  style={{ borderRadius: 'var(--brand-border-radius, 16px)' }}
                >
                  <User className="w-5 h-5 text-purple-500" />
                </div>
                <div>
                  <p className="text-sm text-text-secondary">Specialist</p>
                  <p className="font-semibold text-text-primary">{effectiveSpecialist?.name}</p>
                </div>
              </div>
            )}
          </div>

          <button
            onClick={() => router.push('/portal/home')}
            className="mt-8 px-8 py-4 text-white font-semibold rounded-2xl flex items-center justify-center gap-3 group cursor-pointer transition-all mx-auto"
            style={{
              background: `linear-gradient(to right, var(--brand-primary, var(--brand)), var(--brand-secondary, var(--brand-2)))`,
              borderRadius: 'var(--brand-border-radius, 16px)',
              boxShadow: '0 4px 12px rgba(0, 0, 0, 0.08)'
            }}
          >
            Back to Home
            <ArrowRight className="w-5 h-5 group-hover:translate-x-1 transition-transform" />
          </button>
        </motion.div>
      </div>
    );
  }

  // Show provider selection when there is no URL provider and more than one option
  if (!bookingProviderId && providerOptions.length > 1 && !selectedProvider && !selectedService) {
    return (
      <div className="max-w-2xl mx-auto space-y-6">
        <motion.div
          initial={{ opacity: 0, y: 20 }}
          animate={{ opacity: 1, y: 0 }}
          className="flex items-center gap-4"
        >
          <Link
            href="/portal/bookings"
            className="p-2 rounded-full bg-surface border border-border-light hover:border-gold/30 transition-colors"
          >
            <ChevronLeft className="w-5 h-5 text-text-primary" />
          </Link>
          <div>
            <h1 className="text-3xl font-bold text-text-primary mb-2">Book</h1>
            <p className="text-text-secondary">Select a salon to book at</p>
          </div>
        </motion.div>

        <motion.div
          initial={{ opacity: 0, y: 20 }}
          animate={{ opacity: 1, y: 0 }}
          transition={{ duration: 0.3 }}
        >
          <div className="bg-surface border border-border-light rounded-2xl p-6 mb-4"
            style={{ borderRadius: 'var(--brand-border-radius, 16px)' }}
          >
            <div className="flex items-start gap-4 mb-4">
              <div className="w-12 h-12 rounded-full flex items-center justify-center flex-shrink-0"
                style={{ backgroundColor: 'var(--brand-primary, var(--brand))20' }}
              >
                <MessageCircle className="w-6 h-6" style={{ color: 'var(--brand-primary, var(--brand))' }} />
              </div>
              <div className="flex-1">
                <p className="text-text-primary mb-2">
                  Hi {customer?.name?.split(' ')[0] || 'there'}! 👋
                </p>
                <p className="text-text-secondary">
                  Which salon would you like to book at today?
                </p>
              </div>
            </div>
          </div>

          <div className="grid grid-cols-1 gap-4">
            {providerOptions.map((salonItem: ProviderOption) => (
              <motion.div
                key={salonItem.id}
                initial={{ opacity: 0, scale: 0.95 }}
                animate={{ opacity: 1, scale: 1 }}
                transition={{ duration: 0.2 }}
                onClick={() => setSelectedProvider(salonItem)}
                className="bg-surface border border-border-light rounded-2xl p-6 cursor-pointer transition-all hover:border-gold/30 hover:shadow-lg"
                style={{ borderRadius: 'var(--brand-border-radius, 16px)' }}
              >
                <div className="flex items-center justify-between">
                  <div>
                    <h3 className="font-semibold text-text-primary">{salonItem.display_name || salonItem.name}</h3>
                    <p className="text-sm text-text-secondary">
                      {salonItem.visits != null
                        ? `${salonItem.visits} visits`
                        : salonItem.business_category?.name || 'Book now'}
                    </p>
                  </div>
                  <ArrowRight className="w-5 h-5 text-text-secondary" />
                </div>
              </motion.div>
            ))}
          </div>
        </motion.div>
      </div>
    );
  }

  // Show service selection if no service selected
  if (!selectedService) {
    return (
      <div className="max-w-2xl mx-auto space-y-6">
        <motion.div
          initial={{ opacity: 0, y: 20 }}
          animate={{ opacity: 1, y: 0 }}
          className="flex items-center gap-4"
        >
          <button
            onClick={() => {
              if (providerOptions.length > 1 && selectedProvider) {
                setSelectedProvider(null);
              } else {
                router.push('/portal/bookings');
              }
            }}
            className="p-2 rounded-full bg-surface border border-border-light hover:border-gold/30 transition-colors"
          >
            <ChevronLeft className="w-5 h-5 text-text-primary" />
          </button>
          <div>
            <h1 className="text-3xl font-bold text-text-primary mb-2">Book</h1>
            <p className="text-text-secondary">Let's find the perfect time for you</p>
          </div>
        </motion.div>

        <motion.div
          initial={{ opacity: 0, y: 20 }}
          animate={{ opacity: 1, y: 0 }}
          transition={{ duration: 0.3 }}
        >
          <div className="bg-surface border border-border-light rounded-2xl p-6 mb-4"
            style={{ borderRadius: 'var(--brand-border-radius, 16px)' }}
          >
            <div className="flex items-start gap-4 mb-4">
              <div className="w-12 h-12 rounded-full flex items-center justify-center flex-shrink-0"
                style={{ backgroundColor: 'var(--brand-primary, var(--brand))20' }}
              >
                <MessageCircle className="w-6 h-6" style={{ color: 'var(--brand-primary, var(--brand))' }} />
              </div>
              <div className="flex-1">
                <p className="text-text-primary mb-2">
                  Hi {customer?.name?.split(' ')[0] || 'there'}! 👋
                </p>
                <p className="text-text-secondary">
                  I'd love to help you book an appointment. What service would you like to book today?
                </p>
              </div>
            </div>
          </div>

          <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
            {services?.map((service: any) => (
              <motion.div
                key={service.id}
                initial={{ opacity: 0, scale: 0.95 }}
                animate={{ opacity: 1, scale: 1 }}
                transition={{ duration: 0.2 }}
                onClick={() => {
                  setSelectedService(service);
                  // A specialist deep link already chose the specialist — the
                  // specialist step would only re-ask, so go straight to date/time.
                  if (effectiveSpecialist) setCurrentStepIndex(1);
                }}
                className="bg-surface border border-border-light rounded-2xl p-6 cursor-pointer transition-all hover:border-gold/30 hover:shadow-lg"
                style={{ borderRadius: 'var(--brand-border-radius, 16px)' }}
              >
                <div className="flex items-center justify-between mb-4">
                  <h3 className="font-semibold text-text-primary">{service.name}</h3>
                  <span className="font-semibold" style={{ color: 'var(--brand-primary, var(--brand))' }}>${service.price}</span>
                </div>
                <p className="text-sm text-text-secondary mb-2">{service.description}</p>
                <div className="flex items-center gap-2 text-sm text-text-secondary">
                  <Clock className="w-4 h-4" />
                  <span>{service.duration} min</span>
                </div>
              </motion.div>
            ))}
          </div>
        </motion.div>
      </div>
    );
  }

  return (
    <div className="max-w-2xl mx-auto space-y-6">
      {/* Header */}
      <motion.div
        initial={{ opacity: 0, y: 20 }}
        animate={{ opacity: 1, y: 0 }}
        className="flex items-center gap-4"
      >
        <button
          onClick={() => setSelectedService(null)}
          className="p-2 rounded-full bg-surface border border-border-light hover:border-gold/30 transition-colors"
        >
          <ChevronLeft className="w-5 h-5 text-text-primary" />
        </button>
        <div>
          <h1 className="text-3xl font-bold text-text-primary mb-2">Book {selectedService?.name}</h1>
          <p className="text-text-secondary text-sm">
            Step {currentStepIndex + 1} of {steps.length}
          </p>
        </div>
      </motion.div>

      {/* Progress Bar */}
      <div className="h-1 bg-surface rounded-full overflow-hidden">
        <motion.div
          className="h-full"
          style={{ backgroundColor: 'var(--brand-primary, var(--brand))' }}
          initial={{ width: 0 }}
          animate={{ width: `${((currentStepIndex + 1) / steps.length) * 100}%` }}
          transition={{ duration: 0.3 }}
        />
      </div>

      {/* Dynamic Flow Steps */}
      <AnimatePresence mode="wait">
        <motion.div
          key={currentStepId}
          initial={{ opacity: 0, y: 20 }}
          animate={{ opacity: 1, y: 0 }}
          exit={{ opacity: 0, y: -20 }}
          transition={{ duration: 0.3 }}
        >
          {currentStepId === 'specialist' && (
            <SpecialistStep
              availableSpecialists={availableSpecialists}
              specialistLoading={specialistLoading}
              selectedSpecialist={effectiveSpecialist}
              onSelect={setSelectedSpecialist}
              onNext={handleNext}
              onBack={handleBack}
            />
          )}

          {currentStepId === 'datetime' && (
            <DateTimeStep
              selectedService={selectedService}
              selectedDate={selectedDate}
              selectedTime={selectedTime}
              availability={availability}
              availabilityLoading={availabilityLoading}
              onDateChange={setSelectedDate}
              onTimeChange={setSelectedTime}
              onNext={handleNext}
              onBack={handleBack}
            />
          )}

          {/* ConfirmationStep owns its own Back + Confirm buttons — no outer nav on last step */}
          {currentStepId === 'confirm' && (
            <ConfirmationStep
              selectedService={selectedService}
              selectedProvider={resolvedProvider}
              selectedDate={selectedDate}
              selectedTime={selectedTime}
              selectedSpecialist={selectedSpecialist}
              onBack={handleBack}
              onConfirm={handleConfirm}
              isPending={createBooking.isPending}
              bookingError={bookingError}
            />
          )}

          {/* Outer navigation — only shown on non-final steps */}
          {!isLastStep && (
            <div className="flex gap-3 mt-6">
              <button
                onClick={handleBack}
                className="flex-1 px-6 py-3 bg-surface border border-border-light rounded-full text-text-primary hover:border-gold/30 transition-colors"
                style={{ borderRadius: 'var(--brand-border-radius, 16px)' }}
              >
                Back
              </button>
              {currentStepId === 'specialist' && (
                <button
                  onClick={handleNext}
                  className="flex-1 px-6 py-3 text-white rounded-full font-semibold transition-colors"
                  style={{
                    backgroundColor: 'var(--brand-primary, var(--brand))',
                    borderRadius: 'var(--brand-border-radius, 16px)'
                  }}
                >
                  Skip (Any Specialist)
                  <ArrowRight className="w-5 h-5 inline ml-2" />
                </button>
              )}
            </div>
          )}
        </motion.div>
      </AnimatePresence>
    </div>
  );
}

// Dynamic Step Components

function SpecialistStep({ availableSpecialists, specialistLoading, selectedSpecialist, onSelect, onNext }: any) {
  const specialists = availableSpecialists?.available_staff ?? [];
  // A specialist chosen on Discover arrives via ?specialist_id= and may not be
  // in the availability list (RLS-scoped) — still show it as a selected card.
  const displaySpecialists =
    selectedSpecialist && !specialists.some((s: { id: string }) => s.id === selectedSpecialist.id)
      ? [selectedSpecialist, ...specialists]
      : specialists;

  const handleSelect = (specialist: SpecialistOption | null) => {
    onSelect(specialist);
    onNext();
  };

  return (
    <motion.div
      initial={{ opacity: 0, y: 20 }}
      animate={{ opacity: 1, y: 0 }}
      transition={{ duration: 0.3 }}
    >
      <div className="bg-surface border border-border-light rounded-2xl p-6 mb-4"
        style={{ borderRadius: 'var(--brand-border-radius, 16px)' }}
      >
        <div className="flex items-start gap-4">
          <div className="w-10 h-10 rounded-full flex items-center justify-center flex-shrink-0"
            style={{ backgroundColor: 'var(--brand-primary, var(--brand))20' }}
          >
            <MessageCircle className="w-5 h-5" style={{ color: 'var(--brand-primary, var(--brand))' }} />
          </div>
          <div className="flex-1">
            <p className="text-text-primary">Who would you like to style your hair?</p>
            <p className="text-sm text-text-secondary mt-1">Or skip to let us assign the next available specialist.</p>
          </div>
        </div>
      </div>

      <div className="space-y-3">
        {/* Any Available — always first */}
        <motion.div
          initial={{ opacity: 0, x: -20 }}
          animate={{ opacity: 1, x: 0 }}
          transition={{ duration: 0.15 }}
          onClick={() => { onSelect(null); onNext(); }}
          className={`bg-surface border rounded-xl p-4 cursor-pointer transition-all hover:border-gold/30 hover:shadow-lg flex items-center gap-4 ${
            selectedSpecialist === null ? 'border-gold' : 'border-border-light'
          }`}
          style={{
            borderRadius: 'var(--brand-border-radius, 16px)',
            ...(selectedSpecialist === null ? { borderColor: 'var(--brand-primary, var(--brand))' } : {})
          }}
        >
          <div className="w-12 h-12 rounded-xl flex items-center justify-center bg-surface border border-border-light flex-shrink-0"
            style={{ borderRadius: 'var(--brand-border-radius, 16px)' }}
          >
            <Sparkles className="w-5 h-5" style={{ color: 'var(--brand-primary, var(--brand))' }} />
          </div>
          <div className="flex-1">
            <h3 className="font-semibold text-text-primary">Any Available Specialist</h3>
            <p className="text-sm text-text-secondary">Let us assign someone for your slot</p>
          </div>
          <ArrowRight className="w-5 h-5 text-text-secondary" />
        </motion.div>

        {/* Specific specialists */}
        {specialistLoading ? (
          <div className="text-center py-6 text-text-secondary text-sm">Loading specialists...</div>
        ) : displaySpecialists.length === 0 ? (
          <div className="text-center py-6 text-text-secondary text-sm">
            No specific specialists listed — you can still book with any available.
          </div>
        ) : (
          displaySpecialists.map((specialist: SpecialistOption, index: number) => (
            <motion.div
              key={specialist.id}
              initial={{ opacity: 0, x: -20 }}
              animate={{ opacity: 1, x: 0 }}
              transition={{ duration: 0.2, delay: index * 0.05 }}
              onClick={() => handleSelect(specialist)}
              className={`bg-surface border rounded-xl p-4 cursor-pointer transition-all hover:border-gold/30 hover:shadow-lg flex items-center gap-4 ${
                selectedSpecialist?.id === specialist.id ? 'border-gold' : 'border-border-light'
              }`}
              style={{
                borderRadius: 'var(--brand-border-radius, 16px)',
                ...(selectedSpecialist?.id === specialist.id ? { borderColor: 'var(--brand-primary, var(--brand))' } : {})
              }}
            >
              <div className="w-12 h-12 rounded-full flex items-center justify-center text-white font-bold flex-shrink-0"
                style={{
                  background: 'linear-gradient(135deg, var(--brand-primary, var(--brand)), var(--brand-secondary, var(--brand-2)))',
                }}
              >
                {specialist.photo_url ? <MediaImage src={specialist.photo_url} alt={specialist.name} className="size-full rounded-[inherit] object-cover" /> : specialist.name?.charAt(0)}
              </div>
              <div className="flex-1">
                <h3 className="font-semibold text-text-primary">{specialist.name}</h3>
                {specialist.role && <p className="text-sm text-text-secondary">{specialist.role}</p>}
              </div>
              <ArrowRight className="w-5 h-5 text-text-secondary" />
            </motion.div>
          ))
        )}
      </div>
    </motion.div>
  );
}

/** Format a YYYY-MM-DD string for display without timezone conversion.
 *  new Date('2026-08-04') is parsed as UTC midnight and shifts back 1 day in EAT (+3).
 *  We parse the parts manually to avoid that. */
function parseDateLocal(dateStr: string) {
  const [y, m, d] = dateStr.split('-').map(Number);
  return new Date(y, m - 1, d);
}

function DateTimeStep({ selectedService, selectedDate, selectedTime, availability, availabilityLoading, onDateChange, onTimeChange, onNext }: any) {
  const today = new Date();
  const maxDays = 30;
  const dates = Array.from({ length: maxDays }, (_, i) => {
    const date = new Date(today.getFullYear(), today.getMonth(), today.getDate() + i);
    // Format as YYYY-MM-DD in local time (no UTC shift)
    return [
      date.getFullYear(),
      String(date.getMonth() + 1).padStart(2, '0'),
      String(date.getDate()).padStart(2, '0'),
    ].join('-');
  });

  const handleTimeSelect = (time: string) => {
    onTimeChange(time);
    onNext();
  };

  return (
    <motion.div
      initial={{ opacity: 0, y: 20 }}
      animate={{ opacity: 1, y: 0 }}
      transition={{ duration: 0.3 }}
    >
      <div className="bg-surface border border-border-light rounded-2xl p-6 mb-4"
        style={{ borderRadius: 'var(--brand-border-radius, 16px)' }}
      >
        <div className="flex items-start gap-4 mb-4">
          <div className="w-10 h-10 rounded-full flex items-center justify-center flex-shrink-0"
            style={{ backgroundColor: 'var(--brand-primary, var(--brand))20' }}
          >
            <MessageCircle className="w-5 h-5" style={{ color: 'var(--brand-primary, var(--brand))' }} />
          </div>
          <div className="flex-1">
            <p className="text-text-primary">
              When would you like to come in?
            </p>
          </div>
        </div>
      </div>

      {/* Date Selection */}
      <div className="mb-6">
        <h3 className="text-sm font-medium text-text-primary mb-3">Choose a date</h3>
        <div className="flex gap-2 overflow-x-auto pb-2">
          {dates.map((date) => (
            <motion.button
              key={date}
              initial={{ opacity: 0, scale: 0.9 }}
              animate={{ opacity: 1, scale: 1 }}
              transition={{ duration: 0.2 }}
              onClick={() => onDateChange(date)}
              className={`flex-shrink-0 px-4 py-3 rounded-xl border transition-all ${
                selectedDate === date
                  ? 'text-white'
                  : 'bg-surface border-border-light hover:border-gold/30'
              }`}
              style={{
                ...(selectedDate === date
                  ? { backgroundColor: 'var(--brand-primary, var(--brand))', borderRadius: 'var(--brand-border-radius, 16px)' }
                  : { borderRadius: 'var(--brand-border-radius, 16px)' })
              }}
            >
              <div className="text-xs opacity-80 mb-1">
                {parseDateLocal(date).toLocaleDateString('en-US', { weekday: 'short' })}
              </div>
              <div className="font-semibold">
                {parseDateLocal(date).toLocaleDateString('en-US', { day: 'numeric' })}
              </div>
            </motion.button>
          ))}
        </div>
      </div>

      {/* Time Selection */}
      {selectedDate && (
        <div className="mb-6">
          <h3 className="text-sm font-medium text-text-primary mb-3">Available times</h3>
          {availabilityLoading ? (
            <div className="text-text-secondary">Loading availability...</div>
          ) : (
            <div className="grid grid-cols-3 md:grid-cols-4 gap-2">
              {availability?.slots?.map((slot: any, index: number) => (
                <motion.button
                  key={`${slot.time}-${index}`}
                  initial={{ opacity: 0, scale: 0.9 }}
                  animate={{ opacity: 1, scale: 1 }}
                  transition={{ duration: 0.2 }}
                  onClick={() => slot.available && handleTimeSelect(slot.time)}
                  disabled={!slot.available}
                  className={`px-4 py-3 rounded-lg border transition-all flex flex-col items-center justify-center gap-1 ${
                    selectedTime === slot.time
                      ? 'text-white'
                      : slot.available
                      ? 'bg-surface border-border-light hover:border-gold/30'
                      : 'bg-gray-100 border-gray-200 text-gray-400 cursor-not-allowed'
                  }`}
                  style={{
                    ...(selectedTime === slot.time
                      ? { backgroundColor: 'var(--brand-primary, var(--brand))', borderRadius: 'var(--brand-border-radius, 16px)' }
                      : { borderRadius: 'var(--brand-border-radius, 16px)' })
                  }}
                >
                  <span className="text-sm font-medium">{slot.time}</span>
                  {slot.available ? (
                    <LockOpen className="w-4 h-4 text-green-500" />
                  ) : (
                    <Lock className="w-4 h-4 text-red-400" />
                  )}
                  <span className="text-[10px] opacity-70">
                    {slot.available ? 'Available' : 'Unavailable'}
                  </span>
                </motion.button>
              ))}
            </div>
          )}
        </div>
      )}
    </motion.div>
  );
}

function ConfirmationStep({ selectedService, selectedProvider, selectedDate, selectedTime, selectedSpecialist, onBack, onConfirm, isPending, bookingError }: any) {
  const [paymentInstruction, setPaymentInstruction] = useState<any>(null);
  const [selectedMethod, setSelectedMethod] = useState<string | null>(null);
  const [isLoading, setIsLoading] = useState(true);

  useEffect(() => {
    // Only call if we have both ids — avoid 422s from incomplete context
    if (!selectedProvider?.id || !selectedService?.id) {
      setIsLoading(false);
      return;
    }
    async function loadInstructions() {
      try {
        const data = await portalApiClient.getPaymentInstructions(
          selectedProvider?.id,
          selectedService?.id
        );
        setPaymentInstruction(data);
      } catch (err) {
        console.error('Failed to load payment instructions:', err);
      } finally {
        setIsLoading(false);
      }
    }
    loadInstructions();
  }, [selectedProvider?.id, selectedService?.id]);

  if (isLoading) {
    return <div className="text-center py-8 text-text-secondary">Loading booking requirements...</div>;
  }

  const isPaymentRequired = paymentInstruction?.customerAction === 'pay_now';

  const handleConfirmClick = () => {
    if (isPaymentRequired && !selectedMethod) return;
    onConfirm(selectedMethod);
  };

  return (
    <motion.div
      initial={{ opacity: 0, y: 20 }}
      animate={{ opacity: 1, y: 0 }}
      transition={{ duration: 0.3 }}
      className="max-w-2xl"
    >
      <div className="bg-surface border border-border-light rounded-2xl p-6 mb-4"
        style={{ borderRadius: 'var(--brand-border-radius, 16px)' }}
      >
        <div className="flex items-start gap-4 mb-4">
          <div className="w-10 h-10 rounded-full flex items-center justify-center flex-shrink-0"
            style={{ backgroundColor: 'var(--brand-primary, var(--brand))20' }}
          >
            <MessageCircle className="w-5 h-5" style={{ color: 'var(--brand-primary, var(--brand))' }} />
          </div>
          <div className="flex-1">
            <p className="text-text-primary">
              Excellent! Here's a summary of your booking:
            </p>
            {paymentInstruction?.message && (
              <p className="text-sm text-text-secondary mt-1">
                {paymentInstruction.message}
              </p>
            )}
          </div>
        </div>
      </div>

      <div className="bg-surface border border-border-light rounded-2xl p-6 space-y-4 mb-6"
        style={{ borderRadius: 'var(--brand-border-radius, 16px)' }}
      >
        <div className="flex items-center justify-between pb-4 border-b border-border-light">
          <div className="flex items-center gap-3">
            <div className="w-10 h-10 rounded-xl flex items-center justify-center"
              style={{ backgroundColor: 'var(--brand-primary, var(--brand))20', borderRadius: 'var(--brand-border-radius, 16px)' }}
            >
              <User className="w-5 h-5" style={{ color: 'var(--brand-primary, var(--brand))' }} />
            </div>
            <div>
              <p className="text-sm text-text-secondary">Service</p>
              <p className="font-semibold text-text-primary">{selectedService?.name}</p>
            </div>
          </div>
          <span className="font-semibold" style={{ color: 'var(--brand-primary, var(--brand))' }}>
            {paymentInstruction?.currency || 'UGX'} {selectedService?.price?.toLocaleString('en-UG', { minimumFractionDigits: 0, maximumFractionDigits: 0 })}
          </span>
        </div>

        <div className="flex items-center justify-between pb-4 border-b border-border-light">
          <div className="flex items-center gap-3">
            <div className="w-10 h-10 rounded-xl bg-blue-500/10 flex items-center justify-center"
              style={{ borderRadius: 'var(--brand-border-radius, 16px)' }}
            >
              <Calendar className="w-5 h-5 text-blue-500" />
            </div>
            <div>
              <p className="text-sm text-text-secondary">Date & Time</p>
              <p className="font-semibold text-text-primary">
                {new Date(selectedDate).toLocaleDateString('en-US', { weekday: 'long', month: 'long', day: 'numeric' })}
              </p>
              <p className="text-sm text-text-secondary">{selectedTime}</p>
            </div>
          </div>
        </div>

        {selectedSpecialist && (
          <div className="flex items-center justify-between pb-4 border-b border-border-light">
            <div className="flex items-center gap-3">
              <div className="w-10 h-10 rounded-xl bg-purple-500/10 flex items-center justify-center"
                style={{ borderRadius: 'var(--brand-border-radius, 16px)' }}
              >
                <User className="w-5 h-5 text-purple-500" />
              </div>
              <div>
                <p className="text-sm text-text-secondary">Specialist</p>
                <p className="font-semibold text-text-primary">{selectedSpecialist?.name}</p>
              </div>
            </div>
          </div>
        )}

        {isPaymentRequired && (
          <div className="flex items-center justify-between pb-4 border-b border-border-light">
            <span className="text-text-primary">Amount Due Now</span>
            <span className="font-semibold text-text-secondary">
              {paymentInstruction?.currency || 'UGX'} {paymentInstruction?.amountDueNow?.toLocaleString('en-UG', { minimumFractionDigits: 0, maximumFractionDigits: 0 })}
            </span>
          </div>
        )}

        <div className="flex items-center justify-between pt-2">
          <span className="text-lg font-semibold text-text-primary">
            {isPaymentRequired ? 'Total to Pay Now' : 'Total (Pay in person)'}
          </span>
          <span className="text-2xl font-bold" style={{ color: 'var(--brand-primary, var(--brand))' }}>
            {paymentInstruction?.currency || 'UGX'} {isPaymentRequired ? paymentInstruction?.amountDueNow?.toLocaleString('en-UG', { minimumFractionDigits: 0, maximumFractionDigits: 0 }) : selectedService?.price?.toLocaleString('en-UG', { minimumFractionDigits: 0, maximumFractionDigits: 0 })}
          </span>
        </div>

        {isPaymentRequired && paymentInstruction?.eligibleMethods?.length > 0 && (
          <div className="mt-6 pt-6 border-t border-border-light">
            <span className="text-sm font-semibold text-text-primary block mb-3">Select Payment Method</span>
            <div className="space-y-3">
              {paymentInstruction.eligibleMethods.map((method: any) => (
                <button
                  key={method.id}
                  onClick={() => setSelectedMethod(method.id.toString())}
                  className={`w-full p-4 rounded-xl border flex items-center justify-between transition-all ${
                    selectedMethod === method.id.toString()
                      ? 'border-gold bg-gold/5'
                      : 'border-border-light hover:border-gold/30'
                  }`}
                  style={{
                    borderColor: selectedMethod === method.id.toString() ? 'var(--brand-primary, var(--brand))' : '',
                  }}
                >
                  <span className="font-medium text-text-primary">{method.display_name || method.name || method.provider}</span>
                  {selectedMethod === method.id.toString() && <CheckCircle className="w-5 h-5 text-gold" style={{ color: 'var(--brand-primary, var(--brand))' }} />}
                </button>
              ))}
            </div>
          </div>
        )}
      </div>

      {bookingError && (
        <div className="px-4 py-3 rounded-xl bg-red-500/10 border border-red-500/30 text-red-400 text-sm mt-4">
          {bookingError}
        </div>
      )}

      <div className="flex gap-3 mt-4">
        <button
          onClick={onBack}
          className="flex-1 px-6 py-3 bg-surface border border-border-light rounded-full text-text-primary hover:border-gold/30 transition-colors"
          style={{ borderRadius: 'var(--brand-border-radius, 16px)' }}
        >
          Back
        </button>
        <button
          onClick={handleConfirmClick}
          disabled={isPending || (isPaymentRequired && !selectedMethod)}
          className="flex-1 px-6 py-3 text-white rounded-full font-semibold transition-all disabled:opacity-50"
          style={{
            backgroundColor: 'var(--brand-primary, var(--brand))',
            borderRadius: 'var(--brand-border-radius, 16px)'
          }}
        >
          {isPending ? 'Confirming...' : isPaymentRequired ? 'Pay & Confirm' : 'Confirm Booking'}
        </button>
      </div>
    </motion.div>
  );
}

export default function NewBookingPage() {
  return (
    <Suspense fallback={
      <div className="min-h-screen flex items-center justify-center bg-background">
        <div className="text-text-primary">Loading...</div>
      </div>
    }>
      <NewBookingPageInner />
    </Suspense>
  );
}
