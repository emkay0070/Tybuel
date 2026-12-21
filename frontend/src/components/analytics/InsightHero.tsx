'use client';
import { motion } from 'framer-motion';
import { ArrowUp, ArrowDown } from 'lucide-react';

interface InsightHeroProps {
  title: string;
  narrative: string;
  metric?: string;
  trend?: {
    value: string;
    isPositive: boolean;
  };
  imagePath?: string;
}

export function InsightHero({ title, narrative, metric, trend, imagePath }: InsightHeroProps) {
  return (
    <motion.div 
      initial={{ opacity: 0, y: 10 }}
      animate={{ opacity: 1, y: 0 }}
      className={`mb-4 sm:mb-6 relative overflow-hidden rounded-2xl sm:rounded-3xl bg-panel border border-edge-soft shadow-sm ${imagePath ? 'p-4 sm:p-6 md:p-8' : ''}`}
    >
      {imagePath && (
        <>
          <div
            className="absolute inset-0 bg-cover bg-center opacity-15 pointer-events-none"
            style={{ backgroundImage: `url('${imagePath}')` }}
          />
          <div className="absolute inset-0 bg-gradient-to-r from-panel via-panel/90 to-panel/65 pointer-events-none" />
          <div className="absolute inset-0 bg-gradient-to-t from-panel via-panel/75 to-transparent pointer-events-none" />
          <div className="absolute bottom-0 left-0 right-0 h-px bg-gradient-to-r from-brand/40 via-brand/10 to-transparent pointer-events-none" />
        </>
      )}

      <div className="relative z-10">
        <h2 className={`${imagePath ? 'text-brand-ink' : 'text-ink-soft'} text-xs font-semibold mb-2 tracking-[0.18em] uppercase`}>{title}</h2>
        <div className="flex flex-col md:flex-row md:items-end justify-between gap-4 sm:gap-6">
          <p className="text-base sm:text-xl md:text-2xl font-semibold text-ink leading-snug max-w-2xl tracking-tight">
            {narrative}
          </p>
          {(metric || trend) && (
            <div className="flex flex-col items-start md:items-end flex-shrink-0 bg-panel-2/90 border border-edge p-3.5 sm:p-5 rounded-xl sm:rounded-2xl backdrop-blur-md">
              {metric && <div className="text-2xl sm:text-3xl font-bold text-ink tracking-tight">{metric}</div>}
              {trend && (
                <div className={`flex items-center gap-1.5 text-xs sm:text-sm font-medium mt-1.5 ${trend.isPositive ? 'text-ok' : 'text-bad'}`}>
                  {trend.isPositive ? <ArrowUp className="w-4 h-4" /> : <ArrowDown className="w-4 h-4" />}
                  {trend.value}
                </div>
              )}
            </div>
          )}
        </div>
      </div>
    </motion.div>
  );
}
