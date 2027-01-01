'use client';

import { MediaImage } from '@/components/ui/MediaImage';
import { ArrowRight, MapPin, Scissors } from 'lucide-react';
import { motion } from 'framer-motion';
import Link from 'next/link';
import { Provider, Theme, Brand, Colors } from '@/services/PublicProviderExperienceResolver';

interface HeroSectionProps { provider: Provider; theme: Theme; brand: Brand; colors: Colors; bookingUrl: string }

export default function HeroSection({ provider, theme, brand, colors, bookingUrl }: HeroSectionProps) {
  const location = provider.locations?.find(row => row.is_primary) || provider.locations?.[0];
  return <section className="relative isolate min-h-[72vh] overflow-hidden border-b px-4 pb-16 pt-5 sm:px-8 sm:pb-24 lg:min-h-[78vh]" style={{ background: 'var(--public-background)', color: 'var(--public-text)', borderColor: 'var(--public-border)', fontFamily: 'var(--font-body)' }}>
    {brand.background_image && <div aria-hidden="true" className="absolute inset-0 -z-20 bg-cover bg-center opacity-[.16]" style={{ backgroundImage: `url(${brand.background_image})` }} />}
    <div aria-hidden="true" className="absolute inset-0 -z-10" style={{ background: `radial-gradient(ellipse at 76% 42%, color-mix(in srgb, ${colors.primary} 13%, transparent), transparent 58%)` }} />
    <nav aria-label="Business sections" className="mx-auto flex max-w-6xl items-center justify-between gap-3 rounded-full border px-4 py-2.5 shadow-sm backdrop-blur sm:px-5" style={{ background: 'color-mix(in srgb, var(--public-surface) 94%, transparent)', borderColor: 'var(--public-border)' }}>
      <Link href="#top" className="flex min-w-0 items-center gap-3" aria-label={`${provider.name}, home`}>
        {provider.logo_url ? <MediaImage src={provider.logo_url} alt="" className="h-10 w-10 shrink-0 rounded-full object-cover" /> : <span className="flex h-10 w-10 shrink-0 items-center justify-center rounded-full" style={{ background: `color-mix(in srgb, ${colors.primary} 12%, var(--public-surface))`, color: 'var(--public-accent-ink)' }}><Scissors className="h-5 w-5" /></span>}
        <span className="truncate font-semibold" style={{ fontFamily: 'var(--font-heading)' }}>{provider.name}</span>
      </Link>
      <div className="hidden items-center gap-6 text-sm md:flex">
        <a href="#services" className="transition hover:opacity-70">Services</a>
        <a href="#team" className="transition hover:opacity-70">Team</a>
        <a href="#contact" className="transition hover:opacity-70">Visit</a>
      </div>
      <Link href={bookingUrl} className="inline-flex min-h-10 shrink-0 items-center gap-2 rounded-full px-4 text-sm font-semibold transition hover:-translate-y-0.5 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 sm:px-5" style={{ background: colors.primary, color: 'var(--public-on-primary)', borderRadius: theme.border_radius }}>Book now <ArrowRight className="h-4 w-4" /></Link>
    </nav>

    <div id="top" className="mx-auto grid w-full max-w-6xl items-center gap-9 pt-16 sm:pt-20 lg:grid-cols-[.9fr_1.1fr] lg:gap-12 lg:pt-24">
      <motion.div initial={{ opacity: 0, y: 18 }} animate={{ opacity: 1, y: 0 }} transition={{ duration: 0.55 }}>
        <p className="mb-6 flex items-center gap-3 text-xs font-semibold uppercase tracking-[0.22em]" style={{ color: 'var(--public-accent-ink)' }}>{location ? [location.city, location.address].filter(Boolean).join(' · ') : provider.category || 'Your local experience'}<span className="h-px w-16" style={{ background: colors.primary }} /></p>
        <h1 className="max-w-3xl text-5xl font-semibold leading-[.98] tracking-[-0.055em] sm:text-7xl lg:text-[5.6rem]" style={{ fontFamily: 'var(--font-heading)' }}>{provider.name}<span style={{ color: 'var(--public-accent-ink)' }}>.</span></h1>
        {provider.description && <p className="mt-6 max-w-xl text-base leading-relaxed sm:text-lg" style={{ color: 'var(--public-muted)' }}>{provider.description}</p>}
        {location && <p className="mt-5 flex items-center gap-2 text-sm" style={{ color: 'var(--public-muted)' }}><MapPin className="h-4 w-4 shrink-0" style={{ color: colors.primary }} />{[location.name, location.address, location.city].filter(Boolean).join(' · ')}</p>}
        <div className="mt-8 flex flex-wrap items-center gap-4">
          <Link href={bookingUrl} className="inline-flex min-h-12 items-center gap-3 rounded-full px-7 py-3 font-semibold shadow-sm transition hover:-translate-y-0.5 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2" style={{ background: colors.primary, color: 'var(--public-on-primary)', borderRadius: theme.border_radius }}>Book your visit <ArrowRight className="h-4 w-4" /></Link>
          {provider.category && <span className="rounded-full border px-4 py-2 text-sm" style={{ borderColor: 'var(--public-border)', background: 'var(--public-surface)', color: 'var(--public-muted)' }}>{provider.category}</span>}
        </div>
        <p className="mt-7 text-xs tracking-wide" style={{ color: 'var(--public-muted)' }}>Powered by TYBUEL</p>
      </motion.div>
      <div className="relative min-h-[250px] overflow-hidden rounded-[2rem] border sm:min-h-[360px] lg:min-h-[470px]" style={{ borderColor: 'var(--public-border)', background: 'var(--public-surface)', borderRadius: theme.border_radius }}>
        {brand.background_image ? <MediaImage src={brand.background_image} alt={`${provider.name} space`} className="absolute inset-0 h-full w-full object-cover" /> : <div aria-hidden="true" className="absolute inset-0 flex items-center justify-center"><div className="absolute h-[72%] aspect-square rounded-full border" style={{ borderColor: 'var(--public-border)', background: `radial-gradient(circle at 35% 30%, color-mix(in srgb, ${colors.secondary} 20%, var(--public-surface)), var(--public-background) 70%)`, boxShadow: `0 35px 100px color-mix(in srgb, ${colors.primary} 12%, transparent)` }} /><div className="relative flex h-28 w-28 items-center justify-center overflow-hidden rounded-[30px] border shadow-xl sm:h-36 sm:w-36" style={{ borderColor: 'var(--public-border)', background: 'var(--public-surface)' }}>{provider.logo_url ? <MediaImage src={provider.logo_url} alt={`${provider.name} mark`} className="h-full w-full object-cover" /> : <Scissors className="h-14 w-14" style={{ color: 'var(--public-accent-ink)' }} />}</div></div>}
        {brand.background_image && <div className="absolute inset-x-4 bottom-4 rounded-2xl border p-4 backdrop-blur-md sm:inset-x-6 sm:bottom-6 sm:p-5" style={{ background: 'color-mix(in srgb, var(--public-surface) 92%, transparent)', borderColor: 'var(--public-border)' }}><p className="text-xs font-semibold uppercase tracking-[.18em]" style={{ color: 'var(--public-accent-ink)' }}>Step inside</p><p className="mt-1 text-xl font-semibold" style={{ fontFamily: 'var(--font-heading)' }}>A space made for you.</p></div>}
      </div>
    </div>
  </section>;
}
