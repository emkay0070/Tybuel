'use client';

import { useEffect, useState } from 'react';
import Link from 'next/link';
import { ArrowUpRight, CircleAlert, UserRound } from 'lucide-react';
import { motion } from 'framer-motion';
import { Provider, Theme, Brand, Colors } from '@/services/PublicProviderExperienceResolver';
import { apiClient } from '@/lib/api-client';
import { MediaImage } from '@/components/ui/MediaImage';

interface Specialist { id: string; name: string; handle?: string | null; role?: string; specialties?: string[]; photo_url?: string | null; photo?: string | null }
interface SpecialistsSectionProps { provider: Provider; theme: Theme; brand: Brand; colors: Colors; bookingUrl: string }

export default function SpecialistsSection({ provider, theme, brand, colors, bookingUrl }: SpecialistsSectionProps) {
  const [specialists, setSpecialists] = useState<Specialist[]>([]);
  const [loading, setLoading] = useState(true);
  const [failed, setFailed] = useState(false);
  const location = provider.locations?.find(row => row.is_primary) || provider.locations?.[0];

  useEffect(() => {
    let active = true;
    apiClient.getAssignableSpecialists(provider.id, location?.id)
      .then((rows: Specialist[]) => {
        if (!active) return;
        const unique = new Map<string, Specialist>();
        (Array.isArray(rows) ? rows : []).forEach(item => { if (item?.id && !unique.has(String(item.id))) unique.set(String(item.id), item); });
        setSpecialists([...unique.values()]);
      })
      .catch(() => { if (active) setFailed(true); })
      .finally(() => { if (active) setLoading(false); });
    return () => { active = false; };
  }, [provider.id, location?.id]);

  return <section id="team" className="border-b px-5 py-16 sm:px-8 sm:py-20" style={{ background: 'var(--public-background)', color: 'var(--public-text)', borderColor: 'var(--public-border)', fontFamily: 'var(--font-body)' }}>
    <div className="mx-auto max-w-6xl"><div className="mb-8"><p className="text-xs font-semibold uppercase tracking-[0.2em]" style={{ color: 'var(--public-accent-ink)' }}>The people behind your experience</p><h2 className="mt-2 text-4xl font-semibold tracking-tight sm:text-6xl" style={{ fontFamily: 'var(--font-heading)' }}>Meet your next favourite.</h2>{location && <p className="mt-2 text-sm sm:text-base" style={{ color: 'var(--public-muted)' }}>Discover the professionals at {location.name}.</p>}</div>
      {loading ? <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">{[0,1,2].map(i => <div key={i} className="aspect-[.82] animate-pulse rounded-3xl" style={{ background: 'var(--public-surface)' }} />)}</div>
        : failed ? <div role="alert" className="flex items-start gap-3 rounded-2xl border p-6 text-sm" style={{ background: 'var(--public-surface)', borderColor: 'var(--public-border)', color: 'var(--public-muted)' }}><CircleAlert className="h-5 w-5 shrink-0" style={{ color: colors.primary }} />The team list is temporarily unavailable. Booking availability is checked when you choose a service and time.</div>
        : specialists.length === 0 ? <div className="rounded-2xl border p-6 text-sm" style={{ background: 'var(--public-surface)', borderColor: 'var(--public-border)', color: 'var(--public-muted)' }}>No professionals are currently listed for this location.</div>
        : <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">{specialists.map((specialist, index) => <motion.article key={specialist.id} initial={{ opacity: 0, y: 12 }} whileInView={{ opacity: 1, y: 0 }} viewport={{ once: true }} transition={{ delay: Math.min(index * .04, .2) }} className="group overflow-hidden rounded-3xl border p-2.5" style={{ background: 'var(--public-surface)', borderColor: 'var(--public-border)', borderRadius: theme.border_radius }}>
          <Link href={`/specialists/${encodeURIComponent(specialist.handle || specialist.id)}`} className="relative block aspect-[.9] overflow-hidden rounded-[calc(var(--radius,1.5rem)-.5rem)]" aria-label={`View ${specialist.name}'s profile`} style={{ background: `color-mix(in srgb, ${colors.primary} 10%, var(--public-background))` }}>
            {specialist.photo_url || specialist.photo ? <MediaImage src={specialist.photo_url || specialist.photo || ''} alt={specialist.name} className="h-full w-full object-cover transition duration-500 group-hover:scale-[1.025]" /> : <span className="flex h-full w-full items-center justify-center text-5xl font-semibold" style={{ color: 'var(--public-accent-ink)' }}>{specialist.name.trim().split(/\s+/).slice(0,2).map(part => part[0]).join('').toUpperCase() || <UserRound />}</span>}
          </Link>
          <div className="flex items-start justify-between gap-3 px-1.5 pb-1 pt-3"><div className="min-w-0"><h3 className="truncate text-lg font-semibold" style={{ fontFamily: 'var(--font-heading)' }}>{specialist.name}</h3><p className="mt-1 text-sm" style={{ color: 'var(--public-muted)' }}>{specialist.role || provider.business_category?.default_specialist_label || 'Professional'}</p></div><Link aria-label={`Book with ${specialist.name}`} href={`${bookingUrl}?specialist_id=${encodeURIComponent(specialist.id)}${location?.id ? `&location_id=${encodeURIComponent(location.id)}` : ''}`} className="mt-1 rounded-full p-2 transition hover:opacity-70" style={{ color: 'var(--public-accent-ink)' }}><ArrowUpRight className="h-5 w-5" /></Link></div>
        </motion.article>)}</div>}
    </div>
  </section>;
}
