<?php

namespace App\Services\Records;

use App\Domain\Finance\Ledger\LedgerEntry;
use App\Http\Resources\BookingResource;
use App\Models\Booking;
use App\Models\BookingActivity;
use App\Models\BookingService;
use App\Models\Media;
use App\Models\Provider;
use App\Models\Transaction;
use App\Services\EmployeeWorkScope;
use App\Services\Finance\BookingObligations;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * BRX — Business Records Experience aggregation layer.
 *
 * This service is READ-ONLY. It never writes structured business records and
 * never re-derives authoritative financial values: financial positions are
 * delegated to BookingObligations and the double-entry ledger. It exists only
 * to assemble existing, already-authoritative records into a shared experience.
 */
class RecordsService
{
    public const PER_PAGE = 25;

    private BookingObligations $obligations;

    public function __construct(?BookingObligations $obligations = null)
    {
        $this->obligations = $obligations ?? app(BookingObligations::class);
    }

    // ----------------------------------------------------------------------
    // Scope helpers
    // ----------------------------------------------------------------------

    private function perPage(array $filters): int
    {
        $per = (int) ($filters['per_page'] ?? self::PER_PAGE);
        return max(1, min(100, $per));
    }

    /** Clamp a client-supplied page size for the listing endpoints. */
    public function perPageFor($value): int
    {
        return max(1, min(100, (int) ($value ?? self::PER_PAGE)));
    }

    private function specificLocation(array $scope, string $kind = 'row'): ?string
    {
        if (($scope['location_scope'] ?? 'all') !== 'specific') {
            return null;
        }
        return $scope['location_id'] ?? null;
    }

    /**
     * Apply the caller's own-work scope to a query that selects bookings. The
     * predicate is the shared one (Staff row or active Specialist Assignment),
     * so records ownership can never drift from the booking list/detail, and it
     * never widens access: an own-only caller with neither linkage matches
     * nothing.
     */
    private function applyOwnWork($query, array $scope, string $staffColumn = 'staff_id', string $specialistColumn = 'specialist_id'): void
    {
        EmployeeWorkScope::applyScopeToQuery($query, $scope, $staffColumn, $specialistColumn);
    }

    // ----------------------------------------------------------------------
    // Lists
    // ----------------------------------------------------------------------

    public function bookingQuery(array $scope, array $filters): Builder
    {
        $q = Booking::query()
            ->where('provider_id', $scope['provider_id'])
            ->with([
                'customer:id,name,phone,email',
                'service:id,name,duration',
                'specialist:id,name',
                'staff:id,name',
                'location:id,name',
                'bookingServices',
                'resolution',
            ]);

        if ($loc = $this->specificLocation($scope)) {
            $q->where('location_id', $loc);
        }

        // Own-work scope (staff row or active specialist assignment); no-op for
        // workspace-wide roles.
        $this->applyOwnWork($q, $scope);

        if (!empty($filters['q'])) {
            $search = $filters['q'];
            $q->where(function ($w) use ($search) {
                $w->whereHas('customer', fn ($c) => $c->where('name', 'like', "%{$search}%")
                        ->orWhere('phone', 'like', "%{$search}%"))
                    ->orWhere('id', 'like', "%{$search}%");
            });
        }
        if (!empty($filters['status'])) {
            $q->whereIn('status', $this->csv($filters['status']));
        }
        if (!empty($filters['session_status'])) {
            // Filter bookings by the execution state of their service lines.
            $q->whereHas('bookingServices', fn ($l) => $l->whereIn('session_status', $this->csv($filters['session_status'])));
        }
        if (!empty($filters['from'])) {
            $q->whereDate('date', '>=', $filters['from']);
        }
        if (!empty($filters['to'])) {
            $q->whereDate('date', '<=', $filters['to']);
        }

        $sort = in_array($filters['sort'] ?? '', ['date', 'created_at', 'updated_at', 'status'], true)
            ? $filters['sort'] : 'date';
        $dir = ($filters['direction'] ?? 'desc') === 'asc' ? 'asc' : 'desc';
        $q->orderBy($sort, $dir);
        if ($sort === 'date') {
            $q->orderBy('time', $dir);
        }

        return $q;
    }

