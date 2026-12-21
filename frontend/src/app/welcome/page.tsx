'use client';

import { useState, useEffect, useRef } from 'react';
import { useRouter } from 'next/navigation';
import { motion, AnimatePresence } from 'framer-motion';
import {
  Calendar, User, ArrowRight, Sparkles,
  Clock, Shield, Settings, Laptop, ChevronDown,
  TrendingUp, Layers, Check, Menu, X,
  Star, Scissors, Award, Mail, Palette
} from 'lucide-react';
import { GlassCard } from '@/components/ui/glass-card';
import { GlassButton } from '@/components/ui/glass-button';
import { CursorGlow } from '@/components/ui/cursor-glow';
import { useTheme } from 'next-themes';
import TybuelLogo, { TybuelMark } from '@/components/ui/TybuelLogo';
import { ThemeToggleButton } from '@/components/ui/ThemeToggleButton';

// -------------------------------------------------------------
// Interactive 3D Mockup Component
// -------------------------------------------------------------
function InteractiveMockup() {
  const cardRef = useRef<HTMLDivElement>(null);
  const [rotate, setRotate] = useState({ x: 0, y: 0 });
  const [glow, setGlow] = useState({ x: 50, y: 50 });
  const [isHovered, setIsHovered] = useState(false);

  const handleMouseMove = (e: React.MouseEvent<HTMLDivElement>) => {
    if (!cardRef.current) return;
    const card = cardRef.current;
    const rect = card.getBoundingClientRect();

    const x = e.clientX - rect.left;
    const y = e.clientY - rect.top;

    const xPct = (x / rect.width) * 100;
    const yPct = (y / rect.height) * 100;

    const rotateX = -(yPct - 50) * 0.2;
    const rotateY = (xPct - 50) * 0.2;

    setRotate({ x: rotateX, y: rotateY });
    setGlow({ x: xPct, y: yPct });
  };

  const handleMouseLeave = () => {
    setIsHovered(false);
    setRotate({ x: 0, y: 0 });
  };

  const handleMouseEnter = () => {
    setIsHovered(true);
  };

  return (
    <div
      className="w-full flex items-center justify-center p-2"
      style={{ perspective: 1200 }}
    >
      <motion.div
        ref={cardRef}
        onMouseMove={handleMouseMove}
        onMouseEnter={handleMouseEnter}
        onMouseLeave={handleMouseLeave}
        animate={{
          rotateX: rotate.x,
          rotateY: rotate.y,
          scale: isHovered ? 1.015 : 1,
        }}
        transition={{ type: 'spring', stiffness: 200, damping: 25 }}
        className="w-full max-w-2xl aspect-[1.6/1] bg-panel/95 border border-edge rounded-2xl overflow-hidden shadow-2xl relative"
        style={{
          boxShadow: isHovered
            ? `0 35px 75px -15px rgba(5,2,12,0.55), -${rotate.y * 3}px ${rotate.x * 3}px 40px -10px color-mix(in oklab, var(--brand) 22%, transparent)`
            : 'var(--shadow-xl)',
        }}
      >
        {/* Shine/Glow overlay inside card */}
        <div
          className="absolute inset-0 pointer-events-none opacity-45 transition-opacity duration-300"
          style={{
            background: `radial-gradient(circle at ${glow.x}% ${glow.y}%, color-mix(in oklab, var(--brand) 24%, transparent) 0%, color-mix(in oklab, var(--accent-gold) 8%, transparent) 38%, transparent 72%)`,
          }}
        />

        {/* Header Bar */}
        <div className="h-8 border-b border-edge-soft bg-panel-2/75 flex items-center px-4 justify-between">
          <div className="flex items-center gap-1.5">
            <div className="w-2.5 h-2.5 rounded-full bg-bad/50" />
            <div className="w-2.5 h-2.5 rounded-full bg-warn/50" />
            <div className="w-2.5 h-2.5 rounded-full bg-ok/50" />
          </div>
          <div className="flex items-center gap-1.5">
            <TybuelMark size={15} />
            <span className="text-[10px] text-ink-soft tracking-[0.2em] font-mono">TYBUEL WORKSPACE</span>
          </div>
          <div className="w-12 h-1 bg-edge rounded" />
        </div>

        {/* Mockup Dashboard Content */}
        <div className="flex h-[calc(100%-2rem)] text-ink">
          {/* Mockup Sidebar */}
          <div className="w-1/4 border-r border-edge-soft bg-panel-2/40 p-3 sm:p-4 flex flex-col gap-3 justify-between">
            <div className="flex flex-col gap-2">
              <div className="flex items-center gap-2 mb-3">
                <TybuelLogo size="xs" />
              </div>

              <div className="flex flex-col gap-1.5">
                <div className="h-6 rounded-lg bg-brand/15 flex items-center px-2 gap-1.5 border border-brand/25">
                  <Calendar className="w-3 h-3 text-brand-ink shrink-0" />
                  <div className="h-1.5 w-10 bg-ink-soft/60 rounded" />
                </div>
                <div className="h-6 rounded-lg bg-edge-soft flex items-center px-2 gap-1.5">
                  <User className="w-3 h-3 text-ink-mute shrink-0" />
                  <div className="h-1.5 w-12 bg-ink-mute/40 rounded" />
                </div>
                <div className="h-6 rounded-lg bg-edge-soft flex items-center px-2 gap-1.5">
                  <Settings className="w-3 h-3 text-ink-mute shrink-0" />
                  <div className="h-1.5 w-8 bg-ink-mute/40 rounded" />
                </div>
              </div>
            </div>

            <div className="p-2 bg-edge-soft rounded-lg border border-edge-soft flex flex-col gap-1.5">
              <div className="h-1.5 w-12 bg-brand/40 rounded" />
              <div className="h-1.5 w-8 bg-ink-mute/30 rounded" />
            </div>
          </div>

          {/* Mockup Main Panel */}
          <div className="flex-1 p-4 sm:p-5 flex flex-col justify-between overflow-hidden text-left">
            {/* Header info */}
            <div className="flex justify-between items-center mb-3">
              <div className="flex flex-col gap-1">
                <h4 className="text-[11px] uppercase tracking-wider text-ink-mute font-semibold font-display">
                  Studio Pulse
                </h4>
                <div className="h-2.5 w-28 bg-edge rounded" />
              </div>
              <div className="px-2 py-0.5 rounded-full bg-ok/10 border border-ok/25 text-ok text-[10px] flex items-center gap-1 font-medium">
                <div className="w-1.5 h-1.5 rounded-full bg-ok animate-pulse" />
                Connected
              </div>
            </div>

            {/* Interactive Grid */}
            <div className="grid grid-cols-2 gap-3 flex-1 mb-2">
              {/* Upcoming Appointment */}
              <div className="bg-panel-2/60 border border-edge-soft rounded-xl p-3 flex flex-col justify-between relative overflow-hidden">
                <div className="flex justify-between items-start z-10">
                  <span className="text-[9px] text-ink-mute font-medium">UPCOMING</span>
                  <span className="text-[9px] text-brand-ink font-medium">10:30 AM</span>
                </div>
                <div className="flex items-center gap-2 my-1.5 z-10">
                  <div className="w-7 h-7 rounded-full bg-brand/20 border border-brand/30 flex items-center justify-center text-xs font-semibold text-brand-ink shrink-0">
                    EV
                  </div>
                  <div className="flex flex-col min-w-0">
                    <span className="text-[11px] font-medium text-ink truncate">Eleanor Vance</span>
                    <span className="text-[9px] text-ink-soft truncate">Facial &amp; Scalp Ritual</span>
                  </div>
                </div>
                <div className="w-full bg-edge-soft h-1 rounded-full overflow-hidden z-10">
                  <motion.div
                    className="h-full bg-brand"
                    initial={{ width: 0 }}
                    animate={{ width: '80%' }}
                    transition={{ duration: 2, delay: 0.5, repeat: Infinity, repeatType: 'reverse' }}
                  />
                </div>
              </div>

              {/* Active Specialist Roster */}
              <div className="bg-panel-2/60 border border-edge-soft rounded-xl p-3 flex flex-col justify-between relative overflow-hidden">
                <span className="text-[9px] text-ink-mute font-medium">TEAM ON DUTY</span>
                <div className="flex flex-col gap-1.5 my-1.5">
                  <div className="flex items-center justify-between">
                    <div className="flex items-center gap-1">
                      <div className="w-3.5 h-3.5 rounded-full bg-brand/20 flex items-center justify-center text-[7px] text-brand-ink font-semibold border border-brand/30">
                        J
                      </div>
                      <span className="text-[9px] text-ink-soft">Julian</span>
                    </div>
                    <span className="text-[8px] px-1.5 py-0.5 rounded-full bg-ok/10 text-ok font-medium border border-ok/20">
                      Available
                    </span>
                  </div>
                  <div className="flex items-center justify-between">
                    <div className="flex items-center gap-1">
                      <div className="w-3.5 h-3.5 rounded-full bg-brand-2/20 flex items-center justify-center text-[7px] text-brand-2 font-semibold border border-brand-2/25">
                        S
                      </div>
                      <span className="text-[9px] text-ink-soft">Sophia</span>
                    </div>
                    <span className="text-[8px] px-1.5 py-0.5 rounded-full bg-warn/10 text-warn font-medium border border-warn/20">
                      In Session
                    </span>
                  </div>
                </div>
                <div className="flex items-center gap-1 border-t border-edge-soft pt-1.5">
                  <Star className="w-2.5 h-2.5 text-accent-gold fill-accent-gold" />
                  <span className="text-[9px] font-semibold text-ink">Verified Team Roster</span>
                </div>
              </div>
            </div>

            {/* Mini Footer Stats */}
            <div className="flex justify-between items-center border-t border-edge-soft pt-3">
              <div className="flex gap-4">
                <div className="flex flex-col">
                  <span className="text-[8px] text-ink-mute">TODAY&apos;S BOOKINGS</span>
                  <span className="text-xs font-semibold text-ok">14 Scheduled</span>
                </div>
                <div className="flex flex-col">
                  <span className="text-[8px] text-ink-mute">DEPOSIT STATUS</span>
                  <span className="text-xs font-semibold text-brand-ink">Protected</span>
                </div>
              </div>
              <div className="h-5 w-5 rounded bg-edge-soft flex items-center justify-center">
                <ArrowRight className="w-3 h-3 text-ink-mute" />
              </div>
            </div>
          </div>
        </div>
      </motion.div>
    </div>
  );
}

