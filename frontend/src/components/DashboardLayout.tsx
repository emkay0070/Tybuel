'use client';

import { useState, useEffect } from 'react';
import { usePathname, useRouter } from 'next/navigation';
import {
  LayoutDashboard,
  Calendar,
  Users,
  Settings,
  Menu,
  Scissors,
  TrendingUp,
  CreditCard,
  LogOut,
  X,
  UserCheck,
  MoreHorizontal,
  Activity,
  Brain,
  DollarSign,
  ShieldCheck,
  Building2,
} from 'lucide-react';
import { motion, AnimatePresence } from 'framer-motion';
import Link from 'next/link';
import RoleSwitcher from './RoleSwitcher';
import { NotificationCenter } from './Notifications/NotificationCenter';
import { useSidebar } from '@/contexts/SidebarContext';
import { useProviderBranding } from '@/hooks/useProviderBranding';
import OnboardingChecklist from '@/components/dashboard/OnboardingChecklist';
import { useRole } from '@/contexts/RoleContext';
import { useCategory } from '@/contexts/CategoryContext';
import { TybuelMark } from '@/components/ui/TybuelLogo';
import { providerRoutes, type ProviderRoutes } from '@/lib/routes';
import { ORGANIZATION_CONSOLE_ROUTE } from '@/lib/organization';

interface DashboardLayoutProps {
  children: React.ReactNode;
}

interface NavItem {
  icon: any;
  label: string;
  routeKey?: keyof ProviderRoutes;
  href: string;
}

