'use client';

import { motion } from 'framer-motion';
import { Award, Star } from 'lucide-react';

interface StaffIntel {
  id: string;
  name: string;
  rank: number;
  intelligence_score: number | null;
  score_breakdown: {
    revenue: number;
    repeat_clients: number;
    upsells: number;
    rating: number;
  } | null;
  confidence: string;
  sample_size: number;
  bookings: number;
  revenue_generated: number;
}

interface StaffLeaderboardProps {
  currency?: string | null;
  staff: StaffIntel[];
}

export default function StaffLeaderboard({ staff, currency }: StaffLeaderboardProps) {
  return (
    <motion.div
      initial={{ opacity: 0, y: 10 }}
      animate={{ opacity: 1, y: 0 }}
      className="bg-panel min-w-0 rounded-3xl p-4 md:p-6 h-full "
    >
      <div className="flex items-center gap-2 mb-6">
        <Award className="w-5 h-5 text-brand-ink" />
        <h2 className="text-lg font-semibold text-text-primary">Staff Intelligence</h2>
      </div>

      <div className="space-y-4">
        {staff.slice(0, 5).map((member, idx) => (
          <div key={member.id} className="bg-surface rounded-xl p-4 border border-border-medium relative">
            <div className="flex items-center justify-between mb-3">
              <div className="flex items-center gap-3">
                <div className={`w-8 h-8 rounded-full flex items-center justify-center font-bold ${
                  idx === 0 ? 'bg-brand text-on-brand' : 'bg-brand/10 text-ink'
                }`}>
                  {idx + 1}
                </div>
                <div>
                  <h3 className="text-sm font-semibold text-text-primary">{member.name}</h3>
                  <span className="text-brand-ink font-medium">{currency && member.revenue_generated != null ? currency+' '+member.revenue_generated.toLocaleString(undefined,{ maximumFractionDigits: 2 }) : '--'}</span>
                </div>
              </div>

              <div className="text-right">
                {member.intelligence_score !== null ? (
                  <>
                    <div className="text-sm font-bold text-brand-ink">{member.intelligence_score}</div>
                    <div className="text-[10px] text-text-muted uppercase">Int. Score</div>
                  </>
                ) : (
                  <>
                    <div className="text-sm font-medium text-text-muted">N/A</div>
                    <div className="text-[10px] text-text-muted uppercase">{member.confidence}</div>
                  </>
                )}
              </div>
            </div>

            {/* Score Breakdown Bar - only show if we have a score */}
            {member.score_breakdown !== null && (
              <>
                <div className="h-1.5 w-full bg-surface-light rounded-full flex overflow-hidden">
                  <div className="h-full bg-brand" style={{ width: `${member.score_breakdown.revenue * 0.4}%` }} title="Revenue"></div>
                  <div className="h-full bg-ok" style={{ width: `${member.score_breakdown.repeat_clients * 0.25}%` }} title="Repeat Clients"></div>
                  <div className="h-full bg-brand" style={{ width: `${member.score_breakdown.upsells * 0.2}%` }} title="Upsells"></div>
                  <div className="h-full bg-warn" style={{ width: `${member.score_breakdown.rating * 0.15}%` }} title="Rating"></div>
                </div>
                <div className="flex justify-between text-[9px] text-text-muted mt-1 uppercase tracking-wider">
                  <span>Rev</span>
                  <span>Repeat</span>
                  <span>Upsell</span>
                  <span>Rate</span>
                </div>
              </>
            )}

            {/* Show insufficient data message */}
            {member.score_breakdown === null && (
              <div className="text-xs text-text-muted text-center py-2">
                Insufficient data ({member.sample_size} bookings)
              </div>
            )}
          </div>
        ))}
      </div>
    </motion.div>
  );
}
