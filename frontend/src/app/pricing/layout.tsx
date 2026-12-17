import type { Metadata } from 'next';

export const metadata: Metadata = {
  title: 'Pricing — TYBUEL',
  description:
    'Transparent TYBUEL package pricing for beauty and wellness businesses. Every package starts with a 30-day free trial.',
  openGraph: {
    title: 'Pricing — TYBUEL',
    description:
      'Transparent TYBUEL package pricing for beauty and wellness businesses. Every package starts with a 30-day free trial.',
  },
};

export default function PricingLayout({ children }: { children: React.ReactNode }) {
  return children;
}
