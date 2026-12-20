<?php

namespace App\Services\Finance;

use App\Domain\Finance\Ledger\LedgerAccount;
use App\Domain\Finance\Ledger\LedgerEntry;
use App\Models\Provider;
use App\Models\Location;
use Carbon\CarbonImmutable;
use App\Models\{Booking, Transaction};
use App\Services\TimezoneResolverService;
use App\Domain\Finance\Journal\{JournalEntry, JournalPostingService};

class FinanceAnalyticsService
{
    public static function cents(string $amount): int
    {
        if (!preg_match('/^(-?)([0-9]+)(?:[.]([0-9]{1,2}))?$/', $amount, $parts)) {
            throw new \InvalidArgumentException('Expected a decimal monetary amount.');
        }
        return ($parts[1] === '-' ? -1 : 1) * ((int)$parts[2]*100 + (int)str_pad($parts[3] ?? '',2,'0'));
    }

    /** Completed receipts by currency. Refunds are positive outflows, never sales. */
    public static function collections(\Illuminate\Support\Collection $rows): array
    {
        return $rows->filter(fn ($t) => $t->status === 'completed' && $t->paid_at &&
            in_array($t->type, ['payment','refund'], true))->groupBy('currency')->map(function ($items) {
            $sales = $items->where('type','payment');
            $gross = $sales->sum(fn ($t) => self::cents($t->gross_amount));
            $refund = $items->where('type','refund')->sum(fn ($t) => abs(self::cents($t->gross_amount)));
            $net = $items->whereNotNull('net_amount')->sum(fn ($t) => $t->type === 'refund' ? -abs(self::cents($t->net_amount)) : self::cents($t->net_amount));
            return ['total_received'=>$gross/100, 'total_refunds'=>$refund/100,
                'net_recorded'=>$items->contains(fn ($row) => $row->net_amount === null) ? null : $net/100,
                'transaction_count'=>$sales->count(), 'average_sale'=>$sales->count() ? round($gross/$sales->count())/100 : 0];
        })->all();
    }

