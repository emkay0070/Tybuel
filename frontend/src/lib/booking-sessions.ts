// Service Session selectors for the specialist workspace.
//
// These mirror the backend rules in SessionService so the UI always acts on the
// correct booking_service line:
//   - start     -> the next *scheduled* line (earliest start_time, then id)
//   - complete  -> the line that is actually *in_progress*
//   - a booking is only fully done when every line is completed

export type BookingServiceLine = {
  id: string;
  session_status?: string | null;
  start_time?: string | null;
  started_at?: string | null;
  actual_end_at?: string | null;
};

export type EffectiveSessionStatus = 'scheduled' | 'in_progress' | 'completed' | 'cancelled';

/** The line the specialist should start next (matches SessionService ordering). */
export function selectNextScheduledLine(
  lines: readonly BookingServiceLine[] | null | undefined,
): BookingServiceLine | null {
  if (!lines?.length) return null;
  return (
    lines
      .filter(line => line.session_status === 'scheduled')
      .sort(
        (a, b) =>
          String(a.start_time ?? '').localeCompare(String(b.start_time ?? '')) ||
          String(a.id).localeCompare(String(b.id)),
      )[0] ?? null
  );
}

/** The line currently executing, if any. */
export function selectActiveSession(
  lines: readonly BookingServiceLine[] | null | undefined,
): BookingServiceLine | null {
  if (!lines?.length) return null;
  return lines.find(line => line.session_status === 'in_progress') ?? null;
}

/**
 * Aggregate session state across every line of the booking.
 * null -> no session rows at all (fall back to the parent booking status).
 */
export function effectiveSessionStatus(
  lines: readonly BookingServiceLine[] | null | undefined,
): EffectiveSessionStatus | null {
  if (!lines?.length) return null;
  if (lines.some(line => line.session_status === 'in_progress')) return 'in_progress';
  if (lines.every(line => line.session_status === 'completed')) return 'completed';
  if (lines.every(line => line.session_status === 'cancelled')) return 'cancelled';
  return 'scheduled';
}

/** Real execution start of the running session (never a derived timestamp). */
export function sessionStartedAt(
  lines: readonly BookingServiceLine[] | null | undefined,
): string | null {
  return selectActiveSession(lines)?.started_at ?? null;
}
