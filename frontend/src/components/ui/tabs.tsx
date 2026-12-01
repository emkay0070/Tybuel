'use client';

import * as TabsPrimitive from 'radix-ui';
import { cn } from '@/lib/utils';

const Tabs = TabsPrimitive.Tabs.Tabs;
const TabsContent = TabsPrimitive.Tabs.Content;
const TabsListBase = TabsPrimitive.Tabs.List;
const TabsTriggerBase = TabsPrimitive.Tabs.Trigger;

function TabsList({
  className,
  ...props
}: React.ComponentPropsWithoutRef<typeof TabsListBase>) {
  return (
    <TabsListBase
      className={cn(
        'inline-flex h-10 items-center justify-center gap-1 rounded-xl bg-panel-2 p-1 text-ink-soft',
        className,
      )}
      {...props}
    />
  );
}

function TabsTrigger({
  className,
  ...props
}: React.ComponentPropsWithoutRef<typeof TabsTriggerBase>) {
  return (
    <TabsTriggerBase
      className={cn(
        'inline-flex items-center justify-center whitespace-nowrap rounded-lg px-3 py-1.5 text-sm font-medium',
        'transition-colors outline-none',
        'data-[state=active]:bg-panel data-[state=active]:text-ink data-[state=active]:shadow-sm',
        'data-[state=inactive]:hover:text-ink',
        'focus-visible:ring-2 focus-visible:ring-[var(--focus)]',
        className,
      )}
      {...props}
    />
  );
}

export { Tabs, TabsList, TabsTrigger, TabsContent };
