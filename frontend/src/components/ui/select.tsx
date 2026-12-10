'use client';

import * as SelectPrimitive from 'radix-ui';
import { ChevronDown, Check } from 'lucide-react';
import { cn } from '@/lib/utils';

const Select = SelectPrimitive.Select.Select;
const SelectGroup = SelectPrimitive.Select.Group;
const SelectValue = SelectPrimitive.Select.Value;
const SelectTriggerBase = SelectPrimitive.Select.Trigger;
const SelectContentBase = SelectPrimitive.Select.Content;
const SelectItemBase = SelectPrimitive.Select.Item;
const SelectItemText = SelectPrimitive.Select.ItemText;
const SelectLabelBase = SelectPrimitive.Select.Label;
const SelectPortal = SelectPrimitive.Select.Portal;
const SelectViewport = SelectPrimitive.Select.Viewport;
const SelectIcon = SelectPrimitive.Select.Icon;
const SelectIndicator = SelectPrimitive.Select.ItemIndicator;

function SelectTrigger({
  className,
  children,
  ...props
}: React.ComponentPropsWithoutRef<typeof SelectTriggerBase>) {
  return (
    <SelectTriggerBase
      className={cn(
        'flex h-11 w-full items-center justify-between gap-2 rounded-xl border border-field-border bg-field px-3.5 py-2.5 shadow-sm',
        'text-sm text-ink placeholder:text-ink-mute transition-colors outline-none hover:border-field-border-hover',
        'focus:border-[var(--focus)] focus:ring-2 focus:ring-[var(--focus)]/20',
        'disabled:opacity-50 data-[placeholder]:text-ink-mute',
        className,
      )}
      {...props}
    >
      {children}
      <SelectIcon asChild>
        <ChevronDown className="h-4 w-4 shrink-0 text-ink-soft" aria-hidden />
      </SelectIcon>
    </SelectTriggerBase>
  );
}

function SelectContent({
  className,
  children,
  position = 'popper',
  ...props
}: React.ComponentPropsWithoutRef<typeof SelectContentBase>) {
  return (
    <SelectPortal>
      <SelectContentBase
        position={position}
        className={cn(
          'relative z-50 max-h-72 min-w-[8rem] overflow-hidden rounded-xl border border-edge bg-panel shadow-2xl',
          'data-[state=open]:animate-in data-[state=closed]:animate-out data-[state=closed]:fade-out-0 data-[state=open]:fade-in-0',
          'data-[state=closed]:zoom-out-95 data-[state=open]:zoom-in-95',
          position === 'popper' && 'data-[side=bottom]:translate-y-1',
          className,
        )}
        {...props}
      >
        <SelectViewport className="p-1">{children}</SelectViewport>
      </SelectContentBase>
    </SelectPortal>
  );
}

function SelectItem({
  className,
  children,
  ...props
}: React.ComponentPropsWithoutRef<typeof SelectItemBase>) {
  return (
    <SelectItemBase
      className={cn(
        'relative flex w-full cursor-pointer select-none items-center rounded-lg py-2 pl-8 pr-2.5 text-sm text-ink outline-none',
        'transition-colors data-[highlighted]:bg-panel-2 data-[highlighted]:text-ink',
        'data-[disabled]:pointer-events-none data-[disabled]:opacity-50',
        className,
      )}
      {...props}
    >
      <span className="absolute left-2 flex h-3.5 w-3.5 items-center justify-center">
        <SelectIndicator>
          <Check className="h-4 w-4 text-brand" aria-hidden />
        </SelectIndicator>
      </span>
      <SelectItemText>{children}</SelectItemText>
    </SelectItemBase>
  );
}

function SelectLabel({
  className,
  ...props
}: React.ComponentPropsWithoutRef<typeof SelectLabelBase>) {
  return (
    <SelectLabelBase
      className={cn('px-2.5 py-1.5 text-xs font-semibold uppercase tracking-wide text-ink-mute', className)}
      {...props}
    />
  );
}

export { Select, SelectGroup, SelectValue, SelectTrigger, SelectContent, SelectItem, SelectItemText, SelectLabel };
