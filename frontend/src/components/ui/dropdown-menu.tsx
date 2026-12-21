'use client';

import * as DropdownMenuPrimitive from 'radix-ui';
import { cn } from '@/lib/utils';

const DropdownMenu = DropdownMenuPrimitive.DropdownMenu.DropdownMenu;
const DropdownMenuTrigger = DropdownMenuPrimitive.DropdownMenu.Trigger;
const DropdownMenuPortal = DropdownMenuPrimitive.DropdownMenu.Portal;
const DropdownMenuContentBase = DropdownMenuPrimitive.DropdownMenu.Content;
const DropdownMenuItemBase = DropdownMenuPrimitive.DropdownMenu.Item;
const DropdownMenuSeparatorBase = DropdownMenuPrimitive.DropdownMenu.Separator;
const DropdownMenuLabelBase = DropdownMenuPrimitive.DropdownMenu.Label;

function DropdownMenuContent({
  className,
  sideOffset = 6,
  align = 'end',
  ...props
}: React.ComponentPropsWithoutRef<typeof DropdownMenuContentBase>) {
  return (
    <DropdownMenuPortal>
      <DropdownMenuContentBase
        sideOffset={sideOffset}
        align={align}
        className={cn(
          'relative z-50 min-w-[10rem] overflow-hidden rounded-xl optical-popover optical-refract fluid-overlay border p-1',
          'data-[state=open]:animate-in data-[state=closed]:animate-out data-[state=closed]:fade-out-0 data-[state=open]:fade-in-0',
          'data-[state=closed]:zoom-out-95 data-[state=open]:zoom-in-95 data-[side=bottom]:slide-in-from-top-2',
          className,
        )}
        {...props}
      />
    </DropdownMenuPortal>
  );
}

function DropdownMenuItem({
  className,
  destructive,
  ...props
}: React.ComponentPropsWithoutRef<typeof DropdownMenuItemBase> & { destructive?: boolean }) {
  return (
    <DropdownMenuItemBase
      className={cn(
        'relative flex cursor-pointer select-none items-center gap-2 rounded-lg px-2.5 py-2 text-sm text-ink outline-none',
        'transition-colors data-[highlighted]:bg-panel-2 data-[highlighted]:text-ink',
        'data-[disabled]:pointer-events-none data-[disabled]:opacity-50',
        destructive && 'text-bad data-[highlighted]:bg-bad/10 data-[highlighted]:text-bad',
        className,
      )}
      {...props}
    />
  );
}

function DropdownMenuSeparator({
  className,
  ...props
}: React.ComponentPropsWithoutRef<typeof DropdownMenuSeparatorBase>) {
  return <DropdownMenuSeparatorBase className={cn('-mx-1 my-1 h-px bg-edge-soft', className)} {...props} />;
}

function DropdownMenuLabel({
  className,
  ...props
}: React.ComponentPropsWithoutRef<typeof DropdownMenuLabelBase>) {
  return (
    <DropdownMenuLabelBase
      className={cn('px-2.5 py-1.5 text-xs font-semibold uppercase tracking-wide text-ink-mute', className)}
      {...props}
    />
  );
}

export {
  DropdownMenu,
  DropdownMenuTrigger,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuSeparator,
  DropdownMenuLabel,
};
