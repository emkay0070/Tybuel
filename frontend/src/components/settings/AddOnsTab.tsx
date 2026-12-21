'use client';

import { useState } from 'react';
import { motion, AnimatePresence } from 'framer-motion';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { apiClient } from '@/lib/api-client';
import {
  Users,
  Building2,
  CheckCircle2,
  X,
  CreditCard,
  Loader2,
  Banknote,
  ArrowLeft,
  Minus,
  Plus,
} from 'lucide-react';
import { useRole } from '@/contexts/RoleContext';

interface AddOnProduct {
  code: string;
  name: string;
  description: string;
  resource_code: string;
  units: number;
  type: string;
  billing_model: string;
  price: {
    amount: number;
    currency: string;
    formatted: string;
  } | null;
}

interface SavedPaymentMethod {
  id: string;
  provider: string;
  type: string;
  identifier: string;
  is_default: boolean;
}

interface ManualDestination {
  id: string;
  name: string;
  type: string;
  method_category: string;
  currency: string;
  recipient_name: string;
  destination: string;
  instructions: string | null;
  description: string | null;
  sort_order: number;
}

interface UsageMetric {
  metric: string;
  current_value: number;
  limit: number;
  remaining: number;
  percentage: number;
  is_near_limit: boolean;
  is_over_limit: boolean;
}

interface PendingInvoice {
  invoice_id: string;
  invoice_number: string;
  amount_due: number;
  currency: string;
}

type DrawerStage = 'select' | 'manual_form' | 'deposit_submitted' | 'gateway_success';

const CAPACITY_RESOURCES = ['STAFF_SEAT', 'BRANCH'];

function featuresFor(product: AddOnProduct): string[] {
  if (product.resource_code === 'STAFF_SEAT') {
    return [
      'Adds 1 staff seat to your organization',
      'Counted across all locations in your organization',
      'Activated as soon as payment is verified',
    ];
  }
  if (product.resource_code === 'BRANCH') {
    return [
      'Adds 1 branch to your organization',
      'Counted across your whole organization',
      'Activated as soon as payment is verified',
    ];
  }
  return ['Capacity added once payment is verified'];
}

function formatAmount(amount: number, currency: string): string {
  return `${currency} ${amount.toLocaleString()}`;
}

