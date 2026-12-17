<?php

namespace App\Services;

use App\Models\BillingEvent;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\PlatformPaymentAuditLog;
use App\Models\PlatformPaymentMethod;
use App\Models\PlatformPaymentReference;
use App\Models\Specialist;
use App\Models\SpecialistInvoice;
use App\Models\SpecialistInvoicePayment;
use App\Models\SpecialistSubscription;
use App\Models\Subscription;
use App\Models\User;
use App\Support\TenantBootstrap;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * PlatformPaymentVerificationService
 *
 * Unified administrative payment review, metrics, audit, and concurrency-safe
 * atomic settlement for BOTH Organization (`invoice_payments`) and
 * Independent Specialist (`specialist_invoice_payments`) manual deposits.
 *
 * Uses `TenantBootstrap::connectionName()` for authorized cross-tenant admin
 * queries and single-connection transactions while strictly honoring billing
 * domain separation and shared `platform_payment_references` settlement uniqueness.
 */
class PlatformPaymentVerificationService
{
    public const DOMAIN_ORGANIZATION = PlatformPaymentReference::DOMAIN_ORGANIZATION;
    public const DOMAIN_SPECIALIST   = PlatformPaymentReference::DOMAIN_SPECIALIST;
    public const RESOLUTION_REQUIRED = 'requires_manual_resolution';
    public const RESOLUTION_RECORDED = 'resolution_recorded';

    public function __construct(
        private readonly ManualDepositReferenceService $referenceService,
        private readonly SubscriptionService $subscriptionService,
        private readonly SpecialistSubscriptionService $specialistSubscriptionService,
        private readonly CapabilityResolver $capabilityResolver
    ) {}

    public function adminConnection(): string
    {
        return TenantBootstrap::connectionName();
    }

    /**
     * Authoritative overview metrics grouped by currency (never merges currencies
     * and never counts pending invoices as received revenue).
     */
    public function getOverviewMetrics(): array
    {
        $conn = $this->adminConnection();
        $db = DB::connection($conn);

        $orgPendingCount = (int) $db->table('invoice_payments')
            ->where('status', InvoicePayment::STATUS_PENDING_VERIFICATION)
            ->count();
        $specPendingCount = (int) $db->table('specialist_invoice_payments')
            ->where('status', SpecialistInvoicePayment::STATUS_PENDING_VERIFICATION)
            ->count();

        $orgRejectedCount = (int) $db->table('invoice_payments')
            ->where('status', InvoicePayment::STATUS_REJECTED)
            ->count();
        $specRejectedCount = (int) $db->table('specialist_invoice_payments')
            ->where('status', SpecialistInvoicePayment::STATUS_REJECTED)
            ->count();

        $resolutionRequiredCount = (int) $db->table('invoice_payments')
            ->where('resolution_status', self::RESOLUTION_REQUIRED)
            ->count()
            + (int) $db->table('specialist_invoice_payments')
                ->where('resolution_status', self::RESOLUTION_REQUIRED)
                ->count();

        $pendingGatewayCount = (int) $db->table('invoice_payments')
            ->whereNotNull('payment_gateway')
            ->where('status', InvoicePayment::STATUS_AWAITING_PAYMENT)
            ->count()
            + (int) $db->table('specialist_invoice_payments')
                ->whereNotNull('payment_gateway')
                ->where('status', SpecialistInvoicePayment::STATUS_AWAITING_PAYMENT)
                ->count();

        $reconciliationResolvedCount = (int) $db->table('invoice_payments')
            ->where('resolution_status', self::RESOLUTION_RECORDED)
            ->count()
            + (int) $db->table('specialist_invoice_payments')
                ->where('resolution_status', self::RESOLUTION_RECORDED)
                ->count();

        $isSandboxGateway = str_contains(
            strtolower((string) config('services.flutterwave.base_url', '')),
            'sandbox'
        );

        $pendingExpected = $this->aggregateByCurrency($conn, InvoicePayment::STATUS_PENDING_VERIFICATION, SpecialistInvoicePayment::STATUS_PENDING_VERIFICATION, 'amount', 'expected_amount');
        $verifiedRevenue = $this->aggregateByCurrency(
            $conn,
            InvoicePayment::STATUS_VERIFIED,
            SpecialistInvoicePayment::STATUS_VERIFIED,
            'COALESCE(verified_amount, amount)',
            'COALESCE(verified_amount, expected_amount)',
            $isSandboxGateway ? 'exclude_sandbox' : 'all'
        );
        $sandboxVerifiedRevenue = $isSandboxGateway
            ? $this->aggregateByCurrency(
                $conn,
                InvoicePayment::STATUS_VERIFIED,
                SpecialistInvoicePayment::STATUS_VERIFIED,
                'COALESCE(verified_amount, amount)',
                'COALESCE(verified_amount, expected_amount)',
                'only_sandbox'
            )
            : [];

        return [
            'pending_count'                        => $orgPendingCount + $specPendingCount,
            'organization_pending_count'           => $orgPendingCount,
            'specialist_pending_count'             => $specPendingCount,
            'rejected_count'                       => $orgRejectedCount + $specRejectedCount,
            'resolution_required_count'            => $resolutionRequiredCount,
            'reconciliation_resolved_count'        => $reconciliationResolvedCount,
            'pending_gateway_count'                => $pendingGatewayCount,
            'is_sandbox_gateway'                   => $isSandboxGateway,
            'gateway_environment'                  => $isSandboxGateway ? 'sandbox' : 'live',
            'app_environment'                      => app()->environment(),
            'pending_expected_by_currency'         => $pendingExpected,
            'verified_revenue_by_currency'         => $verifiedRevenue,
            'unresolved_funds_by_currency'         => $this->aggregateResolutionByCurrency(
                $conn,
                self::RESOLUTION_REQUIRED,
                'COALESCE(verified_amount, amount)',
                'COALESCE(verified_amount, expected_amount)'
            ),
            'sandbox_verified_revenue_by_currency' => $sandboxVerifiedRevenue,
        ];
    }

    /**
     * Authoritative SQL-paginated unified review queue combining Organization and
     * Specialist manual deposit submissions without loading full history into memory.
     */
    public function getReviewQueue(array $filters = []): array
    {
        $conn = $this->adminConnection();
        $db = DB::connection($conn);

        $statusFilter = (string) ($filters['status'] ?? 'pending_verification');
        $domainFilter = (string) ($filters['domain'] ?? 'all');
        $methodFilter = !empty($filters['payment_method_id']) ? (string) $filters['payment_method_id'] : null;
        $currencyFilter = !empty($filters['currency']) ? strtoupper((string) $filters['currency']) : null;
        $environmentFilter = !empty($filters['environment']) && $filters['environment'] !== 'all'
            ? (string) $filters['environment']
            : null;
        $dateFrom = !empty($filters['date_from']) ? Carbon::parse($filters['date_from'])->startOfDay()->toDateTimeString() : null;
        $dateTo = !empty($filters['date_to']) ? Carbon::parse($filters['date_to'])->endOfDay()->toDateTimeString() : null;
        $search = isset($filters['search']) ? trim((string) $filters['search']) : '';
        $perPage = max(1, min(50, (int) ($filters['per_page'] ?? 15)));
        $page = max(1, (int) ($filters['page'] ?? 1));
        $offset = ($page - 1) * $perPage;

        $orgSql = "
            SELECT
                ip.id::text AS id,
                'organization'::text AS billing_domain,
                inv.id::text AS invoice_id,
                inv.invoice_number AS invoice_number,
                inv.status AS invoice_status,
                COALESCE(org.id::text, sub.organization_id::text, '') AS customer_id,
                COALESCE(org.name, prov.display_name, 'Organization') AS customer_name,
                COALESCE(org.email, owner_u.email, '') AS customer_email,
                curr_plan.name AS current_package_name,
                COALESCE(req_plan.name, curr_plan.name) AS requested_package_name,
                COALESCE(inv.billing_purpose, inv.metadata::jsonb->>'billing_purpose', inv.metadata::jsonb->>'kind', 'subscription_payment') AS billing_purpose,
                COALESCE(inv.metadata::jsonb->>'billing_cycle', sub.billing_cycle, 'monthly') AS billing_cycle,
                ip.amount AS expected_amount,
                ip.verified_amount AS verified_amount,
                ip.currency AS currency,
                ip.platform_payment_method_id::text AS payment_method_id,
                COALESCE(ip.payment_method_name_snapshot, pm.name, ip.payment_method) AS payment_method_name,
                COALESCE(ip.method_category_snapshot, pm.method_category) AS method_category,
                COALESCE(ip.recipient_name_snapshot, pm.recipient_name) AS recipient_name_snapshot,
                COALESCE(ip.destination_snapshot, pm.destination) AS destination_snapshot,
                ip.payer_name AS payer_name,
                ip.payer_contact AS payer_contact,
                COALESCE(ip.external_reference, ip.transaction_id) AS external_reference,
                ip.customer_notes AS customer_notes,
                CASE WHEN ip.proof_reference IS NOT NULL AND ip.proof_reference <> '' THEN true ELSE false END AS has_proof,
                COALESCE(ip.submitted_at, ip.created_at) AS submitted_at,
                ip.verified_at AS verified_at,
                verifier_u.name AS verified_by_name,
                ip.payment_gateway AS payment_gateway,
                ip.transaction_id AS transaction_id,
                CASE
                    WHEN ip.payment_gateway IS NULL THEN 'manual'
                    WHEN ip.gateway_response IS NULL THEN 'unclassified'
                    WHEN LOWER(ip.gateway_response::text) LIKE '%\"mode\": \"test\"%' OR LOWER(ip.gateway_response::text) LIKE '%\"mode\":\"test\"%' OR LOWER(ip.gateway_response::text) LIKE '%\"environment\": \"sandbox\"%' OR LOWER(ip.gateway_response::text) LIKE '%\"environment\":\"sandbox\"%' THEN 'sandbox'
                    WHEN LOWER(ip.gateway_response::text) LIKE '%\"mode\": \"live\"%' OR LOWER(ip.gateway_response::text) LIKE '%\"mode\":\"live\"%' OR LOWER(ip.gateway_response::text) LIKE '%\"mode\": \"production\"%' OR LOWER(ip.gateway_response::text) LIKE '%\"mode\":\"production\"%' THEN 'production'
                    ELSE 'unclassified'
                END AS payment_environment,
                CASE
                    WHEN ip.payment_gateway IS NOT NULL AND ip.status IN ('completed', 'verified') THEN 'gateway_verified'
                    WHEN ip.payment_gateway IS NOT NULL AND ip.status IN ('pending', 'pending_verification') THEN 'pending_gateway'
                    WHEN ip.payment_gateway IS NOT NULL AND ip.status IN ('failed', 'cancelled') THEN 'gateway_failed'
                    WHEN ip.status = 'completed' THEN 'verified'
                    ELSE ip.status
                END AS verification_status,
                ip.rejection_reason AS rejection_reason,
                ip.verification_notes AS verification_notes,
                ip.resolution_status AS resolution_status,
                ip.resolution_reason AS resolution_reason
            FROM invoice_payments ip
            INNER JOIN invoices inv ON inv.id = ip.invoice_id
            LEFT JOIN subscriptions sub ON sub.id = inv.subscription_id
            LEFT JOIN providers prov ON prov.id = inv.provider_id
            LEFT JOIN organizations org ON org.id = COALESCE(sub.organization_id, prov.organization_id)
            LEFT JOIN users owner_u ON owner_u.id = org.owner_user_id
            LEFT JOIN plans curr_plan ON curr_plan.id = sub.plan_id
            LEFT JOIN plans req_plan ON req_plan.id::text = COALESCE(inv.metadata::jsonb->>'target_plan_id', inv.metadata::jsonb->>'plan_id')
            LEFT JOIN platform_payment_methods pm ON pm.id = ip.platform_payment_method_id
            LEFT JOIN users verifier_u ON verifier_u.id = ip.verified_by
            WHERE (
                ((ip.platform_payment_method_id IS NOT NULL OR ip.payment_gateway IS NULL) AND ip.status IN ('pending_verification', 'completed', 'rejected'))
                OR (ip.payment_gateway IS NOT NULL AND ip.status IN ('pending', 'pending_verification', 'completed', 'verified', 'failed', 'cancelled'))
            )
        ";

        $specSql = "
            SELECT
                sip.id::text AS id,
                'specialist'::text AS billing_domain,
                sinv.id::text AS invoice_id,
                sinv.invoice_number AS invoice_number,
                sinv.status AS invoice_status,
                spec.id::text AS customer_id,
                spec.name AS customer_name,
                COALESCE(spec.email, '') AS customer_email,
                curr_plan.name AS current_package_name,
                req_plan.name AS requested_package_name,
                sinv.billing_purpose AS billing_purpose,
                sinv.billing_cycle AS billing_cycle,
                sip.expected_amount AS expected_amount,
                sip.verified_amount AS verified_amount,
                sip.currency AS currency,
                sip.platform_payment_method_id::text AS payment_method_id,
                COALESCE(sip.payment_method_name_snapshot, pm.name) AS payment_method_name,
                COALESCE(sip.method_category_snapshot, pm.method_category) AS method_category,
                COALESCE(sip.recipient_name_snapshot, pm.recipient_name) AS recipient_name_snapshot,
                COALESCE(sip.destination_snapshot, pm.destination) AS destination_snapshot,
                sip.payer_name AS payer_name,
                sip.payer_contact AS payer_contact,
                sip.external_reference AS external_reference,
                sip.customer_notes AS customer_notes,
                CASE WHEN sip.proof_reference IS NOT NULL AND sip.proof_reference <> '' THEN true ELSE false END AS has_proof,
                COALESCE(sip.submitted_at, sip.created_at) AS submitted_at,
                sip.verified_at AS verified_at,
                verifier_u.name AS verified_by_name,
                sip.payment_gateway AS payment_gateway,
                sip.transaction_id AS transaction_id,
                CASE
                    WHEN sip.payment_gateway IS NULL THEN 'manual'
                    WHEN sip.gateway_response IS NULL THEN 'unclassified'
                    WHEN LOWER(sip.gateway_response::text) LIKE '%\"mode\": \"test\"%' OR LOWER(sip.gateway_response::text) LIKE '%\"mode\":\"test\"%' OR LOWER(sip.gateway_response::text) LIKE '%\"environment\": \"sandbox\"%' OR LOWER(sip.gateway_response::text) LIKE '%\"environment\":\"sandbox\"%' THEN 'sandbox'
                    WHEN LOWER(sip.gateway_response::text) LIKE '%\"mode\": \"live\"%' OR LOWER(sip.gateway_response::text) LIKE '%\"mode\":\"live\"%' OR LOWER(sip.gateway_response::text) LIKE '%\"mode\": \"production\"%' OR LOWER(sip.gateway_response::text) LIKE '%\"mode\":\"production\"%' THEN 'production'
                    ELSE 'unclassified'
                END AS payment_environment,
                CASE
                    WHEN sip.payment_gateway IS NOT NULL AND sip.status IN ('verified') THEN 'gateway_verified'
                    WHEN sip.payment_gateway IS NOT NULL AND sip.status IN ('awaiting_payment', 'pending_verification') THEN 'pending_gateway'
                    WHEN sip.payment_gateway IS NOT NULL AND sip.status IN ('failed', 'cancelled') THEN 'gateway_failed'
                    ELSE sip.status
                END AS verification_status,
                sip.rejection_reason AS rejection_reason,
                sip.verification_notes AS verification_notes,
                sip.resolution_status AS resolution_status,
                sip.resolution_reason AS resolution_reason
            FROM specialist_invoice_payments sip
            INNER JOIN specialist_invoices sinv ON sinv.id = sip.specialist_invoice_id
            INNER JOIN specialists spec ON spec.id = sip.specialist_id
            LEFT JOIN plans curr_plan ON curr_plan.id::text = (sinv.metadata::jsonb->>'current_plan_id')
            LEFT JOIN plans req_plan ON req_plan.id = sinv.plan_id
            LEFT JOIN platform_payment_methods pm ON pm.id = sip.platform_payment_method_id
            LEFT JOIN users verifier_u ON verifier_u.id = sip.verified_by
            WHERE (
                ((sip.platform_payment_method_id IS NOT NULL OR sip.payment_gateway IS NULL) AND sip.status IN ('pending_verification', 'verified', 'rejected'))
                OR (sip.payment_gateway IS NOT NULL AND sip.status IN ('awaiting_payment', 'pending_verification', 'verified', 'failed', 'cancelled'))
            )
        ";

        $unionSql = "({$orgSql}) UNION ALL ({$specSql})";
        $baseQuery = $db->query()->fromSub($unionSql, 'unified_payments');

        if ($domainFilter === self::DOMAIN_ORGANIZATION || $domainFilter === self::DOMAIN_SPECIALIST) {
            $baseQuery->where('billing_domain', $domainFilter);
        }

        if (in_array($statusFilter, ['requires_resolution', 'requires_manual_resolution'], true)) {
            $baseQuery->where('resolution_status', self::RESOLUTION_REQUIRED);
        } elseif ($statusFilter === 'verified') {
            $baseQuery->whereIn('verification_status', ['verified', 'gateway_verified']);
        } elseif (in_array($statusFilter, ['pending_verification', 'rejected', 'pending_gateway', 'gateway_verified', 'gateway_failed'], true)) {
            $baseQuery->where('verification_status', $statusFilter);
        }

        if ($methodFilter !== null) {
            $baseQuery->where('payment_method_id', $methodFilter);
        }

        if ($currencyFilter !== null) {
            $baseQuery->whereRaw('UPPER(currency) = ?', [$currencyFilter]);
        }

        if ($environmentFilter !== null) {
            $baseQuery->where('payment_environment', $environmentFilter);
        }

        if ($dateFrom !== null) {
            $baseQuery->where('submitted_at', '>=', $dateFrom);
        }

        if ($dateTo !== null) {
            $baseQuery->where('submitted_at', '<=', $dateTo);
        }

        if ($search !== '') {
            $like = '%' . str_replace(['%', '_'], ['\%', '\_'], $search) . '%';
            $baseQuery->where(function ($q) use ($like) {
                $q->where('invoice_number', 'ILIKE', $like)
                    ->orWhere('external_reference', 'ILIKE', $like)
                    ->orWhere('payer_name', 'ILIKE', $like)
                    ->orWhere('customer_name', 'ILIKE', $like)
                    ->orWhere('customer_email', 'ILIKE', $like);
            });
        }

        $total = (clone $baseQuery)->count();
        $rows = (clone $baseQuery)
            ->orderByDesc('submitted_at')
            ->limit($perPage)
            ->offset($offset)
            ->get();

        $items = $rows->map(function ($row) {
            return [
                'id'                      => $row->id,
                'billing_domain'          => $row->billing_domain,
                'invoice_id'              => $row->invoice_id,
                'invoice_number'          => $row->invoice_number,
                'invoice_status'          => $row->invoice_status,
                'customer_id'             => $row->customer_id,
                'customer_name'           => $row->customer_name,
                'customer_email'          => $row->customer_email,
                'current_package_name'    => $row->current_package_name,
                'requested_package_name'  => $row->requested_package_name,
                'billing_purpose'         => $row->billing_purpose,
                'billing_cycle'           => $row->billing_cycle,
                'expected_amount'         => (float) $row->expected_amount,
                'verified_amount'         => $row->verified_amount !== null ? (float) $row->verified_amount : null,
                'currency'                => $row->currency,
                'payment_method_id'       => $row->payment_method_id,
                'payment_method_name'     => $row->payment_method_name,
                'method_category'         => $row->method_category,
                'recipient_name_snapshot' => $row->recipient_name_snapshot,
                'destination_snapshot'    => $row->destination_snapshot,
                'payer_name'              => $row->payer_name,
                'payer_contact'           => $row->payer_contact,
                'external_reference'      => $row->external_reference,
                'customer_notes'          => $row->customer_notes,
                'has_proof'               => (bool) $row->has_proof,
                'proof_download_url'      => $row->has_proof
                    ? '/api/v1/admin/platform-payments/proofs/' . $row->billing_domain . '/' . $row->id
                    : null,
                'submitted_at'            => $row->submitted_at ? Carbon::parse($row->submitted_at)->toIso8601String() : null,
                'verified_at'             => $row->verified_at ? Carbon::parse($row->verified_at)->toIso8601String() : null,
                'verified_by_name'        => $row->verified_by_name,
                'payment_gateway'         => $row->payment_gateway,
                'transaction_id'          => $row->transaction_id ?? null,
                'payment_environment'     => $row->payment_environment ?? 'unclassified',
                'payment_channel_kind'    => $row->payment_gateway ? 'gateway' : 'manual_deposit',
                'verification_status'     => $row->verification_status,
                'rejection_reason'        => $row->rejection_reason,
                'verification_notes'      => $row->verification_notes,
                'resolution_status'       => $row->resolution_status,
                'resolution_reason'       => $row->resolution_reason,
            ];
        })->values()->all();

        return [
            'items' => $items,
            'meta'  => [
                'current_page' => $page,
                'per_page'     => $perPage,
                'total'        => $total,
                'last_page'    => max(1, (int) ceil($total / $perPage)),
            ],
        ];
    }

