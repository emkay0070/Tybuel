<?php

namespace App\Services;

use App\Domain\Availability\Resolvers\ScheduleResolver;
use App\Domain\Finance\Ledger\LedgerAccount;
use App\Domain\Finance\Ledger\LedgerEntry;
use App\Models\{Booking, Location, LocationSchedule, Provider, ProviderSchedule, ScheduleException, Transaction};
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/** Read-only projection of existing booking, payment and ledger facts. */
class OperationalDashboardService
{
    public function summarize(Provider $provider, ?Location $location): array
    {
        $timezone = app(TimezoneResolverService::class)->resolveBusinessTimezoneForContext($provider, $location);
        $now = CarbonImmutable::now($timezone);
        $from = $now->startOfMonth()->utc();
        $to = $now->endOfDay()->utc();
        $bookings = Booking::where('provider_id', $provider->id)
            ->when($location, fn ($q) => $q->where('location_id', $location->id))
            ->whereDate('date', '<=', $now->toDateString())
            ->whereNotIn('status', ['cancelled', 'canceled', 'rejected', 'expired', 'no_show'])
            ->with(['transactions' => fn ($q) => $q->where('provider_id', $provider->id)->where('status', 'completed')])
            ->get();
        $transactions = Transaction::where('provider_id', $provider->id)
            ->where('status', 'completed')->whereIn('type', ['payment', 'refund'])
            ->atLocation($location?->id)
            ->whereBetween('paid_at', [$from, $to])->get();
        $currencies = $transactions->pluck('currency')->merge($bookings->map(fn ($b) => $b->payment_snapshot['currency'] ?? null))
            ->filter()->unique()->values();
        $currency = $currencies->count() === 1 ? $currencies->first() : null;
        $revenueNotice = null;
        $financials = $currencies->count() > 1 ? null : [
            'currency' => $currency,
            'booking_value_today' => $this->bookingTotal($bookings->filter(fn ($b) => $b->date->toDateString() === $now->toDateString())),
            'received' => round((float) $transactions->where('type', 'payment')->sum('gross_amount'), 2),
            'refunds' => round((float) $transactions->where('type', 'refund')->sum(fn ($refund) => abs((float) $refund->gross_amount)), 2),
            'outstanding' => $this->outstanding($bookings),
            'recognized_revenue' => $this->recognizedRevenue($provider, $location, $from, $to, $currency, $revenueNotice),
        ];
        return [
            'scope' => ['organization_id' => $provider->organization_id, 'provider_id' => $provider->id,
                'location_id' => $location?->id, 'label' => $location?->name ?? 'All business locations'],
            'date' => $now->toDateString(), 'timezone' => $timezone,
            'period' => ['from' => $now->startOfMonth()->toDateString(), 'to' => $now->toDateString()],
            'financials' => $financials,
            'revenue_notice' => $revenueNotice,
            'payment_activity' => $financials && $currency
                ? $this->paymentActivity($transactions, $now) : null,
            'financial_notice' => $financials === null ? 'Multiple currencies: review payments separately.' :
                'Payments and refunds are month to date. Outstanding covers non-cancelled bookings through today. Unavailable means a price snapshot or payment record is missing.',
            'status' => $this->operatingStatus($provider, $location, $now),
        ];
    }

    /** Never substitute today's catalogue price or a deposit for the booked total. */
    public function bookingValue(Booking $booking): ?float
    {
        $value = $booking->payment_snapshot['totalAmount'] ?? null;
        return is_numeric($value) && $value >= 0 ? (float) $value : null;
    }

    private function billable(Booking $booking): bool
    {
        return !in_array($booking->status, ['cancelled', 'canceled', 'rejected', 'expired', 'no_show'], true);
    }

    public function bookingTotal(Collection $bookings): ?float
    {
        $total = 0;
        foreach ($bookings as $booking) {
            if (!$this->billable($booking)) continue;
            $value = $this->bookingValue($booking);
            if ($value === null) return null;
            $total += $value;
        }
        return round($total, 2);
    }

    public function outstanding(Collection $bookings): ?float
    {
        $total = 0;
        foreach ($bookings as $booking) {
            if (!$this->billable($booking)) continue;
            $value = $this->bookingValue($booking);
            if ($value === null) return null;
            $payments = $booking->transactions->where('type', 'payment')->sum('gross_amount');
            $refunds = $booking->transactions->where('type', 'refund')->sum(fn ($refund) => abs((float) $refund->gross_amount));
            // Old paid/refunded flags without payment facts cannot establish a balance.
            if ($payments == 0 && ($booking->amount_paid > 0 || in_array($booking->payment_status, ['paid', 'refunded', 'partially_paid'], true))) return null;
            $currencies = $booking->transactions->pluck('currency')->push($booking->payment_snapshot['currency'] ?? null)->filter()->unique();
            if ($currencies->count() > 1) return null;
            $total += max(0, $value - ($payments - $refunds));
        }
        return round($total, 2);
    }

