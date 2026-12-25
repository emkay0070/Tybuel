'use client';

import { use, useEffect } from 'react';
import { useRouter } from 'next/navigation';

/**
 * Legacy Specialist invitation links resolve to the unified public invitation
 * experience at /invite/[token] — BEFORE any protected Specialist Portal
 * authentication redirect can occur. Existing links keep working; token
 * validation, expiry, revocation and recipient verification all live in the
 * unified flow.
 */
export default function SpecialistInviteRedirectPage({
  params,
}: {
  params: Promise<{ token: string }>;
}) {
  const { token } = use(params);
  const router = useRouter();

  useEffect(() => {
    router.replace(`/invite/${encodeURIComponent(token)}`);
  }, [token, router]);

  return (
    <div className="min-h-screen flex items-center justify-center bg-canvas">
      <div
        role="status"
        aria-label="Opening invitation"
        className="w-10 h-10 border-4 border-brand/25 border-t-brand rounded-full animate-spin"
      />
    </div>
  );
}
