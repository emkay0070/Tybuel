'use client';

import Image from 'next/image';
import Link from 'next/link';
import { useEffect, useRef, useState } from 'react';
import type { ReactNode } from 'react';
import { ArrowDownRight, ArrowRight, ArrowUpRight, BriefcaseBusiness, CalendarDays, Check, ChevronDown, Heart, Menu, Scissors, Sparkles, Users, Waves, X } from 'lucide-react';
import TybuelLogo, { TybuelMark } from '@/components/ui/TybuelLogo';
import { ThemeToggleButton } from '@/components/ui/ThemeToggleButton';

type World = 'businesses' | 'professionals' | 'customers';
const worlds: Array<{ id: World; title: string; name: string; message: string; icon: typeof Scissors; tone: string }> = [
  { id: 'businesses', title: 'The Builders', name: 'Businesses', message: 'Build beyond the chair.', icon: Scissors, tone: 'violet' },
  { id: 'professionals', title: 'The Creators', name: 'Professionals', message: 'Your craft. Your own world.', icon: Sparkles, tone: 'rose' },
  { id: 'customers', title: 'The Experiencers', name: 'Customers', message: 'A little more you.', icon: Heart, tone: 'ocean' },
];

const faqItems = [
  { q: 'What is TYBUEL?', a: 'TYBUEL — The Beauty & Wellness Ecosystem — connects customer discovery and booking with the tools businesses and independent specialists use to manage their work.' },
  { q: 'Who is TYBUEL designed for?', a: 'TYBUEL brings together beauty and wellness businesses, independent specialists and the customers who book their services. Salons and barbershops are the initial business focus.' },
  { q: 'Can I use TYBUEL for my barbershop?', a: 'Yes. Salons and barbershops are priorities for the initial business release. Registration shows the business types currently available to start.' },
  { q: 'Can I register as an independent specialist?', a: 'Yes. Choose the Professional journey in registration to begin the existing specialist setup and verification process.' },
  { q: 'Do my customers need an account to book?', a: 'Customers can discover public provider pages and start booking there. The selected booking journey will show any account step it requires.' },
  { q: 'Can I manage multiple business locations?', a: 'Location capacity depends on the package shown in the live catalogue. Available locations and limits are displayed with each plan.' },
  { q: 'How does the free trial work?', a: 'Eligible new workspaces can start the existing 30-day trial without adding a payment card. Registration and membership eligibility determine whether the trial is available.' },
  { q: 'How are payments handled?', a: 'Businesses can record payments in TYBUEL. Online payment processing depends on provider configuration and availability; it is not enabled for every business.' },
  { q: 'What happens when my free trial ends?', a: 'Your membership state and selected package determine continued access. Review the live package details and membership options in your workspace.' },
];

const audiences = [
  { name: 'Hair & beauty salons', note: 'The initial business focus', icon: Scissors, hue: 'text-brand-ink' },
  { name: 'Barbershops', note: 'The initial business focus', icon: BriefcaseBusiness, hue: 'text-brand-orchid' },
  { name: 'Independent specialists', note: 'A dedicated professional journey', icon: Sparkles, hue: 'text-[#d184bd]' },
  { name: 'Spas & wellness businesses', note: 'A place in the wider ecosystem', icon: Waves, hue: 'text-[#62b6a9]' },
];

function Eyebrow({ number, children, light = false, themeAware = false }: { number: string; children: ReactNode; light?: boolean; themeAware?: boolean }) {
  const tone = themeAware ? 'landing-eyebrow-theme' : light ? 'landing-eyebrow-light' : 'text-brand-ink';
  return <p className={`text-[11px] font-medium uppercase tracking-[.2em] ${tone}`}><span className="mr-3 font-mono opacity-70">{number}</span>{children}</p>;
}

