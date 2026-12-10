export interface GatewayPaymentChannel {
  id: string;
  gateway: 'flutterwave' | string;
  channel: 'mtn_momo' | 'airtel_money' | string;
  name: string;
  method_category: string;
  currency: string;
  network?: string | null;
  requires_phone?: boolean;
  environment?: string;
  description?: string | null;
}

export interface ManualPaymentMethod {
  id: string;
  name: string;
  type: string;
  method_category: 'mtn_momo' | 'airtel_money' | 'bank_deposit' | 'other_manual' | string | null;
  currency: string;
  recipient_name: string | null;
  destination: string | null;
  instructions: string | null;
  description?: string | null;
  sort_order?: number;
}

export interface BillingPaymentAttempt {
  id: string;
  status: 'pending' | 'awaiting_payment' | 'pending_verification' | 'verified' | 'completed' | 'rejected' | 'failed' | 'cancelled' | string;
  payment_gateway?: string | null;
  expected_amount: number;
  verified_amount?: number | null;
  currency: string;
  payer_name: string | null;
  payer_contact?: string | null;
  external_reference: string | null;
  has_proof: boolean;
  proof_download_url?: string | null;
  customer_notes?: string | null;
  rejection_reason?: string | null;
  resolution_status?: 'requires_manual_resolution' | string | null;
  resolution_reason?: string | null;
  destination_changed_since_display?: boolean;
  submitted_at?: string | null;
  verified_at?: string | null;
  /** FW-2: gateway channel code (mtn_momo / airtel_money). */
  payment_method_code?: string | null;
  /** FW-2: stored gateway reference (tx_ref / charge id). */
  transaction_id?: string | null;
  /** FW-2: raw authoritative gateway response snapshot. */
  gateway_response?: Record<string, unknown> | null;
  payment_method?: {
    id: string;
    name: string;
    method_category?: string | null;
  } | null;
}

export interface BillingInvoice {
  id: string;
  invoice_number: string;
  billing_purpose?: string | null;
  billing_cycle?: 'monthly' | 'yearly' | string | null;
  status: 'pending' | 'awaiting_payment' | 'pending_verification' | 'paid' | 'rejected' | 'cancelled' | 'expired' | 'failed' | string;
  currency: string;
  subtotal: number;
  total: number;
  full_plan_price?: number;
  prorated?: boolean;
  scheduled_downgrade_applied?: boolean;
  resolution_status?: 'requires_manual_resolution' | string | null;
  resolution_reason?: string | null;
  expires_at?: string | null;
  paid_at?: string | null;
  created_at?: string | null;
  plan?: {
    id: string;
    name: string;
    slug?: string;
    monthly_price?: number;
    yearly_price?: number;
    currency?: string;
  } | null;
  payments?: BillingPaymentAttempt[];
}

export function getMethodBadgeText(category?: string | null): string {
  switch (category) {
    case 'mtn_momo':
      return 'MTN';
    case 'airtel_money':
      return 'Airtel';
    case 'bank_deposit':
      return 'Bank';
    default:
      return 'Manual';
  }
}

export function getInvoiceStatusMeta(
  status?: string,
  resolutionStatus?: string | null,
  paymentGateway?: string | null,
): { label: string; className: string } {
  if (resolutionStatus === 'requires_manual_resolution') {
    return {
      label: 'Pending Resolution',
      className: 'bg-amber-500/10 text-amber-300 border-amber-500/30',
    };
  }

  switch (status) {
    case 'paid':
    case 'verified':
    case 'completed':
      return {
        label: paymentGateway ? 'Verified via Flutterwave' : 'Verified & Paid',
        className: 'bg-emerald-500/10 text-emerald-400 border-emerald-500/25',
      };
    case 'gateway_verified':
      return {
        label: 'Verified via Flutterwave',
        className: 'bg-emerald-500/10 text-emerald-400 border-emerald-500/25',
      };
    case 'pending_gateway':
      return {
        label: 'Awaiting Gateway Payment',
        className: 'bg-sky-500/10 text-sky-300 border-sky-500/25',
      };
    case 'gateway_failed':
      return {
        label: 'Gateway Payment Failed',
        className: 'bg-rose-500/10 text-rose-400 border-rose-500/25',
      };
    case 'requires_manual_resolution':
      return {
        label: 'Pending Resolution',
        className: 'bg-amber-500/10 text-amber-300 border-amber-500/30',
      };
    case 'pending_verification':
      return {
        label: 'Pending Verification',
        className: 'bg-blue-500/10 text-blue-400 border-blue-500/25',
      };
    case 'pending':
      return paymentGateway
        ? {
            label: 'Awaiting Gateway Payment',
            className: 'bg-sky-500/10 text-sky-300 border-sky-500/25',
          }
        : {
            label: 'Awaiting Payment',
            className: 'bg-amber-500/10 text-amber-400 border-amber-500/25',
          };
    case 'failed':
      return {
        label: paymentGateway ? 'Gateway Payment Failed' : 'Payment Failed',
        className: 'bg-rose-500/10 text-rose-400 border-rose-500/25',
      };
    case 'rejected':
      return {
        label: 'Rejected',
        className: 'bg-rose-500/10 text-rose-400 border-rose-500/25',
      };
    case 'cancelled':
      return {
        label: 'Cancelled',
        className: 'bg-panel-2 text-ink-soft border-edge',
      };
    case 'expired':
      return {
        label: 'Expired',
        className: 'bg-amber-500/10 text-amber-400 border-amber-500/25',
      };
    default:
      return {
        label: 'Awaiting Payment',
        className: 'bg-amber-500/10 text-amber-400 border-amber-500/25',
      };
  }
}

export function formatBillingPurpose(purpose?: string | null): string {
  switch (purpose) {
    case 'trial_conversion':
      return 'Trial conversion';
    case 'upgrade':
      return 'Plan upgrade';
    case 'renewal':
      return 'Subscription renewal';
    case 'cycle_change':
      return 'Billing cycle change';
    case 'reactivation':
      return 'Subscription reactivation';
    case 'initial_paid':
    case 'subscription_checkout':
      return 'New subscription';
    default:
      return 'Subscription payment';
  }
}

export function openProofBlobInNewTab(blob: Blob): void {
  const objectUrl = URL.createObjectURL(blob);
  window.open(objectUrl, '_blank', 'noopener,noreferrer');
  setTimeout(() => URL.revokeObjectURL(objectUrl), 60_000);
}
