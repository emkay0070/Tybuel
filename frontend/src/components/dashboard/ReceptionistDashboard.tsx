'use client';

import { motion } from 'framer-motion';
import { Calendar, Search, Plus, UserCheck, Clock, DollarSign, RotateCcw, X, Users } from 'lucide-react';
import { useQuery } from '@tanstack/react-query';
import { apiClient } from '@/lib/api-client';
import { useRole } from '@/contexts/RoleContext';

interface ReceptionistDashboardProps {
  userName: string;
}

export default function ReceptionistDashboard({ userName }: ReceptionistDashboardProps) {
  const { providerId } = useRole();
  const today = new Date();
  const formattedDate = today.toLocaleDateString('en-US', {
    weekday: 'long',
    day: 'numeric',
    month: 'long'
  });

  // Fetch real data from API
  const { data: bookings = [], isLoading: bookingsLoading } = useQuery({
    queryKey: ['bookings', providerId, 'today'],
    queryFn: () => apiClient.getBookings(),
    enabled: !!providerId,
  });

  const { data: customers = [] } = useQuery({
    queryKey: ['customers', providerId],
    queryFn: () => apiClient.getCustomers({ provider_id: providerId }),
    enabled: !!providerId,
  });

  // Calculate stats from real data
  const todayStats = {
    totalBookings: bookings.length,
    checkedIn: bookings.filter((b: any) => b.status === 'checked_in').length,
    pending: bookings.filter((b: any) => b.status === 'pending').length,
    completed: bookings.filter((b: any) => b.status === 'completed').length,
  };

  const quickActions = [
    { icon: Calendar, label: "Today's Calendar", color: 'from-brand to-brand-2' },
    { icon: Search, label: 'Search Customer', color: 'from-brand-2 to-brand' },
    { icon: Plus, label: 'New Booking', color: 'from-ok to-ok/80' },
    { icon: UserCheck, label: 'Walk-in', color: 'from-accent-gold to-accent-gold-2' },
    { icon: Clock, label: 'Check-in', color: 'from-brand to-brand-2' },
    { icon: DollarSign, label: 'Payments', color: 'from-ok to-brand' },
    { icon: RotateCcw, label: 'Reschedule', color: 'from-warn to-accent-gold-2' },
    { icon: X, label: 'Cancel', color: 'from-bad to-bad/80' },
  ];

  // Transform bookings to upcoming format
  const upcomingBookings = bookings
    .filter((b: any) => ['pending', 'checked_in'].includes(b.status))
    .slice(0, 4)
    .map((b: any) => ({
      time: b.date ? new Date(b.date).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) : '00:00',
      name: b.customer?.name || 'Unknown',
      service: b.service?.name || 'Service',
      phone: b.customer?.phone || '',
      status: b.status,
    }));

  // Transform bookings to recent check-ins
  const recentCheckIns = bookings
    .filter((b: any) => b.status === 'checked_in')
    .slice(0, 3)
    .map((b: any) => ({
      name: b.customer?.name || 'Unknown',
      time: b.date ? new Date(b.date).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) : '00:00',
      service: b.service?.name || 'Service',
    }));

  const getStatusColor = (status: string) => {
    switch (status) {
      case 'checked_in': return 'bg-ok';
      case 'pending': return 'bg-warn';
      case 'completed': return 'bg-brand';
      default: return 'bg-ink-mute';
    }
  };

  const getStatusText = (status: string) => {
    switch (status) {
      case 'checked_in': return 'Checked In';
      case 'pending': return 'Pending';
      case 'completed': return 'Completed';
      default: return 'Unknown';
    }
  };

  return (
    <div className="space-y-6">
      {/* Header */}
      <motion.div
        initial={{ opacity: 0, y: -10 }}
        animate={{ opacity: 1, y: 0 }}
        className="flex items-center justify-between"
      >
        <div>
          <h1 className="font-display text-2xl font-bold text-ink">Receptionist Dashboard</h1>
          <p className="text-ink-soft mt-1">{formattedDate}</p>
        </div>
      </motion.div>

      {/* Today's Stats */}
      <div className="grid grid-cols-2 md:grid-cols-4 gap-4">
        {[
          { label: 'Total Bookings', value: todayStats.totalBookings, icon: Calendar, color: 'text-brand', bg: 'from-brand/20 to-brand/5' },
          { label: 'Checked In', value: todayStats.checkedIn, icon: UserCheck, color: 'text-ok', bg: 'from-ok/20 to-ok/5' },
          { label: 'Pending', value: todayStats.pending, icon: Clock, color: 'text-warn', bg: 'from-warn/20 to-warn/5' },
          { label: 'Completed', value: todayStats.completed, icon: Users, color: 'text-brand-2', bg: 'from-brand-2/20 to-brand-2/5' },
        ].map((stat, index) => (
          <motion.div
            key={stat.label}
            initial={{ opacity: 0, y: 10 }}
            animate={{ opacity: 1, y: 0 }}
            transition={{ delay: index * 0.1 }}
            className="bg-panel border border-edge-soft rounded-2xl p-4 backdrop-blur-2xl"
          >
            <div className="flex items-center gap-3">
              <div className={`p-2 rounded-xl bg-gradient-to-br ${stat.bg}`}>
                <stat.icon className={`w-5 h-5 ${stat.color}`} />
              </div>
              <div>
                <p className="text-ink-soft text-xs">{stat.label}</p>
                <p className="font-display text-xl font-bold text-ink">{stat.value}</p>
              </div>
            </div>
          </motion.div>
        ))}
      </div>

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
              <span className="text-ink font-medium text-sm text-center">{action.label}</span>
            </button>
          ))}
        </div>
      </motion.div>

      <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
        {/* Upcoming Bookings */}
        <motion.div
          initial={{ opacity: 0, x: -10 }}
          animate={{ opacity: 1, x: 0 }}
          className="bg-panel border border-edge-soft rounded-2xl p-6 backdrop-blur-2xl"
        >
          <h2 className="font-display text-lg font-semibold text-ink mb-4">Upcoming Bookings</h2>
          
          <div className="space-y-3">
            {upcomingBookings.map((booking: any) => (
              <div key={booking.time} className="flex items-center gap-4 p-4 rounded-xl bg-panel-2 border border-edge">
                <div className="flex flex-col items-center min-w-[60px]">
                  <span className="text-ink font-semibold">{booking.time}</span>
                  <div className={`w-2 h-2 rounded-full mt-1 ${getStatusColor(booking.status)}`} />
                </div>
                <div className="flex-1">
                  <p className="text-ink font-medium">{booking.name}</p>
                  <p className="text-ink-soft text-sm">{booking.service}</p>
                  <p className="text-ink-mute text-xs mt-1">{booking.phone}</p>
                </div>
                <div className="text-right">
                  <span className={`text-xs px-2 py-1 rounded-full ${
                    booking.status === 'checked_in' ? 'bg-ok/20 text-ok' :
                    'bg-warn/20 text-warn'
                  }`}>
                    {getStatusText(booking.status)}
                  </span>
                </div>
              </div>
            ))}
          </div>
        </motion.div>

        {/* Recent Check-ins */}
        <motion.div
          initial={{ opacity: 0, x: 10 }}
          animate={{ opacity: 1, x: 0 }}
          className="bg-panel border border-edge-soft rounded-2xl p-6 backdrop-blur-2xl"
        >
          <h2 className="font-display text-lg font-semibold text-ink mb-4 flex items-center gap-2">
            <UserCheck className="w-5 h-5 text-brand" />
            Recent Check-ins
          </h2>
          
          <div className="space-y-3">
            {recentCheckIns.map((checkIn: any, index: number) => (
              <div key={index} className="flex items-center gap-4 p-4 rounded-xl bg-panel-2 border border-edge">
                <div className="w-10 h-10 rounded-full bg-gradient-to-br from-brand to-brand-2 flex items-center justify-center">
                  <Users className="w-5 h-5 text-on-brand" />
                </div>
                <div className="flex-1">
                  <p className="text-ink font-medium">{checkIn.name}</p>
                  <p className="text-ink-soft text-sm">{checkIn.service}</p>
                </div>
                <div className="text-right">
                  <p className="text-ink-soft text-sm">{checkIn.time}</p>
                </div>
              </div>
            ))}
          </div>
        </motion.div>
      </div>

      {/* Search Customer Section */}
      <motion.div
        initial={{ opacity: 0, y: 10 }}
        animate={{ opacity: 1, y: 0 }}
        className="bg-panel border border-edge-soft rounded-2xl p-6 backdrop-blur-2xl"
      >
        <h2 className="font-display text-lg font-semibold text-ink mb-4">Search Customer</h2>
        
        <div className="relative">
          <Search className="w-5 h-5 text-ink-mute absolute left-4 top-1/2 -translate-y-1/2" />
          <input
            type="text"
            placeholder="Search by name or phone number..."
            className="w-full pl-12 pr-4 py-3 bg-panel-2 border border-edge rounded-xl text-ink placeholder:text-ink-mute focus:outline-none focus:border-brand transition-colors"
          />
        </div>
      </motion.div>
    </div>
  );
}