function Constellation({ selected, onSelect }: { selected: World; onSelect: (world: World) => void }) {
  return (
    <div className="relative mx-auto aspect-[1.08/1] w-full max-w-[660px] sm:aspect-[1.25/1]" aria-label="Choose one of the three connected TYBUEL worlds">
      <svg className="absolute inset-0 size-full overflow-visible" viewBox="0 0 660 520" fill="none" aria-hidden="true">
        <ellipse cx="330" cy="258" rx="283" ry="147" transform="rotate(-8 330 258)" stroke="currentColor" strokeOpacity=".14" />
        <ellipse cx="330" cy="258" rx="232" ry="121" transform="rotate(7 330 258)" stroke="currentColor" strokeOpacity=".1" />
        <path d="M137 160C240 125 247 276 330 260C404 246 440 130 523 164" stroke="url(#worlds-line)" strokeWidth="2" strokeOpacity=".8" />
        <path d="M137 160C186 224 250 365 330 390C406 366 476 233 523 164" stroke="currentColor" strokeOpacity=".2" />
        <defs><linearGradient id="worlds-line"><stop stopColor="#a765ef"/><stop offset=".52" stopColor="#d89ac9"/><stop offset="1" stopColor="#72c5b8"/></linearGradient></defs>
      </svg>
      <div className="absolute left-1/2 top-[49%] z-10 grid size-24 -translate-x-1/2 -translate-y-1/2 place-items-center rounded-full border border-brand-ink/30 bg-panel/70 shadow-[0_0_70px_rgba(153,83,238,.18)] backdrop-blur sm:size-32">
        <div className="absolute inset-[-13px] rounded-full border border-brand-ink/15" aria-hidden />
        <TybuelMark size={52} className="drop-shadow-[0_0_18px_rgba(182,103,255,.5)] sm:!size-[62px]" />
      </div>
      {worlds.map((world, index) => {
        const Icon = world.icon;
        const position = index === 0 ? 'left-[3%] top-[14%] sm:left-[7%] sm:top-[13%]' : index === 1 ? 'right-[3%] top-[14%] sm:right-[7%] sm:top-[13%]' : 'left-1/2 top-[72%] -translate-x-1/2';
        const active = selected === world.id;
        return <button key={world.id} type="button" aria-pressed={active} onClick={() => onSelect(world.id)} className={`group absolute ${position} z-20 flex w-[132px] flex-col items-center rounded-2xl px-2 py-2 text-center transition-transform duration-300 hover:-translate-y-1 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-brand-ink motion-reduce:transition-none sm:w-[180px]`}>
          <span className={`mb-2 grid size-[66px] place-items-center rounded-full border border-white/15 shadow-[0_12px_48px_rgba(9,3,25,.24)] transition-all sm:size-[88px] ${world.tone === 'violet' ? 'bg-[radial-gradient(circle_at_32%_25%,#d4a2ff,#7740a5_58%,#342044)]' : world.tone === 'rose' ? 'bg-[radial-gradient(circle_at_32%_25%,#f2c5e7,#a26aa3_58%,#482744)]' : 'bg-[radial-gradient(circle_at_32%_25%,#b6f1e1,#4d9b94_58%,#183c43)]'} ${active ? 'scale-105 ring-2 ring-brand-ink/75 ring-offset-4 ring-offset-canvas' : ''}`}><Icon size={27} strokeWidth={1.5} className="text-white sm:size-8" /></span>
          <span className="font-display text-sm font-semibold text-ink sm:text-lg">{world.name}</span><span className="mt-1 text-[9px] uppercase tracking-[.12em] text-ink-mute sm:text-[10px]">{world.title}</span>
        </button>;
      })}
      <span className="absolute left-[34%] top-[25%] size-2 rounded-full bg-brand-orchid shadow-[0_0_12px_currentColor] motion-safe:animate-pulse" aria-hidden />
      <span className="absolute right-[31%] top-[40%] size-1.5 rounded-full bg-[#84d4c5] motion-safe:animate-pulse" aria-hidden />
      <span className="absolute bottom-[28%] right-[23%] size-1.5 rounded-full bg-brand-lilac motion-safe:animate-pulse" aria-hidden />
    </div>
  );
}

function BusinessComposition() {
  return <div data-reveal data-reveal-delay="1" className="relative mx-auto w-full max-w-[650px] py-8 sm:py-12" aria-label="Illustrative TYBUEL appointment and team workspace">
    <div className="absolute inset-x-8 top-1/2 aspect-square -translate-y-1/2 rounded-full border border-brand-ink/15 sm:inset-x-16" aria-hidden />
    <div className="absolute inset-x-16 top-1/2 aspect-square -translate-y-1/2 rounded-full border border-brand-ink/10 sm:inset-x-28" aria-hidden />
    <div className="relative ml-auto w-[92%] rounded-[2rem] bg-panel/85 p-4 shadow-[0_30px_100px_rgba(47,21,83,.16)] backdrop-blur-lg sm:w-[84%] sm:p-6">
      <div className="flex items-center justify-between border-b border-edge-soft pb-4"><div><span className="text-[10px] uppercase tracking-[.18em] text-brand-ink">Today at Grace Studio</span><p className="mt-1 font-display text-xl font-semibold">Appointments</p></div><span className="grid size-10 place-items-center rounded-full bg-brand/10 text-brand-ink"><CalendarDays size={18} /></span></div>
      <div className="mt-2">
        {[
          ['09:30', 'Amara K.', 'Consultation', 'In service'],
          ['11:00', 'Nia M.', 'Wash & style', 'Confirmed'],
          ['13:15', 'Milo R.', 'Colour refresh', 'Upcoming'],
        ].map(([time, customer, service, status], i) => <div key={time} className={`grid grid-cols-[3.5rem_1fr_auto] items-center gap-x-3 border-b border-edge-soft py-4 last:border-0 sm:grid-cols-[4.5rem_1fr_auto] ${i === 0 ? 'rounded-xl bg-brand/5 px-2' : ''}`}><span className="font-mono text-sm font-medium text-brand-ink">{time}</span><span className="min-w-0"><strong className="block truncate text-sm font-semibold">{customer}</strong><span className="block truncate text-xs text-ink-soft">{service}</span></span><span className={`text-[10px] sm:text-xs ${i === 0 ? 'text-ok' : 'text-ink-mute'}`}>{status}</span></div>)}
      </div>
      <p className="mt-3 text-[10px] text-ink-mute">Illustrative workspace preview · Sample appointment details</p>
    </div>
    <div className="absolute -left-1 top-[16%] rounded-2xl border border-brand-ink/20 bg-panel/85 px-3 py-2.5 shadow-lg backdrop-blur sm:left-0 sm:px-4"><span className="flex items-center gap-2 text-xs font-medium"><Users size={15} className="text-brand-ink" /> A connected team</span></div>
    <div className="absolute -bottom-1 left-[8%] rounded-2xl border border-[#d184bd]/25 bg-panel/90 px-3 py-2.5 shadow-lg backdrop-blur sm:left-[14%]"><span className="flex items-center gap-2 text-xs font-medium"><Check size={15} className="text-[#d184bd]" /> More room for care</span></div>
  </div>;
}

