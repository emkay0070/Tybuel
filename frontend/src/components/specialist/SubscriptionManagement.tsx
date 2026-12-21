'use client';

import { 
  Sparkles, 
  Calendar, 
  CreditCard, 
  AlertTriangle,
  ChevronRight,
  Download,
  HelpCircle
} from 'lucide-react';

interface SubscriptionManagementProps {
  capabilities: any;
  onManagePayment?: () => void;
  onViewInvoices?: () => void;
  onCancel?: () => void;
}

export default function SubscriptionManagement({ 
  capabilities, 
  onManagePayment,
  onViewInvoices,
  onCancel 
}: SubscriptionManagementProps) {
  const isPro = capabilities?.plan?.slug === 'specialist-pro';
  const isTrialing = capabilities?.subscription?.is_trialing;
  const trialEndsAt = capabilities?.subscription?.trial_ends_at;
  const renewsAt = capabilities?.subscription?.renews_at;

  if (!isPro) {
    return null;
  }

  return (
    <div className="space-y-4">
      {/* Subscription Status */}
      <div className="bg-gradient-to-br from-brand/20 to-brand-2/10 border border-brand/30 rounded-2xl p-6">
        <div className="flex items-center gap-3 mb-4">
          <div className="w-12 h-12 rounded-full bg-brand/25 flex items-center justify-center">
            <Sparkles className="w-6 h-6 text-brand-ink" />
          </div>
          <div>
            <h3 className="text-lg font-bold text-ink">Pro Plan</h3>
            <p className="text-sm text-ink-soft">
              {isTrialing ? 'Trial Active' : 'Active Subscription'}
            </p>
          </div>
        </div>

        {isTrialing && trialEndsAt && (
          <div className="bg-blue-500/10 border border-blue-500/20 rounded-xl p-4 mb-4">
            <div className="flex items-center gap-2 mb-2">
              <Calendar className="w-4 h-4 text-blue-400" />
              <span className="font-medium text-ink">Trial Period</span>
            </div>
            <p className="text-sm text-ink-soft">
              Your trial ends on {new Date(trialEndsAt).toLocaleDateString()}. 
              You won't be charged until the trial ends.
            </p>
          </div>
        )}

        {renewsAt && !isTrialing && (
          <div className="flex items-center justify-between text-sm">
            <span className="text-ink-soft">Next billing date</span>
            <span className="font-medium text-ink">
              {new Date(renewsAt).toLocaleDateString()}
            </span>
          </div>
        )}
      </div>

      {/* Management Options */}
      <div className="bg-panel border border-edge-soft rounded-2xl overflow-hidden">
        <button
          onClick={onManagePayment}
          className="w-full flex items-center justify-between p-4 hover:bg-panel-2 transition-colors cursor-pointer"
        >
          <div className="flex items-center gap-3">
            <CreditCard className="w-5 h-5 text-ink-soft" />
            <span className="text-ink">Payment Method</span>
          </div>
          <ChevronRight className="w-5 h-5 text-ink-mute" />
        </button>

        <button
          onClick={onViewInvoices}
          className="w-full flex items-center justify-between p-4 hover:bg-panel-2 transition-colors border-t border-edge-soft cursor-pointer"
        >
          <div className="flex items-center gap-3">
            <Download className="w-5 h-5 text-ink-soft" />
            <span className="text-ink">Invoices</span>
          </div>
          <ChevronRight className="w-5 h-5 text-ink-mute" />
        </button>

        <button
          onClick={onCancel}
          className="w-full flex items-center justify-between p-4 hover:bg-bad/5 transition-colors border-t border-edge-soft group cursor-pointer"
        >
          <div className="flex items-center gap-3">
            <AlertTriangle className="w-5 h-5 text-bad" />
            <span className="text-ink group-hover:text-bad">Cancel Subscription</span>
          </div>
          <ChevronRight className="w-5 h-5 text-ink-mute group-hover:text-bad" />
        </button>
      </div>

      {/* Help Section */}
      <div className="bg-panel border border-edge-soft rounded-2xl p-4">
        <div className="flex items-center gap-3">
          <HelpCircle className="w-5 h-5 text-ink-soft" />
          <div className="flex-1">
            <p className="text-sm text-ink">Need help with your subscription?</p>
            <p className="text-xs text-ink-soft">Contact support for assistance</p>
          </div>
          <button className="px-4 py-2 bg-panel-2 border border-edge-soft rounded-lg text-sm font-medium text-ink hover:bg-edge-soft transition-colors cursor-pointer">
            Contact Support
          </button>
        </div>
      </div>
    </div>
  );
}