    /**
     * Full administrative review detail for a single Organization or Specialist deposit.
     */
    public function getPaymentReviewDetail(string $domain, string $paymentId): array
    {
        $conn = $this->adminConnection();

        if ($domain === self::DOMAIN_ORGANIZATION) {
            $payment = InvoicePayment::on($conn)
                ->with(['invoice.subscription.plan', 'invoice.subscription.organization.ownerUser', 'invoice.provider.organization', 'paymentMethod', 'verifier'])
                ->find($paymentId);

            if (!$payment || !$payment->invoice) {
                throw new NotFoundHttpException('Organization payment submission not found.');
            }

            $invoice = $payment->invoice;
            $sub = $invoice->subscription;
            $org = $sub?->organization ?? $invoice->provider?->organization;
            $meta = $invoice->metadata ?? [];
            $targetPlanId = $meta['target_plan_id'] ?? $meta['plan_id'] ?? $sub?->plan_id;
            $targetPlan = $targetPlanId ? Plan::on($conn)->find($targetPlanId) : $sub?->plan;
            $currentPlan = !empty($meta['current_plan_id'])
                ? Plan::on($conn)->find($meta['current_plan_id'])
                : $sub?->plan;

            $previousAttempts = InvoicePayment::on($conn)
                ->with(['paymentMethod', 'verifier'])
                ->where('invoice_id', $invoice->id)
                ->orderByDesc('created_at')
                ->get()
                ->map(fn (InvoicePayment $p) => $this->formatOrgAttempt($p))
                ->values()
                ->all();

            $conflictingRefs = $this->findConflictingReferences(
                $conn,
                $payment->paymentMethod,
                $payment->external_reference ?? $payment->transaction_id,
                $payment->id
            );

            $auditLogs = $this->getAuditLogsForInvoice($conn, self::DOMAIN_ORGANIZATION, $invoice->id);

            return [
                'billing_domain' => self::DOMAIN_ORGANIZATION,
                'payment'        => $this->formatOrgAttempt($payment),
                'invoice'        => [
                    'id'              => $invoice->id,
                    'invoice_number'  => $invoice->invoice_number,
                    'status'          => $invoice->status,
                    'billing_purpose' => $invoice->billing_purpose ?? ($meta['billing_purpose'] ?? $meta['kind'] ?? null),
                    'billing_cycle'   => $meta['billing_cycle'] ?? $sub?->billing_cycle ?? 'monthly',
                    'currency'        => $invoice->currency,
                    'subtotal'        => (float) $invoice->subtotal,
                    'total'           => (float) $invoice->total,
                    'full_plan_price' => isset($meta['full_plan_price']) ? (float) $meta['full_plan_price'] : (float) $invoice->total,
                    'prorated'        => (bool) ($meta['prorated'] ?? false),
                    'expires_at'      => $invoice->expires_at?->toIso8601String(),
                    'paid_at'         => $invoice->paid_at?->toIso8601String(),
                    'created_at'      => $invoice->created_at?->toIso8601String(),
                ],
                'customer'       => [
                    'id'    => $org?->id,
                    'name'  => $org?->name ?? $invoice->provider?->display_name ?? 'Organization',
                    'email' => $org?->email ?? $org?->ownerUser?->email,
                    'phone' => $org?->phone,
                    'slug'  => $org?->slug,
                ],
                'transition'     => [
                    'current_plan_name'   => $currentPlan?->name,
                    'current_sub_status'  => $sub?->status,
                    'current_period_ends' => $sub?->ends_at?->toIso8601String(),
                    'requested_plan_id'   => $targetPlan?->id,
                    'requested_plan_name' => $targetPlan?->name,
                    'billing_cycle'       => $meta['billing_cycle'] ?? $sub?->billing_cycle ?? 'monthly',
                    'scheduled_plan_id'   => $sub?->metadata['scheduled_plan_id'] ?? null,
                ],
                'attempts'       => $previousAttempts,
                'conflicting_references' => $conflictingRefs,
                'audit_logs'     => $auditLogs,
            ];
        }

        if ($domain === self::DOMAIN_SPECIALIST) {
            $payment = SpecialistInvoicePayment::on($conn)
                ->with(['invoice.plan', 'invoice.specialistSubscription.plan', 'specialist', 'paymentMethod', 'verifier'])
                ->find($paymentId);

            if (!$payment || !$payment->invoice) {
                throw new NotFoundHttpException('Specialist payment submission not found.');
            }

            $invoice = $payment->invoice;
            $specialist = $payment->specialist;
            $liveSub = SpecialistSubscription::on($conn)
                ->with('plan')
                ->where('specialist_id', $specialist->id)
                ->canonical()
                ->first();
            $meta = $invoice->metadata ?? [];
            $currentPlan = !empty($meta['current_plan_id'])
                ? Plan::on($conn)->find($meta['current_plan_id'])
                : $liveSub?->plan;

            $previousAttempts = SpecialistInvoicePayment::on($conn)
                ->with(['paymentMethod', 'verifier'])
                ->where('specialist_invoice_id', $invoice->id)
                ->orderByDesc('created_at')
                ->get()
                ->map(fn (SpecialistInvoicePayment $p) => $this->formatSpecialistAttempt($p))
                ->values()
                ->all();

            $conflictingRefs = $this->findConflictingReferences(
                $conn,
                $payment->paymentMethod,
                $payment->external_reference,
                $payment->id
            );

            $auditLogs = $this->getAuditLogsForInvoice($conn, self::DOMAIN_SPECIALIST, $invoice->id);

            return [
                'billing_domain' => self::DOMAIN_SPECIALIST,
                'payment'        => $this->formatSpecialistAttempt($payment),
                'invoice'        => [
                    'id'               => $invoice->id,
                    'invoice_number'   => $invoice->invoice_number,
                    'status'           => $invoice->status,
                    'billing_purpose'  => $invoice->billing_purpose,
                    'billing_cycle'    => $invoice->billing_cycle,
                    'currency'         => $invoice->currency,
                    'subtotal'         => (float) $invoice->subtotal,
                    'total'            => (float) $invoice->total,
                    'full_plan_price'  => isset($meta['full_plan_price']) ? (float) $meta['full_plan_price'] : (float) $invoice->total,
                    'prorated'         => (bool) ($meta['prorated'] ?? false),
                    'period_starts_at' => $invoice->period_starts_at?->toIso8601String(),
                    'period_ends_at'   => $invoice->period_ends_at?->toIso8601String(),
                    'expires_at'       => $invoice->expires_at?->toIso8601String(),
                    'paid_at'          => $invoice->paid_at?->toIso8601String(),
                    'created_at'       => $invoice->created_at?->toIso8601String(),
                ],
                'customer'       => [
                    'id'    => $specialist?->id,
                    'name'  => $specialist?->name ?? 'Specialist',
                    'email' => $specialist?->email,
                    'phone' => $specialist?->phone,
                    'handle' => $specialist?->handle,
                ],
                'transition'     => [
                    'current_plan_name'   => $currentPlan?->name,
                    'current_sub_status'  => $liveSub?->status,
                    'current_period_ends' => $liveSub?->ends_at?->toIso8601String(),
                    'requested_plan_id'   => $invoice->plan_id,
                    'requested_plan_name' => $invoice->plan?->name,
                    'billing_cycle'       => $invoice->billing_cycle,
                    'scheduled_plan_id'   => $liveSub?->metadata['scheduled_plan_id'] ?? null,
                ],
                'attempts'       => $previousAttempts,
                'conflicting_references' => $conflictingRefs,
                'audit_logs'     => $auditLogs,
            ];
        }

        throw new NotFoundHttpException('Unknown billing domain.');
    }

