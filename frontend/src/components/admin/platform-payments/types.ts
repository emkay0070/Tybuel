export interface AdminPermissions {
  can_view_invoices: boolean;
  can_verify_reject: boolean;
  can_manage_payment_methods: boolean;
  can_view_method_details: boolean;
}

export interface CurrencyBreakdown {
  currency: string;
  organization_total: number;
  specialist_total: number;
  total: number;
}

export interface AdminOverviewMetrics {
  pending_count: number;
  organization_pending_count: number;
  specialist_pending_count: number;
  rejected_count: number;
  resolution_required_count: number;
  reconciliation_resolved_count?: number;
  pending_gateway_count?: number;
  is_sandbox_gateway?: boolean;
  gateway_environment?: 'sandbox' | 'live' | string;
  app_environment?: string;
  pending_expected_by_currency: CurrencyBreakdown[];
  verified_revenue_by_currency: CurrencyBreakdown[];
  sandbox_verified_revenue_by_currency?: CurrencyBreakdown[];
  unresolved_funds_by_currency?: CurrencyBreakdown[];
}

export interface AdminPaymentMethod {
  id: string;
  name: string;
  type: string;
  method_category: 'mtn_momo' | 'airtel_money' | 'bank_deposit' | 'other_manual' | string | null;
  verification_mode: string;
  currency: string;
  recipient_name: string | null;
  destination: string | null;
  instructions: string | null;
  description: string | null;
  sort_order: number;
  is_active: boolean;
}

export interface AdminReviewQueueItem {
  id: string;
  billing_domain: 'organization' | 'specialist';
  invoice_id: string;
  invoice_number: string;
  invoice_status: string;
  customer_id: string;
  customer_name: string;
  customer_email: string;
  current_package_name: string | null;
  requested_package_name: string | null;
  billing_purpose: string | null;
  billing_cycle: string;
  expected_amount: number;
  verified_amount: number | null;
  currency: string;
  payment_method_id: string | null;
  payment_method_name: string | null;
  method_category: string | null;
  payment_gateway?: string | null;
  payment_channel_kind?: 'gateway' | 'manual' | string;
  recipient_name_snapshot: string | null;
  destination_snapshot: string | null;
  payer_name: string | null;
  payer_contact: string | null;
  external_reference: string | null;
  customer_notes: string | null;
  has_proof: boolean;
  proof_download_url: string | null;
  submitted_at: string | null;
  verified_at: string | null;
  verified_by_name: string | null;
  verification_status: 'pending_verification' | 'pending_gateway' | 'verified' | 'gateway_verified' | 'rejected' | 'gateway_failed' | string;
  rejection_reason: string | null;
  verification_notes: string | null;
  resolution_status: string | null;
  resolution_reason: string | null;
  /** PO-2: authoritative payment environment classification. */
  payment_environment?: 'manual' | 'sandbox' | 'production' | 'unclassified' | string;
  transaction_id?: string | null;
}

/** PO-2: unified invoice directory item across both billing domains. */
export interface AdminInvoiceListItem {
  id: string;
  billing_domain: 'organization' | 'specialist';
  invoice_number: string;
  owner_id: string;
  owner_name: string;
  owner_email: string;
  owner_handle: string;
  billing_purpose: string | null;
  billing_cycle: string | null;
  requested_package_name: string | null;
  currency: string;
  total: number;
  settlement_status: string;
  resolution_status: string | null;
  activation_status: 'activation_blocked' | 'activated' | 'not_activated' | string;
  payment_attempts: number;
  verified_payments: number;
  period_starts_at: string | null;
  period_ends_at: string | null;
  expires_at: string | null;
  paid_at: string | null;
  created_at: string | null;
}

export interface AdminInvoiceDetail {
  billing_domain: 'organization' | 'specialist';
  invoice: {
    id: string;
    invoice_number: string;
    status: string;
    billing_purpose: string | null;
    billing_cycle: string | null;
    requested_package_name: string | null;
    currency: string;
    subtotal: number;
    total: number;
    period_starts_at: string | null;
    period_ends_at: string | null;
    expires_at: string | null;
    paid_at: string | null;
    created_at: string | null;
  };
  owner: {
    id: string | null;
    name: string;
    email: string | null;
    handle: string | null;
    type: string;
  };
  settlement_status: string;
  resolution_status: string | null;
  resolution_reason: string | null;
  activation_status: string;
  attempts: Array<{
    id: string;
    status: string;
    payment_gateway?: string | null;
    payment_channel_kind?: string;
    expected_amount: number;
    verified_amount: number | null;
    currency: string;
    payment_method_name: string | null;
    external_reference: string | null;
    has_proof: boolean;
    proof_download_url?: string | null;
    submitted_at: string | null;
    verified_at: string | null;
    verified_by_name: string | null;
    rejection_reason: string | null;
    resolution_status?: string | null;
    resolution_reason?: string | null;
  }>;
  audit_logs: Array<{
    id: string;
    action: string;
    actor_name: string | null;
    metadata: Record<string, unknown> | null;
    created_at: string | null;
  }>;
}

