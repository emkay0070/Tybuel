<?php

namespace App\Services;

use App\Domain\Availability\Resolvers\ScheduleResolver;
use App\Services\Finance\FinanceAnalyticsService;
use App\Services\Finance\BookingObligations;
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
        $obligations = app(BookingObligations::class);
        $all = $obligations->bookings($provider->id, $location?->id)->get();
        $balances = $all->map(fn ($booking) => $obligations->classify($booking));
        $due = $obligations->totals($balances);
        $bookings = $all->filter(fn ($booking) => $booking->date?->toDateString() <= $now->toDateString());
        $transactions = Transaction::where('provider_id', $provider->id)
            ->where('status', 'completed')->whereIn('type', ['payment', 'refund'])
            ->atLocation($location?->id)
            ->whereBetween('paid_at', [$from, $to])->get();
        $finance = app(FinanceAnalyticsService::class)->report($provider,$location,$from);
        $collections = FinanceAnalyticsService::collections($transactions);
        $currencies = $transactions->pluck('currency')->merge($bookings->map(fn ($b) => $b->payment_snapshot['currency'] ?? null))
            ->merge(array_keys($due))->filter()->unique()->values();
        if ($currencies->isEmpty()) $currencies = collect(array_keys($finance['by_currency']));
        $currency = $currencies->count() === 1 ? $currencies->first() : null;
        $recognized = $currency === null ? $finance : ($finance['by_currency'][$currency] ?? [
            'availability'=>'missing_account', 'total_gross_revenue'=>null,
        ]);
        $revenueNotice = match ($recognized['availability']) {
            'available' => null,
            'missing_account' => 'No revenue ledger account exists for this currency.',
            'unreconciled' => 'Receipts need reconciliation. Only posted revenue is included.',
            'multiple_currencies' => 'Multiple currencies. Review each currency separately.',
            default => 'Revenue unavailable. Check journal integrity.',
        };
        $financials = $currencies->count() > 1 ? null : [
            'currency' => $currency,
            'booking_value_today' => $this->bookingTotal($bookings->filter(fn ($b) => $b->date->toDateString() === $now->toDateString())),
            'received' => $collections[$currency]['total_received'] ?? 0,
            'refunds' => $collections[$currency]['total_refunds'] ?? 0,
            'outstanding' => $due[$currency] ?? 0,
            'recognized_revenue' => $recognized['total_gross_revenue'],
        ];
        return [
            'scope' => ['organization_id' => $provider->organization_id, 'provider_id' => $provider->id,
                'location_id' => $location?->id, 'label' => $location?->name ?? 'All business locations'],
            'date' => $now->toDateString(), 'timezone' => $timezone,
            'period' => ['from' => $now->startOfMonth()->toDateString(), 'to' => $now->toDateString()],
            'financials' => $financials,
            'collections' => $collections,
            'outstanding_by_currency' => $due,
            'needs_review' => $balances->where('status','review')->count(),
            'revenue_availability' => $recognized['availability'],
            'revenue_notice' => $revenueNotice,
            'payment_activity' => $financials && $currency
                ? $this->paymentActivity($transactions, $now) : null,
            'financial_notice' => $financials === null ? 'Multiple currencies: review payments separately.' :
                'Payments and refunds are month to date. Outstanding includes due advances and delivered services only. Unavailable means a price snapshot or payment record is missing.',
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
        $service = app(BookingObligations::class);
        $rows = $bookings->map(fn ($booking) => $service->classify($booking));
        $totals = $service->totals($rows);
        if (count($totals) > 1 || $rows->contains('status','review')) return null;
        return (float) array_sum($totals);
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
