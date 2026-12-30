import type { Metadata } from 'next';

export const metadata: Metadata = {
  title: 'Pricing — TYBUEL',
  description:
    'Explore live TYBUEL packages for beauty and wellness businesses and independent specialists. Eligible new workspaces can start a 30-day trial.',
  openGraph: {
    title: 'Pricing — TYBUEL',
    description:
      'Explore live TYBUEL packages for beauty and wellness businesses and independent specialists. Eligible new workspaces can start a 30-day trial.',
  },
};

export default function PricingLayout({ children }: { children: React.ReactNode }) {
  return children;
}
