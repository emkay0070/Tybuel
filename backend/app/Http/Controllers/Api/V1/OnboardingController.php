<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\OnboardingService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class OnboardingController extends Controller
{
    public function __construct(
        private OnboardingService $onboardingService
    ) {}

    /**
     * Get current onboarding session data
     */
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        $session = $user->onboardingSession;
        
        // Auto-create session if not exists
        if (!$session) {
            $session = \App\Models\OnboardingSession::create([
                'user_id' => $user->id,
                'current_step' => 'welcome',
                'draft_data' => [],
            ]);
        }

        // Determine onboarding status from actual data
        $provider = $user->currentProvider();
        $salonCreated = $provider !== null;
        
        $teamAdded = false;
        $servicesAdded = false;
        $walletConfigured = false;
        $firstBookingCreated = false;
        
        if ($provider) {
            // Team added: check for ELIGIBLE SpecialistAssignments (canonical employment authority)
            $teamAdded = \App\Models\SpecialistAssignment::where('provider_id', $provider->id)
                ->eligible()
                ->count() > 0;
            $servicesAdded = $provider->services()->count() > 0;
            $walletConfigured = \App\Models\PaymentMethod::where('provider_id', $provider->id)->count() > 0;
            $firstBookingCreated = $provider->bookings()->count() > 0;
        }

        return response()->json([
            'current_step' => $session->current_step,
            'current_scene' => $session->current_scene,
            'draft_data' => $session->draft_data,
            'completed' => $session->completed,
            'salon_created' => $salonCreated,
            'team_added' => $teamAdded,
            'services_added' => $servicesAdded,
            'wallet_configured' => $walletConfigured,
            'first_booking_created' => $firstBookingCreated,
            'completed_steps' => $session->draft_data ? array_keys($session->draft_data) : [],
        ]);
    }

    /**
     * Persist the canonical scene the wizard is currently on (resume cursor).
     *
     * Kept separate from draft saving so a navigation change can never
     * overwrite draft_data for the scene's legacy step.
     */
    public function scene(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'scene' => 'required|string|in:' . implode(',', config('onboarding.scenes', [])),
        ]);

        $user = $request->user();
        $session = $user->onboardingSession;

        if (!$session) {
            $session = \App\Models\OnboardingSession::create([
                'user_id' => $user->id,
                'current_step' => 'welcome',
                'draft_data' => [],
            ]);
        }

        if ($session->completed) {
            return response()->json([
                'message' => 'Onboarding already completed',
            ], 400);
        }

        $session->setScene($validated['scene']);

        return response()->json([
            'message' => 'Scene saved successfully',
            'current_scene' => $session->current_scene,
        ]);
    }

    /**
     * Save draft data for a specific onboarding step
     */
    public function updateDraft(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'step' => 'required|string|in:salon,business,team,services,wallet,membership',
            'data' => 'present|array',
        ]);

        $user = $request->user();
        $session = $user->onboardingSession;

        if (!$session) {
            $session = \App\Models\OnboardingSession::create([
                'user_id' => $user->id,
                'current_step' => 'welcome',
                'draft_data' => [],
            ]);
        }

        if ($session->completed) {
            return response()->json([
                'message' => 'Onboarding already completed',
            ], 400);
        }

        // Update user status if starting onboarding
        if ($user->status === 'email_verified') {
            $user->update(['status' => 'onboarding_started']);
        }

        $session->updateDraft($validated['step'], $validated['data']);

        return response()->json([
            'message' => 'Draft saved successfully',
            'current_step' => $session->current_step,
            'draft_data' => $session->draft_data,
        ]);
    }

    /**
     * Complete onboarding and create salon
     */
    public function complete(Request $request): JsonResponse
    {
        $user = $request->user();
        $session = $user->onboardingSession;

        if (!$session) {
            return response()->json([
                'message' => 'No onboarding session found',
            ], 404);
        }

        if ($session->completed) {
            return response()->json([
                'message' => 'Onboarding already completed',
            ], 400);
        }

        try {
            $salon = $this->onboardingService->complete($user, $session->draft_data);

            return response()->json([
                'message' => 'Onboarding completed successfully',
                'salon' => $salon,
                // Authoritative workspace handoff: never derived from a
                // client-held (possibly empty or stale) draft slug.
                'slug' => $salon->slug,
                'user' => $user->fresh()->load('providers'),
            ], 201);
        } catch (\Illuminate\Validation\ValidationException $e) {
            // Contract violations (e.g. missing primary-location details) are
            // 422s, not server errors. Re-thrown so Laravel renders them.
            throw $e;
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::error('Onboarding complete error: ' . $e->getMessage());
            \Illuminate\Support\Facades\Log::error($e->getTraceAsString());
            return response()->json([
                'message' => 'Failed to complete onboarding',
                'error' => $e->getMessage(),
            ], 500);
        }
    }
}
