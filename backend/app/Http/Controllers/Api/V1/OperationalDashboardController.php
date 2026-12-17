<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ProviderUser;
use App\Services\OperationalDashboardService;
use App\Services\ProviderUserAuthorityService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OperationalDashboardController extends Controller
{
    public function __invoke(Request $request, OperationalDashboardService $dashboard): JsonResponse
    {
        $provider = $request->attributes->get('provider');
        abort_unless($provider && $request->user(), 403);
        $membership = ProviderUser::where('provider_id', $provider->id)->where('user_id', $request->user()->id)->first();
        // The owner/manager dashboard is administrative; no subscription analytics are exposed here.
        abort_unless($membership && app(ProviderUserAuthorityService::class)->canPerformAction($membership, 'manage_settings'), 403);
        return response()->json($dashboard->summarize($provider, $request->attributes->get('location')));
    }
}
