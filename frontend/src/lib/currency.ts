export const DEFAULT_CURRENCY = 'UGX';

/**
 * Format a monetary amount using Ugandan locale conventions (`en-UG`).
 * Defaults to `UGX` when no currency code is provided.
 */
export function formatCurrency(
  amount: number | string | null | undefined,
  currency: string = DEFAULT_CURRENCY,
): string {
  const numeric = typeof amount === 'string' ? Number(amount) : amount;
  const safeAmount = typeof numeric === 'number' && Number.isFinite(numeric) ? numeric : 0;
  const code = (currency || DEFAULT_CURRENCY).trim().toUpperCase();

  try {
    return new Intl.NumberFormat('en-UG', {
      style: 'currency',
      currency: code,
      maximumFractionDigits: code === 'UGX' ? 0 : 2,
    }).format(safeAmount);
  } catch {
    return `${code} ${safeAmount.toLocaleString('en-UG')}`;
  }
}
