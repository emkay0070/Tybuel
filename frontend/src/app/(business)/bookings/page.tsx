'use client';

import { useState, useEffect } from 'react';
import { useRouter } from 'next/navigation';
import { motion } from 'framer-motion';
import { Calendar, LayoutList, Plus, ChevronLeft, ChevronRight, User, Search } from 'lucide-react';
import DashboardLayout from '@/components/DashboardLayout';
import { useRole } from '@/contexts/RoleContext';
import TimelineView from '@/components/booking/TimelineView';
import ListView from '@/components/booking/ListView';
import QuickActions from '@/components/booking/QuickActions';
import BookingDetailsDrawer from '@/components/booking/BookingDetailsDrawer';
import RequestPaymentModal from '@/components/payments/RequestPaymentModal';
import WalkInModal from '@/components/booking/WalkInModal';
import RescheduleModal from '@/components/booking/RescheduleModal';
import AssignStaffModal from '@/components/booking/AssignStaffModal';
import ResolutionModal from '@/components/booking/ResolutionModal';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { apiClient } from '@/lib/api-client';
import FloatingQuickActions from '@/components/booking/FloatingQuickActions';

interface Booking {
  id: string;
  customerName: string;
  service: string;
  staffName: string;
  time: string;
  date: string;
  endTime: string;
  duration: number;
  status: string;
  paymentStatus?: string;
  price: number;
  phone: string;
  notes?: string;
  operational_state?: string;
  grace_period_ends_at?: string | null;
  resolution?: {
    outcome: string;
    reason_code: string;
    notes?: string;
    follow_up_required: boolean;
    follow_up_status?: string;
    follow_up_notes?: string;
  } | null;
}

interface Specialist {
  id: string;
  name: string;
}

