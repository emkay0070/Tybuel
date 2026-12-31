<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Notification;
use App\Models\Customer;
use App\Models\PortalAccount;
use App\Models\Staff;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class NotificationController extends Controller
{
    private function applyPersonalDeliveryPreferences($query, $user): void
    {
        $preferences = $user->notification_preferences ?? [];
        $muted = [];
        if (($preferences['in_app_bookings'] ?? true) === false) $muted[] = 'booking';
        if (($preferences['in_app_service_updates'] ?? true) === false) $muted[] = 'flow_delay';
        if ($muted) {
            $query->where(function ($visible) use ($muted) {
                $visible->whereNull('category')->orWhereNotIn('category', $muted);
            });
        }
    }

    /**
     * Classify the authenticated principal for notification scoping.
     *
     * Sanctum resolves a bearer token to the model that owns it regardless of
     * which guard is asked, so a portal token can surface as the default-guard
     * user too. Classify by model type so portal accounts are always scoped by
     * their linked customer, never by users.id (a bigint column).
     *
     * @return array{0: mixed, 1: mixed}
     */
    private function classifyPrincipal($user, $customer): array
    {
        if ($customer instanceof PortalAccount) {
            return [null, $customer];
        }
        if ($user instanceof PortalAccount) {
            return [null, $user];
        }
        return [$user, $customer];
    }

    public function index(Request $request): JsonResponse
    {
        $specialistAccount = auth('specialist')->user();
        if ($specialistAccount) {
            $query = Notification::query();
            if (\Illuminate\Support\Facades\Schema::hasColumn('notifications', 'specialist_id')) {
                $query->where('specialist_id', $specialistAccount->specialist_id);
            } else {
                $query->whereJsonContains('data->audience_specialist_id', $specialistAccount->specialist_id);
            }
            $query->orderByDesc('created_at');
            $unread = clone $query;
            return response()->json([
                'notifications' => $query->paginate(20),
                'unread_count' => $unread->whereNull('read_at')->count(),
            ]);
        }
        [$user, $customer] = $this->classifyPrincipal(auth()->user(), auth()->guard('portal')->user());

        $query = Notification::query();

        // Filter by authenticated user type and provider context
        if ($user) {
            // Salon owner/staff - enforce provider isolation
            $provider = method_exists($user, 'currentProvider') ? $user->currentProvider() : null;
            if ($provider) {
                $query->where('provider_id', $provider->id);
            }
            $query->where('user_id', $user->id);
            $this->applyPersonalDeliveryPreferences($query, $user);
        } elseif ($customer) {
            // Customer portal - filter by customer only.
            // The portal guard returns a PortalAccount; notifications are keyed
            // by the linked customer id, not the portal account id.
            $query->where('customer_id', $customer->customer_id ?? $customer->id);
        }

        $query->orderBy('created_at', 'desc');

        $notifications = $query->paginate(20);

        // Calculate unread count based on user type
        $unreadQuery = Notification::query();
        if ($user) {
            $provider = method_exists($user, 'currentProvider') ? $user->currentProvider() : null;
            if ($provider) {
                $unreadQuery->where('provider_id', $provider->id);
            }
            $unreadQuery->where('user_id', $user->id);
            $this->applyPersonalDeliveryPreferences($unreadQuery, $user);
        } elseif ($customer) {
            $unreadQuery->where('customer_id', $customer->customer_id ?? $customer->id);
        }
        $unreadCount = $unreadQuery->whereNull('read_at')->count();

        return response()->json([
            'notifications' => $notifications,
            'unread_count' => $unreadCount,
        ]);
    }

    public function markAsRead(string $id): JsonResponse
    {
        $notification = Notification::findOrFail($id);

        $specialistAccount = auth('specialist')->user();
        if ($specialistAccount) {
            $audience = \Illuminate\Support\Facades\Schema::hasColumn('notifications', 'specialist_id')
                ? $notification->specialist_id
                : ($notification->data['audience_specialist_id'] ?? null);
            abort_unless((string) $audience === (string) $specialistAccount->specialist_id, 403);
            $notification->markAsRead();
            return response()->json(['message' => 'Notification marked as read']);
        }

        [$user, $customer] = $this->classifyPrincipal(auth()->user(), auth()->guard('portal')->user());
        
        // Check authorization based on user type and provider context
        $isAuthorized = false;
        if ($user) {
            $provider = method_exists($user, 'currentProvider') ? $user->currentProvider() : null;
            if ($provider && $notification->provider_id === $provider->id && $notification->user_id === $user->id) {
                $isAuthorized = true;
            }
        } elseif ($customer && $notification->customer_id === ($customer->customer_id ?? $customer->id)) {
            $isAuthorized = true;
        }
        
        if (!$isAuthorized) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $notification->markAsRead();

        return response()->json(['message' => 'Notification marked as read']);
    }

    public function markAllAsRead(): JsonResponse
    {
        $specialistAccount = auth('specialist')->user();
        if ($specialistAccount) {
            $query = Notification::query();
            if (\Illuminate\Support\Facades\Schema::hasColumn('notifications', 'specialist_id')) $query->where('specialist_id', $specialistAccount->specialist_id);
            else $query->whereJsonContains('data->audience_specialist_id', $specialistAccount->specialist_id);
            $query->whereNull('read_at')->update(['read_at' => now()]);
            return response()->json(['message' => 'All notifications marked as read']);
        }
        [$user, $customer] = $this->classifyPrincipal(auth()->user(), auth()->guard('portal')->user());

        $query = Notification::query();
        
        if ($user) {
            $provider = method_exists($user, 'currentProvider') ? $user->currentProvider() : null;
            if ($provider) {
                $query->where('provider_id', $provider->id);
            }
            $query->where('user_id', $user->id);
        } elseif ($customer) {
            $query->where('customer_id', $customer->customer_id ?? $customer->id);
        }
        
        $query->whereNull('read_at')->update(['read_at' => now()]);

        return response()->json(['message' => 'All notifications marked as read']);
    }

    public function getPreferences(Request $request): JsonResponse
    {
        $user = auth()->user();
        if (!$user) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $preferences = array_merge(['in_app_bookings'=>true, 'in_app_service_updates'=>true], $user->notification_preferences ?? []);

        return response()->json(['preferences' => $preferences]);
    }

    public function updatePreferences(Request $request): JsonResponse
    {
        $user = auth()->user();
        if (!$user) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'in_app_bookings' => 'sometimes|boolean',
            'in_app_service_updates' => 'sometimes|boolean',
        ]);

        $preferences = array_merge(['in_app_bookings'=>true, 'in_app_service_updates'=>true], $user->notification_preferences ?? [], $validated);
        $user->forceFill(['notification_preferences' => $preferences])->saveOrFail();

        return response()->json(['message' => 'Preferences updated', 'preferences' => $preferences]);
    }
}
