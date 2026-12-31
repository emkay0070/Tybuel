<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Transaction;
use App\Models\PaymentMethod;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;
use App\Services\FeeEngine;
use App\Services\Finance\FinanceAnalyticsService;
use App\Services\Payments\PaymentRoutingService;
use App\Domain\Finance\Journal\JournalPostingService;
use Illuminate\Support\Facades\DB;

use App\Services\Finance\BookingObligations;

class TransactionController extends Controller
{
    protected FeeEngine $feeEngine;
    protected PaymentRoutingService $paymentRoutingService;

    public function __construct(FeeEngine $feeEngine, PaymentRoutingService $paymentRoutingService)
    {
        $this->feeEngine = $feeEngine;
        $this->paymentRoutingService = $paymentRoutingService;
    }

    public function obligations(Request $request, BookingObligations $service): JsonResponse
    {
        $provider = $request->attributes->get('provider_id');
        abort_unless($provider && app(\App\Services\ProviderUserAuthorityService::class)
            ->userCanPerformAction($provider, $request->user()?->id, 'record_booking_payment', $request->attributes->get('location_id')), 403);
        abort_unless($provider && $request->attributes->get('location_scope'), 403);
        $rows = $service->bookings($provider, $request->attributes->get('location_id'))
            ->with(['customer'=>fn ($q) => $q->where(fn ($c) => $c->where('guest_provider_id',$provider)
                    ->orWhereHas('providers',fn ($p) => $p->whereKey($provider))),
                    'service'=>fn ($q) => $q->where('provider_id',$provider),
                    'location'=>fn ($q) => $q->where('provider_id',$provider)])->orderBy('date')->get()
            ->map(function ($booking) use ($service, $request) {
                $balance = $service->classify($booking);
                if (!$balance['due'] && $balance['status'] !== 'review' && $request->query('booking') !== $booking->id) return null;
                return $balance + [
                    'id'=>$booking->id, 'date'=>$booking->date?->toDateString(), 'time'=>$booking->time,
                    'name'=>$booking->customer?->name, 'service'=>$booking->service?->name,
                    'location'=>$booking->location?->name,
                    'history'=>$booking->transactions->map->only(['id','type','status','gross_amount','currency','paid_at']),
                ];
            })->filter()->values();
        return response()->json(['rows'=>$rows, 'totals'=>$service->totals($rows)]);
    }

    public function index(Request $request): JsonResponse
    {
        $providerId = $request->attributes->get('provider_id');
        if (!$providerId) return response()->json(['message' => 'No provider associated with your account'], 403);
        abort_unless(app(\App\Services\ProviderUserAuthorityService::class)
            ->userCanPerformAction($providerId, $request->user()?->id, 'view_financial_reports', $request->attributes->get('location_id')), 403);

        $query = Transaction::with(['booking', 'customer', 'paymentMethod'])
            ->where('provider_id', $providerId)
            ->atLocation($request->attributes->get('location_id'));

        if ($request->boolean('workspace')) {
            $request->validate([
                'from' => 'required_with:to|date_format:Y-m-d',
                'to' => 'required_with:from|date_format:Y-m-d|after_or_equal:from',
            ]);
            $zone = app(\App\Services\TimezoneResolverService::class)
                ->resolveBusinessTimezoneById($providerId, $request->attributes->get('location_id'));
            $today = now($zone)->toDateString();
            $from = $request->query('from', $today);
            $to = $request->query('to', $today);
            $start = \Carbon\CarbonImmutable::parse($from, $zone)->startOfDay()->utc();
            $end = \Carbon\CarbonImmutable::parse($to, $zone)->startOfDay()->addDay()->utc();

            // Undated attempts remain inspectable, but never count as receipts.
            $rows = $query->without(['booking', 'customer', 'paymentMethod'])
                ->with([
                    'customer' => fn ($q) => $q->select('id', 'name')->where(fn ($c) =>
                        $c->whereNull('guest_provider_id')->orWhere('guest_provider_id', $providerId)),
                    'paymentMethod' => fn ($q) => $q->select('id', 'display_name')->where('provider_id', $providerId),
                ])
                ->where(fn ($q) => $q->where(fn ($paid) => $paid->where('paid_at', '>=', $start)->where('paid_at', '<', $end))
                    ->orWhere(fn ($attempt) => $attempt->whereNull('paid_at')
                        ->where('created_at', '>=', $start)->where('created_at', '<', $end)))
                ->orderByRaw('COALESCE(paid_at, created_at) DESC')->orderByDesc('id')
                ->get(['id','customer_id','payment_method_id','internal_reference','created_at','paid_at',
                    'type','status','currency','gross_amount','gateway_fee','platform_fee','tax_amount','net_amount','notes']);
            $collections = FinanceAnalyticsService::collections($rows);
            return response()->json(compact('from', 'to', 'zone', 'rows','collections'));
        }

        if ($request->has('type')) {
            $query->where('type', $request->query('type'));
        }

        if ($request->has('status')) {
            $query->where('status', $request->query('status'));
        }

        if ($request->has('payment_method_id')) {
            $query->where('payment_method_id', $request->query('payment_method_id'));
        }

        if ($request->boolean('today')) {
            $timezone = app(\App\Services\TimezoneResolverService::class)->resolveBusinessTimezoneById($providerId, $request->attributes->get('location_id'));
            $day = now($timezone);
            $query->whereBetween('paid_at', [$day->copy()->startOfDay()->utc(), $day->copy()->endOfDay()->utc()]);
        }

        if ($request->has('from')) {
            $query->whereDate('created_at', '>=', $request->query('from'));
        }

        if ($request->has('to')) {
            $query->whereDate('created_at', '<=', $request->query('to'));
        }

        return response()->json($query->latest()->get());
    }