    /**
     * Unified paginated invoice directory across BOTH billing domains.
     * Organization (`invoices`) and Independent Specialist (`specialist_invoices`)
     * remain separate ownership models; this is a read-only administrative projection.
     */
    public function getInvoiceList(array $filters = []): array
    {
        $conn = $this->adminConnection();
        $db = DB::connection($conn);

        $domainFilter = (string) ($filters['domain'] ?? 'all');
        $statusFilter = (string) ($filters['status'] ?? 'all');
        $currencyFilter = !empty($filters['currency']) ? strtoupper((string) $filters['currency']) : null;
        $search = isset($filters['search']) ? trim((string) $filters['search']) : '';
        $dateFrom = !empty($filters['date_from']) ? Carbon::parse($filters['date_from'])->startOfDay()->toDateTimeString() : null;
        $dateTo = !empty($filters['date_to']) ? Carbon::parse($filters['date_to'])->endOfDay()->toDateTimeString() : null;
        $perPage = max(1, min(50, (int) ($filters['per_page'] ?? 20)));
        $page = max(1, (int) ($filters['page'] ?? 1));
        $offset = ($page - 1) * $perPage;

        $orgSql = "
            SELECT
                inv.id::text AS id,
                'organization'::text AS billing_domain,
                inv.invoice_number AS invoice_number,
                COALESCE(org.id::text, sub.organization_id::text, '') AS owner_id,
                COALESCE(org.name, prov.display_name, 'Organization') AS owner_name,
                COALESCE(org.email, owner_u.email, '') AS owner_email,
                COALESCE(org.slug, '') AS owner_handle,
                COALESCE(inv.billing_purpose, inv.metadata::jsonb->>'billing_purpose', inv.metadata::jsonb->>'kind', 'subscription_payment') AS billing_purpose,
                COALESCE(inv.metadata::jsonb->>'billing_cycle', sub.billing_cycle, 'monthly') AS billing_cycle,
                COALESCE(req_plan.name, curr_plan.name) AS requested_package_name,
                UPPER(COALESCE(inv.currency, 'UGX')) AS currency,
                inv.total AS total,
                inv.status AS status,
                sub.status AS subscription_status,
                inv.metadata::jsonb->>'resolution_status' AS resolution_status,
                (SELECT COUNT(*) FROM invoice_payments p WHERE p.invoice_id = inv.id) AS payment_attempts,
                (SELECT COUNT(*) FROM invoice_payments p WHERE p.invoice_id = inv.id AND p.status = 'completed') AS verified_payments,
                CAST(NULL AS timestamp) AS period_starts_at,
                CAST(NULL AS timestamp) AS period_ends_at,
                inv.expires_at AS expires_at,
                inv.paid_at AS paid_at,
                inv.created_at AS created_at
            FROM invoices inv
            LEFT JOIN subscriptions sub ON sub.id = inv.subscription_id
            LEFT JOIN providers prov ON prov.id = inv.provider_id
            LEFT JOIN organizations org ON org.id = COALESCE(sub.organization_id, prov.organization_id)
            LEFT JOIN users owner_u ON owner_u.id = org.owner_user_id
            LEFT JOIN plans curr_plan ON curr_plan.id = sub.plan_id
            LEFT JOIN plans req_plan ON req_plan.id::text = COALESCE(inv.metadata::jsonb->>'target_plan_id', inv.metadata::jsonb->>'plan_id')
        ";

        $specSql = "
            SELECT
                sinv.id::text AS id,
                'specialist'::text AS billing_domain,
                sinv.invoice_number AS invoice_number,
                spec.id::text AS owner_id,
                spec.name AS owner_name,
                COALESCE(spec.email, '') AS owner_email,
                COALESCE(spec.handle, '') AS owner_handle,
                sinv.billing_purpose AS billing_purpose,
                sinv.billing_cycle AS billing_cycle,
                req_plan.name AS requested_package_name,
                UPPER(COALESCE(sinv.currency, 'UGX')) AS currency,
                sinv.total AS total,
                sinv.status AS status,
                ssub.status AS subscription_status,
                sinv.metadata::jsonb->>'resolution_status' AS resolution_status,
                (SELECT COUNT(*) FROM specialist_invoice_payments p WHERE p.specialist_invoice_id = sinv.id) AS payment_attempts,
                (SELECT COUNT(*) FROM specialist_invoice_payments p WHERE p.specialist_invoice_id = sinv.id AND p.status = 'verified') AS verified_payments,
                sinv.period_starts_at AS period_starts_at,
                sinv.period_ends_at AS period_ends_at,
                sinv.expires_at AS expires_at,
                sinv.paid_at AS paid_at,
                sinv.created_at AS created_at
            FROM specialist_invoices sinv
            INNER JOIN specialists spec ON spec.id = sinv.specialist_id
            LEFT JOIN specialist_subscriptions ssub ON ssub.id = sinv.specialist_subscription_id
            LEFT JOIN plans req_plan ON req_plan.id = sinv.plan_id
        ";

        $unionSql = "({$orgSql}) UNION ALL ({$specSql})";
        $baseQuery = $db->query()->fromSub($unionSql, 'unified_invoices');

        if ($domainFilter === self::DOMAIN_ORGANIZATION || $domainFilter === self::DOMAIN_SPECIALIST) {
            $baseQuery->where('billing_domain', $domainFilter);
        }

        if ($statusFilter !== '' && $statusFilter !== 'all') {
            $baseQuery->where('status', $statusFilter);
        }

        if ($currencyFilter !== null) {
            $baseQuery->where('currency', $currencyFilter);
        }

        if ($dateFrom !== null) {
            $baseQuery->where('created_at', '>=', $dateFrom);
        }

        if ($dateTo !== null) {
            $baseQuery->where('created_at', '<=', $dateTo);
        }

        if ($search !== '') {
            $like = '%' . str_replace(['%', '_'], ['\%', '\_'], $search) . '%';
            $baseQuery->where(function ($q) use ($like) {
                $q->where('invoice_number', 'ILIKE', $like)
                    ->orWhere('owner_name', 'ILIKE', $like)
                    ->orWhere('owner_email', 'ILIKE', $like);
            });
        }

        $total = (clone $baseQuery)->count();
        $rows = (clone $baseQuery)
            ->orderByDesc('created_at')
            ->limit($perPage)
            ->offset($offset)
            ->get();

        $items = $rows->map(function ($row) {
            return [
                'id'                   => $row->id,
                'billing_domain'       => $row->billing_domain,
                'invoice_number'       => $row->invoice_number,
                'owner_id'             => $row->owner_id,
                'owner_name'           => $row->owner_name,
                'owner_email'          => $row->owner_email,
                'owner_handle'         => $row->owner_handle,
                'billing_purpose'      => $row->billing_purpose,
                'billing_cycle'        => $row->billing_cycle,
                'requested_package_name' => $row->requested_package_name,
                'currency'             => $row->currency,
                'total'                => (float) $row->total,
                'settlement_status'    => $row->status,
                'resolution_status'    => $row->resolution_status,
                'activation_status'    => $this->deriveActivationStatus(
                    (string) $row->status,
                    (string) ($row->subscription_status ?? ''),
                    $row->resolution_status
                ),
                'payment_attempts'     => (int) $row->payment_attempts,
                'verified_payments'    => (int) $row->verified_payments,
                'period_starts_at'     => $row->period_starts_at ? Carbon::parse($row->period_starts_at)->toIso8601String() : null,
                'period_ends_at'       => $row->period_ends_at ? Carbon::parse($row->period_ends_at)->toIso8601String() : null,
                'expires_at'           => $row->expires_at ? Carbon::parse($row->expires_at)->toIso8601String() : null,
                'paid_at'              => $row->paid_at ? Carbon::parse($row->paid_at)->toIso8601String() : null,
                'created_at'           => $row->created_at ? Carbon::parse($row->created_at)->toIso8601String() : null,
            ];
        })->values()->all();

        return [
            'items' => $items,
            'meta'  => [
                'current_page' => $page,
                'per_page'     => $perPage,
                'total'        => $total,
                'last_page'    => max(1, (int) ceil($total / $perPage)),
            ],
        ];
    }

    /**
     * Explicit domain-aware invoice detail. Resolves the invoice from the correct
     * billing domain ONLY, returning a 404 (never a server error) when the invoice
     * identifier does not belong to the requested/expected domain.
     */
    public function getInvoiceDetail(string $domain, string $invoiceId): array
    {
        $conn = $this->adminConnection();

        if ($domain === self::DOMAIN_ORGANIZATION) {
            $invoice = Invoice::on($conn)
                ->with(['subscription.plan', 'subscription.organization.ownerUser', 'provider.organization', 'payments'])
                ->find($invoiceId);

            if (!$invoice) {
                throw new NotFoundHttpException('Organization invoice not found for the Organization billing domain.');
            }

            $sub = $invoice->subscription;
            $org = $sub?->organization ?? $invoice->provider?->organization;
            $meta = $invoice->metadata ?? [];
            $targetPlan = (!empty($meta['target_plan_id']) || !empty($meta['plan_id']))
                ? Plan::on($conn)->find($meta['target_plan_id'] ?? $meta['plan_id'])
                : $sub?->plan;

            $attempts = InvoicePayment::on($conn)
                ->with(['paymentMethod', 'verifier'])
                ->where('invoice_id', $invoice->id)
                ->orderByDesc('created_at')
                ->get()
                ->map(fn (InvoicePayment $p) => $this->formatOrgAttempt($p))
                ->values()
                ->all();

            return [
                'billing_domain'   => self::DOMAIN_ORGANIZATION,
                'invoice'          => [
                    'id'                     => $invoice->id,
                    'invoice_number'         => $invoice->invoice_number,
                    'status'                 => $invoice->status,
                    'billing_purpose'        => $invoice->billing_purpose ?? ($meta['billing_purpose'] ?? $meta['kind'] ?? null),
                    'billing_cycle'          => $meta['billing_cycle'] ?? $sub?->billing_cycle ?? 'monthly',
                    'requested_package_name' => $targetPlan?->name,
                    'currency'               => $invoice->currency,
                    'subtotal'               => (float) $invoice->subtotal,
                    'total'                  => (float) $invoice->total,
                    'period_starts_at'       => null,
                    'period_ends_at'         => null,
                    'expires_at'             => $invoice->expires_at?->toIso8601String(),
                    'paid_at'                => $invoice->paid_at?->toIso8601String(),
                    'created_at'             => $invoice->created_at?->toIso8601String(),
                ],
                'owner'            => [
                    'id'     => $org?->id,
                    'name'   => $org?->name ?? $invoice->provider?->display_name ?? 'Organization',
                    'email'  => $org?->email ?? $org?->ownerUser?->email,
                    'handle' => $org?->slug,
                    'type'   => 'organization',
                ],
                'settlement_status' => $invoice->status,
                'resolution_status' => $meta['resolution_status'] ?? null,
                'resolution_reason' => $meta['resolution_reason'] ?? null,
                'activation_status' => $this->deriveActivationStatus(
                    (string) $invoice->status,
                    (string) ($sub?->status ?? ''),
                    $meta['resolution_status'] ?? null
                ),
                'attempts'         => $attempts,
                'audit_logs'       => $this->getAuditLogsForInvoice($conn, self::DOMAIN_ORGANIZATION, $invoice->id),
            ];
        }

        if ($domain === self::DOMAIN_SPECIALIST) {
            $invoice = SpecialistInvoice::on($conn)
                ->with(['specialist', 'plan', 'specialistSubscription.plan', 'payments'])
                ->find($invoiceId);

            if (!$invoice) {
                throw new NotFoundHttpException('Specialist invoice not found for the Specialist billing domain.');
            }

            $specialist = $invoice->specialist;
            $meta = $invoice->metadata ?? [];

            $attempts = SpecialistInvoicePayment::on($conn)
                ->with(['paymentMethod', 'verifier'])
                ->where('specialist_invoice_id', $invoice->id)
                ->orderByDesc('created_at')
                ->get()
                ->map(fn (SpecialistInvoicePayment $p) => $this->formatSpecialistAttempt($p))
                ->values()
                ->all();

            return [
                'billing_domain'   => self::DOMAIN_SPECIALIST,
                'invoice'          => [
                    'id'                     => $invoice->id,
                    'invoice_number'         => $invoice->invoice_number,
                    'status'                 => $invoice->status,
                    'billing_purpose'        => $invoice->billing_purpose,
                    'billing_cycle'          => $invoice->billing_cycle,
                    'requested_package_name' => $invoice->plan?->name,
                    'currency'               => $invoice->currency,
                    'subtotal'               => (float) $invoice->subtotal,
                    'total'                  => (float) $invoice->total,
                    'period_starts_at'       => $invoice->period_starts_at?->toIso8601String(),
                    'period_ends_at'         => $invoice->period_ends_at?->toIso8601String(),
                    'expires_at'             => $invoice->expires_at?->toIso8601String(),
                    'paid_at'                => $invoice->paid_at?->toIso8601String(),
                    'created_at'             => $invoice->created_at?->toIso8601String(),
                ],
                'owner'            => [
                    'id'     => $specialist?->id,
                    'name'   => $specialist?->name ?? 'Specialist',
                    'email'  => $specialist?->email,
                    'handle' => $specialist?->handle,
                    'type'   => 'specialist',
                ],
                'settlement_status' => $invoice->status,
                'resolution_status' => $meta['resolution_status'] ?? null,
                'resolution_reason' => $meta['resolution_reason'] ?? null,
                'activation_status' => $this->deriveActivationStatus(
                    (string) $invoice->status,
                    (string) ($invoice->specialistSubscription?->status ?? ''),
                    $meta['resolution_status'] ?? null
                ),
                'attempts'         => $attempts,
                'audit_logs'       => $this->getAuditLogsForInvoice($conn, self::DOMAIN_SPECIALIST, $invoice->id),
            ];
        }

        throw new NotFoundHttpException('Unknown billing domain.');
    }