    public function financialQuery(array $scope, array $filters): Builder
    {
        $q = Transaction::query()
            ->with(['booking:id,date,time,status,customer_id,location_id', 'customer:id,name,phone', 'paymentMethod'])
            ->where('provider_id', $scope['provider_id'])
            ->atLocation($this->specificLocation($scope));

        // Ordinary employees may only read financial movements attached to their
        // OWN bookings. Centralised retrieval must never broaden access, so the
        // same shared own-work predicate used everywhere else is applied here
        // too — and it is applied to the related booking, never unrestricted.
        if (!empty($scope['own_only'])) {
            $q->whereHas('booking', fn ($b) => $this->applyOwnWork($b, $scope));
        }

        if (!empty($filters['type_csv'])) {
            $q->whereIn('type', $this->csv($filters['type_csv']));
        }
        if (!empty($filters['status'])) {
            $q->whereIn('status', $this->csv($filters['status']));
        }
        if (!empty($filters['q'])) {
            $search = $filters['q'];
            $q->where(fn ($w) => $w->where('internal_reference', 'like', "%{$search}%")
                ->orWhere('notes', 'like', "%{$search}%"));
        }
        if (!empty($filters['from'])) {
            $q->whereRaw('COALESCE(paid_at, created_at) >= ?', [$filters['from'] . ' 00:00:00']);
        }
        if (!empty($filters['to'])) {
            $q->whereRaw('COALESCE(paid_at, created_at) <= ?', [$filters['to'] . ' 23:59:59']);
        }

        return $q->orderByRaw('COALESCE(paid_at, created_at) DESC');
    }

    public function serviceQuery(array $scope, array $filters): Builder
    {
        $loc = $this->specificLocation($scope);

        $q = BookingService::query()
            ->with([
                'service:id,name,duration',
                'booking:id,provider_id,location_id,staff_id,status,date,time,customer_id',
                'booking.customer:id,name',
            ])
            ->whereHas('booking', function ($b) use ($scope, $loc) {
                $b->where('provider_id', $scope['provider_id']);
                if ($loc) {
                    $b->where('location_id', $loc);
                }
                // Own-work scope resolves through the parent booking (staff row
                // or active specialist assignment) — never the service line.
                $this->applyOwnWork($b, $scope);
            });

        if (!empty($filters['session_status'])) {
            $q->whereIn('session_status', $this->csv($filters['session_status']));
        }
        if (!empty($filters['q'])) {
            $search = $filters['q'];
            $q->where(fn ($w) => $w->whereHas('service', fn ($s) => $s->where('name', 'like', "%{$search}%"))
                ->orWhereHas('booking.customer', fn ($c) => $c->where('name', 'like', "%{$search}%")));
        }
        if (!empty($filters['from'])) {
            $q->whereRaw('COALESCE(start_time, created_at) >= ?', [$filters['from'] . ' 00:00:00']);
        }
        if (!empty($filters['to'])) {
            $q->whereRaw('COALESCE(start_time, created_at) <= ?', [$filters['to'] . ' 23:59:59']);
        }

        return $q->orderByRaw('COALESCE(start_time, created_at) DESC');
    }

    public function documentQuery(array $scope, array $filters): Builder
    {
        $q = Media::query()
            ->where('provider_id', $scope['provider_id'])
            ->select(['id', 'mime_type', 'size', 'alt_text', 'visibility', 'provider_id', 'location_id', 'created_at']);

        if ($loc = $this->specificLocation($scope)) {
            $q->where(fn ($w) => $w->whereNull('location_id')->orWhere('location_id', $loc));
        }
        if (!empty($scope['customer_id'])) {
            $q->where('attachable_type', 'customer')->where('attachable_id', $scope['customer_id']);
        }
        if (!empty($filters['q'])) {
            $q->where('alt_text', 'like', '%' . $filters['q'] . '%');
        }

        return $q->orderByDesc('created_at');
    }

    /**
     * Paginated booking records projected into the shared record-row shape so
     * the typed lists and the unified feed render through one component.
     */
    public function bookingList(array $scope, array $filters): LengthAwarePaginator
    {
        return $this->bookingQuery($scope, $filters)
            ->paginate($this->perPage($filters))
            ->through(fn (Booking $b) => $this->bookingRow($b));
    }

    public function financialList(array $scope, array $filters): LengthAwarePaginator
    {
        return $this->financialQuery($scope, $filters)
            ->paginate($this->perPage($filters))
            ->through(fn (Transaction $t) => $this->financialRow($t));
    }

    public function serviceList(array $scope, array $filters): LengthAwarePaginator
    {
        return $this->serviceQuery($scope, $filters)
            ->paginate($this->perPage($filters))
            ->through(fn (BookingService $l) => $this->serviceRow($l));
    }

