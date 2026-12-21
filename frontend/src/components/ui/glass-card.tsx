'use client';

import { motion } from 'framer-motion';
import { ReactNode } from 'react';

interface GlassCardProps {
  children: ReactNode;
  elevation?: 0 | 1 | 2 | 3 | 4;
  hoverable?: boolean;
  className?: string;
  onClick?: () => void;
}

const elevationStyles = {
  0: 'shadow-none',
  1: 'shadow-lg',
  2: 'shadow-xl',
  3: 'shadow-2xl',
  4: 'shadow-[0_32px_64px_rgba(5,2,12,0.55)]',
};

/**
 * Theme-aware frosted glass surface container for TYBUEL panels and cards.
 */
export function GlassCard({
  children,
  elevation = 1,
  hoverable = false,
  className = '',
  onClick,
}: GlassCardProps) {
  return (
    <motion.div
      initial={{ opacity: 0, y: 20 }}
      animate={{ opacity: 1, y: 0 }}
      transition={{
        type: 'spring',
        stiffness: 100,
        damping: 25,
      }}
      whileHover={
        hoverable
          ? {
              scale: 1.01,
              transition: { type: 'spring', stiffness: 300, damping: 25 },
            }
          : {}
      }
      onClick={onClick}
      className={`
        fluid-frost border rounded-2xl transition-colors duration-300
        ${elevationStyles[elevation]}
        ${hoverable ? 'cursor-pointer hover:border-brand/40 hover:bg-panel-2/70 hover:shadow-[var(--optical-edge),var(--optical-lift-2)]' : ''}
        ${className}
      `}
    >
      {children}
    </motion.div>
  );
}