    /**
     * Authoritative reconciliation queue: received funds whose entitlement
     * activation is blocked or was administratively resolved, plus the reasons
     * and preserved evidence. Read-only projection over immutable payment records.
     */
    public function getReconciliationQueue(array $filters = []): array
    {
        $conn = $this->adminConnection();
        $db = DB::connection($conn);

        $domainFilter = (string) ($filters['domain'] ?? 'all');
        $statusFilter = (string) ($filters['status'] ?? 'outstanding');
        $perPage = max(1, min(50, (int) ($filters['per_page'] ?? 20)));
        $page = max(1, (int) ($filters['page'] ?? 1));
        $offset = ($page - 1) * $perPage;

        $orgSql = "
            SELECT
                ip.id::text AS id,
                'organization'::text AS billing_domain,
                inv.id::text AS invoice_id,
                inv.invoice_number AS invoice_number,
                inv.status AS invoice_status,
                COALESCE(org.id::text, sub.organization_id::text, '') AS owner_id,
                COALESCE(org.name, prov.display_name, 'Organization') AS owner_name,
                COALESCE(org.email, owner_u.email, '') AS owner_email,
                ip.amount AS expected_amount,
                ip.verified_amount AS verified_amount,
                UPPER(COALESCE(ip.currency, 'UGX')) AS currency,
                ip.platform_payment_method_id::text AS payment_method_id,
                COALESCE(ip.payment_method_name_snapshot, pm.name, ip.payment_method) AS payment_method_name,
                COALESCE(ip.method_category_snapshot, pm.method_category) AS method_category,
                COALESCE(ip.destination_snapshot, pm.destination) AS destination_snapshot,
                COALESCE(ip.external_reference, ip.transaction_id) AS external_reference,
                ip.transaction_id AS transaction_id,
                ip.payment_gateway AS payment_gateway,
                ip.status AS payment_status,
                CASE WHEN ip.proof_reference IS NOT NULL AND ip.proof_reference <> '' THEN true ELSE false END AS has_proof,
                ip.resolution_status AS resolution_status,
                ip.resolution_reason AS resolution_reason,
                ip.metadata::jsonb->'reconciliation'->>'outcome' AS reconciliation_outcome,
                ip.metadata::jsonb->'reconciliation'->>'notes' AS reconciliation_notes,
                ip.metadata::jsonb->'reconciliation'->>'resolved_at' AS reconciliation_resolved_at,
                COALESCE(ip.submitted_at, ip.created_at) AS submitted_at,
                ip.verified_at AS verified_at,
                verifier_u.name AS resolved_by_name
            FROM invoice_payments ip
            INNER JOIN invoices inv ON inv.id = ip.invoice_id
            LEFT JOIN subscriptions sub ON sub.id = inv.subscription_id
            LEFT JOIN providers prov ON prov.id = inv.provider_id
            LEFT JOIN organizations org ON org.id = COALESCE(sub.organization_id, prov.organization_id)
            LEFT JOIN users owner_u ON owner_u.id = org.owner_user_id
            LEFT JOIN platform_payment_methods pm ON pm.id = ip.platform_payment_method_id
            LEFT JOIN users verifier_u ON verifier_u.id = ip.verified_by
            WHERE ip.resolution_status IN ('requires_manual_resolution', 'resolution_recorded')
        ";

        $specSql = "
            SELECT
                sip.id::text AS id,
                'specialist'::text AS billing_domain,
                sinv.id::text AS invoice_id,
                sinv.invoice_number AS invoice_number,
                sinv.status AS invoice_status,
                spec.id::text AS owner_id,
                spec.name AS owner_name,
                COALESCE(spec.email, '') AS owner_email,
                sip.expected_amount AS expected_amount,
                sip.verified_amount AS verified_amount,
                UPPER(COALESCE(sip.currency, 'UGX')) AS currency,
                sip.platform_payment_method_id::text AS payment_method_id,
                COALESCE(sip.payment_method_name_snapshot, pm.name) AS payment_method_name,
                COALESCE(sip.method_category_snapshot, pm.method_category) AS method_category,
                COALESCE(sip.destination_snapshot, pm.destination) AS destination_snapshot,
                sip.external_reference AS external_reference,
                sip.transaction_id AS transaction_id,
                sip.payment_gateway AS payment_gateway,
                sip.status AS payment_status,
                CASE WHEN sip.proof_reference IS NOT NULL AND sip.proof_reference <> '' THEN true ELSE false END AS has_proof,
                sip.resolution_status AS resolution_status,
                sip.resolution_reason AS resolution_reason,
                sip.metadata::jsonb->'reconciliation'->>'outcome' AS reconciliation_outcome,
                sip.metadata::jsonb->'reconciliation'->>'notes' AS reconciliation_notes,
                sip.metadata::jsonb->'reconciliation'->>'resolved_at' AS reconciliation_resolved_at,
                COALESCE(sip.submitted_at, sip.created_at) AS submitted_at,
                sip.verified_at AS verified_at,
                verifier_u.name AS resolved_by_name
            FROM specialist_invoice_payments sip
            INNER JOIN specialist_invoices sinv ON sinv.id = sip.specialist_invoice_id
            INNER JOIN specialists spec ON spec.id = sip.specialist_id
            LEFT JOIN platform_payment_methods pm ON pm.id = sip.platform_payment_method_id
            LEFT JOIN users verifier_u ON verifier_u.id = sip.verified_by
            WHERE sip.resolution_status IN ('requires_manual_resolution', 'resolution_recorded')
        ";

        $unionSql = "({$orgSql}) UNION ALL ({$specSql})";
        $baseQuery = $db->query()->fromSub($unionSql, 'unified_reconciliation');

        if ($domainFilter === self::DOMAIN_ORGANIZATION || $domainFilter === self::DOMAIN_SPECIALIST) {
            $baseQuery->where('billing_domain', $domainFilter);
        }

        if ($statusFilter === 'outstanding' || $statusFilter === 'requires_resolution') {
            $baseQuery->where('resolution_status', self::RESOLUTION_REQUIRED);
        } elseif ($statusFilter === 'resolved') {
            $baseQuery->where('resolution_status', self::RESOLUTION_RECORDED);
        }

        $total = (clone $baseQuery)->count();
        $rows = (clone $baseQuery)
            ->orderByDesc('verified_at')
            ->orderByDesc('submitted_at')
            ->limit($perPage)
            ->offset($offset)
            ->get();

        $items = $rows->map(function ($row) {
            $amount = $row->verified_amount !== null ? (float) $row->verified_amount : (float) $row->expected_amount;
            return [
                'id'                       => $row->id,
                'billing_domain'           => $row->billing_domain,
                'invoice_id'               => $row->invoice_id,
                'invoice_number'           => $row->invoice_number,
                'invoice_status'           => $row->invoice_status,
                'owner_id'                 => $row->owner_id,
                'owner_name'               => $row->owner_name,
                'owner_email'              => $row->owner_email,
                'reason'                   => $row->resolution_reason,
                'resolution_status'        => $row->resolution_status,
                'resolution_outcome'       => $row->reconciliation_outcome,
                'resolution_notes'         => $row->reconciliation_notes,
                'resolved_by_name'         => $row->resolved_by_name,
                'resolved_at'              => $row->reconciliation_resolved_at,
                'amount'                   => $amount,
                'verified_amount'          => $row->verified_amount !== null ? (float) $row->verified_amount : null,
                'expected_amount'          => (float) $row->expected_amount,
                'currency'                 => $row->currency,
                'payment_method_id'        => $row->payment_method_id,
                'payment_method_name'      => $row->payment_method_name,
                'method_category'          => $row->method_category,
                'destination_snapshot'     => $row->destination_snapshot,
                'external_reference'       => $row->external_reference,
                'transaction_id'           => $row->transaction_id,
                'payment_gateway'          => $row->payment_gateway,
                'payment_channel_kind'     => $row->payment_gateway ? 'gateway' : 'manual_deposit',
                'payment_status'           => $row->payment_status,
                'has_proof'                => (bool) $row->has_proof,
                'proof_download_url'       => $row->has_proof
                    ? '/api/v1/admin/platform-payments/proofs/' . $row->billing_domain . '/' . $row->id
                    : null,
                'submitted_at'             => $row->submitted_at ? Carbon::parse($row->submitted_at)->toIso8601String() : null,
                'verified_at'              => $row->verified_at ? Carbon::parse($row->verified_at)->toIso8601String() : null,
            ];
        })->values()->all();

        return [
            'items' => $items,
            'meta'  => [
                'current_page' => $page,
                'per_page'     => $perPage,
                'total'        => $total,
                'last_page'    => max(1, (int) ceil($total / $perPage)),
            ],
        ];
    }

    /**
     * Record an administrative financial-resolution outcome for a reconciliation
     * entry. This NEVER moves money, refunds, credits, or activates entitlements —
     * it only attributes the decision immutably to the authorized administrator.
     */
    public function resolveReconciliation(string $domain, string $paymentId, User $admin, array $payload): array
    {
        $outcome = strtolower(trim((string) ($payload['resolution_outcome'] ?? '')));
        if (!in_array($outcome, ['resolved', 'dismissed'], true)) {
            throw ValidationException::withMessages([
                'resolution_outcome' => ['A valid resolution outcome (resolved or dismissed) is required.'],
            ]);
        }

        $notes = trim((string) ($payload['resolution_notes'] ?? ''));
        if ($notes === '') {
            throw ValidationException::withMessages([
                'resolution_notes' => ['Resolution notes are required to complete the reconciliation audit record.'],
            ]);
        }

        $conn = $this->adminConnection();

        return DB::connection($conn)->transaction(function () use ($domain, $paymentId, $admin, $outcome, $notes, $conn): array {
            $now = Carbon::now();

            if ($domain === self::DOMAIN_ORGANIZATION) {
                $payment = InvoicePayment::on($conn)->whereKey($paymentId)->lockForUpdate()->first();
                if (!$payment) {
                    throw new NotFoundHttpException('Organization payment submission not found.');
                }
                if ($payment->resolution_status === self::RESOLUTION_RECORDED) {
                    return [
                        'idempotent' => true,
                        'message'    => 'Reconciliation outcome has already been recorded.',
                        'detail'     => $this->getPaymentReviewDetail($domain, $paymentId),
                    ];
                }
                if ($payment->resolution_status !== self::RESOLUTION_REQUIRED) {
                    throw new ConflictHttpException('This payment is not awaiting financial reconciliation.');
                }

                $previousReason = $payment->resolution_reason;
                $payment->update([
                    'resolution_status' => self::RESOLUTION_RECORDED,
                    'metadata'          => array_merge($payment->metadata ?? [], [
                        'reconciliation' => [
                            'outcome'                    => $outcome,
                            'notes'                      => $notes,
                            'resolved_by'                => $admin->id,
                            'resolved_at'                => $now->toIso8601String(),
                            'previous_resolution_reason' => $previousReason,
                        ],
                    ]),
                ]);

                $this->recordAuditLog($conn, $admin->id, PlatformPaymentAuditLog::ACTION_PAYMENT_RESOLUTION_RECORDED, self::DOMAIN_ORGANIZATION, 'invoice_payment', $payment->id, $payment->invoice_id, $payment->id, [
                    'outcome'           => $outcome,
                    'notes'             => $notes,
                    'resolution_reason' => $previousReason,
                ]);

                return [
                    'idempotent' => false,
                    'message'    => 'Reconciliation outcome recorded. No entitlement change was performed.',
                    'detail'     => $this->getPaymentReviewDetail($domain, $paymentId),
                ];
            }

            if ($domain === self::DOMAIN_SPECIALIST) {
                $payment = SpecialistInvoicePayment::on($conn)->whereKey($paymentId)->lockForUpdate()->first();
                if (!$payment) {
                    throw new NotFoundHttpException('Specialist payment submission not found.');
                }
                if ($payment->resolution_status === self::RESOLUTION_RECORDED) {
                    return [
                        'idempotent' => true,
                        'message'    => 'Reconciliation outcome has already been recorded.',
                        'detail'     => $this->getPaymentReviewDetail($domain, $paymentId),
                    ];
                }
                if ($payment->resolution_status !== self::RESOLUTION_REQUIRED) {
                    throw new ConflictHttpException('This payment is not awaiting financial reconciliation.');
                }

                $previousReason = $payment->resolution_reason;
                $payment->update([
                    'resolution_status' => self::RESOLUTION_RECORDED,
                    'metadata'          => array_merge($payment->metadata ?? [], [
                        'reconciliation' => [
                            'outcome'                    => $outcome,
                            'notes'                      => $notes,
                            'resolved_by'                => $admin->id,
                            'resolved_at'                => $now->toIso8601String(),
                            'previous_resolution_reason' => $previousReason,
                        ],
                    ]),
                ]);

                $this->recordAuditLog($conn, $admin->id, PlatformPaymentAuditLog::ACTION_PAYMENT_RESOLUTION_RECORDED, self::DOMAIN_SPECIALIST, 'specialist_invoice_payment', $payment->id, $payment->specialist_invoice_id, $payment->id, [
                    'outcome'           => $outcome,
                    'notes'             => $notes,
                    'resolution_reason' => $previousReason,
                ]);

                return [
                    'idempotent' => false,
                    'message'    => 'Reconciliation outcome recorded. No entitlement change was performed.',
                    'detail'     => $this->getPaymentReviewDetail($domain, $paymentId),
                ];
            }

            throw new NotFoundHttpException('Unknown billing domain.');
        });
    }