// -------------------------------------------------------------
// Interactive Accordion Item
// -------------------------------------------------------------
interface AccordionItemProps {
  question: string;
  answer: string;
  isOpen: boolean;
  onToggle: () => void;
}

function AccordionItem({ question, answer, isOpen, onToggle }: AccordionItemProps) {
  return (
    <GlassCard className="overflow-hidden mb-4" elevation={1}>
      <button
        onClick={onToggle}
        className="w-full px-6 py-5 flex items-center justify-between text-left focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--focus)] cursor-pointer group"
        aria-expanded={isOpen}
      >
        <span className="font-display font-semibold text-base sm:text-lg text-ink group-hover:text-brand-ink transition-colors duration-300 pr-4">
          {question}
        </span>
        <motion.div
          animate={{ rotate: isOpen ? 180 : 0 }}
          transition={{ type: 'spring', stiffness: 200, damping: 15 }}
          className="w-8 h-8 rounded-full bg-panel-2 flex items-center justify-center border border-edge shrink-0"
        >
          <ChevronDown className="w-4 h-4 text-ink-soft" />
        </motion.div>
      </button>
      <AnimatePresence initial={false}>
        {isOpen && (
          <motion.div
            initial={{ height: 0, opacity: 0 }}
            animate={{ height: 'auto', opacity: 1 }}
            exit={{ height: 0, opacity: 0 }}
            transition={{ type: 'spring', stiffness: 200, damping: 20 }}
          >
            <div className="px-6 pb-6 pt-3 text-ink-soft border-t border-edge-soft text-sm leading-relaxed">
              {answer}
            </div>
          </motion.div>
        )}
      </AnimatePresence>
    </GlassCard>
  );
}

