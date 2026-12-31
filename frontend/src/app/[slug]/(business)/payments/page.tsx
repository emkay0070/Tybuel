'use client';

import { KpiWatermark } from '@/components/ui/KpiWatermark';
import { GlassSwitch } from '@/components/ui/switch';
import { Suspense, useState, useEffect, use } from 'react';
import { DEFAULT_CURRENCY } from '@/lib/currency';
import { useRouter } from 'next/navigation';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { ChevronRight, MoreHorizontal, Plus, ShieldCheck } from 'lucide-react';
import { appearance, type Method } from '@/components/payments/channels';
import { totals, methodKey, money, type Period } from '@/components/payments/records';
import DashboardLayout from '@/components/DashboardLayout';
import AddMethodWizard from '@/components/payments/AddMethodWizard';
import Collections from '@/components/payments/Collections';
import LedgerTable from '@/components/payments/LedgerTable';
import ChannelDrawer from '@/components/payments/ChannelDrawer';
import WalkInSale from '@/components/payments/WalkInSale';
import { apiClient } from '@/lib/api-client';
import { useRole } from '@/contexts/RoleContext';

import { WorkspaceSheet, ResponsiveChoice, RoundedInput } from '@/components/ui/WorkspaceSheets';
import { Button } from '@/components/ui/button';
import { LoadingSkeleton } from '@/components/ui/LoadingSkeleton';
import { RecordExplorer } from '@/components/records/RecordExplorer';
import { RecordDetailDrawer, type DetailKind } from '@/components/records/RecordDetailDrawer';
import type { RecordKind } from '@/components/records/types';

