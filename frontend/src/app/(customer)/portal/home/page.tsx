'use client';

import { MediaImage } from '@/components/ui/MediaImage';
import { motion, useReducedMotion } from 'framer-motion';
import {
  ArrowRight,
  Calendar,
  Car,
  ChevronRight,
  Clock,
  Flower,
  Hand,
  Heart,
  Repeat,
  Scissors,
  Sparkles,
  Wallet,
  type LucideIcon,
} from 'lucide-react';
import Link from 'next/link';
import { usePortalAuth } from '@/contexts/PortalAuthContext';
import { portalApiClient } from '@/lib/portal-api-client';
import { useQuery } from '@tanstack/react-query';
import { ErrorState } from '@/components/ui/error-state';
import { Skeleton } from '@/components/ui/skeleton';
import { PortalAvatarBell } from '@/components/portal/PortalAvatarBell';

/* ── helpers ─────────────────────────────────────────────────────────── */

/** Shape returned by GET /portal/bookings (upcoming and history items). */
interface PortalBooking {
  id: string;
  provider_id?: string | null;
  date: string;
  time?: string | null;
  status?: string;
  service?: { id?: string; name?: string; price?: number | string | null } | null;
  staff?: { name?: string } | null;
  salon?: { id?: string; name?: string } | null;
}

interface CategoryItem {
  id?: string;
  slug?: string;
  name?: string;
  icon?: string;
}

interface SpecialistItem {
  id?: string;
  name?: string;
  headline?: string;
  specialties?: string[];
  photo?: string;
  photo_url?: string;
}

interface SalonItem {
  id?: string;
  name?: string;
  display_name?: string;
  city?: string;
  logo?: string;
  logo_url?: string | null;
}

function formatLongDate(dateStr?: string): string {
  if (!dateStr) return '';
  const d = new Date(dateStr.length === 10 ? `${dateStr}T00:00:00` : dateStr);
  if (isNaN(d.getTime())) return dateStr;
  return d.toLocaleDateString('en-GB', { day: 'numeric', month: 'long' });
}

function formatTime(timeStr?: string | null): string {
  if (!timeStr) return '';
  const m = /^(\d{1,2}):(\d{2})/.exec(timeStr);
  if (m) {
    const hour = parseInt(m[1], 10);
    const suffix = hour >= 12 ? 'PM' : 'AM';
    const h12 = hour % 12 || 12;
    return `${h12}:${m[2]} ${suffix}`;
  }
  const d = new Date(timeStr);
  if (isNaN(d.getTime())) return timeStr;
  return d.toLocaleTimeString('en-US', { hour: '2-digit', minute: '2-digit', hour12: true });
}

function formatPrice(price?: number | string | null): string {
  if (price == null || price === '') return '';
  const n = Number(price);
  if (!isFinite(n)) return '';
  return `UGX ${n.toLocaleString('en-UG', { minimumFractionDigits: 0, maximumFractionDigits: 0 })}`;
}

function upcomingEyebrow(dateStr: string): string {
  const today = new Date();
  today.setHours(0, 0, 0, 0);
  const d = new Date(`${dateStr.length === 10 ? dateStr : dateStr.slice(0, 10)}T00:00:00`);
  if (isNaN(d.getTime())) return 'COMING UP';
  const diff = Math.round((d.getTime() - today.getTime()) / 86_400_000);
  if (diff <= 0) return 'COMING UP TODAY';
  if (diff === 1) return 'COMING UP TOMORROW';
  return `COMING UP ${d
    .toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric' })
    .toUpperCase()}`;
}

function getGreeting(): string {
  const hour = new Date().getHours();
  if (hour < 12) return 'Good morning';
  if (hour < 18) return 'Good afternoon';
  return 'Good evening';
}

// The portal UI sends `?service_id=…&provider_id=…` — the booking flow reads
// exactly these params (it ignores legacy `service`/`staff`/`reschedule` ones).
function rebookHref(booking: PortalBooking): string {
  const params = new URLSearchParams();
  if (booking?.service?.id) params.set('service_id', booking.service.id);
  if (booking?.provider_id) params.set('provider_id', booking.provider_id);
  const qs = params.toString();
  return `/portal/bookings/new${qs ? `?${qs}` : ''}`;
}

const CATEGORY_ICONS: Record<string, LucideIcon> = {
  scissors: Scissors,
  barber: Scissors,
  hand: Hand,
  flower: Flower,
  heart: Heart,
  car: Car,
};

