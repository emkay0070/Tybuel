'use client';

import { KpiWatermark } from '@/components/ui/KpiWatermark';
import { Clock as DueIcon, CalendarDays as PeriodIcon, Wallet as PaidIcon } from 'lucide-react';
import { useEffect, useState, use } from 'react';
import { useRouter } from 'next/navigation';
import { apiClient } from '@/lib/api-client';
import DashboardLayout from '@/components/DashboardLayout';
import { salonRoutes } from '@/lib/routes';

interface PageProps {
  params: Promise<{ slug: string }>;
}

export default function TeamPaymentsPage(props: PageProps) {
  const params = use(props.params);
  const router = useRouter();
  
  const [salon, setSalon] = useState<any>(null);
  const [teamList, setTeamList] = useState<any[]>([]);
  const [loading, setLoading] = useState(true);

  useEffect(() => {
    async function fetchData() {
      try {
        const salonData = await apiClient.getProviderBySlug(params.slug);
        setSalon(salonData);

        const teamRes = await apiClient.getProviderTeam(salonData.slug);
        setTeamList(teamRes.team || []);
      } catch (err) {
        console.error('Failed to load team payments data', err);
      } finally {
        setLoading(false);
      }
    }
    fetchData();
  }, [params.slug]);

  if (loading) {
    return (
      <DashboardLayout>
        <div className="flex h-screen items-center justify-center">
          <div className="h-10 w-10 animate-spin rounded-full border-4 border-gray-900 border-t-transparent" />
        </div>
      </DashboardLayout>
    );
  }

  // Calculate top-level metrics from the unified payload
  const totalOutstanding = teamList.reduce((sum, member) => sum + (member.payable?.amount || 0), 0);

  const formatCurrency = (amount: number) => {
    return new Intl.NumberFormat('en-UG', { style: 'currency', currency: 'UGX' }).format(amount);
  };

  return (
    <DashboardLayout>
      <div className="mx-auto max-w-7xl px-4 py-8 sm:px-6 lg:px-8">
        <h1 className="text-3xl font-bold text-ink mb-8">Team Payments</h1>

        {/* Dashboard Metrics */}
        <div className="grid grid-cols-1 gap-5 sm:grid-cols-3 mb-8">
          <div data-kpi="attention" className="relative isolate rounded-2xl bg-panel px-4 py-5 sm:p-6">
            <KpiWatermark icon={DueIcon}/>
            <dt className="truncate text-sm font-medium text-ink-soft">Outstanding Payables</dt>
            <dd className="mt-1 text-3xl font-semibold tracking-tight text-ink">
              {formatCurrency(totalOutstanding)}
            </dd>
          </div>
          <div data-kpi="neutral" className="relative isolate rounded-2xl bg-panel px-4 py-5 sm:p-6">
            <KpiWatermark icon={PeriodIcon}/>
            <dt className="truncate text-sm font-medium text-ink-soft">Open Periods Gross</dt>
            <dd className="mt-1 text-3xl font-semibold tracking-tight text-ink">
              -
            </dd>
            <p className="text-xs text-ink-soft mt-2">Computing...</p>
          </div>
          <div data-kpi="success" className="relative isolate rounded-2xl bg-panel px-4 py-5 sm:p-6">
            <KpiWatermark icon={PaidIcon}/>
            <dt className="truncate text-sm font-medium text-ink-soft">Paid This Month</dt>
            <dd className="mt-1 text-3xl font-semibold tracking-tight text-ink">
              -
            </dd>
            <p className="text-xs text-ink-soft mt-2">Computing...</p>
          </div>
        </div>

        {/* Team List */}
        <div className="overflow-hidden bg-panel border border-edge-soft rounded-2xl">
          <ul role="list" className="divide-y divide-edge-soft">
            {teamList.map((member) => {
              const policyDescription = member.compensation?.summary || 'No active policy';
              const payableAmount = member.payable?.amount || 0;
              const settlementCount = member.payable?.settlement_count || 0;

              return (
                <li key={`${member.type}-${member.id}`}>
                  <div className="flex flex-wrap items-center justify-between gap-3 px-4 py-4 sm:px-6">
                    <div className="flex items-center gap-4">
                      <div className="relative grid size-10 shrink-0 place-items-center rounded-full bg-panel-2 font-medium text-ink" aria-hidden="true">
                        {member.name?.charAt(0) || '?'}
                        {member.photo_url && <img key={member.photo_url} className="absolute inset-0 size-full rounded-full object-cover" src={member.photo_url} alt="" onError={event => { event.currentTarget.hidden = true; }} />}
                      </div>
                      <div>
                        <div className="flex items-center gap-2">
                          <p className="truncate text-sm font-medium text-ink">{member.name || 'Unknown'}</p>
                          <span className="inline-flex items-center rounded-md bg-panel-2 px-2 py-1 text-xs font-medium text-ink-soft ring-1 ring-inset ring-edge-soft">
                            {member.role || 'team'}
                          </span>
                          {member.type === 'independent_specialist' && (
                            <span className="inline-flex items-center rounded-md bg-brand/10 px-2 py-1 text-xs font-medium text-brand-ink ring-1 ring-inset ring-brand/20">
                              Independent
                            </span>
                          )}
                        </div>
                        <p className="mt-1 text-sm text-ink-soft">{policyDescription}</p>
                      </div>
                    </div>
                    
                    <div className="flex items-center gap-6">
                      <div className="text-right">
                        <p className="text-sm font-medium text-ink">Payable: {formatCurrency(payableAmount)}</p>
                        {settlementCount > 0 && (
                          <p className="text-xs text-warn">{settlementCount} outstanding settlement(s)</p>
                        )}
                      </div>
                      
                      <button
                        onClick={() => router.push(`/${params.slug}/finance/team/${member.id}?type=${member.type}`)}
                        className="inline-flex items-center rounded-full bg-brand px-3 py-2 text-sm font-semibold text-on-brand hover:brightness-110"
                      >
                        View / Pay
                      </button>
                    </div>
                  </div>
                </li>
              );
            })}
            
            {teamList.length === 0 && (
              <li className="px-4 py-8 text-center text-ink-soft">
                No team members found.
              </li>
            )}
          </ul>
        </div>
      </div>
    </DashboardLayout>
  );
}