export default function AddOnsTab() {
  const { providerId } = useRole();
  const queryClient = useQueryClient();

  const [selectedProduct, setSelectedProduct] = useState<AddOnProduct | null>(null);
  const [quantity, setQuantity] = useState(1);
  const [stage, setStage] = useState<DrawerStage>('select');
  const [selectedPaymentMethodId, setSelectedPaymentMethodId] = useState<string | null>(null);
  const [pendingInvoice, setPendingInvoice] = useState<PendingInvoice | null>(null);
  const [purchaseSuccess, setPurchaseSuccess] = useState<{ units: number; message: string } | null>(null);
  const [formError, setFormError] = useState<string | null>(null);
  const [depositForm, setDepositForm] = useState({
    payment_method_id: '',
    payer_name: '',
    external_reference: '',
    payer_contact: '',
    customer_notes: '',
  });
  const [proofFile, setProofFile] = useState<File | null>(null);

  // Current capacity usage (accurate included/purchased/used/available)
  const { data: usageData } = useQuery({
    queryKey: ['membership-usage', providerId],
    queryFn: () => apiClient.getMembershipUsage(),
    enabled: !!providerId,
  });

  // Available add-on products (server exposes only fulfilled, active products)
  const { data: addOnsResponse, isLoading: isLoadingAddOns } = useQuery({
    queryKey: ['billing-addons'],
    queryFn: () => apiClient.getAddOns(),
  });

  // Saved gateway payment methods (optional channel)
  const { data: paymentMethodsResponse } = useQuery({
    queryKey: ['payment-methods', providerId],
    queryFn: () => apiClient.getPaymentMethods(),
    enabled: !!providerId,
  });

  // Manual bank deposit destinations configured by the Platform Owner
  const { data: manualMethodsResponse } = useQuery({
    queryKey: ['membership-payment-methods', providerId],
    queryFn: () => apiClient.getMembershipPaymentMethods(),
    enabled: !!providerId,
  });

  const gatewayPurchase = useMutation({
    mutationFn: (data: { product_code: string; payment_method_id: string; quantity: number }) =>
      apiClient.purchaseAddOn({ ...data, payment_channel: 'gateway' }),
    onSuccess: (res: any) => {
      queryClient.invalidateQueries({ queryKey: ['membership-usage'] });
      setPurchaseSuccess({ units: res.units_added, message: res.message });
      setStage('gateway_success');
    },
    onError: (error: any) => {
      setFormError(error?.response?.data?.message || 'Purchase failed. Please try again.');
    },
  });

  const createManualInvoice = useMutation({
    mutationFn: (data: { product_code: string; quantity: number }) =>
      apiClient.purchaseAddOn({ ...data, payment_channel: 'manual_deposit' }),
    onSuccess: (res: any) => {
      queryClient.invalidateQueries({ queryKey: ['membership-invoices'] });
      setPendingInvoice({
        invoice_id: res.invoice_id,
        invoice_number: res.invoice_number,
        amount_due: res.amount_due,
        currency: res.currency,
      });
      setDepositForm((prev) => ({
        ...prev,
        payment_method_id: prev.payment_method_id || manualDestinations[0]?.id || '',
      }));
      setFormError(null);
      setStage('manual_form');
    },
    onError: (error: any) => {
      setFormError(error?.response?.data?.message || 'Could not create the invoice. Please try again.');
    },
  });

  const submitDeposit = useMutation({
    mutationFn: (invoiceId: string) => {
      const fd = new FormData();
      fd.append('payment_method_id', depositForm.payment_method_id);
      fd.append('payer_name', depositForm.payer_name);
      fd.append('external_reference', depositForm.external_reference);
      if (depositForm.payer_contact) fd.append('payer_contact', depositForm.payer_contact);
      if (depositForm.customer_notes) fd.append('customer_notes', depositForm.customer_notes);
      if (proofFile) fd.append('proof', proofFile);
      return apiClient.submitMembershipManualDeposit(invoiceId, fd);
    },
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['membership-usage'] });
      queryClient.invalidateQueries({ queryKey: ['membership-invoices'] });
      setFormError(null);
      setStage('deposit_submitted');
    },
    onError: (error: any) => {
      setFormError(error?.response?.data?.message || 'Could not submit the deposit. Please try again.');
    },
  });

  const usage: UsageMetric[] = usageData?.usage || [];
  const products: AddOnProduct[] = addOnsResponse?.data || [];
  const gatewayMethods: SavedPaymentMethod[] = paymentMethodsResponse?.data || [];
  const manualDestinations: ManualDestination[] = manualMethodsResponse?.payment_methods || [];

  const staffMetric = usage.find((u) => u.metric === 'STAFF_SEAT');
  const branchMetric = usage.find((u) => u.metric === 'BRANCH');

  const capacityProducts = products.filter((p) => CAPACITY_RESOURCES.includes(p.resource_code));
  const otherProducts = products.filter((p) => !CAPACITY_RESOURCES.includes(p.resource_code));

  const totalAmount = selectedProduct?.price ? selectedProduct.price.amount * quantity : 0;
  const totalFormatted = selectedProduct?.price
    ? formatAmount(totalAmount, selectedProduct.price.currency)
    : null;

  const resetDrawer = () => {
    setSelectedProduct(null);
    setQuantity(1);
    setStage('select');
    setSelectedPaymentMethodId(null);
    setPendingInvoice(null);
    setPurchaseSuccess(null);
    setFormError(null);
    setProofFile(null);
    setDepositForm({ payment_method_id: '', payer_name: '', external_reference: '', payer_contact: '', customer_notes: '' });
  };

  const openProduct = (product: AddOnProduct) => {
    resetDrawer();
    setSelectedProduct(product);
  };

  const abandonManualInvoice = () => {
    // Keep the invoice list clean if the customer backs out before submitting.
    if (pendingInvoice) {
      apiClient.cancelMembershipInvoice(pendingInvoice.invoice_id).catch(() => undefined);
    }
    setPendingInvoice(null);
    setFormError(null);
    setStage('select');
  };

  const submitManualForm = () => {
    if (!pendingInvoice) return;
    if (!depositForm.payment_method_id || !depositForm.payer_name.trim() || !depositForm.external_reference.trim()) {
      setFormError('Payment method, payer name and transaction reference are required.');
      return;
    }
    submitDeposit.mutate(pendingInvoice.invoice_id);
  };

  return (
    <div className="space-y-10 relative">
      {/* Hero Section */}
      <div className="bg-gradient-to-br from-accent-gold/10 via-accent-gold/5 to-transparent border border-accent-gold/25 rounded-2xl p-8 relative overflow-hidden">
        <div className="absolute top-0 right-0 p-8 opacity-20 pointer-events-none">
          <Plus className="w-48 h-48 text-accent-gold" />
        </div>

        <h2 className="text-2xl font-bold text-text-primary mb-2">Expand your workspace as you grow.</h2>
        <p className="text-text-secondary mb-8 max-w-xl">
          Purchase additional staff seats and branches for your organization. Every add-on
          is a one-time purchase — there is no recurring add-on charge — and capacity is
          added across your whole organization as soon as your payment is verified.
        </p>

        <div className="grid grid-cols-1 md:grid-cols-2 gap-6 relative z-10 max-w-xl">
          <div className="bg-card/50 backdrop-blur-sm border border-border-light rounded-xl p-5">
            <div className="flex items-center gap-2 mb-1">
              <Users className="w-4 h-4 text-accent-gold" />
              <p className="text-text-secondary text-sm">Staff</p>
            </div>
            <p className="text-3xl font-bold text-accent-gold">
              {staffMetric
                ? `${staffMetric.current_value} / ${staffMetric.limit === -1 ? '∞' : staffMetric.limit}`
                : '—'}
            </p>
            <p className="text-xs text-text-secondary mt-1">used / available</p>
          </div>
          <div className="bg-card/50 backdrop-blur-sm border border-border-light rounded-xl p-5">
            <div className="flex items-center gap-2 mb-1">
              <Building2 className="w-4 h-4 text-accent-gold" />
              <p className="text-text-secondary text-sm">Branches</p>
            </div>
            <p className="text-3xl font-bold text-accent-gold">
              {branchMetric
                ? `${branchMetric.current_value} / ${branchMetric.limit === -1 ? '∞' : branchMetric.limit}`
                : '—'}
            </p>
            <p className="text-xs text-text-secondary mt-1">used / available</p>
          </div>
        </div>
      </div>

      {isLoadingAddOns ? (
        <div className="flex justify-center py-12">
          <Loader2 className="w-8 h-8 text-accent-gold animate-spin" />
        </div>
      ) : (
        <div className="space-y-12">
          {/* Team & Locations */}
          {capacityProducts.length > 0 && (
            <section>
              <div className="mb-6 flex items-center gap-3 border-b border-border-light pb-4">
                <div className="w-10 h-10 rounded-lg bg-accent-gold/10 flex items-center justify-center">
                  <Users className="w-5 h-5 text-accent-gold" />
                </div>
                <div>
                  <h3 className="text-xl font-bold text-text-primary">Team &amp; Locations</h3>
                  <p className="text-sm text-text-secondary">Add staff seats and branches beyond your plan limits.</p>
                </div>
              </div>
              <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6">
                {capacityProducts.map((product) => (
                  <ProductCard
                    key={product.code}
                    product={product}
                    features={featuresFor(product)}
                    onSelect={() => openProduct(product)}
                  />
                ))}
              </div>
            </section>
          )}

          {/* Any other server-approved add-ons */}
          {otherProducts.length > 0 && (
            <section>
              <div className="mb-6 flex items-center gap-3 border-b border-border-light pb-4">
                <div className="w-10 h-10 rounded-lg bg-emerald-500/10 flex items-center justify-center">
                  <CheckCircle2 className="w-5 h-5 text-emerald-400" />
                </div>
                <div>
                  <h3 className="text-xl font-bold text-text-primary">More Add-ons</h3>
                  <p className="text-sm text-text-secondary">Additional capacity for your workspace.</p>
                </div>
              </div>
              <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6">
                {otherProducts.map((product) => (
                  <ProductCard
                    key={product.code}
                    product={product}
                    features={featuresFor(product)}
                    onSelect={() => openProduct(product)}
                  />
                ))}
              </div>
            </section>
          )}

          {products.length === 0 && (
            <div className="bg-card border border-border-medium rounded-2xl p-10 text-center">
              <p className="text-text-secondary">No add-ons are available right now.</p>
            </div>
          )}
        </div>
      )}

      {/* Purchase Drawer Overlay */}
      <AnimatePresence>
        {selectedProduct && (
          <>
            <motion.div
              initial={{ opacity: 0 }}
              animate={{ opacity: 1 }}
              exit={{ opacity: 0 }}
              onClick={resetDrawer}
              className="fixed inset-0 bg-black/60 backdrop-blur-sm z-40"
            />
            <motion.div
              initial={{ x: '100%' }}
              animate={{ x: 0 }}
              exit={{ x: '100%' }}
              transition={{ type: 'spring', damping: 25, stiffness: 200 }}
              className="fixed inset-y-0 right-0 w-full md:w-[450px] bg-surface border-l border-border-medium z-50 shadow-2xl flex flex-col"
            >
              <div className="p-6 border-b border-border-medium flex items-center justify-between bg-card">
                <div className="flex items-center gap-3">
                  {stage === 'manual_form' && (
                    <button
                      onClick={abandonManualInvoice}
                      className="p-2 hover:bg-surface rounded-full transition-colors text-text-secondary hover:text-text-primary"
                      aria-label="Back"
                    >
                      <ArrowLeft className="w-5 h-5" />
                    </button>
                  )}
                  <h2 className="text-xl font-bold text-text-primary">
                    {stage === 'manual_form'
                      ? 'Manual Deposit'
                      : stage === 'deposit_submitted'
                        ? 'Awaiting Verification'
                        : 'Purchase'}
                  </h2>
                </div>
                <button
                  onClick={resetDrawer}
                  className="p-2 hover:bg-surface rounded-full transition-colors text-text-secondary hover:text-text-primary"
                  aria-label="Close"
                >
                  <X className="w-5 h-5" />
                </button>
              </div>

              <div className="flex-1 overflow-y-auto p-6">
                {stage === 'gateway_success' && purchaseSuccess ? (
                  <motion.div
                    initial={{ opacity: 0, scale: 0.95 }}
                    animate={{ opacity: 1, scale: 1 }}
                    className="flex flex-col items-center justify-center h-full text-center space-y-6"
                  >
                    <div className="w-20 h-20 bg-emerald-500/10 rounded-full flex items-center justify-center border border-emerald-500/20">
                      <CheckCircle2 className="w-10 h-10 text-emerald-500" />
                    </div>
                    <div>
                      <h3 className="text-2xl font-bold text-text-primary mb-2">Purchase Successful!</h3>
                      <p className="text-text-secondary">{purchaseSuccess.message}</p>
                    </div>

                    <div className="w-full bg-card border border-border-medium rounded-xl p-6 mt-8">
                      <p className="text-text-secondary text-sm mb-1">Capacity Added</p>
                      <p className="text-3xl font-bold text-accent-gold">+{purchaseSuccess.units}</p>
                    </div>

                    <button
                      onClick={resetDrawer}
                      className="w-full py-4 bg-surface border border-border-medium rounded-xl text-text-primary font-medium hover:bg-card transition-colors mt-4"
                    >
                      Done
                    </button>
                  </motion.div>
                ) : stage === 'deposit_submitted' ? (
                  <motion.div
                    initial={{ opacity: 0, scale: 0.95 }}
                    animate={{ opacity: 1, scale: 1 }}
                    className="flex flex-col items-center justify-center h-full text-center space-y-6"
                  >
                    <div className="w-20 h-20 bg-accent-gold/10 rounded-full flex items-center justify-center border border-accent-gold/30">
                      <Banknote className="w-10 h-10 text-accent-gold" />
                    </div>
                    <div>
                      <h3 className="text-2xl font-bold text-text-primary mb-2">Deposit Submitted</h3>
                      <p className="text-text-secondary">
                        Your deposit for invoice {pendingInvoice?.invoice_number} is awaiting
                        verification. Capacity is added as soon as the payment is verified.
                      </p>
                    </div>

                    <button
                      onClick={resetDrawer}
                      className="w-full py-4 bg-surface border border-border-medium rounded-xl text-text-primary font-medium hover:bg-card transition-colors mt-4"
                    >
                      Done
                    </button>
                  </motion.div>
                ) : stage === 'manual_form' && pendingInvoice ? (
                  <div className="space-y-8">
                    {/* Invoice summary */}
                    <div className="bg-card border border-border-medium rounded-2xl p-5">
                      <div className="flex items-center justify-between mb-2">
                        <span className="text-text-secondary text-sm">Invoice</span>
                        <span className="text-text-primary font-medium">{pendingInvoice.invoice_number}</span>
                      </div>
                      <div className="flex items-center justify-between">
                        <span className="text-text-secondary text-sm">Amount Due</span>
                        <span className="text-xl font-bold text-accent-gold">
                          {formatAmount(pendingInvoice.amount_due, pendingInvoice.currency)}
                        </span>
                      </div>
                    </div>

                    {/* Destination */}
                    {manualDestinations.length > 0 && (
                      <div>
                        <h3 className="text-text-secondary text-sm font-medium mb-3 uppercase tracking-wider">
                          Deposit Destination
                        </h3>
                        {manualDestinations.length > 1 && (
                          <div className="space-y-3 mb-3">
                            {manualDestinations.map((method) => (
                              <button
                                key={method.id}
                                onClick={() => setDepositForm((f) => ({ ...f, payment_method_id: method.id }))}
                                className={`w-full text-left p-4 rounded-xl border transition-all ${
                                  depositForm.payment_method_id === method.id
                                    ? 'bg-accent-gold/10 border-accent-gold'
                                    : 'bg-card border-border-medium hover:border-border-light'
                                }`}
                              >
                                <p className="text-text-primary font-medium">{method.name}</p>
                                <p className="text-text-secondary text-xs capitalize">{method.method_category}</p>
                              </button>
                            ))}
                          </div>
                        )}
                        {(() => {
                          const method =
                            manualDestinations.find((m) => m.id === depositForm.payment_method_id) ||
                            manualDestinations[0];
                          return (
                            <div className="bg-card border border-border-medium rounded-xl p-5 space-y-2">
                              <div className="flex justify-between text-sm">
                                <span className="text-text-secondary">Recipient</span>
                                <span className="text-text-primary font-medium">{method.recipient_name}</span>
                              </div>
                              <div className="flex justify-between text-sm gap-4">
                                <span className="text-text-secondary shrink-0">Destination</span>
                                <span className="text-text-primary font-medium text-right break-all">
                                  {method.destination}
                                </span>
                              </div>
                              {method.instructions && (
                                <p className="text-text-secondary text-xs pt-2 border-t border-border-light">
                                  {method.instructions}
                                </p>
                              )}
                            </div>
                          );
                        })()}
                      </div>
                    )}

                    {/* Deposit details form */}
                    <div>
                      <h3 className="text-text-secondary text-sm font-medium mb-3 uppercase tracking-wider">
                        Your Deposit Details
                      </h3>
                      <div className="space-y-3">
                        <input
                          type="text"
                          placeholder="Payer name *"
                          value={depositForm.payer_name}
                          onChange={(e) => setDepositForm((f) => ({ ...f, payer_name: e.target.value }))}
                          className="w-full px-4 py-3 bg-card border border-border-medium rounded-xl text-text-primary placeholder:text-text-secondary focus:outline-none focus:border-accent-gold"
                        />
                        <input
                          type="text"
                          placeholder="Transaction reference *"
                          value={depositForm.external_reference}
                          onChange={(e) => setDepositForm((f) => ({ ...f, external_reference: e.target.value }))}
                          className="w-full px-4 py-3 bg-card border border-border-medium rounded-xl text-text-primary placeholder:text-text-secondary focus:outline-none focus:border-accent-gold"
                        />
                        <input
                          type="text"
                          placeholder="Contact (phone or email, optional)"
                          value={depositForm.payer_contact}
                          onChange={(e) => setDepositForm((f) => ({ ...f, payer_contact: e.target.value }))}
                          className="w-full px-4 py-3 bg-card border border-border-medium rounded-xl text-text-primary placeholder:text-text-secondary focus:outline-none focus:border-accent-gold"
                        />
                        <textarea
                          placeholder="Notes (optional)"
                          rows={2}
                          value={depositForm.customer_notes}
                          onChange={(e) => setDepositForm((f) => ({ ...f, customer_notes: e.target.value }))}
                          className="w-full px-4 py-3 bg-card border border-border-medium rounded-xl text-text-primary placeholder:text-text-secondary focus:outline-none focus:border-accent-gold"
                        />
                        <div>
                          <label className="text-text-secondary text-xs block mb-2">
                            Payment screenshot / receipt (optional, JPG, PNG or PDF)
                          </label>
                          <input
                            type="file"
                            accept=".jpg,.jpeg,.png,.pdf"
                            onChange={(e) => setProofFile(e.target.files?.[0] ?? null)}
                            className="w-full text-text-secondary text-sm file:mr-3 file:px-3 file:py-2 file:rounded-lg file:border-0 file:bg-accent-gold/15 file:text-accent-gold file:cursor-pointer"
                          />
                        </div>
                      </div>
                    </div>

                    {formError && (
                      <p className="text-red-400 text-sm">{formError}</p>
                    )}
                  </div>
                ) : (
                  <div className="space-y-8">
                    {/* Product Summary */}
                    <div>
                      <h3 className="text-text-secondary text-sm font-medium mb-3 uppercase tracking-wider">Item Summary</h3>
                      <div className="bg-card border border-border-medium rounded-2xl p-5">
                        <h4 className="text-lg font-bold text-text-primary mb-1">{selectedProduct.name}</h4>
                        <p className="text-text-secondary text-sm mb-4">{selectedProduct.description}</p>

                        {selectedProduct.price && (
                          <div className="flex items-center justify-between py-3 border-t border-border-light">
                            <span className="text-text-secondary font-medium">Quantity</span>
                            <div className="flex items-center gap-3">
                              <button
                                onClick={() => setQuantity((q) => Math.max(1, q - 1))}
                                className="w-8 h-8 rounded-lg bg-surface border border-border-medium flex items-center justify-center text-text-primary hover:border-accent-gold transition-colors"
                                aria-label="Decrease quantity"
                              >
                                <Minus className="w-4 h-4" />
                              </button>
                              <span className="w-8 text-center text-text-primary font-bold">{quantity}</span>
                              <button
                                onClick={() => setQuantity((q) => Math.min(50, q + 1))}
                                className="w-8 h-8 rounded-lg bg-surface border border-border-medium flex items-center justify-center text-text-primary hover:border-accent-gold transition-colors"
                                aria-label="Increase quantity"
                              >
                                <Plus className="w-4 h-4" />
                              </button>
                            </div>
                          </div>
                        )}

                        <div className="flex items-center justify-between pt-4 border-t border-border-light">
                          <span className="text-text-secondary font-medium">Total</span>
                          <span className="text-2xl font-bold text-text-primary">
                            {totalFormatted || 'Free'}
                          </span>
                        </div>
                        {selectedProduct.price && (
                          <p className="text-xs text-text-secondary text-right mt-1">
                            {formatAmount(selectedProduct.price.amount, selectedProduct.price.currency)} each · one-time purchase
                          </p>
                        )}
                      </div>
                    </div>

                    {/* Payment options */}
                    <div>
                      <h3 className="text-text-secondary text-sm font-medium mb-3 uppercase tracking-wider">Payment Method</h3>
                      <div className="space-y-3">
                        {manualDestinations.length > 0 && (
                          <button
                            onClick={() => createManualInvoice.mutate({
                              product_code: selectedProduct.code,
                              quantity,
                            })}
                            disabled={createManualInvoice.isPending}
                            className="w-full flex items-center gap-3 p-4 rounded-xl border bg-card border-border-medium hover:border-accent-gold transition-all text-left disabled:opacity-60"
                          >
                            <div className="w-10 h-10 rounded-lg bg-surface flex items-center justify-center border border-border-light">
                              <Banknote className="w-5 h-5 text-accent-gold" />
                            </div>
                            <div className="text-left flex-1">
                              <p className="text-text-primary font-medium">Manual Bank Deposit</p>
                              <p className="text-text-secondary text-xs">
                                Transfer and submit your reference — activated after verification
                              </p>
                            </div>
                            {createManualInvoice.isPending && (
                              <Loader2 className="w-5 h-5 text-accent-gold animate-spin" />
                            )}
                          </button>
                        )}

                        {gatewayMethods.length > 0 && (
                          <>
                            <p className="text-text-secondary text-xs pt-2">Or pay instantly with a saved payment method:</p>
                            {gatewayMethods.map((method) => (
                              <button
                                key={method.id}
                                onClick={() => setSelectedPaymentMethodId(method.id)}
                                className={`w-full flex items-center justify-between p-4 rounded-xl border transition-all ${
                                  selectedPaymentMethodId === method.id
                                    ? 'bg-accent-gold/10 border-accent-gold'
                                    : 'bg-card border-border-medium hover:border-border-light hover:bg-surface'
                                }`}
                              >
                                <div className="flex items-center gap-3">
                                  <div className="w-10 h-10 rounded-lg bg-surface flex items-center justify-center border border-border-light">
                                    <CreditCard className={`w-5 h-5 ${selectedPaymentMethodId === method.id ? 'text-accent-gold' : 'text-text-secondary'}`} />
                                  </div>
                                  <div className="text-left">
                                    <p className="text-text-primary font-medium capitalize">{method.provider.replace('_', ' ')}</p>
                                    <p className="text-text-secondary text-xs">{method.identifier}</p>
                                  </div>
                                </div>
                                <div className={`w-5 h-5 rounded-full border-2 flex items-center justify-center ${
                                  selectedPaymentMethodId === method.id ? 'border-accent-gold' : 'border-border-medium'
                                }`}>
                                  {selectedPaymentMethodId === method.id && <div className="w-2.5 h-2.5 rounded-full bg-accent-gold" />}
                                </div>
                              </button>
                            ))}
                          </>
                        )}

                        {manualDestinations.length === 0 && gatewayMethods.length === 0 && (
                          <div className="bg-card border border-border-medium border-dashed rounded-xl p-6 text-center">
                            <p className="text-text-secondary text-sm">
                              No payment methods are available. Please contact support.
                            </p>
                          </div>
                        )}
                      </div>
                    </div>

                    {formError && <p className="text-red-400 text-sm">{formError}</p>}
                  </div>
                )}
              </div>

              {/* Footer CTA */}
              {stage === 'select' && selectedProduct && (
                <div className="p-6 border-t border-border-medium bg-card">
                  <button
                    onClick={() => {
                      setFormError(null);
                      if (selectedPaymentMethodId) {
                        gatewayPurchase.mutate({
                          product_code: selectedProduct.code,
                          payment_method_id: selectedPaymentMethodId,
                          quantity,
                        });
                      } else if (manualDestinations.length > 0) {
                        createManualInvoice.mutate({ product_code: selectedProduct.code, quantity });
                      }
                    }}
                    disabled={
                      gatewayPurchase.isPending ||
                      createManualInvoice.isPending ||
                      (!selectedPaymentMethodId && manualDestinations.length === 0)
                    }
                    className={`w-full py-4 rounded-xl font-bold flex items-center justify-center gap-2 transition-all ${
                      (selectedPaymentMethodId || manualDestinations.length > 0) &&
                      !gatewayPurchase.isPending &&
                      !createManualInvoice.isPending
                        ? 'bg-brand text-on-brand hover:bg-accent-gold/90 shadow-lg shadow-accent-gold/20'
                        : 'bg-surface text-text-secondary cursor-not-allowed border border-border-medium'
                    }`}
                  >
                    {gatewayPurchase.isPending || createManualInvoice.isPending ? (
                      <>
                        <Loader2 className="w-5 h-5 animate-spin" />
                        Processing...
                      </>
                    ) : selectedPaymentMethodId ? (
                      `Confirm Purchase ${totalFormatted ? `- ${totalFormatted}` : ''}`
                    ) : (
                      `Pay via Manual Deposit ${totalFormatted ? `- ${totalFormatted}` : ''}`
                    )}
                  </button>
                </div>
              )}

              {stage === 'manual_form' && (
                <div className="p-6 border-t border-border-medium bg-card">
                  <button
                    onClick={submitManualForm}
                    disabled={submitDeposit.isPending}
                    className={`w-full py-4 rounded-xl font-bold flex items-center justify-center gap-2 transition-all ${
                      !submitDeposit.isPending
                        ? 'bg-brand text-on-brand hover:bg-accent-gold/90 shadow-lg shadow-accent-gold/20'
                        : 'bg-surface text-text-secondary cursor-not-allowed border border-border-medium'
                    }`}
                  >
                    {submitDeposit.isPending ? (
                      <>
                        <Loader2 className="w-5 h-5 animate-spin" />
                        Submitting...
                      </>
                    ) : (
                      'Submit Deposit for Verification'
                    )}
                  </button>
                </div>
              )}
            </motion.div>
          </>
        )}
      </AnimatePresence>
    </div>
  );
}

