'use client';

import { useQuery } from '@tanstack/react-query';
import { motion } from 'framer-motion';
import { MediaImage } from '@/components/ui/MediaImage';
import { Theme, Brand, Colors } from '@/services/PublicProviderExperienceResolver';
import { apiClient } from '@/lib/api-client';

interface GalleryImage {
  id: string;
  url: string;
  alt?: string;
  caption?: string;
}

interface GallerySectionProps {
  provider: { id: string; location_id?: string };
  theme: Theme;
  brand: Brand;
  colors: Colors;
}

export default function GallerySection({ provider, brand, colors }: GallerySectionProps) {
  const { data: images = [], isLoading: loading } = useQuery<GalleryImage[]>({
    queryKey: ['public-gallery', provider.id, provider.location_id],
    queryFn: () => apiClient.get('/v1/public/providers/' + provider.id + '/gallery',
      { location_id: provider.location_id }),
    enabled: !!provider.id,
    gcTime: 0,
    retry: false,
  });

  if (loading) {
    return (
      <section 
        className="py-20 px-8"
        style={{ 
          background: 'var(--public-surface)', color: 'var(--public-text)',
          fontFamily: brand.font_body,
        }}
      >
        <div className="max-w-6xl mx-auto text-center">
          <div className="animate-pulse">Loading gallery...</div>
        </div>
      </section>
    );
  }

  if (images.length === 0) {
    return null;
  }

  return (
    <section 
      className="py-20 px-8"
      style={{ 
          background: 'var(--public-surface)', color: 'var(--public-text)',
        fontFamily: brand.font_body,
      }}
    >
      <div className="max-w-6xl mx-auto">
        <motion.div
          initial={{ opacity: 0, y: 20 }}
          whileInView={{ opacity: 1, y: 0 }}
          viewport={{ once: true }}
          transition={{ duration: 0.6 }}
          className="text-center mb-12"
        >
          <h2 
            className="text-3xl md:text-4xl font-bold mb-4"
            style={{ 
              color: 'var(--public-text)',
              fontFamily: brand.font_heading,
            }}
          >
            Our Gallery
          </h2>
          <p 
            className="text-lg"
            style={{ color: 'var(--public-muted)' }}
          >
            Take a look at our work
          </p>
        </motion.div>

        <div className="grid grid-cols-2 md:grid-cols-3 gap-4">
          {images.map((image, index) => (
            <motion.div
              key={image.id}
              initial={{ opacity: 0, scale: 0.9 }}
              whileInView={{ opacity: 1, scale: 1 }}
              viewport={{ once: true }}
              transition={{ delay: index * 0.1, duration: 0.5 }}
              className="aspect-square rounded-2xl overflow-hidden relative group"
              style={{
                background: 'var(--public-background)',
                border: `1px solid ${colors.primary}20`,
              }}
            >
              <MediaImage src={image.url} alt={image.alt || image.caption || ''} className="size-full object-cover" />

              {/* Hover overlay */}
              <div 
                className="absolute inset-0 opacity-0 group-hover:opacity-100 transition-opacity duration-300 flex items-center justify-center"
                style={{ background: `color-mix(in srgb, ${colors.primary} 32%, transparent)` }}
              >
                <span 
                  className="text-sm font-medium"
                  style={{ color: 'var(--public-on-primary)' }}
                >
                  {image.caption || image.alt}
                </span>
              </div>
            </motion.div>
          ))}
        </div>
      </div>
    </section>
  );
}
