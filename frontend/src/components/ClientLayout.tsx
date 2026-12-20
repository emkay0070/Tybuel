'use client';

import { useEffect } from 'react';

import { motion, AnimatePresence, useReducedMotion } from 'framer-motion';
import Link from 'next/link';
import { usePathname, useRouter } from 'next/navigation';
import { Wallet, Calendar, User, Scissors, LogOut, Home, Sparkles } from 'lucide-react';
import { usePortalAuth } from '@/contexts/PortalAuthContext';
import { usePortalBrand } from '@/contexts/PortalBrandContext';
import { TybuelMark } from '@/components/ui/TybuelLogo';

interface ClientLayoutProps {
  children: React.ReactNode;
}

const navItems = [
  { icon: Home, label: 'Today', href: '/portal/home' },
  { icon: Sparkles, label: 'Explore', href: '/portal/discover' },
  { icon: Calendar, label: 'Book', href: '/portal/bookings' },
  { icon: Wallet, label: 'Rewards', href: '/portal/wallet' },
  { icon: User, label: 'Me', href: '/portal/profile' },
];

export default function ClientLayout({ children }: ClientLayoutProps) {
  const pathname = usePathname();
  const reduceMotion = useReducedMotion();
  const router = useRouter();
  const { customer, salon, logout, isLoading } = usePortalAuth();
  const { brand } = usePortalBrand();

  const handleLogout = async () => {
    await logout();
    router.push('/portal/login');
  };

  const isAuthPage = ['/portal/login', '/portal/create-account'].includes(pathname);

  useEffect(() => {
    if (!isLoading && !customer && !isAuthPage) {
      router.push('/portal/login?message=Please+log+in+to+continue');
    }
  }, [isLoading, customer, isAuthPage, router]);

  if (isAuthPage) {
    return <main className="min-h-screen bg-canvas font-sans text-ink selection:bg-brand/30">{children}</main>;
  }

  // If not on auth page and not loaded/no customer, don't flash the UI
  if (isLoading || !customer) {
    return (
      <div className="min-h-[100dvh] bg-canvas flex items-center justify-center">
        <div className="text-ink">Loading...</div>
      </div>
    );
  }

  return (
    <div className="min-h-[100dvh] bg-canvas font-sans text-ink selection:bg-brand/30 flex flex-col overflow-x-hidden">
      {/* Top Navigation */}
      <header className="sticky top-0 z-50 fluid-frost border-b">
        <div className="max-w-6xl mx-auto px-4 sm:px-6 h-16 sm:h-20 flex items-center justify-between">

          {/* Logo Area */}
          <Link href="/portal/home" className="flex items-center gap-3">
            {brand?.brand?.logo ? (
              <img 
                src={brand.brand.logo} 
                alt={salon?.name || 'Salon Logo'} 
                className="w-10 h-10 rounded-xl object-cover shadow-md border border-edge-soft"
              />
            ) : (
              <div className="w-10 h-10 rounded-xl flex items-center justify-center shadow-md bg-panel-2 border border-edge">
                <TybuelMark size={24} />
              </div>
            )}
            <div className="flex flex-col">
              <span 
                className="font-display text-xl font-bold tracking-tight"
                style={{ color: 'var(--brand-primary, var(--ink))' }}
              >
                {salon?.name || 'TYBUEL Space'}
              </span>
            </div>
          </Link>

          {/* Desktop Nav */}
          <nav className="hidden md:flex items-center gap-1 bg-panel p-1 rounded-full border border-edge-soft shadow-sm">
            {navItems.map(item => {
              const isActive = pathname.startsWith(item.href);
              return (
                <Link
                  key={item.href}
                  href={item.href}
                  className="flex items-center gap-2 px-5 py-2 rounded-full text-sm font-medium transition-all"
                  style={{
                    backgroundColor: isActive ? 'var(--brand-primary, var(--brand))' : 'transparent',
                    color: isActive ? 'var(--on-brand)' : 'var(--ink-soft)',
                  }}
                  onMouseEnter={(e) => {
                    if (!isActive) {
                      e.currentTarget.style.backgroundColor = 'color-mix(in oklab, var(--brand-primary, var(--brand)) 15%, transparent)';
                      e.currentTarget.style.color = 'var(--brand-primary, var(--brand))';
                    }
                  }}
                  onMouseLeave={(e) => {
                    if (!isActive) {
                      e.currentTarget.style.backgroundColor = 'transparent';
                      e.currentTarget.style.color = 'var(--ink-soft)';
                    }
                  }}
                >
                  <item.icon className="w-4 h-4" />
                  {item.label}
                </Link>
              );
            })}
          </nav>

          {/* User / Actions */}
          <div className="hidden md:flex items-center gap-4">
            <button
              onClick={handleLogout}
              className="flex items-center gap-2 px-4 py-2 rounded-full text-sm font-medium text-ink-soft hover:text-bad hover:bg-bad/10 transition-all"
            >
              <LogOut className="w-4 h-4" />
              Logout
            </button>
            <div className="w-10 h-10 rounded-full bg-panel-2 border border-edge flex items-center justify-center overflow-hidden hover:border-brand/40 transition-colors cursor-pointer shadow-sm">
              <User className="w-5 h-5 text-ink-soft" />
            </div>
          </div>

        </div>
      </header>

      {/* Main Content */}
      <main className="flex-1 min-w-0 overflow-x-hidden max-w-6xl w-full mx-auto px-4 sm:px-6 py-8 pb-[calc(5rem+var(--dock-gap))] md:pb-12">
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
      </main>

      {/* Mobile Bottom Navigation */}
      <nav className="md:hidden fixed z-40 fluid-dock fluid-frost border">
        <div className="flex items-center justify-around min-h-16">
          {navItems.map((item) => {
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
        </div>
      </nav>
    </div>
  );
}
