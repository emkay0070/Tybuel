'use client';

import * as DialogPrimitive from 'radix-ui';
import { X } from 'lucide-react';
import { cn } from '@/lib/utils';
import { Button } from '@/components/ui/button';

const Dialog = DialogPrimitive.Dialog.Dialog;
const DialogTrigger = DialogPrimitive.Dialog.Trigger;
const DialogClose = DialogPrimitive.Dialog.Close;
const DialogOverlayBase = DialogPrimitive.Dialog.Overlay;
const DialogContentBase = DialogPrimitive.Dialog.Content;
const DialogPortal = DialogPrimitive.Dialog.Portal;
const DialogTitleBase = DialogPrimitive.Dialog.Title;
const DialogDescriptionBase = DialogPrimitive.Dialog.Description;

function DialogOverlay({ className, ...props }: React.ComponentPropsWithoutRef<typeof DialogOverlayBase>) {
  return (
    <DialogOverlayBase
      className={cn(
        'fixed inset-0 z-50 spatial-overlay',
        'data-[state=open]:animate-in data-[state=closed]:animate-out data-[state=closed]:fade-out-0 data-[state=open]:fade-in-0',
        className,
      )}
      {...props}
    />
  );
}

function DialogContent({
  className,
  children,
  showClose = true,
  ...props
}: React.ComponentPropsWithoutRef<typeof DialogContentBase> & { showClose?: boolean }) {
  return (
    <DialogPortal>
      <DialogOverlay />
      <DialogContentBase
        className={cn(
          'fixed left-1/2 top-1/2 z-50 w-[calc(100%-1.5rem)] sm:w-full max-w-lg max-h-[88dvh] overflow-y-auto -translate-x-1/2 -translate-y-1/2',
          'spatial-dialog rounded-[26px] p-0',
          'data-[state=open]:animate-in data-[state=closed]:animate-out data-[state=closed]:fade-out-0 data-[state=open]:fade-in-0',
          'data-[state=closed]:zoom-out-95 data-[state=open]:zoom-in-95',
          className,
        )}
        {...props}
      >
        {children}
        {showClose && (
          <DialogClose
            className="absolute right-4 top-4 rounded-full p-1.5 text-ink-soft transition-colors hover:bg-[var(--spatial-surface-hover)] hover:text-ink focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--focus)]"
            aria-label="Close"
          >
            <X className="h-4 w-4" />
          </DialogClose>
        )}
      </DialogContentBase>
    </DialogPortal>
  );
}

function DialogHeader({ className, ...props }: React.HTMLAttributes<HTMLDivElement>) {
  return <div className={cn('space-y-1 border-b border-[var(--spatial-divider)] p-5 text-left', className)} {...props} />;
}

function DialogBody({ className, ...props }: React.HTMLAttributes<HTMLDivElement>) {
  return <div className={cn('p-5', className)} {...props} />;
}

function DialogFooter({ className, ...props }: React.HTMLAttributes<HTMLDivElement>) {
  return (
    <div
      className={cn('flex flex-col-reverse gap-2 border-t border-[var(--spatial-divider)] p-5 sm:flex-row sm:justify-end', className)}
      {...props}
    />
  );
}

function DialogTitle({ className, ...props }: React.ComponentPropsWithoutRef<typeof DialogTitleBase>) {
  return <DialogTitleBase className={cn('text-lg font-semibold tracking-tight text-ink', className)} {...props} />;
}

function DialogDescription({
  className,
  ...props
}: React.ComponentPropsWithoutRef<typeof DialogDescriptionBase>) {
  return <DialogDescriptionBase className={cn('text-sm text-ink-soft', className)} {...props} />;
}

export interface ConfirmDialogProps {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  title: string;
  description?: React.ReactNode;
  confirmLabel?: string;
  cancelLabel?: string;
  /** Renders the confirm button in the danger style */
  destructive?: boolean;
  loading?: boolean;
  onConfirm: () => void | Promise<void>;
}

/**
 * Confirmation dialog built on the accessible Dialog primitive.
 * Used for destructive actions such as deleting a media asset.
 */
export function ConfirmDialog({
  open,
  onOpenChange,
  title,
  description,
  confirmLabel = 'Confirm',
  cancelLabel = 'Cancel',
  destructive = false,
  loading = false,
  onConfirm,
}: ConfirmDialogProps) {
  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent showClose={false} className="max-w-md">
        <DialogHeader>
          <DialogTitle>{title}</DialogTitle>
          {description && <DialogDescription>{description}</DialogDescription>}
        </DialogHeader>
        <DialogFooter>
          <Button variant="secondary" size="sm" onClick={() => onOpenChange(false)} disabled={loading}>
            {cancelLabel}
          </Button>
          <Button
            variant={destructive ? 'danger' : 'primary'}
            size="sm"
            className={destructive ? '' : 'spatial-cta'}
            onClick={() => void onConfirm()}
            disabled={loading}
          >
            {loading ? 'Working…' : confirmLabel}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

export {
  Dialog,
  DialogTrigger,
  DialogClose,
  DialogOverlay,
  DialogContent,
  DialogHeader,
  DialogBody,
  DialogFooter,
  DialogTitle,
  DialogDescription,
};
