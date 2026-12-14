<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\PlatformPaymentAuditLog;
use App\Models\PlatformPaymentMethod;
use App\Models\SpecialistInvoicePayment;
use App\Services\InvoiceService;
use App\Services\ManualDepositProofService;
use App\Services\PlatformAuthorizationService;
use App\Services\PlatformPaymentVerificationService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class PlatformPaymentController extends Controller
{
    private InvoiceService $invoiceService;
    private PlatformAuthorizationService $authService;

    public function __construct(InvoiceService $invoiceService, PlatformAuthorizationService $authService)
    {
        $this->invoiceService = $invoiceService;
        $this->authService = $authService;
    }

    /**
     * Get pending invoices awaiting manual verification
     */
    public function getPendingInvoices(Request $request): JsonResponse
    {
        if (!$this->authService->canViewPlatformInvoices($request->user())) {
            return response()->json(['message' => 'Forbidden: Insufficient platform permissions to view invoices.'], 403);
        }

        try {
            $invoices = Invoice::where('status', 'pending')
                ->with('subscription.plan', 'subscription.provider')
                ->with('payments')
                ->orderBy('created_at', 'desc')
                ->get();

            return response()->json([
                'invoices' => $invoices,
                'count' => $invoices->count(),
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to get pending invoices', [
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'message' => 'Failed to get pending invoices',
            ], 500);
        }
    }

    /**
     * Verify manual payment (admin action)
     */
    public function verifyPayment(Request $request, string $invoiceId): JsonResponse
    {
        if (!$this->authService->canVerifyOrRejectInvoices($request->user())) {
            return response()->json(['message' => 'Forbidden: Insufficient platform permissions to verify payment.'], 403);
        }

        $validated = $request->validate([
            'reference' => 'nullable|string',
            'notes' => 'nullable|string',
        ]);

        try {
            $verificationData = [
                'verified_by' => auth()->id(),
                'reference' => $validated['reference'] ?? null,
                'notes' => $validated['notes'] ?? null,
            ];

            $invoice = $this->invoiceService->verifyManualPayment($invoiceId, $verificationData);

            return response()->json([
                'message' => 'Payment verified and subscription activated',
                'invoice' => $invoice,
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to verify payment', [
                'error' => $e->getMessage(),
                'invoice_id' => $invoiceId,
            ]);

            return response()->json([
                'message' => 'Failed to verify payment: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get all platform payment methods for administration (active and disabled)
     */
    public function getPaymentMethods(Request $request): JsonResponse
    {
        $user = $request->user();
        if (!$this->authService->canViewPlatformInvoices($user) && !$this->authService->canManagePaymentMethods($user)) {
            return response()->json(['message' => 'Forbidden: Insufficient platform permissions to view payment methods.'], 403);
        }

        try {
            $paymentMethods = PlatformPaymentMethod::orderBy('sort_order')
                ->orderBy('name')
                ->get();

            return response()->json([
                'payment_methods' => $paymentMethods,
                'permissions'     => [
                    'can_view_invoices'           => $this->authService->canViewPlatformInvoices($user),
                    'can_verify_reject'           => $this->authService->canVerifyOrRejectInvoices($user),
                    'can_manage_payment_methods'  => $this->authService->canManagePaymentMethods($user),
                    'can_view_method_details'     => $this->authService->canViewPaymentMethodDetails($user),
                ],
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to get payment methods', [
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'message' => 'Failed to get payment methods',
            ], 500);
        }
    }

    /**
     * Get payment method details (decrypted for admin use)
     */
    public function getPaymentMethodDetails(Request $request, string $id): JsonResponse
    {
        if (!$this->authService->canViewPaymentMethodDetails($request->user())) {
            return response()->json(['message' => 'Forbidden: Insufficient platform permissions to view payment method details.'], 403);
        }

        try {
            $paymentMethod = PlatformPaymentMethod::findOrFail($id);

            return response()->json([
                'payment_method' => $paymentMethod,
                'details' => $paymentMethod->details, // Decrypted automatically by Laravel
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to get payment method details', [
                'error' => $e->getMessage(),
                'payment_method_id' => $id,
            ]);

            return response()->json([
                'message' => 'Failed to get payment method details',
            ], 500);
        }
    }

    /**
     * Create a platform payment method (admin only).
     */
    public function storePaymentMethod(
        Request $request,
        PlatformPaymentVerificationService $verificationService
    ): JsonResponse {
        if (!$this->authService->canManagePaymentMethods($request->user())) {
            return response()->json(['message' => 'Forbidden: Insufficient platform permissions to create payment methods.'], 403);
        }

        $validated = $request->validate([
            'name'              => 'required|string|max:120',
            'type'              => 'required|string|max:64|unique:platform_payment_methods,type',
            'method_category'   => 'required|string|in:' . implode(',', PlatformPaymentMethod::MANUAL_CATEGORIES),
            'verification_mode' => 'nullable|string|in:manual,automatic,webhook',
            'currency'          => 'nullable|string|in:UGX',
            'recipient_name'    => 'nullable|string|max:255',
            'destination'       => 'nullable|string|max:255',
            'instructions'      => 'nullable|string|max:2000',
            'description'       => 'nullable|string|max:500',
            'sort_order'        => 'nullable|integer|min:0',
            'is_active'         => 'boolean',
        ]);

        $verificationMode = $validated['verification_mode'] ?? 'manual';
        $isActive = (bool) ($validated['is_active'] ?? false);
        $recipient = trim((string) ($validated['recipient_name'] ?? ''));
        $destination = trim((string) ($validated['destination'] ?? ''));

        if ($verificationMode === 'manual' && $isActive && ($recipient === '' || $destination === '')) {
            return response()->json([
                'message' => 'Cannot enable a manual payment method without a recipient_name and destination.',
            ], 422);
        }

        $paymentMethod = PlatformPaymentMethod::create([
            'name'              => $validated['name'],
            'type'              => $validated['type'],
            'method_category'   => $validated['method_category'],
            'verification_mode' => $verificationMode,
            'currency'          => $validated['currency'] ?? 'UGX',
            'recipient_name'    => $recipient !== '' ? $recipient : null,
            'destination'       => $destination !== '' ? $destination : null,
            'instructions'      => $validated['instructions'] ?? null,
            'description'       => $validated['description'] ?? null,
            'sort_order'        => $validated['sort_order'] ?? 0,
            'is_active'         => $isActive,
        ]);

        $verificationService->recordMethodAudit(
            $request->user(),
            PlatformPaymentAuditLog::ACTION_METHOD_CREATED,
            $paymentMethod
        );

        return response()->json([
            'message'        => 'Payment method created',
            'payment_method' => $paymentMethod,
        ], 201);
    }

    /**
     * Update platform payment method details (admin only)
     */
    public function updatePaymentMethod(
        Request $request,
        string $id,
        PlatformPaymentVerificationService $verificationService
    ): JsonResponse {
        if (!$this->authService->canManagePaymentMethods($request->user())) {
            return response()->json(['message' => 'Forbidden: Insufficient platform permissions to update payment methods.'], 403);
        }

        $validated = $request->validate([
            'name'              => 'sometimes|string|max:120',
            'method_category'   => 'sometimes|nullable|string|in:' . implode(',', PlatformPaymentMethod::MANUAL_CATEGORIES),
            'currency'          => 'sometimes|string|in:UGX',
            'recipient_name'    => 'sometimes|nullable|string|max:255',
            'destination'       => 'sometimes|nullable|string|max:255',
            'instructions'      => 'sometimes|nullable|string|max:2000',
            'description'       => 'sometimes|nullable|string|max:500',
            'sort_order'        => 'sometimes|integer|min:0',
            'is_active'         => 'boolean',
        ]);

        try {
            $paymentMethod = PlatformPaymentMethod::findOrFail($id);
            $wasActive = (bool) $paymentMethod->is_active;

            $nextActive = array_key_exists('is_active', $validated)
                ? (bool) $validated['is_active']
                : $wasActive;
            $nextRecipient = array_key_exists('recipient_name', $validated)
                ? trim((string) ($validated['recipient_name'] ?? ''))
                : trim((string) ($paymentMethod->recipient_name ?? ''));
            $nextDestination = array_key_exists('destination', $validated)
                ? trim((string) ($validated['destination'] ?? ''))
                : trim((string) ($paymentMethod->destination ?? ''));

            if ($paymentMethod->verification_mode === 'manual' && $nextActive && ($nextRecipient === '' || $nextDestination === '')) {
                return response()->json([
                    'message' => 'Cannot enable a manual payment method without a recipient_name and destination.',
                ], 422);
            }

            $paymentMethod->update([
                'name'            => $validated['name'] ?? $paymentMethod->name,
                'method_category' => array_key_exists('method_category', $validated) ? $validated['method_category'] : $paymentMethod->method_category,
                'currency'        => $validated['currency'] ?? $paymentMethod->currency ?? 'UGX',
                'recipient_name'  => $nextRecipient !== '' ? $nextRecipient : null,
                'destination'     => $nextDestination !== '' ? $nextDestination : null,
                'instructions'    => array_key_exists('instructions', $validated) ? $validated['instructions'] : $paymentMethod->instructions,
                'description'     => array_key_exists('description', $validated) ? $validated['description'] : $paymentMethod->description,
                'sort_order'      => $validated['sort_order'] ?? $paymentMethod->sort_order,
                'is_active'       => $nextActive,
            ]);

            $action = $wasActive !== $nextActive
                ? PlatformPaymentAuditLog::ACTION_METHOD_STATUS_CHANGED
                : PlatformPaymentAuditLog::ACTION_METHOD_UPDATED;

            $verificationService->recordMethodAudit($request->user(), $action, $paymentMethod->fresh(), [
                'was_active' => $wasActive,
            ]);

            return response()->json([
                'message'        => 'Payment method updated',
                'payment_method' => $paymentMethod->fresh(),
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to update payment method', [
                'error' => $e->getMessage(),
                'payment_method_id' => $id,
            ]);

            return response()->json([
                'message' => 'Failed to update payment method: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get invoice details (Organization billing domain).
     *
     * Explicitly domain-aware: a Specialist invoice identifier submitted here is
     * resolved as NOT FOUND (404) rather than producing a server error.
     */
    public function getInvoice(
        Request $request,
        string $invoiceId,
        PlatformPaymentVerificationService $verificationService
    ): JsonResponse {
        if (!$this->authService->canViewPlatformInvoices($request->user())) {
            return response()->json(['message' => 'Forbidden: Insufficient platform permissions to view invoice.'], 403);
        }

        try {
            return response()->json(
                $verificationService->getInvoiceDetail(
                    PlatformPaymentVerificationService::DOMAIN_ORGANIZATION,
                    $invoiceId
                )
            );
        } catch (NotFoundHttpException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }
    }

    /**
     * Get invoice details for an explicit billing domain (organization|specialist).
     * Domain-aware resolution returns 404 for unknown domains or mismatched identifiers
     * instead of a server error.
     */
    public function getInvoiceDomain(
        Request $request,
        string $domain,
        string $invoiceId,
        PlatformPaymentVerificationService $verificationService
    ): JsonResponse {
        if (!$this->authService->canViewPlatformInvoices($request->user())) {
            return response()->json(['message' => 'Forbidden: Insufficient platform permissions to view invoice.'], 403);
        }

        if (!in_array($domain, [PlatformPaymentVerificationService::DOMAIN_ORGANIZATION, PlatformPaymentVerificationService::DOMAIN_SPECIALIST], true)) {
            return response()->json(['message' => 'Invalid billing domain.'], 404);
        }

        try {
            return response()->json($verificationService->getInvoiceDetail($domain, $invoiceId));
        } catch (NotFoundHttpException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }
    }

    /**
     * Unified administrative invoice directory across BOTH billing domains.
     */
    public function listInvoices(
        Request $request,
        PlatformPaymentVerificationService $verificationService
    ): JsonResponse {
        if (!$this->authService->canViewPlatformInvoices($request->user())) {
            return response()->json(['message' => 'Forbidden: Insufficient platform permissions to view invoices.'], 403);
        }

        $validated = $request->validate([
            'domain'   => 'nullable|in:organization,specialist,all',
            'status'   => 'nullable|string|max:32',
            'currency' => 'nullable|string|max:8',
            'search'   => 'nullable|string|max:120',
            'date_from' => 'nullable|date',
            'date_to'   => 'nullable|date',
            'page'     => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:50',
        ]);

        return response()->json($verificationService->getInvoiceList($validated));
    }

    /**
     * Reconciliation queue: received funds whose entitlement activation is blocked
     * or was administratively resolved.
     */
    public function reconciliationQueue(
        Request $request,
        PlatformPaymentVerificationService $verificationService
    ): JsonResponse {
        if (!$this->authService->canViewPlatformInvoices($request->user())) {
            return response()->json(['message' => 'Forbidden: Insufficient platform permissions to view the reconciliation queue.'], 403);
        }

        $validated = $request->validate([
            'domain'   => 'nullable|in:organization,specialist,all',
            'status'   => 'nullable|in:outstanding,requires_resolution,resolved,all',
            'page'     => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:50',
        ]);

        return response()->json($verificationService->getReconciliationQueue($validated));
    }

    /**
     * Record an administrative financial-resolution outcome. Evidence-only:
     * never moves money, refunds, credits or activates entitlements.
     */
    public function resolveReconciliation(
        Request $request,
        string $domain,
        string $paymentId,
        PlatformPaymentVerificationService $verificationService
    ): JsonResponse {
        $admin = $request->user();
        if (!$this->authService->canVerifyOrRejectInvoices($admin)) {
            return response()->json(['message' => 'Forbidden: Insufficient platform permissions to resolve reconciliation entries.'], 403);
        }

        $validated = $request->validate([
            'resolution_outcome' => 'required|string|in:resolved,dismissed',
            'resolution_notes'   => 'required|string|max:2000',
        ]);

        try {
            return response()->json($verificationService->resolveReconciliation($domain, $paymentId, $admin, $validated));
        } catch (NotFoundHttpException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        } catch (ConflictHttpException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }
    }

    /**
     * Reject manual payment
     */
    public function rejectPayment(
        Request $request,
        string $invoiceId,
        PlatformPaymentVerificationService $verificationService
    ): JsonResponse {
        if (!$this->authService->canVerifyOrRejectInvoices($request->user())) {
            return response()->json(['message' => 'Forbidden: Insufficient platform permissions to reject payment.'], 403);
        }

        $validated = $request->validate([
            'reason' => 'required|string',
        ]);

        try {
            $pendingManual = InvoicePayment::on($verificationService->adminConnection())
                ->where('invoice_id', $invoiceId)
                ->where('status', InvoicePayment::STATUS_PENDING_VERIFICATION)
                ->latest('created_at')
                ->first();

            if ($pendingManual) {
                $res = $verificationService->rejectPayment('organization', $pendingManual->id, $request->user(), [
                    'rejection_reason' => $validated['reason'],
                ]);

                return response()->json([
                    'message' => $res['message'],
                    'detail'  => $res['detail'],
                ]);
            }

            $invoice = $this->invoiceService->markAsFailed($invoiceId, $validated['reason']);

            return response()->json([
                'message' => 'Payment rejected',
                'invoice' => $invoice,
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to reject payment', [
                'error' => $e->getMessage(),
                'invoice_id' => $invoiceId,
            ]);

            return response()->json([
                'message' => 'Failed to reject payment: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Stream private proof of payment for authorized platform administrators.
     */
    public function downloadProof(
        Request $request,
        string $domain,
        string $paymentId,
        ManualDepositProofService $proofService,
        PlatformPaymentVerificationService $verificationService
    ) {
        if (!$this->authService->canViewPlatformInvoices($request->user())) {
            return response()->json(['message' => 'Forbidden: Insufficient platform permissions to view payment proof.'], 403);
        }

        $conn = $verificationService->adminConnection();

        if ($domain === 'organization') {
            $payment = InvoicePayment::on($conn)->findOrFail($paymentId);
            return $proofService->stream($payment->proof_reference, 'org-proof-' . $payment->id);
        }

        if ($domain === 'specialist') {
            $payment = SpecialistInvoicePayment::on($conn)->findOrFail($paymentId);
            return $proofService->stream($payment->proof_reference, 'specialist-proof-' . $payment->id);
        }

        return response()->json(['message' => 'Invalid billing domain.'], 404);
    }

    /**
     * Authoritative revenue & pending overview metrics grouped by currency.
     */
    public function overview(
        Request $request,
        PlatformPaymentVerificationService $verificationService
    ): JsonResponse {
        $user = $request->user();
        if (!$this->authService->canViewPlatformInvoices($user)) {
            return response()->json(['message' => 'Forbidden: Insufficient platform permissions to view payment overview.'], 403);
        }

        return response()->json([
            'overview'    => $verificationService->getOverviewMetrics(),
            'permissions' => [
                'can_view_invoices'          => true,
                'can_verify_reject'          => $this->authService->canVerifyOrRejectInvoices($user),
                'can_manage_payment_methods' => $this->authService->canManagePaymentMethods($user),
                'can_view_method_details'    => $this->authService->canViewPaymentMethodDetails($user),
            ],
        ]);
    }

    /**
     * Unified paginated manual-deposit review queue across Organization & Specialist billing.
     */
    public function reviewQueue(
        Request $request,
        PlatformPaymentVerificationService $verificationService
    ): JsonResponse {
        if (!$this->authService->canViewPlatformInvoices($request->user())) {
            return response()->json(['message' => 'Forbidden: Insufficient platform permissions to view review queue.'], 403);
        }

        $validated = $request->validate([
            'status'            => 'nullable|in:pending_verification,verified,rejected,requires_resolution,all',
            'domain'            => 'nullable|in:organization,specialist,all',
            'payment_method_id' => 'nullable|uuid',
            'currency'          => 'nullable|string|max:8',
            'environment'       => 'nullable|in:manual,sandbox,production,unclassified,all',
            'date_from'         => 'nullable|date',
            'date_to'           => 'nullable|date',
            'search'            => 'nullable|string|max:120',
            'page'              => 'nullable|integer|min:1',
            'per_page'          => 'nullable|integer|min:1|max:50',
        ]);

        return response()->json($verificationService->getReviewQueue($validated));
    }

    /**
     * Full administrative review detail for a submitted payment.
     */
    public function reviewDetail(
        Request $request,
        string $domain,
        string $paymentId,
        PlatformPaymentVerificationService $verificationService
    ): JsonResponse {
        if (!$this->authService->canViewPlatformInvoices($request->user())) {
            return response()->json(['message' => 'Forbidden: Insufficient platform permissions to inspect payment submission.'], 403);
        }

        try {
            return response()->json($verificationService->getPaymentReviewDetail($domain, $paymentId));
        } catch (NotFoundHttpException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }
    }

    /**
     * Atomically approve a manual deposit submission and activate purchased entitlements.
     */
    public function approveSubmission(
        Request $request,
        string $domain,
        string $paymentId,
        PlatformPaymentVerificationService $verificationService
    ): JsonResponse {
        $admin = $request->user();
        if (!$this->authService->canVerifyOrRejectInvoices($admin)) {
            return response()->json(['message' => 'Forbidden: Insufficient platform permissions to approve payment submissions.'], 403);
        }

        $validated = $request->validate([
            'verified_amount'          => 'required|numeric|min:0.01',
            'confirmed_funds_received' => 'required|boolean|accepted',
            'verification_notes'       => 'nullable|string|max:2000',
        ]);

        try {
            $result = $verificationService->approvePayment($domain, $paymentId, $admin, $validated);
            return response()->json($result);
        } catch (NotFoundHttpException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        } catch (ConflictHttpException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }
    }

    /**
     * Reject an unverified manual deposit submission while preserving existing customer subscriptions.
     */
    public function rejectSubmission(
        Request $request,
        string $domain,
        string $paymentId,
        PlatformPaymentVerificationService $verificationService
    ): JsonResponse {
        $admin = $request->user();
        if (!$this->authService->canVerifyOrRejectInvoices($admin)) {
            return response()->json(['message' => 'Forbidden: Insufficient platform permissions to reject payment submissions.'], 403);
        }

        $validated = $request->validate([
            'rejection_reason'   => 'required|string|max:1000',
            'verification_notes' => 'nullable|string|max:2000',
        ]);

        try {
            $result = $verificationService->rejectPayment($domain, $paymentId, $admin, $validated);
            return response()->json($result);
        } catch (NotFoundHttpException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        } catch (ConflictHttpException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }
    }

    /**
     * Paginated audit history for platform payment & method operations.
     */
    public function auditLogs(
        Request $request,
        PlatformPaymentVerificationService $verificationService
    ): JsonResponse {
        if (!$this->authService->canViewPlatformInvoices($request->user())) {
            return response()->json(['message' => 'Forbidden: Insufficient platform permissions to view audit history.'], 403);
        }

        $validated = $request->validate([
            'domain'   => 'nullable|in:organization,specialist,platform,all',
            'action'   => 'nullable|string|max:64',
            'page'     => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:50',
        ]);

        return response()->json($verificationService->listAuditLogs($validated));
    }
}
