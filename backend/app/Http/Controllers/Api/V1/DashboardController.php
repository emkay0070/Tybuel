<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\Provider;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use App\Services\OperationalAnalyticsService;
use App\Services\Finance\FinanceAnalyticsService;
use App\Services\BookingService;
use App\Services\ProviderTypeContext;

class DashboardController extends Controller
{
    protected OperationalAnalyticsService $operationalAnalyticsService;
    protected FinanceAnalyticsService $financeAnalyticsService;
    protected BookingService $bookingService;
    protected ProviderTypeContext $providerTypeContext;

    public function __construct(
        OperationalAnalyticsService $operationalAnalyticsService,
        FinanceAnalyticsService $financeAnalyticsService,
        BookingService $bookingService,
        ProviderTypeContext $providerTypeContext
    ) {
        $this->operationalAnalyticsService = $operationalAnalyticsService;
        $this->financeAnalyticsService = $financeAnalyticsService;
        $this->bookingService = $bookingService;
        $this->providerTypeContext = $providerTypeContext;
    }

    public function liveStats(Request $request): JsonResponse
    {
        $this->providerTypeContext->resolveFromRequest($request);
        $provider = $this->providerTypeContext->getProvider();
        if (!$provider) {
            return response()->json(['message' => 'No provider associated with your account'], 403);
        }

        $providerTypeContext = $this->providerTypeContext->toArray();

        // Process auto-approvals during polling (idempotent, safe to call frequently)
        $autoApprovalResult = $this->bookingService->processAutoApprovals($provider->id);

        $location = $request->attributes->get('location');
        abort_if($location && $location->provider_id !== $provider->id, 403);
        $cacheKey = "dashboard_stats_{$provider->id}_".($location?->id ?? 'all');
        $today = Carbon::now(app(\App\Services\TimezoneResolverService::class)->resolveBusinessTimezoneForContext($provider,$location))->toDateString();

        // Try to get from cache first (reduced to 30s for live polling)
        $stats = Cache::get($cacheKey);

        // If cache doesn't exist or is from a different day, recalculate
        if (!$stats || ($stats['date'] !== $today)) {
            // Get canonical operational facts
            $operationalFacts = $this->operationalAnalyticsService->getOperationalFacts($provider,$location);
            
            // Get canonical financial facts for today
            $financialFacts = $this->financeAnalyticsService->getTodayMetrics($provider,$location);

            $stats = [
                'date' => $today,
                'new_bookings_today' => $operationalFacts['today']['new_bookings_today'],
                'payments_today' => $operationalFacts['today']['payments_today'],
                'awaiting_approval' => $operationalFacts['today']['awaiting_approval'],
                'customers_waiting' => $operationalFacts['today']['customers_waiting'],
                'revenue_today' => $financialFacts['today_net_revenue'], // Canonical from Ledger
            ];

            // Cache for 30 seconds (matches frontend polling frequency)
            Cache::put($cacheKey, $stats, 30);
        }

        // Include auto-approval stats in response for transparency
        $stats['auto_approvals'] = $autoApprovalResult;

        // Include provider type context (additive, preserves existing fields)
        $stats['provider_type'] = $providerTypeContext;

        return response()->json($stats);
    }

    /**
     * Invalidate dashboard stats cache (call this when events occur)
     */
    public function invalidateStatsCache(string $salonId): void
    {
        Cache::forget("dashboard_stats_{$salonId}");
    }
}
