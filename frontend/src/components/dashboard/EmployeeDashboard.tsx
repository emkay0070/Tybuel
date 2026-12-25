'use client';

import { motion } from 'framer-motion';
import { Play, CheckCircle, MessageSquare, DollarSign, Users, Star, Clock, Coffee } from 'lucide-react';
import { useQuery } from '@tanstack/react-query';
import { apiClient } from '@/lib/api-client';
import { useRole } from '@/contexts/RoleContext';

interface EmployeeDashboardProps {
  userName: string;
}

export default function EmployeeDashboard({ userName }: EmployeeDashboardProps) {
  const { providerId, user } = useRole();
  const today = new Date();
  const formattedDate = today.toLocaleDateString('en-US', {
    weekday: 'long',
    day: 'numeric',
    month: 'long'
  });

  const greeting = today.getHours() < 12 ? 'Good Morning' : today.getHours() < 18 ? 'Good Afternoon' : 'Good Evening';

  // Get current staff member by matching user_id
  // This must be computed before the early return to maintain hooks order
  const { data: staff = [], isLoading: staffLoading, isError: staffError, refetch: refetchStaff } = useQuery({
    queryKey: ['staff', providerId],
    queryFn: () => apiClient.getStaff({ provider_id: providerId }),
    enabled: !!providerId,
  });

  const currentStaff = staff.find((member: any) => member.user_id === user?.id);

  // Fetch real data from API - server-side filters by staff_id
  // This hook must be called before the early return to maintain hooks order
  const { data: bookings = [] } = useQuery({
    queryKey: ['bookings', providerId, 'today', currentStaff?.id],
    queryFn: () => apiClient.getBookings({ staff_id: currentStaff?.id }),
    enabled: !!providerId && !!currentStaff,
  });

  // Loading, authorization/loading failure and a genuinely missing workforce
  // relationship are three different states — never present one as another.
  if (staffLoading) {
    return (
      <div className="flex items-center justify-center h-full" role="status">
        <p className="text-ink-soft">Loading your workspace…</p>
      </div>
    );
  }

  if (staffError) {
    return (
      <div className="flex flex-col items-center justify-center h-full gap-3" role="alert">
        <p className="text-ink-soft">Your team directory could not be loaded right now.</p>
        <button className="underline text-brand-ink text-sm" onClick={() => refetchStaff()}>Retry</button>
      </div>
    );
  }

  // If no matching staff found, show empty state
  if (!currentStaff) {
    return (
      <div className="flex items-center justify-center h-full">
        <p className="text-ink-soft">No staff profile found for your account.</p>
      </div>
    );
  }

  // Bookings are already filtered by staff_id on the server
  const staffBookings = bookings;

  // Get next client
  const nextBooking = staffBookings.find((b: any) => ['pending', 'confirmed'].includes(b.status));
  const nextClient = nextBooking ? {
    name: nextBooking.customer?.name || 'Unknown',
    time: nextBooking.date ? new Date(nextBooking.date).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) : '00:00',
    service: nextBooking.service?.name || 'Service',
    duration: `${nextBooking.service?.duration || 30} min`,
    paid: nextBooking.payment_status === 'paid',
  } : null;

  // Transform bookings to timeline format
  const todayTimeline = staffBookings
    .map((b: any) => ({
      time: b.date ? new Date(b.date).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) : '00:00',
      service: b.service?.name || 'Service',
      status: b.status === 'completed' ? 'completed' : ['pending', 'confirmed'].includes(b.status) ? 'upcoming' : 'break',
    }))
    .sort((a: any, b: any) => a.time.localeCompare(b.time));

  const customerNotes: any[] = []; // Would need customer notes API

  // Calculate performance from real data
  const performance = {
    earnings: staffBookings.reduce((sum: number, b: any) => sum + (b.service?.price || 0), 0),
    customers: staffBookings.length,
    rating: currentStaff?.rating || 4.5,
  };

  const quickActions = [
    { icon: Play, label: 'Start Service', color: 'from-ok to-ok/80' },
    { icon: CheckCircle, label: 'Finish Service', color: 'from-brand to-brand-2' },
    { icon: MessageSquare, label: 'Add Note', color: 'from-brand-2 to-brand' },
    { icon: DollarSign, label: 'Sell Product', color: 'from-accent-gold to-accent-gold-2' },
  ];

  const getStatusColor = (status: string) => {
    switch (status) {
      case 'completed': return 'bg-ok';
      case 'upcoming': return 'bg-brand';
      case 'break': return 'bg-warn';
      default: return 'bg-ink-mute';
    }
  };

  return (
    <div className="space-y-6">
      {/* Greeting */}
      <motion.div
        initial={{ opacity: 0, y: -10 }}
        animate={{ opacity: 1, y: 0 }}
        className="bg-gradient-to-r from-brand/15 to-brand-2/5 border border-brand/25 rounded-2xl p-6"
      >
        <h1 className="font-display text-2xl font-bold text-ink">
          {greeting}, {userName}
        </h1>
        <p className="text-ink-soft mt-1">You have {performance.customers} appointments today.</p>
      </motion.div>

      {/* Next Client - Big Card */}
      {nextClient ? (
        <motion.div
          initial={{ opacity: 0, y: 10 }}
          animate={{ opacity: 1, y: 0 }}
          className="bg-gradient-to-br from-brand/15 to-brand-2/5 border-2 border-brand/30 rounded-2xl p-6"
        >
          <div className="flex items-center gap-2 mb-4">
            <Clock className="w-5 h-5 text-brand-ink" />
            <h2 className="font-display text-lg font-semibold text-ink">Next Client</h2>
          </div>
          
          <div className="flex items-start gap-6">
            <div className="w-20 h-20 rounded-2xl bg-gradient-to-br from-brand to-brand-2 flex items-center justify-center flex-shrink-0 shadow-lg shadow-brand/20">
              <span className="font-display text-3xl font-bold text-on-brand">{nextClient.name[0]}</span>
            </div>
            
            <div className="flex-1">
              <h3 className="font-display text-2xl font-bold text-ink">{nextClient.name}</h3>
              <div className="flex items-center gap-4 mt-2">
                <div className="flex items-center gap-2">
                  <Clock className="w-4 h-4 text-ink-soft" />
                  <span className="text-ink-soft">{nextClient.time}</span>
                </div>
                <div className="flex items-center gap-2">
                  <span className="text-ink-soft">{nextClient.duration}</span>
                </div>
                {nextClient.paid && (
                  <div className="flex items-center gap-2">
                    <CheckCircle className="w-4 h-4 text-ok" />
                    <span className="text-ok text-sm">Paid</span>
                  </div>
                )}
              </div>
              <p className="text-ink font-medium mt-2">{nextClient.service}</p>
            </div>
          </div>
        </motion.div>
      ) : (
        <motion.div
          initial={{ opacity: 0, y: 10 }}
          animate={{ opacity: 1, y: 0 }}
          className="relative overflow-hidden border-2 border-brand/15 rounded-2xl p-8 flex flex-col items-center justify-center text-center min-h-[220px]"
        >
          <div className="absolute inset-0 z-0">
            <img src="/images/salon_empty_chair.png" alt="Empty Chair" className="w-full h-full object-cover opacity-20" />
            <div className="absolute inset-0 bg-gradient-to-t from-panel via-panel/80 to-transparent"></div>
          </div>
          <div className="relative z-10">
            <div className="w-16 h-16 mx-auto rounded-full bg-panel border border-edge-soft flex items-center justify-center mb-4">
              <Clock className="w-8 h-8 text-brand-ink" />
            </div>
            <h2 className="font-display text-xl font-semibold text-ink mb-2">No upcoming appointments</h2>
            <p className="text-ink-soft">Time to rest, organize, or catch up on training.</p>
          </div>
        </motion.div>
      )}

      <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
        {/* Today's Timeline */}
        <motion.div
          initial={{ opacity: 0, x: -10 }}
          animate={{ opacity: 1, x: 0 }}
          className="bg-panel border border-edge-soft rounded-2xl p-6 backdrop-blur-2xl"
        >
          <h2 className="font-display text-lg font-semibold text-ink mb-4">Today's Timeline</h2>
          
          <div className="space-y-4">
            {todayTimeline.map((item: any, index: number) => (
              <div key={index} className="flex items-start gap-4">
                <div className="flex flex-col items-center">
                  <div className={`w-3 h-3 rounded-full ${getStatusColor(item.status)}`} />
                  {index < todayTimeline.length - 1 && (
                    <div className="w-0.5 h-12 bg-edge mt-2" />
                  )}
                </div>
                <div className="flex-1 pb-4">
                  <p className="text-ink font-medium">{item.time}</p>
                  <p className="text-ink-soft text-sm mt-1">{item.service}</p>
                  {item.status === 'break' && (
                    <div className="flex items-center gap-2 mt-2">
                      <Coffee className="w-3 h-3 text-warn" />
                      <span className="text-warn text-xs">Break Time</span>
                    </div>
                  )}
                </div>
              </div>
            ))}
          </div>
        </motion.div>

        {/* Customer Notes */}
        <motion.div
          initial={{ opacity: 0, x: 10 }}
          animate={{ opacity: 1, x: 0 }}
          className="bg-panel border border-edge-soft rounded-2xl p-6 backdrop-blur-2xl"
        >
          <h2 className="font-display text-lg font-semibold text-ink mb-4 flex items-center gap-2">
            <MessageSquare className="w-5 h-5 text-brand-ink" />
            Customer Notes
          </h2>
          
          <div className="space-y-3">
            {customerNotes.map((note, index) => (
              <div key={index} className="p-4 rounded-xl bg-panel-2 border border-edge">
                <p className="text-ink font-medium mb-2">{note.customer}</p>
                <p className="text-ink-soft text-sm">{note.notes}</p>
              </div>
            ))}
          </div>
          
          <div className="mt-4 p-4 rounded-xl bg-brand/10 border border-brand/25">
            <p className="text-brand-ink text-sm">
              Adding notes helps clients feel remembered and elevates their experience.
            </p>
          </div>
        </motion.div>
      </div>

      {/* Performance */}
      <motion.div
        initial={{ opacity: 0, y: 10 }}
        animate={{ opacity: 1, y: 0 }}
        className="bg-panel border border-edge-soft rounded-2xl p-6 backdrop-blur-2xl"
      >
        <h2 className="font-display text-lg font-semibold text-ink mb-4">Today's Performance</h2>
        
        <div className="grid grid-cols-3 gap-4">
          <div className="p-4 rounded-xl bg-panel-2 border border-edge">
            <div className="flex items-center gap-2 mb-2">
              <DollarSign className="w-4 h-4 text-brand-ink" />
              <p className="text-ink-soft text-sm">Earnings</p>
            </div>
            <p className="font-display text-2xl font-bold text-ink">UGX {performance.earnings.toLocaleString('en-UG', { minimumFractionDigits: 0, maximumFractionDigits: 0 })}</p>
          </div>
          
          <div className="p-4 rounded-xl bg-panel-2 border border-edge">
            <div className="flex items-center gap-2 mb-2">
              <Users className="w-4 h-4 text-brand-ink" />
              <p className="text-ink-soft text-sm">Customers</p>
            </div>
            <p className="font-display text-2xl font-bold text-ink">{performance.customers}</p>
          </div>
          
          <div className="p-4 rounded-xl bg-panel-2 border border-edge">
            <div className="flex items-center gap-2 mb-2">
              <Star className="w-4 h-4 text-accent-gold" />
              <p className="text-ink-soft text-sm">Rating</p>
            </div>
            <p className="font-display text-2xl font-bold text-ink">{performance.rating}</p>
          </div>
        </div>
      </motion.div>

      {/* Quick Actions */}
      <motion.div
        initial={{ opacity: 0, y: 10 }}
        animate={{ opacity: 1, y: 0 }}
        className="bg-panel border border-edge-soft rounded-2xl p-6 backdrop-blur-2xl"
      >
        <h2 className="font-display text-lg font-semibold text-ink mb-4">Quick Actions</h2>
        
        <div className="grid grid-cols-2 md:grid-cols-4 gap-4">
          {quickActions.map((action) => (
            <button
              key={action.label}
              className="flex flex-col items-center gap-3 p-4 rounded-xl bg-panel-2 border border-edge-soft hover:border-brand/45 transition-all group cursor-pointer"
            >
              <div className={`p-3 rounded-xl bg-gradient-to-br ${action.color}`}>
                <action.icon className="w-5 h-5 text-on-brand" />
              </div>
              <span className="text-ink font-medium text-sm">{action.label}</span>
            </button>
          ))}
        </div>
      </motion.div>
    </div>
  );
}
