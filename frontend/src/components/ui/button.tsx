'use client';

import React from 'react';
import { motion, HTMLMotionProps } from 'framer-motion';

type ButtonVariant = 'primary' | 'secondary' | 'ghost' | 'danger';
type ButtonSize = 'xs' | 'sm' | 'md' | 'lg' | 'icon';

// Build on HTMLMotionProps so we never have React vs Framer type conflicts
interface ButtonProps extends Omit<HTMLMotionProps<'button'>, 'children'> {
  variant?: ButtonVariant;
  size?: ButtonSize;
  children: React.ReactNode;
}

export const Button = React.forwardRef<HTMLButtonElement, ButtonProps>(
  ({ variant = 'primary', size = 'md', className = '', children, ...props }, ref) => {
    const baseStyles = 'font-semibold transition-colors disabled:opacity-50 inline-flex items-center justify-center gap-2 whitespace-nowrap cursor-pointer';
    
    const variantStyles: Record<ButtonVariant, string> = {
      primary: 'bg-brand-gradient text-on-brand shadow-sm hover:brightness-110',
      secondary: 'bg-panel border border-edge text-ink hover:bg-panel-2 shadow-sm',
      ghost: 'bg-transparent text-ink-soft hover:text-ink hover:bg-panel-2',
      danger: 'bg-bad text-on-brand shadow-sm hover:brightness-110',
    };
    
    const sizeStyles: Record<ButtonSize, string> = {
      xs: 'px-3 py-1.5 rounded-lg text-xs min-h-[32px]',
      sm: 'px-3.5 py-2 rounded-xl text-xs sm:text-sm min-h-[36px]',
      md: 'px-4 sm:px-5 py-2.5 rounded-xl text-sm min-h-[40px]',
      lg: 'px-6 py-3 rounded-2xl text-base min-h-[48px]',
      icon: 'w-9 h-9 rounded-xl p-0 shrink-0',
    };
    
    return (
      <motion.button
        ref={ref}
        whileHover={!props.disabled ? { scale: 1.02 } : {}}
        whileTap={!props.disabled ? { scale: 0.97 } : {}}
        className={`${baseStyles} ${variantStyles[variant]} ${sizeStyles[size]} ${className}`}
        {...props}
      >
        {children}
      </motion.button>
    );
  }
);

Button.displayName = 'Button';