function PortalFragments() {
  return <div className="pointer-events-none absolute inset-0 hidden sm:block" aria-hidden="true">
    <div data-float className="portal-fragment absolute left-[3%] top-[23%] flex min-w-[168px] items-center gap-3 rounded-2xl border border-[#e4a9ff]/55 bg-[#531878]/65 px-3 py-3 text-white shadow-[0_12px_45px_rgba(23,5,42,.38)] backdrop-blur-md sm:min-w-[180px] sm:px-4">
      <span className="grid size-9 place-items-center rounded-xl bg-[#bd5df5]/30"><CalendarDays size={18} /></span><span><strong className="block text-xs">Bookings</strong><span className="mt-1 block h-1 w-16 rounded-full bg-white/35" /><span className="mt-1 block h-1 w-10 rounded-full bg-white/20" /></span>
    </div>
    <div data-float className="portal-fragment absolute right-[2%] top-[20%] flex min-w-[150px] items-center gap-3 rounded-2xl border border-[#e4a9ff]/55 bg-[#531878]/65 px-3 py-3 text-white shadow-[0_12px_45px_rgba(23,5,42,.38)] backdrop-blur-md sm:min-w-[168px] sm:px-4">
      <span className="grid size-9 place-items-center rounded-xl bg-[#bd5df5]/30"><Users size={18} /></span><span><strong className="block text-xs">Team</strong><span className="mt-1 block h-1 w-16 rounded-full bg-white/35" /><span className="mt-1 block h-1 w-10 rounded-full bg-white/20" /></span>
    </div>
    <div data-float className="portal-fragment absolute right-[-1%] top-[51%] flex min-w-[158px] items-center gap-3 rounded-2xl border border-[#e4a9ff]/55 bg-[#531878]/65 px-3 py-3 text-white shadow-[0_12px_45px_rgba(23,5,42,.38)] backdrop-blur-md sm:min-w-[174px] sm:px-4">
      <span className="grid size-9 place-items-center rounded-xl bg-[#bd5df5]/30"><span className="text-lg leading-none">▱</span></span><span><strong className="block text-xs">Payments</strong><span className="mt-1 block h-1 w-16 rounded-full bg-white/35" /><span className="mt-1 block h-1 w-10 rounded-full bg-white/20" /></span>
    </div>
    <div data-float className="portal-fragment absolute left-[-1%] top-[57%] w-[218px] rounded-2xl border border-[#e4a9ff]/55 bg-[#42145e]/75 p-3 text-white shadow-[0_12px_45px_rgba(23,5,42,.42)] backdrop-blur-md sm:w-[242px] sm:p-4">
      <p className="text-[11px] font-semibold">Today&apos;s Appointments</p>
      <div className="mt-2.5 space-y-1 text-[10px]">
        <div className="grid grid-cols-[38px_1fr_8px] items-center gap-2 rounded-lg bg-[#a93cda]/65 px-2 py-2"><span>09:30</span><span>Amara K.</span><span className="size-1.5 rounded-full bg-[#83dfb2]" /></div>
        <div className="grid grid-cols-[38px_1fr_8px] items-center gap-2 px-2 py-1.5"><span>11:00</span><span>Nia M.</span><span className="size-1.5 rounded-full bg-[#83dfb2]/70" /></div>
        <div className="grid grid-cols-[38px_1fr_8px] items-center gap-2 px-2 py-1.5"><span>13:15</span><span>Milo R.</span><span className="size-1.5 rounded-full bg-[#83dfb2]/70" /></div>
      </div>
    </div>
  </div>;
}

