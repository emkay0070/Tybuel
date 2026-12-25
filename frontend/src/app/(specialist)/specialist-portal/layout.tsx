'use client';

import { SpecialistAuthProvider } from '@/contexts/SpecialistAuthContext';
import SpecialistLayout from '@/components/specialist/SpecialistLayout';
import { usePathname } from 'next/navigation';

export default function SpecialistPortalLayout({
  children,
}: {
  children: React.ReactNode;
}) {
  const pathname = usePathname();
  const isAuthPage = pathname.includes('/login') || pathname.includes('/register') || pathname.includes('/onboarding')
    // Legacy invitation links resolve to the unified public /invite/[token]
    // experience — they must never pass through the protected portal shell
    // (which would bounce a signed-out visitor to /specialist-portal/login).
    || pathname.includes('/invite/');

  // Extract provider_slug from URL if present
  const urlParts = pathname.split('/');
  const providerSlug = urlParts[1] && urlParts[1] !== 'specialist-portal' ? urlParts[1] : undefined;

  return (
    <>
      {isAuthPage ? (
        children
      ) : (
        <SpecialistLayout providerSlug={providerSlug}>{children}</SpecialistLayout>
      )}
    </>
  );
}
