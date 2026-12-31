<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Booking;
use App\Models\Location;
use App\Models\Staff;
use App\Services\EmployeeWorkScope;
use App\Services\ProviderUserAuthorityService;
use Carbon\Carbon;

class PulseController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();

        // Use provider_id + location_id injected by ResolvePortalContext middleware
        $providerId = $request->attributes->get('provider_id');
        $locationId  = $request->attributes->get('location_id');

        // Fallback to query params (for direct testing)
        if (!$providerId) {
            $providerId = $request->query('provider_id');
        }

        if (!$providerId) {
            $provider = $user->currentProvider();
            if (!$provider) {
                return response()->json(['error' => 'No provider associated with user'], 400);
            }
            $providerId = $provider->id;
        }

        // Resolve locationId from primary location if not set
        if (!$locationId) {
            $locationId = \App\Models\Location::where('provider_id', $providerId)
                ->where('is_primary', true)
                ->value('id');
        }

        if (!$locationId) {
            return response()->json(['error' => 'No location found for provider'], 404);
        }

        abort_unless(app(ProviderUserAuthorityService::class)->userCanPerformAction(
            (string) $providerId, $user?->id, 'operate_floor', (string) $locationId,
        ), 403);

        $employeeScope = EmployeeWorkScope::forProvider((string) $providerId, $user?->id);

        $today = Carbon::today();
        $currentTime = Carbon::now();

        // 1. Fetch Staff (Stations/Chairs)
        $staffMembers = Staff::where('provider_id', $providerId)
            ->where('location_id', $locationId)
            ->get();
        if ($employeeScope->isOrdinaryEmployee()) {
            $staffMembers = $staffMembers->where('id', $employeeScope->ownStaffId())->values();
        }

        // 2. Fetch Today's Bookings (with persisted service-session state)
        $bookings = Booking::with(['customer', 'service', 'staff', 'bookingServices'])
            ->where('location_id', $locationId)
            ->whereDate('date', $today)
            ->orderBy('time', 'asc');
        $employeeScope->applyToBookingsQuery($bookings);
        $bookings = $bookings->get();

        // 3. Process Stations & Active Sessions
        $stations = [];
        $busyCount = 0;
        $totalChairs = count($staffMembers);

        $nextUp = null;
        $activeAppointments = [];
        $notifications = [];
        $appointmentsRemaining = 0;

        // Active execution is determined ONLY from persisted service-session
        // state (booking_service.session_status = in_progress), never inferred
        // from an appointment's scheduled time window.
        $activeSessionFor = function ($booking) {
            if (!$booking->relationLoaded('bookingServices')) {
                $booking->load('bookingServices');
            }
            return $booking->bookingServices->firstWhere('session_status', 'in_progress');
        };

        foreach ($staffMembers as $index => $staff) {
            $chairNum = $index + 1;
            
            // Find current and upcoming bookings for this staff
            $staffBookings = $bookings->where('staff_id', $staff->id)->values();
            
            $currentBooking = null;
            $currentSession = null;
            foreach ($staffBookings as $b) {
                if (in_array($b->status, ['cancelled', 'completed'])) {
                    continue;
                }
                $session = $activeSessionFor($b);
                if ($session) {
                    $currentBooking = $b;
                    $currentSession = $session;
                    break;
                }
            }

            if ($currentBooking) {
                $busyCount++;
                $duration = $currentBooking->service ? $currentBooking->service->duration : 30;
                if ($currentSession && $currentSession->started_at) {
                    $expectedEnd = Carbon::parse($currentSession->started_at)->addMinutes($duration);
                    $minutesRemaining = max(0, $currentTime->diffInMinutes($expectedEnd, false));
                } else {
                    $startTime = Carbon::parse($today->toDateString() . ' ' . $currentBooking->time);
                    $endTime = $startTime->copy()->addMinutes($duration);
                    $minutesRemaining = max(0, $currentTime->diffInMinutes($endTime, false));
                }

                $activeAppointments[] = $currentBooking;

                $stations[] = [
                    'chair' => "Chair $chairNum",
                    'staff_name' => $staff->name,
                    'status' => 'Busy',
                    'service_name' => $currentBooking->service ? $currentBooking->service->name : 'Unknown',
                    'customer_name' => $currentBooking->customer ? $currentBooking->customer->name : 'Guest',
                    'minutes_remaining' => ceil($minutesRemaining),
                ];
            } else {
                $stations[] = [
                    'chair' => "Chair $chairNum",
                    'staff_name' => $staff->name,
                    'status' => 'Available',
                ];
            }
        }

        // 4. Calculate Next Up & Appointments Remaining & Timeline
        $timeline = [];
        foreach ($bookings as $b) {
            $startTime = Carbon::parse($today->toDateString() . ' ' . $b->time);
            $duration = $b->service ? $b->service->duration : 30;
            $endTime = $startTime->copy()->addMinutes($duration);

            // Appointments remaining
            if ($startTime->isAfter($currentTime) && $b->status !== 'cancelled') {
                $appointmentsRemaining++;
                
                if (!$nextUp) {
                    $nextUp = [
                        'time' => Carbon::parse($b->time)->format('H:i'),
                        'customer_name' => $b->customer ? $b->customer->name : 'Guest',
                        'service_name' => $b->service ? $b->service->name : 'Unknown',
                        'staff_name' => $b->staff ? $b->staff->name : 'Unassigned',
                        'minutes_until' => ceil($currentTime->diffInMinutes($startTime, false)),
                        'start_time_iso' => $startTime->toIso8601String(),
                    ];
                }
            }

            // Timeline status — execution status from persisted session state
            $timelineStatus = 'waiting';
            $activeSession = $activeSessionFor($b);
            if ($b->status === 'completed') {
                $timelineStatus = 'completed';
            } elseif ($b->status === 'cancelled') {
                $timelineStatus = 'cancelled';
            } elseif ($activeSession) {
                $timelineStatus = 'in_progress';
            } elseif ($b->bookingServices->isEmpty() && $b->status === 'in_progress') {
                // Legacy rows without service-session state: trust persisted status.
                $timelineStatus = 'in_progress';
            } elseif (ceil($currentTime->diffInMinutes($startTime, false)) <= 15 && $startTime->isAfter($currentTime)) {
                $timelineStatus = 'checking_in';
            }

            $timeline[] = [
                'time' => Carbon::parse($b->time)->format('H:i'),
                'customer_name' => $b->customer ? $b->customer->name : 'Guest',
                'staff_name' => $b->staff ? $b->staff->name : 'Unassigned',
                'status' => $timelineStatus,
            ];
        }

        // 5. Generate Notifications from persisted execution timestamps
        foreach ($bookings as $b) {
            $customerName = $b->customer ? $b->customer->name : 'Guest';
            $staffName = $b->staff ? $b->staff->name : 'Unassigned';
            $serviceName = $b->service ? $b->service->name : 'Service';

            // Completed: use genuine actual_end_at when present
            $finishedSessions = $b->bookingServices->filter(fn ($s) => $s->actual_end_at);
            $completedAt = $finishedSessions->sortByDesc('actual_end_at')->first()?->actual_end_at;
            if ($b->status === 'completed' && $completedAt && $currentTime->diffInMinutes($completedAt) < 30) {
                $notifications[] = [
                    'id' => 'comp_' . $b->id,
                    'type' => 'success',
                    'message' => "$staffName completed $serviceName for $customerName.",
                    'time' => Carbon::parse($completedAt)->format('H:i'),
                    'timestamp' => Carbon::parse($completedAt)->timestamp
                ];
            }

            // Late arrival (scheduled window only; unaffected)
            $startTime = Carbon::parse($today->toDateString() . ' ' . $b->time);
            if ($b->status === 'pending' && $currentTime->isAfter($startTime) && $currentTime->diffInMinutes($startTime) > 5) {
                $minsLate = ceil($currentTime->diffInMinutes($startTime));
                $notifications[] = [
                    'id' => 'late_' . $b->id,
                    'type' => 'warning',
                    'message' => "$customerName is $minsLate minutes late for $serviceName.",
                    'time' => $currentTime->format('H:i'),
                    'timestamp' => $currentTime->timestamp
                ];
            }

            // Recently started: genuine started_at from persisted session state
            $startedAt = $b->bookingServices
                ->filter(fn ($s) => $s->started_at)
                ->sortBy('started_at')
                ->first()?->started_at;
            if ($startedAt && $currentTime->diffInMinutes($startedAt) < 15) {
                $notifications[] = [
                    'id' => 'start_' . $b->id,
                    'type' => 'info',
                    'message' => "$staffName began $serviceName with $customerName.",
                    'time' => Carbon::parse($startedAt)->format('H:i'),
                    'timestamp' => Carbon::parse($startedAt)->timestamp
                ];
            }
        }

        // Sort notifications by timestamp descending
        usort($notifications, function($a, $b) {
            return $b['timestamp'] <=> $a['timestamp'];
        });

        // Take top 4 recent notifications
        $notifications = array_slice($notifications, 0, 4);

        if (count($notifications) === 0) {
             // Fallback default notification if empty
             $notifications[] = [
                 'id' => 'sys_1',
                 'type' => 'success',
                 'message' => 'System online. Ready for the day.',
                 'time' => $currentTime->format('H:i'),
                 'timestamp' => $currentTime->timestamp
             ];
        }


        // 6. Contextual Atmosphere
        $capacityPct = $totalChairs > 0 ? round(($busyCount / $totalChairs) * 100) : 0;
        $contextLabel = 'Quiet';
        if ($capacityPct >= 80) $contextLabel = 'Peak Time';
        elseif ($capacityPct >= 50) $contextLabel = 'Steady Flow';
        elseif ($capacityPct > 0) $contextLabel = 'Quiet Morning';
        elseif ($appointmentsRemaining > 0) $contextLabel = 'Preparing';
        else $contextLabel = 'Closed / Empty';


        return response()->json([
            'time' => $currentTime->toIso8601String(),
            'capacity' => [
                'busy' => $busyCount,
                'total' => $totalChairs,
                'percentage' => $capacityPct,
                'label' => $contextLabel
            ],
            'stations' => $stations,
            'nextAppointment' => $nextUp,
            'appointmentsRemaining' => $appointmentsRemaining,
            'timeline' => $timeline,
            'notifications' => $notifications,
            'totalBookingsToday' => count($bookings),
        ]);
    }
}
