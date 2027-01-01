<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\WebsiteConfiguration;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WebsiteConfigurationController extends Controller
{
    public function publicWebsite(string $slug, \App\Services\WebsiteConfigurationResolver $resolver): JsonResponse
    {
        $provider = \App\Models\Provider::active()->where('slug', $slug)->firstOrFail();
        $site = $resolver->resolve($provider);
        $brand = $site['brand'];
        $family = config('experience_families.' . ($site['theme']['family'] ?? 'luxury_noir'), config('experience_families.luxury_noir'));
        $themeColors = $family['default_colors'] ?? [];
        $locations = \App\Models\Location::query()->where('provider_id', $provider->id)
            ->where('is_active', true)->where('accepting_online_bookings', true)
            ->orderByDesc('is_primary')->orderBy('name')
            ->get(['id', 'name', 'slug', 'address', 'city', 'phone', 'email', 'timezone', 'is_primary']);
        $site['provider'] = array_replace($site['salon'], [
            'id' => $provider->id,
            'name' => $provider->display_name,
            'display_name' => $provider->display_name,
            'slug' => $provider->slug,
            'category_slug' => $provider->businessCategory?->slug,
            'business_category' => $provider->businessCategory?->only(['slug', 'name', 'default_specialist_label', 'default_appointment_label']),
            'logo_url' => $site['salon']['logo'],
            'timezone' => $provider->timezone,
            'primary_location_id' => $locations->firstWhere('is_primary', true)?->id ?? $locations->first()?->id,
            'locations' => $locations,
            'opening_hours' => \App\Models\ProviderSchedule::query()->where('provider_id', $provider->id)
                ->where('effective_date', '<=', now()->toDateString())
                ->where(fn ($query) => $query->whereNull('expires_date')->orWhere('expires_date', '>=', now()->toDateString()))
                ->orderByDesc('effective_date')->get()->unique('day_of_week')->values()
                ->map(fn ($schedule) => ['day_of_week' => $schedule->day_of_week, 'open' => $schedule->is_closed ? null : $schedule->open_time, 'close' => $schedule->is_closed ? null : $schedule->close_time, 'is_closed' => (bool) $schedule->is_closed]),
        ]);
        unset($site['salon']);
        $site['colors'] = [
            'primary' => $brand['primary_color'],
            'secondary' => $brand['secondary_color'],
            'accent' => $brand['accent_color'],
            'background' => $themeColors['background'] ?? null,
            'surface' => $themeColors['surface'] ?? null,
        ];
        return response()->json($site);
    }

    /**
     * Get website configuration for a salon or provider
     */
    public function show(Request $request, string $type, string $id): JsonResponse
    {
        $config = WebsiteConfiguration::where('configurable_type', $type)
            ->where('configurable_id', $id)
            ->where('is_active', true)
            ->first();

        if (!$config) {
            // Return default configuration
            return response()->json([
                'enabled_sections' => ['hero', 'services', 'team', 'contact'],
                'section_order' => ['hero', 'services', 'team', 'contact'],
                'theme' => 'luxury_noir',
                'custom_colors' => null,
                'custom_fonts' => null,
                'theme_config' => WebsiteConfiguration::getAvailableThemes()['luxury_noir'] ?? [],
            ]);
        }

        return response()->json([
            'enabled_sections' => $config->enabled_sections,
            'section_order' => $config->section_order,
            'theme' => $config->theme,
            'custom_colors' => $config->custom_colors,
            'custom_fonts' => $config->custom_fonts,
            'theme_config' => $config->getThemeConfig(),
            'final_colors' => $config->getFinalColors(),
        ]);
    }

    /**
     * Update website configuration
     */
    public function update(Request $request, string $type, string $id): JsonResponse
    {
        $request->validate([
            'enabled_sections' => 'array',
            'enabled_sections.*' => 'string|in:hero,services,team,gallery,testimonials,products,faqs,contact,book_now,careers',
            'section_order' => 'array',
            'section_order.*' => 'string|in:hero,services,team,gallery,testimonials,products,faqs,contact,book_now,careers',
            'theme' => 'string|in:luxury_noir,minimal_studio,modern_glass,urban_edge,natural_spa,classic_beauty',
            'custom_colors' => 'nullable|array',
            'custom_fonts' => 'nullable|array',
        ]);

        // CE-2: custom colors/fonts are the Premium custom-branding capability.
        // Standard theme and section edits stay available to every plan.
        if ($request->filled('custom_colors') || $request->filled('custom_fonts')) {
            $provider = $request->user()?->currentProvider();

            if ($provider && !app(\App\Services\CapabilityResolver::class)->allows($provider->id, 'BRANDING_CUSTOM')) {
                return response()->json([
                    'message'       => 'This feature requires a Premium subscription.',
                    'capability'    => 'BRANDING_CUSTOM',
                    'required_plan' => 'Premium',
                    'upgrade_info'  => 'Upgrade your plan from the Organization Console to unlock this feature.',
                ], 403);
            }
        }

        $config = WebsiteConfiguration::updateOrCreate(
            [
                'configurable_type' => $type,
                'configurable_id' => $id,
            ],
            [
                'enabled_sections' => $request->input('enabled_sections', ['hero', 'services', 'team', 'contact']),
                'section_order' => $request->input('section_order', ['hero', 'services', 'team', 'contact']),
                'theme' => $request->input('theme', 'luxury_noir'),
                'custom_colors' => $request->input('custom_colors'),
                'custom_fonts' => $request->input('custom_fonts'),
                'is_active' => true,
            ]
        );

        return response()->json([
            'enabled_sections' => $config->enabled_sections,
            'section_order' => $config->section_order,
            'theme' => $config->theme,
            'custom_colors' => $config->custom_colors,
            'custom_fonts' => $config->custom_fonts,
            'theme_config' => $config->getThemeConfig(),
            'final_colors' => $config->getFinalColors(),
        ]);
    }

    /**
     * Reset to default configuration
     */
    public function reset(Request $request, string $type, string $id): JsonResponse
    {
        WebsiteConfiguration::where('configurable_type', $type)
            ->where('configurable_id', $id)
            ->delete();

        return response()->json([
            'message' => 'Configuration reset to defaults',
            'default_config' => [
                'enabled_sections' => ['hero', 'services', 'team', 'contact'],
                'section_order' => ['hero', 'services', 'team', 'contact'],
                'theme' => 'luxury_noir',
            ],
        ]);
    }
}
