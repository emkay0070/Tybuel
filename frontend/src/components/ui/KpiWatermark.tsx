import type { LucideIcon } from 'lucide-react';

export type KpiTone = 'primary' | 'success' | 'information' | 'attention' | 'negative' | 'neutral';

export function KpiWatermark({ icon: Icon }: { icon: LucideIcon }) {
  return <span className="kpi-art" aria-hidden="true"><Icon aria-hidden="true" focusable="false" preserveAspectRatio="xMaxYMax meet" strokeWidth={1.4} className="kpi-watermark" /></span>;
}