export default function DashboardLayout({ children }: DashboardLayoutProps) {
  const pathname = usePathname();
  const router = useRouter();
  const { sidebarOpen, setSidebarOpen } = useSidebar();
  const [mobileMenuOpen, setMobileMenuOpen] = useState(false);
  const { provider, colors, isWhiteLabel } = useProviderBranding();
  const { providerSlug, activeProvider, role, platformCapabilities, adaptiveWorkspace } = useRole();
  const { terminology, setCategorySlug } = useCategory();

  // Seed CategoryContext so terminology.business reflects the provider's category
  useEffect(() => {
    const slug = activeProvider?.businessCategory?.slug;
    if (slug) {
      setCategorySlug(slug);
    }
  }, [activeProvider?.businessCategory?.slug]);

  // Get tenant-aware routes
  const routes = providerRoutes(providerSlug);

  // Role-aware navigation items
  const getNavItems = (): NavItem[] => {
    const baseItems: NavItem[] = [
      { icon: LayoutDashboard, label: 'Dashboard', routeKey: 'dashboard', href: '/dashboard' },
    ];

    // Owner/Manager: Full access
    if (role === 'owner' || role === 'manager') {
      return [
        ...baseItems,
        { icon: Calendar, label: terminology.appointmentPlural, routeKey: 'bookings', href: '/bookings' },
        { icon: Users, label: terminology.customerPlural, routeKey: 'customers', href: '/customers' },
        { icon: Scissors, label: 'Services', routeKey: 'services', href: '/services' },
        { icon: UserCheck, label: terminology.specialistPlural, routeKey: 'staff', href: '/staff' },
        { icon: TrendingUp, label: 'Analytics', routeKey: 'analytics', href: '/analytics' },
        { icon: Brain, label: 'Intelligence', href: '/analytics/intelligence' },
        { icon: CreditCard, label: 'Payments', routeKey: 'payments', href: '/payments' },
        { icon: DollarSign, label: 'Team Finance', routeKey: 'financeTeam', href: '/finance/team' },
        { icon: Activity, label: 'Pulse', routeKey: 'pulse', href: '/pulse' },
        { icon: Settings, label: 'Settings', routeKey: 'settings', href: '/settings' },
      ];
    }

    // Receptionist: Limited access
    if (role === 'receptionist') {
      return [
        ...baseItems,
        { icon: Calendar, label: terminology.appointmentPlural, routeKey: 'bookings', href: '/bookings' },
        { icon: Users, label: terminology.customerPlural, routeKey: 'customers', href: '/customers' },
        { icon: UserCheck, label: terminology.specialistPlural, routeKey: 'staff', href: '/staff' },
        { icon: Settings, label: 'Settings', routeKey: 'settings', href: '/settings' },
      ];
    }

    // Employee: Very limited access
    if (role === 'employee') {
      return [
        ...baseItems,
        { icon: Calendar, label: terminology.appointmentPlural, routeKey: 'bookings', href: '/bookings' },
        { icon: Settings, label: 'Settings', routeKey: 'settings', href: '/settings' },
      ];
    }

    // Default to full access for unknown roles
    return [
      ...baseItems,
      { icon: Calendar, label: terminology.appointmentPlural, routeKey: 'bookings', href: '/bookings' },
      { icon: Users, label: terminology.customerPlural, routeKey: 'customers', href: '/customers' },
      { icon: Scissors, label: 'Services', routeKey: 'services', href: '/services' },
      { icon: UserCheck, label: terminology.specialistPlural, routeKey: 'staff', href: '/staff' },
      { icon: TrendingUp, label: 'Analytics', routeKey: 'analytics', href: '/analytics' },
      { icon: Brain, label: 'Intelligence', href: '/analytics/intelligence' },
      { icon: CreditCard, label: 'Payments', routeKey: 'payments', href: '/payments' },
      { icon: DollarSign, label: 'Team Finance', routeKey: 'financeTeam', href: '/finance/team' },
      { icon: Activity, label: 'Pulse', routeKey: 'pulse', href: '/pulse' },
      { icon: Settings, label: 'Settings', routeKey: 'settings', href: '/settings' },
    ];
  };

  const navItems = getNavItems();
  const canAccessPlatformPayments = !!(
    platformCapabilities &&
    (platformCapabilities.can_view_invoices || platformCapabilities.can_manage_payment_methods)
  );
  const fullNavItems: NavItem[] = [
    ...navItems,
    ...(adaptiveWorkspace.showOrganizationConsoleNav
      ? [{ icon: Building2, label: 'Organization Console', href: ORGANIZATION_CONSOLE_ROUTE }]
      : []),
    ...(canAccessPlatformPayments
      ? [{ icon: ShieldCheck, label: 'Platform Workspace', href: '/platform' }]
      : []),
  ];

  const mobileNavItems: NavItem[] = [
    { icon: LayoutDashboard, label: 'Home', routeKey: 'dashboard', href: '/dashboard' },
    { icon: Calendar, label: terminology.appointmentPlural, routeKey: 'bookings', href: '/bookings' },
    { icon: Users, label: terminology.customerPlural, routeKey: 'customers', href: '/customers' },
    { icon: TrendingUp, label: 'Stats', routeKey: 'analytics', href: '/analytics' },
  ];

  // Convert navItems to use salonRoutes helper
  const currentNavItems = fullNavItems.map(item => ({
    ...item,
    href: item.routeKey ? routes[item.routeKey] : (item.href || '#')
  }));
  
  const currentMobileNavItems = mobileNavItems.map(item => ({
    ...item,
    href: item.routeKey ? routes[item.routeKey] : (item.href || '#')
  }));

  const handleLogout = () => {
    localStorage.removeItem('auth_token');
    router.push('/login');
  };

  return (
    <div className="min-h-[100dvh] bg-background flex font-sans overflow-x-hidden relative">

      {/* Global background image texture – very subtle noir depth, hidden in light mode */}
      <div
        className="fixed inset-0 bg-cover bg-center pointer-events-none z-0"
        style={{
          backgroundImage: `url('${provider?.logo_url || '/images/salon-dark.jpg'}')`,
          opacity: 'var(--texture-opacity, 0.04)',
        }}
      />


      {/* Desktop Sidebar (hidden on mobile) */}
      <motion.aside
        initial={false}
        animate={{ 
          width: sidebarOpen ? 260 : 80,
        }}
        className={`hidden lg:flex fixed z-50 flex-col p-4 transition-all duration-300 h-screen overflow-hidden bg-panel/85 backdrop-blur-xl border-r border-edge-soft`}
        style={{
          WebkitBackdropFilter: 'blur(24px)',
        }}
      >
        <div className="group relative flex items-center mb-6 overflow-hidden min-h-[40px]">
          <div className="flex items-center gap-3">
            {provider?.logo_url ? (
              <img
                src={provider.logo_url} 
                alt={provider.name} 
                className="w-10 h-10 rounded-xl object-cover flex-shrink-0 shadow-lg"
              />
            ) : (
              <div className="w-10 h-10 rounded-xl flex items-center justify-center flex-shrink-0 shadow-lg bg-panel-2 border border-edge">
                <TybuelMark size={24} />
              </div>
            )}
            <div className={`min-w-0 transition-opacity duration-300 ${!sidebarOpen ? 'hidden' : ''}`}>
              <span className="font-display text-lg font-bold text-ink tracking-tight whitespace-nowrap block truncate">
                {provider?.name || 'TYBUEL Space'}
              </span>
            </div>
          </div>
          
          <button
            onClick={() => setSidebarOpen(!sidebarOpen)}
            className={`hidden lg:flex w-10 h-10 rounded-lg hover:bg-panel-2 text-ink-soft shrink-0 transition-opacity items-center justify-center cursor-pointer ${
              !sidebarOpen ? 'opacity-0 group-hover:opacity-100 absolute -right-2' : 'opacity-100 ml-auto'
            }`}
            title={sidebarOpen ? 'Collapse sidebar' : 'Expand sidebar'}
          >
            <Menu className="w-5 h-5" />
          </button>
        </div>

        {sidebarOpen && <RoleSwitcher />}

        <nav className="flex-1 space-y-1 overflow-y-auto mt-4 scrollbar-hide">
          {currentNavItems.map((item) => {
            const isActive = pathname.startsWith(item.href);
            return (
              <Link
                key={item.href}
                href={item.href}
                className={`w-full flex items-center gap-3 px-3 py-2.5 rounded-xl transition-all duration-200 group ${
                  isActive
                    ? 'bg-brand/15 text-ink border border-brand/25 shadow-sm'
                    : 'text-ink-soft hover:text-ink hover:bg-panel-2 border border-transparent'
                }`}
              >
                <item.icon
                  className={`w-5 h-5 flex-shrink-0 transition-colors duration-200 ${
                    isActive ? 'text-brand' : 'text-ink-mute group-hover:text-ink'
                  }`}
                />
                {sidebarOpen && (
                  <span className={`text-sm whitespace-nowrap transition-colors duration-200 ${isActive ? 'font-semibold text-ink' : 'font-normal'}`}>
                    {item.label}
                  </span>
                )}
              </Link>
            );
          })}
        </nav>

        <div className="mt-auto space-y-2 pt-4 border-t border-edge-soft">
          <button onClick={handleLogout} className="w-full flex items-center gap-3 p-3 rounded-2xl hover:bg-bad/10 hover:text-bad transition-all duration-300 group cursor-pointer">
            <LogOut className="w-6 h-6 text-ink-soft group-hover:text-bad flex-shrink-0" />
            {sidebarOpen && <span className="font-medium text-ink-soft group-hover:text-bad whitespace-nowrap">Logout</span>}
          </button>
        </div>
      </motion.aside>

      {/* Main Content Area */}
      <main
        className={`relative z-10 flex-1 min-w-0 overflow-x-hidden transition-all duration-300 pb-20 lg:pb-0 ${sidebarOpen ? 'lg:ml-[260px]' : 'lg:ml-[80px]'}`}
      >
        <div className="px-3.5 py-3 sm:p-5 lg:p-8">
          <div className="flex items-center justify-between lg:justify-end gap-2 mb-3 lg:mb-5">
            <div className="flex items-center gap-2.5 min-w-0 lg:hidden">
              {provider?.logo_url ? (
                <img
                  src={provider.logo_url}
                  alt={provider.name}
                  className="w-8 h-8 rounded-lg object-cover shrink-0 border border-edge-soft"
                />
              ) : (
                <div className="w-8 h-8 rounded-lg flex items-center justify-center shrink-0 bg-panel-2 border border-edge">
                  <TybuelMark size={18} />
                </div>
              )}
              <span className="font-display text-sm font-bold text-ink tracking-tight truncate">
                {provider?.name || 'TYBUEL Space'}
              </span>
            </div>
            <NotificationCenter />
          </div>
          
          <AnimatePresence mode="wait">
            <motion.div
              key={pathname}
              initial={{ opacity: 0, y: 10 }}
              animate={{ opacity: 1, y: 0 }}
              exit={{ opacity: 0, y: -10 }}
              transition={{ duration: 0.3, ease: [0.16, 1, 0.3, 1] }}
            >
              {children}
            </motion.div>
          </AnimatePresence>
        </div>
      </main>

      {/* Mobile Bottom Navigation */}
      <nav className="lg:hidden fixed bottom-0 left-0 right-0 z-40 bg-panel/90 backdrop-blur-xl border-t border-edge-soft px-2 pb-[env(safe-area-inset-bottom)]">
        <div className="flex items-center justify-between h-16">
          {currentMobileNavItems.map((item) => {
            const isActive = pathname.startsWith(item.href);
            return (
              <Link
                key={item.href}
                href={item.href}
                className="flex-1 flex flex-col items-center justify-center gap-1 h-full select-none"
              >
                <motion.div whileTap={{ scale: 0.9 }} className="flex flex-col items-center gap-1">
                  <item.icon
                    className={`w-5 h-5 ${isActive ? 'text-brand' : 'text-ink-mute'}`}
                  />
                  <span
                    className={`text-[10px] ${isActive ? 'font-semibold text-ink' : 'font-normal text-ink-mute'}`}
                  >
                    {item.label}
                  </span>
                </motion.div>
              </Link>
            );
          })}
          <button
            onClick={() => setMobileMenuOpen(true)}
            className="flex-1 flex flex-col items-center justify-center gap-1 h-full select-none text-ink-mute"
          >
            <motion.div whileTap={{ scale: 0.9 }} className="flex flex-col items-center gap-1">
              <MoreHorizontal className="w-5 h-5" />
              <span className="text-[10px] font-normal">
                More
              </span>
            </motion.div>
          </button>
        </div>
      </nav>

      {/* Mobile "More" Sheet/Drawer */}
      <AnimatePresence>
        {mobileMenuOpen && (
          <>
            <motion.div
              initial={{ opacity: 0 }}
              animate={{ opacity: 1 }}
              exit={{ opacity: 0 }}
              onClick={() => setMobileMenuOpen(false)}
              className="fixed inset-0 bg-[var(--overlay)] backdrop-blur-sm z-50 lg:hidden"
            />
            <motion.div
              initial={{ y: '100%' }}
              animate={{ y: 0 }}
              exit={{ y: '100%' }}
              transition={{ type: "spring", damping: 25, stiffness: 200 }}
              className="fixed bottom-0 left-0 right-0 z-50 bg-panel border-t border-edge rounded-t-3xl p-4 sm:p-6 lg:hidden max-h-[85vh] overflow-y-auto pb-[calc(20px+env(safe-area-inset-bottom))]"
            >
              <div className="flex justify-center mb-4">
                <div className="w-10 h-1 bg-edge-strong rounded-full" />
              </div>
              
              <div className="mb-5">
                <RoleSwitcher />
              </div>

              <div className="grid grid-cols-3 sm:grid-cols-4 gap-y-4 gap-x-2">
                {currentNavItems.map((item) => {
                  const isActive = pathname.startsWith(item.href);
                  return (
                    <Link
                      key={item.href}
                      href={item.href}
                      onClick={() => setMobileMenuOpen(false)}
                      className="flex flex-col items-center gap-1.5 select-none min-w-0"
                    >
                      <motion.div 
                        whileTap={{ scale: 0.9 }}
                        className={`w-12 h-12 rounded-xl flex items-center justify-center transition-colors border ${
                          isActive ? 'bg-brand/15 border-brand/30 text-brand' : 'bg-panel-2 border-edge-soft text-ink-mute'
                        }`}
                      >
                        <item.icon className="w-5 h-5" />
                      </motion.div>
                      <span
                        className={`text-[11px] text-center leading-tight line-clamp-2 ${
                          isActive ? 'font-semibold text-ink' : 'font-normal text-ink-soft'
                        }`}
                      >
                        {item.label}
                      </span>
                    </Link>
                  );
                })}
              </div>

              <div className="mt-6 pt-4 border-t border-edge-soft">
                <button 
                  onClick={handleLogout}
                  className="w-full flex items-center justify-center gap-2 p-3 rounded-xl bg-bad/10 text-bad text-sm font-medium select-none cursor-pointer"
                >
                  <LogOut className="w-4 h-4" />
                  Logout
                </button>
              </div>
            </motion.div>
          </>
        )}
      </AnimatePresence>
    </div>
  );
}
