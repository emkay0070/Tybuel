'use client';

import { useState } from 'react';
import { User, Phone, Check, X } from 'lucide-react';
import { useMutation } from '@tanstack/react-query';
import { apiClient } from '@/lib/api-client';

interface FindMyDetailsProps {
  providerId?: string;
  locationId?: string;
  onCustomerFound: (customer: { id: string; name: string; phone: string; email: string }) => void;
  onCancel: () => void;
}

export default function FindMyDetails({ providerId, locationId, onCustomerFound, onCancel }: FindMyDetailsProps) {
  const [phone, setPhone] = useState('');
  const [error, setError] = useState('');
  const [loading, setLoading] = useState(false);

  const findMutation = useMutation({
    mutationFn: async (data: { phone: string; provider_id?: string; location_id?: string }) => {
      return await apiClient.findCustomerDetails(data.phone, data.provider_id, data.location_id);
    },
    onSuccess: (response) => {
      if (response.found && response.customer) {
        onCustomerFound(response.customer);
      } else {
        setError("We couldn't find an account with that number. You can continue as a new customer.");
      }
      setLoading(false);
    },
    onError: (err: any) => {
      setError('Something went wrong. Please try again.');
      setLoading(false);
    },
  });

  const handleFind = () => {
    if (!phone.trim()) {
      setError('Please enter your phone number.');
      return;
    }

    setError('');
    setLoading(true);
    findMutation.mutate({ phone, provider_id: providerId, location_id: locationId });
  };

  const handleContinueAsNew = () => {
    onCancel();
  };

  return (
    <div className="bg-panel border border-edge-soft rounded-2xl p-4 lg:p-6 backdrop-blur-2xl mb-6">
      <div className="flex items-center justify-between mb-4">
        <div className="flex items-center gap-3">
          <div className="w-10 h-10 rounded-full bg-brand/15 flex items-center justify-center">
            <User className="w-5 h-5 text-brand-ink" />
          </div>
          <div>
            <h3 className="text-lg font-display font-semibold text-ink">Find your details</h3>
            <p className="text-ink-soft text-sm">We'll use your existing information to make booking faster.</p>
          </div>
        </div>
        <button
          onClick={onCancel}
          className="p-2 rounded-lg hover:bg-panel-2 transition-colors cursor-pointer"
        >
          <X className="w-5 h-5 text-ink-soft" />
        </button>
      </div>

      <div className="space-y-4">
        <div>
          <label className="block text-sm font-medium text-ink mb-2">Phone number</label>
          <div className="relative">
            <Phone className="absolute left-3 top-1/2 -translate-y-1/2 w-5 h-5 text-ink-mute" />
            <input
              type="tel"
              value={phone}
              onChange={(e) => setPhone(e.target.value)}
              placeholder="+256 7XX XXX XXX"
              className="w-full pl-10 pr-4 py-3 rounded-xl bg-field border border-field-border hover:border-field-border-hover text-ink placeholder:text-ink-mute focus:outline-none focus:border-brand focus:ring-2 focus:ring-brand/20 transition-colors shadow-sm"
              disabled={loading}
            />
          </div>
        </div>

        {error && (
          <div className="bg-bad/10 border border-bad/30 rounded-xl p-3">
            <p className="text-bad text-sm">{error}</p>
          </div>
        )}

        <div className="flex gap-3">
          <button
            onClick={handleFind}
            disabled={loading}
            className="flex-1 py-3 rounded-xl font-medium transition-all disabled:opacity-50 disabled:cursor-not-allowed bg-gradient-to-r from-brand to-brand-2 text-on-brand hover:brightness-110 text-sm lg:text-base flex items-center justify-center gap-2 cursor-pointer"
          >
            {loading ? (
              <span>Finding...</span>
            ) : (
              <>
                <Check className="w-4 h-4" />
                Find me
              </>
            )}
          </button>
          <button
            onClick={handleContinueAsNew}
            disabled={loading}
            className="px-4 py-3 rounded-xl font-medium transition-all disabled:opacity-50 disabled:cursor-not-allowed bg-panel-2 border border-edge text-ink hover:bg-panel text-sm lg:text-base cursor-pointer"
          >
            Continue as new
          </button>
        </div>
      </div>
    </div>
  );
}
