<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\{Invitation, ProviderUser, SpecialistNote, Transaction};
use App\Services\{OperationalDashboardService, ProviderUserAuthorityService, TimezoneResolverService};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class ClientDirectoryController extends Controller
{
    public function __invoke(Request $request, ProviderUserAuthorityService $authority, ?string $customer = null)
    {
        $provider = $request->attributes->get('provider');
        $location = $request->attributes->get('location');
        abort_unless($provider && $request->user(), 403);
        $member = ProviderUser::where('provider_id', $provider->id)->where('user_id', $request->user()->id)->firstOrFail();
        abort_unless($authority->canPerformAction($member, 'view_bookings')
            && $authority->validateLocationScope($provider->id, $location?->id), 403);
        $unknown = $request->query('scope') === 'unassigned';
        abort_if($unknown && $location, 403);
        $scope = fn ($q) => $q->where('bookings.provider_id', $provider->id)
            ->when($location, fn ($q) => $q->where('bookings.location_id', $location->id))
            ->when($unknown, fn ($q) => $q->whereNull('bookings.location_id'));
        $invite = Gate::allows('create', Invitation::class) && $request->user()->currentProvider()?->id === $provider->id;
        if ($customer === null) {
            // Start with the pivot, including people with no visits. Each filter counts unique people.
            $people = $provider->customers()->select('customers.id', 'name', 'phone', 'email', 'is_guest')
                ->when($location || $unknown, fn ($q) => $q->whereHas('bookings', $scope))
                ->withExists('portalAccount')
                ->withCount(['bookings as completed' => fn ($q) => $scope($q)->where('status', 'completed')])
                ->withMax(['bookings as last_visit' => fn ($q) => $scope($q)->where('status', 'completed')], 'date')
                ->orderBy('name')->get();
            $pending = $invite ? Invitation::where('provider_id', $provider->id)->where('role', 'customer')
                ->where('status', 'pending')->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                ->whereIn('target_id', $people->modelKeys())->pluck('target_id')->flip() : collect();
            return response()->json([
                'wide' => $member->isProviderWide(), 'invite' => $invite,
                'clients' => $people->map(fn ($c) => [
                    ...$c->only(['id', 'name', 'phone', 'email', 'last_visit', 'completed', 'is_guest']),
                    'since' => $c->pivot->joined_at ?? $c->pivot->created_at,
                    'portal' => $c->portal_account_exists ? 'Connected' : (isset($pending[$c->id]) ? 'Invited' : 'Not connected'),
                    'editable' => Gate::allows('update', $c) && !$c->is_guest,
                ]),
            ]);
        }
        // Resolve after tenant middleware, using the same relationship as the directory.
        abort_unless(\Illuminate\Support\Str::isUuid($customer), 404);
        $customer = $provider->customers()->where('customers.id', $customer)->first();
        abort_unless($customer, 403);
        Gate::forUser($request->user())->authorize('view', $customer);
        $appointments = $scope($customer->bookings())->with(['service', 'specialist', 'staff', 'location'])
            ->orderByDesc('date')->orderByDesc('time')->get();
        abort_if(($location || $unknown) && $appointments->isEmpty(), 404);
        $zone = app(TimezoneResolverService::class)->resolveBusinessTimezoneForContext($provider, $location);
        $history = $appointments->map(function ($item) use ($provider, $zone) {
            $local = $item->location?->provider_id === $provider->id ? $item->location : null;
            $date = $item->date?->toDateString();
            $time = substr($item->time ?? '', 0, 5);
            $timezone = $local?->timezone ?: $zone;
            return [
                'id' => $item->id, 'date' => $date, 'time' => $time, 'zone' => $timezone,
                'start' => $date && $time ? \Carbon\CarbonImmutable::parse("$date $time", $timezone)->toIso8601String() : null,
                'status' => $item->status, 'location' => $local?->name,
                'service' => $item->service?->provider_id === $provider->id ? $item->service->name : null,
                'staff' => $item->specialist?->name ?? $item->staff?->display_name,
            ];
        });
        $finance = null;
        if ($authority->canPerformAction($member, 'manage_settings')) {
            $payments = Transaction::where('provider_id', $provider->id)->where('status', 'completed')
                ->whereIn('type', ['payment', 'refund'])->atLocation($location?->id)
                ->where(fn ($q) => $q->whereNull('customer_id')->orWhere('customer_id', $customer->id))
                ->where(function ($q) use ($appointments, $customer, $unknown) {
                    $q->whereIn('booking_id', $appointments->modelKeys());
                    if (!$unknown) {
                        $q->orWhere(fn ($sale) => $sale->whereNull('booking_id')->where('customer_id', $customer->id));
                    }
                })->latest('paid_at')->get();
            $due = $appointments->filter(fn ($b) => $b->date && $b->date->toDateString() <= now($zone)->toDateString()
                && !in_array($b->status, ['cancelled','canceled','rejected','expired','no_show']));
            $currencies = $payments->pluck('currency')->merge($due->map(fn ($b) => $b->payment_snapshot['currency'] ?? null))->unique();
            $currency = $currencies->count() === 1 ? $currencies->first() : null;
            $byBooking = $payments->groupBy('booking_id');
            foreach ($due as $booking) {
                $booking->setRelation('transactions', $byBooking->get($booking->id, collect()));
            }
            $finance = [
                'currency' => $currency,
                'balance' => $currency && $due->isNotEmpty() ? app(OperationalDashboardService::class)->outstanding($due) : null,
                'transactions' => $payments->map->only(['id','type','currency','gross_amount','paid_at']),
            ];
        }
        // Only shared notes attributable to a booking in this relationship.
        $notes = SpecialistNote::where('provider_id', $provider->id)->where('customer_id', $customer->id)->where('is_private', false)
            ->when($location || $unknown, fn ($q) => $q->whereIn('booking_id', $appointments->modelKeys()))->with('specialist')->latest()->get()
            ->map(fn ($note) => [...$note->only(['id','note','note_type','created_at','customer_visible']), 'author' => $note->specialist?->name]);
        return response()->json(compact('history', 'finance', 'notes'));
    }
}
