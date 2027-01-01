'use client';

import { useQuery } from '@tanstack/react-query';
import { motion } from 'framer-motion';
import { MediaImage } from '@/components/ui/MediaImage';
import { Theme, Brand, Colors } from '@/services/PublicProviderExperienceResolver';
import { apiClient } from '@/lib/api-client';

interface GalleryImage { id: string; url: string; alt?: string; caption?: string }
interface GallerySectionProps { provider: { id: string; location_id?: string }; theme: Theme; brand: Brand; colors: Colors }

export default function GallerySection({ provider }: GallerySectionProps) {
  const { data: images = [], isLoading: loading, isError } = useQuery<GalleryImage[]>({
    queryKey: ['public-gallery', provider.id, provider.location_id],
    queryFn: () => apiClient.get('/v1/public/providers/' + provider.id + '/gallery', { location_id: provider.location_id }),
    enabled: !!provider.id, gcTime: 0, retry: false,
  });

  if (loading) return <section className="px-5 py-12 sm:px-8 sm:py-16" style={{ background: 'var(--public-surface)', color: 'var(--public-text)', fontFamily: 'var(--font-body)' }}><div className="mx-auto max-w-6xl"><div className="h-6 w-40 animate-pulse rounded" style={{ background: 'var(--public-background)' }} /><div className="mt-5 h-72 animate-pulse rounded-3xl" style={{ background: 'var(--public-background)' }} /></div></section>;
  if (!images.length) return null;

  const [featured, ...supporting] = images;
  return <section className="border-b px-5 py-16 sm:px-8 sm:py-20" style={{ background: 'var(--public-surface)', color: 'var(--public-text)', borderColor: 'var(--public-border)', fontFamily: 'var(--font-body)' }}>
    <div className="mx-auto max-w-6xl"><motion.div initial={{ opacity: 0, y: 16 }} whileInView={{ opacity: 1, y: 0 }} viewport={{ once: true }} className="mb-7"><p className="text-xs font-semibold uppercase tracking-[0.2em]" style={{ color: 'var(--public-accent-ink)' }}>A closer look</p><h2 className="mt-2 text-4xl font-semibold tracking-tight sm:text-6xl" style={{ fontFamily: 'var(--font-heading)' }}>Discover our space.</h2><p className="mt-2 text-sm sm:text-base" style={{ color: 'var(--public-muted)' }}>Take a look around.</p></motion.div>
      <div className="grid gap-3 sm:gap-4">
        <motion.figure initial={{ opacity: 0, y: 12 }} whileInView={{ opacity: 1, y: 0 }} viewport={{ once: true }} className="group relative aspect-[1.55] overflow-hidden rounded-3xl border sm:aspect-[2.15]" style={{ borderColor: 'var(--public-border)' }}><MediaImage src={featured.url} alt={featured.alt || featured.caption || ''} className="h-full w-full object-cover transition duration-500 group-hover:scale-[1.015]" />{(featured.caption || featured.alt) && <figcaption className="absolute bottom-3 left-3 max-w-[calc(100%-1.5rem)] rounded-xl border px-4 py-3 text-sm backdrop-blur-md sm:bottom-5 sm:left-5" style={{ background: 'color-mix(in srgb, var(--public-surface) 92%, transparent)', borderColor: 'var(--public-border)', color: 'var(--public-text)' }}>{featured.caption || featured.alt}</figcaption>}</motion.figure>
        {supporting.length > 0 && <div className="grid grid-cols-2 gap-3 sm:grid-cols-3 sm:gap-4">{supporting.slice(0, 6).map((image, index) => <motion.figure key={image.id} initial={{ opacity: 0, y: 10 }} whileInView={{ opacity: 1, y: 0 }} viewport={{ once: true }} transition={{ delay: Math.min(index * .04, .16) }} className="aspect-[1.25] overflow-hidden rounded-2xl border" style={{ borderColor: 'var(--public-border)' }}><MediaImage src={image.url} alt={image.alt || image.caption || ''} className="h-full w-full object-cover" /></motion.figure>)}</div>}
      </div>
      {isError && <p role="status" className="mt-4 text-sm" style={{ color: 'var(--public-muted)' }}>Some gallery images could not be loaded.</p>}
    </div>
  </section>;
}
