'use client';

import { DEFAULT_CURRENCY } from '@/lib/currency';
import { useState } from 'react';
import { WorkspaceSheet, RoundedInput } from '@/components/ui/WorkspaceSheets';
import { Button } from '@/components/ui/button';
import { appearance } from './channels';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { apiClient } from '@/lib/api-client';

type ProviderId = 'cash' | 'mtn' | 'airtel' | 'flutterwave' | 'visa';
type WizardStep = 'choose' | 'explain' | 'configure' | 'success';

interface AddMethodWizardProps {
  isOpen: boolean;
  onClose: () => void;
  providerId: string;
}

const PROVIDERS: Record<ProviderId, {
  id: ProviderId;
  name: string;
  type: string;
  description: string;
  fields: { name: string; label: string; placeholder: string; type: string; optional?: boolean }[];
}> = {
  mtn: {
    id: 'mtn',
    name: 'MTN Mobile Money',
    type: 'mobile_money',
    description: 'Customers will receive payment prompts directly on their phones. Funds settle into your MTN Business account.',
    fields: [
      { name: 'merchant_id', label: 'Merchant ID', placeholder: 'Merchant ID', type: 'text' },
      { name: 'api_key', label: 'API key', placeholder: 'API key', type: 'password' },
      { name: 'api_subscription_key', label: 'Subscription key', placeholder: 'Subscription key', type: 'password' },
      { name: 'account_identifier', label: 'Merchant Code or Phone', placeholder: 'e.g. 123456 or 077XXXXXXX', type: 'text' },
      { name: 'account_name', label: 'Account Name', placeholder: 'e.g. Lumiere Studio Ltd', type: 'text' }
    ]
  },
  airtel: {
    id: 'airtel',
    name: 'Airtel Money',
    type: 'mobile_money',
    description: 'Customers will receive payment prompts directly on their phones. Funds settle into your Airtel Merchant account.',
    fields: [
      { name: 'account_identifier', label: 'Merchant Code or Phone', placeholder: 'e.g. 123456 or 075XXXXXXX', type: 'text' },
      { name: 'account_name', label: 'Account Name', placeholder: 'e.g. Lumiere Studio Ltd', type: 'text' }
    ]
  },
  flutterwave: {
    id: 'flutterwave',
    name: 'Flutterwave',
    type: 'gateway',
    description: 'Accept global card payments, Apple Pay, and Google Pay via secure payment links sent to your customers.',
    fields: [
      { name: 'account_identifier', label: 'Public Key', placeholder: 'FLWPUBK-XXXXXXXXX', type: 'text' },
      { name: 'api_secret', label: 'Secret Key', placeholder: 'FLWSECK-XXXXXXXXX', type: 'password' }
    ]
  },
  cash: {
    id: 'cash',
    name: 'Cash Register',
    type: 'cash',
    description: 'Enable your front desk to manually record physical cash payments and generate receipts instantly.',
    fields: [
      { name: 'account_name', label: 'Register Name', placeholder: 'e.g. Main Front Desk', type: 'text' }
    ]
  },
  visa: {
    id: 'visa',
    name: 'Physical Card Terminal',
    type: 'card',
    description: 'Manually record payments processed through your physical POS terminal (PDQ machine).',
    fields: [
      { name: 'account_name', label: 'Terminal Name', placeholder: 'e.g. Stanbic POS 1', type: 'text' },
      { name: 'account_identifier', label: 'Terminal ID', placeholder: 'e.g. TID-1234', type: 'text', optional: true }
    ]
  }
};

export default function AddMethodWizard(props:AddMethodWizardProps) {
  return props.isOpen ? <ChannelForm key={props.providerId} {...props}/> : null;
}

function ChannelForm({ onClose, providerId }: AddMethodWizardProps) {
  const [step, setStep] = useState<WizardStep>('choose');
  const [selectedProvider, setSelectedProvider] = useState<ProviderId | null>(null);
  const [formData, setFormData] = useState<Record<string, string>>({});
  const [error, setError] = useState('');
  const queryClient = useQueryClient();

  const provider = selectedProvider ? PROVIDERS[selectedProvider] : null;

  const mutation = useMutation({
    mutationFn: (data: Record<string, unknown>) => apiClient.addPaymentMethod(data),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['payment-methods'] });
      setStep('success');
    },
    onError: () => {
      setError('Failed to connect payment method. Please try again.');
    }
  });

  const handleNext = () => {
    setError('');
    if (step === 'choose' && selectedProvider) {
      setStep('explain');
    } else if (step === 'explain') {
      setStep('configure');
    } else if (step === 'configure') {
      // Validate
      const missing = provider?.fields.find(f => !f.optional && !formData[f.name]);
      if (missing) {
        setError(`Please provide ${missing.label}`);
        return;
      }
      
      // Submit
      mutation.mutate({
        provider_id: providerId,
        provider: selectedProvider,
        type: provider?.type,
        display_name: provider?.name,
        account_name: formData.account_name || undefined,
        account_identifier: formData.account_identifier || undefined,
        merchant_id: formData.merchant_id,
        api_key: formData.api_key,
        api_subscription_key: formData.api_subscription_key,
        api_secret: formData.api_secret,
        currency: DEFAULT_CURRENCY,
      });
    }
  };

  const handleClose = () => {
    if (!mutation.isPending) {
      onClose();
    }
  };



  return <WorkspaceSheet full title="Add method" close={handleClose} footer={
    <div className="flex gap-2">
      {(step==='configure' || step==='explain') && <Button variant="ghost" disabled={mutation.isPending} onClick={()=>setStep(step==='configure'?'explain':'choose')}>Back</Button>}
      <Button className="flex-1" type="submit" form="connect-channel" disabled={!selectedProvider || mutation.isPending}>
        {mutation.isPending?'Connecting…':step==='success'?'Done':step==='configure'?'Connect channel':'Continue'}
      </Button>
    </div>}>
    <form id="connect-channel" onSubmit={e=>{e.preventDefault();if(mutation.isPending)return;if(step==='success')handleClose();else handleNext()}}>
      {step==='choose' && <fieldset>
        <legend className="mb-3 text-sm text-ink-soft">Select a payment method</legend>
        <div className="divide-y divide-edge-soft rounded-3xl bg-panel px-4">
          {Object.values(PROVIDERS).map(item=>{
            const {Icon}=appearance(item.id);
            return <label key={item.id} className="flex min-h-16 cursor-pointer items-center gap-3 py-3">
              <Icon size={18} className="text-brand-ink"/><span className="flex-1">{item.name}</span>
              <input type="radio" className="size-5 accent-brand" name="channel" value={item.id} checked={selectedProvider===item.id} onChange={()=>{setFormData({});setSelectedProvider(item.id)}}/>
            </label>
          })}
        </div>
      </fieldset>}
      {provider && step!=='choose' && <div className="space-y-4 rounded-3xl bg-panel p-5">
        <h3 className="font-semibold">{provider.name}</h3>
        {step==='explain' && <p className="text-sm text-ink-soft">{provider.description}</p>}
        {step==='configure' && provider.fields.map(field=><RoundedInput key={field.name} label={field.label+(field.optional?' (optional)':'')} required={!field.optional} type={field.type} placeholder={field.placeholder} value={formData[field.name] ?? ''} onChange={e=>setFormData({...formData,[field.name]:e.target.value})}/>)}
        {step==='success' && <p role="status">Payment method added.</p>}
        {error && <p role="alert" className="text-bad">{error}</p>}
      </div>}
    </form>
  </WorkspaceSheet>
}