    /**
     * Unified "All records" feed. Built as a single UNION across the canonical
     * record tables so pagination, filtering and sorting stay server-side and
     * no table is ever fully loaded into memory.
     */
    public function unifiedFeed(array $scope, array $filters): LengthAwarePaginator
    {
        $pid = $scope['provider_id'];
        $loc = $this->specificLocation($scope);
        $ownOnly = !empty($scope['own_only']);

        $bookings = DB::table('bookings as b')
            ->leftJoin('customers as bc', 'bc.id', '=', 'b.customer_id')
            ->where('b.provider_id', $pid)
            ->when($loc, fn ($q) => $q->where('b.location_id', $loc))
            ->when($ownOnly, fn ($q) => $this->applyOwnWork($q, $scope, 'b.staff_id', 'b.specialist_id'))
            ->selectRaw(
                "b.id::text as id, 'booking' as record_type, " .
                "COALESCE(bc.name,'') as title, COALESCE(bc.phone,'') as subtitle, " .
                "b.status as status, (b.date + b.time::time)::timestamptz as occurred_at, " .
                "CASE WHEN b.payment_snapshot->>'totalAmount' ~ '^[0-9]+(\\.[0-9]+)?$' " .
                "THEN (b.payment_snapshot->>'totalAmount')::numeric ELSE NULL END as amount, " .
                "(b.payment_snapshot->>'currency')::text as currency"
            );

        $financials = DB::table('transactions as t')
            ->where('t.provider_id', $pid)
            ->when(empty($scope['include_financial_records']), fn ($q) => $q->whereRaw('1 = 0'))
            // Own-work scope mirrors the typed financial list: an ordinary
            // employee only ever sees movements tied to their own bookings
            // (staff row or active specialist assignment).
            ->when($ownOnly, fn ($q) => $q->whereExists(function ($sub) use ($scope) {
                $sub->select(DB::raw(1))->from('bookings as ob')->whereColumn('ob.id', 't.booking_id');
                $this->applyOwnWork($sub, $scope, 'ob.staff_id', 'ob.specialist_id');
            }))
            ->when($loc, fn ($q) => $q->where(fn ($x) => $x
                ->whereExists(fn ($sub) => $sub->select(DB::raw(1))->from('bookings as tb')
                    ->whereColumn('tb.id', 't.booking_id')->where('tb.location_id', $loc))
                ->orWhereRaw("t.metadata->>'location_id' = ?", [$loc])))
            ->selectRaw(
                "t.id::text as id, 'financial' as record_type, " .
                "COALESCE(t.internal_reference, t.notes, t.type) as title, COALESCE(t.type,'') as subtitle, " .
                "t.status as status, COALESCE(t.paid_at, t.created_at)::timestamptz as occurred_at, " .
                "t.gross_amount::numeric as amount, t.currency::text as currency"
            );

        $services = DB::table('booking_service as bs')
            ->join('bookings as sb', 'sb.id', '=', 'bs.booking_id')
            ->leftJoin('services as sv', 'sv.id', '=', 'bs.service_id')
            ->where('sb.provider_id', $pid)
            ->when($loc, fn ($q) => $q->where('sb.location_id', $loc))
            ->when($ownOnly, fn ($q) => $this->applyOwnWork($q, $scope, 'sb.staff_id', 'sb.specialist_id'))
            ->selectRaw(
                "bs.id::text as id, 'service' as record_type, " .
                "COALESCE(sv.name,'') as title, sb.status as subtitle, " .
                "bs.session_status as status, COALESCE(bs.start_time, bs.created_at)::timestamptz as occurred_at, " .
                "NULL::numeric as amount, NULL::text as currency"
            );

        $union = $bookings->unionAll($financials)->unionAll($services);
        $feed = DB::query()->fromSub($union, 'records');

        $this->applyFeedFilters($feed, $filters);
        $feed->orderByDesc('occurred_at');

        return $feed->paginate($this->perPage($filters));
    }

    private function applyFeedFilters($feed, array $filters): void
    {
        if (!empty($filters['q'])) {
            $search = $filters['q'];
            $feed->where(fn ($w) => $w->where('title', 'like', "%{$search}%")
                ->orWhere('subtitle', 'like', "%{$search}%"));
        }
        if (!empty($filters['record_type'])) {
            $feed->whereIn('record_type', $this->csv($filters['record_type']));
        }
        if (!empty($filters['status'])) {
            $feed->whereIn('status', $this->csv($filters['status']));
        }
        if (!empty($filters['from'])) {
            $feed->where('occurred_at', '>=', $filters['from'] . ' 00:00:00');
        }
        if (!empty($filters['to'])) {
            $feed->where('occurred_at', '<=', $filters['to'] . ' 23:59:59');
        }
    }

