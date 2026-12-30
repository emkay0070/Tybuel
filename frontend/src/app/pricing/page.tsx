'use client';

import { useState } from 'react';
import Link from 'next/link';
import { useQuery } from '@tanstack/react-query';
import { AlertCircle, ArrowRight, Check, LoaderCircle, MapPin, Menu, Users } from 'lucide-react';
import { apiClient } from '@/lib/api-client';
import { formatCurrency } from '@/lib/currency';
import { ThemeToggleButton } from '@/components/ui/ThemeToggleButton';
import TybuelLogo from '@/components/ui/TybuelLogo';

type PriceAudience = 'business' | 'specialist';
type BillingPeriod = 'monthly' | 'yearly';
interface PublicPlan {
  id: string;
  name: string;
  slug?: string;
  monthly_price?: number | string | null;
  yearly_price?: number | string | null;
  currency?: string | null;
  features?: string[] | null;
  staff_limit?: number | null;
  branches_limit?: number | null;
  support_level?: string | null;
}

const SUPPORT_LABELS: Record<string, string> = {
  email: 'Email support', priority: 'Priority support', community: 'Community support', dedicated: 'Dedicated support',
};

function amount(value: PublicPlan['monthly_price']): number | null {
  if (value === null || value === undefined || value === '') return null;
  const parsed = typeof value === 'number' ? value : Number(value);
  return Number.isFinite(parsed) ? parsed : null;
}

function capacity(value: number | null | undefined, singular: string, plural: string): string {
  if (value === -1) return `Unlimited ${plural}`;
  if (value === null || value === undefined) return `${singular === 'staff member' ? 'Staff' : 'Locations'} not listed`;
  return value === 1 ? `1 ${singular}` : `${value} ${plural}`;
}

