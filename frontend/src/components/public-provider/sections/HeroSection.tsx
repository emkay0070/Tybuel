'use client';

import { MediaImage } from '@/components/ui/MediaImage';
import { ArrowRight, MapPin, Scissors } from 'lucide-react';
import { motion } from 'framer-motion';
import Link from 'next/link';
import { Provider, Theme, Brand, Colors } from '@/services/PublicProviderExperienceResolver';

interface HeroSectionProps { provider: Provider; theme: Theme; brand: Brand; colors: Colors; bookingUrl: string }

export default function HeroSection({ provider, theme, brand, colors, bookingUrl }: HeroSectionProps) {
  const location = provider.locations?.find(row => row.is_primary) || provider.locations?.[0];
  return <section className="relative isolate flex min-h-[72vh] items-center overflow-hidden border-b px-5 py-24 sm:px-8 lg:min-h-[78vh]" style={{ background: 'var(--public-background)', color: 'var(--public-text)', borderColor: 'var(--public-border)', fontFamily: 'var(--font-body)' }}>
    {brand.background_image && <div aria-hidden="true" className="absolute inset-0 -z-20 bg-cover bg-center opacity-20" style={{ backgroundImage: `url(${brand.background_image})` }} />}
    <div aria-hidden="true" className="absolute inset-0 -z-10" style={{ background: `radial-gradient(ellipse at 72% 38%, color-mix(in srgb, ${colors.primary} 16%, transparent), transparent 55%)` }} />
    <div className="mx-auto grid w-full max-w-6xl items-center gap-10 lg:grid-cols-[1.1fr_.9fr]">
      <motion.div initial={{ opacity: 0, y: 18 }} animate={{ opacity: 1, y: 0 }} transition={{ duration: 0.55 }}>
        <div className="mb-8 flex items-center gap-4">
          {provider.logo_url ? <MediaImage src={provider.logo_url} alt={`${provider.name} logo`} className="h-14 w-14 rounded-2xl border object-cover" style={{ borderColor: 'var(--public-border)' }} /> : <span className="flex h-14 w-14 items-center justify-center rounded-2xl border" style={{ borderColor: 'var(--public-border)', background: 'var(--public-surface)', color: 'var(--public-accent-ink)' }}><Scissors className="h-6 w-6" /></span>}
          <div><p className="text-xs font-semibold uppercase tracking-[0.2em]" style={{ color: 'var(--public-accent-ink)' }}>Welcome to</p><p className="font-display text-lg font-semibold" style={{ fontFamily: 'var(--font-heading)' }}>{provider.name}</p></div>
        </div>
        <h1 className="max-w-3xl text-4xl font-semibold leading-[1.06] tracking-tight sm:text-6xl lg:text-7xl" style={{ fontFamily: 'var(--font-heading)' }}>{provider.name}</h1>
        {provider.description && <p className="mt-6 max-w-2xl text-base leading-relaxed sm:text-xl" style={{ color: 'var(--public-muted)' }}>{provider.description}</p>}
        {location && <p className="mt-5 flex items-center gap-2 text-sm" style={{ color: 'var(--public-muted)' }}><MapPin className="h-4 w-4 shrink-0" style={{ color: 'var(--public-accent-ink)' }} />{[location.name, location.address, location.city].filter(Boolean).join(' · ')}</p>}
        <div className="mt-8 flex flex-wrap items-center gap-4">
          <Link href={bookingUrl} className="inline-flex min-h-12 items-center gap-3 rounded-full px-7 py-3 font-semibold shadow-lg transition hover:-translate-y-0.5 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2" style={{ background: colors.primary, color: 'var(--public-on-primary)', borderRadius: theme.border_radius }}>
            Book Now <ArrowRight className="h-4 w-4" />
          </Link>
          {provider.category && <span className="rounded-full border px-4 py-2 text-sm" style={{ borderColor: 'var(--public-border)', background: 'var(--public-surface)', color: 'var(--public-text)' }}>{provider.category}</span>}
        </div>
        <p className="mt-7 text-xs tracking-wide" style={{ color: 'var(--public-muted)' }}>Powered by TYBUEL</p>
      </motion.div>
      <div className="relative hidden min-h-[310px] items-center justify-center lg:flex">
        <div className="absolute h-[min(32vw,430px)] w-[min(32vw,430px)] rounded-full border" style={{ borderColor: 'var(--public-border)', background: `radial-gradient(circle at 35% 30%, color-mix(in srgb, ${colors.secondary} 24%, var(--public-surface)), var(--public-surface) 68%)`, boxShadow: `0 35px 100px color-mix(in srgb, ${colors.primary} 14%, transparent)` }} />
        <div className="relative flex h-36 w-36 items-center justify-center overflow-hidden rounded-[36px] border shadow-2xl" style={{ borderColor: 'var(--public-border)', background: 'var(--public-surface)' }}>
          {provider.logo_url ? <MediaImage src={provider.logo_url} alt="" className="h-full w-full object-cover" /> : <Scissors className="h-16 w-16" style={{ color: 'var(--public-accent-ink)' }} />}
        </div>
      </div>
    </div>
  </section>;
}
