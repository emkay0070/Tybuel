'use client';

import Link from 'next/link';
import { usePathname } from 'next/navigation';
import { ArrowLeft, Brain, CalendarDays, ChevronRight, Scissors, Users, UserRound, Wallet, SlidersHorizontal } from 'lucide-react';
import DashboardLayout from '@/components/DashboardLayout';
import { useRole } from '@/contexts/RoleContext';
import { useCategory } from '@/contexts/CategoryContext';
import { providerRoutes } from '@/lib/routes';
import { useBusinessCapabilities } from '@/hooks/useBusinessCapabilities';
import { CapabilityUpgradeNotice, CapabilityRetryNotice } from '@/components/capabilities/CapabilityGate';
import { ResponsiveChoice } from '@/components/ui/WorkspaceSheets';
import Loading from './loading';

export default function AnalyticsLayout({children}: {children: React.ReactNode}) {
  const pathname = usePathname();
  const {providerSlug, activeProvider, locationId, setActiveLocation, adaptiveWorkspace} = useRole();
  const {terminology} = useCategory();
  const analytics = pathname.startsWith('/analytics') ? '/analytics' : providerRoutes(providerSlug).analytics;
  const {hasCapability, isLoading, isError, refetch} = useBusinessCapabilities();
  const reports = [
    {id:'revenue', name:'Financial performance', hint:'Gross and net revenue', icon:Wallet},
    {id:'bookings', name:'Appointments', hint:'Booking activity', icon:CalendarDays},
    {id:'customers', name:terminology.customerPlural, hint:'Visits and retention', icon:Users},
    {id:'services', name:'Services', hint:'Service performance', icon:Scissors},
    {id:'staff', name:terminology.specialistPlural, hint:'Team performance', icon:UserRound},
    ...(hasCapability('INTELLIGENCE_AI') ? [{id:'intelligence', name:'Intelligence Center', hint:'Briefing and signals', icon:Brain}] : []),
  ];
  const current = reports.find(r => pathname.endsWith('/'+r.id));
  const overview = pathname === analytics;
  const locations: {id:string;name:string}[] = activeProvider?.locations ?? [];
  return <DashboardLayout>
    <div className="mx-auto max-w-7xl flex flex-col gap-4 pb-24 text-ink tabular-nums">
      {isLoading ? <Loading/> : isError ? <CapabilityRetryNotice onRetry={()=>refetch()}/> :
        !hasCapability('ANALYTICS_ADVANCED') ? <CapabilityUpgradeNotice capability="ANALYTICS_ADVANCED"/> : <>
        <header className="flex min-h-14 items-center gap-2 rounded-t-3xl bg-brand px-4 pt-2 text-on-brand max-md:-mb-4 md:bg-transparent md:px-0 md:pt-0 md:text-ink">
          {!overview && <Link href={analytics} aria-label="Analytics overview" className="-ml-3 grid size-11 shrink-0 place-items-center"><ArrowLeft size={20}/></Link>}
          <h1 className="flex-1 text-xl text-inherit font-semibold tracking-tight md:text-3xl">{current?.name ?? 'Analytics'}</h1>
          {adaptiveWorkspace.showLocationSwitcher && <div className="flex items-center gap-1 rounded-2xl bg-panel px-1 text-ink">
            <span className="hidden max-w-40 truncate pl-3 text-sm sm:block">{locations.find(l=>l.id===locationId)?.name ?? 'All locations'}</span>
            <ResponsiveChoice title="Location" filterTitle="Activity filters" value={locationId ?? ''}
              options={[{value:'',label:'All locations'},...locations.map(l=>({value:l.id,label:l.name}))]}
              change={id=>setActiveLocation(locations.find(l=>l.id===id) ?? null)}><SlidersHorizontal size={18}/></ResponsiveChoice>
          </div>}
        </header>
        {children}
        {overview && <nav aria-label="Explore reports" className="pt-2">
          <h2 className="mb-4 text-lg font-semibold">Explore reports</h2>
          <div className="grid overflow-hidden rounded-3xl bg-panel md:grid-cols-2 md:gap-3 md:bg-transparent xl:grid-cols-3">
            {reports.map(({id,name,hint,icon:Icon})=><Link key={id} href={analytics+'/'+id}
              className="flex items-center gap-3 bg-panel p-4 transition-colors hover:bg-panel-2 max-md:border-b max-md:border-edge-soft last:border-0 md:rounded-2xl md:p-5">
              <span className="grid size-11 shrink-0 place-items-center rounded-2xl bg-brand/10 text-brand-ink"><Icon size={19}/></span>
              <span className="flex-1 font-semibold">{name}<span className="block text-sm font-normal text-ink-soft">{hint}</span></span>
              <ChevronRight size={17} className="text-brand-ink"/>
            </Link>)}
          </div>
        </nav>}
      </>}
    </div>
  </DashboardLayout>
}
