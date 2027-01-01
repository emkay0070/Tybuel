'use client';

import { useEffect, useState } from 'react';
import Link from 'next/link';
import { ArrowRight, CircleAlert, UserRound } from 'lucide-react';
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
    <div className="mx-auto max-w-6xl"><div className="mb-9"><p className="text-xs font-semibold uppercase tracking-[0.2em]" style={{ color: 'var(--public-accent-ink)' }}>The people behind your visit</p><h2 className="mt-2 text-3xl font-semibold sm:text-4xl" style={{ fontFamily: 'var(--font-heading)' }}>Meet the team</h2>{location && <p className="mt-2 text-sm" style={{ color: 'var(--public-muted)' }}>Professionals available at {location.name}</p>}</div>
      {loading ? <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">{[0,1,2].map(i => <div key={i} className="h-48 animate-pulse rounded-3xl border" style={{ background: 'var(--public-surface)', borderColor: 'var(--public-border)' }} />)}</div>
        : failed ? <div role="alert" className="flex items-start gap-3 rounded-3xl border p-6 text-sm" style={{ background: 'var(--public-surface)', borderColor: 'var(--public-border)', color: 'var(--public-muted)' }}><CircleAlert className="h-5 w-5 shrink-0" style={{ color: colors.primary }} />The team list is temporarily unavailable. Booking availability is checked when you choose a service and time.</div>
        : specialists.length === 0 ? <div className="rounded-3xl border p-6 text-sm" style={{ background: 'var(--public-surface)', borderColor: 'var(--public-border)', color: 'var(--public-muted)' }}>No professionals are currently listed for this location.</div>
        : <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">{specialists.map((specialist, index) => <motion.article key={specialist.id} initial={{ opacity: 0, y: 12 }} whileInView={{ opacity: 1, y: 0 }} viewport={{ once: true }} transition={{ delay: Math.min(index * .04, .2) }} className="flex items-center gap-4 rounded-3xl border p-5" style={{ background: 'var(--public-surface)', borderColor: 'var(--public-border)', borderRadius: theme.border_radius }}>
          {specialist.photo_url || specialist.photo ? <MediaImage src={specialist.photo_url || specialist.photo || ''} alt={specialist.name} className="h-16 w-16 shrink-0 rounded-2xl object-cover" /> : <span className="flex h-16 w-16 shrink-0 items-center justify-center rounded-2xl text-lg font-semibold" style={{ color: 'var(--public-accent-ink)', background: `color-mix(in srgb, ${colors.primary} 12%, var(--public-surface))` }}>{specialist.name.trim().split(/\s+/).slice(0,2).map(part => part[0]).join('').toUpperCase() || <UserRound />}</span>}
          <div className="min-w-0 flex-1"><h3 className="truncate font-semibold" style={{ fontFamily: 'var(--font-heading)' }}>{specialist.name}</h3><p className="mt-1 truncate text-sm" style={{ color: 'var(--public-muted)' }}>{specialist.role || provider.business_category?.default_specialist_label || 'Professional'}</p><Link href={`/specialists/${encodeURIComponent(specialist.handle || specialist.id)}`} className="mt-3 inline-flex items-center gap-1.5 text-sm font-semibold" style={{ color: 'var(--public-accent-ink)' }}>View profile <ArrowRight className="h-3.5 w-3.5" /></Link></div>
          <Link aria-label={`Book with ${specialist.name}`} href={`${bookingUrl}?specialist_id=${encodeURIComponent(specialist.id)}${location?.id ? `&location_id=${encodeURIComponent(location.id)}` : ''}`} className="rounded-full p-2.5 transition hover:opacity-75" style={{ background: `color-mix(in srgb, ${colors.primary} 12%, var(--public-surface))`, color: 'var(--public-accent-ink)' }}><ArrowRight className="h-4 w-4" /></Link>
        </motion.article>)}</div>}
    </div>
  </section>;
}
