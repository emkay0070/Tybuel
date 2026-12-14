'use client';

import { useEffect, useMemo, useState } from 'react';
import Link from 'next/link';
import { usePathname, useRouter } from 'next/navigation';
import {
  ArrowLeft,
  Building2,
  CheckCircle2,
  ChevronDown,
  ChevronRight,
  Crown,
  Lock,
  LogOut,
  Menu,
  PanelLeftClose,
  PanelLeftOpen,
  Shield,
  ShieldAlert,
  X,
} from 'lucide-react';
import { useRole } from '@/contexts/RoleContext';
import { apiClient } from '@/lib/api-client';
import { TybuelMark } from '@/components/ui/TybuelLogo';
import { ThemeToggleButton } from '@/components/ui/ThemeToggleButton';
import {
  PLATFORM_NAV_ITEMS,
  PLATFORM_NAV_SECTIONS,
  formatPlatformRoleLabel,
  getPlatformBreadcrumbs,
  type PlatformCapabilities,
  type PlatformNavItem,
} from '@/lib/platform';
import { ORGANIZATION_CONSOLE_ROUTE, isOrganizationAdmin, memberInitials } from '@/lib/organization';
import { providerRoutes } from '@/lib/routes';

interface PlatformShellProps {
  children: React.ReactNode;
}

