'use client';

import { useSpecialistAuth } from '@/contexts/SpecialistAuthContext';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { motion } from 'framer-motion';
import {
  Calendar,
  Clock,
  DollarSign,
  Star,
  Users,
  Coffee,
  Sun,
  Moon,
  CheckCircle2,
  XCircle,
  AlertCircle
} from 'lucide-react';
import { useState, useEffect } from 'react';
import { apiClient } from '@/lib/api-client';
import FlowEmbeddedSession from '@/components/flow/FlowEmbeddedSession';
import DelayIntelligencePanel from '@/components/delays/DelayIntelligencePanel';
import { specialistWorkspaceApi } from '@/services/specialist/api/workspace';
import { BreakWidget, SpecialistStatusPill, type SpecialistFloorState } from '@/components/specialist/BreakWidget';
import {
  effectiveSessionStatus,
  selectActiveSession,
  selectNextScheduledLine,
  sessionStartedAt,
} from '@/lib/booking-sessions';

const transitionError = (error: unknown, fallback: string): string => {
  const e = error as { response?: { data?: { message?: string } }; message?: string } | null;
  return e?.response?.data?.message || e?.message || fallback;
};

export default function WorkspacePage() {
  const { specialist, currentWorkplace } = useSpecialistAuth();
  const queryClient = useQueryClient();
  const [greeting, setGreeting] = useState('');
  const [currentTime, setCurrentTime] = useState(new Date());
  const [floorState, setFloorState] = useState<SpecialistFloorState>({ status: 'AVAILABLE', expected_end_at: null });
  const [actionError, setActionError] = useState<string | null>(null);

  useEffect(() => {
    const hour = new Date().getHours();
    if (hour < 12) setGreeting('Good morning');
    else if (hour < 17) setGreeting('Good afternoon');
    else setGreeting('Good evening');

    const timer = setInterval(() => setCurrentTime(new Date()), 60000);
    return () => clearInterval(timer);
  }, []);

  // Poll for no-show bookings every 2 minutes
  useEffect(() => {
    if (!specialist) return;

    const pollInterval = setInterval(async () => {
      try {
        await specialistWorkspaceApi.checkAppointmentsNeedingAttention();
        // Refetch bookings to update UI with any no-show status changes
        queryClient.invalidateQueries({ queryKey: ['specialist-today-bookings'] });
      } catch (error) {
        console.error('Failed to check appointments needing attention:', error);
      }
    }, 120000); // 2 minutes

    return () => clearInterval(pollInterval);
  }, [specialist, queryClient]);

  const { data: todayBookings, isLoading: loadingBookings } = useQuery({
    queryKey: ['specialist-today-bookings'],
    queryFn: async () => {
      const data = await apiClient.get('/v1/specialist-portal/bookings?scope=today');
      
      return data.bookings
        .filter((b: any) => b.date)
        .map((b: any) => {
          const lines = b.booking_services ?? [];
          const activeSession = selectActiveSession(lines);
          const nextScheduled = selectNextScheduledLine(lines);
          const sessionStatus = effectiveSessionStatus(lines);

          return {
            id: b.id,
            providerId: b.provider_id,
            locationId: b.location_id,
            date: b.date,
            time: b.time,
            customer: b.customer?.name || 'Walk-in',
            service: b.service?.name || 'Service',
            bookingStatus: b.status,
            // Explicit targets: start the next scheduled line, complete the running one
            nextScheduledId: nextScheduled?.id || null,
            activeSessionId: activeSession?.id || null,
            activeLine: activeSession ? lines.find((line: any) => line.id === activeSession.id) : null,
            customerPhone: b.customer?.phone ?? null,
            bookingServiceId: nextScheduled?.id || activeSession?.id || null,
            sessionStatus: sessionStatus,
            sessionStartedAt: sessionStartedAt(lines),
            // Determine display status based on session state
            status: sessionStatus === 'in_progress' ? 'in-progress' :
                    sessionStatus === 'completed' ? 'completed' :
                    sessionStatus === 'cancelled' ? 'cancelled' :
                    b.status === 'cancelled' ? 'cancelled' :
                    b.status === 'pending_payment' ? 'upcoming' :
                    (b.status === 'confirmed' || b.status === 'in_progress') ? 'upcoming' : b.status
          };
        });
    },
    enabled: !!specialist,
  });

  const { data: todayStats, isLoading: loadingStats } = useQuery({
    queryKey: ['specialist-today-stats'],
    queryFn: async () => {
      return await apiClient.get('/v1/specialist-portal/dashboard/stats');
    },
    enabled: !!specialist,
  });

  // Extract today's schedule details from stats
  const todaySchedule = todayStats?.todaySchedule;
  const isWorking = todaySchedule?.is_working ?? false;
  
  const formatTime = (timeString: string) => {
    if (!timeString) return '';
    // timeString is likely HH:mm:ss, let's parse to Date object and format
    const [h, m] = timeString.split(':');
    const d = new Date();
    d.setHours(parseInt(h, 10));
    d.setMinutes(parseInt(m, 10));
    return d.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });
  };

  const handleStartSession = async (bookingServiceId: string) => {
    setActionError(null);
    try {
      await apiClient.post(`/v1/specialist-portal/sessions/${bookingServiceId}/start`);
      queryClient.invalidateQueries({ queryKey: ['specialist-today-bookings'] });
    } catch (error) {
      setActionError(transitionError(error, 'Failed to start session.'));
    }
  };

  const handleCompleteSession = async (bookingServiceId: string) => {
    setActionError(null);
    try {
      await apiClient.post(`/v1/specialist-portal/sessions/${bookingServiceId}/complete`);
      queryClient.invalidateQueries({ queryKey: ['specialist-today-bookings'] });
    } catch (error) {
      setActionError(transitionError(error, 'Failed to complete session.'));
    }
  };

  const handleEndEarlySession = async (bookingServiceId: string) => {
    setActionError(null);
    const reason = window.prompt('Reason for ending session early:');
    if (!reason) return;
    try {
      await apiClient.post(`/v1/specialist-portal/sessions/${bookingServiceId}/end-early`, { reason });
      queryClient.invalidateQueries({ queryKey: ['specialist-today-bookings'] });
    } catch (error) {
      setActionError(transitionError(error, 'Failed to end session early.'));
    }
  };

  const handleCancelSession = async (bookingServiceId: string) => {
    setActionError(null);
    try {
      await apiClient.post(`/v1/specialist-portal/sessions/${bookingServiceId}/cancel`);
      queryClient.invalidateQueries({ queryKey: ['specialist-today-bookings'] });
    } catch (error) {
      setActionError(transitionError(error, 'Failed to cancel session.'));
    }
  };

  const isAppointmentTimeDue = (appointmentDate: string, appointmentTime: string) => {
    if (!appointmentDate || !appointmentTime) return false;
    
    const now = new Date();
    const appointmentDateTime = new Date(`${appointmentDate}T${appointmentTime}`);
    
    // Allow starting 5 minutes before the scheduled time
    const fiveMinutesBefore = new Date(appointmentDateTime.getTime() - 5 * 60000);
    
    return now >= fiveMinutesBefore;
  };

  const nextBreak = {
    time: todaySchedule?.break_start ? formatTime(todaySchedule.break_start) : 'No breaks',
    duration: (todaySchedule?.break_start && todaySchedule?.break_end) ? 
      `Until ${formatTime(todaySchedule.break_end)}` : '',
  };

  const availability = {
    status: isWorking ? 'Open' : 'Closed',
    closesAt: todaySchedule?.close_time ? formatTime(todaySchedule.close_time) : '',
  };

  return (
    <div className="p-4 sm:p-6 lg:p-8 space-y-6">
      <DelayIntelligencePanel audience="specialist" />
      {/* Greeting */}
      <motion.div
        initial={{ opacity: 0, y: 10 }}
        animate={{ opacity: 1, y: 0 }}
      >
        <h1 className="text-2xl sm:text-3xl font-bold text-ink">
          {greeting}, {specialist?.name?.split(' ')[0] || 'Specialist'}.
        </h1>
        <p className="text-ink-soft mt-1">
          {currentTime.toLocaleDateString('en-US', { 
            weekday: 'long', 
            month: 'long', 
            day: 'numeric' 
          })}
        </p>
      </motion.div>

      {/* Quick Stats */}
      {loadingStats ? (
        <div className="grid grid-cols-2 sm:grid-cols-4 gap-4">
          {[1, 2, 3, 4].map((i) => (
            <div key={i} className="bg-panel border border-edge-soft rounded-2xl p-4 animate-pulse">
              <div className="h-5 w-20 bg-panel-2 rounded mb-2"></div>
              <div className="h-8 w-16 bg-panel-2 rounded"></div>
            </div>
          ))}
        </div>
      ) : (
        <div className="grid grid-cols-2 sm:grid-cols-4 gap-4">
        <motion.div
          initial={{ opacity: 0, y: 10 }}
          animate={{ opacity: 1, y: 0 }}
          transition={{ delay: 0.1 }}
          className="bg-panel border border-edge-soft rounded-2xl p-4"
        >
          <div className="flex items-center gap-2 mb-2">
            <DollarSign className="w-5 h-5 text-ok" />
            <span className="text-sm text-ink-soft">Today's Earnings</span>
          </div>
          <p className="text-2xl font-bold text-ink">
            UGX {(todayStats?.earnings ?? 0).toLocaleString('en-UG', { minimumFractionDigits: 0, maximumFractionDigits: 0 })}
          </p>
        </motion.div>

        <motion.div
          initial={{ opacity: 0, y: 10 }}
          animate={{ opacity: 1, y: 0 }}
          transition={{ delay: 0.2 }}
          className="bg-panel border border-edge-soft rounded-2xl p-4"
        >
          <div className="flex items-center gap-2 mb-2">
            <Star className="w-5 h-5 text-accent-gold" />
            <span className="text-sm text-ink-soft">Today's Rating</span>
          </div>
          <p className="text-2xl font-bold text-ink">
            {todayStats?.rating ? Number(todayStats.rating).toFixed(1) : specialist?.rating ? Number(specialist.rating).toFixed(1) : '0.0'}
          </p>
        </motion.div>

        <motion.div
          initial={{ opacity: 0, y: 10 }}
          animate={{ opacity: 1, y: 0 }}
          transition={{ delay: 0.3 }}
          className="bg-panel border border-edge-soft rounded-2xl p-4"
        >
          <div className="flex items-center gap-2 mb-2">
            <Users className="w-5 h-5 text-blue-400" />
            <span className="text-sm text-ink-soft">Customers Waiting</span>
          </div>
          <p className="text-2xl font-bold text-ink">
            {todayStats?.waitingCustomers || 0}
          </p>
        </motion.div>

        <motion.div
          initial={{ opacity: 0, y: 10 }}
          animate={{ opacity: 1, y: 0 }}
          transition={{ delay: 0.4 }}
          className="bg-panel border border-edge-soft rounded-2xl p-4"
        >
          <div className="flex items-center gap-2 mb-2">
            <CheckCircle2 className="w-5 h-5 text-ok" />
            <span className="text-sm text-ink-soft">Completed</span>
          </div>
          <p className="text-2xl font-bold text-ink">
            {todayStats?.completedToday || 0}
          </p>
        </motion.div>
      </div>
      )}

      {/* Transition error — real message returned by SessionService */}
      {actionError && (
        <div
          role="alert"
          className="flex items-start justify-between gap-3 rounded-xl border border-bad/30 bg-bad/10 px-4 py-3 text-sm text-bad"
        >
          <span className="flex items-start gap-2">
            <AlertCircle className="w-4 h-4 mt-0.5 shrink-0" />
            <span>{actionError}</span>
          </span>
          <button
            onClick={() => setActionError(null)}
            className="shrink-0 text-xs font-medium underline cursor-pointer"
          >
            Dismiss
          </button>
        </div>
      )}

      {/* Today's Schedule */}
      <motion.div
        initial={{ opacity: 0, y: 10 }}
        animate={{ opacity: 1, y: 0 }}
        transition={{ delay: 0.5 }}
        className="bg-panel border border-edge-soft rounded-2xl p-6"
      >
        <h2 className="text-lg font-semibold text-ink mb-4 flex items-center gap-2">
          <Calendar className="w-5 h-5 text-brand-ink" />
          Today
        </h2>

        <div className="space-y-3">
          {loadingBookings ? (
            <div className="text-center text-ink-soft py-4 animate-pulse">Loading schedule...</div>
          ) : todayBookings?.length === 0 ? (
            <div className="text-center text-ink-soft py-4">No appointments scheduled for today</div>
          ) : (
            todayBookings?.map((appointment: any, index: number) => (
            <motion.div
              key={index}
              initial={{ opacity: 0, x: -10 }}
              animate={{ opacity: 1, x: 0 }}
              transition={{ delay: 0.6 + index * 0.1 }}
              className={`flex items-center justify-between p-4 rounded-xl border ${
                appointment.status === 'cancelled' 
                  ? 'bg-panel-2/50 border-edge-soft opacity-60' 
                  : 'bg-panel-2 border-edge-soft'
              }`}
            >
              <div className="flex items-center gap-4">
                <div className="text-sm font-mono text-ink-soft w-16">
                  {appointment.time}
                </div>
                <div className="w-12 h-12 rounded-full bg-gradient-to-br from-brand to-brand-2 flex items-center justify-center text-on-brand font-bold">
                  {appointment.customer.charAt(0)}
                </div>
                <div>
                  <p className="font-medium text-ink">{appointment.customer}</p>
                  <p className="text-sm text-ink-soft">{appointment.service}</p>
                  {appointment.status === 'in-progress' && appointment.sessionStartedAt && (
                    <p className="text-xs text-blue-400 font-mono mt-1">
                      In session
                    </p>
                  )}
                  {appointment.activeLine && appointment.sessionStartedAt && <FlowEmbeddedSession value={{
                    actor: 'specialist', bookingId: appointment.id, serviceLineId: appointment.activeLine.id,
                    providerId: appointment.providerId, specialistId: specialist?.id, workspaceRoot: '/specialist-portal',
                    workspaceLabel: currentWorkplace ? [currentWorkplace.provider_name, currentWorkplace.location_name].filter(Boolean).join(' · ') : null,
                    originPath: '/specialist-portal/workspace', startedAt: appointment.activeLine.started_at,
                    originalStartAt: appointment.activeLine.queue_projection?.original_start || appointment.activeLine.start_time,
                    originalFinishAt: appointment.activeLine.queue_projection?.original_finish || appointment.activeLine.end_time,
                    bookedDurationSeconds: appointment.activeLine.queue_projection?.original_start && appointment.activeLine.queue_projection?.original_finish
                      ? (new Date(appointment.activeLine.queue_projection.original_finish).getTime() - new Date(appointment.activeLine.queue_projection.original_start).getTime()) / 1000
                      : null,
                    expectedFinishAt: appointment.activeLine.expected_finish_at,
                    estimateRevisedAt: appointment.activeLine.estimate_revised_at,
                    estimateRevised: appointment.activeLine.estimate_finish_revised ?? appointment.activeLine.estimate_revised,
                    customerName: appointment.customer, customerPhone: appointment.customerPhone, serviceName: appointment.service,
                  }} />}
                  {appointment.status === 'cancelled' && (
                    <p className="text-xs text-bad mt-1">Cancelled</p>
                  )}
                </div>
              </div>
              <div className="flex items-center gap-2">
                {appointment.status === 'completed' && (
                  <CheckCircle2 className="w-5 h-5 text-ok" />
                )}
                {appointment.status === 'in-progress' && (
                  <>
                    <Clock className="w-5 h-5 text-blue-400 animate-pulse" />
                    {appointment.activeSessionId && (
                      <>
                        <button
                          onClick={() => handleCompleteSession(appointment.activeSessionId)}
                          className="px-3 py-1.5 bg-blue-500 hover:bg-blue-600 text-white text-xs font-medium rounded-lg transition-colors cursor-pointer"
                        >
                          Complete
                        </button>
                        <button
                          onClick={() => handleEndEarlySession(appointment.activeSessionId)}
                          className="px-3 py-1.5 bg-orange-500 hover:bg-orange-600 text-white text-xs font-medium rounded-lg transition-colors cursor-pointer"
                        >
                          End Early
                        </button>
                        <button
                          onClick={() => handleCancelSession(appointment.activeSessionId)}
                          className="px-3 py-1.5 bg-bad/15 hover:bg-bad/25 text-bad text-xs font-medium rounded-lg transition-colors cursor-pointer"
                        >
                          Cancel
                        </button>
                      </>
                    )}
                  </>
                )}
                {appointment.status === 'upcoming' && !appointment.activeSessionId && appointment.nextScheduledId && (
                  <>
                    <button
                      onClick={() => handleStartSession(appointment.nextScheduledId)}
                      disabled={!isAppointmentTimeDue(appointment.date, appointment.time)}
                      className={`px-3 py-1.5 text-xs font-medium rounded-lg transition-colors ${
                        isAppointmentTimeDue(appointment.date, appointment.time)
                          ? 'bg-brand text-on-brand hover:brightness-110 cursor-pointer'
                          : 'bg-panel text-ink-mute border border-edge-soft cursor-not-allowed opacity-50'
                      }`}
                    >
                      Start session
                    </button>
                    <button
                      onClick={() => handleCancelSession(appointment.nextScheduledId)}
                      className="px-3 py-1.5 bg-bad/15 hover:bg-bad/25 text-bad text-xs font-medium rounded-lg transition-colors cursor-pointer"
                    >
                      Cancel
                    </button>
                  </>
                )}
                {appointment.status === 'cancelled' && (
                  <XCircle className="w-5 h-5 text-bad" />
                )}
              </div>
            </motion.div>
          )))}
        </div>
      </motion.div>

      {/* My Availability + Ad-hoc Break */}
      <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
        <motion.div
          initial={{ opacity: 0, y: 10 }}
          animate={{ opacity: 1, y: 0 }}
          transition={{ delay: 0.9 }}
          className="bg-panel border border-edge-soft rounded-2xl overflow-hidden"
        >
          <div className="flex items-center gap-2 p-4 pb-0">
            <Coffee className="w-5 h-5 text-warn" />
            <h3 className="font-semibold text-ink">My Availability</h3>
          </div>
          {specialist?.id ? (
            <BreakWidget
              specialistId={specialist.id}
              providerId={currentWorkplace?.provider_id ?? ''}
              isSpecialistPortal
              initialState={floorState}
              onStateChange={(s) => {
                setFloorState(s);
                queryClient.invalidateQueries({ queryKey: ['specialist-today-bookings'] });
              }}
            />
          ) : (
            <div className="p-4">
              <SpecialistStatusPill state={floorState} />
            </div>
          )}
        </motion.div>

        <motion.div
          initial={{ opacity: 0, y: 10 }}
          animate={{ opacity: 1, y: 0 }}
          transition={{ delay: 1.0 }}
          className="bg-panel border border-edge-soft rounded-2xl p-6"
        >
          <div className="flex items-center gap-2 mb-3">
            {availability.status === 'Open' ? (
              <Sun className="w-5 h-5 text-ok" />
            ) : (
              <Moon className="w-5 h-5 text-ink-soft" />
            )}
            <h3 className="font-semibold text-ink">Availability</h3>
          </div>
          <p className="text-2xl font-bold text-ink">{availability.status}</p>
          <p className="text-sm text-ink-soft">
            {availability.status === 'Open' ? `Open until ${availability.closesAt}` : 'Closed'}
          </p>
        </motion.div>
      </div>
    </div>
  );
}