    // ----------------------------------------------------------------------
    // Full records
    // ----------------------------------------------------------------------

    public function bookingRecord(Booking $booking, Request $request): array
    {
        $booking->load([
            'customer', 'provider', 'location', 'specialist', 'service', 'staff',
            'bookingServices.service', 'paymentRequests', 'transactions',
            'resolution', 'resolutions', 'rescheduledFrom', 'rescheduledTo',
        ]);

        $activities = BookingActivity::forBooking($booking->id)->chronological()->get();
        $obligations = $this->obligations->classify($booking);

        $lines = $booking->bookingServices->sortBy('start_time')->values();

        return [
            'record_type' => 'booking',
            'id' => $booking->id,
            'overview' => (new BookingResource($booking))->toArray($request),
            'reservation' => [
                'scheduled' => [
                    'date' => $booking->date?->format('Y-m-d'),
                    'start_time' => $booking->time,
                ],
                'created_at' => $booking->created_at?->toIso8601String(),
                'cancelled_at' => $booking->cancelled_at?->toIso8601String(),
                'cancelled_by' => $booking->cancelled_by_actor_type,
                'rescheduled_from' => $booking->rescheduledFrom ? [
                    'id' => $booking->rescheduledFrom->id,
                    'date' => $booking->rescheduledFrom->date?->format('Y-m-d'),
                    'time' => $booking->rescheduledFrom->time,
                    'status' => $booking->rescheduledFrom->status,
                ] : null,
                'rescheduled_to' => $booking->rescheduledTo ? [
                    'id' => $booking->rescheduledTo->id,
                    'date' => $booking->rescheduledTo->date?->format('Y-m-d'),
                    'time' => $booking->rescheduledTo->time,
                    'status' => $booking->rescheduledTo->status,
                ] : null,
            ],
            'service_execution' => $lines->map(fn ($l) => [
                'id' => $l->id,
                'service' => [
                    'id' => $l->service?->id,
                    'name' => $l->service?->name,
                    'duration' => $l->service?->duration,
                ],
                'session_status' => $l->session_status,
                'start_time' => $l->start_time?->toIso8601String(),
                'end_time' => $l->end_time?->toIso8601String(),
                'started_at' => $l->started_at?->toIso8601String(),
                'actual_end_at' => $l->actual_end_at?->toIso8601String(),
                'cancelled_at' => $l->cancelled_at?->toIso8601String(),
                'started_by' => $l->started_by_actor_type,
                'completed_by' => $l->completed_by_actor_type,
            ])->values(),
            'delivery' => $this->deliveryState($lines),
            'timeline' => $activities->map(fn ($a) => [
                'id' => $a->id,
                'type' => $a->type,
                'title' => $a->title,
                'description' => $a->description,
                'data' => $a->data,
                'actor_id' => $a->actor_id,
                'actor_type' => $a->actor_type,
                'at' => $a->created_at?->toIso8601String(),
            ])->values(),
            'financial' => $this->bookingFinancial($booking, $obligations),
            'documents' => $this->attachedDocuments($booking->provider_id, $booking->location_id, $booking->customer_id),
            'actions' => [
                'needs_resolution' => $booking->operational_state === 'needs_resolution',
                'resolution' => $booking->resolution ? [
                    'id' => $booking->resolution->id,
                    'outcome' => $booking->resolution->outcome,
                    'reason_code' => $booking->resolution->reason_code,
                ] : null,
            ],
        ];
    }

