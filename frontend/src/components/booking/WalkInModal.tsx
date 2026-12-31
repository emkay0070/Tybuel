'use client';

import { useState } from 'react';
import { motion, AnimatePresence } from 'framer-motion';
import { X, Plus, Scissors } from 'lucide-react';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { useRole } from '@/contexts/RoleContext';
import { apiClient } from '@/lib/api-client';

interface WalkInModalProps {
  isOpen: boolean;
  onClose: () => void;
  onSuccess?: () => void;
  initialStaffId?: string;
}

interface Service {
  id: string;
  name: string;
  price: number;
  duration: number;
}

interface Staff {
  id: string;
  name: string;
  role?: string;
  photo_url?: string | null;
  // specialist_id is set if this staff member has an active SpecialistAssignment.
  // It will be null/undefined for pure admin/receptionist staff with no specialist link.
  specialist_id?: string | null;
}

function getInitials(name: string) {
  return name.split(' ').map(n => n[0]).join('').slice(0, 2).toUpperCase();
}

export default function WalkInModal({ isOpen, onClose, onSuccess, initialStaffId }: WalkInModalProps) {
  const queryClient = useQueryClient();
  const { providerId, locationId, organizationId, activeLocation, activeProvider } = useRole();
  const [customerName, setCustomerName] = useState('');
  const [customerPhone, setCustomerPhone] = useState('');
  const [selectedService, setSelectedService] = useState<Service | null>(null);
  const [staffChoice, setSelectedStaff] = useState<Staff | null | undefined>(undefined);
  const [notes, setNotes] = useState('');

  const { data: services = [] } = useQuery({
    queryKey: ['services', providerId, locationId],
    queryFn: () => apiClient.getServices({ provider_id: providerId, location_id: locationId }),
    enabled: isOpen && !!providerId,
  });

  // Use the same staff endpoint as the Staff page — scoped to provider, no cross-provider leakage
  const { data: staff = [] } = useQuery({
    queryKey: ['staff', providerId, locationId],
    queryFn: () => apiClient.getStaff({ provider_id: providerId, location_id: locationId }),
    enabled: isOpen && !!providerId,
  });

  const selectedStaff = staffChoice === undefined
    ? staff.find((member: Staff) => member.id === initialStaffId) ?? null
    : staffChoice;

  const createBookingMutation = useMutation({
    mutationFn: async () => {
      if (!providerId || !locationId) throw new Error('Select a location first');
      // specialist_id on the staff record is the SpecialistAssignment's specialist_id.
      // Only send it if the selected staff member has an active assignment — otherwise
      // the backend will reject with 403 (specialist not assigned to provider).
      const specialistId = selectedStaff?.specialist_id ?? null;

      return await apiClient.createBooking({
        provider_id: providerId,
        location_id: locationId,
        service_id: selectedService ? [selectedService.id] : undefined,
        ...(specialistId ? { specialist_id: specialistId } : {}),
        customer_name: customerName || 'Walk-in Guest',
        ...(customerPhone ? { customer_phone: customerPhone } : {}),
        date: new Intl.DateTimeFormat('en-CA', { timeZone: activeLocation?.timezone || activeProvider?.timezone || 'Africa/Kampala' }).format(new Date()),
        time: new Date().toLocaleTimeString('en-GB', { timeZone: activeLocation?.timezone || activeProvider?.timezone || 'Africa/Kampala', hour: '2-digit', minute: '2-digit', hour12: false }),
        status: 'pending',
        notes: notes || 'Walk-in booking',
        internal_booking: true, // bypass online-only booking gate
      });
    },
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['bookings', providerId, locationId] });
      queryClient.invalidateQueries({ queryKey: ['customers', providerId, locationId] });
      queryClient.invalidateQueries({ queryKey: ['operational-dashboard', organizationId, providerId] });
      setCustomerName('');
      setCustomerPhone('');
      setSelectedService(null);
      setSelectedStaff(undefined);
      setNotes('');
      onClose();
      onSuccess?.();
    },
    onError: (error) => {
      console.error('Failed to create walk-in booking:', error);
      alert('Failed to create walk-in booking. Please try again.');
    },
  });

  const handleSubmit = (e: React.FormEvent) => {
    e.preventDefault();
    if (!selectedService) {
      alert('Please select a service');
      return;
    }
    createBookingMutation.mutate();
  };

  return (
    <AnimatePresence>
      {isOpen && (
        <>
          {/* Controlled spatial backdrop */}
          <motion.div
            initial={{ opacity: 0 }}
            animate={{ opacity: 1 }}
            exit={{ opacity: 0 }}
            transition={{ duration: 0.18 }}
            onClick={onClose}
            className="spatial-overlay fixed inset-0 z-[55]"
          />

          {/* Compact neutral spatial glass dialog */}
          <motion.div
            initial={{ opacity: 0, scale: 0.97, y: 10 }}
            animate={{ opacity: 1, scale: 1, y: 0 }}
            exit={{ opacity: 0, scale: 0.97, y: 8 }}
            transition={{ duration: 0.2, ease: [0.2, 0.7, 0.2, 1] }}
            className="fixed inset-0 z-[60] flex items-center justify-center p-2 pb-[calc(1rem+env(safe-area-inset-bottom))] sm:p-4"
            onClick={onClose}
          >
            <div
              role="dialog"
              aria-modal="true"
              aria-labelledby="walk-in-dialog-title"
              onClick={e => e.stopPropagation()}
              className="spatial-dialog flex max-h-[calc(100dvh-1rem-env(safe-area-inset-top)-env(safe-area-inset-bottom))] w-full max-w-[440px] flex-col overflow-hidden rounded-[26px]"
            >
              {/* Header */}
              <div className="flex shrink-0 items-center gap-3 px-5 pt-5 pb-4">
                <span className="spatial-chip grid size-10 shrink-0 place-items-center rounded-xl">
                  <Plus className="size-4" />
                </span>
                <div className="min-w-0 flex-1">
                  <h2 id="walk-in-dialog-title" className="text-lg font-semibold leading-tight tracking-tight text-ink">
                    New walk-in
                  </h2>
                  <p className="mt-0.5 text-xs text-ink-soft">A great visit starts here.</p>
                </div>
                <button
                  type="button"
                  onClick={onClose}
                  aria-label="Close"
                  className="grid size-8 shrink-0 place-items-center rounded-full text-ink-soft transition-colors hover:bg-[var(--spatial-surface-hover)] hover:text-ink"
                >
                  <X className="size-4" />
                </button>
              </div>

              {/* Form */}
              <form onSubmit={handleSubmit} className="flex min-h-0 flex-1 flex-col">
                <div className="min-h-0 flex-1 space-y-5 overflow-y-auto px-5 pb-5">
                  {/* Customer */}
                  <div className="space-y-2">
                    <label className="block text-[11px] font-semibold uppercase tracking-wider text-ink-soft">
                      Customer · Optional
                    </label>
                    <div className="grid grid-cols-1 gap-2.5 sm:grid-cols-2">
                      <input
                        type="text"
                        value={customerName}
                        onChange={e => setCustomerName(e.target.value)}
                        className="spatial-recessed h-11 w-full rounded-xl px-3.5 text-sm placeholder:text-ink-soft/75 focus:outline-none focus:ring-2 focus:ring-brand/40"
                        placeholder="Customer name"
                      />
                      <input
                        type="tel"
                        value={customerPhone}
                        onChange={e => setCustomerPhone(e.target.value)}
                        className="spatial-recessed h-11 w-full rounded-xl px-3.5 text-sm placeholder:text-ink-soft/75 focus:outline-none focus:ring-2 focus:ring-brand/40"
                        placeholder="Phone number"
                      />
                    </div>
                  </div>

                  {/* Select service */}
                  <div className="space-y-2">
                    <label className="block text-[11px] font-semibold uppercase tracking-wider text-ink-soft">
                      Select service <span className="text-bad">*</span>
                    </label>
                    {services.length === 0 ? (
                      <div className="spatial-recessed rounded-2xl p-5 text-center">
                        <Scissors className="mx-auto mb-1.5 size-4 text-ink-soft/60" />
                        <p className="text-sm text-ink-soft">No services available</p>
                      </div>
                    ) : (
                      <div className="max-h-[176px] space-y-2 overflow-y-auto pr-0.5">
                        {services.map((service: Service) => {
                          const isSelected = selectedService?.id === service.id;
                          return (
                            <button
                              key={service.id}
                              type="button"
                              onClick={() => setSelectedService(service)}
                              className={`flex w-full items-center justify-between gap-3 rounded-2xl px-3.5 py-3 text-left transition-colors ${
                                isSelected ? 'spatial-option-selected' : 'spatial-recessed'
                              }`}
                            >
                              <div className="flex min-w-0 items-center gap-3">
                                <span
                                  className={`grid size-[18px] shrink-0 place-items-center rounded-full border transition-colors ${
                                    isSelected
                                      ? 'border-brand bg-brand'
                                      : 'border-ink-soft/35 bg-transparent'
                                  }`}
                                >
                                  {isSelected && <span className="size-1.5 rounded-full bg-white" />}
                                </span>
                                <div className="min-w-0">
                                  <p className="truncate text-sm font-semibold text-ink">{service.name}</p>
                                  <p className="text-xs text-ink-soft">{service.duration} min</p>
                                </div>
                              </div>
                              <span className="shrink-0 text-sm font-semibold tabular-nums text-ink">
                                UGX {service.price.toLocaleString('en-UG', { minimumFractionDigits: 0, maximumFractionDigits: 0 })}
                              </span>
                            </button>
                          );
                        })}
                      </div>
                    )}
                  </div>

                  {/* Assign specialist */}
                  <div className="space-y-2">
                    <label className="block text-[11px] font-semibold uppercase tracking-wider text-ink-soft">
                      Assign specialist · Optional
                    </label>
                    {staff.length === 0 ? (
                      <p className="text-sm text-ink-soft">No staff available</p>
                    ) : (() => {
                      const assignable = staff.filter((m: Staff) => !!m.specialist_id);
                      const unassignable = staff.filter((m: Staff) => !m.specialist_id);
                      return (
                        <div className="space-y-2.5">
                          {assignable.length === 0 && (
                            <p className="spatial-recessed rounded-xl px-3 py-2 text-xs text-warn">
                              No staff have an active specialist assignment. Create one in the Staff page first.
                            </p>
                          )}
                          {assignable.length > 0 && (
                            <div className="grid grid-cols-2 gap-2">
                              {assignable.map((member: Staff) => {
                                const isSelected = selectedStaff?.id === member.id;
                                return (
                                  <button
                                    key={member.id}
                                    type="button"
                                    onClick={() => setSelectedStaff(isSelected ? null : member)}
                                    className={`flex items-center gap-2.5 rounded-2xl px-3 py-2.5 text-left transition-colors ${
                                      isSelected ? 'spatial-option-selected' : 'spatial-recessed'
                                    }`}
                                  >
                                    <span
                                      className={`grid size-7 shrink-0 place-items-center rounded-lg text-[11px] font-semibold ${
                                        isSelected
                                          ? 'bg-brand text-on-brand'
                                          : 'bg-ink/10 text-ink'
                                      }`}
                                    >
                                      {getInitials(member.name)}
                                    </span>
                                    <span className="truncate text-xs font-medium text-ink">{member.name}</span>
                                  </button>
                                );
                              })}
                            </div>
                          )}
                          {unassignable.length > 0 && (
                            <div>
                              <p className="mb-1.5 text-[10px] font-medium uppercase tracking-wider text-ink-soft/70">
                                Support staff (no specialist link)
                              </p>
                              <div className="grid grid-cols-2 gap-2">
                                {unassignable.map((member: Staff) => (
                                  <div
                                    key={member.id}
                                    title="This staff member has no active specialist assignment and cannot be booked as a specialist"
                                    className="spatial-recessed flex cursor-not-allowed items-center gap-2.5 rounded-2xl px-3 py-2.5 opacity-45"
                                  >
                                    <span className="grid size-7 shrink-0 place-items-center rounded-lg bg-ink/10 text-[11px] font-semibold text-ink-soft">
                                      {getInitials(member.name)}
                                    </span>
                                    <span className="truncate text-xs font-medium text-ink-soft">{member.name}</span>
                                  </div>
                                ))}
                              </div>
                            </div>
                          )}
                        </div>
                      );
                    })()}
                  </div>

                  {/* Notes */}
                  <div className="space-y-1.5">
                    <label className="block text-[11px] font-semibold uppercase tracking-wider text-ink-soft">
                      Notes · Optional
                    </label>
                    <textarea
                      value={notes}
                      onChange={e => setNotes(e.target.value)}
                      className="spatial-recessed w-full resize-none rounded-xl px-3.5 py-2.5 text-sm placeholder:text-ink-soft/75 focus:outline-none focus:ring-2 focus:ring-brand/40"
                      rows={2}
                      placeholder="Preferences, allergies, special requests..."
                    />
                  </div>
                </div>

                {/* Footer */}
                <div className="flex shrink-0 items-center justify-between gap-4 border-t border-[var(--spatial-divider)] px-5 py-4">
                  <div className="min-w-0">
                    <p className="text-[11px] text-ink-soft">Visit total</p>
                    <p className="truncate text-lg font-semibold tracking-tight tabular-nums text-ink">
                      {selectedService
                        ? `UGX ${selectedService.price.toLocaleString('en-UG', { minimumFractionDigits: 0, maximumFractionDigits: 0 })}`
                        : 'Select a service'}
                    </p>
                  </div>
                  <div className="flex shrink-0 items-center gap-2">
                    <button
                      type="button"
                      onClick={onClose}
                      className="spatial-recessed rounded-xl px-3.5 py-2.5 text-xs font-semibold text-ink transition-colors"
                    >
                      Cancel
                    </button>
                    <button
                      type="submit"
                      disabled={createBookingMutation.isPending || !selectedService}
                      className="spatial-cta rounded-xl px-4 py-2.5 text-sm font-semibold"
                    >
                      {createBookingMutation.isPending ? 'Creating…' : 'Create walk-in'}
                    </button>
                  </div>
                </div>
              </form>
            </div>
          </motion.div>
        </>
      )}
    </AnimatePresence>
  );
}
