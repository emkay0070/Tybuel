<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\PlatformAdminAssignment;
use App\Models\User;
use App\Services\PlatformAdministrationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Accepts a platform administrator invitation.
 *
 * Deliberately sits in the ordinary authenticated group, NOT behind
 * `platform.role`: an invitee holds no platform authority until they accept,
 * and accepting is what activates it (still subject to a verified email).
 *
 * The endpoint only ever operates on the caller's own assignment — an
 * invitation token belonging to somebody else resolves to 404.
 */
class PlatformAdministratorInvitationController extends Controller
{
    public function __construct(private PlatformAdministrationService $administration) {}

    public function accept(Request $request): JsonResponse
    {
        $user = $request->user();

        if (!$user instanceof User) {
            return response()->json([
                'message' => 'Forbidden: Only a TYBUEL user account can accept a platform invitation.',
            ], 403);
        }

        $validated = $request->validate([
            'token' => 'required|string|min:20|max:128',
        ]);

        return response()->json($this->administration->accept($validated['token'], $user));
    }

    /**
     * The caller's own pending invitation, if any. Never reveals whether an
     * arbitrary token exists for another identity.
     */
    public function pending(Request $request): JsonResponse
    {
        $user = $request->user();

        if (!$user instanceof User) {
            return response()->json(['data' => null]);
        }

        $assignment = PlatformAdminAssignment::query()
            ->where('user_id', $user->id)
            ->where('status', PlatformAdminAssignment::STATUS_INVITED)
            ->orderByDesc('created_at')
            ->first();

        return response()->json([
            'data' => $assignment ? [
                'role'            => $assignment->role,
                'invited_at'      => $assignment->invited_at?->toIso8601String(),
                'email_verified'  => (bool) $user->hasVerifiedEmail(),
                'requires_verification' => !$user->hasVerifiedEmail(),
            ] : null,
        ]);
    }
}