// -------------------------------------------------------------
// Main Welcome & Landing Page Component
// -------------------------------------------------------------
export default function WelcomePage() {
  const router = useRouter();
  const { theme, setTheme } = useTheme();
  const [mounted, setMounted] = useState(false);
  const [activeTab, setActiveTab] = useState<'scheduler' | 'analytics' | 'wallet' | 'booking'>('scheduler');
  const [faqOpen, setFaqOpen] = useState<number | null>(null);
  const [mobileMenuOpen, setMobileMenuOpen] = useState(false);

  useEffect(() => {
    const timer = setTimeout(() => {
      setMounted(true);
    }, 0);
    return () => clearTimeout(timer);
  }, []);

  const glowColors = {
    scheduler: 'var(--brand-vivid)',
    analytics: 'var(--brand-orchid)',
    wallet: 'var(--brand-lilac)',
    booking: 'var(--brand-deep)',
  };
  const glowColor = glowColors[activeTab];

  const toggleFaq = (index: number) => {
    setFaqOpen(faqOpen === index ? null : index);
  };

  const osTabs = {
    scheduler: {
      name: 'Command Center',
      subtitle: 'Live Scheduler & Roster',
      description: 'Orchestrate appointments with real-time slot calculations, specialist assignment, and floor status tracking.',
      badge: 'OPERATIONS CONSOLE',
    },
    analytics: {
      name: 'Business Intelligence',
      subtitle: 'Insights & AI Copilot',
      description: 'Track revenue performance, client retention signals, popular services, and conversational metrics insights.',
      badge: 'MERCHANT INSIGHTS',
    },
    wallet: {
      name: 'Deposits & Checkout',
      subtitle: 'Booking Rules & Payments',
      description: 'Configure flexible booking deposit percentages and server-verified Flutterwave mobile money & card checkout.',
      badge: 'PAYMENT INTEGRITY',
    },
    booking: {
      name: 'Client Portal',
      subtitle: 'Immersive Booking Experience',
      description: 'Enable clients to discover venues, select treatments, reserve slots, and manage bookings effortlessly on any device.',
      badge: 'CLIENT EXPERIENCE',
    },
  };

  const gatewayPaths = [
    {
      id: 'book',
      title: 'Book an Appointment',
      description: 'Discover salons, spas, and specialists, inspect live availability, and reserve appointments online.',
      badge: 'CLIENT EXPERIENCE',
      icon: Calendar,
      accent: 'from-brand-vivid to-brand-deep',
      action: () => router.push('/book'),
      btnLabel: 'Book Now',
    },
    {
      id: 'signin',
      title: 'Sign In to Your Space',
      description: 'Access your business dashboard, team workspace, or client portal from one unified gateway.',
      badge: 'ACCESS GATEWAY',
      icon: User,
      accent: 'from-brand-orchid to-brand-vivid',
      action: () => router.push('/login'),
      btnLabel: 'Sign In',
    },
    {
      id: 'create',
      title: 'Register Your Business',
      description: 'Create your beauty or wellness workspace, set up services and pricing, invite staff, and go live.',
      badge: 'BUSINESS ONBOARDING',
      icon: Sparkles,
      accent: 'from-brand-deep via-brand-vivid to-brand-orchid',
      action: () => router.push('/register'),
      btnLabel: 'Launch Business',
    },
  ];

  const features = [
    {
      icon: Clock,
      title: 'Smart Slot Scheduling',
      description: 'Avoid overlapping bookings with dynamic time-slot calculation across staff schedules, service durations, and breaks.',
    },
    {
      icon: Laptop,
      title: 'Branded Experience Engine',
      description: 'Present your business with a dedicated booking experience styled around semantic themes and custom brand accents.',
    },
    {
      icon: Shield,
      title: 'Deposit & Payment Verification',
      description: 'Protect appointments with configurable deposit policies and server-verified Flutterwave card and mobile money checkout.',
    },
    {
      icon: TrendingUp,
      title: 'Business Intelligence',
      description: 'Monitor revenue trends, appointment volume, top-performing team members, and an integrated analytics copilot.',
    },
    {
      icon: Layers,
      title: 'Multi-Tenant Isolation',
      description: 'Every organization operates within strict PostgreSQL Row-Level Security (RLS) isolation with multi-branch support.',
    },
    {
      icon: Settings,
      title: 'Team & Specialist Rosters',
      description: 'Manage staff invitations, working hours, service specializations, commissions, and independent specialist profiles.',
    },
  ];

  const faqs = [
    {
      question: 'What is TYBUEL?',
      answer: 'TYBUEL is an emerging Beauty & Wellness Ecosystem under EOXY STUDIO — Yo.Experience. It brings client discovery and online booking together with a complete business-owner workspace built for salons, spas, studios, and wellness professionals.',
    },
    {
      question: 'Who is TYBUEL designed for?',
      answer: 'TYBUEL supports multi-staff beauty salons, wellness studios, barber lounges, and independent specialists, as well as the clients booking their services.',
    },
    {
      question: 'How fast can I set up my business workspace?',
      answer: 'Guided onboarding lets you set up your business profile, service menu, team invitations, and live online booking link in just a few minutes.',
    },
    {
      question: 'How are online payments and deposits handled?',
      answer: 'Businesses can require full payment, partial booking deposits, or pay-at-venue policies. Online checkouts verify server-side through Flutterwave, supporting cards and Mobile Money (MTN & Airtel).',
    },
    {
      question: 'What makes TYBUEL visually consistent across workspaces?',
      answer: 'Every interface is powered by the shared TYBUEL Design System using Space Grotesk display typography, deep-violet and lavender atmospheric tokens, and switchable theme presets.',
    },
  ];

  const handleLinkClick = (id: string) => {
    const el = document.getElementById(id);
    if (el) {
      el.scrollIntoView({ behavior: 'smooth' });
    }
  };

  return (
    <div className="min-h-screen bg-canvas text-ink overflow-hidden font-sans relative selection:bg-brand/30 selection:text-ink transition-colors duration-300">
      {/* Dynamic Cursor Glow */}
      {mounted && <CursorGlow color={glowColor} intensity={0.32} radius={360} />}

      {/* Floating Ambient Deep-Violet & Orchid Glows matching the TYBUEL Brand Board */}
      <div className="absolute inset-0 overflow-hidden pointer-events-none z-0">
        <motion.div
          animate={{
            x: [0, 70, -35, 0],
            y: [0, -100, 50, 0],
            scale: [1, 1.15, 0.95, 1],
          }}
          transition={{ duration: 25, repeat: Infinity, ease: 'easeInOut' }}
          className="absolute w-[560px] h-[560px] bg-brand-vivid/15 rounded-full blur-[150px] -top-96 -left-48"
        />
        <motion.div
          animate={{
            x: [0, -90, 40, 0],
            y: [0, 80, -70, 0],
            scale: [1, 0.92, 1.1, 1],
          }}
          transition={{ duration: 30, repeat: Infinity, ease: 'easeInOut' }}
          className="absolute w-[620px] h-[620px] bg-brand-orchid/12 rounded-full blur-[160px] top-1/3 -right-96"
        />
        <motion.div
          animate={{
            x: [0, 100, -60, 0],
            y: [0, 50, -80, 0],
            scale: [1, 1.08, 0.96, 1],
          }}
          transition={{ duration: 22, repeat: Infinity, ease: 'easeInOut' }}
          className="absolute w-[480px] h-[480px] bg-brand-deep/20 rounded-full blur-[150px] -bottom-48 left-1/4"
        />
      </div>

      {/* -------------------------------------------------------------
          Header / Floating Navigation Bar
          ------------------------------------------------------------- */}
      <nav className="fixed top-4 inset-x-4 h-16 z-50 max-w-7xl mx-auto">
        <div className="w-full h-full backdrop-blur-xl bg-panel/80 border border-edge rounded-2xl px-6 flex items-center justify-between shadow-xl">
          {/* Brand Logo */}
          <button
            type="button"
            className="flex items-center cursor-pointer focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--focus)] rounded-xl"
            onClick={() => window.scrollTo({ top: 0, behavior: 'smooth' })}
            aria-label="TYBUEL Home"
          >
            <TybuelLogo size="md" animated />
          </button>

          {/* Desktop Nav Links */}
          <div className="hidden md:flex items-center gap-8 text-sm text-ink-soft">
            <button onClick={() => handleLinkClick('gateway')} className="hover:text-brand-ink transition-colors duration-300 cursor-pointer font-medium">
              Gateway
            </button>
            <button onClick={() => handleLinkClick('experiences')} className="hover:text-brand-ink transition-colors duration-300 cursor-pointer font-medium">
              Business Experience
            </button>
            <button onClick={() => handleLinkClick('features')} className="hover:text-brand-ink transition-colors duration-300 cursor-pointer font-medium">
              Capabilities
            </button>
            <button onClick={() => handleLinkClick('faq')} className="hover:text-brand-ink transition-colors duration-300 cursor-pointer font-medium">
              FAQ
            </button>
            <button onClick={() => router.push('/pricing')} className="hover:text-brand-ink transition-colors duration-300 cursor-pointer font-medium">
              Pricing
            </button>
          </div>

          {/* CTAs */}
          <div className="hidden md:flex items-center gap-3">
            <ThemeToggleButton />
            <GlassButton variant="ghost" size="sm" onClick={() => router.push('/login')}>
              Sign In
            </GlassButton>
            <GlassButton variant="primary" size="sm" onClick={() => router.push('/register')} className="shadow-lg shadow-brand/20">
              Launch Business
            </GlassButton>
          </div>

          {/* Mobile Menu Button */}
          <button
            onClick={() => setMobileMenuOpen(!mobileMenuOpen)}
            aria-label={mobileMenuOpen ? 'Close navigation menu' : 'Open navigation menu'}
            className="md:hidden w-10 h-10 rounded-xl bg-panel-2 flex items-center justify-center border border-edge hover:border-edge-strong transition-colors text-ink"
          >
            {mobileMenuOpen ? <X className="w-5 h-5" /> : <Menu className="w-5 h-5" />}
          </button>
        </div>

        {/* Mobile Navigation Dropdown */}
        <AnimatePresence>
          {mobileMenuOpen && (
            <motion.div
              initial={{ opacity: 0, y: -10 }}
              animate={{ opacity: 1, y: 0 }}
              exit={{ opacity: 0, y: -10 }}
              className="absolute top-20 left-0 right-0 p-4 bg-panel/95 backdrop-blur-2xl border border-edge rounded-2xl flex flex-col gap-2 shadow-2xl md:hidden z-50"
            >
              <button
                onClick={() => { setMobileMenuOpen(false); handleLinkClick('gateway'); }}
                className="py-2.5 px-4 rounded-xl hover:bg-panel-2 text-left text-sm text-ink"
              >
                Gateway
              </button>
              <button
                onClick={() => { setMobileMenuOpen(false); handleLinkClick('experiences'); }}
                className="py-2.5 px-4 rounded-xl hover:bg-panel-2 text-left text-sm text-ink"
              >
                Business Experience
              </button>
              <button
                onClick={() => { setMobileMenuOpen(false); handleLinkClick('features'); }}
                className="py-2.5 px-4 rounded-xl hover:bg-panel-2 text-left text-sm text-ink"
              >
                Capabilities
              </button>
              <button
                onClick={() => { setMobileMenuOpen(false); handleLinkClick('faq'); }}
                className="py-2.5 px-4 rounded-xl hover:bg-panel-2 text-left text-sm text-ink"
              >
                FAQ
              </button>
              <button
                onClick={() => { setMobileMenuOpen(false); router.push('/pricing'); }}
                className="py-2.5 px-4 rounded-xl hover:bg-panel-2 text-left text-sm text-ink"
              >
                Pricing
              </button>

              {mounted && (
                <button
                  onClick={() => setTheme(theme === 'light' ? 'noir' : 'light')}
                  className="py-2.5 px-4 rounded-xl hover:bg-panel-2 text-left text-sm text-ink-soft flex items-center gap-2"
                >
                  <Palette className="w-4 h-4 text-brand-ink" />
                  <span>Theme: {theme === 'light' ? 'TYBUEL Light' : 'TYBUEL Noir'}</span>
                </button>
              )}

              <div className="h-px bg-edge-soft my-1" />

              <div className="flex flex-col gap-2.5">
                <GlassButton variant="secondary" size="md" onClick={() => { setMobileMenuOpen(false); router.push('/login'); }} className="w-full">
                  Sign In
                </GlassButton>
                <GlassButton variant="primary" size="md" onClick={() => { setMobileMenuOpen(false); router.push('/register'); }} className="w-full">
                  Launch Business
                </GlassButton>
              </div>
            </motion.div>
          )}
        </AnimatePresence>
      </nav>

      {/* -------------------------------------------------------------
          Hero Section
          ------------------------------------------------------------- */}
      <section className="relative z-10 pt-36 pb-20 px-4 sm:px-6 lg:px-8 max-w-7xl mx-auto flex flex-col items-center text-center">
        {/* Campaign Line Pill Badge */}
        <motion.div
          initial={{ opacity: 0, scale: 0.9 }}
          animate={{ opacity: 1, scale: 1 }}
          transition={{ type: 'spring', stiffness: 300, damping: 25 }}
          className="px-4 py-1.5 rounded-full bg-panel/80 border border-edge text-xs text-brand-ink font-medium tracking-wide flex items-center gap-2 mb-8 shadow-sm"
        >
          <TybuelMark size={16} />
          <span className="font-mono uppercase tracking-[0.18em] text-[11px] text-ink-soft">
            A New World Is Coming &middot; EOXY STUDIO
          </span>
        </motion.div>

        {/* Title Headline with Space Grotesk & Enduring Tagline */}
        <motion.h1
          initial={{ opacity: 0, y: 30 }}
          animate={{ opacity: 1, y: 0 }}
          transition={{ type: 'spring', stiffness: 100, damping: 20 }}
          className="font-display text-4xl sm:text-5xl md:text-6xl lg:text-7xl font-extrabold tracking-tight max-w-5xl leading-[1.08] mb-6 text-ink"
        >
          Beauty &amp; Wellness,{' '}
          <span className="text-brand-gradient">
            Connected.
          </span>
        </motion.h1>

        {/* Subtitle with Brand & Product Positioning */}
        <motion.p
          initial={{ opacity: 0, y: 20 }}
          animate={{ opacity: 1, y: 0 }}
          transition={{ type: 'spring', stiffness: 100, damping: 22, delay: 0.1 }}
          className="text-base sm:text-lg md:text-xl text-ink-soft max-w-3xl leading-relaxed mb-10 font-sans"
        >
          <strong className="text-ink font-semibold">TYBUEL</strong> is The Beauty &amp; Wellness Ecosystem under{' '}
          <span className="text-ink font-medium">EOXY STUDIO — Yo.Experience</span>. Connect clients, specialists, and salon businesses in one cinematic digital world.
        </motion.p>

        {/* Primary and Secondary Hero Actions */}
        <motion.div
          initial={{ opacity: 0, y: 20 }}
          animate={{ opacity: 1, y: 0 }}
          transition={{ type: 'spring', stiffness: 100, damping: 25, delay: 0.2 }}
          className="flex flex-col sm:flex-row gap-4 mb-16 z-10"
        >
          <GlassButton variant="primary" size="lg" onClick={() => handleLinkClick('gateway')} className="px-8 shadow-lg shadow-brand/20 flex gap-2 group">
            Enter the Ecosystem <ArrowRight className="w-5 h-5 group-hover:translate-x-1 transition-transform" />
          </GlassButton>
          <GlassButton variant="secondary" size="lg" onClick={() => handleLinkClick('experiences')} className="px-8 flex gap-2">
            Explore Business Experience
          </GlassButton>
        </motion.div>

        {/* Interactive 3D Mockup Container */}
        <motion.div
          initial={{ opacity: 0, y: 40 }}
          animate={{ opacity: 1, y: 0 }}
          transition={{ type: 'spring', stiffness: 120, damping: 20, delay: 0.3 }}
          className="w-full max-w-4xl z-10"
        >
          <InteractiveMockup />
        </motion.div>
      </section>

      {/* -------------------------------------------------------------
          Gateway Options Grid (Core Functionality Routes)
          ------------------------------------------------------------- */}
      <section id="gateway" className="relative z-10 py-20 px-4 sm:px-6 lg:px-8 max-w-7xl mx-auto">
        <div className="text-center mb-16">
          <h2 className="font-display text-3xl md:text-4xl font-bold mb-4 tracking-tight text-ink">
            Choose Your Destination
          </h2>
          <p className="text-ink-soft text-sm md:text-base max-w-xl mx-auto">
            Book your next appointment, enter your business or client space, or register a beauty &amp; wellness venue on TYBUEL.
          </p>
        </div>

        <div className="grid grid-cols-1 md:grid-cols-3 gap-6">
          {gatewayPaths.map((path) => {
            const Icon = path.icon;
            return (
              <GlassCard
                key={path.id}
                elevation={2}
                hoverable
                onClick={path.action}
                className="p-8 flex flex-col justify-between min-h-[22rem] group relative overflow-hidden text-left"
              >
                {/* Background soft glow gradient */}
                <div className={`absolute -right-24 -top-24 w-48 h-48 bg-gradient-to-br ${path.accent} opacity-0 group-hover:opacity-15 rounded-full blur-2xl transition-opacity duration-500`} />

                <div>
                  <div className="text-[10px] uppercase font-bold tracking-wider text-ink-mute mb-6 font-mono">
                    {path.badge}
                  </div>

                  <div className={`w-14 h-14 rounded-2xl bg-gradient-to-tr ${path.accent} flex items-center justify-center mb-6 shadow-lg border border-edge-soft group-hover:scale-105 transition-transform duration-300`}>
                    <Icon className="w-7 h-7 text-white" />
                  </div>

                  <h3 className="font-display text-2xl font-bold mb-3 tracking-tight group-hover:text-brand-ink transition-colors duration-300 text-ink">
                    {path.title}
                  </h3>

                  <p className="text-ink-soft text-sm leading-relaxed mb-6 font-normal">
                    {path.description}
                  </p>
                </div>

                <div className="flex items-center gap-2 text-ink group-hover:text-brand-ink font-medium text-sm transition-colors duration-300">
                  <span>{path.btnLabel}</span>
                  <ArrowRight className="w-4 h-4 group-hover:translate-x-1.5 transition-transform duration-300" />
                </div>
              </GlassCard>
            );
          })}
        </div>
      </section>

      {/* -------------------------------------------------------------
          Interactive Product Experience Showcase Widget
          ------------------------------------------------------------- */}
      <section id="experiences" className="relative z-10 py-20 px-4 sm:px-6 lg:px-8 max-w-7xl mx-auto border-t border-edge-soft">
        <div className="grid grid-cols-1 lg:grid-cols-12 gap-12 items-center">
          {/* Text descriptions */}
          <div className="lg:col-span-5 flex flex-col justify-center text-left">
            <span className="text-brand-ink text-xs uppercase tracking-widest font-bold font-mono mb-4 flex items-center gap-2">
              <Scissors className="w-3.5 h-3.5" /> EOXY STUDIO &middot; YO.EXPERIENCE
            </span>
            <h2 className="font-display text-3xl md:text-4xl font-extrabold mb-6 tracking-tight text-ink">
              The Beauty &amp; Wellness Business Experience
            </h2>
            <p className="text-ink-soft text-base leading-relaxed mb-8">
              TYBUEL unifies modern salon and wellness operations into one calm, connected suite — bridging live team scheduling, business intelligence, verified deposit checkout, and client booking portals.
            </p>

            {/* Selection bar */}
            <div className="flex flex-col gap-2.5">
              {(Object.keys(osTabs) as Array<keyof typeof osTabs>).map((key) => (
                <button
                  key={key}
                  onClick={() => setActiveTab(key)}
                  className={`w-full text-left p-4 rounded-xl transition-all duration-300 flex flex-col gap-1 border cursor-pointer ${
                    activeTab === key
                      ? 'bg-panel border-brand/45 text-ink shadow-md'
                      : 'bg-transparent border-transparent text-ink-soft hover:bg-panel/60 hover:text-ink'
                  }`}
                >
                  <div className="flex items-center justify-between">
                    <span className="font-semibold font-display text-sm">{osTabs[key].name}</span>
                    {activeTab === key && (
                      <motion.div layoutId="activeCheck">
                        <Check className="w-4 h-4 text-brand-ink" />
                      </motion.div>
                    )}
                  </div>
                  <span className="text-[11px] text-ink-mute font-normal leading-normal">{osTabs[key].subtitle}</span>
                </button>
              ))}
            </div>
          </div>

          {/* Interactive Live Switcher Preview Frame */}
          <div className="lg:col-span-7 flex justify-center w-full">
            <div className="w-full max-w-xl min-h-[360px] bg-panel/90 border border-edge rounded-3xl p-6 flex flex-col justify-between shadow-2xl relative overflow-hidden">
              <div className="absolute inset-0 z-0 pointer-events-none transition-all duration-500">
                <div
                  className="absolute top-1/2 left-1/2 -translate-x-1/2 -translate-y-1/2 w-64 h-64 rounded-full blur-[100px] opacity-20 transition-all duration-500"
                  style={{
                    background:
                      activeTab === 'scheduler'
                        ? 'var(--brand-vivid)'
                        : activeTab === 'analytics'
                        ? 'var(--brand-orchid)'
                        : activeTab === 'wallet'
                        ? 'var(--brand-lilac)'
                        : 'var(--brand-deep)',
                  }}
                />
              </div>

              {/* Top status header */}
              <div className="flex justify-between items-center z-10 pb-2 border-b border-edge-soft">
                <span className="text-[10px] text-ink-mute font-mono tracking-widest">TYBUEL EXPERIENCE</span>
                <span className="text-[9px] px-2 py-0.5 rounded-full bg-panel-2 border border-edge text-ink-soft">
                  {osTabs[activeTab].badge}
                </span>
              </div>

              {/* Dynamic mockup interface card */}
              <div className="z-10 my-6 flex-grow flex items-center justify-center w-full">
                <AnimatePresence mode="wait">
                  <motion.div
                    key={activeTab}
                    initial={{ opacity: 0, scale: 0.95, y: 15 }}
                    animate={{ opacity: 1, scale: 1, y: 0 }}
                    exit={{ opacity: 0, scale: 0.95, y: -15 }}
                    transition={{ type: 'spring', stiffness: 200, damping: 20 }}
                    className="w-full flex items-center justify-center"
                  >
                    {activeTab === 'scheduler' && (
                      <div className="w-full flex flex-col justify-between text-left font-sans text-xs bg-panel-2/60 backdrop-blur-md border border-edge-soft rounded-2xl p-5 shadow-xl">
                        <div className="flex justify-between items-center pb-2 border-b border-edge-soft mb-3">
                          <div className="flex flex-col">
                            <span className="text-[9px] text-ink-mute tracking-wider font-mono">LIVE BOOKINGS TIMELINE</span>
                            <span className="text-[13px] font-semibold font-display text-ink">Today&apos;s Floor</span>
                          </div>
                          <div className="px-2 py-0.5 rounded-full bg-brand/10 border border-brand/25 text-brand-ink text-[8px] font-medium tracking-wide">
                            Synchronized
                          </div>
                        </div>

                        <div className="flex flex-col gap-2.5 flex-grow">
                          <div className="bg-panel border border-edge-soft rounded-xl p-3 flex flex-col gap-2 relative overflow-hidden">
                            <div className="flex justify-between items-center text-[9px]">
                              <span className="text-ink-mute font-medium">10:00 AM - 11:30 AM</span>
                              <span className="text-brand-ink font-semibold bg-brand/10 px-1.5 py-0.5 rounded text-[8px]">In Progress</span>
                            </div>
                            <div className="flex items-center gap-2.5">
                              <div className="w-7 h-7 rounded-full bg-gradient-to-tr from-brand to-brand-2 flex items-center justify-center text-xs font-semibold text-white">EV</div>
                              <div className="flex flex-col">
                                <span className="text-ink font-medium text-[11px]">Eleanor Vance</span>
                                <span className="text-ink-soft text-[9px]">Scalp &amp; Hair Therapy &middot; Julian</span>
                              </div>
                            </div>
                            <div className="w-full bg-edge-soft h-1 rounded-full overflow-hidden mt-1">
                              <motion.div
                                className="h-full bg-gradient-to-r from-brand to-brand-2"
                                initial={{ width: '0%' }}
                                animate={{ width: '65%' }}
                                transition={{ duration: 1.5, ease: 'easeOut' }}
                              />
                            </div>
                          </div>

                          <div className="bg-panel border border-edge-soft rounded-xl p-3 flex flex-col gap-2 opacity-85">
                            <div className="flex justify-between items-center text-[9px]">
                              <span className="text-ink-mute font-medium">11:45 AM - 12:30 PM</span>
                              <span className="text-ink-soft bg-panel-2 px-1.5 py-0.5 rounded font-medium text-[8px]">Confirmed</span>
                            </div>
                            <div className="flex items-center gap-2.5">
                              <div className="w-7 h-7 rounded-full bg-gradient-to-tr from-brand-orchid to-brand-vivid flex items-center justify-center text-xs font-semibold text-white">MS</div>
                              <div className="flex flex-col">
                                <span className="text-ink font-medium text-[11px]">Marcus Sterling</span>
                                <span className="text-ink-soft text-[9px]">Classic Beard Sculpt &middot; Sophia</span>
                              </div>
                            </div>
                          </div>
                        </div>

                        <div className="flex justify-between items-center border-t border-edge-soft pt-3 mt-3 text-[9px]">
                          <div className="flex gap-4">
                            <div className="flex flex-col">
                              <span className="text-ink-mute text-[7px] uppercase font-mono">Specialists On Duty</span>
                              <span className="text-ink font-medium">3 Active</span>
                            </div>
                            <div className="flex flex-col">
                              <span className="text-ink-mute text-[7px] uppercase font-mono">Slot Status</span>
                              <span className="text-ok font-medium">Conflict-Free</span>
                            </div>
                          </div>
                          <div className="px-2 py-0.5 rounded bg-panel text-ink-soft border border-edge font-mono text-[8px]">
                            + New Walk-In
                          </div>
                        </div>
                      </div>
                    )}

                    {activeTab === 'analytics' && (
                      <div className="w-full flex flex-col justify-between text-left font-sans text-xs bg-panel-2/60 backdrop-blur-md border border-edge-soft rounded-2xl p-5 shadow-xl">
                        <div className="flex justify-between items-center pb-2 border-b border-edge-soft mb-3">
                          <div className="flex flex-col">
                            <span className="text-[9px] text-ink-mute tracking-wider font-mono">BUSINESS INTELLIGENCE</span>
                            <span className="text-[13px] font-semibold font-display text-ink">Performance &amp; Copilot</span>
                          </div>
                          <div className="px-2 py-0.5 rounded-full bg-brand/10 border border-brand/25 text-brand-ink text-[8px] font-medium tracking-wide">
                            Live Metrics
                          </div>
                        </div>

                        <div className="grid grid-cols-3 gap-2 mb-3">
                          <div className="bg-panel border border-edge-soft rounded-lg p-2 flex flex-col">
                            <span className="text-ink-mute text-[7px] uppercase font-mono">Revenue Pulse</span>
                            <span className="text-brand-ink font-bold text-xs font-display mt-0.5">UGX 2.4M</span>
                            <span className="text-ok text-[6px] font-medium mt-0.5">Verified bookings</span>
                          </div>
                          <div className="bg-panel border border-edge-soft rounded-lg p-2 flex flex-col">
                            <span className="text-ink-mute text-[7px] uppercase font-mono">Retention</span>
                            <span className="text-ink font-bold text-xs font-display mt-0.5">88.5%</span>
                            <span className="text-ok text-[6px] font-medium mt-0.5">Repeat guests</span>
                          </div>
                          <div className="bg-panel border border-edge-soft rounded-lg p-2 flex flex-col">
                            <span className="text-ink-mute text-[7px] uppercase font-mono">AI Copilot</span>
                            <span className="text-brand-ink font-bold text-xs font-display mt-0.5">Ready</span>
                            <span className="text-ink-mute text-[6px] mt-0.5">Ask insights</span>
                          </div>
                        </div>

                        <div className="bg-panel border border-edge-soft rounded-xl p-3 flex flex-col">
                          <div className="flex justify-between items-center text-[7px] text-ink-mute border-b border-edge-soft pb-1.5 mb-2">
                            <span>SERVICE MIX INSIGHTS</span>
                            <span>ACTIVE PERIOD</span>
                          </div>
                          <div className="flex flex-col gap-2">
                            <div className="flex flex-col gap-0.5">
                              <div className="flex justify-between text-[8px] text-ink-soft">
                                <span>Hair Styling &amp; Treatment</span>
                                <span className="font-semibold text-ink">48%</span>
                              </div>
                              <div className="w-full bg-edge-soft h-1 rounded-full overflow-hidden">
                                <div className="h-full bg-gradient-to-r from-brand to-brand-2 rounded-full" style={{ width: '48%' }} />
                              </div>
                            </div>
                            <div className="flex flex-col gap-0.5">
                              <div className="flex justify-between text-[8px] text-ink-soft">
                                <span>Grooming &amp; Sculpting</span>
                                <span className="font-semibold text-ink">32%</span>
                              </div>
                              <div className="w-full bg-edge-soft h-1 rounded-full overflow-hidden">
                                <div className="h-full bg-brand-2 rounded-full" style={{ width: '32%' }} />
                              </div>
                            </div>
                            <div className="flex flex-col gap-0.5">
                              <div className="flex justify-between text-[8px] text-ink-soft">
                                <span>Wellness &amp; Skin Care</span>
                                <span className="font-semibold text-ink">20%</span>
                              </div>
                              <div className="w-full bg-edge-soft h-1 rounded-full overflow-hidden">
                                <div className="h-full bg-gradient-to-r from-brand-orchid to-brand-lilac rounded-full" style={{ width: '20%' }} />
                              </div>
                            </div>
                          </div>
                        </div>
                      </div>
                    )}

                    {activeTab === 'wallet' && (
                      <div className="w-full flex flex-col justify-between text-left font-sans text-xs bg-panel-2/60 backdrop-blur-md border border-edge-soft rounded-2xl p-5 shadow-xl">
                        <div className="flex justify-between items-center pb-2 border-b border-edge-soft mb-3">
                          <div className="flex flex-col">
                            <span className="text-[9px] text-ink-mute tracking-wider font-mono">BOOKING PAYMENT ENGINE</span>
                            <span className="text-[13px] font-semibold font-display text-ink">Deposits &amp; Checkout</span>
                          </div>
                          <div className="px-2 py-0.5 rounded-full bg-brand/10 border border-brand/25 text-brand-ink text-[8px] font-medium tracking-wide">
                            Server Verified
                          </div>
                        </div>

                        <div className="bg-gradient-to-br from-brand-vivid/12 to-brand-deep/10 border border-brand/25 rounded-2xl p-4 mb-3 flex justify-between items-center">
                          <div className="flex flex-col">
                            <span className="text-[8px] text-brand-ink uppercase font-mono tracking-wider font-semibold">Booking Protection</span>
                            <span className="text-base font-bold font-display text-ink mt-0.5">30% Deposit Policy</span>
                            <span className="text-[7px] text-ink-mute mt-0.5">Provider-scoped Flutterwave checkout</span>
                          </div>
                          <div className="flex flex-col text-right">
                            <span className="text-[8px] text-ink-mute uppercase font-mono">Channels</span>
                            <span className="text-xs font-semibold text-ink mt-0.5">Mobile Money &amp; Card</span>
                            <span className="text-[7px] text-ok mt-0.5">MTN &middot; Airtel &middot; Visa</span>
                          </div>
                        </div>

                        <div className="bg-panel border border-edge-soft rounded-xl p-3 flex flex-col justify-between">
                          <div className="flex justify-between items-center text-[8px] text-ink-mute border-b border-edge-soft pb-2 mb-2">
                            <span>VERIFICATION SAFEGUARDS</span>
                            <span className="text-brand-ink font-semibold text-[8px] font-mono">Active</span>
                          </div>

                          <div className="flex flex-col gap-2 text-[9px]">
                            <div className="flex justify-between items-center">
                              <span className="text-ink-soft">Amount &amp; currency validation</span>
                              <span className="font-semibold text-ok font-mono">Enforced</span>
                            </div>
                            <div className="flex justify-between items-center">
                              <span className="text-ink-soft">Webhook signature verification</span>
                              <span className="font-semibold text-ok font-mono">Verified</span>
                            </div>
                            <div className="flex justify-between items-center border-t border-edge-soft pt-2 mt-1">
                              <span className="text-ink-mute">Flexible checkout options</span>
                              <span className="font-medium text-ink font-mono">Online or Venue</span>
                            </div>
                          </div>
                        </div>
                      </div>
                    )}

                    {activeTab === 'booking' && (
                      <div className="w-full flex flex-col justify-center items-center py-2 relative overflow-hidden">
                        <div className="w-[185px] aspect-[1/2] border-4 border-edge rounded-[28px] shadow-2xl relative flex flex-col overflow-hidden text-left bg-panel">
                          <div className="h-4 w-full flex justify-center items-center relative z-10">
                            <div className="w-12 h-1.5 bg-edge rounded-full" />
                          </div>

                          <div className="flex-1 p-3 flex flex-col justify-between text-ink relative z-10 text-[7px] leading-relaxed">
                            <div className="flex justify-between items-center border-b border-edge-soft pb-1">
                              <div className="flex items-center gap-1">
                                <TybuelMark size={12} />
                                <span className="font-semibold text-[8px] font-display text-ink">Studio Serenity</span>
                              </div>
                              <span className="px-1 py-0.5 rounded-full bg-ok/15 text-ok font-medium font-mono text-[5px]">Open</span>
                            </div>

                            <div className="flex flex-col gap-1.5 my-2 flex-grow justify-center">
                              <span className="text-[6px] text-ink-mute uppercase font-mono tracking-wider font-semibold">Select Treatment</span>
                              <div className="bg-panel-2 border border-edge rounded-lg p-1.5 flex justify-between items-center">
                                <div className="flex flex-col">
                                  <span className="font-medium text-[8px] text-ink">Silk Press &amp; Ritual</span>
                                  <span className="text-ink-mute text-[6px]">90 min &middot; UGX 85,000</span>
                                </div>
                                <Check className="w-2 h-2 text-brand-ink" />
                              </div>

                              <span className="text-[6px] text-ink-mute uppercase font-mono tracking-wider font-semibold">Select Specialist</span>
                              <div className="flex gap-1.5">
                                <div className="bg-panel-2 border border-edge rounded-lg p-1.5 flex-1 flex flex-col items-center gap-0.5">
                                  <div className="w-5 h-5 rounded-full bg-brand/20 border border-brand/30 flex items-center justify-center text-[7px] text-brand-ink font-semibold">J</div>
                                  <span className="font-medium text-[6px] text-ink">Julian</span>
                                </div>
                                <div className="bg-brand/15 border border-brand/40 rounded-lg p-1.5 flex-1 flex flex-col items-center gap-0.5 relative">
                                  <div className="w-5 h-5 rounded-full bg-brand-2/25 border border-brand-2/30 flex items-center justify-center text-[7px] text-ink font-semibold">S</div>
                                  <span className="font-medium text-[6px] text-ink">Sophia</span>
                                  <div className="absolute -top-0.5 -right-0.5 w-2 h-2 rounded-full bg-brand flex items-center justify-center text-[4px] text-on-brand font-bold">★</div>
                                </div>
                              </div>
                            </div>

                            <div className="w-full py-1.5 bg-gradient-to-r from-brand to-brand-2 text-on-brand text-center font-bold font-display rounded-lg shadow-md tracking-wider text-[7px]">
                              Confirm Reservation
                            </div>
                          </div>
                        </div>
                      </div>
                    )}
                  </motion.div>
                </AnimatePresence>
              </div>

              {/* Console feature specifications list */}
              <div className="z-10 flex flex-wrap gap-2 justify-center border-t border-edge-soft pt-4">
                <span className="text-[9px] px-2.5 py-1 rounded-full bg-panel-2 text-ink-soft flex items-center gap-1 font-mono border border-edge-soft">
                  <span className="w-1 h-1 rounded-full bg-brand" />
                  Server-Verified Checkout
                </span>
                <span className="text-[9px] px-2.5 py-1 rounded-full bg-panel-2 text-ink-soft flex items-center gap-1 font-mono border border-edge-soft">
                  <span className="w-1 h-1 rounded-full bg-brand" />
                  PostgreSQL RLS Isolation
                </span>
                <span className="text-[9px] px-2.5 py-1 rounded-full bg-panel-2 text-ink-soft flex items-center gap-1 font-mono border border-edge-soft">
                  <span className="w-1 h-1 rounded-full bg-brand" />
                  Dedicated Venue Slugs
                </span>
              </div>
            </div>
          </div>
        </div>
      </section>

      {/* -------------------------------------------------------------
          Platform Features Grid Matrix
          ------------------------------------------------------------- */}
      <section id="features" className="relative z-10 py-20 px-4 sm:px-6 lg:px-8 max-w-7xl mx-auto border-t border-edge-soft">
        <div className="text-center mb-16">
          <span className="text-brand-ink text-xs uppercase tracking-widest font-bold font-mono mb-4 flex items-center justify-center gap-2">
            <Award className="w-3.5 h-3.5" /> THE TYBUEL ADVANTAGE
          </span>
          <h2 className="font-display text-3xl md:text-4xl font-bold mb-4 tracking-tight text-ink">
            Cinematic. Refined. Connected.
          </h2>
          <p className="text-ink-soft text-sm md:text-base max-w-xl mx-auto">
            An ecosystem uniting thoughtful client experiences with structured scheduling, deposit protection, and tenant isolation.
          </p>
        </div>

        <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6">
          {features.map((feat, idx) => {
            const Icon = feat.icon;
            return (
              <GlassCard
                key={idx}
                elevation={1}
                hoverable
                className="p-6 text-left flex flex-col justify-between group"
              >
                <div>
                  <div className="w-10 h-10 rounded-xl bg-panel-2 border border-edge flex items-center justify-center mb-5 text-brand-ink shadow-sm">
                    <Icon className="w-5 h-5" />
                  </div>
                  <h3 className="font-display font-semibold text-lg text-ink mb-2 tracking-tight group-hover:text-brand-ink transition-colors duration-300">
                    {feat.title}
                  </h3>
                  <p className="text-ink-soft text-xs md:text-sm leading-relaxed">
                    {feat.description}
                  </p>
                </div>
              </GlassCard>
            );
          })}
        </div>
      </section>

      {/* -------------------------------------------------------------
          FAQ Accordion Section
          ------------------------------------------------------------- */}
      <section id="faq" className="relative z-10 py-20 px-4 sm:px-6 lg:px-8 max-w-3xl mx-auto border-t border-edge-soft">
        <div className="text-center mb-16">
          <h2 className="font-display text-3xl md:text-4xl font-bold mb-4 tracking-tight text-ink">
            Frequently Asked Questions
          </h2>
          <p className="text-ink-soft text-sm">
            Everything you need to know about the TYBUEL ecosystem.
          </p>
        </div>

        <div className="w-full">
          {faqs.map((faq, index) => (
            <AccordionItem
              key={index}
              question={faq.question}
              answer={faq.answer}
              isOpen={faqOpen === index}
              onToggle={() => toggleFaq(index)}
            />
          ))}
        </div>
      </section>

      {/* -------------------------------------------------------------
          Footer Section
          ------------------------------------------------------------- */}
      <footer className="relative z-10 bg-panel/80 border-t border-edge-soft pt-16 pb-10 px-4 sm:px-6 lg:px-8">
        <div className="max-w-7xl mx-auto">
          <div className="grid grid-cols-1 md:grid-cols-4 gap-10 mb-14 text-left">
            {/* Branding Column */}
            <div className="md:col-span-2 flex flex-col gap-4">
              <div className="flex items-center">
                <TybuelLogo size="md" showTagline showTrademark />
              </div>
              <p className="text-ink-soft text-xs md:text-sm leading-relaxed max-w-sm mt-1">
                TYBUEL is The Beauty &amp; Wellness Ecosystem under{' '}
                <span className="text-ink font-semibold">EOXY STUDIO — Yo.Experience</span>. Beauty &amp; Wellness, Connected.
              </p>

              <div className="flex flex-col gap-2 mt-1">
                <div className="flex items-center gap-2 text-ink-soft text-xs">
                  <Sparkles className="w-4 h-4 text-brand-ink" />
                  <span>A New World Is Coming</span>
                </div>
                <div className="flex items-center gap-2 text-ink-soft text-xs">
                  <Mail className="w-4 h-4 text-brand-ink" />
                  <span>EOXY STUDIO &middot; Yo.Experience</span>
                </div>
              </div>
            </div>

            {/* Destination Links */}
            <div>
              <h4 className="font-display font-semibold text-xs text-ink uppercase tracking-widest mb-4">
                ECOSYSTEM
              </h4>
              <ul className="flex flex-col gap-2 text-xs text-ink-soft">
                <li>
                  <button onClick={() => router.push('/book')} className="hover:text-brand-ink transition-colors text-left cursor-pointer">
                    Discover &amp; Book
                  </button>
                </li>
                <li>
                  <button onClick={() => router.push('/portal/login')} className="hover:text-brand-ink transition-colors text-left cursor-pointer">
                    Client Portal
                  </button>
                </li>
                <li>
                  <button onClick={() => router.push('/login')} className="hover:text-brand-ink transition-colors text-left cursor-pointer">
                    Business Sign In
                  </button>
                </li>
                <li>
                  <button onClick={() => router.push('/register')} className="hover:text-brand-ink transition-colors text-left cursor-pointer">
                    Launch Your Business
                  </button>
                </li>
              </ul>
            </div>

            {/* Overview Links */}
            <div>
              <h4 className="font-display font-semibold text-xs text-ink uppercase tracking-widest mb-4">
                OVERVIEW
              </h4>
              <ul className="flex flex-col gap-2 text-xs text-ink-soft">
                <li>
                  <button onClick={() => handleLinkClick('gateway')} className="hover:text-brand-ink transition-colors text-left cursor-pointer">
                    Portal Gateway
                  </button>
                </li>
                <li>
                  <button onClick={() => handleLinkClick('experiences')} className="hover:text-brand-ink transition-colors text-left cursor-pointer">
                    Business Experience
                  </button>
                </li>
                <li>
                  <button onClick={() => handleLinkClick('features')} className="hover:text-brand-ink transition-colors text-left cursor-pointer">
                    Platform Capabilities
                  </button>
                </li>
                <li>
                  <button onClick={() => handleLinkClick('faq')} className="hover:text-brand-ink transition-colors text-left cursor-pointer">
                    FAQ
                  </button>
                </li>
                <li>
                  <button onClick={() => router.push('/pricing')} className="hover:text-brand-ink transition-colors text-left cursor-pointer">
                    Pricing
                  </button>
                </li>
              </ul>
            </div>
          </div>

          <div className="flex flex-col sm:flex-row justify-between items-center border-t border-edge-soft pt-8 gap-4 text-center">
            <span className="text-[11px] text-ink-mute">
              &copy; {new Date().getFullYear()} TYBUEL by EOXY STUDIO — Yo.Experience. All rights reserved.
            </span>
            <div className="flex items-center gap-6 text-[10px] text-ink-mute">
              <span className="flex items-center gap-1.5">
                <Shield className="w-3.5 h-3.5 text-ok" /> PostgreSQL RLS Isolated
              </span>
              <span className="flex items-center gap-1.5">
                <Laptop className="w-3.5 h-3.5 text-brand-ink" /> TYBUEL Design System
              </span>
            </div>
          </div>
        </div>
      </footer>
    </div>
  );
}
