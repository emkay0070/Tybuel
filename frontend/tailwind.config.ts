import type { Config } from "tailwindcss";

const config = {
  darkMode: "class",
  content: [
    './pages/**/*.{ts,tsx}',
    './components/**/*.{ts,tsx}',
    './app/**/*.{ts,tsx}',
    './src/**/*.{ts,tsx}',
  ],
  theme: {
    extend: {
      fontFamily: {
        sans: ['var(--font-jakarta)', 'sans-serif'],
        display: ['var(--font-space-grotesk)', 'sans-serif'],
        heading: ['var(--font-space-grotesk)', 'var(--font-outfit)', 'sans-serif'],
        serif: ['var(--font-playfair)', 'serif'],
        sora: ['var(--font-space-grotesk)', 'sans-serif'],
        poppins: ['var(--font-jakarta)', 'sans-serif'],
      },
      colors: {
        // ── Semantic theme tokens (theme-aware via CSS custom properties) ──
        // These derive from --canvas/--panel/--ink/--brand/... which are
        // redefined per [data-theme] in globals.css. Components should prefer
        // these names so they stay theme-aware across all experience families.
        border: "var(--edge)",
        input: "var(--edge-strong)",
        ring: "var(--focus)",
        background: "var(--canvas)",
        foreground: "var(--ink)",
        primary: {
          DEFAULT: "var(--brand)",
          foreground: "var(--on-brand)",
        },
        secondary: {
          DEFAULT: "var(--panel-2)",
          foreground: "var(--ink)",
        },
        destructive: {
          DEFAULT: "var(--bad)",
          foreground: "var(--ink)",
        },
        muted: {
          DEFAULT: "var(--panel-2)",
          foreground: "var(--ink-soft)",
        },
        accent: {
          DEFAULT: "var(--brand)",
          foreground: "var(--on-brand)",
        },
        popover: {
          DEFAULT: "var(--panel)",
          foreground: "var(--ink)",
        },
        card: {
          DEFAULT: "var(--panel)",
          foreground: "var(--ink)",
        },

        // Semantic aliases for direct use (bg-canvas, text-ink, border-edge, ...)
        canvas: "var(--canvas)",
        panel: "var(--panel)",
        "panel-2": "var(--panel-2)",
        field: "var(--field)",
        "field-border": "var(--field-border)",
        "field-border-hover": "var(--field-border-hover)",
        ink: "var(--ink)",
        "ink-soft": "var(--ink-soft)",
        "ink-mute": "var(--ink-mute)",
        edge: "var(--edge)",
        "edge-soft": "var(--edge-soft)",
        "edge-strong": "var(--edge-strong)",
        brand: "var(--brand)",
        "brand-2": "var(--brand-2)",
        "brand-deep": "var(--brand-deep)",
        "brand-vivid": "var(--brand-vivid)",
        "brand-orchid": "var(--brand-orchid)",
        "brand-lilac": "var(--brand-lilac)",
        "brand-ink": "var(--brand-ink, var(--brand))",
        "on-brand": "var(--on-brand)",
        "accent-gold": "var(--accent-gold)",
        "accent-gold-2": "var(--accent-gold-2)",
        ok: "var(--ok)",
        warn: "var(--warn)",
        bad: "var(--bad)",

        // ── Legacy Luxury Noir tokens (kept for existing components) ──
        // These now resolve through the semantic tokens so legacy markup is
        // theme-aware without a rewrite.
        surface: 'var(--color-dark-surface)',
        'text-primary': 'var(--color-text-primary)',
        'text-secondary': 'var(--color-text-secondary)',
        'text-muted': 'var(--color-text-muted)',
        'border-light': 'var(--color-border-light)',
        'border-medium': 'var(--color-border-medium)',
        gold: 'var(--color-gold)',
        'dark-gold': 'var(--color-dark-gold)',
        champagne: 'var(--color-champagne)',
        emerald: 'var(--color-emerald)',
        amber: 'var(--color-amber)',
        terracotta: 'var(--color-terracotta)',
        obsidian: 'var(--color-obsidian)',
        noir: 'var(--color-noir)',
        overlay: 'rgba(0,0,0,0.6)',
      },
      borderRadius: {
        lg: "var(--radius)",
        md: "calc(var(--radius) - 2px)",
        sm: "calc(var(--radius) - 4px)",
      },
    },
  },
} satisfies Config;

export default config;