/** PO-2: reconciliation queue entry for received funds separate from activation. */
export interface AdminReconciliationItem {
  id: string;
  billing_domain: 'organization' | 'specialist';
  invoice_id: string;
  invoice_number: string;
  invoice_status: string;
  owner_id: string;
  owner_name: string;
  owner_email: string;
  reason: string | null;
  resolution_status: 'requires_manual_resolution' | 'resolution_recorded' | string;
  resolution_outcome: string | null;
  resolution_notes: string | null;
  resolved_by_name: string | null;
  resolved_at: string | null;
  amount: number;
  verified_amount: number | null;
  expected_amount: number;
  currency: string;
  payment_method_id: string | null;
  payment_method_name: string | null;
  method_category: string | null;
  destination_snapshot: string | null;
  external_reference: string | null;
  transaction_id: string | null;
  payment_gateway: string | null;
  payment_channel_kind: string;
  payment_status: string;
  has_proof: boolean;
  proof_download_url: string | null;
  submitted_at: string | null;
  verified_at: string | null;
}

export interface AdminPaymentDetailPayload {
  billing_domain: 'organization' | 'specialist';
  payment: {
    id: string;
    status: string;
    raw_status: string;
    payment_gateway?: string | null;
    payment_channel_kind?: 'gateway' | 'manual' | string;
    expected_amount: number;
    verified_amount: number | null;
    currency: string;
    payment_method_name: string | null;
    method_category: string | null;
    recipient_name_snapshot: string | null;
    destination_snapshot: string | null;
    payer_name: string | null;
    payer_contact: string | null;
    external_reference: string | null;
    customer_notes: string | null;
    has_proof: boolean;
    proof_download_url: string | null;
    submitted_at: string | null;
    verified_at: string | null;
    verified_by_name: string | null;
    verification_notes: string | null;
    rejection_reason: string | null;
    resolution_status: string | null;
    resolution_reason: string | null;
  };
  invoice: {
    id: string;
    invoice_number: string;
    status: string;
    billing_purpose: string | null;
    billing_cycle: string;
    currency: string;
    subtotal: number;
    total: number;
    full_plan_price: number;
    prorated: boolean;
    period_starts_at?: string | null;
    period_ends_at?: string | null;
    expires_at?: string | null;
    paid_at?: string | null;
    created_at?: string | null;
  };
  customer: {
    id: string | null;
    name: string;
    email?: string | null;
    phone?: string | null;
    slug?: string | null;
    handle?: string | null;
  };
  transition: {
    current_plan_name: string | null;
    current_sub_status: string | null;
    current_period_ends: string | null;
    requested_plan_id: string | null;
    requested_plan_name: string | null;
    billing_cycle: string;
    scheduled_plan_id?: string | null;
  };
  attempts: Array<{
    id: string;
    status: string;
    external_reference: string | null;
    payer_name: string | null;
    submitted_at: string | null;
    rejection_reason: string | null;
    verified_by_name: string | null;
  }>;
  conflicting_references: Array<{
    id: string;
    billing_domain: string;
    invoice_id: string;
    payment_id: string;
    claim_state: string;
    destination_snapshot: string | null;
    settled_at: string | null;
  }>;
  audit_logs: Array<{
    id: string;
    action: string;
    actor_name: string | null;
    metadata: Record<string, unknown> | null;
    created_at: string | null;
  }>;
}

export interface AdminAuditLogItem {
  id: string;
  action: string;
  billing_domain: string | null;
  subject_type: string;
  subject_id: string;
  invoice_id: string | null;
  payment_id: string | null;
  actor_name: string | null;
  actor_email: string | null;
  metadata: Record<string, unknown> | null;
  created_at: string | null;
}