    /**
     * Manually record a transaction (e.g., Cash payment by receptionist).
     */
    public function store(Request $request): JsonResponse
    {
        $providerId = $request->attributes->get('provider_id');
        if (!$providerId) return response()->json(['message' => 'No provider associated with your account'], 403);

        $validated = $request->validate([
            'booking_id'        => 'required_if:collection,1|nullable|exists:bookings,id',
            'collection' => 'sometimes|accepted',
            'customer_id'       => 'nullable|exists:customers,id',
            'payment_method_id' => 'nullable|exists:payment_methods,id',
            'payment_method'    => 'nullable|string',
            'type'              => 'required|in:payment,refund,adjustment',
            'amount'            => 'required|numeric|min:0|decimal:0,2',
            'currency'          => 'sometimes|string|regex:/^[A-Z]{3}$/',
            'idempotency_key'   => 'required_if:type,payment|uuid',
            'service_lines' => 'sometimes|array|min:1|max:100',
            'service_lines.*' => 'array:service_id,quantity,staff_id,specialist_id,discount,adjustment',
            'service_lines.*.service_id' => 'required|uuid',
            'service_lines.*.quantity' => 'required|integer|min:1|max:1000',
            'service_lines.*.staff_id' => 'nullable|uuid',
            'service_lines.*.specialist_id' => 'nullable|uuid',
            'service_lines.*.discount' => 'sometimes|numeric|decimal:0,2|min:0|max:9999999999',
            'service_lines.*.adjustment' => 'sometimes|numeric|decimal:0,2|between:-9999999999,9999999999',
            'sale_event'        => ['sometimes', 'in:walk_in_sale', \Illuminate\Validation\Rule::prohibitedIf(
                $request->filled('booking_id') || $request->input('type') !== 'payment'
            )],
            'notes'             => 'nullable|string',
            'provider_reference'=> 'nullable|string',
        ]);

        $permission = $validated['type'] === 'payment'
            ? 'record_booking_payment'
            : ($validated['type'] === 'refund' ? 'refund_booking_payment' : 'manage_financial_records');
        abort_unless(app(\App\Services\ProviderUserAuthorityService::class)
            ->userCanPerformAction($providerId, $request->user()?->id, $permission, $request->attributes->get('location_id')), 403);

        $locationId = $request->attributes->get('location_id');
        return DB::transaction(function () use ($providerId, $locationId, $validated) {
            return $this->recordManual($providerId, $locationId, $validated);
        });
    }

