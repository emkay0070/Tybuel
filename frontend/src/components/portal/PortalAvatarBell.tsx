'use client';

import Link from 'next/link';
import { Bell } from 'lucide-react';
import { usePortalAuth } from '@/contexts/PortalAuthContext';
import { portalApiClient } from '@/lib/portal-api-client';
import { useQuery } from '@tanstack/react-query';

/**
 * Top-right identity cluster: a small circular avatar (customer initials —
 * the customer model has no photo field, so no portrait is shown) plus the
 * notifications bell. Shared by the desktop header and the mobile home
 * greeting row so only one is visible per viewport.
 */
export function PortalAvatarBell() {
  const { customer } = usePortalAuth();

  // Same query key as the notifications page so the cache is shared.
  const { data: notifications } = useQuery({
    queryKey: ['portal-notifications'],
    queryFn: () => portalApiClient.get('/portal/notifications'),
    enabled: !!customer,
    retry: false,
    staleTime: 60_000,
  });

  const unread = notifications?.unread_count || 0;
  const initial = (customer?.name || '?').trim().charAt(0).toUpperCase();

  return (
    <div className="flex items-center gap-2">
      <Link
        href="/portal/notifications"
        aria-label={unread > 0 ? `Notifications (${unread} unread)` : 'Notifications'}
        className="relative w-10 h-10 rounded-full bg-panel-2 border border-edge flex items-center justify-center text-ink-soft hover:text-ink hover:border-brand/40 transition-colors"
      >
        <Bell className="w-4 h-4" aria-hidden="true" />
        {unread > 0 && (
          <span
            aria-hidden="true"
            className="absolute top-2 right-2 w-2 h-2 rounded-full"
            style={{ backgroundColor: 'var(--brand-primary, var(--brand))' }}
          />
        )}
      </Link>
      <Link
        href="/portal/profile"
        aria-label="Profile"
        className="w-10 h-10 rounded-full bg-panel-2 border border-edge flex items-center justify-center text-sm font-semibold text-ink hover:border-brand/40 transition-colors"
      >
        {initial}
      </Link>
    </div>
  );
}
