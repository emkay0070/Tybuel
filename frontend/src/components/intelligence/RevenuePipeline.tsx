'use client';

import { motion } from 'framer-motion';
import { ArrowDown, DollarSign } from 'lucide-react';

interface RevenuePipelineProps {
  currency?:string|null;
  revenue: {
    gross: number;
    gateway_fees: number;
    platform_fees: number | null;
    refunds: number | null;
    net: number;
    settlement_pending: number;
    cash_in_hand: number;
  };
  fees: {
    gross_pct: number;
    gateway_pct: number;
    platform_pct: number | null;
    refunds_pct: number | null;
    net_pct: number;
  };
}

export default function RevenuePipeline({ currency, revenue, fees }: RevenuePipelineProps) {
  const formatAmt = (amt: number | null) => {
    if (!currency || amt === null || amt === undefined) return 'N/A';
    return `${currency} ${amt.toLocaleString(undefined, { maximumFractionDigits: 2 })}`;
  };

  const nodes = [
    { label: 'Gross Revenue', amount: revenue.gross, pct: fees.gross_pct, color: 'text-text-primary' },
    { label: 'Gateway Fees', amount: revenue.gateway_fees, pct: fees.gateway_pct, color: 'text-bad', isDeduction: true },
    { label: 'Platform Fees', amount: revenue.platform_fees, pct: fees.platform_pct, color: 'text-warn', isDeduction: true },
    { label: 'Refunds', amount: revenue.refunds, pct: fees.refunds_pct, color: 'text-warn', isDeduction: true },
    { label: 'Net Revenue', amount: revenue.net, pct: fees.net_pct, color: 'text-brand-ink', isImportant: true },
    { label: 'Pending Settlement', amount: revenue.settlement_pending, pct: null, color: 'text-text-secondary', isDeduction: true },
    { label: 'Cash in Hand', amount: revenue.cash_in_hand, pct: null, color: 'text-ok', isImportant: true },
  ];

  return (
    <motion.div
      initial={{ opacity: 0, y: 10 }}
      animate={{ opacity: 1, y: 0 }}
      className="bg-panel min-w-0 rounded-3xl p-4 md:p-6  h-full flex flex-col"
    >
      <div className="flex items-center gap-2 mb-8">
        <DollarSign className="w-5 h-5 text-brand-ink" />
        <h2 className="text-lg font-semibold text-text-primary">Revenue Pipeline</h2>
      </div>

      <div className="flex-1 flex flex-col justify-center max-w-sm mx-auto w-full relative">
        {/* Connecting line */}
        <div className="absolute left-6 top-6 bottom-6 w-0.5 bg-border-medium/50 z-0 border-l border-dashed border-border-medium"></div>

        {nodes.map((node, i) => (
          <div key={node.label} className={`relative z-10 flex flex-wrap items-center justify-between py-3 ${node.isImportant ? 'my-2 bg-surface/50 p-3 rounded-xl border border-border-medium' : ''}`}>
            
            {/* The flow indicator icon */}
            <div className={`w-12 flex justify-center ${node.isDeduction ? 'text-text-muted' : 'text-brand-ink'}`}>
              {i === 0 ? (
                <div className="w-3 h-3 rounded-full bg-brand"></div>
              ) : i === nodes.length - 1 ? (
                <div className="w-3 h-3 rounded-full bg-ok"></div>
              ) : node.isImportant ? (
                <div className="w-2.5 h-2.5 rounded-full bg-brand"></div>
              ) : (
                <ArrowDown className="w-4 h-4" />
              )}
            </div>

            <div className="flex-1">
              <span className={`text-sm ${node.isImportant ? 'font-semibold text-text-primary' : 'text-text-secondary'}`}>
                {node.label}
              </span>
            </div>

            <div className="text-right flex items-center gap-3">
              <span className={`text-sm font-medium ${node.color} tracking-tight`}>
                {node.isDeduction && (node.amount || 0) > 0 ? '-' : ''}{formatAmt(node.amount)}
              </span>
              {node.pct != null && (
                <span className="text-xs text-text-muted w-10 text-right opacity-60">
                  ({node.pct}%)
                </span>
              )}
              {node.pct === null && <span className="w-10"></span>}
            </div>
          </div>
        ))}
      </div>
    </motion.div>
  );
}
