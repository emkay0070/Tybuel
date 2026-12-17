'use client';

import { motion } from 'framer-motion';
import {
  Calendar, Clock, DollarSign, Users, CheckCircle2,
  AlertTriangle, ArrowRight, Brain, TrendingUp, Zap, ChevronRight, Briefcase, Copy, Check
} from 'lucide-react';
import { useQuery } from '@tanstack/react-query';
import { apiClient } from '@/lib/api-client';
import { useRole } from '@/contexts/RoleContext';
import { useBusinessCapabilities } from '@/hooks/useBusinessCapabilities';
import { useCategory } from '@/contexts/CategoryContext';
import Link from 'next/link';
import { Button } from '@/components/ui/button';
import { useState, useMemo, useEffect } from 'react';
import {
  AreaChart, Area, BarChart, Bar, XAxis, YAxis,
  CartesianGrid, Tooltip, ResponsiveContainer, Cell
} from 'recharts';
import { providerRoutes } from '@/lib/routes';
import OnboardingChecklist from '@/components/dashboard/OnboardingChecklist';
import WalkInModal from '@/components/booking/WalkInModal';
import type { ApiBooking } from '@/app/[slug]/(business)/dashboard/page';

interface Staff {
  id: string;
  name: string;
}

interface OwnerDashboardProps {
  userName: string;
  bookings?: ApiBooking[];
  staff?: Staff[];
}

function formatCurrency(val: number, currency = 'UGX'): string {
  const code = currency || 'UGX';
  if (val >= 1_000_000) return `${code} ${(val / 1_000_000).toFixed(1)}M`;
  if (val >= 1_000) return `${code} ${(val / 1_000).toFixed(0)}K`;
  return `${code} ${val.toLocaleString(undefined, { minimumFractionDigits: 0, maximumFractionDigits: 0 })}`;
}

