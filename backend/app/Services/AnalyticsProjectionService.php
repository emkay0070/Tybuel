<?php

namespace App\Services;

use App\Models\Provider;
use App\Models\Location;
use App\Services\Finance\FinanceAnalyticsService;
use App\Services\OperationalAnalyticsService;
use App\Services\Intelligence\IntelligenceEngine;

/**
 * Analytics Projection Service
 * 
 * Composes canonical facts from Finance, Operations, and Intelligence domains
 * into a legacy-compatible response shape for /v1/analytics endpoint.
 * 
 * This is a PROJECTION LAYER - no calculations, only composition.
 */
class AnalyticsProjectionService
{
    protected FinanceAnalyticsService $financeAnalyticsService;
    protected OperationalAnalyticsService $operationalAnalyticsService;
    protected IntelligenceEngine $intelligenceEngine;

    public function __construct(
        FinanceAnalyticsService $financeAnalyticsService,
        OperationalAnalyticsService $operationalAnalyticsService,
        IntelligenceEngine $intelligenceEngine
    ) {
        $this->financeAnalyticsService = $financeAnalyticsService;
        $this->operationalAnalyticsService = $operationalAnalyticsService;
        $this->intelligenceEngine = $intelligenceEngine;
    }

    /**
     * Compose the legacy-compatible analytics response from canonical facts.
     * 
     * @param Provider $provider
     * @param Location|null $location
     * @return array Legacy-compatible response shape
     */
    public function compose(Provider $provider, ?Location $location = null): array
    {
        // Fetch canonical facts from each domain
        $financeMetrics = $this->financeAnalyticsService->report($provider,$location,attribution:true);
        $todayMetrics = $financeMetrics;
        $revenueTrend = $financeMetrics['revenue_trend'];
        $operationalFacts = $this->operationalAnalyticsService->getOperationalFacts($provider, $location);
        $intelligenceDto = $this->intelligenceEngine->generateFresh($provider, $location);

        // Compose legacy-compatible response
        return [
            'finance' => $financeMetrics,
            // Finance Facts
            'total_bookings' => $operationalFacts['total_bookings'],
            'total_revenue' => $financeMetrics['total_gross_revenue'], // backward compatibility
            'total_gross_revenue' => $financeMetrics['total_gross_revenue'],
            'total_net_revenue' => $financeMetrics['total_net_revenue'],
            'status_counts' => $operationalFacts['status_counts'],
            'today_bookings' => $operationalFacts['today']['new_bookings_today'],
            'today_revenue' => $todayMetrics['today_gross_revenue'], // backward compatibility
            'today_gross_revenue' => $todayMetrics['today_gross_revenue'],
            'today_net_revenue' => $todayMetrics['today_net_revenue'],
            'revenue_trend' => $revenueTrend,

            // Operational Facts (mapped to legacy shape)
            'service_stats' => $this->mapServiceStats($financeMetrics['attribution']['services']['items'] ?? []),
            'staff_stats' => $this->mapStaffStats($financeMetrics['attribution']['performers']['items'] ?? []),
            'weekly_bookings' => $operationalFacts['weekly_bookings'],

            // Intelligence Facts
            'insights' => $this->mapInsights($intelligenceDto['signals'] ?? []),
            'executive_summary' => $intelligenceDto['briefing']['narrative'] ?? '',
            
            // Note: basic_insights removed - duplicate of intelligence data
        ];
    }

    /**
     * Map FinanceAnalyticsService revenue_by_service to legacy service_stats shape.
     */
    private function mapServiceStats(array $revenueByService): array
    {
        return collect($revenueByService)->map(function ($item) {
            return [
                'service_id' => $item['id'],
                'service_name' => $item['name'],
                'count' => $item['sources'],
                'revenue' => $item['revenue'],
            ];
        })->values()->toArray();
    }

    /**
     * Map FinanceAnalyticsService revenue_by_specialist to legacy staff_stats shape.
     */
    private function mapStaffStats(array $revenueBySpecialist): array
    {
        return collect($revenueBySpecialist)->map(function ($item) {
            return [
                'staff_id' => $item['kind'] === 'staff' ? $item['id'] : null,
                'specialist_id' => $item['kind'] === 'specialist' ? $item['id'] : null,
                'kind' => $item['kind'],
                'staff_name' => $item['name'],
                'count' => $item['sources'],
                'revenue' => $item['revenue'],
            ];
        })->values()->toArray();
    }

    /**
     * Map IntelligenceEngine signals to legacy insights shape.
     */
    private function mapInsights(array $signals): array
    {
        return collect($signals)->map(function ($signal) {
            return [
                'title' => $signal['title'] ?? '',
                'description' => $signal['description'] ?? '',
                'type' => $signal['type'] ?? 'info',
                'action_text' => $signal['recommended_action'] ?? '',
                'is_predictive' => $signal['is_predictive'] ?? false,
            ];
        })->values()->toArray();
    }
}
