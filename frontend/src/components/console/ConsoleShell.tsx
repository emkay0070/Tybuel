'use client';

import { useEffect, useMemo } from 'react';
import Link from 'next/link';
import { usePathname, useRouter } from 'next/navigation';
import {
  LayoutDashboard,
  Building2,
  MapPin,
  Users,
  Settings,
  CreditCard,
  LogOut,
  ArrowLeft,
  Loader2,
} from 'lucide-react';
import { useRole } from '@/contexts/RoleContext';
import { providerRoutes } from '@/lib/routes';
import {
  ORGANIZATION_CONSOLE_ROUTE,
  ORGANIZATION_LOCATIONS_ROUTE,
  ORGANIZATION_PEOPLE_ROUTE,
  ORGANIZATION_SETTINGS_ROUTE,
  ORGANIZATION_SUBSCRIPTION_ROUTE,
  isOrganizationAdmin,
} from '@/lib/organization';
import { useOrganizationConsole } from '@/hooks/useOrganizationConsole';
import { TybuelMark } from '@/components/ui/TybuelLogo';

interface ConsoleNavItem {
  href: string;
  label: string;
  icon: typeof LayoutDashboard;
  exact?: boolean;
}

const NAV_ITEMS: ConsoleNavItem[] = [
  { href: ORGANIZATION_CONSOLE_ROUTE, label: 'Overview', icon: LayoutDashboard, exact: true },
  { href: `${ORGANIZATION_CONSOLE_ROUTE}/businesses`, label: 'Businesses', icon: Building2 },
  { href: ORGANIZATION_LOCATIONS_ROUTE, label: 'Locations', icon: MapPin },
  { href: ORGANIZATION_PEOPLE_ROUTE, label: 'People', icon: Users },
  { href: ORGANIZATION_SETTINGS_ROUTE, label: 'Settings', icon: Settings },
  { href: ORGANIZATION_SUBSCRIPTION_ROUTE, label: 'Subscription & Billing', icon: CreditCard },
];

/**
 * Organization Console shell.
 *
 * Access is re-verified against the server (`GET /v1/organization`) on every
 * entry — the Console renders only for an Organization owner/admin membership,
 * and a hidden link is never the control. Everyone else fails closed and is
 * returned to their authorized Provider Workspace.
 */