export default function PlatformShell({ children }: PlatformShellProps) {
  const pathname = usePathname();
  const router = useRouter();
  const {
    user,
    userName,
    platformCapabilities,
    organizations,
    organizationContext,
    providerSlug,
    isLoading: isRoleLoading,
  } = useRole();

  const [sidebarCollapsed, setSidebarCollapsed] = useState(false);
  const [openDrawerPath, setOpenDrawerPath] = useState<string | null>(null);
  const [openAccountMenuPath, setOpenAccountMenuPath] = useState<string | null>(null);
  const [loggingOut, setLoggingOut] = useState(false);

  const mobileDrawerOpen = openDrawerPath === pathname;
  const accountMenuOpen = openAccountMenuPath === pathname;
  const setMobileDrawerOpen = (open: boolean) => setOpenDrawerPath(open ? pathname : null);
  const setAccountMenuOpen = (open: boolean | ((prev: boolean) => boolean)) => {
    const next = typeof open === 'function' ? open(accountMenuOpen) : open;
    setOpenAccountMenuPath(next ? pathname : null);
  };

  const authorized = !!user && !!platformCapabilities?.role;

  // Unauthenticated visitors are sent to the dedicated Platform Gate.
  useEffect(() => {
    if (isRoleLoading) return;
    if (!user) {
      router.replace('/platform/login');
    }
  }, [isRoleLoading, user, router]);

  const businessFallbackRoute = useMemo(() => {
    if (isOrganizationAdmin(organizationContext)) {
      return ORGANIZATION_CONSOLE_ROUTE;
    }
    if (providerSlug) {
      return providerRoutes(providerSlug).dashboard;
    }
    const firstSlug = user?.providers?.[0]?.slug;
    if (firstSlug) {
      return providerRoutes(firstSlug).dashboard;
    }
    return '/';
  }, [organizationContext, providerSlug, user]);

  const handleLogout = async () => {
    setLoggingOut(true);
    try {
      await apiClient.logout();
    } catch {
      localStorage.removeItem('auth_token');
    } finally {
      router.push('/platform/login');
    }
  };

  if (isRoleLoading) {
    return <PlatformBootScreen label="Verifying platform administration access…" />;
  }

  if (!user) {
    return <PlatformBootScreen label="Redirecting to the Platform Gate…" />;
  }

  if (!authorized || !platformCapabilities) {
    return (
      <div className="min-h-[100dvh] bg-canvas text-ink flex items-center justify-center p-6">
        <div className="max-w-md w-full bg-panel border border-bad/30 rounded-2xl p-6 sm:p-8 space-y-5 shadow-xl">
          <div className="flex items-start gap-3">
            <div className="w-11 h-11 rounded-xl bg-bad/15 border border-bad/30 flex items-center justify-center shrink-0">
              <ShieldAlert className="w-5 h-5 text-bad" />
            </div>
            <div>
              <p className="text-[11px] font-mono uppercase tracking-widest text-bad font-semibold">
                403 • Access Restricted
              </p>
              <h1 className="font-display text-xl font-bold text-ink mt-1">
                Platform Administration Required
              </h1>
              <p className="text-sm text-ink-soft mt-1.5 leading-relaxed">
                This workspace is reserved for verified TYBUEL platform governance administrators.
                Organization, Provider, and Specialist memberships do not grant platform access.
              </p>
            </div>
          </div>

          <div className="rounded-xl bg-panel-2 border border-edge p-3.5 text-xs text-ink-soft space-y-1">
            <p>
              Signed in as <span className="font-semibold text-ink">{user.email || userName}</span>
            </p>
            <p className="text-ink-mute">
              Backend authorization enforces role and verified-email requirements on all platform endpoints.
            </p>
          </div>

          <div className="flex flex-wrap items-center gap-3 pt-1">
            <Link
              href={businessFallbackRoute}
              className="inline-flex items-center gap-2 px-4 py-2.5 rounded-xl bg-brand text-on-brand text-xs font-semibold hover:opacity-95 transition-opacity"
            >
              <ArrowLeft className="w-4 h-4" />
              <span>Return to My Workspace</span>
            </Link>
            <button
              type="button"
              onClick={handleLogout}
              disabled={loggingOut}
              className="inline-flex items-center gap-2 px-4 py-2.5 rounded-xl bg-panel-2 border border-edge text-xs font-semibold text-ink-soft hover:text-ink transition-colors cursor-pointer"
            >
              <LogOut className="w-4 h-4" />
              <span>{loggingOut ? 'Signing out…' : 'Sign out'}</span>
            </button>
          </div>
        </div>
      </div>
    );
  }

  const caps: PlatformCapabilities = platformCapabilities;
  const roleLabel = formatPlatformRoleLabel(caps.role);
  const breadcrumbs = getPlatformBreadcrumbs(pathname);
  const displayName = (user.name || user.email || userName || 'Platform Admin').trim();
  const displayEmail = (user.email || '').trim();
  const initials = memberInitials(displayName);
  const userProviders: Array<{ id: string; slug?: string; display_name?: string; name?: string }> =
    Array.isArray(user.providers) ? user.providers : [];
  const hasBusinessMemberships = userProviders.length > 0 || (organizations?.length ?? 0) > 0;

  const isNavItemActive = (item: PlatformNavItem) =>
    item.exact
      ? pathname === item.href
      : pathname === item.href || pathname.startsWith(`${item.href}/`);

  const renderSidebarContent = (collapsed: boolean, isMobile = false) => (
    <div className="flex flex-col h-full">
      {/* Workspace Brand Identity (No Salon/Provider Selector) */}
      <div className="flex items-center justify-between gap-2 px-3 py-4 border-b border-edge-soft">
        <Link href="/platform" className="flex items-center gap-3 min-w-0">
          <div className="w-10 h-10 rounded-xl bg-panel-2 border border-edge flex items-center justify-center shrink-0 shadow-sm">
            <TybuelMark size={22} />
          </div>
          {!collapsed && (
            <div className="min-w-0">
              <div className="flex items-center gap-1.5">
                <span className="font-display text-base font-bold tracking-tight text-ink">
                  TYBUEL
                </span>
                <span className="px-1.5 py-0.5 rounded-md bg-brand/15 border border-brand/25 text-[9px] font-mono uppercase tracking-wider text-brand font-semibold">
                  Platform
                </span>
              </div>
              <p className="text-[11px] text-ink-mute truncate">
                Ecosystem Administration
              </p>
            </div>
          )}
        </Link>

        {isMobile ? (
          <button
            type="button"
            onClick={() => setMobileDrawerOpen(false)}
            className="p-2 rounded-lg text-ink-soft hover:text-ink hover:bg-panel-2 cursor-pointer"
            aria-label="Close navigation"
          >
            <X className="w-5 h-5" />
          </button>
        ) : (
          <button
            type="button"
            onClick={() => setSidebarCollapsed((c) => !c)}
            className="hidden lg:flex p-2 rounded-lg text-ink-mute hover:text-ink hover:bg-panel-2 transition-colors cursor-pointer"
            title={collapsed ? 'Expand sidebar' : 'Collapse sidebar'}
            aria-label={collapsed ? 'Expand sidebar' : 'Collapse sidebar'}
          >
            {collapsed ? (
              <PanelLeftOpen className="w-4 h-4" />
            ) : (
              <PanelLeftClose className="w-4 h-4" />
            )}
          </button>
        )}
      </div>

      {/* Grouped Platform Navigation */}
      <nav className="flex-1 overflow-y-auto px-3 py-4 space-y-5 scrollbar-hide" aria-label="Platform Navigation">
        {PLATFORM_NAV_SECTIONS.map((section) => {
          const items = PLATFORM_NAV_ITEMS.filter(
            (item) => item.section === section && item.isVisible(caps)
          );
          if (items.length === 0) return null;

          return (
            <div key={section} className="space-y-1">
              {!collapsed && (
                <p className="px-3 pb-1 text-[10px] font-mono uppercase tracking-widest text-ink-mute font-semibold">
                  {section}
                </p>
              )}

              {items.map((item) => {
                const Icon = item.icon;
                const active = item.implemented && isNavItemActive(item);

                if (!item.implemented) {
                  return (
                    <button
                      key={item.id}
                      type="button"
                      disabled
                      aria-disabled="true"
                      title={`${item.label} — scheduled for ${item.futureBadge || 'upcoming phase'}`}
                      className={`w-full flex items-center gap-3 px-3 py-2 rounded-xl border border-transparent text-ink-mute/70 opacity-65 cursor-not-allowed text-left ${
                        collapsed ? 'justify-center' : ''
                      }`}
                    >
                      <Icon className="w-4 h-4 shrink-0 text-ink-mute/70" />
                      {!collapsed && (
                        <>
                          <span className="text-xs font-medium truncate flex-1">{item.label}</span>
                          <span className="inline-flex items-center gap-1 px-1.5 py-0.5 rounded bg-panel-2 border border-edge-soft text-[9px] font-mono uppercase text-ink-mute shrink-0">
                            <Lock className="w-2.5 h-2.5" />
                            {item.futureBadge || 'Soon'}
                          </span>
                        </>
                      )}
                    </button>
                  );
                }

                return (
                  <Link
                    key={item.id}
                    href={item.href}
                    title={collapsed ? item.label : undefined}
                    className={`w-full flex items-center gap-3 px-3 py-2.5 rounded-xl border transition-all duration-150 ${
                      collapsed ? 'justify-center' : ''
                    } ${
                      active
                        ? 'bg-brand/15 text-ink border-brand/30 shadow-sm'
                        : 'text-ink-soft hover:text-ink hover:bg-panel-2 border-transparent'
                    }`}
                  >
                    <Icon
                      className={`w-4 h-4 shrink-0 ${
                        active ? 'text-brand' : 'text-ink-mute'
                      }`}
                    />
                    {!collapsed && (
                      <span className={`text-sm truncate ${active ? 'font-semibold text-ink' : 'font-medium'}`}>
                        {item.label}
                      </span>
                    )}
                  </Link>
                );
              })}
            </div>
          );
        })}
      </nav>

      {/* Sidebar Footer: Authority Indicator & Logout */}
      <div className="mt-auto p-3 border-t border-edge-soft space-y-2">
        {!collapsed && (
          <div className="px-3 py-2 rounded-xl bg-panel-2/70 border border-edge-soft">
            <div className="flex items-center gap-2 text-xs font-semibold text-ink">
              <Crown className="w-3.5 h-3.5 text-accent-gold shrink-0" />
              <span className="truncate">{roleLabel}</span>
            </div>
            <p className="text-[11px] text-ink-mute truncate mt-0.5">
              Application-level authority
            </p>
          </div>
        )}

        <button
          type="button"
          onClick={handleLogout}
          disabled={loggingOut}
          className={`w-full flex items-center gap-3 px-3 py-2.5 rounded-xl text-ink-soft hover:text-bad hover:bg-bad/10 transition-colors cursor-pointer ${
            collapsed ? 'justify-center' : ''
          }`}
        >
          <LogOut className="w-4 h-4 shrink-0" />
          {!collapsed && (
            <span className="text-sm font-medium">
              {loggingOut ? 'Signing out…' : 'Logout'}
            </span>
          )}
        </button>
      </div>
    </div>
  );

  return (
    <div className="min-h-[100dvh] bg-canvas text-ink flex">
      {/* Desktop Sidebar */}
      <aside
        className={`hidden lg:flex lg:flex-col lg:shrink-0 lg:sticky lg:top-0 lg:h-[100dvh] bg-panel/90 backdrop-blur-xl border-r border-edge-soft transition-all duration-200 ${
          sidebarCollapsed ? 'lg:w-20' : 'lg:w-72'
        }`}
      >
        {renderSidebarContent(sidebarCollapsed)}
      </aside>

      {/* Mobile Navigation Drawer */}
      {mobileDrawerOpen && (
        <div className="fixed inset-0 z-50 lg:hidden flex">
          <div
            className="fixed inset-0 bg-black/60 backdrop-blur-sm"
            onClick={() => setMobileDrawerOpen(false)}
          />
          <aside className="relative z-10 w-72 max-w-[85vw] h-full bg-panel border-r border-edge shadow-2xl">
            {renderSidebarContent(false, true)}
          </aside>
        </div>
      )}

      {/* Main Column */}
      <div className="flex-1 min-w-0 flex flex-col">
        {/* Workspace Header */}
        <header className="sticky top-0 z-30 bg-panel/80 backdrop-blur-xl border-b border-edge-soft px-4 sm:px-6 lg:px-8 h-16 flex items-center justify-between gap-4">
          <div className="flex items-center gap-3 min-w-0">
            <button
              type="button"
              onClick={() => setMobileDrawerOpen(true)}
              className="lg:hidden p-2 rounded-xl bg-panel-2 border border-edge text-ink-soft hover:text-ink cursor-pointer"
              aria-label="Open platform navigation"
            >
              <Menu className="w-5 h-5" />
            </button>

            {/* Breadcrumbs */}
            <nav aria-label="Breadcrumb" className="flex items-center gap-1.5 text-xs sm:text-sm min-w-0">
              {breadcrumbs.map((crumb, idx) => {
                const isLast = idx === breadcrumbs.length - 1;
                return (
                  <div key={`${crumb.label}-${idx}`} className="flex items-center gap-1.5 min-w-0">
                    {idx > 0 && <ChevronRight className="w-3.5 h-3.5 text-ink-mute shrink-0" />}
                    {crumb.href && !isLast ? (
                      <Link
                        href={crumb.href}
                        className="text-ink-soft hover:text-ink transition-colors truncate"
                      >
                        {crumb.label}
                      </Link>
                    ) : (
                      <span
                        className={`truncate ${
                          isLast ? 'font-semibold text-ink' : 'text-ink-mute'
                        }`}
                      >
                        {crumb.label}
                      </span>
                    )}
                  </div>
                );
              })}
            </nav>
          </div>

          {/* Right Header: Role Indicator, Theme Toggle, Administrator Identity & Account Controls */}
          <div className="flex items-center gap-2 sm:gap-3 shrink-0">
            <span className="hidden sm:inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full bg-brand/15 border border-brand/25 text-brand text-xs font-semibold">
              <Shield className="w-3.5 h-3.5" />
              <span>{roleLabel}</span>
            </span>

            <ThemeToggleButton size="sm" />

            {/* Account Controls */}
            <div className="relative">
              <button
                type="button"
                onClick={() => setAccountMenuOpen((open) => !open)}
                className="flex items-center gap-2.5 pl-1.5 pr-2.5 py-1.5 rounded-xl bg-panel-2 border border-edge hover:border-edge-strong transition-colors cursor-pointer"
                aria-expanded={accountMenuOpen}
                aria-haspopup="menu"
              >
                <div className="w-7 h-7 rounded-lg bg-brand/20 border border-brand/30 text-brand text-xs font-bold flex items-center justify-center shrink-0">
                  {initials}
                </div>
                <div className="hidden md:block text-left max-w-[160px]">
                  <p className="text-xs font-semibold text-ink truncate leading-tight">
                    {displayName}
                  </p>
                  <p className="text-[10px] text-ink-mute truncate leading-tight">
                    {displayEmail}
                  </p>
                </div>
                <ChevronDown
                  className={`w-3.5 h-3.5 text-ink-mute transition-transform ${
                    accountMenuOpen ? 'rotate-180' : ''
                  }`}
                />
              </button>

              {accountMenuOpen && (
                <>
                  <div
                    className="fixed inset-0 z-10"
                    onClick={() => setAccountMenuOpen(false)}
                  />
                  <div
                    role="menu"
                    className="absolute right-0 top-full mt-2 w-72 bg-panel border border-edge rounded-2xl shadow-2xl z-20 overflow-hidden"
                  >
                    <div className="p-4 border-b border-edge-soft space-y-2">
                      <div className="flex items-center justify-between gap-2">
                        <p className="text-sm font-semibold text-ink truncate">{displayName}</p>
                        <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded-full bg-ok/15 text-ok text-[10px] font-semibold">
                          <CheckCircle2 className="w-3 h-3" />
                          Verified
                        </span>
                      </div>
                      <p className="text-xs text-ink-soft truncate">{displayEmail}</p>
                      <div className="pt-1 flex flex-wrap gap-1.5">
                        <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded-md bg-brand/15 text-brand text-[10px] font-mono uppercase font-semibold">
                          {caps.role}
                        </span>
                        {caps.can_verify_reject && (
                          <span className="px-2 py-0.5 rounded-md bg-panel-2 border border-edge text-[10px] text-ink-soft">
                            Payment Approval
                          </span>
                        )}
                        {caps.can_manage_payment_methods && (
                          <span className="px-2 py-0.5 rounded-md bg-panel-2 border border-edge text-[10px] text-ink-soft">
                            Collection Methods
                          </span>
                        )}
                      </div>
                    </div>

                    {hasBusinessMemberships && (
                      <div className="p-3 border-b border-edge-soft space-y-1.5">
                        <p className="px-1 text-[10px] font-mono uppercase tracking-wider text-ink-mute">
                          Your Business Workspaces
                        </p>
                        {isOrganizationAdmin(organizationContext) && (
                          <Link
                            href={ORGANIZATION_CONSOLE_ROUTE}
                            className="flex items-center gap-2 px-2.5 py-2 rounded-lg text-xs font-medium text-ink-soft hover:text-ink hover:bg-panel-2 transition-colors"
                          >
                            <Building2 className="w-3.5 h-3.5 text-brand" />
                            <span className="truncate">
                              {organizationContext?.name || 'Organization Console'}
                            </span>
                          </Link>
                        )}
                        {userProviders.slice(0, 4).map((p) =>
                          p.slug ? (
                            <Link
                              key={p.id}
                              href={providerRoutes(p.slug).dashboard}
                              className="flex items-center gap-2 px-2.5 py-2 rounded-lg text-xs font-medium text-ink-soft hover:text-ink hover:bg-panel-2 transition-colors"
                            >
                              <Building2 className="w-3.5 h-3.5 text-ink-mute" />
                              <span className="truncate">
                                {p.display_name || p.name || p.slug}
                              </span>
                            </Link>
                          ) : null
                        )}
                      </div>
                    )}

                    <div className="p-2">
                      <button
                        type="button"
                        onClick={handleLogout}
                        disabled={loggingOut}
                        className="w-full flex items-center gap-2 px-3 py-2 rounded-xl text-xs font-semibold text-bad hover:bg-bad/10 transition-colors cursor-pointer"
                      >
                        <LogOut className="w-4 h-4" />
                        <span>{loggingOut ? 'Signing out…' : 'Sign out'}</span>
                      </button>
                    </div>
                  </div>
                </>
              )}
            </div>
          </div>
        </header>

        {/* Main Content */}
        <main className="flex-1 min-w-0 p-4 sm:p-6 lg:p-8">
          <div className="max-w-7xl mx-auto">{children}</div>
        </main>
      </div>
    </div>
  );
}

function PlatformBootScreen({ label }: { label: string }) {
  return (
    <div className="min-h-[100dvh] bg-canvas text-ink flex flex-col items-center justify-center gap-4 p-6">
      <div className="relative flex items-center justify-center">
        <div className="w-14 h-14 border-2 border-brand/20 border-t-brand rounded-full animate-spin" />
        <div className="absolute inset-0 flex items-center justify-center">
          <TybuelMark size={24} />
        </div>
      </div>
      <p className="text-sm text-ink-soft tracking-wide">{label}</p>
    </div>
  );
}