    /** Effective journal dates drive revenue. Receipt dates drive reconciliation warnings. */
    public function report(Provider $provider, ?Location $location = null, ?CarbonImmutable $from = null, int $days = 30, bool $attribution = false): array
    {
        abort_if($location && $location->provider_id !== $provider->id, 403);
        $zone = app(TimezoneResolverService::class)->resolveBusinessTimezoneForContext($provider, $location);
        $today = CarbonImmutable::now($zone)->startOfDay();
        $end = $today->addDay()->utc();
        $accounts = LedgerAccount::where('owner_type', Provider::class)->where('owner_id',$provider->id)
            ->whereIn('account_type',['revenue','processing_cost','customer_advances'])->get();
        $sources = Transaction::where('provider_id',$provider->id)->atLocation($location?->id)
            ->whereIn('type',['payment','refund'])->whereIn('status',['completed','paid']);
        $receipts = (clone $sources)->where('paid_at','<',$end)
            ->when($from, fn ($q) => $q->where('paid_at','>=',$from->utc()))->get();
        $journals = JournalEntry::posted()->where('posted_at','<',$end)
            ->when($from, fn ($q) => $q->where('posted_at','>=',$from->utc()))
            ->whereHas('ledgerEntries', fn ($q) => $q->whereIn('ledger_account_id',$accounts->modelKeys()))
            ->where(function ($q) use ($sources, $provider, $location) {
                $q->where(fn ($q) => $q->where('reference_type', Transaction::class)
                    ->whereIn('reference_id',(clone $sources)->selectRaw('id::text')))
                  ->orWhere(fn ($q) => $q->where('reference_type', JournalPostingService::ADVANCE_RELEASE)
                    ->whereIn('reference_id',Booking::where('provider_id',$provider->id)
                        ->when($location, fn ($b) => $b->where('location_id',$location->id))->selectRaw('id::text')));
                if (!$location) $q->orWhereNotIn('reference_type',[Transaction::class,JournalPostingService::ADVANCE_RELEASE]);
            })->with(['ledgerEntries.ledgerAccount','financialTransaction'])->get();

        $daily = $posted = $invalid = $sourcesByCurrency = [];
        foreach ($journals as $journal) {
            $wrapper = $journal->financialTransaction;
            $code = $wrapper?->currency;
            $entries = $journal->ledgerEntries;
            $debits = $entries->where('type','debit')->sum(fn ($e) => self::cents($e->amount));
            $credits = $entries->where('type','credit')->sum(fn ($e) => self::cents($e->amount));
            if (!$code || $wrapper->status !== 'posted' || !$wrapper->posted_at ||
                $wrapper->reference_type !== $journal->reference_type || $wrapper->reference_id !== $journal->reference_id ||
                $debits !== $credits || $debits !== self::cents($journal->total_debit) ||
                $credits !== self::cents($journal->total_credit) || $entries->contains(fn ($e) => $e->ledgerAccount?->currency !== $code)) {
                foreach ($entries as $entry) $invalid[$entry->ledgerAccount?->currency] = true;
                continue;
            }
            if ($journal->reference_type === Transaction::class) $posted[$journal->reference_id] = $code;
            $date = $journal->posted_at->copy()->setTimezone($zone)->toDateString();
            foreach ($entries as $entry) {
                $a = $entry->ledgerAccount;
                if ($a->owner_type !== Provider::class || $a->owner_id !== $provider->id) continue;
                $type = $a->account_type;
                if ($attribution && $type === 'revenue') {
                    $ref = $journal->reference_type;
                    $id = $journal->reference_id;
                    $sourcesByCurrency[$code][$ref][$id] = ($sourcesByCurrency[$code][$ref][$id] ?? 0)
                        + ($entry->type === 'credit' ? 1 : -1) * self::cents($entry->amount);
                }
                $daily[$code][$date][$type] = ($daily[$code][$date][$type] ?? 0)
                    + ($entry->type === 'credit' ? 1 : -1) * self::cents($entry->amount);
            }
        }
        $byCurrency = [];
        $codes = $receipts->pluck('currency')->merge(array_keys($daily))->merge(array_keys($invalid))->unique();
        if (!$location || !$codes->count()) $codes = $codes->merge($accounts->pluck('currency'))->unique();
        foreach ($codes as $code) {
            $missing = $receipts->where('currency',$code)->contains(fn ($t) => ($posted[$t->id] ?? null) !== $code);
            $configured = $accounts->where('currency',$code)->contains('account_type','revenue');
            $state = isset($invalid[$code]) ? 'unavailable' : ($missing ? 'unreconciled' :
                ($configured ? 'available' : 'missing_account'));
            $valid = $configured && !isset($invalid[$code]) && (!$missing || isset($daily[$code]));
            $rows = $daily[$code] ?? [];
            $gross = array_sum(array_column($rows,'revenue'));
            $fees = -array_sum(array_column($rows,'processing_cost'));
            $trend = [];
            for ($day=$today->subDays($days-1); $valid && $day <= $today; $day=$day->addDay()) {
                if ($from && $day < $from) continue;
                $date = $day->toDateString();
                $amount = $rows[$date]['revenue'] ?? 0;
                $trend[] = ['date'=>$date,'revenue'=>$amount/100,'net_revenue'=>($amount+($rows[$date]['processing_cost'] ?? 0))/100];
            }
            $last = end($trend);
            $byCurrency[$code] = ['currency'=>$code,'availability'=>$state,'account_configured'=>$configured,
                'total_gross_revenue'=>$valid ? $gross/100 : null,'total_net_revenue'=>$valid ? ($gross-$fees)/100 : null,
                'total_fees'=>$valid || isset($daily[$code]) && !isset($invalid[$code]) ? $fees/100 : null,'today_gross_revenue'=>$last['revenue'] ?? null,
                'today_net_revenue'=>$last['net_revenue'] ?? null,'revenue_trend'=>$trend];
            if ($attribution) {
                $byCurrency[$code]['attribution'] = $valid
                    ? app(RevenueAttribution::class)->summarize($provider->id,$location?->id,$code,$sourcesByCurrency[$code] ?? [],$gross)
                    : null;
            }
        }
        $summary = count($byCurrency) === 1 ? reset($byCurrency) : [
            'currency'=>null,'availability'=>$byCurrency ? 'multiple_currencies' : 'missing_account',
            'total_gross_revenue'=>null,'total_net_revenue'=>null,'total_fees'=>null,
            'today_gross_revenue'=>null,'today_net_revenue'=>null,'revenue_trend'=>[]];
        return $summary + ['by_currency'=>$byCurrency,'timezone'=>$zone,'location_id'=>$location?->id];
    }

