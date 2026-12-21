import React, { useState } from 'react';
import { X, CheckCircle, Smartphone, Landmark, AlertCircle } from 'lucide-react';
import { PaymentProfile } from './PaymentProfileCard';
import { apiClient } from '@/lib/api-client';

interface AddPaymentProfileModalProps {
  existingProfile?: PaymentProfile | null;
  onClose: () => void;
  onSaved: () => void;
}

export default function AddPaymentProfileModal({ existingProfile, onClose, onSaved }: AddPaymentProfileModalProps) {
  const [step, setStep] = useState(existingProfile ? 2 : 1);
  const [method, setMethod] = useState<'mtn' | 'airtel' | 'bank'>(existingProfile?.method || 'mtn');
  const [formData, setFormData] = useState({
    phone_number: existingProfile?.phone_number || '',
    account_number: existingProfile?.account_number || '',
    account_name: existingProfile?.account_name || '',
    bank_name: existingProfile?.bank_name || '',
    label: existingProfile?.label || '',
    is_default: existingProfile ? existingProfile.is_default : true,
  });
  
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const handleNext = () => {
    setStep(2);
  };

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    setLoading(true);
    setError(null);

    try {
      const payload = {
        method,
        ...formData
      };

      if (existingProfile) {
        await apiClient.updateSpecialistPaymentProfile(existingProfile.id, payload);
      } else {
        await apiClient.createSpecialistPaymentProfile(payload);
      }
      
      onSaved();
    } catch (err: any) {
      setError(err.response?.data?.message || 'Failed to save payment profile');
      setLoading(false);
    }
  };

  const renderStep1 = () => (
    <div className="space-y-4">
      <h3 className="text-lg font-medium text-ink">Select Payout Method</h3>
      <p className="text-sm text-ink-soft">How would you like to receive your earnings?</p>
      
      <div className="grid grid-cols-1 gap-3">
        <div
          onClick={() => setMethod('mtn')}
          className={`cursor-pointer rounded-lg border p-4 flex items-center gap-3 transition-colors ${
            method === 'mtn' ? 'border-brand bg-brand/10' : 'border-edge-soft hover:border-edge-strong'
          }`}
        >
          <div className="flex h-10 w-10 items-center justify-center rounded-full bg-accent-gold/20 text-accent-gold">
            <Smartphone className="h-5 w-5" />
          </div>
          <div>
            <p className="font-medium text-ink">MTN Mobile Money</p>
            <p className="text-xs text-ink-soft">Fastest • Instant transfer</p>
          </div>
          {method === 'mtn' && <CheckCircle className="ml-auto h-5 w-5 text-brand-ink" />}
        </div>

        <div
          onClick={() => setMethod('airtel')}
          className={`cursor-pointer rounded-lg border p-4 flex items-center gap-3 transition-colors ${
            method === 'airtel' ? 'border-brand bg-brand/10' : 'border-edge-soft hover:border-edge-strong'
          }`}
        >
          <div className="flex h-10 w-10 items-center justify-center rounded-full bg-bad/20 text-bad">
            <Smartphone className="h-5 w-5" />
          </div>
          <div>
            <p className="font-medium text-ink">Airtel Money</p>
            <p className="text-xs text-ink-soft">Fastest • Instant transfer</p>
          </div>
          {method === 'airtel' && <CheckCircle className="ml-auto h-5 w-5 text-brand-ink" />}
        </div>

        <div
          onClick={() => setMethod('bank')}
          className={`cursor-pointer rounded-lg border p-4 flex items-center gap-3 transition-colors ${
            method === 'bank' ? 'border-brand bg-brand/10' : 'border-edge-soft hover:border-edge-strong'
          }`}
        >
          <div className="flex h-10 w-10 items-center justify-center rounded-full bg-brand/15 text-brand-ink">
            <Landmark className="h-5 w-5" />
          </div>
          <div>
            <p className="font-medium text-ink">Bank Account</p>
            <p className="text-xs text-ink-soft">Takes 1-2 business days</p>
          </div>
          {method === 'bank' && <CheckCircle className="ml-auto h-5 w-5 text-brand-ink" />}
        </div>
      </div>

      <div className="mt-6 flex justify-end gap-3">
        <button
          type="button"
          onClick={onClose}
          className="rounded-lg px-4 py-2 text-sm font-medium text-ink-soft hover:bg-panel-2 transition-colors cursor-pointer"
        >
          Cancel
        </button>
        <button
          type="button"
          onClick={handleNext}
          className="rounded-lg bg-brand px-4 py-2 text-sm font-medium text-on-brand hover:brightness-110 transition-all cursor-pointer"
        >
          Continue
        </button>
      </div>
    </div>
  );

  const renderStep2 = () => (
    <form onSubmit={handleSubmit} className="space-y-4">
      <div className="flex items-center gap-2 mb-2">
        <button 
          type="button"
          onClick={() => !existingProfile && setStep(1)}
          className={`text-sm ${!existingProfile ? 'text-brand-ink hover:underline cursor-pointer' : 'text-ink-soft cursor-default'}`}
        >
          {method === 'mtn' ? 'MTN MoMo' : method === 'airtel' ? 'Airtel Money' : 'Bank Account'}
        </button>
        <span className="text-ink-soft">/</span>
        <span className="text-sm font-medium text-ink">Details</span>
      </div>

      {error && (
        <div className="rounded-md bg-bad/10 border border-bad/20 p-3 flex gap-2 items-start">
          <AlertCircle className="h-5 w-5 text-bad shrink-0" />
          <p className="text-sm text-bad">{error}</p>
        </div>
      )}

      {(method === 'mtn' || method === 'airtel') ? (
        <div>
          <label className="block text-sm font-medium text-ink mb-1">
            Phone Number
          </label>
          <input
            type="tel"
            required
            placeholder="e.g. 0771234567"
            value={formData.phone_number}
            onChange={(e) => setFormData({ ...formData, phone_number: e.target.value })}
            className="w-full rounded-lg border border-edge bg-panel-2 px-4 py-2 text-ink placeholder:text-ink-mute focus:outline-none focus:border-brand"
          />
          <p className="text-xs text-ink-soft mt-1">
            This number must be registered for mobile money in your name.
          </p>
        </div>
      ) : (
        <>
          <div>
            <label className="block text-sm font-medium text-ink mb-1">
              Bank Name
            </label>
            <input
              type="text"
              required
              placeholder="e.g. Centenary Bank"
              value={formData.bank_name}
              onChange={(e) => setFormData({ ...formData, bank_name: e.target.value })}
              className="w-full rounded-lg border border-edge bg-panel-2 px-4 py-2 text-ink placeholder:text-ink-mute focus:outline-none focus:border-brand"
            />
          </div>
          <div>
            <label className="block text-sm font-medium text-ink mb-1">
              Account Name
            </label>
            <input
              type="text"
              required
              placeholder="Your full name as it appears on the account"
              value={formData.account_name}
              onChange={(e) => setFormData({ ...formData, account_name: e.target.value })}
              className="w-full rounded-lg border border-edge bg-panel-2 px-4 py-2 text-ink placeholder:text-ink-mute focus:outline-none focus:border-brand"
            />
          </div>
          <div>
            <label className="block text-sm font-medium text-ink mb-1">
              Account Number
            </label>
            <input
              type="text"
              required
              value={formData.account_number}
              onChange={(e) => setFormData({ ...formData, account_number: e.target.value })}
              className="w-full rounded-lg border border-edge bg-panel-2 px-4 py-2 text-ink placeholder:text-ink-mute focus:outline-none focus:border-brand"
            />
          </div>
        </>
      )}

      <div>
        <label className="block text-sm font-medium text-ink mb-1">
          Label (Optional)
        </label>
        <input
          type="text"
          placeholder="e.g. Personal Phone, Business Acct"
          value={formData.label}
          onChange={(e) => setFormData({ ...formData, label: e.target.value })}
          className="w-full rounded-lg border border-edge bg-panel-2 px-4 py-2 text-ink placeholder:text-ink-mute focus:outline-none focus:border-brand"
        />
      </div>

      <div className="flex items-center gap-2 pt-2">
        <input
          type="checkbox"
          id="is_default"
          checked={formData.is_default}
          onChange={(e) => setFormData({ ...formData, is_default: e.target.checked })}
          className="h-4 w-4 rounded border-edge text-brand-ink focus:ring-brand accent-brand"
        />
        <label htmlFor="is_default" className="text-sm text-ink">
          Set as default payment method
        </label>
      </div>

      <div className="mt-6 flex justify-end gap-3 pt-4 border-t border-edge-soft">
        <button
          type="button"
          onClick={onClose}
          className="rounded-lg px-4 py-2 text-sm font-medium text-ink-soft hover:bg-panel-2 transition-colors cursor-pointer"
        >
          Cancel
        </button>
        <button
          type="submit"
          disabled={loading}
          className="rounded-lg bg-brand px-4 py-2 text-sm font-medium text-on-brand hover:brightness-110 disabled:opacity-50 flex items-center gap-2 transition-all cursor-pointer"
        >
          {loading && <div className="h-4 w-4 animate-spin rounded-full border-2 border-on-brand border-t-transparent" />}
          {existingProfile ? 'Update Method' : 'Add Method'}
        </button>
      </div>
    </form>
  );

  return (
    <div className="fixed inset-0 z-50 overflow-y-auto">
      <div className="flex min-h-full items-center justify-center p-4 text-center sm:p-0">
        <div className="fixed inset-0 bg-[var(--overlay)] backdrop-blur-sm transition-opacity" onClick={onClose} />
        
        <div className="relative transform overflow-hidden rounded-xl bg-panel border border-edge text-left shadow-xl transition-all sm:my-8 sm:w-full sm:max-w-md">
          <div className="flex items-center justify-between border-b border-edge-soft px-6 py-4">
            <h2 className="text-lg font-semibold text-ink">
              {existingProfile ? 'Edit Payment Method' : 'Add Payment Method'}
            </h2>
            <button
              onClick={onClose}
              className="rounded-lg p-2 text-ink-soft hover:bg-panel-2 hover:text-ink transition-colors cursor-pointer"
            >
              <X className="h-5 w-5" />
            </button>
          </div>
          
          <div className="p-6">
            {step === 1 ? renderStep1() : renderStep2()}
          </div>
        </div>
      </div>
    </div>
  );
}
