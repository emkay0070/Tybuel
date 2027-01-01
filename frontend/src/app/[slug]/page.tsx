'use client';

import { useEffect, useState } from 'react';
import { useParams, useRouter } from 'next/navigation';
import { Loader2 } from 'lucide-react';
import { PublicProviderExperienceResolver, EffectiveWebsiteConfiguration } from '@/services/PublicProviderExperienceResolver';
import { motion, AnimatePresence } from 'framer-motion';
import { useTheme } from '@/contexts/ThemeContext';

// Section components
import HeroSection from '@/components/public-provider/sections/HeroSection';
import ServicesSection from '@/components/public-provider/sections/ServicesSection';
import SpecialistsSection from '@/components/public-provider/sections/SpecialistsSection';
import GallerySection from '@/components/public-provider/sections/GallerySection';
import TestimonialsSection from '@/components/public-provider/sections/TestimonialsSection';
import ContactSection from '@/components/public-provider/sections/ContactSection';

const sectionComponents: Record<string, any> = {
  hero: HeroSection,
  services: ServicesSection,
  team: SpecialistsSection,
  specialists: SpecialistsSection,
  gallery: GallerySection,
  testimonials: TestimonialsSection,
  contact: ContactSection,
  book_now: () => null, // Handled by Hero section
};

export default function PublicSalonPage() {
  const params = useParams();
  const router = useRouter();
  const { theme: activeTheme, themeConfig } = useTheme();
  const slug = params.slug as string;

  const [experience, setExperience] = useState<EffectiveWebsiteConfiguration | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);

  // Reserved app paths that should never be treated as a salon slug
  const RESERVED_SLUGS = new Set([
    'portal', 'login', 'welcome', 'register', 'onboarding',
    'specialist-portal', 'invite', 'dashboard', 'settings', 'console',
    'analytics', 'customers', 'bookings', 'staff', 'services',
    'admin', 'api', 'favicon.ico', '_next',
  ]);

  useEffect(() => {
    async function loadExperience() {
      if (!slug) return;

      // Guard: redirect reserved paths away before hitting the API
      if (RESERVED_SLUGS.has(slug.toLowerCase())) {
        router.replace('/');
        return;
      }

      try {
        setLoading(true);
        const resolved = await PublicProviderExperienceResolver.resolve(slug);
        setExperience(resolved);
      } catch (err: any) {
        console.error('Failed to load salon:', err);
        setError('Business not found');
      } finally {
        setLoading(false);
      }
    }

    loadExperience();
  }, [slug]);


  if (loading) {
    return (
      <div className="min-h-screen flex items-center justify-center bg-canvas">
        <Loader2 className="w-10 h-10 text-brand-ink animate-spin" />
      </div>
    );
  }

  if (error || !experience) {
    return (
      <div className="min-h-screen flex items-center justify-center bg-canvas text-ink">
        <p className="text-xl">{error || 'Business not found'}</p>
      </div>
    );
  }

  const { provider, theme, sections, navigation, colors, brand } = experience;
  const orderedSections = PublicProviderExperienceResolver.getOrderedSections(sections);
  const isLightTheme = activeTheme === 'light' || activeTheme === 'apple-store';
  const cssVariables = PublicProviderExperienceResolver.getCssVariables(experience, isLightTheme ? {
    background: '#F3EEE7',
    surface: '#FAF7F2',
    text: '#241F1A',
    textSecondary: '#71685E',
    border: 'rgba(60, 45, 30, 0.16)',
  } : {
    background: '#15120F',
    surface: '#201B16',
    text: '#F7F1E9',
    textSecondary: '#B9AC9D',
    border: 'rgba(247, 235, 220, 0.15)',
  });

  return (
    <div 
      className="min-h-screen"
      style={cssVariables as React.CSSProperties}
    >
      <AnimatePresence mode="wait">
        {orderedSections.map((sectionId: string, index: number) => {
          const SectionComponent = sectionComponents[sectionId];
          if (!SectionComponent) return null;

          return (
            <motion.div
              key={sectionId}
              initial={{ opacity: 0, y: 20 }}
              animate={{ opacity: 1, y: 0 }}
              transition={{ delay: index * 0.1, duration: 0.5 }}
            >
              <SectionComponent 
                provider={provider}
                theme={theme}
                brand={brand}
                colors={colors}
                bookingUrl={PublicProviderExperienceResolver.getBookingUrl(slug)}
              />
            </motion.div>
          );
        })}
      </AnimatePresence>
    </div>
  );
}
