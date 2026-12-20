<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Transaction;
use App\Models\PaymentMethod;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;
use App\Services\FeeEngine;
use App\Services\Payments\PaymentRoutingService;
use App\Domain\Finance\Journal\JournalPostingService;
use Illuminate\Support\Facades\DB;

class TransactionController extends Controller
{
    protected FeeEngine $feeEngine;
    protected PaymentRoutingService $paymentRoutingService;

    public function __construct(FeeEngine $feeEngine, PaymentRoutingService $paymentRoutingService)
    {
        $this->feeEngine = $feeEngine;
        $this->paymentRoutingService = $paymentRoutingService;
    }

    public function index(Request $request): JsonResponse
    {
        $providerId = $request->attributes->get('provider_id');
        if (!$providerId) return response()->json(['message' => 'No provider associated with your account'], 403);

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
            return response()->json(compact('from', 'to', 'zone', 'rows'));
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
            'booking_id'        => 'nullable|exists:bookings,id',
            'customer_id'       => 'nullable|exists:customers,id',
            'payment_method_id' => 'nullable|exists:payment_methods,id',
            'payment_method'    => 'nullable|string',
            'type'              => 'required|in:payment,refund,adjustment',
            'amount'            => 'required|numeric|min:0|decimal:0,2',
            'currency'          => 'sometimes|string|regex:/^[A-Z]{3}$/',
            'idempotency_key'   => 'required_if:type,payment|uuid',
            'sale_event'        => ['sometimes', 'in:walk_in_sale', \Illuminate\Validation\Rule::prohibitedIf(
                $request->filled('booking_id') || $request->input('type') !== 'payment'
            )],
            'notes'             => 'nullable|string',
            'provider_reference'=> 'nullable|string',
        ]);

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
                $metadata['manual_event'] = 'advance';
                if ($booking->status === 'completed') {
                    $booking->setRelation('transactions', $booking->transactions()->where('provider_id', $providerId)
                        ->where('status', 'completed')->get());
                    $due = app(\App\Services\OperationalDashboardService::class)->outstanding(collect([$booking]));
                    if ($due !== null && $due >= (float) $validated['amount']
                        && ($booking->payment_snapshot['currency'] ?? null) === $currency) {
                        $metadata['manual_event'] = 'completed_service';
                    }
                }
            }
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
            $dashboard = app(\App\Services\OperationalDashboardService::class);
            $due = $dashboard->outstanding(collect([$booking]));
            if ($due !== null && $dashboard->bookingValue($booking) !== null) {
                $booking->update(['payment_status' => $due <= 0 ? 'paid' :
                    ($due >= $dashboard->bookingValue($booking) ? 'refunded' : 'partially_paid')]);
            }
        }

        return response()->json($transaction->load(['booking', 'customer', 'paymentMethod']), 201);
    }

    public function show(Request $request, Transaction $transaction): JsonResponse
    {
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

        $totalReceived     = $todayTransactions->where('type', 'payment')->sum('gross_amount');
        $totalRefunds      = $todayTransactions->where('type', 'refund')->sum(fn ($refund) => abs((float) $refund->gross_amount));
        $transactionCount  = $todayTransactions->where('type', 'payment')->count();
        $averageSale       = $transactionCount > 0 ? $totalReceived / $transactionCount : 0;

        $prevReceived      = $yesterdayTransactions->where('type', 'payment')->sum('gross_amount');
        $prevRefunds       = $yesterdayTransactions->where('type', 'refund')->sum(fn ($refund) => abs((float) $refund->gross_amount));
        $prevCount         = $yesterdayTransactions->where('type', 'payment')->count();

        return response()->json([
            'date'              => $date,
            'total_received'    => $totalReceived,
            'transaction_count' => $transactionCount,
            'average_sale'      => round($averageSale, 0),
            'total_refunds'     => $totalRefunds,
            'vs_yesterday'      => [
                'total_received'    => $prevReceived > 0 ? round((($totalReceived - $prevReceived) / $prevReceived) * 100, 1) : null,
                'transaction_count' => $prevCount > 0 ? round((($transactionCount - $prevCount) / $prevCount) * 100, 1) : null,
                'average_sale'      => $prevCount > 0 && $prevReceived > 0 ? round(($averageSale - ($prevCount > 0 ? $prevReceived / $prevCount : 0)) / ($prevCount > 0 ? $prevReceived / $prevCount : 1) * 100, 1) : null,
                'total_refunds'     => $prevRefunds > 0 ? round((($totalRefunds - $prevRefunds) / $prevRefunds) * 100, 1) : null,
            ],
        ]);
    }
}
