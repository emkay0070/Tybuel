import { apiClient } from '@/lib/api-client';

export interface Provider {
  id: string;
  name: string;
  slug: string;
  description?: string;
  logo?: string;
  logo_url?: string;
  phone?: string;
  email?: string;
  address?: string;
  city?: string;
  whatsapp?: string;
  lat?: number;
  lng?: number;
  category?: string;
  vibe?: string;
  timezone?: string;
  primary_location_id?: string | null;
  locations?: Array<{ id: string; name: string; slug?: string; address?: string | null; city?: string | null; phone?: string | null; email?: string | null; timezone?: string | null; is_primary?: boolean }>;
  opening_hours?: Array<{ day_of_week: number; open?: string | null; close?: string | null; is_closed: boolean }>;
  business_category?: { default_specialist_label?: string; default_appointment_label?: string } | null;
}

export interface Brand {
  logo?: string;
  primary_color: string;
  secondary_color: string;
  accent_color: string;
  font_heading: string;
  font_body: string;
  background_image?: string;
  custom_domain?: string;
  white_label_enabled: boolean;
}

export interface Theme {
  family: string;
  name: string;
  description: string;
  glass_opacity: number;
  glass_blur: number;
  shadow_style: string;
  shadow_intensity: number;
  border_radius: number;
  border_radius_unit: string;
  card_style: string;
  motion_preset: string;
  animation_speed: number;
  spring_stiffness: number;
  spring_damping: number;
  icon_style: string;
  icon_weight: string;
  background_type: string;
  cursor_style: string;
  sidebar_style: string;
  button_style: string;
  // Color properties for public-provider components
  primary?: string;
  secondary?: string;
  background?: string;
  text?: string;
  font_heading?: string;
  font_body?: string;
}

export interface Sections {
  enabled: string[];
  order: string[];
}

export interface Navigation {
  items: Array<{
    id: string;
    label: string;
    anchor: string;
  }>;
  show_booking_cta: boolean;
}

export interface Colors {
  primary: string;
  secondary: string;
  accent: string;
  background?: string;
  surface?: string;
  text?: string;
}

export interface EffectiveWebsiteConfiguration {
  provider: Provider;
  brand: Brand;
  theme: Theme;
  sections: Sections;
  navigation: Navigation;
  colors: Colors;
}

export class PublicProviderExperienceResolver {
  /**
   * Resolve the complete public provider experience using the unified backend endpoint
   */
  static async resolve(slug: string): Promise<EffectiveWebsiteConfiguration> {
    try {
      const response = await apiClient.get(`/v1/providers/${slug}/website`);
      return response;
    } catch (error) {
      console.error('Failed to resolve provider experience:', error);
      throw new Error('Provider not found');
    }
  }

  /**
   * Get the booking URL for a provider
   */
  static getBookingUrl(slug: string): string {
    return `/${slug}/book`;
  }

  /**
   * Check if a section should be rendered
   */
  static shouldRenderSection(
    section: string,
    sections: Sections
  ): boolean {
    return sections.enabled.includes(section);
  }

  /**
   * Get sections in the correct order
   */
  static getOrderedSections(sections: Sections): string[] {
    return sections.order;
  }

  /**
   * Get final CSS variables from the configuration
   */
  static getCssVariables(
    config: EffectiveWebsiteConfiguration,
    appearance?: { background?: string; surface?: string; text?: string; textSecondary?: string; border?: string },
  ): Record<string, string> {
    const { colors, theme, brand } = config;
    const foreground = (hex?: string) => {
      const value = (hex || '').replace('#', '');
      if (!/^[0-9a-f]{6}$/i.test(value)) return '#171321';
      const channels = [0, 2, 4].map(index => parseInt(value.slice(index, index + 2), 16) / 255)
        .map(channel => channel <= 0.04045 ? channel / 12.92 : ((channel + 0.055) / 1.055) ** 2.4);
      return (0.2126 * channels[0] + 0.7152 * channels[1] + 0.0722 * channels[2]) > 0.42 ? '#171321' : '#FFFFFF';
    };
    const background = appearance?.background || colors.background || 'var(--canvas)';
    const surface = appearance?.surface || colors.surface || 'var(--panel)';
    const text = appearance?.text || foreground(background);
    const fontFamily = (font: string | undefined, fallback: string) => {
      const normalized = (font || '').trim().toLowerCase().replace(/[ _-]+/g, '');
      const fontTokens: Record<string, string> = {
        sora: 'var(--font-space-grotesk)',
        spacegrotesk: 'var(--font-space-grotesk)',
        inter: 'var(--font-jakarta)',
        plusjakartasans: 'var(--font-jakarta)',
        jakarta: 'var(--font-jakarta)',
        playfair: 'var(--font-playfair)',
        playfairdisplay: 'var(--font-playfair)',
        outfit: 'var(--font-outfit)',
        poppins: 'var(--font-jakarta)',
      };
      return fontTokens[normalized] || fallback;
    };
    return {
      '--primary': colors.primary,
      '--secondary': colors.secondary,
      '--accent': colors.accent,
      '--background': background,
      '--surface': surface,
      '--public-background': background,
      '--public-surface': surface,
      '--public-text': text,
      '--public-on-primary': foreground(colors.primary),
      '--public-accent-ink': foreground(colors.primary),
      '--public-muted': appearance?.textSecondary || `color-mix(in srgb, ${text} 72%, ${background})`,
      '--public-border': appearance?.border || `color-mix(in srgb, ${text} 12%, transparent)`,
      '--border-radius': `${theme.border_radius}${theme.border_radius_unit}`,
      '--font-heading': fontFamily(brand.font_heading, 'var(--font-space-grotesk)'),
      '--font-body': fontFamily(brand.font_body, 'var(--font-jakarta)'),
      '--glass-opacity': theme.glass_opacity.toString(),
      '--glass-blur': theme.glass_blur.toString(),
    };
  }
}
