'use client';

import { useEffect, useState } from 'react';
import { motion } from 'framer-motion';
import { Star, Quote } from 'lucide-react';
import { Provider, Theme, Brand, Colors } from '@/services/PublicProviderExperienceResolver';
import { apiClient } from '@/lib/api-client';

interface Testimonial {
  id: string;
  name: string;
  rating: number;
  text: string;
}

interface TestimonialsSectionProps {
  provider: any;
  theme: Theme;
  brand: Brand;
  colors: Colors;
}

export default function TestimonialsSection({ provider, theme, brand, colors }: TestimonialsSectionProps) {
  const [testimonials, setTestimonials] = useState<Testimonial[]>([]);
  const [loading, setLoading] = useState(true);

  useEffect(() => {
    async function loadTestimonials() {
      try {
        // TODO: Create testimonials API endpoint
        // const data = await apiClient.getSalonTestimonials(provider.id);
        // setTestimonials(data);
        
        // For now, return empty to hide section if no testimonials
        setTestimonials([]);
      } catch (error) {
        console.error('Failed to load testimonials:', error);
        setTestimonials([]);
      } finally {
        setLoading(false);
      }
    }

    loadTestimonials();
  }, [provider.id]);

  if (loading) {
    return (
      <section 
        className="py-20 px-8"
        style={{ 
          background: 'var(--public-background)', color: 'var(--public-text)',
          fontFamily: brand.font_body,
        }}
      >
        <div className="max-w-6xl mx-auto text-center">
          <div className="animate-pulse">Loading reviews...</div>
        </div>
      </section>
    );
  }

  if (testimonials.length === 0) {
    return null;
  }

  return (
    <section 
      className="py-20 px-8"
      style={{ 
        background: 'var(--public-background)', color: 'var(--public-text)',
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
            What Our Clients Say
          </h2>
          <p 
            className="text-lg"
            style={{ color: 'var(--public-muted)' }}
          >
            Real reviews from real customers
          </p>
        </motion.div>

        <div className="grid md:grid-cols-3 gap-6">
          {testimonials.map((testimonial, index) => (
            <motion.div
              key={testimonial.id}
              initial={{ opacity: 0, y: 20 }}
              whileInView={{ opacity: 1, y: 0 }}
              viewport={{ once: true }}
              transition={{ delay: index * 0.1, duration: 0.5 }}
              className="p-6 rounded-2xl relative"
              style={{
                background: 'var(--public-surface)',
                border: '1px solid var(--public-border)',
              }}
            >
              <Quote 
                className="absolute top-4 right-4 w-8 h-8 opacity-20"
                style={{ color: colors.primary }}
              />

              <div className="flex gap-1 mb-4">
                {[...Array(testimonial.rating)].map((_, i) => (
                  <Star 
                    key={i} 
                    className="w-4 h-4 fill-current"
                    style={{ color: colors.primary }}
                  />
                ))}
              </div>

              <p 
                className="mb-4 leading-relaxed"
                style={{ color: 'var(--public-text)' }}
              >
                "{testimonial.text}"
              </p>

              <p 
                className="text-sm font-medium"
                style={{ color: 'var(--public-accent-ink)' }}
              >
                — {testimonial.name}
              </p>
            </motion.div>
          ))}
        </div>
      </div>
    </section>
  );
}
