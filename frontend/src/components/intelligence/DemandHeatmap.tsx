'use client';

import { motion } from 'framer-motion';
import { Calendar as CalendarIcon, TrendingUp } from 'lucide-react';
import { useState } from 'react';

interface DemandDay {
  day: string;
  bookings: number;
  intensity: number;
}

interface DemandHeatmapProps {
  demand: {
    by_day_of_week: DemandDay[];
  };
}

export default function DemandHeatmap({ demand }: DemandHeatmapProps) {
  const [view, setView] = useState<'week' | 'month' | 'quarter'>('week');

  const days = demand.by_day_of_week || [];
  
  // Normalize intensity to 0-4 scale for heatmap colors
  const getColorClass = (intensity: number) => {
    if (intensity === 0) return 'bg-surface-light border-border-light text-text-muted';
    if (intensity < 0.3) return 'bg-brand/10 border-transparent text-ink';
    if (intensity < 0.6) return 'bg-brand/20 border-transparent text-ink';
    if (intensity < 0.9) return 'bg-brand/35 border-transparent text-ink font-medium';
    return 'bg-brand border-transparent text-on-brand font-bold';
  };

  return (
    <motion.div
      initial={{ opacity: 0, y: 10 }}
      animate={{ opacity: 1, y: 0 }}
      className="bg-panel min-w-0 rounded-3xl p-4 md:p-6 h-full  flex flex-col"
    >
      <div className="flex flex-wrap gap-2 items-center justify-between mb-6">
        <div className="flex items-center gap-2">
          <TrendingUp className="w-5 h-5 text-brand-ink" />
          <h2 className="text-lg font-semibold text-text-primary">Demand Heatmap</h2>
        </div>
        
        <div className="flex items-center gap-1 bg-surface-light p-1 rounded-lg border border-border-light">
          {(['week', 'month', 'quarter'] as const).map((v) => (
            <button
              key={v}
              onClick={() => setView(v)}
              className={`px-3 py-1 text-xs rounded-md transition-colors ${
                view === v ? 'bg-surface border border-border-medium text-brand-ink' : 'text-text-secondary hover:text-text-primary'
              }`}
            >
              {v.charAt(0).toUpperCase() + v.slice(1)}
            </button>
          ))}
        </div>
      </div>

      <div className="flex-1 flex flex-col justify-center">
        {view === 'week' ? (
          <div className="grid grid-cols-7 gap-1 md:gap-2">
            {!days.length && <p className="col-span-full py-8 text-center text-sm text-ink-soft">No demand data available</p>}
            {days.map((d) => (
              <div key={d.day} className="flex flex-col gap-2">
                <div className={`h-24 rounded-xl border flex flex-col items-center justify-center transition-colors ${getColorClass(d.intensity)}`}>
                  <span className="text-lg">{d.bookings}</span>
                  <span className="hidden md:block text-[10px] uppercase opacity-70">Appts</span>
                </div>
                <span className="text-center text-xs text-text-secondary">{d.day.substring(0, 3)}</span>
              </div>
            ))}
          </div>
        ) : (
          <div className="flex flex-col items-center justify-center text-center h-24 border border-dashed border-border-medium rounded-xl">
            <CalendarIcon className="w-6 h-6 text-text-muted mb-2" />
            <p className="text-text-secondary text-sm">Long-term views coming soon.</p>
          </div>
        )}
      </div>

      <div className="mt-6 pt-4 border-t border-border-light flex flex-wrap gap-2 items-center justify-between text-xs text-text-muted">
        <span>Cold</span>
        <div className="flex gap-1">
          {[0,.1,.4,.7,1].map(level=><span key={level} className={'size-4 rounded-sm border '+getColorClass(level)}/>)}
        </div>
        <span>Hot</span>
      </div>
    </motion.div>
  );
}
