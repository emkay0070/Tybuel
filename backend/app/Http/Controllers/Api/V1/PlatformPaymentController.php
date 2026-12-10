<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Payments\PlatformPaymentService;
use App\Services\Payments\FlutterwaveProvider;
use App\Models\Invoice;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

class PlatformPaymentController extends Controller
{
    private PlatformPaymentService $platformPaymentService;

    public function __construct(PlatformPaymentService $platformPaymentService)
    {
        $this->platformPaymentService = $platformPaymentService;
    }

    /**
     * Initialize payment for a subscription invoice.
     * This is used when salon owners pay for their Tybuel subscription.
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function initializeSubscriptionPayment(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'invoice_id'      => 'required|exists:invoices,id',
            'email'           => 'required|email',
            'customer_name'   => 'required|string|max:255',
            'customer_phone'  => 'nullable|string|max:20',
            'gateway_channel' => 'nullable|in:mtn_momo,airtel_money',
        ]);

        // The caller's Organization is resolved server-side (organization.context
        // middleware). Never trust a client-supplied Organization/Provider id.
        $organizationId = $request->attributes->get('organization_id');

        try {
            if ($organizationId) {
                $invoice = Invoice::findOrFail($validated['invoice_id']);

                if ($this->invoiceOrganizationId($invoice) !== $organizationId) {
                    return response()->json([
                        'success' => false,
                        'message' => 'This invoice does not belong to your organisation.',
                    ], 403);
                }
            }

            $result = $this->platformPaymentService->initializeSubscriptionPayment(
                $validated['invoice_id'],
                $validated['email'],
                $validated['customer_name'],
                $validated['customer_phone'] ?? null,
                $validated['gateway_channel'] ?? null
            );

            return response()->json([
                'success'            => true,
                'payment_id'         => $result['payment_id'] ?? null,
                'payment_link'       => $result['payment_link'],
                'reference'          => $result['reference'],
                'provider_reference' => $result['provider_reference'],
                'access_code'        => $result['access_code'] ?? null,
            ], 201);

        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e;
        } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 409);
        } catch (\Exception $e) {
            Log::error('Subscription payment initialization failed', [
                'error' => $e->getMessage(),
                'invoice_id' => $validated['invoice_id'],
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to initialize payment: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Resolve the Organization that owns an invoice: checkout invoices carry it
     * in metadata, renewal/add-on invoices through their subscription.
     */
    private function invoiceOrganizationId(Invoice $invoice): ?string
    {
        if (!empty($invoice->metadata['organization_id'])) {
            return (string) $invoice->metadata['organization_id'];
        }

        return $invoice->subscription?->organization_id;
    }

    /**
     * Verify a subscription payment using the reference.
     * This can be called after payment completion to confirm status.
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function verifySubscriptionPayment(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'reference' => 'required|string',
        ]);

        // Ownership is enforced inside the service against the caller's
        // server-resolved Organization; a redirect or success parameter alone
        // never activates a subscription.
        $organizationId = $request->attributes->get('organization_id');

        try {
            $result = $this->platformPaymentService->verifySubscriptionPayment(
                $validated['reference'],
                $organizationId
            );

            return response()->json($result);

        } catch (AccessDeniedHttpException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 403);
        } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 409);
        } catch (\Exception $e) {
            Log::error('Subscription payment verification failed', [
                'error' => $e->getMessage(),
                'reference' => $validated['reference'],
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Payment verification failed: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Refund a subscription payment.
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function refundSubscriptionPayment(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'invoice_id' => 'required|exists:invoices,id',
            'amount' => 'nullable|numeric|min:0',
        ]);

        try {
            $result = $this->platformPaymentService->refundSubscriptionPayment(
                $validated['invoice_id'],
                $validated['amount'] ?? null
            );

            return response()->json($result);

        } catch (\Exception $e) {
            Log::error('Subscription payment refund failed', [
                'error' => $e->getMessage(),
                'invoice_id' => $validated['invoice_id'],
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Refund failed: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get payment status for an invoice.
     *
     * @param string $invoiceId
     * @return JsonResponse
     */
    public function getInvoicePaymentStatus(Request $request, string $invoiceId): JsonResponse
    {
        $organizationId = $request->attributes->get('organization_id');

        try {
            $invoice = Invoice::with(['payments', 'subscription', 'provider'])->findOrFail($invoiceId);

            if ($organizationId && $this->invoiceOrganizationId($invoice) !== $organizationId) {
                return response()->json([
                    'success' => false,
                    'message' => 'This invoice does not belong to your organisation.',
                ], 403);
            }

            return response()->json([
                'invoice_id' => $invoice->id,
                'invoice_number' => $invoice->invoice_number,
                'status' => $invoice->status,
                'amount' => $invoice->total,
                'currency' => $invoice->currency,
                'payments' => $invoice->payments->map(function ($payment) {
                    return [
                        'status' => $payment->status,
                        'amount' => $payment->amount,
                        'payment_method' => $payment->payment_method,
                        'payment_gateway' => $payment->payment_gateway,
                        'transaction_id' => $payment->transaction_id,
                        'processed_at' => $payment->processed_at,
                    ];
                }),
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to get payment status: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Initialize cash payment for an invoice (creates pending invoice).
     * This is used when a provider pays cash in person.
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function initializeCashPayment(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'invoice_id' => 'required|exists:invoices,id',
        ]);

        try {
            $invoice = Invoice::findOrFail($validated['invoice_id']);

            if ($invoice->status === 'paid') {
                return response()->json([
                    'success' => false,
                    'message' => 'Invoice is already paid',
                ], 400);
            }

            // Mark invoice as pending for cash payment
            $updatedInvoice = app(\App\Services\InvoiceService::class)->markAsPending($invoice->id, 'cash');

            return response()->json([
                'success' => true,
                'message' => 'Cash payment initialized. Awaiting confirmation.',
                'invoice' => $updatedInvoice,
            ], 201);

        } catch (\Exception $e) {
            Log::error('Cash payment initialization failed', [
                'error' => $e->getMessage(),
                'invoice_id' => $validated['invoice_id'],
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to initialize cash payment: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Confirm cash payment for an invoice (admin only).
     * This is used when an admin confirms receipt of cash payment.
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function confirmCashPayment(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'invoice_id' => 'required|exists:invoices,id',
            'reference' => 'nullable|string',
            'notes' => 'nullable|string',
        ]);

        try {
            $confirmationData = [
                'confirmed_by' => auth()->id(),
                'reference' => $validated['reference'] ?? null,
                'notes' => $validated['notes'] ?? null,
            ];

            $invoice = app(\App\Services\InvoiceService::class)->confirmCashPayment(
                $validated['invoice_id'],
                $confirmationData
            );

            return response()->json([
                'success' => true,
                'message' => 'Cash payment confirmed and subscription activated.',
                'invoice' => $invoice,
            ]);

        } catch (\Exception $e) {
            Log::error('Cash payment confirmation failed', [
                'error' => $e->getMessage(),
                'invoice_id' => $validated['invoice_id'],
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to confirm cash payment: ' . $e->getMessage(),
            ], 500);
        }
    }
}