export default function BookingsPage() {
  const router = useRouter();
  const queryClient = useQueryClient();
  const { role, userName, providerId, providerSlug, activeProvider, isLoading, user } = useRole();
  const [selectedBooking, setSelectedBooking] = useState<Booking | null>(null);
  const [isDrawerOpen, setIsDrawerOpen] = useState(false);
  const [viewMode, setViewMode] = useState<'timeline' | 'list'>('timeline');
  const [calendarView, setCalendarView] = useState<'day' | 'week' | 'month'>('day');
  const [selectedDate, setSelectedDate] = useState(new Date());
  const [paymentBooking, setPaymentBooking] = useState<{id: string, customerName: string, service: string, price: number} | null>(null);
  const [isPaymentModalOpen, setIsPaymentModalOpen] = useState(false);
  const [draggedBooking, setDraggedBooking] = useState<Booking | null>(null);
  const [isWalkInModalOpen, setIsWalkInModalOpen] = useState(false);
  const [isRescheduleModalOpen, setIsRescheduleModalOpen] = useState(false);
  const [isAssignStaffModalOpen, setIsAssignStaffModalOpen] = useState(false);
  const [isResolutionModalOpen, setIsResolutionModalOpen] = useState(false);

  // Redirect based on user role and salon assignment
  useEffect(() => {
    if (isLoading) {
      // Wait for RoleContext to load
      return;
    }

    if (!user) {
      // Not authenticated - this is salon admin page, not guest booking
      // Guest booking happens at /booking (singular), not /bookings (plural)
      // Don't auto-redirect - let the UI show appropriate state
      console.warn('[BookingsPage] User not authenticated for salon bookings');
      return;
    }

    if (activeProvider?.slug) {
      // User has provider assignment - redirect to slug-based URL
      console.log('[BookingsPage] Redirecting to slug-based URL:', activeProvider.slug);
      router.push(`/${activeProvider.slug}/bookings`);
    } else if (providerSlug) {
      // Fallback to providerSlug
      console.log('[BookingsPage] Redirecting to slug-based URL (fallback):', providerSlug);
      router.push(`/${providerSlug}/bookings`);
    } else {
      // Authenticated but no provider assignment
      // This could be: customer, specialist, or provider user with broken assignment
      // Show appropriate state or redirect based on role
      console.warn('[BookingsPage] User has no provider assignment');
      // Don't auto-redirect - let the UI show the appropriate state
    }
  }, [activeProvider, providerSlug, user, isLoading, router]);

  const { data: apiBookings = [], isLoading: bookingsLoading } = useQuery({
    queryKey: ['bookings', providerId],
    queryFn: () => apiClient.getBookings({ provider_id: providerId! }),
    enabled: !!providerId,
    refetchInterval: 30_000,
    refetchIntervalInBackground: false,
  });

  const { data: apiUpcomingBookings = [] } = useQuery({
    queryKey: ['bookings-upcoming', providerId],
    queryFn: () => apiClient.getBookings({ provider_id: providerId!, upcoming: 'true' }),
    enabled: !!providerId,
    refetchInterval: 30_000,
    refetchIntervalInBackground: false,
  });

  console.log('[BookingsPage] Provider ID:', providerId);
  console.log('[BookingsPage] API Bookings:', apiBookings);
  console.log('[BookingsPage] Is loading:', bookingsLoading);

  const { data: apiSpecialists = [] } = useQuery({
    queryKey: ['specialists', providerId],
    queryFn: () => apiClient.getAssignableSpecialists(providerId!),
    enabled: !!providerId,
  });

  const { data: apiNeedsResolution = [] } = useQuery({
    queryKey: ['bookings-needs-resolution', providerId],
    queryFn: () => apiClient.getBookingsNeedingResolution(),
    enabled: !!providerId,
    refetchInterval: 30_000,
    refetchIntervalInBackground: false,
  });

  const bookings: Booking[] = apiBookings.map((b: any) => {
    // b.date is "YYYY-MM-DD", b.time is "HH:MM" — never full ISO datetimes.
    const formatDate = (dateStr: string): string => {
      if (!dateStr) return '';
      const date = new Date(dateStr.replace(/-/g, '/'));
      if (isNaN(date.getTime())) return dateStr;
      return date.toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric' });
    };

    const formatTime = (timeStr: string): string => {
      if (!timeStr) return '';
      if (timeStr.includes('AM') || timeStr.includes('PM')) return timeStr;
      const [hStr, mStr] = timeStr.split(':');
      const h = parseInt(hStr, 10);
      const m = mStr ?? '00';
      if (isNaN(h)) return timeStr;
      const suffix = h >= 12 ? 'PM' : 'AM';
      const h12 = h % 12 === 0 ? 12 : h % 12;
      return `${h12.toString().padStart(2, '0')}:${m.padStart(2, '0')} ${suffix}`;
    };

    return {
      id: b.id,
      customer: b.customer, booked_price: b.booked_price, booked_currency: b.booked_currency,
      originalDate: b.scheduled?.date || b.date, location: b.location,
      customerName: b.customer?.name || 'Walk-in',
      service: b.service?.name || 'Service',
      staffName: b.specialist?.name || b.staff?.name || 'Unassigned',
      time: formatTime(b.time ?? ''),
      date: formatDate(b.date ?? ''),
      endTime: '',
      duration: b.service?.duration || 30,
      status: b.status || 'confirmed',
      operational_state: b.operational_state,
      grace_period_ends_at: b.grace_period_ends_at,
      price: b.service?.price || 0,
      phone: b.customer?.phone || '',
      notes: b.notes,
      resolution: b.resolution,
    };
  });

  const upcomingBookings: Booking[] = apiUpcomingBookings.map((b: any) => {
    const formatDate = (dateStr: string): string => {
      if (!dateStr) return '';
      const date = new Date(dateStr.replace(/-/g, '/'));
      if (isNaN(date.getTime())) return dateStr;
      return date.toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric' });
    };

    const formatTime = (timeStr: string): string => {
      if (!timeStr) return '';
      if (timeStr.includes('AM') || timeStr.includes('PM')) return timeStr;
      const [hStr, mStr] = timeStr.split(':');
      const h = parseInt(hStr, 10);
      const m = mStr ?? '00';
      if (isNaN(h)) return timeStr;
      const suffix = h >= 12 ? 'PM' : 'AM';
      const h12 = h % 12 === 0 ? 12 : h % 12;
      return `${h12.toString().padStart(2, '0')}:${m.padStart(2, '0')} ${suffix}`;
    };

    return {
      id: b.id,
      customer: b.customer, booked_price: b.booked_price, booked_currency: b.booked_currency,
      originalDate: b.scheduled?.date || b.date, location: b.location,
      customerName: b.customer?.name || 'Walk-in',
      service: b.service?.name || 'Service',
      staffName: b.specialist?.name || b.staff?.name || 'Unassigned',
      time: formatTime(b.time ?? ''),
      date: formatDate(b.date ?? ''),
      endTime: '',
      duration: b.service?.duration || 30,
      status: b.status || 'confirmed',
      operational_state: b.operational_state,
      grace_period_ends_at: b.grace_period_ends_at,
      price: b.service?.price || 0,
      phone: b.customer?.phone || '',
      notes: b.notes,
      resolution: b.resolution,
    };
  });

  const specialists: Specialist[] = apiSpecialists.map((s: any) => ({
    id: s.id,
    name: s.name
  }));

  const bookingsNeedingResolution: Booking[] = apiNeedsResolution.map((b: any) => {
    const formatDate = (dateStr: string): string => {
      if (!dateStr) return '';
      const date = new Date(dateStr.replace(/-/g, '/'));
      if (isNaN(date.getTime())) return dateStr;
      return date.toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric' });
    };

    const formatTime = (timeStr: string): string => {
      if (!timeStr) return '';
      if (timeStr.includes('AM') || timeStr.includes('PM')) return timeStr;
      const [hStr, mStr] = timeStr.split(':');
      const h = parseInt(hStr, 10);
      const m = mStr ?? '00';
      if (isNaN(h)) return timeStr;
      const suffix = h >= 12 ? 'PM' : 'AM';
      const h12 = h % 12 === 0 ? 12 : h % 12;
      return `${h12.toString().padStart(2, '0')}:${m.padStart(2, '0')} ${suffix}`;
    };

    return {
      id: b.id,
      customer: b.customer, booked_price: b.booked_price, booked_currency: b.booked_currency,
      originalDate: b.scheduled?.date || b.date, location: b.location,
      customerName: b.customer?.name || 'Walk-in',
      service: b.service?.name || 'Service',
      staffName: b.specialist?.name || b.staff?.name || 'Unassigned',
      time: formatTime(b.time ?? ''),
      date: formatDate(b.date ?? ''),
      endTime: '',
      duration: b.service?.duration || 30,
      status: b.status || 'confirmed',
      operational_state: b.operational_state,
      grace_period_ends_at: b.grace_period_ends_at,
      price: b.service?.price || 0,
      phone: b.customer?.phone || '',
      notes: b.notes,
      resolution: b.resolution,
    };
  });



  const handleBookingClick = (booking: Booking) => {
    setSelectedBooking(booking);
    setIsDrawerOpen(true);
  };

  const handleDragStart = (booking: Booking) => {
    setDraggedBooking(booking);
  };

  const handleDragEnd = () => {
    setDraggedBooking(null);
  };

  const handleDrop = async (time: string, date: Date) => {
    if (!draggedBooking) return;

    try {
      const newDate = date.toISOString().split('T')[0];
      await apiClient.updateBooking(draggedBooking.id, {
        date: newDate,
        time,
      });

      queryClient.invalidateQueries({ queryKey: ['bookings', providerId] });
    } catch (err) {
      console.error('Failed to reschedule booking:', err);
    }

    setDraggedBooking(null);
  };

  const handleNewBooking = () => {
    router.push('/booking');
  };

  const handleWalkIn = () => {
    setIsWalkInModalOpen(true);
  };

  const handleReschedule = () => {
    if (!selectedBooking) return;
    setIsRescheduleModalOpen(true);
  };

  const handleCancel = () => {
    if (!selectedBooking) return;
    if (confirm('Are you sure you want to cancel this booking?')) {
      updateBookingMutation.mutate({
        id: selectedBooking.id,
        data: { status: 'cancelled' },
      });
      setIsDrawerOpen(false);
    }
  };

  const handleAssignStaff = () => {
    if (!selectedBooking) return;
    setIsAssignStaffModalOpen(true);
  };

  const handleResolve = () => {
    if (!selectedBooking) return;
    setIsResolutionModalOpen(true);
  };

  const updateBookingMutation = useMutation({
    mutationFn: async ({ id, data }: { id: string; data: any }) => {
      return await apiClient.updateBooking(id, data);
    },
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['bookings', providerId] });
    },
    onError: (error) => {
      console.error('Failed to update booking:', error);
      alert('Failed to update booking. Please try again.');
    },
  });

  const handleCheckIn = () => {
    if (!selectedBooking) return;
    updateBookingMutation.mutate({
      id: selectedBooking.id,
      data: { status: 'arrived' },
    });
    setIsDrawerOpen(false);
  };

  const handleStartService = () => {
    if (!selectedBooking) return;
    updateBookingMutation.mutate({
      id: selectedBooking.id,
      data: { status: 'in_progress' },
    });
    setIsDrawerOpen(false);
  };

  const handleCompleteService = () => {
    if (!selectedBooking) return;
    updateBookingMutation.mutate({
      id: selectedBooking.id,
      data: { status: 'completed' },
    });
    setIsDrawerOpen(false);
  };

  const handleRequestPayment = (booking: Booking) => {
    setPaymentBooking(booking);
    setIsDrawerOpen(false);
    setIsPaymentModalOpen(true);
  };

  const navigateDate = (days: number) => {
    const newDate = new Date(selectedDate);
    newDate.setDate(newDate.getDate() + days);
    setSelectedDate(newDate);
  };

  const navigateWeek = (weeks: number) => {
    const newDate = new Date(selectedDate);
    newDate.setDate(newDate.getDate() + (weeks * 7));
    setSelectedDate(newDate);
  };

  const navigateMonth = (months: number) => {
    const newDate = new Date(selectedDate);
    newDate.setMonth(newDate.getMonth() + months);
    setSelectedDate(newDate);
  };

  const goToToday = () => {
    setSelectedDate(new Date());
  };

  const formatDate = (date: Date) => {
    return date.toLocaleDateString('en-US', {
      weekday: 'long',
      day: 'numeric',
      month: 'long'
    });
  };

  const formatMonthYear = (date: Date) => {
    return date.toLocaleDateString('en-US', {
      month: 'long',
      year: 'numeric'
    });
  };

  const getWeekDates = (date: Date) => {
    const start = new Date(date);
    const day = start.getDay();
    start.setDate(start.getDate() - day);

    const weekDates = [];
    for (let i = 0; i < 7; i++) {
      const d = new Date(start);
      d.setDate(start.getDate() + i);
      weekDates.push(d);
    }
    return weekDates;
  };

  const getMonthDates = (date: Date) => {
    const year = date.getFullYear();
    const month = date.getMonth();
    const firstDay = new Date(year, month, 1);
    const lastDay = new Date(year, month + 1, 0);
    const daysInMonth = lastDay.getDate();
    const startingDayOfWeek = firstDay.getDay();

    const dates = [];
    // Add empty cells for days before the first day of the month
    for (let i = 0; i < startingDayOfWeek; i++) {
      dates.push(null);
    }
    // Add days of the month
    for (let i = 1; i <= daysInMonth; i++) {
      dates.push(new Date(year, month, i));
    }
    return dates;
  };

  const timeSlots = (() => {
    const slots = [];
    for (let hour = 9; hour <= 20; hour++) {
      slots.push(`${hour.toString().padStart(2, '0')}:00`);
      slots.push(`${hour.toString().padStart(2, '0')}:30`);
    }
    return slots;
  })();

  return (
    <DashboardLayout>
      <div className="max-w-7xl mx-auto p-6 font-sans space-y-6">

        {/* No salon assignment state */}
        {!providerId && user && (
          <div className="flex flex-col items-center justify-center py-24 text-center">
            <div className="w-16 h-16 rounded-full bg-gold/10 flex items-center justify-center mb-4">
              <Calendar className="w-8 h-8 text-gold" />
            </div>
            <h2 className="text-xl font-semibold text-text-primary mb-2">No Salon Access</h2>
            <p className="text-text-secondary mb-6 max-w-md">
              You don't have access to any salon's booking system. If you're a customer, 
              visit the customer portal to view your bookings.
            </p>
            <div className="flex gap-3">
              <button
                onClick={() => router.push('/portal/bookings')}
                className="px-6 py-2.5 bg-gold text-black rounded-xl font-medium hover:bg-gold/90 transition-colors"
              >
                Go to Customer Portal
              </button>
              <button
                onClick={() => router.push('/dashboard')}
                className="px-6 py-2.5 bg-card border border-border-light rounded-xl font-medium hover:bg-white/10 transition-colors"
              >
                Dashboard
              </button>
            </div>
          </div>
        )}

        {/* Booking management UI - only shown when providerId exists */}
        {providerId && (
          <>
            <div className="flex items-center justify-between">
          <div className="flex items-center gap-4">
            <button
              onClick={() => {
                if (calendarView === 'day') navigateDate(-1);
                else if (calendarView === 'week') navigateWeek(-1);
                else navigateMonth(-1);
              }}
              className="p-2 rounded-xl bg-card/80 backdrop-blur border border-border-light hover:bg-white/10 transition-colors"
            >
              <ChevronLeft className="w-5 h-5 text-text-primary" />
            </button>
            <div>
              <p className="text-text-secondary text-xs font-semibold uppercase tracking-widest mb-1">Bookings</p>
              <h1 className="text-2xl font-bold text-text-primary tracking-tight">
                {calendarView === 'month' ? formatMonthYear(selectedDate) : formatDate(selectedDate)}
              </h1>
            </div>
            <button
              onClick={() => {
                if (calendarView === 'day') navigateDate(1);
                else if (calendarView === 'week') navigateWeek(1);
                else navigateMonth(1);
              }}
              className="p-2 rounded-xl bg-card/80 backdrop-blur border border-border-light hover:bg-white/10 transition-colors"
            >
              <ChevronRight className="w-5 h-5 text-text-primary" />
            </button>
          </div>

          <div className="flex items-center gap-3">
            <div className="flex bg-card/80 backdrop-blur border border-border-light rounded-xl p-1">
              <button
                onClick={() => setCalendarView('day')}
                className={`px-4 py-2 rounded-lg text-sm font-medium transition-all ${
                  calendarView === 'day' ? 'bg-accent-gold text-obsidian' : 'text-text-secondary hover:text-text-primary hover:bg-white/5'
                }`}
              >
                Today
              </button>
              <button
                onClick={() => setCalendarView('week')}
                className={`px-4 py-2 rounded-lg text-sm font-medium transition-all ${
                  calendarView === 'week' ? 'bg-accent-gold text-obsidian' : 'text-text-secondary hover:text-text-primary hover:bg-white/5'
                }`}
              >
                Week
              </button>
              <button
                onClick={() => setCalendarView('month')}
                className={`px-4 py-2 rounded-lg text-sm font-medium transition-all ${
                  calendarView === 'month' ? 'bg-accent-gold text-obsidian' : 'text-text-secondary hover:text-text-primary hover:bg-white/5'
                }`}
              >
                Month
              </button>
            </div>

            <div className="relative">
              <Search className="absolute left-3 top-1/2 -translate-y-1/2 w-4 h-4 text-text-secondary" />
              <input
                type="text"
                placeholder="Search bookings..."
                className="pl-10 pr-4 py-2 bg-card/80 backdrop-blur border border-border-light rounded-xl text-text-primary placeholder:text-text-secondary text-sm focus:outline-none focus:border-[rgba(255,215,0,0.4)] transition-colors w-48"
              />
            </div>
          </div>
        </div>

        {/* Status Line */}
        <div className="text-text-secondary text-sm">
          {bookings.length} bookings today • {bookings.filter(b => b.status === 'confirmed').length} waiting • {bookings.filter(b => b.status === 'completed').length} completed
        </div>

        {/* Needs Attention Section */}
        {bookingsNeedingResolution.length > 0 ? (
          <div className="bg-red-500/10 border border-red-500/20 rounded-2xl p-4 mb-6">
            <div className="flex items-center justify-between mb-3">
              <div className="flex items-center gap-2">
                <div className="w-2 h-2 rounded-full bg-red-500 animate-pulse" />
                <h3 className="text-text-primary font-semibold">Needs attention</h3>
              </div>
              <span className="text-red-400 text-sm font-medium">{bookingsNeedingResolution.length} appointment{bookingsNeedingResolution.length !== 1 ? 's' : ''} need a decision</span>
            </div>
            <div className="space-y-2">
              {bookingsNeedingResolution.slice(0, 3).map((booking) => {
                const overdueMinutes = booking.grace_period_ends_at
                  ? Math.floor((new Date().getTime() - new Date(booking.grace_period_ends_at).getTime()) / 60000)
                  : 0;
                return (
                  <div
                    key={booking.id}
                    onClick={() => {
                      setSelectedBooking(booking);
                      setIsDrawerOpen(true);
                    }}
                    className="flex items-center justify-between p-3 bg-card/50 border border-border-light rounded-xl cursor-pointer hover:bg-card transition-colors"
                  >
                    <div className="flex items-center gap-3">
                      <div className="w-8 h-8 rounded-lg bg-red-500/20 flex items-center justify-center text-red-400 font-bold text-xs">
                        {booking.customerName.split(' ').map(n => n[0]).join('').slice(0, 2).toUpperCase()}
                      </div>
                      <div>
                        <p className="text-text-primary font-medium text-sm">{booking.customerName}</p>
                        <p className="text-text-secondary text-xs">{booking.service} · {booking.staffName}</p>
                      </div>
                    </div>
                    <div className="text-right">
                      <p className="text-red-400 text-sm font-medium">{overdueMinutes} min overdue</p>
                      <p className="text-text-secondary text-xs">{booking.time}</p>
                    </div>
                  </div>
                );
              })}
              {bookingsNeedingResolution.length > 3 && (
                <div className="text-center text-text-secondary text-xs py-2">
                  +{bookingsNeedingResolution.length - 3} more
                </div>
              )}
            </div>
          </div>
        ) : null}

        {/* Main Content Grid */}
        <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
          {/* Calendar - takes 2 columns */}
          <div className="lg:col-span-2 bg-card/80 backdrop-blur-xl border border-border-light rounded-2xl overflow-hidden min-h-[600px]">
          {calendarView === 'day' && (
            <TimelineView
              bookings={bookings}
              staff={specialists}
              onBookingClick={handleBookingClick}
              currentUserRole={role}
              currentUserName={userName}
            />
          )}
          {calendarView === 'week' && (
            <div className="h-[600px] overflow-auto p-4">
              <div className="w-full">
                {/* Week Header */}
                <div className="grid grid-cols-8 border-b border-border-light bg-white/[0.02] sticky top-0 z-10">
                  <div className="p-3 text-text-secondary text-xs font-medium border-r border-border-light">Time</div>
                  {getWeekDates(selectedDate).map((date, index) => {
                    const isToday = date.toDateString() === new Date().toDateString();
                    return (
                      <div key={index} className="p-3 text-center border-r border-border-light last:border-r-0">
                        <div className="text-text-primary font-semibold text-xs">{date.toLocaleDateString('en-US', { weekday: 'short' })}</div>
                        <div className={`text-lg font-bold ${isToday ? 'text-gold' : 'text-text-secondary'}`}>
                          {date.getDate()}
                        </div>
                      </div>
                    );
                  })}
                </div>

                {/* Week Time Slots */}
                {timeSlots.map((time, index) => (
                  <div key={time} className={`grid grid-cols-8 border-b border-white/5 ${index % 2 === 0 ? 'bg-white/[0.02]' : ''}`}>
                    <div className="p-2 text-text-secondary text-xs border-r border-border-light flex items-center justify-center font-medium">
                      {time}
                    </div>
                    {getWeekDates(selectedDate).map((date, dateIndex) => {
                      const dateBookings = bookings.filter(b => {
                        const bookingDate = new Date(b.date);
                        return bookingDate.toDateString() === date.toDateString();
                      });
                      const booking = dateBookings.find(b => b.time === time);

                      return (
                        <div
                          key={dateIndex}
                          className="p-1 border-r border-border-light last:border-r-0 min-h-[50px] hover:bg-card transition-colors cursor-pointer"
                          onDragOver={(e) => e.preventDefault()}
                          onDrop={() => handleDrop(time, date)}
                        >
                          {booking ? (
                            <div
                              draggable
                              onDragStart={() => handleDragStart(booking)}
                              onDragEnd={handleDragEnd}
                              onClick={() => handleBookingClick(booking)}
                              className={`rounded-lg p-1.5 border-2 cursor-pointer hover:scale-105 transition-transform ${
                                booking.status === 'completed' ? 'bg-green-500/20 border-green-500/50' :
                                  booking.status === 'cancelled' ? 'bg-red-500/20 border-red-500/50' :
                                  'bg-accent-gold/20 border-accent-gold/50'
                              } ${draggedBooking?.id === booking.id ? 'opacity-50' : ''}`}
                            >
                              <p className="text-text-primary font-semibold text-[10px] truncate">{booking.customerName}</p>
                              <p className="text-text-secondary text-[8px] truncate">{booking.service}</p>
                            </div>
                          ) : (
                            <div
                              onClick={() => {
                                setSelectedDate(date);
                                router.push('/booking');
                              }}
                              className="h-full flex items-center justify-center opacity-0 hover:opacity-100 transition-opacity cursor-pointer"
                            >
                              <Plus className="w-3 h-3 text-text-secondary" />
                            </div>
                          )}
                        </div>
                      );
                    })}
                  </div>
                ))}
              </div>
            </div>
          )}
          {calendarView === 'month' && (
            <div className="h-[600px] overflow-auto p-4">
              <div className="grid grid-cols-7 gap-2">
                {/* Day Headers */}
                {['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'].map(day => (
                  <div key={day} className="text-center text-text-secondary text-sm font-medium p-2">
                    {day}
                  </div>
                ))}

                {/* Month Days */}
                {getMonthDates(selectedDate).map((date, index) => {
                  if (!date) {
                    return <div key={index} className="aspect-square" />;
                  }

                  const dateBookings = bookings.filter(b => {
                    const bookingDate = new Date(b.date);
                    return bookingDate.toDateString() === date.toDateString();
                  });
                  const isToday = date.toDateString() === new Date().toDateString();
                  const isSelected = date.toDateString() === selectedDate.toDateString();

                  return (
                    <div
                      key={index}
                      onClick={() => setSelectedDate(date)}
                      onDragOver={(e) => e.preventDefault()}
                      onDrop={() => handleDrop('09:00', date)}
                      className={`aspect-square rounded-xl border p-2 cursor-pointer transition-all hover:scale-105 ${
                        isSelected ? 'border-accent-gold bg-accent-gold/10' :
                          isToday ? 'border-accent-gold/50 bg-white/5' :
                          'border-border-light bg-card'
                      }`}
                    >
                      <div className={`text-sm font-semibold ${isToday ? 'text-gold' : 'text-text-primary'}`}>
                        {date.getDate()}
                      </div>
                      <div className="mt-1 space-y-1">
                        {dateBookings.slice(0, 3).map(booking => (
                          <div
                            key={booking.id}
                            draggable
                            onDragStart={() => handleDragStart(booking)}
                            onDragEnd={handleDragEnd}
                            onClick={() => handleBookingClick(booking)}
                            className={`text-[10px] px-1 py-0.5 rounded truncate cursor-pointer hover:scale-105 transition-transform ${
                              booking.status === 'completed' ? 'bg-green-500/20 text-green-300' :
                                booking.status === 'cancelled' ? 'bg-red-500/20 text-red-300' :
                                'bg-accent-gold/20 text-gold'
                            } ${draggedBooking?.id === booking.id ? 'opacity-50' : ''}`}
                          >
                            {booking.time} {booking.customerName}
                          </div>
                        ))}
                        {dateBookings.length > 3 && (
                          <div className="text-[10px] text-text-secondary">
                            +{dateBookings.length - 3} more
                          </div>
                        )}
                        {dateBookings.length === 0 && (
                          <div
                            onClick={(e) => {
                              e.stopPropagation();
                              setSelectedDate(date);
                              router.push('/booking');
                            }}
                            className="text-[10px] text-text-secondary opacity-0 hover:opacity-100 cursor-pointer text-center py-1"
                          >
                            + Add
                          </div>
                        )}
                      </div>
                    </div>
                  );
                })}
              </div>
            </div>
          )}
          </div>

          {/* Sidebar - Upcoming Appointments */}
          <div className="bg-card/80 backdrop-blur-xl border border-border-light rounded-2xl p-5">
            <h3 className="text-text-primary font-semibold mb-4">Upcoming</h3>
            <div className="space-y-4">
              {upcomingBookings.slice(0, 5).map((booking) => (
                <div
                  key={booking.id}
                  onClick={() => handleBookingClick(booking)}
                  className="cursor-pointer group"
                >
                  <p className="text-gold font-semibold text-lg">{booking.time}</p>
                  <p className="text-text-primary font-medium mt-1 group-hover:text-gold transition-colors">{booking.customerName}</p>
                  <p className="text-text-secondary text-sm mt-1">{booking.service}</p>
                  <p className="text-text-secondary text-xs mt-1">{booking.staffName}</p>
                  <div className="h-px bg-border-light mt-3"></div>
                </div>
              ))}
              {upcomingBookings.length === 0 && (
                <p className="text-text-secondary text-sm text-center py-4">No upcoming appointments</p>
              )}
            </div>
          </div>
        </div>
          </>
        )}
      </div>

      {/* Booking Details Drawer */}
      {selectedBooking && (
        <BookingDetailsDrawer
          isOpen={isDrawerOpen}
          onClose={() => setIsDrawerOpen(false)}
          booking={selectedBooking}
          onCheckIn={handleCheckIn}
          onStartService={handleStartService}
          onCompleteService={handleCompleteService}
          onResolve={handleResolve}
          onReschedule={handleReschedule}
          onCancel={handleCancel}
          onAssignStaff={handleAssignStaff}
          currentUserRole={role}
        />
      )}

      {/* Request Payment Modal — triggered from booking context */}
      {paymentBooking && (
        <RequestPaymentModal
          isOpen={isPaymentModalOpen}
          onClose={() => setIsPaymentModalOpen(false)}
          customerName={paymentBooking.customerName}
          serviceName={paymentBooking.service}
          amount={paymentBooking.price}
          bookingId={paymentBooking.id}
          onSuccess={(tx) => {
            console.log('Payment recorded for booking:', paymentBooking.id, tx);
            setIsPaymentModalOpen(false);
          }}
        />
      )}

      {/* Walk-in Modal */}
      <WalkInModal
        isOpen={isWalkInModalOpen}
        onClose={() => setIsWalkInModalOpen(false)}
        onSuccess={() => {
          console.log('Walk-in booking created');
        }}
      />

      {/* Reschedule Modal */}
      {selectedBooking && (
        <RescheduleModal
          isOpen={isRescheduleModalOpen}
          onClose={() => setIsRescheduleModalOpen(false)}
          booking={selectedBooking}
          onSuccess={() => {
            console.log('Booking rescheduled');
          }}
        />
      )}

      {/* Assign Staff Modal */}
      {selectedBooking && (
        <AssignStaffModal
          isOpen={isAssignStaffModalOpen}
          onClose={() => setIsAssignStaffModalOpen(false)}
          booking={selectedBooking}
          onSuccess={() => {
            console.log('Staff assigned');
          }}
        />
      )}

      {/* Resolution Modal */}
      {selectedBooking && (
        <ResolutionModal
          isOpen={isResolutionModalOpen}
          onClose={() => setIsResolutionModalOpen(false)}
          booking={selectedBooking}
          onSuccess={() => setIsResolutionModalOpen(false)}
        />
      )}

      {/* Floating Quick Actions */}
      <FloatingQuickActions
        onNewBooking={handleNewBooking}
        onWalkIn={handleWalkIn}
        onReschedule={() => {
          if (selectedBooking) {
            setIsRescheduleModalOpen(true);
          }
        }}
        onCancel={() => {
          if (selectedBooking) {
            apiClient.deleteBooking(selectedBooking.id).then(() => {
              queryClient.invalidateQueries({ queryKey: ['bookings', providerId] });
              setIsDrawerOpen(false);
            });
          }
        }}
        onAssignStaff={() => {
          if (selectedBooking) {
            setIsAssignStaffModalOpen(true);
          }
        }}
        currentUserRole={role}
      />
    </DashboardLayout>
  );
}
