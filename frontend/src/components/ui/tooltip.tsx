'use client';

import * as TooltipPrimitive from 'radix-ui';
import { cn } from '@/lib/utils';

const TooltipProvider = TooltipPrimitive.Tooltip.Provider;
const Tooltip = TooltipPrimitive.Tooltip.Tooltip;
const TooltipTrigger = TooltipPrimitive.Tooltip.Trigger;
const TooltipPortal = TooltipPrimitive.Tooltip.Portal;
const TooltipContentBase = TooltipPrimitive.Tooltip.Content;

function TooltipContent({
  className,
  sideOffset = 6,
  ...props
}: React.ComponentPropsWithoutRef<typeof TooltipContentBase>) {
  return (
    <TooltipPortal>
      <TooltipContentBase
        sideOffset={sideOffset}
        className={cn(
          'z-50 overflow-hidden rounded-lg border border-edge bg-panel px-2.5 py-1.5 text-xs text-ink shadow-xl',
          'data-[state=delayed-open]:animate-in data-[state=delayed-open]:fade-in-0 data-[state=closed]:animate-out data-[state=closed]:fade-out-0',
          className,
        )}
        {...props}
      />
    </TooltipPortal>
  );
}

export { Tooltip, TooltipTrigger, TooltipContent, TooltipProvider };
