'use client';

import { useEffect, useMemo, useState } from 'react';
import Link from 'next/link';
import { ArrowRight, CircleAlert, Clock } from 'lucide-react';
import { motion } from 'framer-motion';
import { Provider, Theme, Brand, Colors } from '@/services/PublicProviderExperienceResolver';
import { apiClient } from '@/lib/api-client';
import { formatCurrency } from '@/lib/currency';

interface Service { id: string; name: string; description?: string; price: number; duration: number; category?: string; currency?: string; location_id?: string }
interface ServicesSectionProps { provider: Provider; theme: Theme; brand: Brand; colors: Colors; bookingUrl: string }

export default function ServicesSection({ provider, theme, brand, colors, bookingUrl }: ServicesSectionProps) {
  const [services, setServices] = useState<Service[]>([]);
  const [loading, setLoading] = useState(true);
  const [failed, setFailed] = useState(false);
  const [category, setCategory] = useState('All services');
  const location = provider.locations?.find(row => row.is_primary) || provider.locations?.[0];
  const categories = useMemo(() => ['All services', ...new Set(services.map(row => row.category).filter((value): value is string => !!value))], [services]);
  const visibleServices = category === 'All services' ? services : services.filter(row => row.category === category);

  useEffect(() => {
    let active = true;
    async function load() {
      setLoading(true); setFailed(false);
      try {
        if (!location?.id) { if (active) setServices([]); return; }
        const rows = await apiClient.getPublicBranchServices(provider.id, location.id);
        if (active) setServices(rows);
      } catch { if (active) setFailed(true); }
      finally { if (active) setLoading(false); }
    }
    load();
    return () => { active = false; };
  }, [provider.id, location?.id]);

  return <section id="services" className="border-b px-5 py-16 sm:px-8 sm:py-20" style={{ background: 'var(--public-surface)', color: 'var(--public-text)', borderColor: 'var(--public-border)', fontFamily: 'var(--font-body)' }}>
    <div className="mx-auto max-w-6xl">
      <div className="mb-8 flex flex-wrap items-end justify-between gap-4"><div><p className="text-xs font-semibold uppercase tracking-[0.2em]" style={{ color: 'var(--public-accent-ink)' }}>The service menu</p><h2 className="mt-2 text-4xl font-semibold tracking-tight sm:text-6xl" style={{ fontFamily: 'var(--font-heading)' }}>Made for you.</h2><p className="mt-2 text-sm sm:text-base" style={{ color: 'var(--public-muted)' }}>{location ? `Explore services at ${location.name}.` : 'Explore available services.'}</p></div><Link href={bookingUrl} className="hidden items-center gap-2 rounded-full border px-4 py-2 text-sm font-semibold transition hover:opacity-75 sm:inline-flex" style={{ borderColor: 'var(--public-border)', color: 'var(--public-text)' }}>All booking times <ArrowRight className="h-4 w-4" /></Link></div>
      {loading ? <div className="space-y-4" aria-label="Loading services">{[0,1,2].map(item => <div key={item} className="h-24 animate-pulse rounded-2xl" style={{ background: 'var(--public-background)' }} />)}</div>
        : failed ? <div role="alert" className="rounded-2xl border p-6 text-sm" style={{ background: 'var(--public-background)', borderColor: 'var(--public-border)', color: 'var(--public-muted)' }}><CircleAlert className="mb-3 h-5 w-5" style={{ color: colors.primary }} />We couldn’t load the service menu. Please try again or contact the business.</div>
        : services.length === 0 ? <div className="rounded-2xl border px-6 py-7 text-sm" style={{ background: 'var(--public-background)', borderColor: 'var(--public-border)', color: 'var(--public-muted)' }}>No services are currently available for online booking at this location.</div>
        : <>
          {categories.length > 1 && <div className="mb-5 flex flex-wrap gap-2" aria-label="Filter services by category">{categories.map(value => <button key={value} type="button" onClick={() => setCategory(value)} aria-pressed={category === value} className="rounded-full px-4 py-2 text-sm transition" style={{ background: category === value ? 'var(--public-text)' : 'var(--public-background)', color: category === value ? 'var(--public-surface)' : 'var(--public-text)' }}>{value}</button>)}</div>}
          <div className="border-t" style={{ borderColor: 'var(--public-border)' }}>{visibleServices.map((service, index) => <motion.article key={`${service.id}-${service.location_id || location?.id}`} initial={{ opacity: 0, y: 10 }} whileInView={{ opacity: 1, y: 0 }} viewport={{ once: true }} transition={{ delay: Math.min(index * 0.035, 0.18) }} className="grid grid-cols-[1fr_auto] items-center gap-3 border-b py-5 sm:gap-6 sm:py-7" style={{ borderColor: 'var(--public-border)' }}>
            <div className="min-w-0"><h3 className="text-xl font-semibold sm:text-3xl" style={{ fontFamily: 'var(--font-heading)' }}>{service.name}</h3>{service.description && <p className="mt-1 line-clamp-2 max-w-xl text-sm" style={{ color: 'var(--public-muted)' }}>{service.description}</p>}<span className="mt-2 inline-flex items-center gap-1.5 text-sm" style={{ color: 'var(--public-muted)' }}><Clock className="h-4 w-4" style={{ color: 'var(--public-accent-ink)' }} />{Number(service.duration)} minutes</span></div>
            <div className="flex items-center gap-3 sm:gap-6"><span className="whitespace-nowrap text-base font-semibold sm:text-2xl" style={{ fontFamily: 'var(--font-heading)' }}>{formatCurrency(Number(service.price || 0), service.currency || 'UGX')}</span><Link aria-label={`Book ${service.name}`} href={`${bookingUrl}?service_id=${encodeURIComponent(service.id)}${location?.id ? `&location_id=${encodeURIComponent(location.id)}` : ''}`} className="flex h-11 w-11 shrink-0 items-center justify-center rounded-full transition hover:scale-105 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 sm:h-14 sm:w-14" style={{ background: colors.primary, color: 'var(--public-on-primary)' }}><ArrowRight className="h-5 w-5 sm:h-6 sm:w-6" /></Link></div>
          </motion.article>)}</div>
        </>}
    </div>
  </section>;
}
