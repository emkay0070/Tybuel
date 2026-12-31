'use client';

import { useEffect, useState } from 'react';
import { useMutation, useQuery } from '@tanstack/react-query';
import { Bell, BriefcaseBusiness, CircleUserRound, LockKeyhole, Palette, ShieldCheck, Upload, UserRound, Sun, Moon, Monitor, Check } from 'lucide-react';
import DashboardLayout from '@/components/DashboardLayout';
import { apiClient } from '@/lib/api-client';
import { useRole } from '@/contexts/RoleContext';
import { useTheme } from '@/contexts/ThemeContext';

type Material = 'adaptive' | 'quiet' | 'soft-atmosphere' | 'luminous-iris' | 'ocean-silk' | 'frosted-light' | 'titanium' | 'satin-bloom' | 'solid-indigo' | 'solid-teal';
type PersonalPreferences = { theme_mode: 'system' | 'light' | 'dark'; atmosphere: 'expressive' | 'quiet'; workspace_material: Material; reduced_motion: boolean };
type Notifications = { in_app_bookings: boolean; in_app_service_updates: boolean };
type Section = 'profile' | 'workspace' | 'notifications' | 'security' | 'workplace';

const defaults: PersonalPreferences = { theme_mode: 'system', atmosphere: 'expressive', workspace_material: 'adaptive', reduced_motion: false };
const defaultNotifications: Notifications = { in_app_bookings: true, in_app_service_updates: true };
const materials: { id: Material; label: string; description: string; className: string }[] = [
  { id: 'adaptive', label: 'Adaptive', description: 'Follows the current workspace and business context.', className: 'bg-panel-2' },
  { id: 'quiet', label: 'Quiet', description: 'A restrained surface with less ambient decoration.', className: 'bg-panel' },
  { id: 'soft-atmosphere', label: 'Soft Atmosphere', description: 'Lavender warmth with a gentle aura.', className: 'x-soft-atmosphere' },
  { id: 'luminous-iris', label: 'Luminous Iris', description: 'Expressive TYBUEL violet.', className: 'x-luminous-iris' },
  { id: 'ocean-silk', label: 'Ocean Silk', description: 'Calm depth in blue.', className: 'x-ocean-silk' },
  { id: 'frosted-light', label: 'Frosted Light', description: 'Cool, translucent light.', className: 'x-frosted-light' },
  { id: 'titanium', label: 'Titanium', description: 'A muted metallic neutral.', className: 'x-titanium' },
  { id: 'satin-bloom', label: 'Satin Bloom', description: 'Soft satin rose.', className: 'x-satin-bloom' },
  { id: 'solid-indigo', label: 'Solid Indigo', description: 'A confident indigo surface.', className: 'x-solid-indigo' },
  { id: 'solid-teal', label: 'Solid Teal', description: 'A grounded teal surface.', className: 'x-solid-teal' },
];

function requestMessage(error: unknown, fallback: string): string {
  const data = (error as { response?: { data?: { message?: string; errors?: Record<string, string[]> } } })?.response?.data;
  const validation = data?.errors ? Object.values(data.errors).flat()[0] : undefined;
  return validation ?? data?.message ?? fallback;
}