    public function financialRecord(Transaction $transaction, Request $request): array
    {
        $transaction->load(['booking', 'booking.customer', 'customer', 'paymentMethod', 'provider']);

        $booking = $transaction->booking;
        $obligations = null;
        $related = collect();

        if ($booking) {
            $booking->load(['bookingServices.service', 'transactions']);
            $obligations = $this->obligations->classify($booking);
            $related = $booking->transactions
                ->sortByDesc(fn ($t) => $t->paid_at ?? $t->created_at)
                ->values();
        }

        $ledger = $this->ledgerFor(Transaction::class, $transaction->id, $transaction->provider_id);

        return [
            'record_type' => 'financial',
            'id' => $transaction->id,
            'transaction' => $this->transactionRow($transaction),
            'booking' => $booking ? (new BookingResource($booking))->toArray($request) : null,
            'booking_id' => $booking?->id,
            'customer' => $transaction->customer ? [
                'id' => $transaction->customer->id,
                'name' => $transaction->customer->name,
                'phone' => $transaction->customer->phone,
            ] : null,
            'payment_method' => $transaction->paymentMethod ? [
                'id' => $transaction->paymentMethod->id,
                'display_name' => $transaction->paymentMethod->display_name ?? $transaction->paymentMethod->name ?? null,
            ] : null,
            'obligations' => $obligations,
            'related_transactions' => $related->map(fn ($t) => $this->transactionRow($t))->values(),
            'ledger' => $ledger,
            'documents' => $this->attachedDocuments($transaction->provider_id, $booking?->location_id, $transaction->customer_id),
        ];
    }

    public function serviceRecord(BookingService $line, Request $request): array
    {
        $line->load(['service', 'booking', 'booking.customer', 'booking.provider', 'booking.location']);

        return [
            'record_type' => 'service',
            'id' => $line->id,
            'service' => [
                'id' => $line->service?->id,
                'name' => $line->service?->name,
                'duration' => $line->service?->duration,
            ],
            'session_status' => $line->session_status,
            'start_time' => $line->start_time?->toIso8601String(),
            'end_time' => $line->end_time?->toIso8601String(),
            'started_at' => $line->started_at?->toIso8601String(),
            'actual_end_at' => $line->actual_end_at?->toIso8601String(),
            'cancelled_at' => $line->cancelled_at?->toIso8601String(),
            'booking' => $line->booking ? (new BookingResource($line->booking))->toArray($request) : null,
            'booking_id' => $line->booking_id,
        ];
    }

    // ----------------------------------------------------------------------
    // Internal assembly helpers
    // ----------------------------------------------------------------------

    private function deliveryState($lines): array
    {
        $total = $lines->count();
        $completed = $lines->where('session_status', 'completed')->count();
        $cancelled = $lines->where('session_status', 'cancelled')->count();

        $state = 'pending';
        if ($total > 0) {
            if ($completed === $total) {
                $state = 'full';
            } elseif ($completed + $cancelled === $total && $completed > 0) {
                $state = 'partial';
            } elseif ($cancelled === $total) {
                $state = 'none';
            }
        }

        return [
            'state' => $state,
            'partial' => $state === 'partial',
            'total_lines' => $total,
            'delivered_lines' => $completed,
            'cancelled_lines' => $cancelled,
        ];
    }

    private function bookingFinancial(Booking $booking, array $obligations): array
    {
        $provider = $booking->provider_id;
        $rows = $booking->transactions->where('provider_id', $provider)->values();

        $refunds = $rows->whereIn('type', ['refund', 'reversal'])
            ->sum(fn ($t) => abs((float) $t->gross_amount));

        $ledger = $this->ledgerFor(Booking::class, $booking->id, $provider);

        return [
            // Authoritative position — never re-derived here.
            'obligations' => $obligations,
            'transactions' => $rows->map(fn ($t) => $this->transactionRow($t))->values(),
            'refunds_total' => round((float) $refunds, 2),
            'ledger' => $ledger,
        ];
    }

    private function bookingRow(Booking $b): array
    {
        $snapshot = $b->payment_snapshot ?? [];
        $amount = $snapshot['totalAmount'] ?? null;

        return [
            'id' => $b->id,
            'record_type' => 'booking',
            'title' => $b->customer?->name ?? 'Unassigned customer',
            'subtitle' => $b->service?->name ?? $b->specialist?->name ?? null,
            'status' => $b->status,
            'occurred_at' => $this->bookingOccurredAt($b),
            'amount' => is_numeric($amount) ? (float) $amount : null,
            'currency' => $snapshot['currency'] ?? null,
        ];
    }

    /**
     * Booking appointments are stored as `date` + `time` (no timestamp column),
     * so the occurrence is assembled in the same way the unified feed does.
     */
    private function bookingOccurredAt(Booking $b): ?string
    {
        if ($b->date && $b->time) {
            try {
                return \Illuminate\Support\Carbon::parse($b->date->format('Y-m-d') . ' ' . $b->time)
                    ->toIso8601String();
            } catch (\Throwable) {
                // fall through to created_at
            }
        }

        return $b->created_at?->toIso8601String();
    }