    private function deriveActivationStatus(string $invoiceStatus, string $subscriptionStatus, ?string $resolutionStatus): string
    {
        if ($resolutionStatus === self::RESOLUTION_REQUIRED) {
            return 'activation_blocked';
        }

        if ($invoiceStatus === 'paid') {
            return in_array(strtolower($subscriptionStatus), ['active', 'trialing'], true)
                ? 'activated'
                : 'not_activated';
        }

        return 'not_activated';
    }

    /**
     * Detect genuine received funds for an Organization invoice whose entitlement
     * activation must be blocked (settled twice, cancelled or expired). Returns the
     * authoritative reconciliation reason, or null when normal activation may proceed.
     */
    private function detectOrganizationActivationBlock(Invoice $invoice): ?string
    {
        if ($invoice->status === Invoice::STATUS_PAID) {
            return 'A second successful payment was received for an invoice that had already been settled. Duplicate entitlement activation was prevented and the received funds were preserved for reconciliation.';
        }

        if ($invoice->status === Invoice::STATUS_CANCELLED) {
            return 'Received funds arrived after the invoice was cancelled. Entitlement activation was blocked and the received funds were preserved for reconciliation.';
        }

        if ($invoice->status === Invoice::STATUS_EXPIRED) {
            return 'Received funds arrived after the invoice expired. Entitlement activation was blocked and the received funds were preserved for reconciliation.';
        }

        return null;
    }

    /**
     * Detect genuine received funds for a Specialist invoice whose entitlement
     * activation must be blocked (settled twice, cancelled or expired). Returns the
     * authoritative reconciliation reason, or null when normal activation may proceed.
     */
    private function detectSpecialistActivationBlock(SpecialistInvoice $invoice): ?string
    {
        if ($invoice->status === SpecialistInvoice::STATUS_PAID) {
            return 'A second successful payment was received for an invoice that had already been settled. Duplicate entitlement activation was prevented and the received funds were preserved for reconciliation.';
        }

        if ($invoice->status === SpecialistInvoice::STATUS_CANCELLED) {
            return 'Received funds arrived after the invoice was cancelled. Entitlement activation was blocked and the received funds were preserved for reconciliation.';
        }

        if ($invoice->status === SpecialistInvoice::STATUS_EXPIRED) {
            return 'Received funds arrived after the invoice expired. Entitlement activation was blocked and the received funds were preserved for reconciliation.';
        }

        return null;
    }

    /**
     * Persist genuinely received funds whose entitlement activation is blocked,
     * WITHOUT performing duplicate activation. Used for duplicate/second charges,
     * funds received after invoice expiry, and conflicting transaction references.
     * The funds are preserved against the payment and surfaced in the reconciliation
     * queue; the reason is recorded immutably in the audit trail.
     */
    private function recordReceivedFundsForResolution(
        string $conn,
        InvoicePayment|SpecialistInvoicePayment $payment,
        string $domain,
        Invoice|SpecialistInvoice $invoice,
        ?PlatformPaymentMethod $method,
        User $admin,
        float $receivedAmount,
        ?string $notes,
        string $reason,
        string $ownerId
    ): array {
        $now = Carbon::now();
        $rawRef = (string) ($payment->external_reference ?? $payment->transaction_id ?? '');
        $reasonFinal = $reason;

        if ($method && $rawRef !== '') {
            if ($this->referenceService->hasSettledConflict($method, $rawRef, $conn)) {
                $reasonFinal .= ' A conflicting settled transaction reference was detected and preserved for review.';
            } else {
                try {
                    DB::connection($conn)->transaction(function () use ($method, $domain, $invoice, $payment, $rawRef, $conn) {
                        $this->referenceService->markSettled($method, $domain, $invoice->id, $payment->id, $rawRef, $conn);
                    });
                } catch (\Throwable $e) {
                    $reasonFinal .= ' The transaction reference could not be recorded as settled and requires manual verification.';
                }
            }
        }

        $isOrganization = $domain === self::DOMAIN_ORGANIZATION;

        $payment->update([
            'status'             => $isOrganization
                ? InvoicePayment::STATUS_VERIFIED
                : SpecialistInvoicePayment::STATUS_VERIFIED,
            'verified_amount'    => $receivedAmount,
            'verified_at'        => $now,
            'verified_by'        => $admin->id,
            'verification_notes' => $notes,
            'processed_at'       => $now,
            'resolution_status'  => self::RESOLUTION_REQUIRED,
            'resolution_reason'  => $reasonFinal,
        ]);

        $this->recordAuditLog(
            $conn,
            $admin->id,
            PlatformPaymentAuditLog::ACTION_PAYMENT_RESOLUTION_REQ,
            $domain,
            $isOrganization ? 'invoice_payment' : 'specialist_invoice_payment',
            $payment->id,
            $invoice->id,
            $payment->id,
            [
                'reason'             => $reasonFinal,
                'received_amount'    => $receivedAmount,
                'currency'           => $invoice->currency,
                'external_reference' => $payment->external_reference,
            ]
        );

        app(SubscriptionNotificationService::class)->notifyPaymentRequiresManualResolution(
            $domain,
            $ownerId,
            $payment->id,
            $invoice->invoice_number,
            $reasonFinal,
            $conn
        );

        return [
            'idempotent'                 => false,
            'requires_manual_resolution' => true,
            'resolution_reason'          => $reasonFinal,
            'message'                    => 'Received funds recorded for financial reconciliation. No duplicate entitlement activation was performed.',
        ];
    }

    /**
     * Atomic concurrency-safe manual deposit approval.
     *
     * Executes all 10 steps on a single DB transaction (`$conn`):
     * lock payment -> lock invoice -> lock subscription/owner -> revalidate ->
     * verify exact amount/currency -> claim shared settlement reference ->
     * check stale-purchase compatibility -> update payment & invoice ->
     * activate subscription (or mark requires_manual_resolution) -> record audit logs.
     */
    public function approvePayment(string $domain, string $paymentId, User $admin, array $payload): array
    {
        if (empty($payload['confirmed_funds_received'])) {
            throw ValidationException::withMessages([
                'confirmed_funds_received' => ['Explicit confirmation that received funds were verified is required.'],
            ]);
        }

        $verifiedAmount = (float) ($payload['verified_amount'] ?? -1);
        $notes = isset($payload['verification_notes']) ? trim((string) $payload['verification_notes']) : null;
        $conn = $this->adminConnection();

        if ($domain === self::DOMAIN_ORGANIZATION) {
            return $this->approveOrganizationPayment($paymentId, $admin, $verifiedAmount, $notes, $conn);
        }

        if ($domain === self::DOMAIN_SPECIALIST) {
            return $this->approveSpecialistPayment($paymentId, $admin, $verifiedAmount, $notes, $conn);
        }

        throw new NotFoundHttpException('Unknown billing domain.');
    }

    /**
     * Authorized rejection of a pending manual deposit submission.
     * Preserves customer history, releases unverified ref claim, and NEVER suspends
     * an existing valid subscription or reverses an already verified payment.
     */
    public function rejectPayment(string $domain, string $paymentId, User $admin, array $payload): array
    {
        $reason = trim((string) ($payload['rejection_reason'] ?? $payload['reason'] ?? ''));
        if ($reason === '') {
            throw ValidationException::withMessages([
                'rejection_reason' => ['A clear rejection reason is required.'],
            ]);
        }

        $notes = isset($payload['verification_notes']) ? trim((string) $payload['verification_notes']) : null;
        $conn = $this->adminConnection();

        return DB::connection($conn)->transaction(function () use ($domain, $paymentId, $admin, $reason, $notes, $conn): array {
            $now = Carbon::now();

            if ($domain === self::DOMAIN_ORGANIZATION) {
                $payment = InvoicePayment::on($conn)->whereKey($paymentId)->lockForUpdate()->first();
                if (!$payment) {
                    throw new NotFoundHttpException('Organization payment submission not found.');
                }

                if ($payment->payment_gateway !== null) {
                    throw ValidationException::withMessages([
                        'payment' => ['Automated gateway payments cannot be manually rejected. Gateway state is governed by server-side verification.'],
                    ]);
                }

                $invoice = Invoice::on($conn)->whereKey($payment->invoice_id)->lockForUpdate()->firstOrFail();

                if ($payment->status === InvoicePayment::STATUS_VERIFIED) {
                    throw new ConflictHttpException('Cannot reject an already verified payment.');
                }

                if ($payment->status === InvoicePayment::STATUS_REJECTED) {
                    return [
                        'idempotent' => true,
                        'message'    => 'Payment submission is already rejected.',
                        'detail'     => $this->getPaymentReviewDetail($domain, $paymentId),
                    ];
                }

                if (!in_array($payment->status, [InvoicePayment::STATUS_PENDING_VERIFICATION, InvoicePayment::STATUS_AWAITING_PAYMENT], true)) {
                    throw ValidationException::withMessages([
                        'payment' => ['Only pending verification submissions can be rejected.'],
                    ]);
                }

                $this->referenceService->releasePendingForPayment(self::DOMAIN_ORGANIZATION, $payment->id, $conn);

                $payment->update([
                    'status'             => InvoicePayment::STATUS_REJECTED,
                    'rejection_reason'   => $reason,
                    'verification_notes' => $notes,
                    'verified_by'        => $admin->id,
                    'metadata'           => array_merge($payment->metadata ?? [], [
                        'rejected_by' => $admin->id,
                        'rejected_at' => $now->toIso8601String(),
                    ]),
                ]);

                if ($invoice->status !== Invoice::STATUS_PAID) {
                    $invoice->update(['status' => Invoice::STATUS_REJECTED]);
                }

                $this->recordAuditLog($conn, $admin->id, PlatformPaymentAuditLog::ACTION_PAYMENT_REJECTED, self::DOMAIN_ORGANIZATION, 'invoice_payment', $payment->id, $invoice->id, $payment->id, [
                    'reason'             => $reason,
                    'external_reference' => $payment->external_reference,
                ]);

                if ($invoice->subscription_id) {
                    BillingEvent::on($conn)->create([
                        'subscription_id' => $invoice->subscription_id,
                        'type'            => 'manual_deposit_rejected',
                        'description'     => 'Manual deposit submission rejected',
                        'payload'         => [
                            'invoice_id' => $invoice->id,
                            'payment_id' => $payment->id,
                            'reason'     => $reason,
                        ],
                    ]);
                }

                $orgId = $invoice->subscription?->organization_id ?? $invoice->provider?->organization_id;
                if ($orgId) {
                    app(SubscriptionNotificationService::class)->notifyPaymentRejected(
                        self::DOMAIN_ORGANIZATION,
                        (string) $orgId,
                        $payment->id,
                        $invoice->invoice_number,
                        $reason,
                        $conn
                    );
                }

                return [
                    'idempotent' => false,
                    'message'    => 'Payment submission rejected. Existing customer entitlements preserved.',
                    'detail'     => $this->getPaymentReviewDetail($domain, $paymentId),
                ];
            }

            if ($domain === self::DOMAIN_SPECIALIST) {
                $payment = SpecialistInvoicePayment::on($conn)->whereKey($paymentId)->lockForUpdate()->first();
                if (!$payment) {
                    throw new NotFoundHttpException('Specialist payment submission not found.');
                }

                if ($payment->payment_gateway !== null) {
                    throw ValidationException::withMessages([
                        'payment' => ['Automated gateway payments cannot be manually rejected. Gateway state is governed by server-side verification.'],
                    ]);
                }

                DB::connection($conn)->statement(
                    "SELECT set_config('app.current_specialist_id', ?, true)",
                    [$payment->specialist_id]
                );

                $invoice = SpecialistInvoice::on($conn)->whereKey($payment->specialist_invoice_id)->lockForUpdate()->firstOrFail();

                if ($payment->status === SpecialistInvoicePayment::STATUS_VERIFIED) {
                    throw new ConflictHttpException('Cannot reject an already verified payment.');
                }

                if ($payment->status === SpecialistInvoicePayment::STATUS_REJECTED) {
                    return [
                        'idempotent' => true,
                        'message'    => 'Payment submission is already rejected.',
                        'detail'     => $this->getPaymentReviewDetail($domain, $paymentId),
                    ];
                }

                if ($payment->status !== SpecialistInvoicePayment::STATUS_PENDING_VERIFICATION) {
                    throw ValidationException::withMessages([
                        'payment' => ['Only pending verification submissions can be rejected.'],
                    ]);
                }

                $this->referenceService->releasePendingForPayment(self::DOMAIN_SPECIALIST, $payment->id, $conn);

                $payment->update([
                    'status'             => SpecialistInvoicePayment::STATUS_REJECTED,
                    'rejection_reason'   => $reason,
                    'verification_notes' => $notes,
                    'verified_by'        => $admin->id,
                    'metadata'           => array_merge($payment->metadata ?? [], [
                        'rejected_by' => $admin->id,
                        'rejected_at' => $now->toIso8601String(),
                    ]),
                ]);

                if ($invoice->status !== SpecialistInvoice::STATUS_PAID) {
                    $invoice->update(['status' => SpecialistInvoice::STATUS_REJECTED]);
                }

                $this->recordAuditLog($conn, $admin->id, PlatformPaymentAuditLog::ACTION_PAYMENT_REJECTED, self::DOMAIN_SPECIALIST, 'specialist_invoice_payment', $payment->id, $invoice->id, $payment->id, [
                    'reason'             => $reason,
                    'external_reference' => $payment->external_reference,
                ]);

                app(SubscriptionNotificationService::class)->notifyPaymentRejected(
                    self::DOMAIN_SPECIALIST,
                    $payment->specialist_id,
                    $payment->id,
                    $invoice->invoice_number,
                    $reason,
                    $conn
                );

                return [
                    'idempotent' => false,
                    'message'    => 'Payment submission rejected. Existing Specialist entitlements preserved.',
                    'detail'     => $this->getPaymentReviewDetail($domain, $paymentId),
                ];
            }

            throw new NotFoundHttpException('Unknown billing domain.');
        });
    }

