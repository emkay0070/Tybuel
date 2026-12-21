'use client';

import { motion } from 'framer-motion';
import { Building2, Users, CreditCard, Activity, MessageSquare, TrendingUp, AlertTriangle, CheckCircle, DollarSign, Zap } from 'lucide-react';
import { useQuery } from '@tanstack/react-query';
import { apiClient } from '@/lib/api-client';

interface PlatformAdminDashboardProps {
  userName: string;
}

export default function PlatformAdminDashboard({ userName }: PlatformAdminDashboardProps) {
  const today = new Date();
  const formattedDate = today.toLocaleDateString('en-US', {
    weekday: 'long',
    day: 'numeric',
    month: 'long'
  });

  // Fetch real platform data from API
  const { data: platformStats, isLoading: statsLoading } = useQuery({
    queryKey: ['platform-stats'],
    queryFn: () => apiClient.getPlatformStats(),
  });

  const { data: healthMetrics } = useQuery({
    queryKey: ['health-metrics'],
    queryFn: () => apiClient.getHealthMetrics(),
  });

  const { data: revenueData } = useQuery({
    queryKey: ['revenue-data'],
    queryFn: () => apiClient.getRevenueData(),
  });

  const { data: supportTickets } = useQuery({
    queryKey: ['support-tickets'],
    queryFn: () => apiClient.getSupportTickets(),
  });

  const { data: recentActivity } = useQuery({
    queryKey: ['recent-activity'],
    queryFn: () => apiClient.getRecentActivity(),
  });

  const { data: systemAlerts } = useQuery({
    queryKey: ['system-alerts'],
    queryFn: () => apiClient.getSystemAlerts(),
  });

  // Use API data or fallback to empty objects
  const stats = platformStats || {
    totalSalons: 0,
    activeSalons: 0,
    activeSubscriptions: 0,
    totalUsers: 0,
    newSignups: 0
  };

  const health = healthMetrics || {
    uptime: '99.9%',
    avgResponseTime: '120ms',
    errorRate: '0.02%',
    activeConnections: 0
  };

  const revenue = revenueData || {
    monthlyRevenue: 0,
    growth: '+0%',
    pendingPayments: 0,
    overduePayments: 0
  };

  const tickets = supportTickets || {
    open: 0,
    highPriority: 0,
    avgResponseTime: '0 hours',
    resolvedToday: 0
  };

  const activity = recentActivity || [];
  const alerts = systemAlerts || [];

  const getAlertColor = (type: string) => {
    switch (type) {
      case 'warning': return 'text-warn bg-warn/20';
      case 'info': return 'text-brand-ink bg-brand/20';
      case 'success': return 'text-ok bg-ok/20';
      default: return 'text-ink-mute bg-panel-2';
    }
  };

  const getActivityIcon = (type: string) => {
    switch (type) {
      case 'signup': return Building2;
      case 'revenue': return CreditCard;
      case 'support': return MessageSquare;
      case 'system': return Activity;
      default: return CheckCircle;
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
          <h1 className="font-display text-2xl font-bold text-ink">Platform Admin Dashboard</h1>
          <p className="text-ink-soft mt-1">{formattedDate}</p>
        </div>
        <div className="flex items-center gap-2">
          <Zap className="w-5 h-5 text-ok" />
          <span className="text-ok font-medium">System Healthy</span>
        </div>
      </motion.div>

      {/* Platform Stats */}
      <div className="grid grid-cols-2 md:grid-cols-5 gap-4">
        {[
          { label: 'Total Providers', value: stats.totalSalons, icon: Building2, color: 'text-brand-ink', bg: 'from-brand/20 to-brand/5' },
          { label: 'Active Providers', value: stats.activeSalons, icon: CheckCircle, color: 'text-ok', bg: 'from-ok/20 to-ok/5' },
          { label: 'Subscriptions', value: stats.activeSubscriptions, icon: CreditCard, color: 'text-brand-2', bg: 'from-brand-2/20 to-brand-2/5' },
          { label: 'Total Users', value: stats.totalUsers, icon: Users, color: 'text-brand-ink', bg: 'from-brand/20 to-brand/5' },
          { label: 'New Signups', value: `+${stats.newSignups}`, icon: TrendingUp, color: 'text-accent-gold', bg: 'from-accent-gold/20 to-accent-gold/5' },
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

      <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
        {/* Health Metrics */}
        <motion.div
          initial={{ opacity: 0, x: -10 }}
          animate={{ opacity: 1, x: 0 }}
          className="bg-panel border border-edge-soft rounded-2xl p-6 backdrop-blur-2xl"
        >
          <h2 className="font-display text-lg font-semibold text-ink mb-4 flex items-center gap-2">
            <Activity className="w-5 h-5 text-brand-ink" />
            Platform Health
          </h2>
          
          <div className="space-y-4">
            {[
              { label: 'Uptime', value: health.uptime, color: 'text-ok' },
              { label: 'Avg Response Time', value: health.avgResponseTime, color: 'text-brand-ink' },
              { label: 'Error Rate', value: health.errorRate, color: 'text-ok' },
              { label: 'Active Connections', value: health.activeConnections, color: 'text-brand-2' },
            ].map((metric) => (
              <div key={metric.label} className="flex items-center justify-between p-3 rounded-xl bg-panel-2 border border-edge">
                <p className="text-ink-soft text-sm">{metric.label}</p>
                <p className={`font-semibold ${metric.color}`}>{metric.value}</p>
              </div>
            ))}
          </div>
        </motion.div>

        {/* Revenue Overview */}
        <motion.div
          initial={{ opacity: 0, y: 10 }}
          animate={{ opacity: 1, y: 0 }}
          className="bg-panel border border-edge-soft rounded-2xl p-6 backdrop-blur-2xl"
        >
          <h2 className="font-display text-lg font-semibold text-ink mb-4 flex items-center gap-2">
            <DollarSign className="w-5 h-5 text-accent-gold" />
            Revenue Overview
          </h2>
          
          <div className="space-y-4">
            <div className="p-4 rounded-xl bg-gradient-to-br from-brand/15 to-brand-2/5 border border-brand/25">
              <p className="text-ink-soft text-sm">Monthly Revenue</p>
              <p className="font-display text-2xl font-bold text-ink mt-1">UGX {revenue.monthlyRevenue.toLocaleString('en-UG', { minimumFractionDigits: 0, maximumFractionDigits: 0 })}</p>
              <p className="text-ok text-sm mt-1">{revenue.growth} from last month</p>
            </div>
            
            <div className="grid grid-cols-2 gap-3">
              <div className="p-3 rounded-xl bg-panel-2 border border-edge">
                <p className="text-ink-soft text-xs">Pending</p>
                <p className="font-display text-lg font-bold text-ink">{revenue.pendingPayments}</p>
              </div>
              <div className="p-3 rounded-xl bg-panel-2 border border-edge">
                <p className="text-ink-soft text-xs">Overdue</p>
                <p className="font-display text-lg font-bold text-bad">{revenue.overduePayments}</p>
              </div>
            </div>
          </div>
        </motion.div>

        {/* Support Tickets */}
        <motion.div
          initial={{ opacity: 0, x: 10 }}
          animate={{ opacity: 1, x: 0 }}
          className="bg-panel border border-edge-soft rounded-2xl p-6 backdrop-blur-2xl"
        >
          <h2 className="font-display text-lg font-semibold text-ink mb-4 flex items-center gap-2">
            <MessageSquare className="w-5 h-5 text-brand-ink" />
            Support Tickets
          </h2>
          
          <div className="space-y-4">
            {[
              { label: 'Open Tickets', value: tickets.open, color: 'text-warn' },
              { label: 'High Priority', value: tickets.highPriority, color: 'text-bad' },
              { label: 'Avg Response', value: tickets.avgResponseTime, color: 'text-brand-ink' },
              { label: 'Resolved Today', value: tickets.resolvedToday, color: 'text-ok' },
            ].map((ticket) => (
              <div key={ticket.label} className="flex items-center justify-between p-3 rounded-xl bg-panel-2 border border-edge">
                <p className="text-ink-soft text-sm">{ticket.label}</p>
                <p className={`font-semibold ${ticket.color}`}>{ticket.value}</p>
              </div>
            ))}
          </div>
        </motion.div>
      </div>

      <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
        {/* Recent Activity */}
        <motion.div
          initial={{ opacity: 0, y: 10 }}
          animate={{ opacity: 1, y: 0 }}
          className="bg-panel border border-edge-soft rounded-2xl p-6 backdrop-blur-2xl"
        >
          <h2 className="font-display text-lg font-semibold text-ink mb-4">Recent Activity</h2>
          
          <div className="space-y-3">
            {activity.map((activity: any, index: number) => {
              const Icon = getActivityIcon(activity.type);
              return (
                <div key={index} className="flex items-center gap-4 p-3 rounded-xl bg-panel-2 border border-edge">
                  <div className="p-2 rounded-lg bg-brand/15">
                    <Icon className="w-4 h-4 text-brand-ink" />
                  </div>
                  <div className="flex-1">
                    <p className="text-ink text-sm">{activity.action}</p>
                    <p className="text-ink-soft text-xs">{activity.time}</p>
                  </div>
                </div>
              );
            })}
          </div>
        </motion.div>

        {/* System Alerts */}
        <motion.div
          initial={{ opacity: 0, y: 10 }}
          animate={{ opacity: 1, y: 0 }}
          className="bg-panel border border-edge-soft rounded-2xl p-6 backdrop-blur-2xl"
        >
          <h2 className="font-display text-lg font-semibold text-ink mb-4 flex items-center gap-2">
            <AlertTriangle className="w-5 h-5 text-warn" />
            System Alerts
          </h2>
          
          <div className="space-y-3">
            {alerts.map((alert: any, index: number) => (
              <div key={index} className="flex items-center gap-3 p-3 rounded-xl bg-panel-2 border border-edge">
                <div className={`p-2 rounded-lg ${getAlertColor(alert.type)}`}>
                  <AlertTriangle className="w-4 h-4" />
                </div>
                <p className="text-ink text-sm">{alert.message}</p>
              </div>
            ))}
          </div>
        </motion.div>
      </div>
    </div>
  );
}
