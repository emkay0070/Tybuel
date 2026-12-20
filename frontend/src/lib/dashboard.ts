export interface OperationalDashboardPayload {
  scope: { organization_id: string; provider_id: string; location_id: string | null; label: string };
  date: string;
  timezone: string;
  period: { from: string; to: string };
  financials: {
    currency: string | null;
    booking_value_today: number | null;
    recognized_revenue: number | null;
    received: number;
    refunds: number;
    outstanding: number | null;
  } | null;
  outstanding_by_currency?: Record<string,number>;
  needs_review?: number;
  payment_activity: {date:string; amount:number}[] | null;
  revenue_notice: string | null;
  financial_notice: string;
  status: { public_booking_enabled: boolean | null; hours: 'open' | 'closed' | 'unavailable'; open_time: string | null; close_time: string | null };
}