function ProductCard({ product, features, onSelect }: { product: AddOnProduct; features: string[]; onSelect: () => void }) {
  return (
    <div className="bg-card border border-border-medium rounded-2xl p-6 flex flex-col h-full hover:border-accent-gold/50 transition-colors group relative overflow-hidden">
      <div className="absolute top-0 left-0 w-full h-1 bg-gradient-to-r from-accent-gold to-accent-gold-2 opacity-0 group-hover:opacity-100 transition-opacity" />

      <div className="mb-4 flex-1">
        <h4 className="text-lg font-bold text-text-primary mb-2">{product.name}</h4>
        <p className="text-text-secondary text-sm">{product.description}</p>

        <div className="mt-6 mb-6">
          <div className="flex items-baseline gap-1">
            <span className="text-2xl font-bold text-text-primary">{product.price?.formatted || '—'}</span>
            {product.price && <span className="text-text-secondary text-sm">one-time</span>}
          </div>
        </div>

        <div className="space-y-2">
          {features.map((feature, i) => (
            <div key={i} className="flex items-start gap-2">
              <CheckCircle2 className="w-4 h-4 text-accent-gold shrink-0 mt-0.5" />
              <span className="text-sm text-text-primary/90">{feature}</span>
            </div>
          ))}
        </div>
      </div>

      <button
        onClick={onSelect}
        className="w-full py-3 bg-surface border border-border-medium rounded-xl text-text-primary font-medium hover:bg-accent-gold hover:text-black hover:border-transparent transition-all mt-4"
      >
        Buy Add-on
      </button>
    </div>
  );
}
