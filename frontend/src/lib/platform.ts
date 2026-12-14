import {
  Activity,
  Building2,
  CreditCard,
  Database,
  FileCheck2,
  GitCompareArrows,
  LayoutDashboard,
  Layers,
  ReceiptText,
  Settings,
  ShieldCheck,
  UserCheck,
  Users,
  Wallet,
  type LucideIcon,
} from 'lucide-react';

export interface PlatformCapabilities {
  role: string;
  can_view_invoices: boolean;
  can_verify_reject: boolean;
  can_manage_payment_methods: boolean;
  can_view_method_details?: boolean;
  can_view_seeders?: boolean;
  can_execute_seeders?: boolean;
  can_manage_schedule_migration?: boolean;
  /** PO-3: ecosystem directories (Organizations / Specialists / Customers) read */
  can_view_ecosystem?: boolean;
  /** PO-3: safe ecosystem lifecycle mutations (Organization status, Specialist verification/account) */
  can_manage_ecosystem?: boolean;
  /** PO-3: commercial package catalogue read */
  can_view_plans?: boolean;
  /** PO-3: commercial package catalogue mutation */
  can_manage_plans?: boolean;
  /** PO-3: unified subscription visibility across both billing domains */
  can_view_subscriptions?: boolean;
  /** PO-4: Platform Overview governance summary */
  can_view_overview?: boolean;
  /** PO-4: reconciliation queue visibility (mirrors invoices baseline) */
  can_view_reconciliation?: boolean;
  /** PO-4: centralised administrative audit visibility (read-only) */
  can_view_audit_logs?: boolean;
  /** PO-4: administrator directory + effective permissions */
  can_view_administrators?: boolean;
  /** PO-4: appointment / role / permission / access management (Owner-only) */
  can_manage_administrators?: boolean;
  /** PO-4: approved system operation registry (read) */
  can_view_system_operations?: boolean;
  /** PO-4: approved system operation execution (environment-restricted) */
  can_execute_system_operations?: boolean;
  /** PO-4: platform settings (read) */
  can_view_settings?: boolean;
  /** PO-4: allowlisted application settings mutation */
  can_manage_settings?: boolean;
}

export const PLATFORM_ROUTES = {
  overview: '/platform',
  organizations: '/platform/organizations',
  specialists: '/platform/specialists',
  customers: '/platform/customers',
  plans: '/platform/plans',
  subscriptions: '/platform/subscriptions',
  payments: '/platform/payments',
  invoices: '/platform/invoices',
  collectionAccounts: '/platform/collection-accounts',
  reconciliation: '/platform/reconciliation',
  administrators: '/platform/administrators',
  seeders: '/platform/system',
  auditLogs: '/platform/audit-logs',
  settings: '/platform/settings',
} as const;

export interface PlatformNavItem {
  id: string;
  label: string;
  href: string;
  icon: LucideIcon;
  section: 'PLATFORM' | 'COMMERCIAL' | 'GOVERNANCE';
  implemented: boolean;
  futureBadge?: string;
  exact?: boolean;
  isVisible: (caps: PlatformCapabilities) => boolean;
}

const isExecutiveRole = (role: string) =>
  role === 'platform_owner' || role === 'platform_super_admin';