    private function paymentActivity(Collection $transactions, CarbonImmutable $now): array
    {
        $days = $transactions->where('type', 'payment')
            ->groupBy(fn ($tx) => $tx->paid_at->copy()->setTimezone($now->timezone)->toDateString());
        $activity = [];
        for ($day = $now->startOfMonth(); $day->lte($now); $day = $day->addDay()) {
            $date = $day->toDateString();
            $activity[] = ['date' => $date, 'amount' => round((float) $days->get($date, collect())->sum('gross_amount'), 2)];
        }
        return $activity;
    }

    private function recognizedRevenue(Provider $provider, ?Location $location, CarbonImmutable $from, CarbonImmutable $to, ?string $currency, ?string &$notice): ?float
    {
        $accounts = LedgerAccount::where('owner_type', Provider::class)->where('owner_id', $provider->id)
            ->where('account_type', 'revenue')->get();
        if ($accounts->isEmpty()) {
            $notice = 'No revenue ledger account exists for this business. Recorded payments alone do not establish revenue.';
            return null;
        }
        if ($accounts->pluck('currency')->unique()->count() > 1 ||
            ($currency && $accounts->contains(fn ($a) => $a->currency !== $currency))) {
            $notice = 'Revenue ledger currencies cannot be combined with this payment scope.';
            return null;
        }
        $entries = LedgerEntry::whereIn('ledger_account_id', $accounts->pluck('id'))
            ->whereHas('journalEntry', function ($q) use ($provider, $location, $from, $to) {
                $q->where('status', 'posted')->whereBetween('posted_at', [$from, $to]);
                if ($location) {
                    // Same Transaction -> Journal attribution used by FinanceAnalyticsService.
                    $q->where('reference_type', Transaction::class)->whereIn('reference_id',
                        Transaction::selectRaw('CAST(id AS VARCHAR)')->where('provider_id', $provider->id)
                            ->atLocation($location->id));
                }
            })->get();
        return round((float) $entries->where('type', 'credit')->sum('amount') - (float) $entries->where('type', 'debit')->sum('amount'), 2);
    }

    public function operatingStatus(Provider $provider, ?Location $location, CarbonImmutable $now): array
    {
        $enabled = $provider->active && $provider->status === 'active' &&
            ($provider->settings['accepting_online_bookings'] ?? true);
        $online = $location ? ($enabled && $location->is_active && $location->accepting_online_bookings) : null;
        if (!$enabled) $online = false;
        $result = ['public_booking_enabled' => $online, 'hours' => 'unavailable', 'open_time' => null, 'close_time' => null];
        if (!$location) return $result;
        if (!$location->is_active || $location->is_open === false) return array_replace($result, ['hours' => 'closed']);
        $day = $now->format('l');
        $providerSchedule = ProviderSchedule::where('provider_id', $provider->id)->where('day_of_week', $now->dayOfWeek)->where('status', 'ACTIVE')
            ->where(fn ($q) => $q->whereNull('effective_date')->orWhereDate('effective_date', '<=', $now->toDateString()))
            ->where(fn ($q) => $q->whereNull('expires_date')->orWhereDate('expires_date', '>=', $now->toDateString()))
            ->orderByDesc('effective_date')->first();
        $branchSchedule = LocationSchedule::where('location_id', $location->id)->where('day_of_week', $day)->first();
        $schedule = app(ScheduleResolver::class)->resolve($providerSchedule, $branchSchedule, $location->schedule_mode ?? 'INHERIT', null, 'INHERIT');
        // Recurring exceptions use a different calendar rule; do not guess the current opening state.
        $exceptions = ScheduleException::forLocation($location->id)->whereIn('scope_level', ['provider', 'location'])->get();
        if ($exceptions->contains('recurring_yearly', true)) return $result;
        $exceptions = $exceptions->filter(fn ($e) => $e->start_date->toDateString() <= $now->toDateString() &&
            (!$e->end_date || $e->end_date->toDateString() >= $now->toDateString()));
        if ($exceptions->contains('is_closed', true) || $schedule?->isClosed) return array_replace($result, ['hours' => 'closed']);
        if (!$schedule || !$schedule->openTime || !$schedule->closeTime) return $result;
        $open = substr($schedule->openTime, 0, 5);
        $close = substr($schedule->closeTime, 0, 5);
        foreach ($exceptions as $exception) {
            if ($exception->open_time) $open = max($open, substr($exception->open_time, 0, 5));
            if ($exception->close_time) $close = min($close, substr($exception->close_time, 0, 5));
            if ($exception->break_start && $exception->break_end && $now->format('H:i') >= substr($exception->break_start, 0, 5) && $now->format('H:i') < substr($exception->break_end, 0, 5)) return $result;
        }
        if ($close <= $open) return $result; // Overnight hours need a separate business-date resolution.
        return array_replace($result, ['hours' => $now->format('H:i') >= $open && $now->format('H:i') < $close ? 'open' : 'closed',
            'open_time' => $open, 'close_time' => $close]);
    }
}