export default function WelcomePage() {
  const [selectedWorld, setSelectedWorld] = useState<World>('businesses');
  const [mobileOpen, setMobileOpen] = useState(false);
  const pageRef = useRef<HTMLElement>(null);
  const selected = worlds.find(world => world.id === selectedWorld) ?? worlds[0];
  const navLinks = [{ href: '#constellation', label: 'Discover' }, { href: '#business', label: 'For businesses' }, { href: '/pricing', label: 'Pricing' }];

  useEffect(() => {
    const page = pageRef.current;
    const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    if (!page || !('IntersectionObserver' in window)) return;

    const hero = page.querySelector<HTMLElement>('[data-portal-hero]');
    const nav = page.querySelector<HTMLElement>('[data-landing-nav]');
    const navObserver = hero && nav ? new IntersectionObserver(([entry]) => {
      nav.dataset.overHero = String(entry.isIntersecting);
    }, { threshold: 0, rootMargin: '-76px 0px 0px 0px' }) : null;
    if (hero) navObserver?.observe(hero);

    if (reducedMotion) return () => navObserver?.disconnect();

    page.dataset.motionReady = 'true';
    const targets = page.querySelectorAll<HTMLElement>('[data-reveal], [data-float]');
    const observer = new IntersectionObserver(entries => {
      for (const entry of entries) {
        const target = entry.target as HTMLElement;
        target.dataset.visible = entry.isIntersecting ? 'true' : 'false';
      }
    }, { threshold: 0.14, rootMargin: '0px 0px -7% 0px' });

    targets.forEach(target => observer.observe(target));
    return () => {
      observer.disconnect();
      navObserver?.disconnect();
    };
  }, []);

  return <main ref={pageRef} className="min-h-screen overflow-clip bg-canvas font-sans text-ink selection:bg-brand/25 selection:text-ink">
    <header className="fixed inset-x-0 top-0 z-50 px-3 pt-3 sm:px-6 sm:pt-4">
      <nav data-landing-nav data-over-hero="true" aria-label="Main navigation" className="landing-nav mx-auto flex h-[62px] max-w-7xl items-center justify-between rounded-full border px-3 shadow-[0_12px_42px_rgba(9,3,18,.18)] backdrop-blur-xl sm:px-5">
        <Link href="/" aria-label="TYBUEL home" className="landing-nav-brand rounded-full focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-brand"><TybuelLogo size="sm" /></Link>
        <div className="hidden items-center gap-7 md:flex">{navLinks.map(item => <Link key={item.href} href={item.href} className="landing-nav-link text-sm transition-colors focus-visible:outline focus-visible:outline-2 focus-visible:outline-brand">{item.label}</Link>)}</div>
        <div className="hidden items-center gap-2 sm:flex"><ThemeToggleButton size="sm" /><Link href="/login" className="landing-nav-link rounded-full px-3 py-2 text-sm">Sign in</Link><Link href="/register" className="landing-nav-cta rounded-full px-5 py-2.5 text-sm font-semibold shadow-[0_8px_28px_rgba(161,35,237,.22)] transition">Get started</Link></div>
        <div className="flex items-center gap-2 sm:hidden"><ThemeToggleButton size="sm" /><button type="button" aria-label={mobileOpen ? 'Close navigation' : 'Open navigation'} aria-expanded={mobileOpen} aria-controls="mobile-navigation" onClick={() => setMobileOpen(value => !value)} className="landing-nav-menu grid size-9 place-items-center rounded-full border focus-visible:outline focus-visible:outline-2 focus-visible:outline-brand">{mobileOpen ? <X size={18} /> : <Menu size={18} />}</button></div>
      </nav>
      {mobileOpen && <div id="mobile-navigation" className="landing-mobile-nav mx-auto mt-2 max-w-7xl rounded-2xl border p-3 shadow-2xl backdrop-blur-xl md:hidden">{navLinks.map(item => <Link key={item.href} href={item.href} onClick={() => setMobileOpen(false)} className="landing-mobile-link block rounded-xl px-3 py-3 text-sm">{item.label}</Link>)}<Link href="/login" onClick={() => setMobileOpen(false)} className="landing-mobile-link block rounded-xl px-3 py-3 text-sm">Sign in</Link><Link href="/register" onClick={() => setMobileOpen(false)} className="landing-nav-cta mt-1 block rounded-xl px-3 py-3 text-center text-sm font-semibold">Get started</Link></div>}
    </header>

    {/* 01 — The Portal */}
    <section data-portal-hero className="relative isolate flex min-h-[760px] items-center overflow-hidden bg-[#10051a] text-white sm:min-h-[820px] lg:min-h-[min(940px,100svh)]">
      <Image src="/images/tybuel-portal-hero.png" alt="A luminous violet portal framing the TYBUEL infinity emblem" fill priority sizes="100vw" className="landing-portal-art -z-20 object-cover object-[55%_center]" />
      <div className="absolute inset-0 -z-10 bg-[linear-gradient(90deg,rgba(13,4,22,.96)_0%,rgba(17,5,28,.8)_30%,rgba(17,5,28,.2)_61%,rgba(17,5,28,.08)_100%)]" aria-hidden />
      <div className="absolute inset-x-0 bottom-0 -z-10 h-32 bg-gradient-to-t from-[#10051a]/75 to-transparent" aria-hidden />
      <div className="mx-auto grid w-full max-w-7xl gap-8 px-5 pb-14 pt-32 sm:px-8 sm:pb-20 sm:pt-40 lg:grid-cols-[.9fr_1.1fr] lg:items-center">
        <div className="relative z-10 max-w-[660px] lg:col-span-1">
          <div data-hero-enter style={{ animationDelay: '100ms' }}><Eyebrow number="01" light><span className="tracking-[.3em]">TYBUEL</span></Eyebrow></div>
          <h1 data-hero-enter style={{ animationDelay: '220ms' }} className="landing-portal-heading mt-6 font-display text-[clamp(3.2rem,6.4vw,6rem)] font-semibold leading-[.98] tracking-[-.055em]">Beauty &amp;<br />Wellness,<br /><span className="bg-gradient-to-r from-[#d446ff] via-[#bf2cf7] to-[#ad25ec] bg-clip-text text-transparent">Connected.</span></h1>
          <p data-hero-enter style={{ animationDelay: '360ms' }} className="mt-6 max-w-[440px] text-lg leading-8 text-white/85 sm:text-xl">For the people who care, create<br className="hidden sm:block" /> and connect.</p>
          <Link data-hero-enter style={{ animationDelay: '480ms' }} href="#constellation" className="mt-9 inline-flex min-h-14 items-center gap-3 rounded-2xl bg-[#f8edff] px-7 text-base font-semibold text-[#241033] shadow-[0_12px_48px_rgba(193,78,255,.24)] transition-transform hover:-translate-y-0.5 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-white motion-reduce:transform-none">Explore TYBUEL <ArrowRight size={19} /></Link>
        </div>
        <div className="relative hidden min-h-[500px] lg:col-span-1 lg:block"><PortalFragments /></div>
      </div>
      <a href="#constellation" aria-label="Scroll to the living constellation" className="absolute bottom-7 left-1/2 grid size-10 -translate-x-1/2 place-items-center rounded-full border border-white/20 bg-black/15 text-white/80 backdrop-blur transition hover:bg-white/10"><ArrowDownRight size={17} /></a>
    </section>

    {/* 02 — The Living Constellation */}
    <section id="constellation" className="scroll-mt-20 relative overflow-hidden px-5 py-24 sm:px-8 sm:py-32">
      <div className="pointer-events-none absolute inset-0 bg-[radial-gradient(ellipse_at_50%_42%,rgba(154,91,212,.13),transparent_42%)]" aria-hidden />
      <div className="relative mx-auto max-w-6xl">
        <div data-reveal className="text-center"><Eyebrow number="02">One ecosystem · Three worlds</Eyebrow><h2 className="mx-auto mt-5 max-w-3xl font-display text-4xl font-semibold leading-tight tracking-[-.045em] sm:text-6xl">Every connection<br className="sm:hidden" /> creates <span className="text-brand-ink">possibility.</span></h2><p className="mt-4 text-sm text-ink-soft">Find your place in the world of TYBUEL.</p></div>
        <div data-reveal data-reveal-delay="1"><Constellation selected={selectedWorld} onSelect={setSelectedWorld} /></div>
        <div data-reveal data-reveal-delay="2" aria-live="polite" className="mx-auto -mt-1 max-w-xl text-center"><p className="text-[10px] uppercase tracking-[.2em] text-ink-mute">{selected.name} · {selected.title}</p><h3 className="mt-2 font-display text-3xl font-semibold tracking-tight text-brand-ink sm:text-4xl">{selected.message}</h3><p className="mx-auto mt-3 max-w-lg text-sm leading-6 text-ink-soft">Every appointment. Every customer. Every member of your team. Bring the pieces of your business together.</p><Link href={selectedWorld === 'customers' ? '/book' : '/register'} className="mt-5 inline-flex items-center gap-2 text-sm font-semibold text-brand-ink hover:underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-brand">{selectedWorld === 'customers' ? 'Discover experiences' : selectedWorld === 'professionals' ? 'Explore professional registration' : 'Explore business'} <ArrowUpRight size={15} /></Link></div>
      </div>
    </section>

    {/* 03 — The Business Experience */}
    <section id="business" className="scroll-mt-20 relative overflow-hidden bg-panel/50 px-5 py-24 sm:px-8 sm:py-32">
      <div className="absolute -right-36 top-8 size-[480px] rounded-full bg-brand-vivid/5 blur-3xl" aria-hidden />
      <div className="relative mx-auto grid max-w-7xl gap-12 lg:grid-cols-[.82fr_1.18fr] lg:items-center lg:gap-16">
        <div data-reveal><Eyebrow number="03">The Beauty &amp; Wellness Business Experience</Eyebrow><h2 className="mt-5 font-display text-4xl font-semibold leading-[1.08] tracking-[-.045em] sm:text-6xl">Your business.<br /><span className="text-brand-ink">In harmony.</span></h2><p className="mt-6 max-w-lg text-base leading-7 text-ink-soft">Bring the pieces of your business together. Make more room for what matters.</p><Link href="/register" className="mt-8 inline-flex items-center gap-2 text-sm font-semibold text-brand-ink hover:underline">Explore business <ArrowUpRight size={16} /></Link></div>
        <BusinessComposition />
      </div>
    </section>

    {/* 04 — The Professional Experience */}
    <section className="relative overflow-hidden px-5 py-24 sm:px-8 sm:py-32">
      <div className="pointer-events-none absolute -left-20 top-1/4 size-[420px] rounded-full bg-[#cf8ac2]/10 blur-[100px]" aria-hidden />
      <div className="relative mx-auto grid max-w-7xl gap-12 lg:grid-cols-2 lg:items-center lg:gap-20">
        <div data-reveal className="relative mx-auto aspect-square w-full max-w-[480px]" aria-hidden="true"><div className="absolute inset-[8%] rotate-[-18deg] rounded-[46%_54%_42%_58%/53%_38%_62%_47%] border border-[#c18bd0]/40" /><div className="absolute inset-[17%] rotate-[22deg] rounded-[54%_46%_58%_42%/40%_57%_43%_60%] border border-[#d39ac9]/30" /><div className="absolute left-[22%] top-[21%] size-[56%] rounded-[49%_51%_46%_54%/53%_42%_58%_47%] bg-[radial-gradient(circle_at_28%_22%,#efc5e6,#aa70ae_55%,#513858)] shadow-[inset_-22px_-28px_42px_rgba(28,12,37,.3),0_28px_80px_rgba(83,44,104,.2)]" /><span className="absolute left-[34%] top-[39%] h-[22%] w-[34%] rounded-[50%] border-[12px] border-[#f6d8ee] border-b-transparent border-l-transparent rotate-[-42deg] sm:border-[16px]" /><span className="absolute right-[20%] top-[17%] size-4 rounded-full bg-[#e7a7d9] shadow-[0_0_24px_#e7a7d9]" /></div>
        <div data-reveal data-reveal-delay="1"><Eyebrow number="04">The Professional Experience</Eyebrow><h2 className="mt-5 font-display text-4xl font-semibold leading-tight tracking-[-.045em] sm:text-6xl">Your craft.<br /><span className="text-[#cc8dc7]">Your own world.</span></h2><p className="mt-6 max-w-lg text-base leading-7 text-ink-soft">Give your talent the space it deserves.</p><p className="mt-3 max-w-lg text-sm leading-6 text-ink-mute">Build your professional presence, shape your availability and make room to grow with your clients.</p><Link href="/register" className="mt-8 inline-flex items-center gap-2 text-sm font-semibold text-brand-ink hover:underline">Explore professional registration <ArrowUpRight size={16} /></Link></div>
      </div>
    </section>

    {/* 05 — The Customer Experience */}
    <section className="landing-ocean relative overflow-hidden px-5 py-24 sm:px-8 sm:py-32">
      <div className="absolute inset-0 bg-[radial-gradient(ellipse_at_75%_45%,rgba(130,208,194,.42),transparent_38%)]" aria-hidden />
      <div className="relative mx-auto grid max-w-7xl gap-10 lg:grid-cols-2 lg:items-center lg:gap-20">
        <div data-reveal data-reveal-delay="1" className="order-2 lg:order-1"><Eyebrow number="05">The Customer Experience</Eyebrow><h2 className="mt-5 font-display text-4xl font-semibold leading-tight tracking-[-.045em] sm:text-6xl">A little <span className="landing-ocean-accent">more you.</span></h2><p className="mt-6 max-w-lg text-base leading-7 opacity-80">Discover the people and experiences that make you feel your best.</p><Link href="/book" className="mt-8 inline-flex items-center gap-2 text-sm font-semibold underline decoration-current/40 underline-offset-4 hover:decoration-current">Discover experiences <ArrowUpRight size={16} /></Link></div>
        <div data-reveal className="relative order-1 mx-auto aspect-square w-full max-w-[480px] lg:order-2" aria-hidden="true"><div className="absolute inset-[8%] rounded-full border border-current/20" /><div className="absolute inset-[17%] rounded-full border border-current/15" /><div className="absolute inset-[25%] rounded-[48%_52%_50%_50%/42%_42%_58%_58%] bg-[linear-gradient(140deg,#a9e5d6_0%,#75c5b7_48%,#36847f_100%)] shadow-[inset_-26px_-24px_50px_rgba(10,61,62,.3),0_28px_70px_rgba(30,100,94,.2)]" /><svg className="absolute inset-[25%] size-1/2" viewBox="0 0 200 240" fill="none"><path d="M100 7C44 42 43 67 100 120c57 52 56 78 0 113-56-35-57-61 0-113 57-53 56-78 0-113Z" stroke="rgba(235,255,249,.68)" strokeWidth="3" /></svg></div>
      </div>
    </section>

    {/* 06 — Who We Serve */}
    <section id="audiences" className="scroll-mt-20 px-5 py-24 sm:px-8 sm:py-32"><div className="mx-auto max-w-6xl"><div data-reveal className="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between"><div><Eyebrow number="06">Who we serve</Eyebrow><h2 className="mt-5 font-display text-4xl font-semibold tracking-[-.045em] sm:text-6xl">Different crafts.<br className="sm:hidden" /> <span className="text-brand-ink">Shared possibilities.</span></h2></div><p className="max-w-sm text-sm leading-6 text-ink-soft">Different ways of caring, creating and connecting.</p></div>
      <div data-reveal data-reveal-delay="1" className="mt-12 border-y border-edge-strong">{audiences.map((audience, index) => { const Icon = audience.icon; return <div key={audience.name} className="group grid grid-cols-[2.5rem_2rem_1fr_auto] items-center gap-3 border-b border-edge-soft py-5 transition-colors hover:bg-panel/55 sm:grid-cols-[3rem_2.5rem_1fr_auto] sm:gap-4 sm:py-7"><span className="font-mono text-xs text-ink-mute">0{index + 1}</span><Icon size={19} strokeWidth={1.6} className={`${audience.hue} transition-transform group-hover:scale-110 motion-reduce:transition-none`} /><span className="font-display text-base font-semibold sm:text-xl">{audience.name}<span className="mt-1 block font-sans text-[10px] font-normal text-ink-mute sm:text-xs">{audience.note}</span></span><ArrowUpRight size={16} className="text-brand-ink opacity-70 transition-transform group-hover:-translate-y-0.5 group-hover:translate-x-0.5" /></div>; })}</div></div></section>

    {/* 07 — Getting Started */}
    <section className="overflow-hidden bg-panel/55 px-5 py-24 sm:px-8 sm:py-32"><div className="mx-auto max-w-6xl"><div data-reveal className="text-center"><Eyebrow number="07">Getting started</Eyebrow><h2 className="mt-5 font-display text-4xl font-semibold tracking-[-.045em] sm:text-6xl">From possibility<br className="sm:hidden" /> <span className="text-brand-ink">to reality.</span></h2></div>
      <div data-reveal data-reveal-delay="1" className="relative mt-14 grid gap-9 sm:grid-cols-3 sm:gap-5"><svg className="absolute left-[16%] right-[16%] top-9 hidden h-16 w-[68%] overflow-visible sm:block" viewBox="0 0 800 80" preserveAspectRatio="none" aria-hidden="true"><path d="M0 34C135-18 205 95 400 45S665-5 800 34" fill="none" stroke="url(#journey-line)" strokeWidth="2" /><defs><linearGradient id="journey-line"><stop stopColor="#a765ef"/><stop offset=".5" stopColor="#d89ac9"/><stop offset="1" stopColor="#72c5b8"/></linearGradient></defs></svg>
        {[
          ['01', 'Create your workspace.', 'Choose the appropriate registration journey and workspace type.'],
          ['02', 'Make it yours.', 'Configure services, working hours and your team where applicable.'],
          ['03', 'Welcome your customers.', 'Begin accepting bookings and managing your business at your own pace.'],
        ].map(([num, title, copy], index) => <article key={num} className={`relative z-10 text-center ${index === 1 ? 'sm:mt-9' : ''}`}><span className={`mx-auto grid size-[72px] place-items-center rounded-full border border-brand-ink/35 font-display text-xl ${index === 2 ? 'bg-[#74b9aa]/20' : 'bg-brand/15'} shadow-[0_0_0_10px_rgba(153,91,220,.07)]`}>{num}</span><h3 className="mx-auto mt-6 max-w-[230px] font-display text-xl font-medium leading-snug">{title}</h3><p className="mx-auto mt-3 max-w-[270px] text-sm leading-6 text-ink-soft">{copy}</p></article>)}
      </div>
      <div data-reveal data-reveal-delay="2" className="mt-12 text-center"><Link href="/register" className="inline-flex min-h-12 items-center gap-2 rounded-full bg-brand px-6 text-sm font-semibold text-on-brand shadow-lg transition hover:-translate-y-0.5 motion-reduce:transform-none">Start your 30-day trial <ArrowRight size={16} /></Link><p className="mt-3 text-xs text-ink-mute">For eligible new workspaces · No card required</p></div>
    </div></section>

    {/* 08 — Frequently Asked Questions */}
    <section id="faq" className="scroll-mt-20 px-5 py-24 sm:px-8 sm:py-32"><div className="mx-auto grid max-w-6xl gap-10 lg:grid-cols-[.7fr_1.3fr] lg:gap-20"><div data-reveal><Eyebrow number="08">Frequently asked questions</Eyebrow><h2 className="mt-5 font-display text-4xl font-semibold tracking-[-.045em] sm:text-5xl">Good questions.<br /><span className="text-brand-ink">Clear answers.</span></h2><p className="mt-5 max-w-sm text-sm leading-6 text-ink-soft">A little clarity about joining and using TYBUEL.</p></div><div data-reveal data-reveal-delay="1" className="divide-y divide-edge-soft border-y border-edge-soft">{faqItems.map(item => <details key={item.q} className="group py-1"><summary className="flex min-h-[62px] cursor-pointer list-none items-center justify-between gap-5 font-display text-sm font-semibold focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand sm:min-h-[68px] sm:text-base"><span>{item.q}</span><ChevronDown size={17} className="shrink-0 text-brand-ink transition-transform group-open:rotate-180 motion-reduce:transition-none" /></summary><p className="max-w-2xl pb-5 pr-8 text-sm leading-6 text-ink-soft">{item.a}</p></details>)}</div></div></section>

    {/* 09 — The Final Invitation */}
    <section className="landing-invitation relative isolate overflow-hidden px-5 py-24 sm:px-8 sm:py-36">
      <Image src="/images/tybuel-ribbon-waves.png" alt="Luminous violet ribbons converge across a dark reflective horizon" fill sizes="100vw" className="landing-invitation-art -z-20 object-cover object-center" />
      <div className="landing-invitation-atmosphere absolute inset-0 -z-10" aria-hidden />
      <div data-reveal className="relative mx-auto flex max-w-5xl flex-col items-center text-center"><div className="relative grid size-28 place-items-center sm:size-36"><div className="landing-invitation-orbit absolute inset-[-18px] rotate-[-17deg] rounded-[50%] border" /><div className="landing-invitation-orbit-soft absolute inset-[-34px] rotate-[12deg] rounded-[50%] border" /><TybuelMark size={70} className="drop-shadow-[0_0_35px_rgba(200,131,255,.3)] sm:!size-[88px]" /></div><Eyebrow number="09" themeAware>The final invitation</Eyebrow><h2 className="mt-5 max-w-3xl font-display text-4xl font-semibold tracking-[-.045em] sm:text-6xl">Your next chapter <span className="landing-invitation-accent">starts here.</span></h2><p className="landing-invitation-copy mt-4 text-base">Find your place in the world of TYBUEL.</p><div className="mt-8 flex flex-col items-center gap-4 sm:flex-row"><Link href="/register" className="landing-final-primary inline-flex min-h-12 items-center gap-2 rounded-full px-6 font-semibold transition focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-brand">Get started <ArrowUpRight size={16} /></Link><Link href="/pricing" className="landing-final-secondary inline-flex min-h-12 items-center rounded-full px-6 text-sm font-medium underline decoration-current/30 underline-offset-4">Explore pricing</Link></div></div>
    </section>

    <footer className="border-t border-edge-soft bg-panel/65 px-5 py-12 sm:px-8 sm:py-14"><div className="mx-auto grid max-w-7xl gap-9 sm:grid-cols-2 lg:grid-cols-[1.4fr_repeat(3,1fr)]"><div><TybuelLogo size="md" showTagline /><p className="mt-4 max-w-sm text-sm leading-6 text-ink-soft">Beauty &amp; Wellness, Connected.</p></div><div><h2 className="font-display text-xs font-semibold uppercase tracking-[.16em]">Explore</h2><div className="mt-4 flex flex-col gap-3 text-sm text-ink-soft"><Link href="/book" className="hover:text-brand-ink">Discover &amp; book</Link><a href="#audiences" className="hover:text-brand-ink">Who we serve</a><a href="#faq" className="hover:text-brand-ink">FAQs</a></div></div><div><h2 className="font-display text-xs font-semibold uppercase tracking-[.16em]">Business</h2><div className="mt-4 flex flex-col gap-3 text-sm text-ink-soft"><Link href="/register" className="hover:text-brand-ink">Get started</Link><Link href="/pricing" className="hover:text-brand-ink">Pricing</Link><a href="#business" className="hover:text-brand-ink">Business experience</a></div></div><div><h2 className="font-display text-xs font-semibold uppercase tracking-[.16em]">Resources &amp; company</h2><div className="mt-4 flex flex-col gap-3 text-sm text-ink-soft"><Link href="/login" className="hover:text-brand-ink">Sign in</Link><Link href="/register" className="hover:text-brand-ink">Professional registration</Link></div></div></div><div className="mx-auto mt-10 flex max-w-7xl flex-col gap-2 border-t border-edge-soft pt-5 text-xs text-ink-mute sm:flex-row sm:items-center sm:justify-between"><span>© {new Date().getFullYear()} TYBUEL</span><span>TYBUEL — The Beauty &amp; Wellness Ecosystem.</span></div></footer>
  </main>;
}
