'use client';

import { useRole } from '@/contexts/RoleContext';
import { useQuery } from '@tanstack/react-query';
import { apiClient } from '@/lib/api-client';
import type { OrganizationConsolePayload } from '@/lib/organization';

/**
 * Server-authoritative Organization Console payload.
 *
 * `GET /v1/organization` runs behind the `auth.any`, `organization.context` and
 * `organization.db_context` middleware chain, which answers 403 / 404 / 409
 * unless the caller has an unambiguous, authorized Organization context. The
 * Console therefore re-verifies access on the server on every entry — a hidden
 * navigation link is never the control.
 *
 * The request must not fire before an Organization context is resolvable on the
 * client: principals with multiple memberships require an `X-Organization-Id`
 * header (the API client reads it from `localStorage`, which RoleContext only
 * persists once it has resolved). Pass `enabled` accordingly.
 */
export function useOrganizationConsole(enabled: boolean = true) {
  const { organizationId, isLoading } = useRole();
  return useQuery<OrganizationConsolePayload>({
    queryKey: ['organization', 'console', organizationId],
    queryFn: () => apiClient.getOrganization(),
    enabled: enabled && !isLoading && !!organizationId,
    retry: false,
  });
}