    private function recordManual(string $providerId, ?string $locationId, array $validated): JsonResponse
    {
        $isPayment = $validated['type'] === 'payment';
        $reference = 'TXN-' . strtoupper(Str::random(10));
        $metadata = $locationId ? ['location_id' => $locationId] : [];
        if ($isPayment) {
            abort_if((float) $validated['amount'] <= 0, 422, 'A payment must be positive.');
            $reference = 'TXN-' . hash('sha256', $providerId.':'.strtolower($validated['idempotency_key']));
            ksort($validated);
            $fingerprint = hash('sha256', json_encode([$locationId, $validated], JSON_THROW_ON_ERROR));
            // Serialize concurrent first attempts, including when no transaction row exists yet.
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', [$reference]);
            $prior = Transaction::where('provider_id', $providerId)->where('internal_reference', $reference)->first();
            if ($prior) {
                abort_unless(($prior->metadata['request_hash'] ?? null) === $fingerprint, 409, 'Payment key already used for another request.');
            }
            $metadata['request_hash'] = $fingerprint;
        }
        if (!empty($validated['booking_id'])) {
            if ($isPayment) {
                $lock = DB::selectOne('select pg_try_advisory_xact_lock(hashtextextended(?,0)) as acquired',
                    ['collect:'.$providerId.':'.$validated['booking_id']]);
                abort_unless($lock->acquired, 409, 'Another collection is in progress. Refresh the balance.');
            }
            $booking = \App\Models\Booking::where('provider_id', $providerId)
                ->when($locationId, fn ($q) => $q->where('location_id', $locationId))
                ->lockForUpdate()->findOrFail($validated['booking_id']);
            $metadata['location_id'] = $booking->location_id;
            abort_if($isPayment && isset($validated['customer_id']) && $validated['customer_id'] !== $booking->customer_id, 422, 'Booking customer mismatch.');
        }

        if (isset($prior)) {
            return response()->json($prior->load(['booking', 'customer', 'paymentMethod']), 200);
        }
        if ($isPayment && !isset($booking) && isset($validated['customer_id'])) {
            \App\Models\Customer::whereKey($validated['customer_id'])
                ->where(fn ($q) => $q->where('guest_provider_id', $providerId)
                    ->orWhereHas('providers', fn ($providers) => $providers->whereKey($providerId)))
                ->firstOrFail();
        }

        if (!empty($validated['collection'])) {
            abort_unless($isPayment && isset($booking, $validated['payment_method_id']), 422);
        }
        $paymentMethodId = $validated['payment_method_id'] ?? null;
        if (!$paymentMethodId && !empty($validated['payment_method'])) {
            $provider = $validated['payment_method'];
            $pm = \App\Models\PaymentMethod::firstOrCreate(
                ['provider_id' => $providerId, 'provider' => $provider],
                [
                    'type' => $provider === 'cash' ? 'cash' : ($provider === 'visa' ? 'card' : 'mobile_money'),
                    'display_name' => ucfirst($provider)
                ]
            );
            $paymentMethodId = $pm->id;
        }

        $paymentMethod = $paymentMethodId ? PaymentMethod::where('provider_id', $providerId)->findOrFail($paymentMethodId) : null;
        $currency = $validated['currency'] ?? $booking->payment_snapshot['currency'] ?? $paymentMethod?->currency;
        abort_unless($currency && (!$paymentMethod?->currency || $paymentMethod->currency === $currency)
            && ($booking->payment_snapshot['currency'] ?? $currency) === $currency, 422, 'Missing or inconsistent payment currency.');
        if ($isPayment) {
            abort_unless($paymentMethod, 422, 'Select a payment method.');
            $metadata['manual_event'] = $validated['sale_event'] ?? 'unallocated';
            if (isset($booking)) {
                abort_unless($paymentMethod->is_active && (empty($validated['collection']) || $paymentMethod->supports_in_person_payment), 422, 'Payment method is inactive.');
                app(BookingObligations::class)->assertCollectible($booking, $currency, $validated['amount'], !empty($validated['collection']));
                $metadata['manual_event'] = $booking->status === 'completed' ? 'completed_service' : 'advance';
            }
        }
        if ($isPayment) $metadata['recorded_by_user_id'] = auth()->id();
        if (isset($validated['service_lines'])) {
            abort_unless(($metadata['manual_event'] ?? null) === 'walk_in_sale' && $paymentMethod->is_active
                && $paymentMethod->currency === $currency, 422);
            $items = $validated['service_lines'];
            if (collect($items)->contains(fn ($line) => ($line['discount'] ?? 0) != 0 || ($line['adjustment'] ?? 0) != 0)) {
                abort_unless(\App\Models\ProviderUser::where('provider_id',$providerId)->where('user_id',auth()->id())
                    ->where('role','owner')->where('authority_scope','provider_wide')->exists(),403);
            }
            // Walk-in performer eligibility: a selected professional must hold
            // an active workplace assignment AND an active allocation for
            // EVERY service line they are performing (same canonical
            // relationship the Team/Service details interfaces manage).
            foreach ($items as $line) {
                if (empty($line['specialist_id'])) {
                    continue;
                }
                $allocated = \Illuminate\Support\Facades\DB::table('specialist_service')
                    ->where('specialist_id', $line['specialist_id'])
                    ->where('service_id', $line['service_id'])
                    ->exists();
                $assigned = \App\Models\SpecialistAssignment::where('specialist_id', $line['specialist_id'])
                    ->where('provider_id', $providerId)
                    ->eligible()
                    ->exists();
                abort_unless($allocated && $assigned, 422,
                    'The selected performer is not assigned to one or more selected services.');
            }
            $lines = app(\App\Services\Finance\ServiceLines::class)->capture($providerId,$locationId,$currency,$items,true);
            abort_unless(array_sum(array_column($lines,'amount')) === FinanceAnalyticsService::cents($validated['amount']),
                422, 'The service total has changed. Refresh the sale.');
            $metadata['service_lines'] = $lines;
        }
        $fees = $this->feeEngine->calculateFees((float) $validated['amount'], $paymentMethod);
        
        // Determine payment account
        $paymentAccount = $paymentMethod ? $this->paymentRoutingService->determinePaymentAccount($paymentMethod) : null;

        $transaction = Transaction::create([
            'provider_id'        => $providerId,
            'booking_id'         => $validated['booking_id'] ?? null,
            'customer_id'        => $validated['customer_id'] ?? ($isPayment ? ($booking->customer_id ?? null) : null),
            'payment_method_id'  => $paymentMethodId,
            'payment_account_id' => $paymentAccount?->id,
            'type'               => $validated['type'],
            'gross_amount'       => $fees['gross_amount'],
            'gateway_fee'        => $fees['gateway_fee'],
            'platform_fee'       => $fees['platform_fee'],
            'tax_amount'         => $fees['tax_amount'],
            'net_amount'         => $fees['net_amount'],
            'currency'           => $currency,
            'notes'              => $validated['notes'] ?? null,
            'provider_reference' => $validated['provider_reference'] ?? null,
            'status'             => 'completed',
            'internal_reference' => $reference,
            'paid_at'            => now(),
            'metadata'           => $metadata ?: null,
        ]);

        if ($isPayment) {
            app(JournalPostingService::class)->postForTransaction($transaction);
            if (!\App\Domain\Finance\Journal\JournalEntry::posted()
                ->where('reference_type', Transaction::class)->where('reference_id', (string) $transaction->id)->exists()) {
                throw new \RuntimeException('Manual payment did not produce a posted journal.');
            }
        }

        if (isset($booking) && in_array($transaction->type, ['payment', 'refund'], true)) {
            $booking->setRelation('transactions', $booking->transactions()->where('provider_id', $providerId)
                ->where('status', 'completed')->get());
            $balance = app(BookingObligations::class)->classify($booking);
            if ($balance['remaining'] !== null) {
                $booking->update(['payment_status'=>$balance['payment']]);
                if ($isPayment) {
                    $pending = $booking->paymentRequests()->where('provider_id',$providerId)
                        ->where('status','pending')->where('idempotency_key','like','counter:%')->lockForUpdate()->first();
                    if ($pending) {
                        $matches = $pending->amount == $transaction->gross_amount && $pending->payment_method_id == $paymentMethodId;
                        $pending->update(['status'=>$matches ? 'paid' : 'cancelled','completed_at'=>now()]);
                        if ($matches) $transaction->update(['metadata'=>$metadata + ['payment_request_id'=>$pending->id]]);
                    }
                    if ($booking->status === 'pending_payment' && $balance['advance'] === 0 && $booking->service_id) {
                        $approval = app(\App\Services\BookingConfigurationService::class)
                            ->requiresApproval($booking->service_id,$providerId,$booking->location_id);
                        $booking->update(['status'=>$approval ? 'pending' : 'confirmed']);
                    }
                }
            }
        }

        return response()->json($transaction->load(['booking', 'customer', 'paymentMethod']), 201);
    }