    private function financialRow(Transaction $t): array
    {
        return [
            'id' => $t->id,
            'record_type' => 'financial',
            'title' => $t->internal_reference ?: ($t->notes ?: ucfirst((string) $t->type)),
            'subtitle' => $t->type,
            'status' => $t->status,
            'occurred_at' => ($t->paid_at ?? $t->created_at)?->toIso8601String(),
            'amount' => is_numeric($t->gross_amount) ? (float) $t->gross_amount : null,
            'currency' => $t->currency,
        ];
    }

    private function serviceRow(BookingService $l): array
    {
        return [
            'id' => $l->id,
            'record_type' => 'service',
            'title' => $l->service?->name ?? 'Service session',
            'subtitle' => $l->booking?->customer?->name ?? $l->booking?->status,
            'status' => $l->session_status,
            'occurred_at' => ($l->start_time ?? $l->created_at)?->toIso8601String(),
            'amount' => null,
            'currency' => null,
        ];
    }

    private function transactionRow(Transaction $t): array
    {
        return [
            'id' => $t->id,
            'type' => $t->type,
            'status' => $t->status,
            'currency' => $t->currency,
            'gross_amount' => $t->gross_amount,
            'net_amount' => $t->net_amount,
            'gateway_fee' => $t->gateway_fee,
            'platform_fee' => $t->platform_fee,
            'tax_amount' => $t->tax_amount,
            'reference' => $t->internal_reference,
            'booking_id' => $t->booking_id,
            'paid_at' => $t->paid_at?->toIso8601String(),
            'created_at' => $t->created_at?->toIso8601String(),
        ];
    }

    /**
     * Journal-derived figures for a single record. These are read from the
     * authoritative double-entry ledger, not recalculated independently.
     */
    private function ledgerFor(string $referenceType, string $referenceId, string $providerId): array
    {
        $entries = LedgerEntry::query()
            ->with('ledgerAccount:id,type')
            ->where('reference_type', $referenceType)
            ->where('reference_id', $referenceId)
            ->whereHas('ledgerAccount', fn ($q) => $q->where('owner_type', Provider::class)->where('owner_id', $providerId))
            ->orderBy('created_at')
            ->get(['id', 'type', 'amount', 'description', 'ledger_account_id', 'created_at']);

        $revenue = 0.0;
        $advances = 0.0;

        foreach ($entries as $entry) {
            $accountType = $entry->ledgerAccount?->type;
            $signed = $entry->type === 'credit' ? (float) $entry->amount : -1 * (float) $entry->amount;

            if ($accountType === 'revenue') {
                $revenue += $signed;
            } elseif ($accountType === 'customer_advances') {
                $advances += $signed;
            }
        }

        return [
            'entries' => $entries->map(fn ($e) => [
                'id' => $e->id,
                'direction' => $e->type,
                'amount' => $e->amount,
                'account_type' => $e->ledgerAccount?->type,
                'description' => $e->description,
                'at' => $e->created_at?->toIso8601String(),
            ])->values(),
            'recognized_revenue' => round($revenue, 2),
            'unapplied_advances' => round($advances, 2),
        ];
    }

    /**
     * Supporting documents associated with a record, read from the shared
     * Media system. Never fabricates documents.
     */
    private function attachedDocuments(?string $providerId, ?string $locationId, ?string $customerId): array
    {
        if (!$providerId || !$customerId) {
            return [];
        }

        return Media::query()
            ->where('provider_id', $providerId)
            ->where(function ($q) use ($locationId) {
                $q->whereNull('location_id');
                if ($locationId) {
                    $q->orWhere('location_id', $locationId);
                }
            })
            ->where('attachable_type', 'customer')
            ->where('attachable_id', $customerId)
            ->orderByDesc('created_at')
            ->limit(50)
            ->get(['id', 'mime_type', 'size', 'alt_text', 'visibility', 'created_at'])
            ->map(fn ($m) => [
                'id' => $m->id,
                'mime_type' => $m->mime_type,
                'size' => $m->size,
                'alt_text' => $m->alt_text,
                'visibility' => $m->visibility,
                'created_at' => $m->created_at?->toIso8601String(),
            ])
            ->all();
    }

    private function csv($value): array
    {
        if (is_array($value)) {
            return array_values(array_filter($value));
        }
        return array_values(array_filter(array_map('trim', explode(',', (string) $value)), fn ($v) => $v !== ''));
    }
}