export default function SalonPaymentsPage({ params }: { params: Promise<{ slug: string }> }) {
  const { slug } = use(params);
  const router = useRouter();
  const { providerId, organizationId, locationId, user, activeProvider, providerAccessError, isLoading: isRoleLoading, role } = useRole();
  const queryClient = useQueryClient();

  const isContextReady = !isRoleLoading && !!providerId && !providerAccessError && activeProvider?.slug?.toLowerCase() === slug.toLowerCase();

  // Verify user is authenticated
  useEffect(() => {
    if (!isRoleLoading && !user) {
      router.push(`/login?returnTo=/${slug}/payments`);
      return;
    }
  }, [user, isRoleLoading, router, slug]);

  // State
  const [selection, select] = useState('');
  const [dates, range] = useState<{from:string;to:string}>();
  const [drawerId, setDrawerId] = useState('');
  const [isChannelDrawerOpen, setIsChannelDrawerOpen] = useState(false);
  const [isWalkInSaleOpen, setIsWalkInSaleOpen] = useState(false);

  const [isWizardOpen, setIsWizardOpen] = useState(false);
  // Financial Records view lives inside Payments (BRX §3) so historical
  // payments, advances, refunds and adjustments stay permanently accessible.
  const [showRecords, setShowRecords] = useState(false);
  const [recordDetail, setRecordDetail] = useState<{kind:DetailKind;id:string}|null>(null);
  const [isDepositModalOpen, setIsDepositModalOpen] = useState(false);
  const [depositFormData, setDepositFormData] = useState({
    booking_deposit_enabled: false,
    deposit_type: 'percentage',
    deposit_value: '' as number | '',
    deposit_required_for: 'all',
    deposit_min_service_amount: 0,
  });

  // Queries
  const { data: bookingConfigData } = useQuery({
    queryKey: ['booking-config', providerId],
    queryFn: () => apiClient.getBookingConfig(providerId!),
    enabled: isContextReady && role !== 'receptionist',
  });

  const { data: paymentMethods = [], isLoading: isMethodsLoading, isError: methodsError } = useQuery<Method[]>({
    queryKey: ['payment-methods', providerId, organizationId, locationId, user?.id],
    queryFn: () => apiClient.getPaymentMethods({ provider_id: providerId }),
    enabled: isContextReady,
  });
  const scope = ['transactions', providerId, organizationId, locationId, user?.id, 'payments'];
  const today = useQuery<Period>({
    queryKey: [...scope,'today'],
    queryFn: () => apiClient.paymentPeriod(providerId!,locationId),
    enabled: isContextReady && role !== 'receptionist',
    refetchInterval: 60000,
  });
  const history = useQuery<Period>({
    queryKey: [...scope,dates],
    queryFn: () => apiClient.paymentPeriod(providerId!,locationId,dates),
    enabled: isContextReady && role !== 'receptionist' && !!dates,
  });
  const ledger = dates ? history : today;
  const activeMethod = paymentMethods.find(m=>String(m.id)===drawerId);
  const rows = today.isError ? undefined : today.data?.rows;
  const currencies = paymentMethods.map(m=>m.currency).filter((v):v is string=>!!v);
  const collections = today.data?.collections;
  const summaries = !rows ? [] : collections && Object.keys(collections).length ?
    Object.entries(collections).map(([code,group])=>({code,gross:money(group.total_received,code),
      refunds:money(group.total_refunds,code),count:group.transaction_count,
      average:group.transaction_count ? money(group.average_sale,code) : '—'})) : totals(rows,currencies);
  const byMethod = new Map<string,Period['rows']>();
  for(const row of rows ?? []){
    const key=methodKey(row);
    if(!byMethod.has(key)) byMethod.set(key,[]);
    byMethod.get(key)!.push(row);
  }

  // Fetch settlements
  const { data: settlements } = useQuery({
    queryKey: ['settlements', providerId, organizationId, locationId, user?.id],
    queryFn: () => apiClient.getSettlements({ provider_id: providerId }),
    enabled: isContextReady && role !== 'receptionist' && !locationId,
  });

  const handleOpenDepositModal = () => {
    const policy = bookingConfigData?.configuration?.payment_policy;
    const deposit = policy?.deposit ?? {};

    setDepositFormData({
      booking_deposit_enabled: policy?.strategy === 'deposit',
      deposit_type: deposit.type === 'fixed' ? 'fixed' : 'percentage',
      deposit_value: deposit.amount == null ? '' : Number(deposit.amount),
      deposit_required_for: deposit.required_for === 'above' ? 'above' : 'all',
      deposit_min_service_amount: Number(deposit.min_service_amount ?? 0),
    });
    setIsDepositModalOpen(true);
  };

  const handleSaveDepositSettings = async () => {
    if (!providerId) {
      alert('Provider context is not ready. Please refresh and try again.');
      return;
    }

    const enabled = depositFormData.booking_deposit_enabled;

    if (enabled) {
      if (depositFormData.deposit_value === '') return;
      if (depositFormData.deposit_type === 'percentage' && (depositFormData.deposit_value <= 0 || depositFormData.deposit_value > 100)) {
        alert('Deposit percentage must be greater than 0 and at most 100.');
        return;
      }
      if (depositFormData.deposit_type === 'fixed' && depositFormData.deposit_value <= 0) {
        alert('Deposit amount must be greater than 0.');
        return;
      }
      if (depositFormData.deposit_required_for === 'above' && depositFormData.deposit_min_service_amount <= 0) {
        alert('Enter the minimum service amount that requires a deposit.');
        return;
      }
    }

    const existingPolicy: Record<string, unknown> =
      bookingConfigData?.configuration?.payment_policy ?? {};
    const existingDeposit =
      typeof existingPolicy.deposit === 'object' && existingPolicy.deposit !== null
        ? (existingPolicy.deposit as Record<string, unknown>)
        : {};
    let strategy = typeof existingPolicy.strategy === 'string' ? existingPolicy.strategy : 'no_payment';
    if (enabled) {
      strategy = 'deposit';
    } else if (strategy === 'deposit') {
      strategy = 'no_payment';
    }

    const paymentPolicy = {
      ...existingPolicy,
      strategy,
      deposit: {
        ...existingDeposit,
        type: depositFormData.deposit_type,
        amount: depositFormData.deposit_value === '' ? existingDeposit.amount : depositFormData.deposit_value,
        required_for: depositFormData.deposit_required_for,
        min_service_amount: depositFormData.deposit_min_service_amount,
      },
    };

    try {
      await apiClient.updateBookingConfig(providerId, { payment_policy: paymentPolicy });
      await queryClient.invalidateQueries({ queryKey: ['booking-config', providerId] });
      alert('Deposit settings saved successfully!');
      setIsDepositModalOpen(false);
    } catch (cause) {
      const error = cause as { response?: { data?: { message?: string } }; message?: string };
      const errorMessage = error?.response?.data?.message || error?.message || 'Unknown error occurred';
      alert('Failed to save deposit settings: ' + errorMessage);
    }
  };

  const closeDeposit = () => setIsDepositModalOpen(false);
  const [register,setRegister]=useState('');
  const walkIn = () => {setRegister('');setIsWalkInSaleOpen(true)};
  const add = () => setIsWizardOpen(true);
  const hasMethods = paymentMethods.length>0;
  const ready = isContextReady && !isMethodsLoading;
  const policy = bookingConfigData?.configuration?.payment_policy;

  if (role === 'receptionist') {
    return <DashboardLayout>
      <main className="mx-auto max-w-3xl space-y-5 pb-24 text-ink">
        <header className="space-y-2">
          <p className="text-xs font-semibold uppercase tracking-[0.18em] text-brand-ink">Front Desk · Checkout</p>
          <h1 className="text-2xl font-semibold tracking-tight md:text-3xl">Record a customer payment</h1>
          <p className="text-sm text-ink-soft">Collect an outstanding booking payment using an enabled in-person method.</p>
        </header>
        {!ready ? <LoadingSkeleton className="h-40 w-full rounded-3xl"/> : methodsError ?
          <p role="alert" className="rounded-2xl bg-panel p-5 text-sm text-bad">Payment methods are unavailable. Refresh and try again.</p> :
          <section className="rounded-3xl bg-panel p-2" aria-label="Customer checkout">
            <Suspense><Collections key={[organizationId,providerId,locationId,user?.id].join(':')} scopeKey={[organizationId,user?.id].join(':')} provider={providerId!}
              location={locationId ?? null} slug={slug} methods={paymentMethods}/></Suspense>
          </section>}
      </main>
    </DashboardLayout>;
  }

  return <DashboardLayout>
    <div className="mx-auto min-w-0 max-w-7xl space-y-5 pb-24 text-ink tabular-nums">
      <div className="optical-segment w-fit rounded-xl p-1" role="tablist" aria-label="Payments view">
        <button role="tab" aria-selected={!showRecords} onClick={()=>setShowRecords(false)} className={'min-h-9 rounded-lg px-3 text-sm font-semibold '+(showRecords?'text-ink-soft hover:text-ink':'')}>Overview</button>
        <button role="tab" aria-selected={showRecords} onClick={()=>setShowRecords(true)} className={'min-h-9 rounded-lg px-3 text-sm font-semibold '+(showRecords?'':'text-ink-soft hover:text-ink')}>Records</button>
      </div>
      {showRecords ? <section className="min-w-0">
        <RecordExplorer kind="financial" enabled={isContextReady} onOpen={(kind:RecordKind,id:string)=>setRecordDetail({kind:kind as DetailKind,id})}/>
      </section> : !ready ? <LoadingSkeleton className="h-56 w-full rounded-3xl"/> : <>
        <header className="hidden items-center justify-between md:flex">
          <h1 className="text-3xl font-semibold tracking-tight">Payments</h1>
          {hasMethods && <Button onClick={walkIn}><Plus size={17}/>Walk-in sale</Button>}
        </header>
        <section className="kpi-hero rounded-3xl bg-brand p-5 text-on-brand md:p-6">
          <h1 className="mb-5 text-xl font-semibold md:hidden">Payments</h1>
          <h2 className="mb-4 hidden font-medium md:block">Today’s summary</h2>
          {!summaries.length && <p role="status">{today.isLoading?'Loading…':today.isError?'Summary unavailable':'No records today'}</p>}
          {summaries.map(summary=><dl key={summary.code} className="mb-3 grid grid-cols-3 gap-x-2 gap-y-4 md:grid-cols-4">
            {[
              ['Gross received',summary.gross], ['Refunds',summary.refunds],
              ['Payments',summary.count], ['Average sale',summary.average],
            ].map(([label,value],i)=><div key={label} className={'flex min-w-0 flex-col gap-1 md:flex-col-reverse '+(i===0?'col-span-3 md:col-span-1':'')}>
              <dt className="text-xs opacity-90 md:text-sm">{label}{i===0 && <span className="md:hidden"> today</span>}</dt>
              <dd className={'font-semibold tracking-tight [overflow-wrap:anywhere] md:text-xl xl:text-2xl '+(i===0?'text-4xl':'text-base')}>
                {value}
              </dd>
            </div>)}
          </dl>)}
          <div className="mt-5 flex gap-2 text-sm font-semibold md:hidden">
            {hasMethods && <button onClick={walkIn} className="min-h-12 flex-1 rounded-2xl border border-on-brand/40 bg-on-brand/10 text-on-brand">+ Walk-in sale</button>}
            <button onClick={add} className="inline-flex min-h-12 flex-1 items-center justify-center gap-1 rounded-2xl bg-on-brand text-brand-ink"><Plus size={18} aria-hidden="true"/>Add method</button>
          </div>
        </section>
        <section aria-label="Payment methods">
          <div className="mb-3 flex items-center justify-between">
            <h2 className="text-lg font-semibold">Payment methods</h2>
            <button onClick={add} className="fluid-press hidden min-h-11 items-center gap-1.5 rounded-full bg-brand px-4 text-sm font-semibold text-on-brand md:inline-flex"><Plus size={16} aria-hidden="true"/>Add method</button>
          </div>
          {methodsError ? <p role="alert">Payment methods unavailable</p> : !hasMethods ?
            <p className="rounded-2xl bg-panel p-5 text-sm text-ink-soft">No payment methods configured.</p> :
            <div className="flex snap-x snap-mandatory gap-3 overflow-x-auto pb-2 md:grid md:grid-cols-2 xl:grid-cols-3">
              {paymentMethods.map(method=>{
                const {Icon,style}=appearance(method.provider);
                const key=String(method.id);
                const amounts=rows?totals(byMethod.get(key)??[],[method.currency??'']):[];
                return <article key={method.id} style={style} data-selected={selection===key} className="data-[selected=true]:ring-2 data-[selected=true]:ring-inset data-[selected=true]:ring-current relative isolate flex min-w-0 basis-[88%] shrink-0 snap-start flex-col overflow-hidden rounded-3xl p-5 only:basis-full md:basis-auto">
                  <svg aria-hidden="true" viewBox="0 0 240 240" className="pointer-events-none absolute -bottom-28 -right-32 -z-10 size-80 opacity-15" fill="none" stroke="currentColor">
                    {[36,56,76,96,116].map(r=><circle key={r} cx="120" cy="120" r={r}/>)}
                  </svg>
                  <div className="flex items-center gap-3">
                    <KpiWatermark icon={Icon}/><Icon size={22} className="shrink-0"/>
                    <h3 className="min-w-0 flex-1 break-words font-semibold">{method.display_name}{method.is_primary && <span className="block text-xs font-normal">Primary</span>}</h3>
                    <button aria-label={'Actions for '+method.display_name} aria-haspopup="dialog" onClick={()=>{setDrawerId(key);setIsChannelDrawerOpen(true)}} className="-mr-2 grid size-11 place-items-center rounded-full focus-visible:ring-2 focus-visible:ring-current"><MoreHorizontal/></button>
                  </div>
                  <button aria-label={method.display_name+" ledger filter"} aria-pressed={selection===key} onClick={()=>select(selection===key?"":key)} className="mt-auto rounded-lg pt-5 text-left focus-visible:ring-2 focus-visible:ring-current">
                    <span className="text-sm">Recorded payments today</span>
                    {!amounts.length && <span className="block">{today.isLoading?'Loading…':'Unavailable'}</span>}
                    {amounts.map(a=><span className="block" key={a.code}>
                      <strong className="block text-2xl tracking-tight [overflow-wrap:anywhere]">{a.gross}</strong>
                      <span className="mt-3 flex justify-between border-t border-current/20 pt-3 text-xs">
                        {a.count} {a.count===1?'payment':'payments'}
                        <span className="font-semibold tracking-wider">TYBUEL</span>
                      </span>
                    </span>)}
                  </button>
                </article>
              })}
            </div>}
        </section>
        <section className="rounded-2xl bg-panel p-2">
          <h2 className="px-4 pt-2 font-semibold">Payment management</h2>
          <Suspense><Collections key={[organizationId,providerId,locationId,user?.id].join(':')} scopeKey={[organizationId,user?.id].join(':')} provider={providerId!}
            location={locationId ?? null} slug={slug} methods={paymentMethods}/></Suspense>
        <button disabled={!policy} onClick={handleOpenDepositModal} className="flex min-h-14 w-full items-center gap-3 rounded-2xl bg-panel px-4 text-left text-sm font-medium hover:bg-panel-2">
          <ShieldCheck className="text-brand-ink" size={18}/>Booking deposit policy
          <span className="ml-auto text-xs text-ink-soft">{!policy?'Unavailable':policy.strategy==='deposit'?'Enabled':''}</span><ChevronRight size={17}/>
        </button>
        {!locationId && <details className="border-t border-edge-soft px-4 text-sm">
          <summary className="cursor-pointer py-4 font-medium">Settlements</summary>
          {!settlements?'Unavailable':!settlements.length?'No settlements recorded':settlements.map((item:{id:string;status:string;currency:string;amount:string})=>
            <div key={item.id} className="flex justify-between py-2"><span>{item.status}</span>{money(item.amount,item.currency)}</div>)}
        </details>}
        </section>
        <div id="payment-ledger" tabIndex={-1}>
          <LedgerTable key={[providerId,locationId,user?.id].join(':')} transactions={ledger.isError?[]:ledger.data?.rows ?? []}
            selection={selection} select={select} options={paymentMethods.map(m=>({value:String(m.id),label:m.display_name}))}
            zone={ledger.data?.zone} range={range} period={dates?dates.from+' – '+dates.to:'Today'}
            loading={ledger.isLoading} error={ledger.isError}/>
        </div>
        {activeMethod && isChannelDrawerOpen && <ChannelDrawer key={drawerId} channel={activeMethod} transactions={rows?byMethod.get(drawerId)??[]:undefined}
          zone={today.data?.zone} view={()=>{select(drawerId);range(undefined)}} save={async data=>{
            await apiClient.editBusinessMethod(providerId!,String(activeMethod.id),data);
            await Promise.all(['payment-methods','transactions'].map(key=>queryClient.invalidateQueries({queryKey:[key,providerId]})));
          }} onClose={()=>setIsChannelDrawerOpen(false)} sale={()=>{setRegister(drawerId);setIsWalkInSaleOpen(true)}}/>}
        {isWalkInSaleOpen && <WalkInSale register={register} key={locationId} isOpen onClose={()=>setIsWalkInSaleOpen(false)} providerId={providerId!} methods={paymentMethods}/>}
        {isWizardOpen && <AddMethodWizard isOpen onClose={()=>setIsWizardOpen(false)} providerId={providerId!}/>}
        {isDepositModalOpen && policy && <WorkspaceSheet full title="Deposit policy" close={closeDeposit}
          footer={<Button className="w-full" size="lg" form="deposit-policy" type="submit">Save changes</Button>}>
          <form id="deposit-policy" onSubmit={e=>{e.preventDefault();void handleSaveDepositSettings()}} className="space-y-5 rounded-3xl bg-panel p-4">
            <label className="flex items-center justify-between border-b border-edge-soft pb-4 font-semibold">Booking deposits
              <GlassSwitch checked={depositFormData.booking_deposit_enabled} onCheckedChange={booking_deposit_enabled=>setDepositFormData({...depositFormData,booking_deposit_enabled})} aria-label="Booking deposits"/>
            </label>
            <p className="text-sm text-ink-soft">Deposit type</p>
            <ResponsiveChoice title="Deposit type" value={depositFormData.deposit_type} change={deposit_type=>setDepositFormData({...depositFormData,deposit_type})} options={[{value:'percentage',label:'Percentage'},{value:'fixed',label:'Fixed amount'}]}/>
            <RoundedInput label={depositFormData.deposit_type==='percentage'?'Deposit value (%)':'Deposit value ('+DEFAULT_CURRENCY+')'} type="number" step="any" required={depositFormData.booking_deposit_enabled} value={depositFormData.deposit_value} onChange={e=>setDepositFormData({...depositFormData,deposit_value:e.target.value===''?'':Number(e.target.value)})}/>
            <p className="text-sm text-ink-soft">Required for</p>
            <ResponsiveChoice title="Required for" value={depositFormData.deposit_required_for} change={deposit_required_for=>setDepositFormData({...depositFormData,deposit_required_for})} options={[{value:'all',label:'All services'},{value:'above',label:'Services above minimum amount'}]}/>
            {depositFormData.deposit_required_for==='above' && <RoundedInput label={'Minimum service amount ('+DEFAULT_CURRENCY+')'} type="number" step="any" value={depositFormData.deposit_min_service_amount} onChange={e=>setDepositFormData({...depositFormData,deposit_min_service_amount:Number(e.target.value)})}/>}
          </form>
        </WorkspaceSheet>}
      </>}
      <RecordDetailDrawer
        kind={recordDetail?.kind ?? null}
        id={recordDetail?.id ?? null}
        onClose={()=>setRecordDetail(null)}
        onOpenRelated={(kind,id)=>setRecordDetail({kind,id})}
      />
    </div>
  </DashboardLayout>;
}
