'use client';

import { useEffect } from 'react';
import Link from 'next/link';
import { useRouter } from 'next/navigation';
import { AlertCircle, ArrowRight, Loader2, Shield } from 'lucide-react';
import DashboardLayout from '@/components/DashboardLayout';
import { useRole } from '@/contexts/RoleContext';
import { PLATFORM_ROUTES } from '@/lib/platform';

/**
 * Legacy `/dashboard/platform-payments` bookmark compatibility route.
 *
 * Authorized platform administrators are redirected into the dedicated
 * `/platform/payments` workspace. Unauthorized users fail closed without
 * redirecting into the platform workspace.
 */
export default function LegacyPlatformPaymentsRedirectPage() {
  const router = useRouter();
  const { user, platformCapabilities, isLoading } = useRole();

  useEffect(() => {
    if (isLoading) return;
    if (!user) {
      router.replace('/login');
      return;
    }
    if (platformCapabilities?.role) {
      router.replace(PLATFORM_ROUTES.payments);
    }
  }, [isLoading, user, platformCapabilities, router]);

  if (isLoading || (user && platformCapabilities?.role)) {
    return (
      <div className="min-h-[60vh] flex flex-col items-center justify-center gap-4 p-6">
        <Loader2 className="w-8 h-8 animate-spin text-brand-ink" />
        <div className="text-center space-y-2">
          <p className="text-sm font-medium text-ink">
            {isLoading
              ? 'Verifying platform authorization…'
              : 'Redirecting to TYBUEL Platform Workspace…'}
          </p>
          {!isLoading && platformCapabilities?.role && (
            <Link
              href={PLATFORM_ROUTES.payments}
              className="inline-flex items-center gap-1.5 text-xs font-semibold text-brand-ink hover:underline"
            >
              <span>Continue to Platform Payments</span>
              <ArrowRight className="w-3.5 h-3.5" />
            </Link>
          )}
        </div>
      </div>
    );
  }

  return (
    <DashboardLayout>
      <div className="max-w-3xl mx-auto py-8">
        <div className="bg-panel border border-bad/30 rounded-2xl p-6 flex items-start gap-3 text-sm">
          <AlertCircle className="w-5 h-5 text-bad shrink-0 mt-0.5" />
          <div className="space-y-1.5">
            <div className="inline-flex items-center gap-1.5 text-xs font-semibold text-brand-ink">
              <Shield className="w-3.5 h-3.5" />
              <span>TYBUEL Platform Finance Governance</span>
            </div>
            <p className="font-semibold text-ink">Administrator Authorization Required</p>
            <p className="text-xs text-ink-soft">
              Your account does not hold TYBUEL platform payment administration permissions. Access is strictly restricted at the backend.
            </p>
          </div>
        </div>
      </div>
    </DashboardLayout>
  );
}
