import { Banknote, CreditCard, Smartphone, Wallet, Wifi } from 'lucide-react';

export type Method = {
  id: string;
  provider: string;
  display_name: string;
  type: string;
  currency?: string;
  supports_in_person_payment?: boolean;
  can_manage?: boolean;
  is_primary?: boolean;
  account_identifier?: string;
};

// Provider marks use paired foregrounds. All other surfaces follow the workspace theme.
const standard = {background: 'linear-gradient(125deg,var(--brand),color-mix(in srgb,var(--brand) 85%,var(--brand-2)))', color:'var(--on-brand)'};
const variants = {
  cash: {Icon: Banknote, style: standard},
  mtn: {Icon: Smartphone, style:{background:'linear-gradient(120deg,#f6cb36,#ffe59a)',color:'#382600'}},
  airtel: {Icon: Smartphone, style:{background:'linear-gradient(120deg,#861733,#bb2345)',color:'#fff7f8'}},
  flutterwave: {Icon: Wifi, style:{background:'var(--ink)', color:'var(--canvas)'}},
  visa: {Icon: CreditCard, style:{background:'linear-gradient(120deg,#12245a,#294a98)',color:'#f6f9ff'}},
};
export function appearance(provider:string) {
  return Object.hasOwn(variants,provider) ? variants[provider as keyof typeof variants] : {Icon:Wallet,style:standard};
}