    public function getProviderMetrics(Provider $provider, ?Location $location = null): array
    {
        return $this->report($provider,$location);
    }

    public function getTodayMetrics(Provider $provider, ?Location $location = null): array
    {
        return $this->report($provider,$location);
    }

    public function getRevenueTrend(Provider $provider, int $days = 30, ?Location $location = null): array
    {
        return $this->report($provider,$location,null,$days)['revenue_trend'];
    }

    /**
     * Get comprehensive financial facts for Intelligence Engine.
     *
     * This method builds a single analytical projection containing all financial
     * facts Intelligence needs, avoiding N+1 queries and preserving the
     * Finance → Intelligence boundary.
     *
     * IMPORTANT: Ledger net revenue = gross - gateway_fee (processing_cost account).
     * Transaction platform_fee and tax_amount are NOT posted to Ledger in current implementation.
     * Intelligence should NOT invent these from Transaction - use Ledger truth only.
     *
     * FACT CONTRACT PRINCIPLE: Return null for untracked data, not 0.
     * This allows Intelligence to distinguish between "zero" and "unknown".
     *
     * @param Provider $provider
     * @param Location|null $location
     * @return array
     */
    public function getIntelligenceFinancialFacts(Provider $provider, ?Location $location = null): array
    {
        // 1. Provider-level totals (from Ledger - canonical)
        $totals = $this->report($provider,$location,attribution:true);
        $todayMetrics = $totals;
        $trend = $totals['revenue_trend'];
        $currency = $totals['currency'];
        $available = $totals['total_gross_revenue'] !== null;

        // 2. Revenue by booking (Ledger → JournalEntry → Booking join)
        $byBooking = $available ? $this->getRevenueByBooking($provider, $location, $currency) : [];

        // 3. Specialist share of posted provider revenue.
        $bySpecialist = collect($totals['attribution']['performers']['items'] ?? [])
            ->where('kind','specialist')->keyBy('id')->all();

        // 4. Revenue by customer (Ledger → JournalEntry → Booking → Customer join)
        $byCustomer = $available ? $this->getRevenueByCustomer($provider, $location, $currency) : [];

        // 5. Revenue by service (Ledger → JournalEntry → Booking → Service join)
        $byService = collect($totals['attribution']['services']['items'] ?? [])->keyBy('id')->all();

        // 6. Pending settlements (from Settlement domain, not Ledger)
        $settlements = $location || !$currency ? ['pending_amount'=>null,'status'=>'unavailable'] : $this->getPendingSettlements($provider,$currency);

        return [
            'currency'=>$currency, 'availability'=>$totals['availability'], 'timezone'=>$totals['timezone'],
            'totals' => [
                'gross_revenue' => $totals['total_gross_revenue'],
                'net_revenue' => $totals['total_net_revenue'],
                'processing_fees' => $totals['total_fees'],
                'platform_fees' => null, // Not tracked in Ledger
                'refunds' => null, // Not tracked in Ledger
                'today_gross_revenue' => $todayMetrics['today_gross_revenue'],
                'today_net_revenue' => $todayMetrics['today_net_revenue'],
            ],
            'trend' => $trend,
            'by_booking' => $byBooking,
            'by_specialist' => $bySpecialist,
            'by_customer' => $byCustomer,
            'by_service' => $byService,
            'settlements' => $settlements,
            'payment_channels' => null, // Not available from Ledger
        ];
    }