export default function OwnerDashboard({ userName, bookings = [], staff = [] }: OwnerDashboardProps) {
  const { providerId, locationId, activeProvider, providerSlug } = useRole();
  const { terminology } = useCategory();
  const routes = providerRoutes(providerSlug);
  // CE-3: intelligence-derived zones only render for entitled workspaces.
  const { hasCapability: canIntelligence, isLoading: capabilitiesLoading } = useBusinessCapabilities();
  const currency = activeProvider?.currency || 'UGX';
  
  const [greeting, setGreeting] = useState('');
  const [currentTime, setCurrentTime] = useState(new Date());
  const [copied, setCopied] = useState(false);

  const [isWalkInModalOpen, setIsWalkInModalOpen] = useState(false);

  useEffect(() => {
    const hour = new Date().getHours();
    if (hour < 12) setGreeting('Good morning');
    else if (hour < 17) setGreeting('Good afternoon');
    else setGreeting('Good evening');
    
    const timer = setInterval(() => setCurrentTime(new Date()), 60000);
    return () => clearInterval(timer);
  }, []);

  const publicBookingUrl = providerSlug
    ? `${typeof window !== 'undefined' ? window.location.origin : ''}/providers/${providerSlug}`
    : '';

  const handleCopyLink = () => {
    if (!publicBookingUrl) return;
    navigator.clipboard.writeText(publicBookingUrl);
    setCopied(true);
    setTimeout(() => setCopied(false), 2000);
  };

  const { data: intelligence, isLoading } = useQuery({
    queryKey: ['intelligence', providerId, locationId],
    queryFn: () => apiClient.getIntelligence(),
    // CE-3: never request the Premium-gated intelligence feed without the
    // INTELLIGENCE_AI capability — denied workspaces use the empty state
    // instead of receiving 403s.
    enabled: !!providerId && canIntelligence('INTELLIGENCE_AI'),
  });

  // Calculate Today's Metrics from Bookings
  const today = new Date();
  const todayBookings = bookings.filter(b => {
    const d = new Date(b.date);
    return d.toDateString() === today.toDateString();
  });

  const todayRevenue = todayBookings.reduce((sum, b) => {
    // Only count completed/paid bookings for today's revenue pulse
    if (b.status === 'completed' || b.status === 'paid' || b.status === 'confirmed') {
      return sum + (Number(b.service?.price) || 0);
    }
    return sum;
  }, 0);

  const uniqueCustomers = new Set(todayBookings.map(b => b.customer?.phone || b.customer?.name || b.id)).size;
  const waitingNow = todayBookings.filter(b => b.status === 'pending' || b.status === 'in-progress').length;

  // ─── CE-4A: essential-operations revenue fallback ─────────────────────────
  // The month's completed transactions (payment rail — ungated essential-ops
  // data) restore Revenue / Cash Received / Outstanding and the revenue-trend
  // chart for Starter and Professional workspaces, where the Premium
  // intelligence feed is unavailable. Premium keeps the intelligence source;
  // this never bypasses membership enforcement.
  const pad2 = (n: number) => String(n).padStart(2, '0');
  const monthStart = `${today.getFullYear()}-${pad2(today.getMonth() + 1)}-01`;
  const monthEnd = `${today.getFullYear()}-${pad2(today.getMonth() + 1)}-${pad2(today.getDate())}`;
  const { data: monthTransactions } = useQuery({
    queryKey: ['dashboard-month-transactions', providerId, monthStart],
    queryFn: () =>
      apiClient.getTransactions({
        from: monthStart,
        to: monthEnd,
        status: 'completed',
      }),
    enabled: !!providerId,
    staleTime: 60 * 1000,
  });

  const fallbackRevenue = useMemo(() => {
    if (!Array.isArray(monthTransactions)) return null;
    let gross = 0;
    let net = 0;
    const byDay = new Map<string, number>();
    for (const tx of monthTransactions) {
      const sign = tx?.type === 'refund' ? -1 : 1;
      const grossAmount = (Number(tx?.gross_amount) || 0) * sign;
      gross += grossAmount;
      net += (Number(tx?.net_amount) || 0) * sign;
      const day = typeof tx?.created_at === 'string' ? tx.created_at.slice(0, 10) : '';
      if (day) byDay.set(day, (byDay.get(day) ?? 0) + grossAmount);
    }
    return {
      gross,
      net,
      trend: [...byDay.entries()]
        .sort(([a], [b]) => a.localeCompare(b))
        .map(([date, revenue]) => ({ date, revenue })),
    };
  }, [monthTransactions]);

  // CE-4A: weekly bookings chart falls back to the dashboard's own bookings
  // feed when the intelligence breakdown is unavailable.
  const bookingsByWeekday = useMemo(() => {
    if (intelligence?.analytics?.bookings_by_day) return null;
    const weekdayNames = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
    const counts: Record<string, number> = {};
    for (const booking of bookings) {
      if (booking.status === 'cancelled') continue;
      const parsed = new Date(booking.date);
      if (Number.isNaN(parsed.getTime())) continue;
      const name = weekdayNames[parsed.getDay()];
      counts[name] = (counts[name] ?? 0) + 1;
    }
    return counts;
  }, [bookings, intelligence]);

  if (isLoading || capabilitiesLoading) {
    return (
      <div className="flex flex-col items-center justify-center h-64 gap-4 text-brand">
        <div className="w-10 h-10 border-4 border-brand border-t-transparent rounded-full animate-spin" />
        <span className="text-sm font-medium animate-pulse text-ink-soft">Loading workspace...</span>
      </div>
    );
  }

  const rev = intelligence?.analytics?.revenue ?? fallbackRevenue ?? { net: 0, gross: 0 };
  const revTrend = intelligence?.analytics?.revenue_trend ?? fallbackRevenue?.trend ?? [];
  const staffList = (intelligence?.analytics?.staff ?? []).slice(0, 4);
  const narrative = intelligence?.briefing?.narrative 
    ? intelligence.briefing.narrative.replace(/\*\*(.*?)\*\*/g, '<strong>$1</strong>')
    : 'Your space is still gathering data. Insights will appear as bookings build up.';

  // Mock financials if real ones don't exist yet
  const cashReceived = (rev.gross || 0) * 0.8; 
  const outstanding = (rev.gross || 0) * 0.2;

  // Weekly Bookings for Chart
  const todayIndex = new Date().getDay();
  const weeklyData = ['Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday'].map((day, i) => ({
    day: day.substring(0, 3),
    bookings: (intelligence?.analytics?.bookings_by_day?.[day]) ?? bookingsByWeekday?.[day] ?? 0,
    isToday: i === (todayIndex === 0 ? 6 : todayIndex - 1),
  }));

  return (
    <div className="p-4 sm:p-6 lg:p-8 space-y-6 max-w-7xl mx-auto">
      
      {/* ─── HEADER ─── */}
      <motion.div initial={{ opacity: 0, y: 10 }} animate={{ opacity: 1, y: 0 }} className="flex justify-between items-center gap-4">
        <div>
          <h1 className="font-display text-2xl sm:text-3xl font-bold text-ink tracking-tight">
            {greeting}, {userName.split(' ')[0]}.
          </h1>
          <p className="text-ink-soft mt-1">
            {currentTime.toLocaleDateString('en-US', { weekday: 'long', month: 'long', day: 'numeric' })}
          </p>
        </div>
        <Button onClick={() => setIsWalkInModalOpen(true)} className="shadow-lg shadow-brand/15">
          <Users className="w-4 h-4 mr-2" /> New Walk-in
        </Button>
      </motion.div>

      <WalkInModal 
        isOpen={isWalkInModalOpen} 
        onClose={() => setIsWalkInModalOpen(false)} 
      />

      {/* ─── ONBOARDING ─── */}
      <div className="mt-4">
        <OnboardingChecklist variant="banner" />
      </div>

      {/* ─── ZONE 1: AT A GLANCE ─── */}
      <div className="grid grid-cols-2 sm:grid-cols-4 gap-4">
        <motion.div initial={{ opacity: 0, y: 10 }} animate={{ opacity: 1, y: 0 }} transition={{ delay: 0.1 }} className="bg-card border border-border-light rounded-2xl p-4 flex flex-col justify-between">
          <div className="flex items-center gap-2 mb-2">
            <Calendar className="w-5 h-5 text-blue-400" />
            <span className="text-sm text-text-secondary font-medium">Bookings</span>
          </div>
          <div>
            <p className="text-2xl font-bold text-text-primary">{todayBookings.length}</p>
            <p className="text-xs text-text-secondary mt-1">Today</p>
          </div>
        </motion.div>

        <motion.div initial={{ opacity: 0, y: 10 }} animate={{ opacity: 1, y: 0 }} transition={{ delay: 0.15 }} className="bg-card border border-border-light rounded-2xl p-4 flex flex-col justify-between">
          <div className="flex items-center gap-2 mb-2">
            <DollarSign className="w-5 h-5 text-green-400" />
            <span className="text-sm text-text-secondary font-medium">Revenue</span>
          </div>
          <div>
            <p className="text-2xl font-bold text-text-primary">{formatCurrency(todayRevenue, currency)}</p>
            <p className="text-xs text-text-secondary mt-1">Today</p>
          </div>
        </motion.div>

        <motion.div initial={{ opacity: 0, y: 10 }} animate={{ opacity: 1, y: 0 }} transition={{ delay: 0.2 }} className="bg-card border border-border-light rounded-2xl p-4 flex flex-col justify-between">
          <div className="flex items-center gap-2 mb-2">
            <Users className="w-5 h-5 text-purple-400" />
            <span className="text-sm text-text-secondary font-medium">{terminology.customerPlural}</span>
          </div>
          <div>
            <p className="text-2xl font-bold text-text-primary">{uniqueCustomers}</p>
            <p className="text-xs text-text-secondary mt-1">Today</p>
          </div>
        </motion.div>

        <motion.div initial={{ opacity: 0, y: 10 }} animate={{ opacity: 1, y: 0 }} transition={{ delay: 0.25 }} className="bg-card border border-border-light rounded-2xl p-4 flex flex-col justify-between">
          <div className="flex items-center gap-2 mb-2">
            <Clock className="w-5 h-5 text-amber-400" />
            <span className="text-sm text-text-secondary font-medium">Waiting</span>
          </div>
          <div>
            <p className="text-2xl font-bold text-text-primary">{waitingNow}</p>
            <p className="text-xs text-text-secondary mt-1">Right now</p>
          </div>
        </motion.div>
      </div>

      <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
        
        {/* ─── ZONE 2: TODAY (WORKSPACE) ─── */}
        <motion.div initial={{ opacity: 0, y: 10 }} animate={{ opacity: 1, y: 0 }} transition={{ delay: 0.3 }} className="lg:col-span-2 bg-card border border-border-light rounded-3xl p-6 flex flex-col">
          <h2 className="text-sm font-bold text-text-secondary uppercase tracking-wider mb-5">Today</h2>
          
          <div className="flex-1 space-y-3 overflow-y-auto pr-2 max-h-[400px]">
            {todayBookings.length === 0 ? (
              <div className="h-full min-h-[200px] flex flex-col items-center justify-center text-text-secondary">
                <p>No {terminology.appointmentPlural.toLowerCase()} scheduled</p>
              </div>
            ) : (
              todayBookings.sort((a, b) => a.time.localeCompare(b.time)).map((booking, i) => (
                <div key={booking.id || i} className="flex items-center justify-between p-4 bg-panel-2/60 rounded-xl border border-edge-soft hover:border-brand/35 transition-colors">
                  <div className="flex items-center gap-4">
                    <div className="text-sm font-mono text-ink-soft w-14">
                      {booking.time.substring(0, 5)}
                    </div>
                    <div className="w-10 h-10 rounded-full bg-panel border border-edge flex items-center justify-center font-bold text-ink">
                      {(booking.customer?.name || 'W').charAt(0).toUpperCase()}
                    </div>
                    <div>
                      <p className="font-medium text-ink text-sm">{booking.customer?.name || 'Walk-in Guest'}</p>
                      <p className="text-xs text-ink-soft flex gap-2">
                        <span>{booking.service?.name || 'Service'}</span>
                        {(booking.staff?.name || booking.specialist?.name) && (
                          <>
                            <span>·</span>
                            <span>{booking.staff?.name || booking.specialist?.name}</span>
                          </>
                        )}
                      </p>
                    </div>
                  </div>
                  <div className="flex items-center gap-2">
                    {booking.status === 'completed' && <CheckCircle2 className="w-4 h-4 text-green-400" />}
                    {booking.status === 'in-progress' && <Clock className="w-4 h-4 text-amber-400 animate-pulse" />}
                    {['pending', 'upcoming'].includes(booking.status) && <div className="w-4 h-4 rounded-full border-2 border-border-medium" />}
                  </div>
                </div>
              ))
            )}
          </div>
        </motion.div>

        <div className="space-y-6">
          {/* ─── ZONE 3: SPACE STATUS ─── */}
          <motion.div initial={{ opacity: 0, y: 10 }} animate={{ opacity: 1, y: 0 }} transition={{ delay: 0.35 }} className="bg-card border border-border-light rounded-3xl p-6">
            <h2 className="text-sm font-bold text-text-secondary uppercase tracking-wider mb-5">Your Space</h2>
            
            <div className="flex items-center gap-3 mb-6">
              <span className="relative flex h-3 w-3">
                <span className="animate-ping absolute inline-flex h-full w-full rounded-full bg-green-400 opacity-75"></span>
                <span className="relative inline-flex rounded-full h-3 w-3 bg-green-500"></span>
              </span>
              <span className="text-sm font-medium">Online & Accepting Bookings</span>
            </div>

            {publicBookingUrl && (
              <div className="space-y-2">
                <p className="text-xs text-text-secondary">Booking Link</p>
                <div className="flex items-center gap-2 p-3 bg-panel-2 rounded-xl border border-edge-soft">
                  <p className="text-sm truncate text-ink flex-1">{publicBookingUrl.replace(/^https?:\/\//, '')}</p>
                  <button onClick={handleCopyLink} className="p-1.5 hover:bg-panel rounded-md transition-colors text-ink-soft hover:text-ink shrink-0">
                    {copied ? <Check className="w-4 h-4 text-ok" /> : <Copy className="w-4 h-4" />}
                  </button>
                </div>
              </div>
            )}
          </motion.div>

          {/* ─── ZONE 5: INTELLIGENCE ─── (CE-3: hidden without INTELLIGENCE_AI) ─── */}
          {canIntelligence('INTELLIGENCE_AI') && (
          <motion.div initial={{ opacity: 0, y: 10 }} animate={{ opacity: 1, y: 0 }} transition={{ delay: 0.4 }} className="bg-gradient-to-br from-brand/15 to-transparent border border-brand/25 rounded-3xl p-6">
            <h2 className="text-sm font-bold text-brand uppercase tracking-wider mb-4 flex items-center gap-2 font-display">
              <Brain className="w-4 h-4" /> Intelligence
            </h2>
            <p 
              className="text-sm text-ink-soft leading-relaxed mb-4"
              dangerouslySetInnerHTML={{ __html: narrative }}
            />
            <Link href={routes.analytics || '/analytics/intelligence'} className="text-xs font-medium text-brand hover:opacity-80 flex items-center gap-1 transition-opacity w-max">
              Explore Intelligence <ArrowRight className="w-3 h-3" />
            </Link>
          </motion.div>
          )}
        </div>
      </div>

      {/* ─── ZONE 4: PERFORMANCE ─── */}
      <motion.div initial={{ opacity: 0, y: 10 }} animate={{ opacity: 1, y: 0 }} transition={{ delay: 0.45 }} className="bg-panel border border-edge-soft rounded-3xl overflow-hidden">
        
        {/* Financial Top Bar */}
        <div className="grid grid-cols-3 divide-x divide-edge-soft border-b border-edge-soft bg-panel-2/40">
          <div className="p-6">
            <p className="text-xs font-bold text-ink-soft uppercase tracking-wider mb-2">Revenue</p>
            <p className="text-2xl font-bold font-display text-ink">{formatCurrency(rev.gross || 0, currency)}</p>
            <p className="text-xs text-ink-mute mt-1">This month</p>
          </div>
          <div className="p-6">
            <p className="text-xs font-bold text-ink-soft uppercase tracking-wider mb-2">Cash Received</p>
            <p className="text-2xl font-bold font-display text-ok">{formatCurrency(cashReceived, currency)}</p>
            <p className="text-xs text-ink-mute mt-1">This month</p>
          </div>
          <div className="p-6">
            <p className="text-xs font-bold text-ink-soft uppercase tracking-wider mb-2">Outstanding</p>
            <p className="text-2xl font-bold font-display text-accent-gold">{formatCurrency(outstanding, currency)}</p>
            <p className="text-xs text-ink-mute mt-1">To collect</p>
          </div>
        </div>

        {/* Charts Area */}
        <div className="grid grid-cols-1 lg:grid-cols-2 gap-6 p-6">
          
          {/* Revenue Trend */}
          <div>
            <h3 className="text-sm font-bold text-ink-soft uppercase tracking-wider mb-4 font-display">Revenue Trend</h3>
            <div className="h-[200px]">
              {revTrend.length > 0 ? (
                <ResponsiveContainer width="100%" height="100%">
                  <AreaChart data={revTrend} margin={{ top: 5, right: 0, left: -20, bottom: 0 }}>
                    <defs>
                      <linearGradient id="gradRevenue" x1="0" y1="0" x2="0" y2="1">
                        <stop offset="5%" stopColor="var(--brand)" stopOpacity={0.35} />
                        <stop offset="95%" stopColor="var(--brand)" stopOpacity={0} />
                      </linearGradient>
                    </defs>
                    <CartesianGrid strokeDasharray="3 3" stroke="var(--edge)" vertical={false} />
                    <XAxis dataKey="date" tick={{ fill: 'var(--ink-mute)', fontSize: 11 }} axisLine={false} tickLine={false} dy={8} />
                    <YAxis tick={{ fill: 'var(--ink-mute)', fontSize: 11 }} axisLine={false} tickLine={false} tickFormatter={v => v >= 1000 ? `${(v/1000).toFixed(0)}k` : v} />
                    <Tooltip contentStyle={{ backgroundColor: 'var(--panel)', borderRadius: 12, border: '1px solid var(--edge)', color: 'var(--ink)' }} />
                    <Area type="monotone" dataKey="revenue" stroke="var(--brand)" strokeWidth={2} fill="url(#gradRevenue)" />
                  </AreaChart>
                </ResponsiveContainer>
              ) : (
                <div className="h-full flex flex-col items-center justify-center text-ink-soft">
                  <TrendingUp className="w-6 h-6 opacity-30 mb-2" />
                  <p className="text-sm">Revenue trend will appear soon</p>
                </div>
              )}
            </div>
          </div>

          {/* Bookings Chart + Staff insights */}
          <div>
            <div className="flex items-center justify-between mb-4">
              <h3 className="text-sm font-bold text-ink-soft uppercase tracking-wider font-display">Bookings</h3>
            </div>
            
            <div className="h-[140px] mb-6">
              <ResponsiveContainer width="100%" height="100%">
                <BarChart data={weeklyData} margin={{ top: 0, right: 0, left: -20, bottom: 0 }}>
                  <CartesianGrid strokeDasharray="3 3" stroke="var(--edge)" vertical={false} />
                  <XAxis dataKey="day" tick={{ fill: 'var(--ink-mute)', fontSize: 11 }} axisLine={false} tickLine={false} dy={8} />
                  <YAxis tick={{ fill: 'var(--ink-mute)', fontSize: 11 }} axisLine={false} tickLine={false} allowDecimals={false} />
                  <Tooltip cursor={{ fill: 'var(--edge-soft)' }} contentStyle={{ backgroundColor: 'var(--panel)', borderRadius: 12, border: '1px solid var(--edge)', color: 'var(--ink)' }} />
                  <Bar dataKey="bookings" radius={[4, 4, 0, 0]} barSize={24}>
                    {weeklyData.map((entry, i) => (
                      <Cell key={i} fill={entry.isToday ? 'var(--brand)' : 'var(--edge-strong)'} />
                    ))}
                  </Bar>
                </BarChart>
              </ResponsiveContainer>
            </div>

            {/* Compact Staff Performance List */}
            {staffList.length > 0 && (
              <div className="border-t border-edge-soft pt-4">
                <h4 className="text-xs font-semibold text-ink-soft mb-3">STAFF PERFORMANCE</h4>
                <div className="space-y-2">
                  {staffList.slice(0, 2).map((s: any, i: number) => (
                    <div key={i} className="flex items-center justify-between text-sm">
                      <span className="text-ink font-medium">{s.name}</span>
                      <div className="flex gap-4 text-ink-soft">
                        <span>{(s.intelligence_score * 12).toFixed(0)} bookings</span>
                        <span className="text-brand font-medium">{formatCurrency((s.intelligence_score * 150000), currency)}</span>
                      </div>
                    </div>
                  ))}
                  <Link href={routes.staff} className="text-xs font-medium text-brand hover:opacity-80 flex items-center gap-1 transition-opacity mt-3 w-max">
                    View staff performance <ArrowRight className="w-3 h-3" />
                  </Link>
                </div>
              </div>
            )}
          </div>
        </div>

      </motion.div>
    </div>
  );
}