    public function show(Request $request, Transaction $transaction): JsonResponse
    {
        abort_unless(app(\App\Services\ProviderUserAuthorityService::class)
            ->userCanPerformAction($request->attributes->get('provider_id'), $request->user()?->id, 'view_financial_reports', $request->attributes->get('location_id')), 403);
        abort_unless(Transaction::where('provider_id', $request->attributes->get('provider_id'))
            ->atLocation($request->attributes->get('location_id'))->whereKey($transaction->id)->exists(), 404);
        return response()->json($transaction->load(['booking', 'customer', 'paymentMethod', 'provider']));
    }

    /**
     * Today's Summary — metrics for the dashboard.
     */
    public function summary(Request $request): JsonResponse
    {
        $providerId = $request->attributes->get('provider_id');
        if (!$providerId) return response()->json(['message' => 'No provider associated with your account'], 403);
        abort_unless(app(\App\Services\ProviderUserAuthorityService::class)
            ->userCanPerformAction($providerId, $request->user()?->id, 'view_financial_reports', $request->attributes->get('location_id')), 403);

        $request->validate(['date' => 'sometimes|date_format:Y-m-d']);
        $timezone = app(\App\Services\TimezoneResolverService::class)->resolveBusinessTimezoneById($providerId, $request->attributes->get('location_id'));
        $date = $request->query('date', now($timezone)->toDateString());
        $day = \Carbon\CarbonImmutable::parse($date, $timezone);
        $locationId = $request->attributes->get('location_id');

        $todayTransactions = Transaction::where('provider_id', $providerId)
            ->atLocation($locationId)
            ->whereBetween('paid_at', [$day->startOfDay()->utc(), $day->endOfDay()->utc()])
            ->where('status', 'completed')
            ->get();

        $yesterdayTransactions = Transaction::where('provider_id', $providerId)
            ->atLocation($locationId)
            ->whereBetween('paid_at', [$day->subDay()->startOfDay()->utc(), $day->subDay()->endOfDay()->utc()])
            ->where('status', 'completed')
            ->get();

        $current = FinanceAnalyticsService::collections($todayTransactions);
        $previous = FinanceAnalyticsService::collections($yesterdayTransactions);
        $codes = array_unique(array_merge(array_keys($current),array_keys($previous)));
        $empty = ['total_received'=>0,'total_refunds'=>0,'transaction_count'=>0,'average_sale'=>0,'net_recorded'=>0];
        $groups = [];
        foreach ($codes as $code) {
            $values = $current[$code] ?? $empty;
            $comparison = [];
            foreach ($values as $key=>$amount) {
                $prior = $previous[$code][$key] ?? null;
                $comparison[$key] = $prior > 0 && $amount !== null ? round(($amount-$prior)/$prior*100,1) : null;
            }
            $groups[$code] = $values + ['currency'=>$code,'vs_yesterday'=>$comparison];
        }
        $summary = count($groups) === 1 ? reset($groups) : ($groups ? array_fill_keys(array_keys($empty),null) : $empty);
        return response()->json(['date'=>$date,'by_currency'=>$groups] + $summary + ['currency'=>null,'vs_yesterday'=>null]);
    }
}
