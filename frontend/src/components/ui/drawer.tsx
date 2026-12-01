'use client';

import * as DialogPrimitive from 'radix-ui';
import { X } from 'lucide-react';
import { cn } from '@/lib/utils';

const Drawer = DialogPrimitive.Dialog.Dialog;
const DrawerTrigger = DialogPrimitive.Dialog.Trigger;
const DrawerClose = DialogPrimitive.Dialog.Close;
const DrawerPortal = DialogPrimitive.Dialog.Portal;
const DrawerOverlayBase = DialogPrimitive.Dialog.Overlay;
const DrawerContentBase = DialogPrimitive.Dialog.Content;
const DrawerTitleBase = DialogPrimitive.Dialog.Title;
const DrawerDescriptionBase = DialogPrimitive.Dialog.Description;

type DrawerSide = 'right' | 'left' | 'bottom';

const SIDE_STYLES: Record<DrawerSide, string> = {
  right:
    'inset-y-0 right-0 h-full w-full max-w-md border-l border-edge data-[state=open]:slide-in-from-right data-[state=closed]:slide-out-to-right',
  left:
    'inset-y-0 left-0 h-full w-full max-w-md border-r border-edge data-[state=open]:slide-in-from-left data-[state=closed]:slide-out-to-left',
  bottom:
    'inset-x-0 bottom-0 max-h-[85vh] w-full rounded-t-3xl border-t border-edge data-[state=open]:slide-in-from-bottom data-[state=closed]:slide-out-to-bottom',
};

function DrawerOverlay({
  className,
  ...props
}: React.ComponentPropsWithoutRef<typeof DrawerOverlayBase>) {
  return (
    <DrawerOverlayBase
      className={cn(
        'fixed inset-0 z-50 bg-[var(--overlay)] backdrop-blur-sm',
        'data-[state=open]:animate-in data-[state=closed]:animate-out data-[state=closed]:fade-out-0 data-[state=open]:fade-in-0',
        className,
      )}
      {...props}
    />
  );
}

function DrawerContent({
  side = 'right',
  showClose = true,
  className,
  children,
  ...props
}: React.ComponentPropsWithoutRef<typeof DrawerContentBase> & {
  side?: DrawerSide;
  showClose?: boolean;
}) {
  return (
    <DrawerPortal>
      <DrawerOverlay />
      <DrawerContentBase
        className={cn(
          'fixed z-50 flex flex-col bg-panel text-ink shadow-2xl outline-none',
          'data-[state=open]:animate-in data-[state=closed]:animate-out data-[state=open]:duration-300 data-[state=closed]:duration-200',
          SIDE_STYLES[side],
          className,
        )}
        {...props}
      >
        {children}
        {showClose && (
          <DrawerClose
            aria-label="Close panel"
            className="absolute right-4 top-4 rounded-full p-1.5 text-ink-soft transition-colors hover:bg-panel-2 hover:text-ink focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--focus)]"
          >
            <X className="h-4 w-4" />
          </DrawerClose>
        )}
      </DrawerContentBase>
    </DrawerPortal>
  );
}

function DrawerHeader({ className, ...props }: React.HTMLAttributes<HTMLDivElement>) {
  return (
    <div
      className={cn('space-y-1.5 border-b border-edge-soft p-5 pr-12 text-left', className)}
      {...props}
    />
  );
}

function DrawerBody({ className, ...props }: React.HTMLAttributes<HTMLDivElement>) {
  return <div className={cn('flex-1 overflow-y-auto p-5 custom-scrollbar', className)} {...props} />;
}

function DrawerFooter({ className, ...props }: React.HTMLAttributes<HTMLDivElement>) {
  return (
    <div
      className={cn(
        'flex flex-col-reverse gap-2 border-t border-edge-soft p-5 sm:flex-row sm:justify-end',
        className,
      )}
      {...props}
    />
  );
}

function DrawerTitle({
  className,
  ...props
}: React.ComponentPropsWithoutRef<typeof DrawerTitleBase>) {
  return <DrawerTitleBase className={cn('font-display text-lg font-bold text-ink', className)} {...props} />;
}

function DrawerDescription({
  className,
  ...props
}: React.ComponentPropsWithoutRef<typeof DrawerDescriptionBase>) {
  return <DrawerDescriptionBase className={cn('text-sm text-ink-soft', className)} {...props} />;
}

export {
  Drawer,
  DrawerTrigger,
  DrawerClose,
  DrawerOverlay,
  DrawerContent,
  DrawerHeader,
  DrawerBody,
  DrawerFooter,
  DrawerTitle,
  DrawerDescription,
};
