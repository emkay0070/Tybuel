'use client';

import { useRole } from '@/contexts/RoleContext';
import type { AdaptiveWorkspaceContext } from '@/lib/workspace';

/**
 * Convenience hook returning the active Adaptive Workspace context
 * derived from the user's authoritative Organization > Provider > Location
 * structure.
 */
export function useAdaptiveWorkspace(): AdaptiveWorkspaceContext {
  return useRole().adaptiveWorkspace;
}
