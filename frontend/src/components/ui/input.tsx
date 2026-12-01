import React from 'react';

interface InputProps extends React.InputHTMLAttributes<HTMLInputElement> {
  label?: string;
  error?: string;
  icon?: React.ReactNode;
}

export const Input = React.forwardRef<HTMLInputElement, InputProps>(
  ({ label, error, icon, className = '', ...props }, ref) => {
    return (
      <div className="space-y-2">
        {label && (
          <label className="block text-ink text-sm font-medium">
            {label}
          </label>
        )}
        <div className="relative">
          {icon && (
            <div className="absolute left-3 top-1/2 transform -translate-y-1/2 text-ink-soft">
              {icon}
            </div>
          )}
          <input
            ref={ref}
            className={`w-full py-3 bg-field border border-field-border hover:border-field-border-hover rounded-xl text-ink placeholder:text-ink-mute outline-none focus:border-[var(--focus)] focus:ring-2 focus:ring-[var(--focus)]/20 transition-colors text-[16px] shadow-sm ${icon ? 'pl-10 pr-4' : 'px-4'} ${error ? 'border-bad' : ''} ${className}`}
            {...props}
          />
        </div>
        {error && (
          <p className="text-bad text-sm">{error}</p>
        )}
      </div>
    );
  }
);

Input.displayName = 'Input';
