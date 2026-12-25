<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\BookingService;
use App\Models\ProviderUser;
use App\Models\Staff;
use App\Models\Transaction;
use App\Services\Records\RecordsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * BRX — Business Records Experience (read-only).
 *
 * A thin, authorization-first HTTP surface over {@see RecordsService}. This
 * controller introduces no new authoritative data: it exposes existing
 * bookings, service sessions, transactions, ledger entries and documents.
 *
 * Authorization is deliberately identical to the endpoints each record type
 * already lives behind (BookingController, TransactionController, the floor
 * session endpoints). Centralised retrieval must never broaden access, so the
 * same provider / location / own-staff predicates are applied here — the only
 * difference is that results are assembled into one shared record experience.
 *
 * Every endpoint is scoped to the tenant context resolved by middleware
 * (`organization.context`, `organization.db_context`, `provider.context`,
 * `location.context`). There is no cross-provider read path.
 */
class RecordsController extends Controller
{
    /**
     * Resolve the caller's authorized record scope from the middleware-
     * injected request attributes, plus the caller's workspace role.
     *
     * Mirrors BookingController's role model exactly:
     *   - owner / manager / receptionist  → workspace-wide within provider
     *   - any other (or unknown) role     → own assigned work only (fail closed)
     *
     * @return array{provider_id:string,location_id:?string,location_scope:string,own_only:bool,own_staff_id:?string}
     */
    private function scope(Request $request): array
    {
        $providerId = $request->attributes->get('provider_id')
            ?? auth()->user()?->currentProvider()?->id;

        abort_if($providerId === null, 403, 'Provider context not found.');

        $ownOnly = $this->isOrdinaryEmployee($providerId);

        return [
            'provider_id' => $providerId,
            'location_id' => $request->attributes->get('location_id'),
            'location_scope' => $request->attributes->get('location_scope', 'all'),
            'own_only' => $ownOnly,
            'own_staff_id' => $ownOnly ? $this->ownStaffId($providerId) : null,
        ];
    }

    /** True when the caller holds no workspace-wide operational role. */
    private function isOrdinaryEmployee(string $providerId): bool
    {
        $userId = auth()->id();
        if (!$userId) {
            return true;
        }

        $role = ProviderUser::where('user_id', $userId)
            ->where('provider_id', $providerId)
            ->value('role');

        return !in_array($role, ['owner', 'manager', 'receptionist'], true);
    }

    /** The caller's canonical Staff row for this provider, if linked. */
    private function ownStaffId(string $providerId): ?string
    {
        $userId = auth()->id();
        if (!$userId) {
            return null;
        }

        $staffId = Staff::where('provider_id', $providerId)
            ->where('user_id', $userId)
            ->value('id');

        return $staffId ? (string) $staffId : null;
    }

    /**
     * Normalise query-string filters into the shape {@see RecordsService}
     * expects. Nothing here is authoritative — the service re-applies scope.
     *
     * @return array<string,mixed>
     */
    private function filters(Request $request): array
    {
        return [
            'q' => $request->query('q') ?? $request->query('search'),
            'status' => $request->query('status'),
            'session_status' => $request->query('session_status'),
            'record_type' => $request->query('record_type'),
            'type_csv' => $request->query('txn_type') ?? $request->query('type'),
            'from' => $request->query('from'),
            'to' => $request->query('to'),
            'sort' => $request->query('sort'),
            'direction' => $request->query('direction'),
            'per_page' => $request->query('per_page'),
        ];
    }

    /** The single location the caller is currently scoped to, if any. */
    private function specificLocation(array $scope): ?string
    {
        if (($scope['location_scope'] ?? 'all') !== 'specific') {
            return null;
        }

        return $scope['location_id'] ?? null;
    }

    /**
     * Guard a single booking against the caller's scope:
     * provider match, location scope and — for ordinary employees — the
     * booking must be assigned to the caller's own staff row.
     */
    private function ensureBookingAccess(Booking $booking, array $scope): void
    {
        abort_unless((string) $booking->provider_id === (string) $scope['provider_id'], 404);

        $locationId = $this->specificLocation($scope);
        if ($locationId !== null && (string) $booking->location_id !== (string) $locationId) {
            abort(404);
        }

        if ($scope['own_only']) {
            abort_unless(
                $scope['own_staff_id'] !== null
                    && (string) $booking->staff_id === (string) $scope['own_staff_id'],
                404
            );
        }
    }

    /**
     * Unified "All records" feed across bookings, transactions and service
     * sessions. Server-side paginated, filtered and sorted.
     */
    public function index(Request $request, RecordsService $records): JsonResponse
    {
        $scope = $this->scope($request);

        return response()->json($records->unifiedFeed($scope, $this->filters($request)));
    }

    /** Paginated booking records (all lifecycle outcomes, incl. no-show). */
    public function bookings(Request $request, RecordsService $records): JsonResponse
    {
        $scope = $this->scope($request);

        return response()->json($records->bookingList($scope, $this->filters($request)));
    }

    /** Full booking record: overview, reservation, execution, timeline, finance. */
    public function booking(Request $request, Booking $booking, RecordsService $records): JsonResponse
    {
        $scope = $this->scope($request);
        $this->ensureBookingAccess($booking, $scope);

        return response()->json($records->bookingRecord($booking, $request));
    }

    /** Paginated financial records (transactions / payment-rail events). */
    public function financial(Request $request, RecordsService $records): JsonResponse
    {
        $scope = $this->scope($request);

        return response()->json($records->financialList($scope, $this->filters($request)));
    }

    /** Full financial record with related transactions, obligations and ledger. */
    public function financialRecord(Request $request, Transaction $transaction, RecordsService $records): JsonResponse
    {
        $scope = $this->scope($request);

        // Reuse the exact predicate TransactionController@show relies on, plus
        // the own-staff restriction the financial LIST endpoint enforces: a
        // direct record id must never broaden an ordinary employee's access.
        abort_unless(
            Transaction::where('provider_id', $scope['provider_id'])
                ->atLocation($this->specificLocation($scope))
                ->when($scope['own_only'], function ($q) use ($scope) {
                    $own = $scope['own_staff_id'] ?? '__none__';
                    $q->whereHas('booking', fn ($b) => $b->where('staff_id', $own));
                })
                ->whereKey($transaction->id)
                ->exists(),
            404
        );

        return response()->json($records->financialRecord($transaction, $request));
    }

    /** Paginated individual service-execution records. */
    public function services(Request $request, RecordsService $records): JsonResponse
    {
        $scope = $this->scope($request);

        return response()->json($records->serviceList($scope, $this->filters($request)));
    }

    /** Full service-execution record, linked back to its booking. */
    public function service(Request $request, BookingService $bookingService, RecordsService $records): JsonResponse
    {
        $scope = $this->scope($request);
        $booking = $bookingService->booking;

        abort_unless($booking !== null, 404);
        $this->ensureBookingAccess($booking, $scope);

        return response()->json($records->serviceRecord($bookingService, $request));
    }

    /** Paginated supporting documents (from the shared Media system). */
    public function documents(Request $request, RecordsService $records): JsonResponse
    {
        $scope = $this->scope($request);

        return response()->json(
            $records->documentQuery($scope, $this->filters($request))
                ->paginate($records->perPageFor($request->query('per_page')))
        );
    }
}