    /**
     * Paginated audit history for platform administrators.
     */
    public function listAuditLogs(array $filters = []): array
    {
        $conn = $this->adminConnection();
        $perPage = max(1, min(50, (int) ($filters['per_page'] ?? 20)));
        $page = max(1, (int) ($filters['page'] ?? 1));

        $query = PlatformPaymentAuditLog::on($conn)->with('actor')->orderByDesc('created_at');

        if (!empty($filters['domain']) && $filters['domain'] !== 'all') {
            $query->where('billing_domain', $filters['domain']);
        }

        if (!empty($filters['action'])) {
            $query->where('action', $filters['action']);
        }

        $total = (clone $query)->count();
        $logs = (clone $query)->forPage($page, $perPage)->get();

        return [
            'items' => $logs->map(fn (PlatformPaymentAuditLog $log) => [
                'id'             => $log->id,
                'action'         => $log->action,
                'billing_domain' => $log->billing_domain,
                'subject_type'   => $log->subject_type,
                'subject_id'     => $log->subject_id,
                'invoice_id'     => $log->invoice_id,
                'payment_id'     => $log->payment_id,
                'actor_name'     => $log->actor?->name,
                'actor_email'    => $log->actor?->email,
                'metadata'       => $log->metadata,
                'created_at'     => $log->created_at?->toIso8601String(),
            ])->values()->all(),
            'meta'  => [
                'current_page' => $page,
                'per_page'     => $perPage,
                'total'        => $total,
                'last_page'    => max(1, (int) ceil($total / $perPage)),
            ],
        ];
    }

    public function recordMethodAudit(User $actor, string $action, PlatformPaymentMethod $method, array $extra = []): void
    {
        $conn = $this->adminConnection();
        $this->recordAuditLog(
            $conn,
            $actor->id,
            $action,
            'platform',
            'platform_payment_method',
            $method->id,
            null,
            null,
            array_merge([
                'name'            => $method->name,
                'method_category' => $method->method_category,
                'is_active'       => $method->is_active,
                'currency'        => $method->currency,
                'destination'     => $method->destination,
            ], $extra)
        );
    }

    private function approveOrganizationPayment(
        string $paymentId,
        User $admin,
        float $verifiedAmount,
        ?string $notes,
        string $conn
    ): array {
        $result = DB::connection($conn)->transaction(function () use ($paymentId, $admin, $verifiedAmount, $notes, $conn): array {
            $payment = InvoicePayment::on($conn)->whereKey($paymentId)->lockForUpdate()->first();
            if (!$payment) {
                throw new NotFoundHttpException('Organization payment submission not found.');
            }

            if ($payment->payment_gateway !== null) {
                throw ValidationException::withMessages([
                    'payment' => ['Automated Flutterwave gateway payments must be verified via authoritative gateway verification and cannot be manually approved.'],
                ]);
            }

            $invoice = Invoice::on($conn)->whereKey($payment->invoice_id)->lockForUpdate()->firstOrFail();

            // Resolve organization ownership
            $subscription = $invoice->subscription_id
                ? Subscription::on($conn)->whereKey($invoice->subscription_id)->lockForUpdate()->first()
                : null;
            $organizationId = $invoice->metadata['organization_id']
                ?? $subscription?->organization_id
                ?? $invoice->provider?->organization_id;

            if (!$organizationId) {
                throw new ConflictHttpException('Invoice is missing Organization ownership metadata.');
            }

            DB::connection($conn)->statement(
                "SELECT set_config('app.current_organization_id', ?, true)",
                [(string) $organizationId]
            );

            $organization = Organization::on($conn)->whereKey($organizationId)->lockForUpdate()->firstOrFail();
            $liveSub = Subscription::on($conn)
                ->where('organization_id', $organization->id)
                ->live()
                ->lockForUpdate()
                ->first();

            // Idempotency: repeated approval on an already verified payment returns success safely
            if ($payment->status === InvoicePayment::STATUS_VERIFIED && $invoice->status === Invoice::STATUS_PAID) {
                return [
                    'idempotent'                 => true,
                    'requires_manual_resolution' => $payment->resolution_status === self::RESOLUTION_REQUIRED,
                    'resolution_reason'          => $payment->resolution_reason,
                    'message'                    => 'Payment has already been verified.',
                    'rep_provider_id'            => $subscription?->representativeProviderId(),
                ];
            }

            if ($payment->status !== InvoicePayment::STATUS_PENDING_VERIFICATION) {
                throw ValidationException::withMessages([
                    'payment' => ['Only pending verification submissions can be approved.'],
                ]);
            }

            // Validate method & currency & exact amount
            $method = $payment->platform_payment_method_id
                ? PlatformPaymentMethod::on($conn)->find($payment->platform_payment_method_id)
                : null;

            if (!$method) {
                throw ValidationException::withMessages([
                    'payment_method' => ['Associated platform payment method could not be resolved.'],
                ]);
            }

            if (strtoupper((string) $method->currency) !== strtoupper((string) $invoice->currency)) {
                throw ValidationException::withMessages([
                    'currency' => ['Payment method currency does not match invoice currency.'],
                ]);
            }

            if (abs($verifiedAmount - (float) $invoice->total) > 0.01) {
                throw ValidationException::withMessages([
                    'verified_amount' => [
                        sprintf(
                            'Verified amount (%.2f) must match authoritative invoice total (%.2f %s).',
                            $verifiedAmount,
                            (float) $invoice->total,
                            $invoice->currency
                        ),
                    ],
                ]);
            }

            $rawRef = (string) ($payment->external_reference ?? $payment->transaction_id ?? '');
            if ($rawRef === '') {
                throw ValidationException::withMessages([
                    'external_reference' => ['Transaction reference is required before settlement.'],
                ]);
            }

            // PO-2: genuine received funds whose entitlement activation is blocked
            // (duplicate second charge, funds after cancellation/expiry) are preserved
            // and surfaced for financial reconciliation instead of being discarded.
            $blockedReason = $this->detectOrganizationActivationBlock($invoice);
            if ($blockedReason !== null) {
                return $this->recordReceivedFundsForResolution(
                    $conn,
                    $payment,
                    self::DOMAIN_ORGANIZATION,
                    $invoice,
                    $method,
                    $admin,
                    $verifiedAmount,
                    $notes,
                    $blockedReason,
                    (string) $organization->id
                );
            }

            // PO-2: a conflicting settled transaction reference must not silently
            // discard genuinely received funds.
            if ($this->referenceService->hasSettledConflict($method, $rawRef, $conn)) {
                return $this->recordReceivedFundsForResolution(
                    $conn,
                    $payment,
                    self::DOMAIN_ORGANIZATION,
                    $invoice,
                    $method,
                    $admin,
                    $verifiedAmount,
                    $notes,
                    'Received funds could not be matched to a unique settlement reference because a conflicting settled transaction reference was detected.',
                    (string) $organization->id
                );
            }

            // Atomically claim settlement reference across BOTH billing domains
            $this->referenceService->markSettled(
                $method,
                self::DOMAIN_ORGANIZATION,
                $invoice->id,
                $payment->id,
                $rawRef,
                $conn
            );

            // Check stale purchase compatibility BEFORE mutating subscription
            $meta = $invoice->metadata ?? [];
            $kind = $meta['kind'] ?? null;
            $purpose = $invoice->billing_purpose ?? ($meta['billing_purpose'] ?? $kind ?? 'initial_paid');
            $targetPlanId = $meta['target_plan_id'] ?? $meta['plan_id'] ?? $subscription?->plan_id;
            $targetCycle = (string) ($meta['billing_cycle'] ?? $subscription?->billing_cycle ?? 'monthly');
            $isProrated = (bool) ($meta['prorated'] ?? false);
            $targetPlan = $targetPlanId ? Plan::on($conn)->find($targetPlanId) : null;

            $staleReason = $this->detectOrganizationStaleReason(
                $subscription,
                $liveSub,
                $targetPlan,
                $purpose,
                $meta,
                $isProrated
            );

            $now = Carbon::now();

            if ($staleReason !== null) {
                $payment->update([
                    'status'             => InvoicePayment::STATUS_VERIFIED,
                    'verified_amount'    => $invoice->total,
                    'verified_at'        => $now,
                    'verified_by'        => $admin->id,
                    'verification_notes' => $notes,
                    'processed_at'       => $now,
                    'resolution_status'  => self::RESOLUTION_REQUIRED,
                    'resolution_reason'  => $staleReason,
                ]);

                $invoice->update([
                    'status'   => Invoice::STATUS_PAID,
                    'paid_at'  => $now,
                    'metadata' => array_merge($meta, [
                        'resolution_status' => self::RESOLUTION_REQUIRED,
                        'resolution_reason' => $staleReason,
                    ]),
                ]);

                $this->recordAuditLog($conn, $admin->id, PlatformPaymentAuditLog::ACTION_PAYMENT_RESOLUTION_REQ, self::DOMAIN_ORGANIZATION, 'invoice_payment', $payment->id, $invoice->id, $payment->id, [
                    'reason'             => $staleReason,
                    'verified_amount'    => (float) $invoice->total,
                    'external_reference' => $payment->external_reference,
                ]);

                // Persist the verified payment on the Organization billing
                // timeline even when activation is deferred to resolution —
                // otherwise the customer sees no history after submission.
                if ($invoice->subscription_id) {
                    BillingEvent::on($conn)->create([
                        'subscription_id' => $invoice->subscription_id,
                        'type'            => 'payment_verified',
                        'description'     => 'Payment verified; funds recorded pending manual resolution',
                        'payload'         => [
                            'invoice_id'         => $invoice->id,
                            'payment_id'         => $payment->id,
                            'verified_amount'    => (float) $invoice->total,
                            'currency'           => $invoice->currency,
                            'external_reference' => $payment->external_reference,
                            'resolution_reason'  => $staleReason,
                        ],
                    ]);
                }

                app(SubscriptionNotificationService::class)->notifyPaymentRequiresManualResolution(
                    self::DOMAIN_ORGANIZATION,
                    $organization->id,
                    $payment->id,
                    $invoice->invoice_number,
                    $staleReason,
                    $conn
                );

                return [
                    'idempotent'                 => false,
                    'requires_manual_resolution' => true,
                    'resolution_reason'          => $staleReason,
                    'message'                    => 'Funds verified and recorded, but transition requires manual administrative resolution because subscription state changed.',
                    'rep_provider_id'            => null,
                    'organization_id'            => $organization->id,
                ];
            }

            // Record payment settlement + paid invoice + subscription activation together
            $payment->update([
                'status'             => InvoicePayment::STATUS_VERIFIED,
                'verified_amount'    => $invoice->total,
                'verified_at'        => $now,
                'verified_by'        => $admin->id,
                'verification_notes' => $notes,
                'processed_at'       => $now,
            ]);

            $invoice->update([
                'status'         => Invoice::STATUS_PAID,
                'paid_at'        => $now,
                'payment_method' => $method->type,
            ]);

            // Persist the verified payment on the Organization billing
            // timeline for every settlement (subscription activation and
            // add-on purchases alike) so payment history is never silent.
            if ($invoice->subscription_id) {
                BillingEvent::on($conn)->create([
                    'subscription_id' => $invoice->subscription_id,
                    'type'            => 'payment_verified',
                    'description'     => $kind === 'add_on'
                        ? 'Payment verified and add-on purchase settled'
                        : 'Payment verified and invoice settled',
                    'payload'         => [
                        'invoice_id'         => $invoice->id,
                        'payment_id'         => $payment->id,
                        'verified_amount'    => (float) $invoice->total,
                        'currency'           => $invoice->currency,
                        'external_reference' => $payment->external_reference,
                        'billing_purpose'    => $purpose,
                    ],
                ]);
            }

            $activatedSub = null;
            $addOnActivated = false;

            if ($kind === 'add_on') {
                // Add-on settlements grant purchased capacity and must NEVER
                // mutate the Organization subscription — the invoice merely
                // references it. Capacity is granted idempotently (invoice-
                // scoped), so a repeated approval can never double-grant.
                $addOnActivated = app(\App\Services\AddOnActivationService::class)
                    ->activateFromInvoice($invoice, $conn);
            } elseif ($subscription) {
                if ($kind === 'plan_upgrade' || in_array($purpose, ['trial_conversion', 'upgrade', 'cycle_change'], true)) {
                    $activatedSub = $this->subscriptionService->applyPaidUpgrade(
                        $subscription->id,
                        (string) $targetPlanId,
                        $targetCycle,
                        $conn
                    );
                } elseif ($kind === 'renewal' || $purpose === 'renewal') {
                    $activatedSub = $this->subscriptionService->applyPaidRenewal(
                        $subscription->id,
                        $targetCycle,
                        $targetPlanId ? (string) $targetPlanId : null,
                        $conn
                    );
                } else {
                    $activatedSub = $this->subscriptionService->activateSubscription($subscription->id, $conn);
                }
            }

            $this->recordAuditLog($conn, $admin->id, PlatformPaymentAuditLog::ACTION_PAYMENT_VERIFIED, self::DOMAIN_ORGANIZATION, 'invoice_payment', $payment->id, $invoice->id, $payment->id, [
                'verified_amount'    => (float) $invoice->total,
                'currency'           => $invoice->currency,
                'external_reference' => $payment->external_reference,
                'destination'        => $payment->destination_snapshot,
            ]);
            $this->recordAuditLog($conn, $admin->id, PlatformPaymentAuditLog::ACTION_INVOICE_SETTLED, self::DOMAIN_ORGANIZATION, 'invoice', $invoice->id, $invoice->id, $payment->id, [
                'invoice_number' => $invoice->invoice_number,
                'total'          => (float) $invoice->total,
            ]);
            if ($activatedSub) {
                $this->recordAuditLog($conn, $admin->id, PlatformPaymentAuditLog::ACTION_SUBSCRIPTION_ACTIVATED, self::DOMAIN_ORGANIZATION, 'subscription', $activatedSub->id, $invoice->id, $payment->id, [
                    'plan_id'       => $activatedSub->plan_id,
                    'billing_cycle' => $activatedSub->billing_cycle,
                    'status'        => $activatedSub->status,
                ]);
            }

            $downgradeApplied = (bool) ($meta['scheduled_downgrade_applied'] ?? false)
                || ($subscription && ($kind === 'renewal' || $purpose === 'renewal') && $targetPlan && $subscription->plan_id !== $targetPlan->id);

            if ($kind === 'add_on') {
                app(SubscriptionNotificationService::class)->notifyAddOnPaymentVerified(
                    (string) $organization->id,
                    $payment->id,
                    $invoice->id,
                    $invoice->invoice_number,
                    (string) ($meta['product_name'] ?? $meta['product_code'] ?? 'Add-on'),
                    $conn
                );
            } else {
                app(SubscriptionNotificationService::class)->notifyPaymentVerifiedAndActivated(
                    self::DOMAIN_ORGANIZATION,
                    $organization->id,
                    $payment->id,
                    $invoice->id,
                    $invoice->invoice_number,
                    $targetPlan?->name ?? $activatedSub?->plan?->name ?? 'Subscription',
                    $targetCycle,
                    $downgradeApplied,
                    $conn
                );
            }

            return [
                'idempotent'                 => false,
                'requires_manual_resolution' => false,
                'resolution_reason'          => null,
                'message'                    => $kind === 'add_on'
                    ? 'Payment verified, invoice settled, and add-on capacity activated.'
                    : 'Payment verified, invoice settled, and Organization subscription activated.',
                'rep_provider_id'            => $activatedSub?->representativeProviderId(),
                'add_on_activated'           => $addOnActivated,
                'organization_id'            => $organization->id,
            ];
        });

        if (!empty($result['organization_id'])) {
            $this->capabilityResolver->clearOrganizationCache($result['organization_id']);
        } elseif (!empty($result['rep_provider_id'])) {
            $this->capabilityResolver->clearCache($result['rep_provider_id']);
        }

        return [
            'idempotent'                 => $result['idempotent'],
            'requires_manual_resolution' => $result['requires_manual_resolution'],
            'resolution_reason'          => $result['resolution_reason'],
            'message'                    => $result['message'],
            'detail'                     => $this->getPaymentReviewDetail(self::DOMAIN_ORGANIZATION, $paymentId),
        ];
    }

