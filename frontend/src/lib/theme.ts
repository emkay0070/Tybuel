export const theme = {
  // Primary Colors - TYBUEL Official Brand Board Palette
  colors: {
    obsidian: '#040210',
    noir: '#050112',
    darkSurface: '#0F0224',
    elevatedSurface: '#1A073D',

    // Brand purple spectrum (exact board palette)
    deepPurple: '#3A0299',
    electricViolet: '#7C1CF0',
    lavender: '#AD61F9',
    violet: '#7C1CF0',
    focusLavender: '#AD61F9',
    champagne: '#D5A2FE',
    gold: '#F59E0B',
    darkGold: '#D97706',

    // Semantic status
    emerald: '#10B981',
    amber: '#F59E0B',
    terracotta: '#EF4444',

    // Text hierarchy
    text: {
      primary: '#F9F6FF',
      secondary: '#CDB7F6',
      muted: '#8D74BD',
    },

    // Border tokens
    border: {
      light: 'rgba(173, 97, 249, 0.12)',
      medium: 'rgba(173, 97, 249, 0.22)',
      strong: 'rgba(213, 162, 254, 0.36)',
    },
  },

  spacing: {
    xs: '4px',
    sm: '8px',
    md: '16px',
    lg: '24px',
    xl: '32px',
    '2xl': '48px',
  },

  radius: {
    sm: '8px',
    md: '12px',
    lg: '16px',
    xl: '20px',
    '2xl': '24px',
  },

  shadow: {
    sm: '0 4px 14px rgba(7, 3, 16, 0.4)',
    md: '0 8px 24px rgba(7, 3, 16, 0.55)',
    lg: '0 14px 36px rgba(7, 3, 16, 0.7)',
    xl: '0 20px 48px rgba(7, 3, 16, 0.8)',
  },

  typography: {
    fontFamily: {
      heading: 'var(--font-space-grotesk)',
      body: 'var(--font-jakarta)',
      number: 'var(--font-space-grotesk)',
    },
    fontWeight: {
      heading: '700',
      body: '400',
      number: '600',
    },
  },

  animation: {
    hover: 'scale(1.02)',
    cardHover: 'translateY(-2px)',
    transition: 'all 0.3s cubic-bezier(0.16, 1, 0.3, 1)',
  },
};

export const themePresets = {
  tybuelNoir: {
    primary: '#050112',
    accent: '#7C1CF0',
    darkAccent: '#3A0299',
    orchidAccent: '#AD61F9',
    lilacAccent: '#D5A2FE',
    background: '#050112',
    surface: '#0F0224',
  },
  modernSpa: {
    primary: '#2D5A4A',
    accent: '#8FB996',
    background: '#F5F8F5',
    surface: '#FFFFFF',
  },
  urbanStudio: {
    primary: '#2C3E50',
    accent: '#3498DB',
    background: '#F0F2F5',
    surface: '#FFFFFF',
  },
  classicBarber: {
    primary: '#1A365D',
    accent: '#B87333',
    background: '#F5F0E8',
    surface: '#FFFFFF',
  },
};
