'use client';

import { Images } from 'lucide-react';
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
  FileClock,
} from 'lucide-react';
import { motion, AnimatePresence, useReducedMotion } from 'framer-motion';
import Link from 'next/link';
import RoleSwitcher from './RoleSwitcher';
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
  const reduceMotion = useReducedMotion();
  const router = useRouter();
  const { sidebarOpen, setSidebarOpen } = useSidebar();
  const [mobileMenuOpen, setMobileMenuOpen] = useState(false);
  const { provider, colors, isWhiteLabel } = useProviderBranding();
  const { providerSlug, activeProvider, role, user, platformCapabilities, adaptiveWorkspace } = useRole();
  const { terminology, setCategorySlug } = useCategory();

  const categorySlug = activeProvider?.business_category?.slug ?? activeProvider?.businessCategory?.slug ?? activeProvider?.category_slug ?? null;
  useEffect(() => {
    setCategorySlug(categorySlug);
  }, [categorySlug, setCategorySlug]);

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
        { icon: FileClock, label: 'Records', routeKey: 'records', href: '/records' },
        { icon: Activity, label: 'Pulse', routeKey: 'pulse', href: '/pulse' },
        { icon: Settings, label: 'Settings', routeKey: 'settings', href: '/settings' },
      ];
    }

    // Receptionist: Limited access
    if (role === 'receptionist') {
      return [
        { icon: LayoutDashboard, label: 'Front Desk', routeKey: 'dashboard', href: '/dashboard' },
        { icon: Calendar, label: 'Appointments', routeKey: 'bookings', href: '/bookings' },
        { icon: Users, label: 'Clients', routeKey: 'customers', href: '/customers' },
        { icon: UserCheck, label: 'Team', routeKey: 'staff', href: '/staff' },
        { icon: FileClock, label: 'Records', routeKey: 'records', href: '/records' },
      ];
    }

    // Employee: personal workspace only — My Work, Schedule, My Records and
    // Settings. No team-wide operational or business-record surfaces.
    if (role === 'employee') {
      return [
        { icon: LayoutDashboard, label: 'My Work', routeKey: 'dashboard', href: '/dashboard' },
        { icon: Calendar, label: 'Schedule', routeKey: 'bookings', href: '/bookings' },
        { icon: FileClock, label: 'My Records', routeKey: 'records', href: '/records' },
      ];
    }

    // Fail closed: unknown or missing roles get the least-privileged set
    // (identical to employee) — never full access.
    return [
      { icon: LayoutDashboard, label: 'My Work', routeKey: 'dashboard', href: '/dashboard' },
      { icon: Calendar, label: 'Schedule', routeKey: 'bookings', href: '/bookings' },
      { icon: FileClock, label: 'My Records', routeKey: 'records', href: '/records' },
    ];
  };

  const navItems = getNavItems();
  const canAccessPlatformPayments = !!(
    platformCapabilities &&
    (platformCapabilities.can_view_invoices || platformCapabilities.can_manage_payment_methods)
  );
  const fullNavItems: NavItem[] = [
    ...navItems,
    ...(['owner','admin','manager'].includes(role ?? '') && providerSlug ? [{icon: Images, label: 'Media Library', href: '/'+providerSlug+'/media'}] : []),
    ...(adaptiveWorkspace.showOrganizationConsoleNav
      ? [{ icon: Building2, label: 'Organization Console', href: ORGANIZATION_CONSOLE_ROUTE }]
      : []),
    ...(canAccessPlatformPayments
      ? [{ icon: ShieldCheck, label: 'Platform Workspace', href: '/platform' }]
      : []),
  ];

  // Mobile nav mirrors the role-aware desktop set so both stay consistent:
  // each destination only appears when the role has it on the desktop nav.
  const hasNav = (key: string) => navItems.some((i) => i.routeKey === key);
  const mobileCandidates: NavItem[] = [
    { icon: Calendar, label: terminology.appointmentPlural, routeKey: 'bookings', href: '/bookings' },
    { icon: Users, label: terminology.customerPlural, routeKey: 'customers', href: '/customers' },
    { icon: TrendingUp, label: 'Stats', routeKey: 'analytics', href: '/analytics' },
  ];
  const mobileNavItems: NavItem[] = [
    {
      icon: LayoutDashboard,
      // Mirror the role-aware desktop label (employee sees "My Work").
      label: navItems.find((i) => i.routeKey === 'dashboard')?.label ?? 'Home',
      routeKey: 'dashboard',
      href: '/dashboard',
    },
    ...mobileCandidates
      .filter((i) => !!i.routeKey && hasNav(i.routeKey))
      .map((i) => ({ ...i, label: navItems.find((n) => n.routeKey === i.routeKey)?.label ?? i.label })),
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
    <div className="workspace-spatial min-h-[100dvh] bg-canvas flex font-sans overflow-x-hidden relative">

      {/* Desktop Sidebar (hidden on mobile) */}
      <motion.aside
        initial={false}
        animate={{ 
          width: sidebarOpen ? 260 : 80,
        }}
        className={`hidden lg:flex fixed z-50 flex-col p-4 transition-all duration-300 h-screen overflow-hidden fluid-solid fluid-rail border-r border-edge-soft`}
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
                title={item.label}
                aria-label={item.label}
                aria-current={isActive ? 'page' : undefined}
                className={`w-full flex items-center gap-3 px-3 py-2.5 rounded-xl transition-all duration-200 group ${
                  isActive
                    ? 'bg-panel-2 text-ink border border-edge fluid-inset'
                    : 'text-ink-soft hover:text-ink hover:bg-panel-2 border border-transparent'
                }`}
              >
                <item.icon
                  className={`w-5 h-5 flex-shrink-0 transition-colors duration-200 ${
                    isActive ? 'text-brand-ink' : 'text-ink-mute group-hover:text-ink'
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
          <Link href="/personal-settings" className="flex min-w-0 items-center gap-3 rounded-xl px-3 py-2 hover:bg-panel-2" aria-label="Personal settings">
            {user?.profile_photo?.url ? <img src={user.profile_photo.url} alt="" className="h-9 w-9 shrink-0 rounded-full object-cover" /> : <span className="grid h-9 w-9 shrink-0 place-items-center rounded-full bg-brand/15 text-sm font-semibold text-brand-ink">{String(user?.name ?? 'T').trim().charAt(0).toUpperCase()}</span>}
            {sidebarOpen && <span className="min-w-0"><span className="block truncate text-sm font-medium text-ink">{user?.name ?? 'Your account'}</span><span className="block truncate text-xs capitalize text-ink-soft">{role?.replaceAll('_', ' ') ?? 'Personal settings'}</span></span>}
          </Link>
          <button onClick={handleLogout} className="w-full flex items-center gap-3 p-3 rounded-2xl hover:bg-bad/10 hover:text-bad transition-all duration-300 group cursor-pointer">
            <LogOut className="w-6 h-6 text-ink-soft group-hover:text-bad flex-shrink-0" />
            {sidebarOpen && <span className="font-medium text-ink-soft group-hover:text-bad whitespace-nowrap">Logout</span>}
          </button>
        </div>
      </motion.aside>

      {/* Main Content Area */}
      <main
        className={`relative z-10 flex-1 min-w-0 overflow-x-hidden transition-all duration-300 pb-[calc(5rem+var(--dock-gap))] lg:pb-0 ${sidebarOpen ? 'lg:ml-[260px]' : 'lg:ml-[80px]'}`}
      >
        <div className="px-2 py-2.5 sm:p-5 lg:p-8">
          <div className="workspace-topline flex items-center justify-between gap-2 mb-3 lg:hidden">
            <div className="flex items-center gap-2.5 min-w-0">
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
          </div>
          
          <AnimatePresence mode="wait">
            <motion.div
              key={pathname}
              initial={{ opacity: 0, y: 10 }}
              animate={{ opacity: 1, y: 0 }}
              exit={{ opacity: 0, y: -10 }}
              transition={{ duration: reduceMotion ? 0 : 0.17, ease: [0.16, 1, 0.3, 1] }}
            >
              {children}
            </motion.div>
          </AnimatePresence>
        </div>
      </main>

      {/* Mobile Bottom Navigation */}
      <nav className="lg:hidden fixed z-40 business-dock fluid-dock fluid-frost optical-refract border">
        <div className="flex items-center justify-between min-h-16">
          {currentMobileNavItems.map((item) => {
            const isActive = pathname === item.href || pathname.startsWith(item.href + '/');
            return (
              <Link
                key={item.href}
                href={item.href}
                aria-current={isActive ? 'page' : undefined}
                className="flex-1 flex flex-col items-center justify-center gap-1 min-h-16 select-none"
              >
                <item.icon aria-hidden="true" />
                <span>{item.label}</span>
              </Link>
            );
          })}
          <button
            onClick={() => setMobileMenuOpen(true)}
            aria-expanded={mobileMenuOpen}
            className="flex-1 flex flex-col items-center justify-center gap-1 min-h-16 select-none"
          >
            <MoreHorizontal aria-hidden="true" />
            <span>More</span>
          </button>
        </div>
      </nav>

      {/* Mobile "More" Sheet/Drawer */}
      <AnimatePresence>
        {mobileMenuOpen && (
          <>
            <motion.div
              transition={{ duration: reduceMotion ? 0 : 0.17 }}
              initial={{ opacity: 0 }}
              animate={{ opacity: 1 }}
              exit={{ opacity: 0 }}
              onClick={() => setMobileMenuOpen(false)}
              className="fixed inset-0 bg-[var(--overlay)] z-50 lg:hidden"
            />
            <motion.div
              initial={{ y: '100%' }}
              animate={{ y: 0 }}
              exit={{ y: '100%' }}
              transition={{ duration: reduceMotion ? 0 : 0.22, ease: "easeOut" }}
              className="fixed bottom-0 left-0 right-0 z-50 fluid-solid border-t border-edge rounded-t-3xl p-4 sm:p-6 lg:hidden max-h-[85vh] overflow-y-auto pb-[calc(20px+env(safe-area-inset-bottom))]"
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
                          isActive ? 'bg-brand/15 border-brand/30 text-brand-ink' : 'bg-panel-2 border-edge-soft text-ink-mute'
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