    private function approveSpecialistPayment(
        string $paymentId,
        User $admin,
        float $verifiedAmount,
        ?string $notes,
        string $conn
    ): array {
        $result = DB::connection($conn)->transaction(function () use ($paymentId, $admin, $verifiedAmount, $notes, $conn): array {
            $payment = SpecialistInvoicePayment::on($conn)->whereKey($paymentId)->lockForUpdate()->first();
            if (!$payment) {
                throw new NotFoundHttpException('Specialist payment submission not found.');
            }

            if ($payment->payment_gateway !== null) {
                throw ValidationException::withMessages([
                    'payment' => ['Automated Flutterwave gateway payments must be verified via authoritative gateway verification and cannot be manually approved.'],
                ]);
            }

            DB::connection($conn)->statement(
                "SELECT set_config('app.current_specialist_id', ?, true)",
                [$payment->specialist_id]
            );

            $specialist = Specialist::on($conn)->whereKey($payment->specialist_id)->lockForUpdate()->firstOrFail();
            $invoice = SpecialistInvoice::on($conn)->whereKey($payment->specialist_invoice_id)->lockForUpdate()->firstOrFail();
            $liveSub = SpecialistSubscription::on($conn)
                ->where('specialist_id', $specialist->id)
                ->live()
                ->lockForUpdate()
                ->first();

            // Idempotency
            if ($payment->status === SpecialistInvoicePayment::STATUS_VERIFIED && $invoice->status === SpecialistInvoice::STATUS_PAID) {
                return [
                    'idempotent'                 => true,
                    'requires_manual_resolution' => $payment->resolution_status === self::RESOLUTION_REQUIRED,
                    'resolution_reason'          => $payment->resolution_reason,
                    'message'                    => 'Payment has already been verified.',
                    'specialist_id'              => $specialist->id,
                ];
            }

            if ($payment->status !== SpecialistInvoicePayment::STATUS_PENDING_VERIFICATION) {
                throw ValidationException::withMessages([
                    'payment' => ['Only pending verification submissions can be approved.'],
                ]);
            }

            $method = $payment->platform_payment_method_id
                ? PlatformPaymentMethod::on($conn)->find($payment->platform_payment_method_id)
                : null;

            if (!$method) {
                throw ValidationException::withMessages([
                    'payment_method' => ['Associated platform payment method could not be resolved.'],
                ]);
            }

            if (strtoupper((string) $method->currency) !== strtoupper((string) $invoice->currency)) {
                throw ValidationException::withMessages([
                    'currency' => ['Payment method currency does not match invoice currency.'],
                ]);
            }

            if (abs($verifiedAmount - (float) $invoice->total) > 0.01) {
                throw ValidationException::withMessages([
                    'verified_amount' => [
                        sprintf(
                            'Verified amount (%.2f) must match authoritative invoice total (%.2f %s).',
                            $verifiedAmount,
                            (float) $invoice->total,
                            $invoice->currency
                        ),
                    ],
                ]);
            }

            $rawRef = (string) ($payment->external_reference ?? '');
            if ($rawRef === '') {
                throw ValidationException::withMessages([
                    'external_reference' => ['Transaction reference is required before settlement.'],
                ]);
            }

            // PO-2: genuine received funds whose entitlement activation is blocked
            // (duplicate second charge, funds after cancellation/expiry) are preserved
            // and surfaced for financial reconciliation instead of being discarded.
            $blockedReason = $this->detectSpecialistActivationBlock($invoice);
            if ($blockedReason !== null) {
                return array_merge(
                    $this->recordReceivedFundsForResolution(
                        $conn,
                        $payment,
                        self::DOMAIN_SPECIALIST,
                        $invoice,
                        $method,
                        $admin,
                        $verifiedAmount,
                        $notes,
                        $blockedReason,
                        (string) $specialist->id
                    ),
                    ['specialist_id' => $specialist->id]
                );
            }

            // PO-2: a conflicting settled transaction reference must not silently
            // discard genuinely received funds.
            if ($this->referenceService->hasSettledConflict($method, $rawRef, $conn)) {
                return array_merge(
                    $this->recordReceivedFundsForResolution(
                        $conn,
                        $payment,
                        self::DOMAIN_SPECIALIST,
                        $invoice,
                        $method,
                        $admin,
                        $verifiedAmount,
                        $notes,
                        'Received funds could not be matched to a unique settlement reference because a conflicting settled transaction reference was detected.',
                        (string) $specialist->id
                    ),
                    ['specialist_id' => $specialist->id]
                );
            }

            // Atomically claim settlement reference across BOTH billing domains
            $this->referenceService->markSettled(
                $method,
                self::DOMAIN_SPECIALIST,
                $invoice->id,
                $payment->id,
                $rawRef,
                $conn
            );

            $plan = Plan::on($conn)->find($invoice->plan_id);
            $meta = $invoice->metadata ?? [];
            $isProrated = (bool) ($meta['prorated'] ?? false);

            $staleReason = $this->detectSpecialistStaleReason($invoice, $liveSub, $plan, $isProrated);
            $now = Carbon::now();

            if ($staleReason !== null) {
                $payment->update([
                    'status'             => SpecialistInvoicePayment::STATUS_VERIFIED,
                    'verified_amount'    => $invoice->total,
                    'verified_at'        => $now,
                    'verified_by'        => $admin->id,
                    'verification_notes' => $notes,
                    'resolution_status'  => self::RESOLUTION_REQUIRED,
                    'resolution_reason'  => $staleReason,
                ]);

                $invoice->update([
                    'status'   => SpecialistInvoice::STATUS_PAID,
                    'paid_at'  => $now,
                    'metadata' => array_merge($meta, [
                        'resolution_status' => self::RESOLUTION_REQUIRED,
                        'resolution_reason' => $staleReason,
                    ]),
                ]);

                $this->recordAuditLog($conn, $admin->id, PlatformPaymentAuditLog::ACTION_PAYMENT_RESOLUTION_REQ, self::DOMAIN_SPECIALIST, 'specialist_invoice_payment', $payment->id, $invoice->id, $payment->id, [
                    'reason'             => $staleReason,
                    'verified_amount'    => (float) $invoice->total,
                    'external_reference' => $payment->external_reference,
                ]);

                app(SubscriptionNotificationService::class)->notifyPaymentRequiresManualResolution(
                    self::DOMAIN_SPECIALIST,
                    $specialist->id,
                    $payment->id,
                    $invoice->invoice_number,
                    $staleReason,
                    $conn
                );

                return [
                    'idempotent'                 => false,
                    'requires_manual_resolution' => true,
                    'resolution_reason'          => $staleReason,
                    'message'                    => 'Funds verified and recorded, but transition requires manual administrative resolution because Specialist subscription state changed.',
                    'specialist_id'              => $specialist->id,
                ];
            }

            $payment->update([
                'status'             => SpecialistInvoicePayment::STATUS_VERIFIED,
                'verified_amount'    => $invoice->total,
                'verified_at'        => $now,
                'verified_by'        => $admin->id,
                'verification_notes' => $notes,
            ]);

            $invoice->update([
                'status'  => SpecialistInvoice::STATUS_PAID,
                'paid_at' => $now,
            ]);

            $activatedSub = $this->specialistSubscriptionService->activatePaidPlan(
                $specialist,
                $plan,
                $invoice->billing_cycle,
                $invoice->billing_purpose,
                $isProrated && $liveSub && ($liveSub->billing_cycle ?: 'monthly') === $invoice->billing_cycle,
                $conn
            );

            $this->recordAuditLog($conn, $admin->id, PlatformPaymentAuditLog::ACTION_PAYMENT_VERIFIED, self::DOMAIN_SPECIALIST, 'specialist_invoice_payment', $payment->id, $invoice->id, $payment->id, [
                'verified_amount'    => (float) $invoice->total,
                'currency'           => $invoice->currency,
                'external_reference' => $payment->external_reference,
                'destination'        => $payment->destination_snapshot,
            ]);
            $this->recordAuditLog($conn, $admin->id, PlatformPaymentAuditLog::ACTION_INVOICE_SETTLED, self::DOMAIN_SPECIALIST, 'specialist_invoice', $invoice->id, $invoice->id, $payment->id, [
                'invoice_number' => $invoice->invoice_number,
                'total'          => (float) $invoice->total,
            ]);
            $this->recordAuditLog($conn, $admin->id, PlatformPaymentAuditLog::ACTION_SUBSCRIPTION_ACTIVATED, self::DOMAIN_SPECIALIST, 'specialist_subscription', $activatedSub->id, $invoice->id, $payment->id, [
                'plan_id'       => $activatedSub->plan_id,
                'billing_cycle' => $activatedSub->billing_cycle,
                'status'        => $activatedSub->status,
            ]);

            $downgradeApplied = (bool) ($meta['scheduled_downgrade_applied'] ?? false)
                || ($invoice->billing_purpose === SpecialistInvoice::PURPOSE_RENEWAL && $liveSub && $liveSub->plan_id !== $plan->id);

            app(SubscriptionNotificationService::class)->notifyPaymentVerifiedAndActivated(
                self::DOMAIN_SPECIALIST,
                $specialist->id,
                $payment->id,
                $invoice->id,
                $invoice->invoice_number,
                $plan->name ?? 'Specialist Plan',
                $invoice->billing_cycle,
                $downgradeApplied,
                $conn
            );

            return [
                'idempotent'                 => false,
                'requires_manual_resolution' => false,
                'resolution_reason'          => null,
                'message'                    => 'Payment verified, invoice settled, and Specialist subscription activated.',
                'specialist_id'              => $specialist->id,
            ];
        });

        app(SpecialistCapabilityResolver::class)->clearCache($result['specialist_id']);

        return [
            'idempotent'                 => $result['idempotent'],
            'requires_manual_resolution' => $result['requires_manual_resolution'],
            'resolution_reason'          => $result['resolution_reason'],
            'message'                    => $result['message'],
            'detail'                     => $this->getPaymentReviewDetail(self::DOMAIN_SPECIALIST, $paymentId),
        ];
    }