export default function ConsoleShell({ children }: { children: React.ReactNode }) {
  const pathname = usePathname();
  const router = useRouter();
  const { providerSlug, nextRoute, isLoading: isRoleLoading } = useRole();

  // Multi-membership principals need an Organization context header, which the
  // API client sources from localStorage — only persisted once RoleContext has
  // finished resolving. Gate the query on that so it never fires without it.
  const enabled = !isRoleLoading;
  const { data, isLoading } = useOrganizationConsole(enabled);

  const authorized = !!data && isOrganizationAdmin(data.context);

  const fallback = useMemo(() => {
    if (providerSlug) return providerRoutes(providerSlug).dashboard;
    if (nextRoute && nextRoute !== ORGANIZATION_CONSOLE_ROUTE) return nextRoute;
    return '/dashboard';
  }, [providerSlug, nextRoute]);

  useEffect(() => {
    if (!enabled || isLoading) return;
    if (!authorized) router.replace(fallback);
  }, [enabled, isLoading, authorized, fallback, router]);

  const handleLogout = () => {
    localStorage.removeItem('auth_token');
    router.push('/login');
  };

  if (!enabled || isLoading) {
    return <ConsoleBoot label="Verifying organization access…" />;
  }

  if (!authorized) {
    // Verification failed or access is not permitted. The effect above redirects;
    // fail closed with a neutral state rather than rendering the Console.
    return <ConsoleBoot label="Redirecting…" />;
  }

  const organization = data!.organization;
  const providers = organization.providers ?? [];

  const isActive = (item: ConsoleNavItem) =>
    item.exact
      ? pathname === item.href
      : pathname === item.href || pathname.startsWith(`${item.href}/`);

  return (
    <div className="min-h-[100dvh] bg-canvas text-ink flex flex-col lg:flex-row">
      {/* Sidebar (desktop) / header (mobile) */}
      <aside className="lg:w-68 lg:shrink-0 lg:sticky lg:top-0 lg:h-[100dvh] fluid-solid fluid-rail border-b lg:border-b-0 lg:border-r border-edge-soft">
        <div className="p-3.5 sm:p-4 lg:p-5 flex flex-col h-full">
          {/* Organization identity */}
          <div className="flex items-center justify-between gap-3 mb-3 lg:mb-5">
            <div className="flex items-center gap-2.5 min-w-0">
              <div className="w-9 h-9 lg:w-10 lg:h-10 rounded-xl flex items-center justify-center bg-panel-2 border border-edge shrink-0">
                <TybuelMark size={20} />
              </div>
              <div className="min-w-0">
                <p className="font-display text-sm font-bold tracking-tight truncate">
                  Organization Console
                </p>
                <p className="text-ink-mute text-[11px] truncate">{organization.name}</p>
              </div>
            </div>
            {providerSlug && (
              <Link
                href={providerRoutes(providerSlug).dashboard}
                className="lg:hidden inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg bg-panel-2 border border-edge text-xs font-medium text-ink-soft hover:text-ink shrink-0"
              >
                <ArrowLeft className="w-3.5 h-3.5" />
                Workspace
              </Link>
            )}
          </div>

          {/* Navigation */}
          <nav className="-mx-1 px-1 flex lg:block gap-1 overflow-x-auto scrollbar-hide lg:overflow-visible lg:space-y-1">
            {NAV_ITEMS.map((item) => {
              const active = isActive(item);
              const Icon = item.icon;
              return (
                <Link
                  key={item.href}
                  href={item.href}
                  className={`shrink-0 flex items-center gap-3 px-3 py-2.5 rounded-xl border transition-colors ${
                    active
                      ? 'fluid-clear text-ink border-brand/25'
                      : 'text-ink-soft hover:text-ink hover:bg-panel-2 border-transparent'
                  }`}
                >
                  <Icon className={`w-5 h-5 shrink-0 ${active ? 'text-brand-ink' : 'text-ink-mute'}`} />
                  <span className={`text-sm whitespace-nowrap ${active ? 'font-semibold' : 'font-normal'}`}>
                    {item.label}
                  </span>
                </Link>
              );
            })}
          </nav>

          {/* Businesses quick list (desktop only) */}
          {providers.length > 0 && (
            <div className="hidden lg:block mt-6">
              <p className="px-3 mb-2 text-[11px] uppercase tracking-widest text-ink-mute font-mono">
                Businesses
              </p>
              <div className="space-y-0.5 max-h-72 overflow-y-auto pr-1">
                {providers.map((provider) => (
                  <Link
                    key={provider.id}
                    href={provider.slug ? providerRoutes(provider.slug).dashboard : '#'}
                    className="flex items-center gap-2.5 px-3 py-2 rounded-lg text-ink-soft hover:text-ink hover:bg-panel-2 transition-colors"
                  >
                    <span className="w-1.5 h-1.5 rounded-full bg-brand/60 shrink-0" />
                    <span className="text-sm truncate">
                      {provider.display_name || provider.slug || 'Business'}
                    </span>
                  </Link>
                ))}
              </div>
            </div>
          )}

          <div className="hidden lg:block mt-auto pt-4 lg:pt-6 space-y-1 border-t border-edge-soft">
            {providerSlug && (
              <Link
                href={providerRoutes(providerSlug).dashboard}
                className="flex items-center gap-3 px-3 py-2.5 rounded-xl text-ink-soft hover:text-ink hover:bg-panel-2 border border-transparent transition-colors"
              >
                <ArrowLeft className="w-5 h-5 text-ink-mute shrink-0" />
                <span className="text-sm whitespace-nowrap">Back to workspace</span>
              </Link>
            )}
            <button
              onClick={handleLogout}
              className="w-full flex items-center gap-3 px-3 py-2.5 rounded-xl text-ink-soft hover:text-bad hover:bg-bad/10 transition-colors cursor-pointer"
            >
              <LogOut className="w-5 h-5 shrink-0" />
              <span className="text-sm whitespace-nowrap">Logout</span>
            </button>
          </div>
        </div>
      </aside>

      {/* Content */}
      <main className="flex-1 min-w-0 overflow-x-hidden">
        <div className="px-3.5 py-4 sm:p-6 lg:p-8 max-w-6xl mx-auto">{children}</div>
      </main>
    </div>
  );
}

function ConsoleBoot({ label }: { label: string }) {
  return (
    <div className="min-h-[100dvh] flex flex-col items-center justify-center gap-4 bg-canvas">
      <Loader2 className="w-12 h-12 text-brand-ink animate-spin" />
      <p className="text-ink-soft text-sm">{label}</p>
    </div>
  );
}