export default function PricingPage() {
  const [audience, setAudience] = useState<PriceAudience>('business');
  const [billing, setBilling] = useState<BillingPeriod>('monthly');
  const providerType = audience === 'business' ? 'salon' : 'specialist';
  const { data, isLoading, isError, refetch } = useQuery({
    queryKey: ['public-plans', providerType],
    queryFn: () => apiClient.getPublicPlans(providerType),
    staleTime: 5 * 60 * 1000,
  });
  const plans: PublicPlan[] = Array.isArray(data?.plans) ? data.plans : [];
  const yearlyAvailable = plans.some(plan => (amount(plan.yearly_price) ?? 0) > 0);
  const featureRows = Array.from(new Set(plans.flatMap(plan => Array.isArray(plan.features) ? plan.features : [])));

  return (
    <main className="min-h-screen overflow-hidden bg-canvas text-ink selection:bg-brand/25 selection:text-ink">
      <header className="fixed inset-x-0 top-0 z-50 px-3 pt-3 sm:px-6 sm:pt-4"><nav aria-label="Main navigation" className="mx-auto flex h-[62px] max-w-7xl items-center justify-between rounded-2xl border border-edge-soft bg-panel/85 px-3 shadow-[0_12px_36px_rgba(30,24,52,.09)] backdrop-blur-xl sm:px-5"><Link href="/" aria-label="TYBUEL home" className="rounded-xl focus-visible:outline focus-visible:outline-2 focus-visible:outline-brand"><TybuelLogo size="sm" /></Link><div className="hidden items-center gap-7 text-sm md:flex"><Link href="/" className="text-ink-soft hover:text-brand-ink">Discover</Link><Link href="/#business" className="text-ink-soft hover:text-brand-ink">For businesses</Link><span aria-current="page" className="font-medium text-brand-ink">Pricing</span></div><div className="flex items-center gap-2"><ThemeToggleButton size="sm" /><Link href="/login" className="hidden rounded-xl px-3 py-2 text-sm font-medium text-ink-soft hover:text-ink sm:inline-flex">Sign in</Link><Link href="/register" className="rounded-xl bg-brand px-3.5 py-2.5 text-xs font-semibold text-on-brand sm:px-4 sm:text-sm">Get started</Link><details className="group relative md:hidden"><summary aria-label="Open navigation menu" className="grid size-9 cursor-pointer list-none place-items-center rounded-xl border border-edge-soft text-ink marker:content-none"><Menu size={17} /></summary><div className="absolute right-0 top-11 w-52 rounded-2xl border border-edge-soft bg-panel p-2 shadow-xl"><Link href="/" className="block rounded-xl px-3 py-2.5 text-sm text-ink-soft hover:bg-panel-2">Discover</Link><Link href="/#business" className="block rounded-xl px-3 py-2.5 text-sm text-ink-soft hover:bg-panel-2">For businesses</Link><Link href="/pricing" aria-current="page" className="block rounded-xl px-3 py-2.5 text-sm font-medium text-brand-ink hover:bg-panel-2">Pricing</Link><Link href="/login" className="block rounded-xl px-3 py-2.5 text-sm text-ink-soft hover:bg-panel-2">Sign in</Link></div></details></div></nav></header>

      <section className="relative mx-auto max-w-7xl px-5 pb-10 pt-32 text-center sm:px-8 sm:pt-40"><div className="absolute left-1/2 top-8 -z-0 size-72 -translate-x-1/2 rounded-full bg-brand-vivid/10 blur-3xl sm:size-[26rem]" aria-hidden /><div className="relative"><p className="text-xs font-semibold uppercase tracking-[.2em] text-brand-ink">Packages &amp; pricing</p><h1 className="mx-auto mt-4 max-w-4xl font-display text-4xl font-semibold tracking-[-.04em] sm:text-6xl">Room for your business to grow.</h1><p className="mx-auto mt-5 max-w-2xl text-sm leading-6 text-ink-soft sm:text-base">Choose a package that fits your business today, with flexibility for tomorrow.</p><p className="mt-4 text-xs text-ink-mute">Eligible new workspaces can start with a 30-day free trial, with no payment card required.</p></div></section>

      <section className="mx-auto max-w-7xl px-5 pb-16 sm:px-8" aria-label="Package catalogue"><div className="flex flex-col items-center justify-between gap-5 border-y border-edge-soft py-5 md:flex-row"><div role="group" aria-label="Pricing category" className="flex w-full max-w-lg rounded-2xl bg-panel p-1 md:w-auto"><button type="button" aria-pressed={audience === 'business'} onClick={() => { setAudience('business'); setBilling('monthly'); }} className={`min-h-11 flex-1 rounded-xl px-4 text-sm font-medium transition-colors motion-reduce:transition-none md:flex-none ${audience === 'business' ? 'bg-brand text-on-brand shadow-sm' : 'text-ink-soft hover:text-ink'}`}>Business</button><button type="button" aria-pressed={audience === 'specialist'} onClick={() => { setAudience('specialist'); setBilling('monthly'); }} className={`min-h-11 flex-1 rounded-xl px-4 text-sm font-medium transition-colors motion-reduce:transition-none md:flex-none ${audience === 'specialist' ? 'bg-brand text-on-brand shadow-sm' : 'text-ink-soft hover:text-ink'}`}>Independent specialist</button></div><div className="flex w-full items-center justify-center gap-1 rounded-full bg-panel p-1 md:w-auto" role="group" aria-label="Billing period"><button type="button" aria-pressed={billing === 'monthly'} onClick={() => setBilling('monthly')} className={`min-h-9 rounded-full px-4 text-xs font-semibold ${billing === 'monthly' ? 'bg-panel-2 text-ink shadow-sm' : 'text-ink-soft'}`}>Monthly</button><button type="button" aria-pressed={billing === 'yearly'} disabled={!yearlyAvailable} onClick={() => setBilling('yearly')} className={`min-h-9 rounded-full px-4 text-xs font-semibold disabled:cursor-not-allowed disabled:opacity-40 ${billing === 'yearly' ? 'bg-panel-2 text-ink shadow-sm' : 'text-ink-soft'}`}>Annual</button></div></div>

        {isLoading ? <div role="status" className="flex min-h-64 flex-col items-center justify-center gap-3 text-ink-soft"><LoaderCircle size={24} className="animate-spin text-brand-ink motion-reduce:animate-none" /><p className="text-sm">Loading the {audience === 'business' ? 'business' : 'specialist'} catalogue…</p></div> : isError ? <div role="alert" className="mx-auto my-10 max-w-xl rounded-3xl bg-panel p-8 text-center"><AlertCircle size={25} className="mx-auto text-warn" /><h2 className="mt-3 font-display text-xl font-semibold">Packages are temporarily unavailable</h2><p className="mt-2 text-sm text-ink-soft">We could not load current package details. Please try again shortly.</p><button type="button" onClick={() => void refetch()} className="mt-5 rounded-xl border border-edge px-4 py-2.5 text-sm font-semibold hover:bg-panel-2">Try again</button></div> : plans.length === 0 ? <div className="my-10 rounded-3xl bg-panel p-8 text-center"><p className="text-sm text-ink-soft">No packages are currently offered for this category.</p></div> : <>
          <div className={`mt-8 grid gap-4 ${plans.length === 1 ? 'mx-auto max-w-lg' : plans.length === 2 ? 'mx-auto max-w-4xl md:grid-cols-2' : 'md:grid-cols-2 xl:grid-cols-4'}`}>
            {plans.map((plan, index) => {
              const monthly = amount(plan.monthly_price);
              const annual = amount(plan.yearly_price);
              const displayed = billing === 'yearly' ? annual : monthly;
              const features = Array.isArray(plan.features) ? plan.features : [];
              const support = plan.support_level ? SUPPORT_LABELS[plan.support_level] : null;
              const supportInFeatures = support && features.some(feature => feature.toLowerCase().trim() === support.toLowerCase());
              return <article key={plan.id} className={`relative flex min-h-[25rem] flex-col overflow-hidden rounded-[1.65rem] bg-panel p-5 sm:p-6 ${index === 0 ? 'ring-1 ring-brand/25' : ''}`}><div className="absolute -right-12 -top-16 size-40 rounded-full bg-brand/10 blur-3xl" aria-hidden /><div className="relative"><h2 className="font-display text-xl font-semibold">{plan.name}</h2><p className="mt-1 min-h-10 text-sm leading-5 text-ink-soft">{audience === 'business' ? 'Tools and space for the day-to-day of a beauty and wellness business.' : 'A focused package for managing an independent specialist practice.'}</p><div className="mt-4 flex min-h-[3.25rem] items-baseline gap-2"><span className="font-display text-3xl font-semibold tracking-tight">{displayed === null ? 'Price unavailable' : displayed === 0 ? 'Free' : formatCurrency(displayed, plan.currency || 'UGX')}</span>{displayed !== null && displayed > 0 && <span className="shrink-0 whitespace-nowrap text-xs text-ink-mute">/ {billing === 'yearly' ? 'year' : 'month'}</span>}</div>{billing === 'yearly' && annual === null && <p className="mt-1 text-xs text-ink-mute">Annual billing is not listed for this package.</p>}
                <div className="mt-4 flex flex-wrap gap-2 text-[11px] text-ink-soft"><span className="inline-flex items-center gap-1.5 rounded-full bg-panel-2 px-2.5 py-1.5"><Users size={13} className="text-brand-ink" />{capacity(plan.staff_limit, 'staff member', 'staff members')}</span><span className="inline-flex items-center gap-1.5 rounded-full bg-panel-2 px-2.5 py-1.5"><MapPin size={13} className="text-brand-ink" />{capacity(plan.branches_limit, 'location', 'locations')}</span></div></div>
                <ul className="mt-5 flex-1 space-y-2.5 text-sm text-ink-soft">{features.map(feature => <li key={feature} className="flex items-start gap-2"><Check size={15} className="mt-0.5 shrink-0 text-ok" /><span>{feature}</span></li>)}</ul>
                {support && !supportInFeatures && <p className="mt-4 text-xs text-ink-mute">{support}</p>}
                <Link href="/register" className="mt-5 inline-flex min-h-11 items-center justify-center gap-2 rounded-xl bg-brand px-4 py-3 text-sm font-semibold text-on-brand transition-transform hover:-translate-y-0.5 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand motion-reduce:transform-none">Get started <ArrowRight size={15} /></Link>
              </article>;
            })}
          </div>

          {featureRows.length > 0 && plans.length > 1 && <section className="mt-14" aria-labelledby="comparison-heading"><div className="mb-4"><p className="text-xs font-semibold uppercase tracking-[.17em] text-brand-ink">At a glance</p><h2 id="comparison-heading" className="mt-2 font-display text-2xl font-semibold">Compare package features</h2></div><div className="overflow-x-auto rounded-2xl bg-panel"><table className="w-full min-w-[42rem] border-collapse text-left text-sm"><thead><tr className="border-b border-edge-soft"><th scope="col" className="px-4 py-4 font-medium text-ink-soft">Included feature</th>{plans.map(plan => <th key={plan.id} scope="col" className="px-4 py-4 font-display font-semibold">{plan.name}</th>)}</tr></thead><tbody>{featureRows.map(feature => <tr key={feature} className="border-b border-edge-soft last:border-0"><th scope="row" className="px-4 py-3 font-normal text-ink-soft">{feature}</th>{plans.map(plan => <td key={plan.id} className="px-4 py-3">{plan.features?.includes(feature) ? <Check size={16} className="text-ok" aria-label="Included" /> : <span className="text-ink-mute" aria-label="Not listed">—</span>}</td>)}</tr>)}</tbody></table></div></section>}
        </>}
        <p className="mx-auto mt-10 max-w-2xl text-center text-xs leading-5 text-ink-mute">Package details, prices, capacities and billing periods come from the live catalogue. Package availability and trial eligibility are confirmed during registration and membership setup.</p>
      </section>

      <footer className="border-t border-edge-soft bg-panel/55 px-5 py-8 sm:px-8"><div className="mx-auto flex max-w-7xl flex-col items-center justify-between gap-4 text-center sm:flex-row sm:text-left"><div><p className="font-display text-sm font-semibold">TYBUEL — Beauty &amp; Wellness, Connected.</p></div><div className="flex gap-5 text-xs text-ink-soft"><Link href="/" className="hover:text-brand-ink">Discover</Link><Link href="/book" className="hover:text-brand-ink">Book</Link><Link href="/login" className="hover:text-brand-ink">Sign in</Link><Link href="/register" className="hover:text-brand-ink">Get started</Link></div></div></footer>
    </main>
  );
}