    /**
     * Get revenue breakdown by booking.
     * Joins Ledger → JournalEntry → Booking to attribute revenue to specific bookings.
     * Uses single aggregated query to avoid N+1.
     */
    protected function getRevenueByBooking(Provider $provider, ?Location $location, string $currency): array
    {
        $providerId = $provider->id;
        $locationId = $location ? $location->id : null;
        
        $revenueAccount = LedgerAccount::where('owner_type', Provider::class)
            ->where('owner_id', $providerId)
            ->where('account_type', 'revenue')->where('currency',$currency)->first();

        $processingAccount = LedgerAccount::where('owner_type', Provider::class)
            ->where('owner_id', $providerId)
            ->where('account_type', 'processing_cost')->where('currency',$currency)->first();

        if (!$revenueAccount) {
            return [];
        }

        // Get all revenue entries with booking_id in a single query
        $revenueByBooking = \DB::table('ledger_entries as le')
            ->join('journal_entries as je', 'le.journal_entry_id', '=', 'je.id')
            ->join('transactions as t', function ($join) {
                $join->on('je.reference_id', '=', \DB::raw('t.id::text'))
                      ->where('je.reference_type', '=', \App\Models\Transaction::class);
            })
            ->join('bookings as b', 't.booking_id', '=', 'b.id')
            ->where('je.status','posted')->whereNotNull('je.posted_at')->where('t.provider_id',$providerId)->where('b.provider_id',$providerId)
            ->where('le.ledger_account_id', $revenueAccount->id)
            ->where('le.type', 'credit')
            ->when($locationId, fn($q) => $q->where('b.location_id', $locationId))
            ->select('b.id as booking_id', \DB::raw('SUM(le.amount) as gross_revenue'))
            ->groupBy('b.id')
            ->get()
            ->keyBy('booking_id')
            ->map(function ($item) {
                return [
                    'booking_id' => $item->booking_id,
                    'gross_revenue' => self::cents($item->gross_revenue) / 100,
                    'processing_fees' => 0,
                    'net_revenue' => self::cents($item->gross_revenue) / 100,
                ];
            })
            ->toArray();

        // Get all processing fees by booking in a single query
        if ($processingAccount) {
            $feesByBooking = \DB::table('ledger_entries as le')
                ->join('journal_entries as je', 'le.journal_entry_id', '=', 'je.id')
                ->join('transactions as t', function ($join) {
                    $join->on('je.reference_id', '=', \DB::raw('t.id::text'))
                          ->where('je.reference_type', '=', \App\Models\Transaction::class);
                })
                ->join('bookings as b', 't.booking_id', '=', 'b.id')
                ->where('je.status','posted')->whereNotNull('je.posted_at')->where('t.provider_id',$providerId)->where('b.provider_id',$providerId)
            ->where('le.ledger_account_id', $processingAccount->id)
                ->where('le.type', 'debit')
                ->when($locationId, fn($q) => $q->where('b.location_id', $locationId))
                ->select('b.id as booking_id', \DB::raw('SUM(le.amount) as processing_fees'))
                ->groupBy('b.id')
                ->get()
                ->keyBy('booking_id');

            // Merge fees into revenue data
            foreach ($revenueByBooking as $bookingId => &$data) {
                $fees = $feesByBooking->get($bookingId);
                $data['processing_fees'] = $fees ? self::cents($fees->processing_fees) / 100 : 0;
                $data['net_revenue'] = $data['gross_revenue'] - $data['processing_fees'];
            }
        }

        return $revenueByBooking;
    }

