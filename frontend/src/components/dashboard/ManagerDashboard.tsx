'use client';

import { motion } from 'framer-motion';
import { Users, Clock, UserPlus, Calendar, ArrowRight, CheckCircle, AlertCircle, Plus, RotateCcw, X, UserCheck } from 'lucide-react';
import { useQuery } from '@tanstack/react-query';
import { apiClient } from '@/lib/api-client';
import { useRole } from '@/contexts/RoleContext';

interface ManagerDashboardProps {
  userName: string;
}

export default function ManagerDashboard({ userName }: ManagerDashboardProps) {
  const { providerId } = useRole();
  const today = new Date();
  const formattedDate = today.toLocaleDateString('en-US', {
    weekday: 'long',
    day: 'numeric',
    month: 'long'
  });

  // Fetch real data from API
  const { data: bookings = [] } = useQuery({
    queryKey: ['bookings', providerId, 'today'],
    queryFn: () => apiClient.getBookings(),
    enabled: !!providerId,
  });

  const { data: staff = [] } = useQuery({
    queryKey: ['staff', providerId],
    queryFn: () => apiClient.getStaff({ provider_id: providerId }),
    enabled: !!providerId,
  });

  // Calculate stats from real data
  const queueStats = {
    waiting: bookings.filter((b: any) => b.status === 'pending').length,
    inProgress: bookings.filter((b: any) => b.status === 'in_service').length,
    completed: bookings.filter((b: any) => b.status === 'completed').length,
  };

  const staffAvailability = staff.map((s: any) => ({
    name: s.name,
    status: s.status || 'available',
  }));

  const upcomingAppointments = bookings
    .filter((b: any) => ['pending', 'confirmed'].includes(b.status))
    .slice(0, 3)
    .map((b: any) => ({
      time: b.date ? new Date(b.date).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) : '00:00',
      name: b.customer?.name || 'Unknown',
      service: b.service?.name || 'Service',
    }));

  const walkIns = {
    waiting: bookings.filter((b: any) => b.status === 'walk_in').length,
    averageWait: 0, // Would need timestamp data to calculate
  };

  const recentActivity = bookings
    .slice(0, 3)
    .map((b: any) => ({
      action: `${b.specialist?.name || b.staff?.name || 'Staff'} ${b.status === 'completed' ? 'finished' : 'started'} ${b.service?.name || 'service'}`,
      time: b.date ? new Date(b.date).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) : '00:00',
    }));

  const quickActions = [
    { icon: Plus, label: 'New Booking', color: 'from-brand to-brand-2' },
    { icon: UserPlus, label: 'Walk-In', color: 'from-ok to-ok/80' },
    { icon: RotateCcw, label: 'Reschedule', color: 'from-warn to-accent-gold-2' },
    { icon: X, label: 'Cancel', color: 'from-bad to-bad/80' },
    { icon: UserCheck, label: 'Assign Staff', color: 'from-brand-2 to-brand' },
  ];

  const getStatusColor = (status: string) => {
    switch (status) {
      case 'available': return 'bg-ok';
      case 'busy': return 'bg-bad';
      case 'lunch': return 'bg-warn';
      default: return 'bg-ink-mute';
    }
  };

  const getStatusText = (status: string) => {
    switch (status) {
      case 'available': return 'Available';
      case 'busy': return 'Busy';
      case 'lunch': return 'Lunch';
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
          <h1 className="font-display text-2xl font-bold text-ink">Manager Dashboard</h1>
          <p className="text-ink-soft mt-1">{formattedDate}</p>
        </div>
      </motion.div>

      {/* Today's Queue */}
      <div className="grid grid-cols-3 gap-4">
        {[
          { label: 'Waiting', value: queueStats.waiting, icon: Clock, color: 'text-warn', bg: 'from-warn/20 to-warn/5' },
          { label: 'In Progress', value: queueStats.inProgress, icon: AlertCircle, color: 'text-brand', bg: 'from-brand/20 to-brand/5' },
          { label: 'Completed', value: queueStats.completed, icon: CheckCircle, color: 'text-ok', bg: 'from-ok/20 to-ok/5' },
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
                <p className="font-display text-2xl font-bold text-ink">{stat.value}</p>
              </div>
            </div>
          </motion.div>
        ))}
      </div>

      <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
        {/* Staff Availability */}
        <motion.div
          initial={{ opacity: 0, x: -10 }}
          animate={{ opacity: 1, x: 0 }}
          className="bg-panel border border-edge-soft rounded-2xl p-6 backdrop-blur-2xl"
        >
          <h2 className="font-display text-lg font-semibold text-ink mb-4">Staff Availability</h2>
          
          <div className="space-y-3">
            {staffAvailability.map((staff: any) => (
              <div key={staff.name} className="flex items-center justify-between p-3 rounded-xl bg-panel-2 border border-edge">
                <div className="flex items-center gap-3">
                  <div className="w-10 h-10 rounded-full bg-gradient-to-br from-brand/20 to-brand-2/5 border border-brand/20 flex items-center justify-center">
                    <Users className="w-5 h-5 text-brand" />
                  </div>
                  <p className="text-ink font-medium">{staff.name}</p>
                </div>
                <div className="flex items-center gap-2">
                  <div className={`w-2 h-2 rounded-full ${getStatusColor(staff.status)}`} />
                  <span className="text-ink-soft text-sm">{getStatusText(staff.status)}</span>
                </div>
              </div>
            ))}
          </div>
        </motion.div>

        {/* Walk-ins */}
        <motion.div
          initial={{ opacity: 0, x: 10 }}
          animate={{ opacity: 1, x: 0 }}
          className="bg-panel border border-edge-soft rounded-2xl p-6 backdrop-blur-2xl"
        >
          <h2 className="font-display text-lg font-semibold text-ink mb-4 flex items-center gap-2">
            <UserPlus className="w-5 h-5 text-brand" />
            Walk-ins
          </h2>
          
          <div className="grid grid-cols-2 gap-4">
            <div className="p-4 rounded-xl bg-panel-2 border border-edge">
              <p className="text-ink-soft text-sm">Waiting</p>
              <p className="font-display text-3xl font-bold text-ink mt-1">{walkIns.waiting}</p>
            </div>
            <div className="p-4 rounded-xl bg-panel-2 border border-edge">
              <p className="text-ink-soft text-sm">Average Wait</p>
              <p className="font-display text-3xl font-bold text-ink mt-1">{walkIns.averageWait} min</p>
            </div>
          </div>
        </motion.div>
      </div>

      {/* Upcoming Appointments */}
      <motion.div
        initial={{ opacity: 0, y: 10 }}
        animate={{ opacity: 1, y: 0 }}
        className="bg-panel border border-edge-soft rounded-2xl p-6 backdrop-blur-2xl"
      >
        <h2 className="font-display text-lg font-semibold text-ink mb-4">Upcoming Appointments</h2>
        
        <div className="space-y-3">
          {upcomingAppointments.map((appointment: any) => (
            <div key={appointment.time} className="flex items-center gap-4 p-4 rounded-xl bg-panel-2 border border-edge">
              <div className="flex flex-col items-center min-w-[60px]">
                <span className="text-ink font-semibold">{appointment.time}</span>
              </div>
              <div className="w-10 h-10 rounded-full bg-gradient-to-br from-brand to-brand-2 flex items-center justify-center">
                <Users className="w-5 h-5 text-on-brand" />
              </div>
              <div className="flex-1">
                <p className="text-ink font-medium">{appointment.name}</p>
                <p className="text-ink-soft text-sm">{appointment.service}</p>
              </div>
              <ArrowRight className="w-5 h-5 text-ink-soft" />
            </div>
          ))}
        </div>
      </motion.div>

      <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
        {/* Recent Activity */}
        <motion.div
          initial={{ opacity: 0, y: 10 }}
          animate={{ opacity: 1, y: 0 }}
          className="bg-panel border border-edge-soft rounded-2xl p-6 backdrop-blur-2xl"
        >
          <h2 className="font-display text-lg font-semibold text-ink mb-4">Recent Activity</h2>
          
          <div className="space-y-3">
            {recentActivity.map((activity: any, index: number) => (
              <div key={index} className="flex items-center gap-3 p-3 rounded-xl bg-panel-2 border border-edge">
                <div className="w-2 h-2 rounded-full bg-brand" />
                <div className="flex-1">
                  <p className="text-ink text-sm">{activity.action}</p>
                  <p className="text-ink-soft text-xs">{activity.time}</p>
                </div>
              </div>
            ))}
          </div>
        </motion.div>

        {/* Quick Actions */}
        <motion.div
          initial={{ opacity: 0, y: 10 }}
          animate={{ opacity: 1, y: 0 }}
          className="bg-panel border border-edge-soft rounded-2xl p-6 backdrop-blur-2xl"
        >
          <h2 className="font-display text-lg font-semibold text-ink mb-4">Quick Actions</h2>
          
          <div className="grid grid-cols-2 gap-3">
            {quickActions.map((action) => (
              <button
                key={action.label}
                className="flex items-center gap-3 p-4 rounded-xl bg-panel-2 border border-edge-soft hover:border-brand/45 transition-all group cursor-pointer"
              >
                <div className={`p-2 rounded-lg bg-gradient-to-br ${action.color}`}>
                  <action.icon className="w-4 h-4 text-on-brand" />
                </div>
                <span className="text-ink font-medium text-sm">{action.label}</span>
              </button>
            ))}
          </div>
        </motion.div>
      </div>
    </div>
  );
}
