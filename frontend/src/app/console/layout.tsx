import { RoleProvider } from '@/contexts/RoleContext';
import ConsoleShell from '@/components/console/ConsoleShell';

/**
 * Organization Console layout.
 *
 * Deliberately separate from the Provider Workspace shell: the Console governs
 * the Organization while a Provider Workspace governs a single business. It
 * supplies its own RoleProvider (the Console sits outside the `(business)`
 * route group) so Organization context is resolved for the guard.
 */
export default function ConsoleLayout({ children }: { children: React.ReactNode }) {
  return (
    <RoleProvider>
      <ConsoleShell>{children}</ConsoleShell>
    </RoleProvider>
  );
}
