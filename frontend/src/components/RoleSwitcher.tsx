'use client';

import { useState } from 'react';
import { useRouter } from 'next/navigation';
import { useRole } from '@/contexts/RoleContext';
import { useCategory } from '@/contexts/CategoryContext';
import Link from 'next/link';
import { Settings, ChevronDown, Building2, MapPin, User, ShieldCheck, Check, ArrowUpRight } from 'lucide-react';
import { ORGANIZATION_CONSOLE_ROUTE } from '@/lib/organization';

export default function RoleSwitcher() {
  const router = useRouter();
  const { 
    role, setRole, 
    activeProvider,
    setActiveLocation,
    locationId,
    user,
    activeOrganization,
    adaptiveWorkspace,
  } = useRole();
  const { terminology } = useCategory();
  const [isOpen, setIsOpen] = useState(false);

  const providerRoles = [
    { value: 'owner', label: `${terminology.business} Owner` },
    { value: 'manager', label: 'Manager' },
    { value: 'employee', label: 'Employee' },
    { value: 'receptionist', label: 'Receptionist' },
  ] as const;

  const handleLocationChange = (location: any) => {
    setActiveLocation(location);
    setIsOpen(false);
  };

  const handleProviderSwitch = (slug: string) => {
    setIsOpen(false);
    router.push(`/${slug}/dashboard`);
  };

  const handleRoleChange = (newRole: typeof providerRoles[number]['value']) => {
    setRole(newRole);
    setIsOpen(false);
  };

  const handleProviderWide = () => {
    setActiveLocation(null);
    setIsOpen(false);
  };

  const currentRoleLabel = providerRoles.find(r => r.value === role)?.label || 'Owner';
  const locations = activeProvider?.locations || [];
  const userProviders: any[] = user?.providers || [];

  return (
    <div className="relative">
      <button
        onClick={() => setIsOpen(!isOpen)}
        className="flex items-center gap-2 px-3.5 py-2 min-h-[40px] bg-panel-2 border border-edge rounded-xl text-ink hover:border-edge-strong transition-all w-full cursor-pointer"
      >
        <Settings className="w-4 h-4 text-brand-ink shrink-0" />
        <span className="text-sm font-medium truncate">{currentRoleLabel}</span>
        <ChevronDown className={`w-4 h-4 text-ink-soft ml-auto transition-transform ${isOpen ? 'rotate-180' : ''}`} />
      </button>

      {isOpen && (
        <>
          <div
            className="fixed inset-0 z-10"
            onClick={() => setIsOpen(false)}
          />
          <div className="absolute left-0 top-full mt-2 w-[min(18rem,calc(100vw-2rem))] bg-panel border border-edge rounded-xl shadow-2xl z-20 overflow-hidden max-h-[80dvh] overflow-y-auto">
            {/* Organization Section — shown only when multi-provider org admin or multi-org */}
            {adaptiveWorkspace.showOrganizationSwitcher && activeOrganization && (
              <div className="p-3 border-b border-edge-soft bg-panel-2/40">
                <div className="flex items-center justify-between gap-2">
                  <div className="flex items-center gap-2 min-w-0">
                    <ShieldCheck className="w-4 h-4 text-ok shrink-0" />
                    <div className="min-w-0">
                      <p className="text-[10px] uppercase font-semibold text-ink-mute tracking-wider">Organization</p>
                      <p className="text-xs font-medium text-ink truncate">{activeOrganization.name || 'Commercial Org'}</p>
                    </div>
                  </div>
                  {adaptiveWorkspace.showOrganizationConsoleNav && (
                    <Link
                      href={ORGANIZATION_CONSOLE_ROUTE}
                      onClick={() => setIsOpen(false)}
                      className="inline-flex items-center gap-1 px-2 py-1 rounded-lg bg-brand/15 text-brand-ink text-[11px] font-medium hover:bg-brand/20 transition-colors shrink-0"
                    >
                      Console
                      <ArrowUpRight className="w-3 h-3" />
                    </Link>
                  )}
                </div>
              </div>
            )}

            {/* Provider / Business Switcher Section — shown only when user has multiple businesses */}
            {adaptiveWorkspace.showBusinessSwitcher && (
              <div className="p-3 border-b border-edge-soft">
                <div className="flex items-center justify-between mb-2">
                  <div className="flex items-center gap-2">
                    <Building2 className="w-4 h-4 text-brand-ink" />
                    <span className="text-xs font-semibold uppercase tracking-wider text-ink-soft">Business</span>
                  </div>
                  <span className="text-[10px] text-brand-ink font-medium">{userProviders.length} available</span>
                </div>

                <div className="space-y-1">
                  {userProviders.map((p: any) => {
                    const isCurrent = activeProvider?.id === p.id;
                    return (
                      <button
                        key={p.id}
                        onClick={() => handleProviderSwitch(p.slug)}
                        className={`w-full flex items-center justify-between px-3 py-2 rounded-lg text-sm transition-all ${
                          isCurrent
                            ? 'bg-brand/15 text-brand-ink font-medium'
                            : 'text-ink hover:bg-panel-2'
                        }`}
                      >
                        <span className="truncate">{p.name || p.display_name}</span>
                        {isCurrent && <Check className="w-3.5 h-3.5 text-brand-ink shrink-0 ml-2" />}
                      </button>
                    );
                  })}
                </div>
              </div>
            )}

            {/* Location Section — shown only when active business has multiple locations */}
            {adaptiveWorkspace.showLocationSwitcher && (
              <div className="p-3 border-b border-edge-soft">
                <div className="flex items-center gap-2 mb-2">
                  <MapPin className="w-4 h-4 text-brand-ink" />
                  <span className="text-xs font-semibold uppercase tracking-wider text-ink-soft">Location</span>
                </div>
                <div className="space-y-1">
                  <button
                    onClick={handleProviderWide}
                    className={`w-full text-left px-3 py-2 rounded-lg text-sm transition-all ${
                      !locationId
                        ? 'bg-brand/15 text-brand-ink font-medium'
                        : 'text-ink hover:bg-panel-2'
                    }`}
                  >
                    All Locations (Provider-wide)
                  </button>
                  {locations.map((loc: any) => (
                    <button
                      key={loc.id}
                      onClick={() => handleLocationChange(loc)}
                      className={`w-full text-left px-3 py-2 rounded-lg text-sm transition-all ${
                        locationId === loc.id
                          ? 'bg-brand/15 text-brand-ink font-medium'
                          : 'text-ink hover:bg-panel-2'
                      }`}
                    >
                      {loc.name}
                    </button>
                  ))}
                </div>
              </div>
            )}

            {/* Role Section */}
            <div className="p-3">
              <div className="flex items-center gap-2 mb-2">
                <User className="w-4 h-4 text-brand-ink" />
                <span className="text-xs font-semibold uppercase tracking-wider text-ink-soft">Role</span>
              </div>
              <div className="space-y-1">
                {providerRoles.map((r) => (
                  <button
                    key={r.value}
                    onClick={() => handleRoleChange(r.value)}
                    className={`w-full text-left px-3 py-2 rounded-lg text-sm transition-all ${
                      role === r.value
                        ? 'bg-brand/15 text-brand-ink font-medium'
                        : 'text-ink hover:bg-panel-2'
                    }`}
                  >
                    {r.label}
                  </button>
                ))}
              </div>
            </div>
          </div>
        </>
      )}
    </div>
  );
}
