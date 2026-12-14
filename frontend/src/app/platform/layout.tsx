'use client';

import { usePathname } from 'next/navigation';
import { RoleProvider } from '@/contexts/RoleContext';
import PlatformShell from '@/components/platform/PlatformShell';

/**
 * Dedicated TYBUEL Platform Administration Workspace layout.
 *
 * Completely independent of the business `(business)` group, `DashboardLayout`,
 * `BusinessProviders`, Provider selection, Organization membership, and Location
 * context. Uses `RoleProvider` solely to resolve authenticated identity and
 * server-authoritative `platform_capabilities`.
 *
 * The Platform Gate (`/platform/login`) is the unauthenticated entry point and
 * is rendered WITHOUT the authenticated workspace shell, so it can never bounce
 * into itself.
 */
export default function PlatformLayout({ children }: { children: React.ReactNode }) {
  const pathname = usePathname();

  if (pathname === '/platform/login') {
    return <>{children}</>;
  }

  return (
    <RoleProvider>
      <PlatformShell>{children}</PlatformShell>
    </RoleProvider>
  );
}
