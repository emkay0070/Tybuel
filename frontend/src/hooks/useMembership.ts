'use client';

import { useCallback, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { apiClient } from '@/lib/api-client';
import {
  deriveSubscriptionExperience,
  parseTrialActivationError,
  type MembershipResponse,
  type TrialActivationError,
} from '@/lib/subscription';

/**
 * Organization-scoped membership + canonical trial status.
 *
 * Uses the same `['membership', providerId]` query key as the existing pages so
 * every `invalidateQueries({ queryKey: ['membership'] })` keeps working.
 */
export function useMembership(providerId: string | null) {
  const query = useQuery<MembershipResponse>({
    queryKey: ['membership', providerId],
    queryFn: () => apiClient.getMembership(),
    enabled: !!providerId,
    retry: false,
  });

  const experience = deriveSubscriptionExperience({
    membership: query.data ?? null,
    isLoading: query.isLoading,
    isError: query.isError,
    hasContext: !!providerId,
  });

  return {
    membership: query.data ?? null,
    subscription: query.data?.subscription ?? null,
    status: query.data?.status ?? null,
    usage: query.data?.usage ?? null,
    experience,
    isLoading: query.isLoading,
    isError: query.isError,
    error: query.error,
    refetch: query.refetch,
  };
}

export interface TrialActivationFeedback {
  kind: 'success' | 'already_active';
  message: string;
}

/**
 * Explicit, idempotent trial activation against `POST /v1/membership/start-trial`.
 *
 * `feedback` carries the friendly success/already-active message; `error`
 * carries a deliberately-parsed failure (notably HTTP 409 conflicts) so the UI
 * can show meaningful, non-misleading guidance.
 */
export function useStartTrial(
  providerId: string | null,
  options?: { onActivated?: () => void },
) {
  const queryClient = useQueryClient();
  const [error, setError] = useState<TrialActivationError | null>(null);
  const [feedback, setFeedback] = useState<TrialActivationFeedback | null>(null);

  const { mutate, isPending, variables } = useMutation({
    mutationFn: (planId: string) => apiClient.startMembershipTrial(planId),
    onSuccess: (data: { already_started?: boolean }) => {
      setError(null);
      const alreadyStarted = data?.already_started === true;
      setFeedback({
        kind: alreadyStarted ? 'already_active' : 'success',
        message: alreadyStarted
          ? 'Your free trial is already active.'
          : 'Your 30-day free trial has started.',
      });
      queryClient.invalidateQueries({ queryKey: ['membership'] });
      queryClient.invalidateQueries({ queryKey: ['membership-usage'] });
      options?.onActivated?.();
    },
    onError: (err: unknown) => {
      setFeedback(null);
      setError(parseTrialActivationError(err));
      // A conflict means the server's canonical state disagrees with what the
      // client is showing (e.g. the trial was already consumed). Refetch so the
      // UI converges on the authoritative state and never re-offers the trial.
      queryClient.invalidateQueries({ queryKey: ['membership'] });
    },
  });

  const startTrial = useCallback(
    (planId: string) => {
      setError(null);
      setFeedback(null);
      mutate(planId);
    },
    [mutate],
  );

  const reset = useCallback(() => {
    setError(null);
    setFeedback(null);
  }, []);

  return {
    startTrial,
    isStarting: isPending,
    // Plan currently being activated (undefined/idle otherwise) so the UI can
    // show a per-plan spinner without holding its own effect-driven state.
    pendingPlanId: isPending && typeof variables === 'string' ? variables : null,
    error,
    feedback,
    reset,
  };
}