export const PLATFORM_NAV_ITEMS: PlatformNavItem[] = [
  // PLATFORM
  {
    id: 'overview',
    label: 'Overview',
    href: PLATFORM_ROUTES.overview,
    icon: LayoutDashboard,
    section: 'PLATFORM',
    implemented: true,
    exact: true,
    isVisible: () => true,
  },
  {
    id: 'organizations',
    label: 'Organizations',
    href: PLATFORM_ROUTES.organizations,
    icon: Building2,
    section: 'PLATFORM',
    implemented: true,
    isVisible: (caps) => !!caps.can_view_ecosystem,
  },
  {
    id: 'specialists',
    label: 'Independent Specialists',
    href: PLATFORM_ROUTES.specialists,
    icon: UserCheck,
    section: 'PLATFORM',
    implemented: true,
    isVisible: (caps) => !!caps.can_view_ecosystem,
  },
  {
    id: 'customers',
    label: 'Customers',
    href: PLATFORM_ROUTES.customers,
    icon: Users,
    section: 'PLATFORM',
    implemented: true,
    isVisible: (caps) => !!caps.can_view_ecosystem,
  },

  // COMMERCIAL
  {
    id: 'plans',
    label: 'Plans & Packages',
    href: PLATFORM_ROUTES.plans,
    icon: Layers,
    section: 'COMMERCIAL',
    implemented: true,
    isVisible: (caps) => !!caps.can_view_plans,
  },
  {
    id: 'subscriptions',
    label: 'Subscriptions',
    href: PLATFORM_ROUTES.subscriptions,
    icon: CreditCard,
    section: 'COMMERCIAL',
    implemented: true,
    isVisible: (caps) => !!caps.can_view_subscriptions,
  },
  {
    id: 'payments',
    label: 'Payments & Revenue',
    href: PLATFORM_ROUTES.payments,
    icon: FileCheck2,
    section: 'COMMERCIAL',
    implemented: true,
    isVisible: (caps) => caps.can_view_invoices,
  },
  {
    id: 'invoices',
    label: 'Invoices',
    href: PLATFORM_ROUTES.invoices,
    icon: ReceiptText,
    section: 'COMMERCIAL',
    implemented: true,
    isVisible: (caps) => caps.can_view_invoices,
  },
  {
    id: 'collection-accounts',
    label: 'Collection Accounts',
    href: PLATFORM_ROUTES.collectionAccounts,
    icon: Wallet,
    section: 'COMMERCIAL',
    implemented: true,
    isVisible: (caps) => caps.can_view_invoices || caps.can_manage_payment_methods,
  },
  {
    id: 'reconciliation',
    label: 'Reconciliation',
    href: PLATFORM_ROUTES.reconciliation,
    icon: GitCompareArrows,
    section: 'COMMERCIAL',
    implemented: true,
    isVisible: (caps) => !!caps.can_view_reconciliation || caps.can_view_invoices,
  },

  // GOVERNANCE
  {
    id: 'administrators',
    label: 'Administrators & Permissions',
    href: PLATFORM_ROUTES.administrators,
    icon: ShieldCheck,
    section: 'GOVERNANCE',
    implemented: true,
    isVisible: (caps) => !!caps.can_view_administrators || isExecutiveRole(caps.role),
  },
  {
    id: 'seeders',
    label: 'System & Operations',
    href: PLATFORM_ROUTES.seeders,
    icon: Database,
    section: 'GOVERNANCE',
    implemented: true,
    isVisible: (caps) =>
      !!caps.can_view_system_operations ||
      !!caps.can_view_seeders ||
      isExecutiveRole(caps.role),
  },
  {
    id: 'audit-logs',
    label: 'Audit Logs',
    href: PLATFORM_ROUTES.auditLogs,
    icon: Activity,
    section: 'GOVERNANCE',
    implemented: true,
    isVisible: (caps) =>
      !!caps.can_view_audit_logs || caps.can_view_invoices || isExecutiveRole(caps.role),
  },
  {
    id: 'settings',
    label: 'Platform Settings',
    href: PLATFORM_ROUTES.settings,
    icon: Settings,
    section: 'GOVERNANCE',
    implemented: true,
    isVisible: (caps) => !!caps.can_view_settings || isExecutiveRole(caps.role),
  },
];

export const PLATFORM_NAV_SECTIONS: Array<'PLATFORM' | 'COMMERCIAL' | 'GOVERNANCE'> = [
  'PLATFORM',
  'COMMERCIAL',
  'GOVERNANCE',
];

export function formatPlatformRoleLabel(role: string | null | undefined): string {
  switch (role) {
    case 'platform_owner':
      return 'Platform Owner';
    case 'platform_super_admin':
      return 'Super Admin';
    case 'developer':
      return 'Platform Developer';
    case 'support':
      return 'Platform Support';
    default:
      return 'Platform Admin';
  }
}

export function getPlatformBreadcrumbs(pathname: string): Array<{ label: string; href?: string }> {
  const crumbs: Array<{ label: string; href?: string }> = [
    { label: 'Platform', href: PLATFORM_ROUTES.overview },
  ];

  const matched = PLATFORM_NAV_ITEMS.find((item) =>
    item.exact ? pathname === item.href : pathname === item.href || pathname.startsWith(`${item.href}/`)
  );

  if (!matched || matched.href === PLATFORM_ROUTES.overview) {
    crumbs.push({ label: 'Overview' });
    return crumbs;
  }

  const sectionLabel =
    matched.section === 'COMMERCIAL'
      ? 'Commercial'
      : matched.section === 'GOVERNANCE'
        ? 'Governance'
        : 'Platform';

  crumbs.push({ label: sectionLabel });
  crumbs.push({ label: matched.label });
  return crumbs;
}