    /**
     * Get revenue breakdown by specialist.
     * Uses payable accounts from revenue_distribution journals.
     * Includes booking count for legacy analytics compatibility.
     */
    protected function getRevenueBySpecialist(Provider $provider, ?Location $location, string $currency): array
    {
        $providerId = $provider->id;
        // Query payable accounts owned by specialists for this provider
        // This requires knowing which specialists belong to this provider
        $specialistIds = $provider->specialists()->pluck('specialists.id')->toArray();

        if (empty($specialistIds)) {
            return [];
        }

        $locationId = $location ? $location->id : null;

        $revenueBySpecialist = LedgerEntry::where('type', 'credit')
            ->whereHas('ledgerAccount', function ($query) use ($specialistIds,$currency) {
                $query->where('currency',$currency);
                $query->where('account_type', 'payable')
                    ->where('owner_type', \App\Models\Specialist::class)
                    ->whereIn('owner_id', $specialistIds);
            })
            ->whereHas('journalEntry',fn ($q) => $q->posted()->whereIn('reference_id',Booking::where('provider_id',$providerId)->selectRaw('id::text')))
            ->with('ledgerAccount.owner')
            ->get()
            ->groupBy('ledger_account.owner_id')
            ->map(function ($entries, $specialistId) use ($provider, $locationId) {
                $specialist = $entries->first()->ledgerAccount->owner;
                
                // Count bookings for this specialist
                $bookingQuery = \App\Models\Booking::where('specialist_id', $specialistId)
                    ->where('provider_id', $provider->id);
                
                if ($locationId) {
                    $bookingQuery->where('location_id', $locationId);
                }
                
                $bookingCount = $bookingQuery->count();
                
                return [
                    'specialist_id' => $specialistId,
                    'specialist_name' => $specialist->name ?? 'Unknown',
                    'revenue' => $entries->sum('amount'),
                    'booking_count' => $bookingCount,
                ];
            })
            ->values()
            ->keyBy('specialist_id')
            ->toArray();

        return $revenueBySpecialist;
    }

    /**
     * Get revenue breakdown by customer.
     * Joins Ledger → JournalEntry → Booking → Customer.
     * Uses single aggregated query to avoid N+1.
     */
    protected function getRevenueByCustomer(Provider $provider, ?Location $location, string $currency): array
    {
        $providerId = $provider->id;
        $locationId = $location ? $location->id : null;
        
        $revenueAccount = LedgerAccount::where('owner_type', Provider::class)
            ->where('owner_id', $providerId)
            ->where('account_type', 'revenue')->where('currency',$currency)->first();

        $processingAccount = LedgerAccount::where('owner_type', Provider::class)
            ->where('owner_id', $providerId)
            ->where('account_type', 'processing_cost')->where('currency',$currency)->first();

        if (!$revenueAccount) {
            return [];
        }

        // Get all revenue by customer in a single query
        $revenueByCustomer = \DB::table('ledger_entries as le')
            ->join('journal_entries as je', 'le.journal_entry_id', '=', 'je.id')
            ->join('transactions as t', function ($join) {
                $join->on('je.reference_id', '=', \DB::raw('t.id::text'))
                      ->where('je.reference_type', '=', \App\Models\Transaction::class);
            })
            ->join('bookings as b', 't.booking_id', '=', 'b.id')
            ->where('je.status','posted')->whereNotNull('je.posted_at')->where('t.provider_id',$providerId)->where('b.provider_id',$providerId)
            ->where('le.ledger_account_id', $revenueAccount->id)
            ->where('le.type', 'credit')
            ->when($locationId, fn($q) => $q->where('b.location_id', $locationId))
            ->whereNotNull('b.customer_id')
            ->select('b.customer_id', \DB::raw('SUM(le.amount) as gross_revenue'))
            ->groupBy('b.customer_id')
            ->get()
            ->keyBy('customer_id')
            ->map(function ($item) {
                return [
                    'customer_id' => $item->customer_id,
                    'gross_revenue' => self::cents($item->gross_revenue) / 100,
                    'processing_fees' => 0,
                    'net_revenue' => self::cents($item->gross_revenue) / 100,
                ];
            })
            ->toArray();

        // Get all processing fees by customer in a single query
        if ($processingAccount) {
            $feesByCustomer = \DB::table('ledger_entries as le')
                ->join('journal_entries as je', 'le.journal_entry_id', '=', 'je.id')
                ->join('transactions as t', function ($join) {
                    $join->on('je.reference_id', '=', \DB::raw('t.id::text'))
                          ->where('je.reference_type', '=', \App\Models\Transaction::class);
                })
                ->join('bookings as b', 't.booking_id', '=', 'b.id')
                ->where('je.status','posted')->whereNotNull('je.posted_at')->where('t.provider_id',$providerId)->where('b.provider_id',$providerId)
            ->where('le.ledger_account_id', $processingAccount->id)
                ->where('le.type', 'debit')
                ->when($locationId, fn($q) => $q->where('b.location_id', $locationId))
                ->whereNotNull('b.customer_id')
                ->select('b.customer_id', \DB::raw('SUM(le.amount) as processing_fees'))
                ->groupBy('b.customer_id')
                ->get()
                ->keyBy('customer_id');

            // Merge fees into revenue data
            foreach ($revenueByCustomer as $customerId => &$data) {
                $fees = $feesByCustomer->get($customerId);
                $data['processing_fees'] = $fees ? self::cents($fees->processing_fees) / 100 : 0;
                $data['net_revenue'] = $data['gross_revenue'] - $data['processing_fees'];
            }
        }

        return $revenueByCustomer;
    }