    private function detectOrganizationStaleReason(
        ?Subscription $invoiceSub,
        ?Subscription $liveSub,
        ?Plan $targetPlan,
        string $purpose,
        array $meta,
        bool $isProrated
    ): ?string {
        if (!$targetPlan || !$targetPlan->is_active || $targetPlan->provider_type === 'specialist') {
            return 'Requested Organization plan is unavailable or inactive.';
        }

        if ($isProrated) {
            $stillActiveSamePlan = $invoiceSub
                && $invoiceSub->status === 'active'
                && ($invoiceSub->ends_at === null || $invoiceSub->ends_at->isFuture())
                && (!isset($meta['current_plan_id']) || $invoiceSub->plan_id === $meta['current_plan_id']);

            if (!$stillActiveSamePlan) {
                return 'Prorated upgrade calculation became stale because the underlying subscription expired or switched plans before verification.';
            }
        }

        if ($invoiceSub && $invoiceSub->status === Subscription::STATUS_PENDING_PAYMENT && $liveSub && $liveSub->id !== $invoiceSub->id) {
            return 'Another live subscription became active for this organisation while this payment was pending.';
        }

        if ($purpose === 'renewal' && (!$invoiceSub || $invoiceSub->status !== 'active')) {
            return 'Organization subscription is no longer active for a renewal extension.';
        }

        return null;
    }

    public function detectSpecialistStaleReason(
        SpecialistInvoice $invoice,
        ?SpecialistSubscription $liveSub,
        ?Plan $plan,
        bool $isProrated
    ): ?string {
        if (!$plan || !$plan->is_active || $plan->provider_type !== 'specialist' || $plan->slug === 'specialist-free') {
            return 'Requested Specialist plan is unavailable or inactive.';
        }

        $meta = $invoice->metadata ?? [];

        if ($isProrated) {
            $stillActiveSamePlan = $liveSub
                && $liveSub->status === SpecialistSubscription::STATUS_ACTIVE
                && ($liveSub->ends_at === null || $liveSub->ends_at->isFuture())
                && (!isset($meta['current_plan_id']) || $liveSub->plan_id === $meta['current_plan_id']);

            if (!$stillActiveSamePlan) {
                return 'Prorated upgrade calculation became stale because the Specialist subscription expired or changed plans before verification.';
            }
        }

        if ($invoice->billing_purpose === SpecialistInvoice::PURPOSE_TRIAL_CONVERSION && $liveSub && $liveSub->status === SpecialistSubscription::STATUS_ACTIVE) {
            return 'A paid subscription is already active; trial conversion invoice requires administrative resolution.';
        }

        if ($invoice->billing_purpose === SpecialistInvoice::PURPOSE_RENEWAL && (!$liveSub || $liveSub->status !== SpecialistSubscription::STATUS_ACTIVE)) {
            return 'Specialist subscription is no longer active for a renewal extension.';
        }

        if (in_array($invoice->billing_purpose, [SpecialistInvoice::PURPOSE_INITIAL_PAID, SpecialistInvoice::PURPOSE_REACTIVATION], true) && $liveSub && $liveSub->status === SpecialistSubscription::STATUS_ACTIVE) {
            return 'An active paid subscription already exists for this Specialist; manual administrative resolution is required.';
        }

        return null;
    }

    private function aggregateResolutionByCurrency(
        string $conn,
        string $resolutionStatus,
        string $orgExpr,
        string $specExpr
    ): array {
        $db = DB::connection($conn);

        $orgRows = $db->table('invoice_payments')
            ->selectRaw("UPPER(COALESCE(currency, 'UGX')) AS currency, COALESCE(SUM({$orgExpr}), 0) AS total")
            ->where('resolution_status', $resolutionStatus)
            ->groupByRaw("UPPER(COALESCE(currency, 'UGX'))")
            ->get()
            ->keyBy('currency');

        $specRows = $db->table('specialist_invoice_payments')
            ->selectRaw("UPPER(COALESCE(currency, 'UGX')) AS currency, COALESCE(SUM({$specExpr}), 0) AS total")
            ->where('resolution_status', $resolutionStatus)
            ->groupByRaw("UPPER(COALESCE(currency, 'UGX'))")
            ->get()
            ->keyBy('currency');

        $currencies = $orgRows->keys()->merge($specRows->keys())->unique()->sort()->values();

        return $currencies->map(function (string $currency) use ($orgRows, $specRows) {
            $orgTotal = (float) ($orgRows->get($currency)->total ?? 0);
            $specTotal = (float) ($specRows->get($currency)->total ?? 0);
            return [
                'currency'           => $currency,
                'organization_total' => $orgTotal,
                'specialist_total'   => $specTotal,
                'total'              => $orgTotal + $specTotal,
            ];
        })->all();
    }

    private function aggregateByCurrency(
        string $conn,
        string $orgStatus,
        string $specStatus,
        string $orgExpr,
        string $specExpr,
        string $gatewayScope = 'all'
    ): array {
        $db = DB::connection($conn);

        $orgQuery = $db->table('invoice_payments')
            ->selectRaw("UPPER(COALESCE(currency, 'UGX')) AS currency, COALESCE(SUM({$orgExpr}), 0) AS total")
            ->where('status', $orgStatus)
            ->where(function ($q) {
                $q->whereNotNull('platform_payment_method_id')
                    ->orWhereNull('payment_gateway')
                    ->orWhere('status', InvoicePayment::STATUS_VERIFIED);
            });

        $specQuery = $db->table('specialist_invoice_payments')
            ->selectRaw("UPPER(COALESCE(currency, 'UGX')) AS currency, COALESCE(SUM({$specExpr}), 0) AS total")
            ->where('status', $specStatus);

        if ($gatewayScope === 'exclude_sandbox') {
            $orgQuery->whereNull('payment_gateway');
            $specQuery->whereNull('payment_gateway');
        } elseif ($gatewayScope === 'only_sandbox') {
            $orgQuery->whereNotNull('payment_gateway');
            $specQuery->whereNotNull('payment_gateway');
        }

        $orgRows = $orgQuery
            ->groupByRaw("UPPER(COALESCE(currency, 'UGX'))")
            ->get()
            ->keyBy('currency');

        $specRows = $specQuery
            ->groupByRaw("UPPER(COALESCE(currency, 'UGX'))")
            ->get()
            ->keyBy('currency');

        $currencies = $orgRows->keys()->merge($specRows->keys())->unique()->sort()->values();

        return $currencies->map(function (string $currency) use ($orgRows, $specRows) {
            $orgTotal = (float) ($orgRows->get($currency)->total ?? 0);
            $specTotal = (float) ($specRows->get($currency)->total ?? 0);
            return [
                'currency'           => $currency,
                'organization_total' => $orgTotal,
                'specialist_total'   => $specTotal,
                'total'              => $orgTotal + $specTotal,
            ];
        })->all();
    }

    private function findConflictingReferences(
        string $conn,
        ?PlatformPaymentMethod $method,
        ?string $rawReference,
        string $currentPaymentId
    ): array {
        if (!$rawReference) {
            return [];
        }

        $normalized = $method
            ? $this->referenceService->normalizeReference($method, $rawReference)
            : strtoupper(trim($rawReference));

        return PlatformPaymentReference::on($conn)
            ->where('normalized_reference', $normalized)
            ->where('payment_id', '!=', $currentPaymentId)
            ->whereIn('claim_state', [
                PlatformPaymentReference::STATE_PENDING_VERIFICATION,
                PlatformPaymentReference::STATE_SETTLED,
            ])
            ->get()
            ->map(fn (PlatformPaymentReference $r) => [
                'id'                   => $r->id,
                'billing_domain'       => $r->billing_domain,
                'invoice_id'           => $r->invoice_id,
                'payment_id'           => $r->payment_id,
                'claim_state'          => $r->claim_state,
                'destination_snapshot' => $r->destination_snapshot,
                'settled_at'           => $r->settled_at?->toIso8601String(),
            ])
            ->values()
            ->all();
    }

    private function getAuditLogsForInvoice(string $conn, string $domain, string $invoiceId): array
    {
        return PlatformPaymentAuditLog::on($conn)
            ->with('actor')
            ->where('billing_domain', $domain)
            ->where('invoice_id', $invoiceId)
            ->orderByDesc('created_at')
            ->limit(25)
            ->get()
            ->map(fn (PlatformPaymentAuditLog $log) => [
                'id'         => $log->id,
                'action'     => $log->action,
                'actor_name' => $log->actor?->name,
                'metadata'   => $log->metadata,
                'created_at' => $log->created_at?->toIso8601String(),
            ])
            ->values()
            ->all();
    }

    private function formatOrgAttempt(InvoicePayment $p): array
    {
        $normalizedStatus = $p->status === InvoicePayment::STATUS_VERIFIED
            ? ($p->payment_gateway ? 'gateway_verified' : 'verified')
            : ($p->payment_gateway && $p->status === 'pending' ? 'pending_gateway' : $p->status);

        return [
            'id'                      => $p->id,
            'status'                  => $normalizedStatus,
            'raw_status'              => $p->status,
            'payment_gateway'         => $p->payment_gateway,
            'payment_channel_kind'    => $p->payment_gateway ? 'gateway' : 'manual_deposit',
            'expected_amount'         => (float) $p->amount,
            'verified_amount'         => $p->verified_amount !== null ? (float) $p->verified_amount : null,
            'currency'                => $p->currency,
            'payment_method_id'       => $p->platform_payment_method_id,
            'payment_method_name'     => $p->payment_method_name_snapshot ?? $p->paymentMethod?->name ?? $p->payment_method,
            'method_category'         => $p->method_category_snapshot ?? $p->paymentMethod?->method_category,
            'recipient_name_snapshot' => $p->recipient_name_snapshot ?? $p->paymentMethod?->recipient_name,
            'destination_snapshot'    => $p->destination_snapshot ?? $p->paymentMethod?->destination,
            'payer_name'              => $p->payer_name,
            'payer_contact'           => $p->payer_contact,
            'external_reference'      => $p->external_reference ?? $p->transaction_id,
            'customer_notes'          => $p->customer_notes,
            'has_proof'               => !empty($p->proof_reference),
            'proof_download_url'      => !empty($p->proof_reference)
                ? '/api/v1/admin/platform-payments/proofs/organization/' . $p->id
                : null,
            'submitted_at'            => $p->submitted_at?->toIso8601String() ?? $p->created_at?->toIso8601String(),
            'verified_at'             => $p->verified_at?->toIso8601String(),
            'verified_by_name'        => $p->verifier?->name,
            'verification_notes'      => $p->verification_notes,
            'rejection_reason'        => $p->rejection_reason,
            'resolution_status'       => $p->resolution_status,
            'resolution_reason'       => $p->resolution_reason,
        ];
    }

    private function formatSpecialistAttempt(SpecialistInvoicePayment $p): array
    {
        $normalizedStatus = $p->status === SpecialistInvoicePayment::STATUS_VERIFIED
            ? ($p->payment_gateway ? 'gateway_verified' : 'verified')
            : ($p->payment_gateway && $p->status === SpecialistInvoicePayment::STATUS_AWAITING_PAYMENT
                ? 'pending_gateway'
                : ($p->payment_gateway && in_array($p->status, [
                    SpecialistInvoicePayment::STATUS_FAILED,
                    SpecialistInvoicePayment::STATUS_CANCELLED,
                ], true) ? 'gateway_failed' : $p->status));

        return [
            'id'                      => $p->id,
            'status'                  => $normalizedStatus,
            'raw_status'              => $p->status,
            'payment_gateway'         => $p->payment_gateway,
            'payment_channel_kind'    => $p->payment_gateway ? 'gateway' : 'manual_deposit',
            'expected_amount'         => (float) $p->expected_amount,
            'verified_amount'         => $p->verified_amount !== null ? (float) $p->verified_amount : null,
            'currency'                => $p->currency,
            'payment_method_id'       => $p->platform_payment_method_id,
            'payment_method_name'     => $p->payment_method_name_snapshot ?? $p->paymentMethod?->name,
            'method_category'         => $p->method_category_snapshot ?? $p->paymentMethod?->method_category,
            'recipient_name_snapshot' => $p->recipient_name_snapshot ?? $p->paymentMethod?->recipient_name,
            'destination_snapshot'    => $p->destination_snapshot ?? $p->paymentMethod?->destination,
            'payer_name'              => $p->payer_name,
            'payer_contact'           => $p->payer_contact,
            'external_reference'      => $p->external_reference,
            'customer_notes'          => $p->customer_notes,
            'has_proof'               => !empty($p->proof_reference),
            'proof_download_url'      => !empty($p->proof_reference)
                ? '/api/v1/admin/platform-payments/proofs/specialist/' . $p->id
                : null,
            'submitted_at'            => $p->submitted_at?->toIso8601String() ?? $p->created_at?->toIso8601String(),
            'verified_at'             => $p->verified_at?->toIso8601String(),
            'verified_by_name'        => $p->verifier?->name,
            'verification_notes'      => $p->verification_notes,
            'rejection_reason'        => $p->rejection_reason,
            'resolution_status'       => $p->resolution_status,
            'resolution_reason'       => $p->resolution_reason,
        ];
    }

    private function recordAuditLog(
        string $conn,
        int $actorUserId,
        string $action,
        ?string $domain,
        string $subjectType,
        string $subjectId,
        ?string $invoiceId,
        ?string $paymentId,
        array $metadata = []
    ): void {
        PlatformPaymentAuditLog::on($conn)->create([
            'actor_user_id'  => $actorUserId,
            'action'         => $action,
            'billing_domain' => $domain,
            'subject_type'   => $subjectType,
            'subject_id'     => $subjectId,
            'invoice_id'     => $invoiceId,
            'payment_id'     => $paymentId,
            'metadata'       => $metadata,
        ]);
    }
}
