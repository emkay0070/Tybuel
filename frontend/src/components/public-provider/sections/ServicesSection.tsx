'use client';

import { useEffect, useState } from 'react';
import Link from 'next/link';
import { Clock, ArrowRight, CircleAlert } from 'lucide-react';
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
  const location = provider.locations?.find(row => row.is_primary) || provider.locations?.[0];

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
      <div className="mb-9 flex flex-wrap items-end justify-between gap-4"><div><p className="text-xs font-semibold uppercase tracking-[0.2em]" style={{ color: 'var(--public-accent-ink)' }}>Thoughtfully tailored</p><h2 className="mt-2 text-3xl font-semibold sm:text-4xl" style={{ fontFamily: 'var(--font-heading)' }}>Services</h2><p className="mt-2 text-sm" style={{ color: 'var(--public-muted)' }}>{location ? `Available at ${location.name}` : 'Explore available services'}</p></div><Link href={bookingUrl} className="inline-flex items-center gap-2 rounded-full border px-4 py-2 text-sm font-semibold transition hover:opacity-80" style={{ borderColor: 'var(--public-border)', color: 'var(--public-text)' }}>View booking times <ArrowRight className="h-4 w-4" /></Link></div>
      {loading ? <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3" aria-label="Loading services">{[0,1,2].map(item => <div key={item} className="h-40 animate-pulse rounded-3xl border" style={{ background: 'var(--public-background)', borderColor: 'var(--public-border)' }} />)}</div>
        : failed ? <div role="alert" className="rounded-3xl border p-6 text-sm" style={{ background: 'var(--public-background)', borderColor: 'var(--public-border)', color: 'var(--public-muted)' }}><CircleAlert className="mb-3 h-5 w-5" style={{ color: colors.primary }} />We couldn’t load the service menu. Please try again or contact the business.</div>
        : services.length === 0 ? <div className="rounded-3xl border px-6 py-8 text-sm" style={{ background: 'var(--public-background)', borderColor: 'var(--public-border)', color: 'var(--public-muted)' }}>No services are currently available for online booking at this location.</div>
        : <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">{services.map((service, index) => <motion.article key={`${service.id}-${service.location_id || location?.id}`} initial={{ opacity: 0, y: 12 }} whileInView={{ opacity: 1, y: 0 }} viewport={{ once: true }} transition={{ delay: Math.min(index * 0.04, 0.2) }} className="flex min-h-48 flex-col rounded-3xl border p-5 sm:p-6" style={{ background: 'var(--public-background)', borderColor: 'var(--public-border)', borderRadius: theme.border_radius }}>
          <div className="flex items-start justify-between gap-3"><div className="min-w-0"><h3 className="text-lg font-semibold" style={{ fontFamily: 'var(--font-heading)' }}>{service.name}</h3>{service.description && <p className="mt-2 line-clamp-2 text-sm" style={{ color: 'var(--public-muted)' }}>{service.description}</p>}</div><span className="shrink-0 text-base font-semibold" style={{ color: 'var(--public-accent-ink)' }}>{formatCurrency(Number(service.price || 0), service.currency || 'UGX')}</span></div>
          <div className="mt-auto flex items-center justify-between gap-3 pt-6"><span className="inline-flex items-center gap-2 text-sm" style={{ color: 'var(--public-muted)' }}><Clock className="h-4 w-4" style={{ color: 'var(--public-accent-ink)' }} />{service.duration} min</span><Link href={`${bookingUrl}?service_id=${encodeURIComponent(service.id)}${location?.id ? `&location_id=${encodeURIComponent(location.id)}` : ''}`} className="inline-flex items-center gap-1.5 text-sm font-semibold" style={{ color: 'var(--public-accent-ink)' }}>Book <ArrowRight className="h-3.5 w-3.5" /></Link></div>
        </motion.article>)}</div>}
    </div>
  </section>;
}