    /**
     * Get revenue breakdown by service.
     * Joins Ledger → JournalEntry → Booking → Service.
     * Includes booking count for legacy analytics compatibility.
     * Uses single aggregated query to avoid N+1.
     */
    protected function getRevenueByService(Provider $provider, ?Location $location, string $currency): array
    {
        $providerId = $provider->id;
        $locationId = $location ? $location->id : null;
        
        $revenueAccount = LedgerAccount::where('owner_type', Provider::class)
            ->where('owner_id', $providerId)
            ->where('account_type', 'revenue')->where('currency',$currency)->first();

        if (!$revenueAccount) {
            return [];
        }

        // Get all revenue by service in a single query
        $revenueByService = \DB::table('ledger_entries as le')
            ->join('journal_entries as je', 'le.journal_entry_id', '=', 'je.id')
            ->join('transactions as t', function ($join) {
                $join->on('je.reference_id', '=', \DB::raw('t.id::text'))
                      ->where('je.reference_type', '=', \App\Models\Transaction::class);
            })
            ->join('bookings as b', 't.booking_id', '=', 'b.id')
            ->where('je.status','posted')->whereNotNull('je.posted_at')->where('t.provider_id',$providerId)->where('b.provider_id',$providerId)
            ->where('le.ledger_account_id', $revenueAccount->id)
            ->where('le.type', 'credit')
            ->when($locationId, fn($q) => $q->where('b.location_id', $locationId))
            ->whereNotNull('b.service_id')
            ->select('b.service_id', \DB::raw('SUM(le.amount) as revenue'), \DB::raw('COUNT(DISTINCT b.id) as booking_count'))
            ->groupBy('b.service_id')
            ->get()
            ->keyBy('service_id')
            ->map(function ($item) {
                $service = \App\Models\Service::find($item->service_id);
                return [
                    'service_id' => $item->service_id,
                    'service_name' => $service->name ?? 'Unknown',
                    'revenue' => self::cents($item->revenue) / 100,
                    'booking_count' => (int) $item->booking_count,
                ];
            })
            ->toArray();

        return $revenueByService;
    }

    /**
     * Get pending settlements for the provider.
     * Uses Settlement domain, not Ledger.
     */
    protected function getPendingSettlements(Provider $provider, string $currency): array
    {
        $providerId = $provider->id;
        
        $pendingSettlements = \App\Domain\Finance\Settlement\Settlement::where('provider_id', $providerId)
            ->where('status', \App\Domain\Finance\Settlement\Settlement::STATUS_PENDING)
            ->where('currency',$currency)->sum('amount');

        return [
            'pending_amount' => $pendingSettlements,
            'status' => 'pending',
        ];
    }
}