export default function PersonalSettingsPage() {
  const { user, role, activeProvider, activeLocation, isLoading, refreshUser } = useRole();
  const { setTheme } = useTheme();
  const [section, setSection] = useState<Section>('profile');
  const [profileChanges, setProfileChanges] = useState<Partial<{ name: string; phone: string }>>({});
  const [message, setMessage] = useState('');
  const [password, setPassword] = useState({ current_password: '', password: '', password_confirmation: '' });

  const query = useQuery({ queryKey: ['personal-settings'], queryFn: () => apiClient.getPersonalPreferences(), enabled: !isLoading && !!user });
  const accountQuery = useQuery({ queryKey: ['personal-account'], queryFn: () => apiClient.getMe(), enabled: !isLoading && !!user });
  const workplaceQuery = useQuery({ queryKey: ['personal-workplace-context'], queryFn: () => apiClient.getCurrentUser(), enabled: !isLoading && !!user });
  const account = workplaceQuery.data?.user ?? accountQuery.data ?? user;
  const workplaceAuthorities = workplaceQuery.data?.provider_authorities ?? [];
  const workplaces = (account?.providers ?? []).map((provider: any) => ({
    provider,
    authority: workplaceAuthorities.find((item: any) => String(item.provider_id) === String(provider.id)),
  }));
  const profile = { name: account?.name ?? '', email: account?.email ?? '', phone: account?.phone ?? '', ...profileChanges };
  const preferences: PersonalPreferences = { ...defaults, ...query.data?.preferences };
  const notificationQuery = useQuery({ queryKey: ['personal-notification-preferences'], queryFn: () => apiClient.getNotificationPreferences(), enabled: !isLoading && !!user });
  const notifications: Notifications = { ...defaultNotifications, ...notificationQuery.data?.preferences };
  useEffect(() => {
    if (preferences.theme_mode !== 'system') return;
    const media = window.matchMedia('(prefers-color-scheme: dark)');
    const apply = () => setTheme(media.matches ? 'noir' : 'light');
    apply();
    media.addEventListener('change', apply);
    return () => media.removeEventListener('change', apply);
  }, [preferences.theme_mode, setTheme]);

  const saveProfile = useMutation({
    mutationFn: () => apiClient.updateMe({ name: profile.name, phone: profile.phone }),
    onSuccess: async () => { await Promise.all([refreshUser(), accountQuery.refetch(), workplaceQuery.refetch()]); setMessage('Profile details saved.'); setTimeout(() => setMessage(''), 3200); },
  });
  const savePreferences = useMutation({
    mutationFn: (value: PersonalPreferences) => apiClient.updatePersonalPreferences(value),
    onSuccess: (_, value) => {
      void query.refetch();
      document.documentElement.dataset.reducedMotion = value.reduced_motion ? 'true' : 'false';
      document.documentElement.dataset.workspaceAtmosphere = value.atmosphere;
      document.documentElement.dataset.workspaceMaterial = value.workspace_material;
      const systemDark = window.matchMedia('(prefers-color-scheme: dark)').matches;
      setTheme(value.theme_mode === 'system' ? (systemDark ? 'noir' : 'light') : value.theme_mode === 'light' ? 'light' : 'noir');
      setMessage('Workspace preferences saved.'); setTimeout(() => setMessage(''), 3200);
    },
  });
  const saveNotifications = useMutation({
    mutationFn: (value: Notifications) => apiClient.updateNotificationPreferences(value),
    onSuccess: () => { void notificationQuery.refetch(); setMessage('Personal notification preferences saved.'); setTimeout(() => setMessage(''), 3200); },
  });
  const uploadPhoto = useMutation({
    mutationFn: (file: File) => apiClient.uploadProfilePhoto(file),
    onSuccess: async () => { await Promise.all([refreshUser(), accountQuery.refetch(), workplaceQuery.refetch()]); setMessage('Profile photo updated.'); },
  });
  const removePhoto = useMutation({
    mutationFn: () => apiClient.removeProfilePhoto(),
    onSuccess: async () => { await Promise.all([refreshUser(), accountQuery.refetch(), workplaceQuery.refetch()]); setMessage('Profile photo removed.'); },
  });
  const changePassword = useMutation({
    mutationFn: () => apiClient.changeMyPassword(password),
    onSuccess: (result: { message?: string }) => { setPassword({ current_password: '', password: '', password_confirmation: '' }); setMessage(result?.message ?? 'Password changed.'); },
  });
  const resendVerification = useMutation({
    mutationFn: () => apiClient.resendMyEmailVerification(),
    onSuccess: (result: { message?: string }) => setMessage(result?.message ?? 'Verification link sent.'),
  });

  const nav: { id: Section; label: string; icon: typeof UserRound }[] = [
    { id: 'profile', label: 'Profile', icon: CircleUserRound },
    { id: 'workspace', label: 'Workspace', icon: Palette },
    { id: 'notifications', label: 'Notifications', icon: Bell },
    { id: 'security', label: 'Security', icon: LockKeyhole },
    { id: 'workplace', label: 'Workplace', icon: BriefcaseBusiness },
  ];

  if (isLoading || query.isLoading || accountQuery.isLoading || workplaceQuery.isLoading || notificationQuery.isLoading) return <DashboardLayout><div className="mx-auto max-w-5xl p-6 text-ink-soft">Loading your personal settings…</div></DashboardLayout>;

  return <DashboardLayout>
    <main className="mx-auto w-full max-w-5xl px-4 pb-24 pt-5 sm:px-6 lg:px-8">
      <header className="x-material x-soft-atmosphere mb-6 flex items-center gap-4 border border-edge px-5 py-4 sm:px-6">
        {account?.profile_photo?.url ? <img src={account.profile_photo.url} alt="" className="h-14 w-14 shrink-0 rounded-full object-cover ring-2 ring-white/40" /> : <div className="grid h-14 w-14 shrink-0 place-items-center rounded-full bg-brand/15 text-brand-ink"><UserRound size={25} /></div>}
        <div className="min-w-0"><p className="text-xs font-semibold uppercase tracking-[0.18em] text-brand-ink">Your TYBUEL account · {role?.replaceAll('_', ' ') ?? 'Personal account'}</p>
          <h1 className="mt-1 truncate text-2xl font-semibold tracking-tight text-ink">{account?.name || 'Personal settings'}</h1>
          <p className="mt-1 text-sm text-ink-soft">Profile and workspace preferences, shared across your TYBUEL roles.</p></div>
      </header>
      {message && <div role="status" className="mb-4 rounded-xl border border-emerald-500/25 bg-emerald-500/10 px-4 py-3 text-sm text-ink">{message}</div>}
      {(query.isError || notificationQuery.isError || saveProfile.isError || savePreferences.isError || saveNotifications.isError || uploadPhoto.isError || removePhoto.isError || changePassword.isError || resendVerification.isError) && <div role="alert" className="mb-4 rounded-xl border border-rose-500/30 bg-rose-500/10 px-4 py-3 text-sm text-ink">{requestMessage(query.error ?? notificationQuery.error ?? saveProfile.error ?? savePreferences.error ?? saveNotifications.error ?? uploadPhoto.error ?? removePhoto.error ?? changePassword.error ?? resendVerification.error, 'We could not load or save that setting. Please try again.')}</div>}
      <div className="grid gap-5 lg:grid-cols-[220px_minmax(0,1fr)]">
        <nav aria-label="Personal settings sections" className="flex gap-2 overflow-x-auto rounded-2xl border border-edge bg-panel p-2 lg:flex-col lg:self-start">
          {nav.map(({ id, label, icon: Icon }) => <button key={id} type="button" onClick={() => setSection(id)} aria-current={section === id ? 'page' : undefined} className={`flex shrink-0 items-center gap-3 rounded-xl px-3 py-2.5 text-left text-sm transition-colors ${section === id ? 'bg-panel-2 font-semibold text-ink' : 'text-ink-soft hover:bg-panel-2/70 hover:text-ink'}`}><Icon size={17} aria-hidden />{label}</button>)}
        </nav>

        <section className="min-w-0 rounded-2xl border border-edge bg-panel p-4 shadow-sm sm:p-6">
          {section === 'profile' && <>
            <h2 className="text-xl font-semibold text-ink">Profile</h2><p className="mt-1 text-sm text-ink-soft">These details belong to your personal TYBUEL account.</p>
            <div className="my-6 flex items-center gap-4">
              {account?.profile_photo?.url ? <img src={account.profile_photo.url} alt="Your profile" className="h-16 w-16 rounded-full object-cover ring-2 ring-edge" /> : <div className="grid h-16 w-16 place-items-center rounded-full bg-brand/10 text-brand-ink"><UserRound size={26} /></div>}
              <div className="flex flex-wrap gap-2">
                <label className="inline-flex cursor-pointer items-center gap-2 rounded-xl bg-brand px-4 py-2 text-sm font-semibold text-white hover:opacity-90"><Upload size={16} />Change photo<input type="file" accept="image/jpeg,image/png,image/webp,image/gif" className="sr-only" onChange={(event) => { const file = event.target.files?.[0]; if (file) uploadPhoto.mutate(file); event.currentTarget.value = ''; }} /></label>
                {account?.profile_photo?.url && <button type="button" onClick={() => removePhoto.mutate()} disabled={removePhoto.isPending} className="rounded-xl border border-edge px-4 py-2 text-sm text-ink-soft hover:bg-panel-2">Remove</button>}
              </div>
            </div>
            <form className="grid gap-4 sm:grid-cols-2" onSubmit={(event) => { event.preventDefault(); saveProfile.mutate(); }}>
              <label className="grid gap-1.5 text-sm text-ink-soft">Full name<input required maxLength={255} value={profile.name} onChange={(e) => setProfileChanges({ ...profileChanges, name: e.target.value })} className="rounded-xl border border-edge bg-canvas px-3 py-2.5 text-ink outline-none focus:border-brand" /></label>
              <label className="grid gap-1.5 text-sm text-ink-soft">Email address<input readOnly type="email" value={profile.email} className="rounded-xl border border-edge bg-panel-2 px-3 py-2.5 text-ink" /><span className="text-xs">Email changes require a verification flow.</span></label>
              <label className="grid gap-1.5 text-sm text-ink-soft">Contact phone<input type="tel" maxLength={40} value={profile.phone} onChange={(e) => setProfileChanges({ ...profileChanges, phone: e.target.value })} className="rounded-xl border border-edge bg-canvas px-3 py-2.5 text-ink outline-none focus:border-brand" /></label>
              <div className="flex items-end"><button disabled={saveProfile.isPending} className="rounded-xl bg-brand px-4 py-2.5 text-sm font-semibold text-white disabled:opacity-60">{saveProfile.isPending ? 'Saving…' : 'Save profile'}</button></div>
            </form>
          </>}

          {section === 'workspace' && <>
            <h2 className="text-xl font-semibold text-ink">Workspace</h2><p className="mt-1 text-sm text-ink-soft">Choose how TYBUEL looks and moves for you on this account.</p>
            <div className="mt-6 grid gap-6">
              <fieldset><legend className="text-sm font-semibold text-ink">Appearance</legend><div className="mt-2 grid gap-2 sm:grid-cols-3">{([{ id: 'light', label: 'Light', icon: Sun }, { id: 'dark', label: 'Dark', icon: Moon }, { id: 'system', label: 'System', icon: Monitor }] as const).map(({ id, label, icon: Icon }) => <button key={id} type="button" aria-pressed={preferences.theme_mode === id} onClick={() => savePreferences.mutate({ ...preferences, theme_mode: id })} className={`flex items-center gap-3 rounded-xl border p-3 text-left text-sm ${preferences.theme_mode === id ? 'border-brand bg-brand/10 text-ink' : 'border-edge bg-canvas text-ink-soft'}`}><Icon size={18} />{label}{preferences.theme_mode === id && <Check size={16} className="ml-auto" />}</button>)}</div></fieldset>
              <fieldset><legend className="text-sm font-semibold text-ink">Workspace atmosphere</legend><p className="mt-1 text-xs text-ink-soft">Materials apply as subtle ambient surfaces; business branding and status colors stay intact.</p><div className="mt-3 grid gap-2 sm:grid-cols-2 xl:grid-cols-3">{materials.map((item) => <button key={item.id} type="button" aria-pressed={preferences.workspace_material === item.id} onClick={() => savePreferences.mutate({ ...preferences, workspace_material: item.id, atmosphere: item.id === 'quiet' ? 'quiet' : 'expressive' })} className={`relative overflow-hidden rounded-xl border p-2 text-left ${preferences.workspace_material === item.id ? 'border-brand ring-1 ring-brand' : 'border-edge'}`}><span className={`x-material block h-14 rounded-lg ${item.className}`} aria-hidden="true" /><span className="mt-2 block text-sm font-semibold text-ink">{item.label}</span><span className="mt-0.5 block text-xs text-ink-soft">{item.description}</span></button>)}</div></fieldset>
              <label className="flex max-w-md items-center justify-between gap-4 rounded-xl border border-edge bg-canvas px-4 py-3 text-sm text-ink"><span><span className="block font-medium">Reduce motion</span><span className="mt-0.5 block text-xs text-ink-soft">Suppress nonessential animation in supported surfaces.</span></span><input type="checkbox" checked={preferences.reduced_motion} onChange={(e) => savePreferences.mutate({ ...preferences, reduced_motion: e.target.checked })} className="h-4 w-4 accent-violet-600" /></label>
            </div>
          </>}

          {section === 'notifications' && <>
            <h2 className="text-xl font-semibold text-ink">Notifications</h2><p className="mt-1 text-sm text-ink-soft">Personal delivery preferences. Business notification policy is managed separately.</p>
            <div className="mt-5 divide-y divide-edge">
              {([['in_app_bookings', 'Booking notifications'], ['in_app_service_updates', 'Service and delay updates']] as const).map(([key, label]) => <label key={key} className="flex items-center justify-between gap-4 py-4 text-sm text-ink"><span>{label}<span className="mt-1 block text-xs text-ink-soft">In-app alerts for your authorized workspaces.</span></span><input type="checkbox" checked={notifications[key]} onChange={(e) => { saveNotifications.mutate({ ...notifications, [key]: e.target.checked }); }} className="h-4 w-4 accent-violet-600" /></label>)}
            </div>
          </>}

          {section === 'security' && <>
            <h2 className="text-xl font-semibold text-ink">Security</h2><p className="mt-1 text-sm text-ink-soft">Your sign-in identity and account verification.</p>
            <div className="mt-5 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-edge bg-canvas p-4"><div className="flex items-start gap-3"><ShieldCheck className="mt-0.5 shrink-0 text-brand-ink" size={20} /><div><p className="font-medium text-ink">Email verification</p><p className="mt-1 text-sm text-ink-soft">{account?.email_verified_at ? 'Your email address is verified.' : 'Your email address is not verified yet.'}</p></div></div>{!account?.email_verified_at && <button type="button" onClick={() => resendVerification.mutate()} disabled={resendVerification.isPending} className="rounded-xl border border-edge px-3 py-2 text-sm text-ink disabled:opacity-50">{resendVerification.isPending ? 'Sending…' : 'Resend verification'}</button>}</div>
            <h3 className="mt-6 text-base font-semibold text-ink">Change password</h3><form className="mt-3 grid max-w-xl gap-3" onSubmit={(event) => { event.preventDefault(); changePassword.mutate(); }}><label className="grid gap-1 text-sm text-ink-soft">Current password<input required type="password" autoComplete="current-password" value={password.current_password} onChange={(event) => setPassword({ ...password, current_password: event.target.value })} className="rounded-xl border border-edge bg-canvas px-3 py-2.5 text-ink" /></label><label className="grid gap-1 text-sm text-ink-soft">New password<input required minLength={12} type="password" autoComplete="new-password" value={password.password} onChange={(event) => setPassword({ ...password, password: event.target.value })} className="rounded-xl border border-edge bg-canvas px-3 py-2.5 text-ink" /></label><label className="grid gap-1 text-sm text-ink-soft">Confirm new password<input required minLength={12} type="password" autoComplete="new-password" value={password.password_confirmation} onChange={(event) => setPassword({ ...password, password_confirmation: event.target.value })} className="rounded-xl border border-edge bg-canvas px-3 py-2.5 text-ink" /></label><button disabled={changePassword.isPending} className="w-fit rounded-xl bg-brand px-4 py-2.5 text-sm font-semibold text-white disabled:opacity-60">{changePassword.isPending ? 'Updating…' : 'Change password'}</button></form>
            <p className="mt-5 text-sm text-ink-soft">Account recovery remains available if you cannot sign in.</p><a href="/forgot-password" className="mt-2 inline-flex rounded-lg text-sm font-medium text-brand-ink underline underline-offset-4">Open account recovery</a>
          </>}

          {section === 'workplace' && <>
            <h2 className="text-xl font-semibold text-ink">Workplace</h2><p className="mt-1 text-sm text-ink-soft">Your current authorized workspace context. Role access is managed by the workplace.</p>
            <div className="mt-5 grid gap-3">{workplaces.map(({ provider, authority }: { provider: any; authority: any }) => <div key={provider.id} className="rounded-xl border border-edge bg-canvas p-4"><p className="font-medium text-ink">{provider.name}</p><p className="mt-1 text-sm capitalize text-ink-soft">{authority?.role ?? provider.pivot?.role ?? (provider.id === activeProvider?.id ? role : 'Authorized team member')} · {authority?.authority_scope?.replaceAll('_', ' ') ?? 'workspace access'}</p>{authority?.permitted_locations?.length > 0 && <p className="mt-2 text-xs text-ink-soft">Locations: {authority.permitted_locations.map((location: any) => location.name).join(', ')}</p>}{provider.id === activeProvider?.id && <p className="mt-1 text-xs text-ink-mute">Current workspace{activeLocation?.name ? ` · ${activeLocation.name}` : ''}</p>}</div>)}{!workplaces.length && <div className="rounded-xl border border-edge bg-canvas p-4"><p className="font-medium text-ink">No business workspace is linked to this account.</p><p className="mt-1 text-sm text-ink-soft">Your personal TYBUEL settings remain available.</p></div>}</div>
            <p className="mt-4 text-xs text-ink-soft">Personal profile and workspace preferences remain yours if your workplace role changes.</p>
          </>}
        </section>
      </div>
    </main>
  </DashboardLayout>;
}