const BRAND_GRADIENT =
  'linear-gradient(135deg, var(--brand-primary, var(--brand)), var(--brand-secondary, var(--brand-2)))';
const BRAND_GRADIENT_ALT =
  'linear-gradient(135deg, var(--brand-secondary, var(--brand-2)), var(--brand-primary, var(--brand)))';

/* ── page ────────────────────────────────────────────────────────────── */

export default function PortalHomePage() {
  const { customer, isLoading: authLoading } = usePortalAuth();
  const reduceMotion = useReducedMotion();

  const fade = (delay = 0) => ({
    initial: { opacity: 0, y: 20 },
    animate: { opacity: 1, y: 0 },
    transition: { duration: reduceMotion ? 0 : 0.5, delay: reduceMotion ? 0 : delay },
  });

  // Primary state driver: works for every account (the legacy /portal/home
  // payload is location-gated and returns an empty state otherwise).
  const {
    data: bookingsData,
    isLoading: bookingsLoading,
    error: bookingsError,
    refetch,
  } = useQuery({
    queryKey: ['portal-bookings', 'summary'],
    queryFn: () => portalApiClient.get('/portal/bookings'),
    enabled: !!customer,
    retry: 1,
  });

  const { data: categoriesData } = useQuery({
    queryKey: ['portal-home-categories'],
    queryFn: () => portalApiClient.get('/business-categories'),
    staleTime: 10 * 60 * 1000,
    retry: 1,
  });

  const { data: specialistsData } = useQuery({
    queryKey: ['portal-home-specialists'],
    queryFn: () => portalApiClient.get('/specialists'),
    staleTime: 5 * 60 * 1000,
    retry: 1,
  });

  const { data: salonsData } = useQuery({
    queryKey: ['portal-home-salons'],
    queryFn: () => portalApiClient.get('/salons'),
    staleTime: 5 * 60 * 1000,
    retry: 1,
  });

  if (authLoading || bookingsLoading) {
    return (
      <div className="space-y-6">
        <div className="space-y-2">
          <Skeleton className="h-4 w-40 rounded-lg" />
          <Skeleton className="h-9 w-64 rounded-xl" />
        </div>
        <Skeleton className="h-56 w-full rounded-3xl" />
        <div className="grid grid-cols-4 gap-3">
          <Skeleton className="h-24 rounded-2xl" />
          <Skeleton className="h-24 rounded-2xl" />
          <Skeleton className="h-24 rounded-2xl" />
          <Skeleton className="h-24 rounded-2xl" />
        </div>
        <Skeleton className="h-40 w-full rounded-2xl" />
      </div>
    );
  }

  if (bookingsError) {
    return (
      <div className="py-12">
        <ErrorState
          title="Unable to load your home"
          description="Something went wrong loading your visits. Please try again."
          onRetry={() => refetch()}
        />
      </div>
    );
  }

  const upcoming: PortalBooking[] = bookingsData?.upcoming || [];
  const history: PortalBooking[] = bookingsData?.history || [];
  const nextBooking = upcoming[0];
  const lastVisit = history[0];

  const categories: CategoryItem[] = categoriesData?.data || [];
  const specialists: SpecialistItem[] = specialistsData?.data || [];
  const salons: SalonItem[] = salonsData?.data || [];

  const professionals = [
    ...specialists.slice(0, 3).map((s) => ({
      key: `s-${s.id}`,
      name: s.name || 'Specialist',
      sub: s.headline || s.specialties?.[0] || 'Specialist',
      photo: s.photo_url || s.photo,
    })),
    ...salons.slice(0, 1).map((p) => ({
      key: `p-${p.id}`,
      name: p.display_name || p.name || 'Business',
      sub: p.city || 'Salon',
      photo: p.logo_url || p.logo,
    })),
  ].slice(0, 4);

  const quickActions = [
    { icon: Calendar, label: 'Book now', href: '/portal/bookings/new' },
    { icon: Clock, label: 'My visits', href: '/portal/bookings' },
    { icon: Heart, label: 'Saved', href: '/portal/favorites' },
    { icon: Wallet, label: 'Wallet', href: '/portal/wallet' },
  ];

  const firstName = customer?.name?.trim().split(' ')[0] || 'there';
  const dateLine = new Date().toLocaleDateString('en-US', {
    weekday: 'long',
    month: 'long',
    day: 'numeric',
  });

  return (
    <div className="space-y-6">
      {/* Scrollable strips (categories, book again) keep native scrolling but hide the track */}
      <style>{`
        .home-strip { scrollbar-width: none; }
        .home-strip::-webkit-scrollbar { display: none; }
      `}</style>

      {/* Greeting — small avatar + bell on mobile (desktop header has its own) */}
      <motion.div {...fade(0)} className="flex items-start justify-between gap-4">
        <div>
          <p className="text-sm text-ink-soft mb-1">{dateLine}</p>
          <h1 className="text-3xl sm:text-4xl font-bold text-ink font-display">
            {getGreeting()}, {firstName}.
          </h1>
        </div>
        <div className="md:hidden shrink-0 pt-1">
          <PortalAvatarBell />
        </div>
      </motion.div>

      {/* Dynamic card — reflects the customer's actual situation */}
      <motion.div
        {...fade(0.1)}
        className="bg-panel border border-edge rounded-3xl overflow-hidden flex flex-col sm:flex-row"
      >
        <div className="flex-1 p-6 sm:p-8 flex flex-col justify-between gap-6">
          <div className="space-y-2">
            {nextBooking ? (
              <>
                <p className="text-[11px] font-semibold tracking-[0.18em] text-ink-mute uppercase">
                  {upcomingEyebrow(nextBooking.date)}
                </p>
                <h2 className="text-2xl sm:text-3xl font-bold text-ink font-display">
                  Time for a fresh look.
                </h2>
                <p className="text-sm font-medium text-ink">{nextBooking.service?.name}</p>
                <p className="text-sm text-ink-soft">
                  {formatTime(nextBooking.time)} ·{' '}
                  {nextBooking.salon?.name || nextBooking.staff?.name || 'Your salon'}
                </p>
              </>
            ) : lastVisit ? (
              <>
                <p className="text-[11px] font-semibold tracking-[0.18em] text-ink-mute uppercase">
                  PICK UP WHERE YOU LEFT OFF
                </p>
                <h2 className="text-2xl sm:text-3xl font-bold text-ink font-display">
                  Ready for another visit?
                </h2>
                <p className="text-sm font-medium text-ink">{lastVisit.service?.name}</p>
                <p className="text-sm text-ink-soft">
                  Last visit · {formatLongDate(lastVisit.date)}
                  {lastVisit.service?.price != null && ` · ${formatPrice(lastVisit.service.price)}`}
                </p>
              </>
            ) : (
              <>
                <p className="text-[11px] font-semibold tracking-[0.18em] text-ink-mute uppercase">
                  THE TYBUEL EXPERIENCE
                </p>
                <h2 className="text-2xl sm:text-3xl font-bold text-ink font-display">
                  Your time. Your beauty.
                </h2>
                <p className="text-sm text-ink-soft">
                  Discover services and professionals around you.
                </p>
              </>
            )}
          </div>
          <Link
            href={
              nextBooking
                ? '/portal/bookings'
                : lastVisit
                  ? rebookHref(lastVisit)
                  : '/portal/discover'
            }
            className="inline-flex items-center gap-2 self-start rounded-full px-5 py-2.5 text-sm font-semibold transition-opacity hover:opacity-90"
            style={{
              backgroundColor: 'var(--brand-primary, var(--brand))',
              color: 'var(--brand-on, #fff)',
            }}
          >
            {nextBooking ? 'View booking' : lastVisit ? 'Book again' : 'Explore now'}
            <ArrowRight className="w-4 h-4" aria-hidden="true" />
          </Link>
        </div>
        <div
          aria-hidden="true"
          className="relative sm:w-56 h-32 sm:h-auto shrink-0 flex items-center justify-center"
          style={{ background: BRAND_GRADIENT }}
        >
          <div className="absolute inset-0 opacity-10" style={{ background: 'radial-gradient(circle at 30% 20%, #fff 0%, transparent 60%)' }} />
          {nextBooking ? (
            <Calendar className="w-20 h-20 text-white/30 relative" />
          ) : lastVisit ? (
            <Repeat className="w-20 h-20 text-white/30 relative" />
          ) : (
            <Sparkles className="w-20 h-20 text-white/30 relative" />
          )}
        </div>
      </motion.div>

      {/* Quick actions */}
      <motion.div {...fade(0.2)} className="grid grid-cols-4 gap-3">
        {quickActions.map((action) => (
          <Link
            key={action.label}
            href={action.href}
            className="flex flex-col items-center gap-2 rounded-2xl bg-panel border border-edge p-4 text-center hover:border-brand/40 transition-colors"
          >
            <span className="w-11 h-11 rounded-xl bg-panel-2 border border-edge flex items-center justify-center">
              <action.icon
                className="w-5 h-5"
                style={{ color: 'var(--brand-primary, var(--brand))' }}
                aria-hidden="true"
              />
            </span>
            <span className="text-xs sm:text-sm font-medium text-ink">{action.label}</span>
          </Link>
        ))}
      </motion.div>

      {/* Explore by category */}
      {categories.length > 0 && (
        <motion.section {...fade(0.3)}>
          <SectionHeader title="Explore by category" action={{ label: 'See all', href: '/portal/discover' }} />
          <div className="home-strip flex gap-3 overflow-x-auto pb-1 -mx-1 px-1">
            {categories.map((category, index) => {
              const Icon = CATEGORY_ICONS[category.icon ?? ''] || Sparkles;
              return (
                <Link
                  key={category.id || category.slug}
                  href="/portal/discover"
                  className="flex-shrink-0 w-28 group"
                >
                  <div
                    className="h-24 rounded-2xl flex items-center justify-center border border-edge group-hover:opacity-90 transition-opacity"
                    style={{ background: index % 2 === 0 ? BRAND_GRADIENT : BRAND_GRADIENT_ALT }}
                  >
                    <Icon className="w-9 h-9 text-white/70" aria-hidden="true" />
                  </div>
                  <p className="text-xs font-medium text-ink mt-2 text-center">{category.name}</p>
                </Link>
              );
            })}
          </div>
        </motion.section>
      )}

      {/* Book again — only when real history exists */}
      {history.length > 0 && (
        <motion.section {...fade(0.35)}>
          <SectionHeader title="Book again" action={{ label: 'History', href: '/portal/bookings' }} />
          <div className="home-strip flex gap-3 overflow-x-auto pb-1 -mx-1 px-1">
            {history.slice(0, 6).map((booking) => (
              <Link
                key={booking.id}
                href={rebookHref(booking)}
                className="flex-shrink-0 w-56 rounded-2xl bg-panel border border-edge p-4 hover:border-brand/40 transition-colors"
              >
                <p className="font-semibold text-ink text-sm truncate">{booking.service?.name}</p>
                <p className="text-xs text-ink-soft mt-1">
                  Last visit · {formatLongDate(booking.date)}
                </p>
                {booking.service?.price != null && (
                  <p
                    className="text-xs font-semibold mt-3"
                    style={{ color: 'var(--brand-primary, var(--brand))' }}
                  >
                    {formatPrice(booking.service.price)}
                  </p>
                )}
              </Link>
            ))}
          </div>
        </motion.section>
      )}

      {/* Discover professionals */}
      {professionals.length > 0 && (
        <motion.section {...fade(0.4)}>
          <SectionHeader title="Discover professionals" action={{ label: 'Explore', href: '/portal/discover' }} />
          <div className="grid grid-cols-2 sm:grid-cols-4 gap-3">
            {professionals.map((item) => (
              <Link
                key={item.key}
                href="/portal/discover"
                className="rounded-2xl bg-panel border border-edge p-4 flex flex-col items-center text-center gap-2 hover:border-brand/40 transition-colors"
              >
                {item.photo ? (
                  <MediaImage
                    src={item.photo}
                    alt=""
                    className="w-14 h-14 rounded-full object-cover border border-edge"
                  />
                ) : (
                  <span className="w-14 h-14 rounded-full bg-panel-2 border border-edge flex items-center justify-center text-lg font-semibold text-ink">
                    {item.name.charAt(0).toUpperCase()}
                  </span>
                )}
                <span className="text-sm font-semibold text-ink truncate w-full">{item.name}</span>
                <span className="text-xs text-ink-soft truncate w-full">{item.sub}</span>
                <span className="text-xs font-medium" style={{ color: 'var(--brand-primary, var(--brand))' }}>
                  Explore profiles
                </span>
              </Link>
            ))}
          </div>
        </motion.section>
      )}
    </div>
  );
}

/* ── local pieces ────────────────────────────────────────────────────── */

function SectionHeader({
  title,
  action,
}: {
  title: string;
  action?: { label: string; href: string };
}) {
  return (
    <div className="flex items-center justify-between mb-3">
      <h2 className="text-lg font-bold text-ink">{title}</h2>
      {action && (
        <Link
          href={action.href}
          className="text-sm font-medium flex items-center gap-1 hover:opacity-80 transition-opacity"
          style={{ color: 'var(--brand-primary, var(--brand))' }}
        >
          {action.label}
          <ChevronRight className="w-4 h-4" aria-hidden="true" />
        </Link>
      )}
    </div>
  );
}
