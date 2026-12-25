'use client';

import { MediaPicker } from '@/components/media/MediaLibrary';
import { ConfirmSheet } from '@/components/media/MediaParts';
import { button as mediaButton, primary as mediaPrimary } from '@/components/media/media';
import { MediaImage } from '@/components/ui/MediaImage';
import { useState, useEffect, use } from 'react';
import { useRouter } from 'next/navigation';
import { useQuery, useMutation } from '@tanstack/react-query';
import { apiClient } from '@/lib/api-client';
import { User, Bell, Lock, Globe, Palette, CheckCircle, Crown, ChevronLeft, ChevronRight, ExternalLink, Sparkles, Clock, ShieldAlert, CreditCard, Users, CalendarDays, Building2, MapPin, X, Plus } from 'lucide-react';
import { motion, AnimatePresence } from 'framer-motion';
import DashboardLayout from '@/components/DashboardLayout';
import AddOnsTab from '@/components/settings/AddOnsTab';
import OperatingHoursTab from '@/components/settings/OperatingHoursTab';
import BookingRulesTab from '@/components/settings/BookingRulesTab';
import PaymentMethodsTab from '@/components/settings/PaymentMethodsTab';
import StaffRosterTab from '@/components/settings/StaffRosterTab';
import ScheduleExceptionsTab from '@/components/settings/ScheduleExceptionsTab';
import { useTheme as useNextTheme } from 'next-themes';
import Link from 'next/link';
import { useRole } from '@/contexts/RoleContext';
import { useCategory } from '@/contexts/CategoryContext';
import { GlassSwitch } from '@/components/ui/switch';
import ThemeSwitcher from '@/components/ThemeSwitcher';
import { providerRoutes } from '@/lib/routes';
import { ORGANIZATION_CONSOLE_ROUTE } from '@/lib/organization';
import { LocationPicker } from '@/components/settings/LocationPicker';
import ScheduleMigrationBanner from '@/components/settings/ScheduleMigrationBanner';
import CreateBusinessModal from '@/components/console/CreateBusinessModal';
import LocationConfigModal, { type LocationConfigTarget } from '@/components/locations/LocationConfigModal';

/**
 * The provider contract carries the business name in `display_name`, and the
 * postal address, city, country and coordinates live on the primary location
 * rather than on the provider row. Read both without inventing any value.
 */
type ProviderRecord = Record<string, unknown>;

function providerLocation(provider: ProviderRecord | null | undefined) {
  if (!provider) return null;
  const locations = provider.locations as ProviderRecord[] | null | undefined;
  return (provider.primary_location as ProviderRecord | null | undefined)
    ?? locations?.find((location) => location?.is_primary)
    ?? locations?.[0]
    ?? null;
}

function providerField(provider: ProviderRecord | null | undefined, key: string) {
  if (!provider) return '';
  const value = provider[key] ?? providerLocation(provider)?.[key] ?? '';
  return value == null ? '' : String(value);
}

function salonFormFrom(provider: ProviderRecord | null | undefined) {
  return {
    name: providerField(provider, 'display_name') || String(provider?.name ?? ''),
    description: providerField(provider, 'description'),
    phone: providerField(provider, 'phone'),
    email: providerField(provider, 'email'),
    website: providerField(provider, 'website'),
    address: providerField(provider, 'address'),
    city: providerField(provider, 'city'),
    country: providerField(provider, 'country'),
    lat: providerField(provider, 'lat'),
    lng: providerField(provider, 'lng'),
  };
}


/** Every destination the settings experience exposes — used to validate deep links. */
const SETTINGS_TAB_IDS = [
  'my-profile', 'notifications', 'security', 'appearance',
  'salon-profile', 'branding', 'operating-hours', 'holidays-closures',
  'locations', 'booking-rules', 'payment-methods', 'staff-roster',
  'membership', 'add-ons',
];

/** Sections that render their own heading inside their component. */
const SELF_HEADING_TABS = new Set([
  'operating-hours', 'holidays-closures', 'booking-rules',
  'payment-methods', 'staff-roster', 'add-ons',
]);

export default function ProviderSettingsPage({ params, searchParams }: { params: Promise<{ slug: string }>; searchParams: Promise<{tab?:string}> }) {
  const { slug } = use(params);
  const { tab } = use(searchParams);
  const initialTab = tab && SETTINGS_TAB_IDS.includes(tab) ? tab : 'my-profile';
  const deepLinked = initialTab !== 'my-profile';
  return <ProviderSettingsForm key={slug + ':' + initialTab} slug={slug} initialTab={initialTab} deepLinked={deepLinked} />;
}

function ProviderSettingsForm({ slug, initialTab, deepLinked }: { slug: string; initialTab: string; deepLinked: boolean }) {
  const router = useRouter();
  const { user, providerId, activeProvider, providerSlug, providerAccessError, isLoading: isRoleLoading, adaptiveWorkspace, refreshUser } = useRole();
  const { terminology } = useCategory();
  const routes = providerRoutes(providerSlug);
  const isContextReady = !isRoleLoading && !!providerId && !providerAccessError && activeProvider?.slug?.toLowerCase() === slug.toLowerCase();
  // Authoritative business identity: `display_name` on the provider, postal
  // fields on its primary location. Never fall back to a field that does not exist.
  const businessName = activeProvider?.display_name ?? activeProvider?.name ?? '';
  const businessAddress = providerField(activeProvider, 'address');
  const businessCity = providerField(activeProvider, 'city');
  const businessCountry = providerField(activeProvider, 'country');
  const businessCategory = activeProvider?.business_category?.name ?? terminology.business;
  const businessSlug = activeProvider?.slug ?? slug;
  const ownerRole = activeProvider?.pivot?.role
    ? String(activeProvider.pivot.role).replace(/^./, (c: string) => c.toUpperCase())
    : '';
  const [activeTab, setActiveTab] = useState(initialTab);
  // Mobile shows a grouped settings menu first; picking a destination opens the
  // section view with an explicit back action. Desktop always shows both.
  const [mobileView, setMobileView] = useState<'menu' | 'section'>(deepLinked ? 'section' : 'menu');
  const goTo = (id: string) => {
    setActiveTab(id);
    setMobileView('section');
    if (typeof window !== 'undefined') window.scrollTo({ top: 0, behavior: 'smooth' });
  };
  const [saveSuccess, setSaveSuccess] = useState(false);
  const [accentColor, setAccentColor] = useState('var(--accent-gold)');
  const [notificationSettings, setNotificationSettings] = useState({
    emailBookings: true,
    smsReminders: true,
    pushUpdates: false,
    weeklyReports: true,
  });

  // My Profile editing state
  const [isEditingProfile, setIsEditingProfile] = useState(false);
  const [profileForm, setProfileForm] = useState({
    name: '',
    email: '',
  });

  // Salon Profile editing state
  const [isEditingSalon, setIsEditingSalon] = useState(false);
  const [salonForm, setSalonForm] = useState({
    name: '',
    description: '',
    phone: '',
    email: '',
    website: '',
    address: '',
    city: '',
    country: '',
    lat: '',
    lng: '',
  });

  // File upload states
  const [profilePhotoFile, setProfilePhotoFile] = useState<File | null>(null);
  const [profilePhotoPreview, setProfilePhotoPreview] = useState<string | null>(null);
  const [salonLogoFile, setSalonLogoFile] = useState<File | null>(null);
  const [salonLogoPreview, setSalonLogoPreview] = useState<string | null>(null);
  const [coverImageFile, setCoverImageFile] = useState<File | null>(null);
  const [coverImagePreview, setCoverImagePreview] = useState<string | null>(null);
  const [backgroundImageFile, setBackgroundImageFile] = useState<File | null>(null);
  const [backgroundImagePreview, setBackgroundImagePreview] = useState<string | null>(null);
  const [brandExperience, setBrandExperience] = useState<any>(null);
  const [gallery, setGallery] = useState<any[]>([]);
  const [galleryFile, setGalleryFile] = useState<File | null>(null);
  const [showLocationPicker, setShowLocationPicker] = useState(false);
  const [isAddBusinessOpen, setIsAddBusinessOpen] = useState(false);
  const [configLocation, setConfigLocation] = useState<LocationConfigTarget | null>(null);

  // Verify user has access to this provider
  // Use activeProvider from RoleContext instead of API call to avoid network errors
  useEffect(() => {
    if (!isRoleLoading && !user) {
      router.push(`/login?returnTo=/${slug}/settings`);
      return;
    }
  }, [user, isRoleLoading, router, slug]);

  const { data: prefData } = useQuery({
    queryKey: ['notification-preferences'],
    queryFn: () => apiClient.getNotificationPreferences(),
  });

  useEffect(() => {
    if (prefData?.preferences) {
      setNotificationSettings(prefData.preferences);
    }
  }, [prefData]);

  // Populate profile form with user data
  useEffect(() => {
    if (user) {
      setProfileForm({
        name: user.name || '',
        email: user.email || '',
      });
    }
  }, [user]);

  // Populate salon form with salon data
  useEffect(() => {
    if (activeProvider) {
      setSalonForm(salonFormFrom(activeProvider));
    }
  }, [activeProvider]);

  const updatePrefsMutation = useMutation({
    mutationFn: (newPrefs: any) => apiClient.updateNotificationPreferences(newPrefs),
  });

  const handlePrefChange = (key: string, value: boolean) => {
    const newPrefs = { ...notificationSettings, [key]: value };
    setNotificationSettings(newPrefs);
    updatePrefsMutation.mutate(newPrefs);
  };

  const handleSaveProfile = async () => {
    try {
      const updatedUser = await apiClient.updateMe(profileForm);
      setSaveSuccess(true);
      setTimeout(() => setSaveSuccess(false), 2000);
      setIsEditingProfile(false);
      // Update the local form state with the returned data
      setProfileForm({
        name: updatedUser.name || '',
        email: updatedUser.email || '',
      });
    } catch (error) {
      console.error('Failed to update profile:', error);
    }
  };

  const handleSaveSalon = async () => {
    try {
      // The provider contract stores the business name as `display_name` and has
      // no address/city/country columns — those belong to the primary location.
      // Send only accepted fields and never overwrite stored values with blanks.
      const payload: Record<string, string> = {};
      const put = (key: string, value: string) => { const v = value.trim(); if (v) payload[key] = v; };
      put('display_name', salonForm.name);
      put('description', salonForm.description);
      put('phone', salonForm.phone);
      put('email', salonForm.email);
      put('website', salonForm.website);
      if (Object.keys(payload).length) {
        await apiClient.updateProvider(providerId || '', payload);
        await refreshUser();
      }
      setSaveSuccess(true);
      setTimeout(() => setSaveSuccess(false), 2000);
      setIsEditingSalon(false);
    } catch (error) {
      console.error('Failed to update salon:', error);
    }
  };

  const handleProfilePhotoUpload = async () => {
    if (!profilePhotoFile) return;
    try {
      const updatedUser = await apiClient.uploadProfilePhoto(profilePhotoFile);
      setProfileForm({
        name: updatedUser.name || '',
        email: updatedUser.email || '',
      });
      setSaveSuccess(true);
      setTimeout(() => setSaveSuccess(false), 2000);
      setProfilePhotoFile(null);
    } catch (error) {
      console.error('Failed to upload profile photo:', error);
    }
  };

  const handleProfilePhotoRemove = async () => {
    try {
      const updatedUser = await apiClient.removeProfilePhoto();
      setProfileForm({
        name: updatedUser.name || '',
        email: updatedUser.email || '',
      });
      setSaveSuccess(true);
      setTimeout(() => setSaveSuccess(false), 2000);
    } catch (error) {
      console.error('Failed to remove profile photo:', error);
    }
  };

  const handleSalonLogoUpload = async () => {
    if (!salonLogoFile || !isContextReady || !providerId) return;
    try {
      const updatedSalon = await apiClient.uploadProviderLogo(providerId, salonLogoFile);
      setSalonForm(salonFormFrom(updatedSalon));
      // Update active provider in context to refresh sidebar immediately
      await refreshUser();
      setSaveSuccess(true);
      setTimeout(() => setSaveSuccess(false), 2000);
      setSalonLogoFile(null);
      setSalonLogoPreview(null);
    } catch (error) {
      console.error('Failed to upload salon logo:', error);
    }
  };

  const handleSalonLogoRemove = async () => {
    if (!providerId) return;
    try {
      const updatedSalon = await apiClient.removeProviderLogo(providerId);
      setSalonForm(salonFormFrom(updatedSalon));
      setSaveSuccess(true);
      setTimeout(() => setSaveSuccess(false), 2000);
    } catch (error) {
      console.error('Failed to remove salon logo:', error);
    }
  };

  const handleCoverImageUpload = async () => {
    if (!coverImageFile || !isContextReady || !providerId) return;

    try {
      await apiClient.uploadProviderCoverImage(providerId, coverImageFile);
      await refreshUser();
      setSaveSuccess(true);
      setTimeout(() => setSaveSuccess(false), 2000);
      setCoverImageFile(null);
      setCoverImagePreview(null);
    } catch (error) {
      console.error('Failed to upload cover image:', error);
    }
  };

  const handleBackgroundImageUpload = async () => {
    if (!backgroundImageFile) return;
    try {
      const updatedBrand = await apiClient.uploadBrandBackgroundImage(backgroundImageFile);
      setBrandExperience(updatedBrand);
      setSaveSuccess(true);
      setTimeout(() => setSaveSuccess(false), 2000);
      setBackgroundImageFile(null);
      setBackgroundImagePreview(null);
    } catch (error) {
      console.error('Failed to upload background image:', error);
    }
  };

  // Workspace settings (business + membership) are visible only to roles that
  // may administer the workspace. Employees — and any unknown or missing role —
  // fail closed to the PERSONAL group only, so no admin section (and therefore
  // no admin API request) is ever rendered for them.
  const { role: accessRole } = useRole();
  const workspaceSettingsVisible = ['owner', 'manager', 'receptionist'].includes(accessRole ?? '');
  const personalTabIds = ['my-profile', 'notifications', 'security', 'appearance'];

  // Load brand experience data — administrative resource, only when the
  // workspace settings are visible to this role (never fetched for employees).
  useEffect(() => {
    if (providerId && workspaceSettingsVisible) {
      apiClient.get(`/v1/brand-experience`).then((data) => {
        setBrandExperience(data.brand || data);
      }).catch((error) => {
        console.error('Failed to load brand experience:', error);
      });
    }
  }, [providerId, workspaceSettingsVisible]);

  // Load gallery data — administrative resource, only when the workspace
  // settings are visible to this role (fixes unauthorized GET /v1/gallery).
  useEffect(() => {
    if (providerId && workspaceSettingsVisible) {
      apiClient.getGallery().then((data) => {
        setGallery(data.data || []);
      }).catch((error) => {
        console.error('Failed to load gallery:', error);
      });
    }
  }, [providerId, workspaceSettingsVisible]);

  const handleGalleryUpload = async () => {
    if (!galleryFile) return;
    try {
      const newImage = await apiClient.uploadGalleryImage(galleryFile, 'Gallery image');
      setGallery([newImage, ...gallery]);
      setSaveSuccess(true);
      setTimeout(() => setSaveSuccess(false), 2000);
      setGalleryFile(null);
    } catch (error) {
      console.error('Failed to upload gallery image:', error);
    }
  };

  const [galleryConfirm, setGalleryConfirm] = useState<{ kind: 'publish' | 'unpublish' | 'delete'; id: string } | null>(null);
  const [galleryError, setGalleryError] = useState('');

  // Gallery publication/removal goes through the shared confirmation dialog
  // instead of native confirm/alert.
  const runGalleryAction = async () => {
    if (!galleryConfirm) return;
    const { kind, id } = galleryConfirm;
    try {
      if (kind === 'delete') {
        await apiClient.deleteGalleryImage(id);
        setGallery(gallery.filter(img => img.id !== id));
      } else {
        const result = await apiClient.put('/v1/media/' + id + '/publication', { publish: kind === 'publish' });
        setGallery(items => items.map(item => item.id === id ? { ...item, ...result } : item));
      }
      setGalleryError('');
      setSaveSuccess(true);
      setTimeout(() => setSaveSuccess(false), 2000);
    } catch (error) {
      console.error('Gallery action failed:', error);
      setGalleryError(kind === 'delete' ? 'This photo could not be removed from your gallery.' : 'Gallery publication could not be changed.');
    } finally {
      setGalleryConfirm(null);
    }
  };
  
  const { theme: nextTheme, setTheme: setNextTheme } = useNextTheme();

  const settingsGroups = [
    {
      id: 'personal',
      label: 'PERSONAL',
      items: [
        { id: 'my-profile', label: 'My profile', icon: User },
        { id: 'notifications', label: 'Notifications', icon: Bell },
        { id: 'security', label: 'Security', icon: Lock },
        { id: 'appearance', label: 'Appearance', icon: Palette },
      ],
    },
    ...(workspaceSettingsVisible ? [
    {
      id: 'business',
      label: terminology.business.toUpperCase(),
      items: [
        { id: 'salon-profile', label: `${terminology.business} profile`, icon: Building2 },
        { id: 'branding', label: 'Brand experience', icon: Globe },
        { id: 'operating-hours', label: 'Operating hours', icon: Clock },
        { id: 'holidays-closures', label: 'Holidays & closures', icon: CalendarDays },
        { id: 'locations', label: 'Locations', icon: MapPin },
        { id: 'booking-rules', label: 'Booking rules', icon: ShieldAlert },
        { id: 'payment-methods', label: 'Payment methods', icon: CreditCard },
        { id: 'staff-roster', label: `Team roster`, icon: Users },
      ],
    },
    {
      id: 'membership',
      label: 'MEMBERSHIP',
      items: [
        { id: 'membership', label: 'Membership', icon: Crown },
        { id: 'add-ons', label: 'Add-ons & credits', icon: Sparkles },
      ],
    },
    ] : []),
  ];

  // A deep-linked or stale tab pointing at a hidden section falls back to the
  // personal group instead of rendering admin content or firing admin requests.
  useEffect(() => {
    if (!workspaceSettingsVisible && !personalTabIds.includes(activeTab)) {
      setActiveTab('my-profile');
    }
  }, [workspaceSettingsVisible, activeTab]);

  /** Heading and supporting copy shown above every section's own content. */
  const sectionMeta: Record<string, { title: string; description: string }> = {
    'my-profile': { title: 'My profile', description: 'Manage your personal identity across TYBUEL.' },
    notifications: { title: 'Notifications', description: 'Choose what you hear about and how.' },
    security: { title: 'Security', description: 'Keep your account and sessions protected.' },
    appearance: { title: 'Appearance', description: 'Make your workspace feel like yours.' },
    'salon-profile': { title: `${terminology.business} profile`, description: `Shape how customers experience your ${terminology.business.toLowerCase()}.` },
    branding: { title: 'Brand experience', description: 'Shape the visual identity of your business.' },
    'operating-hours': { title: 'Operating hours', description: 'Set your regular business availability.' },
    'holidays-closures': { title: 'Holidays & closures', description: 'Manage exceptions to your regular schedule.' },
    locations: { title: 'Locations', description: `Where customers meet your ${terminology.business.toLowerCase()}.` },
    'booking-rules': { title: 'Booking rules', description: 'Control how customers book your services.' },
    'payment-methods': { title: 'Payment methods', description: 'Choose the ways customers can pay.' },
    'staff-roster': { title: 'Team roster', description: 'The team members who work with you.' },
    membership: { title: 'Membership', description: 'Your TYBUEL membership and included capabilities.' },
    'add-ons': { title: 'Add-ons & credits', description: 'Extend your workspace when you need more.' },
  };
  const meta = sectionMeta[activeTab] ?? { title: 'Settings', description: '' };

  const SettingRow = ({ label, value, onClick }: { label: string, value?: string, onClick?: () => void }) => (
    <div 
      onClick={onClick}
      className={`flex items-center justify-between py-4 border-b border-edge last:border-0 group ${onClick ? 'cursor-pointer hover:bg-panel-2 -mx-4 px-4 transition-colors' : ''}`}
    >
      <span className="text-sm font-medium text-text-primary/90">{label}</span>
      <div className="flex items-center gap-3">
        {value && <span className="text-sm text-text-secondary">{value}</span>}
        {onClick && <ChevronRight className="w-4 h-4 text-text-secondary/50 group-hover:text-text-primary/70 transition-colors" />}
      </div>
    </div>
  );

  return (
    <DashboardLayout>
      <div className="max-w-[1000px] mx-auto overflow-x-clip font-sans">
        <div className="mb-5 sm:mb-6">
          <h1 className="font-display text-2xl sm:text-3xl font-bold text-ink tracking-tight">Settings</h1>
          <p className="text-ink-soft text-xs sm:text-sm mt-1 mb-4">
            {workspaceSettingsVisible
              ? `Configure your ${terminology.business.toLowerCase()}, brand, bookings and workspace.`
              : 'Manage your personal profile, notifications and appearance.'}
          </p>
          {(accessRole === 'owner' || accessRole === 'manager') && <ScheduleMigrationBanner />}
        </div>

        <div className="flex flex-col md:flex-row gap-5 md:gap-8 items-start">
          {/* Desktop navigation — grouped, persistent and independently scrolled */}
          <nav
            aria-label="Settings sections"
            className="hidden md:block w-[236px] flex-shrink-0 lg:sticky lg:top-4 self-start"
          >
            <div className="flex flex-col gap-4 rounded-2xl border border-edge bg-panel p-3 shadow-sm">
              {settingsGroups.map((group) => (
                <div key={group.id}>
                  <div className="text-[11px] font-mono font-semibold text-ink-mute tracking-widest uppercase mb-1.5 px-3">
                    {group.label}
                  </div>
                  <div className="flex flex-col gap-0.5">
                    {group.items.map((item) => {
                      const active = activeTab === item.id;
                      return (
                        <button
                          key={item.id}
                          type="button"
                          onClick={() => goTo(item.id)}
                          aria-current={active ? 'page' : undefined}
                          className={`w-full flex items-center gap-2.5 px-3 py-2 rounded-xl transition-colors text-sm cursor-pointer border ${
                            active
                              ? 'bg-brand/15 text-ink border-brand/25 font-medium'
                              : 'text-ink-soft border-transparent hover:bg-panel-2 hover:text-ink'
                          }`}
                        >
                          <item.icon className={`w-4 h-4 shrink-0 ${active ? 'text-brand-ink' : 'text-ink-mute'}`} />
                          <span className="truncate text-left">{item.label}</span>
                        </button>
                      );
                    })}
                  </div>
                </div>
              ))}
            </div>
          </nav>

          {/* Mobile grouped menu — dedicated section views open from here */}
          {mobileView === 'menu' && (
            <div className="md:hidden w-full space-y-4 pb-[max(1rem,env(safe-area-inset-bottom))]">
              {settingsGroups.map((group) => (
                <div key={group.id} className="rounded-2xl border border-edge bg-panel p-2 shadow-sm">
                  <div className="text-[11px] font-mono font-semibold text-ink-mute tracking-widest uppercase px-3 pt-2 pb-1">
                    {group.label}
                  </div>
                  {group.items.map((item) => (
                    <button
                      key={item.id}
                      type="button"
                      onClick={() => goTo(item.id)}
                      className="w-full flex items-center gap-3 px-3 py-3 rounded-xl text-sm text-ink-soft hover:bg-panel-2 hover:text-ink transition-colors cursor-pointer"
                    >
                      <item.icon className="w-4 h-4 shrink-0 text-ink-mute" />
                      <span className="flex-1 text-left truncate">{item.label}</span>
                      <ChevronRight className="w-4 h-4 shrink-0 text-ink-mute" />
                    </button>
                  ))}
                </div>
              ))}
            </div>
          )}

          {/* Content */}
          <div className={`${mobileView === 'section' ? '' : 'hidden'} md:block flex-1 min-w-0 w-full`}>
            {mobileView === 'section' && (
              <button
                type="button"
                onClick={() => setMobileView('menu')}
                className="md:hidden mb-3 inline-flex items-center gap-1.5 rounded-xl border border-edge bg-panel px-3 py-2 text-sm font-medium text-ink-soft transition-colors hover:text-ink"
              >
                <ChevronLeft className="w-4 h-4" aria-hidden />
                Settings
              </button>
            )}

            {/* Section heading — breadcrumb, title and supporting copy */}
            <div className="mb-5">
              <nav aria-label="Breadcrumb" className="text-xs text-ink-mute">
                Settings <span aria-hidden>/</span> {meta.title}
              </nav>
              {!SELF_HEADING_TABS.has(activeTab) && (
                <h2 className="mt-1.5 font-display text-2xl font-bold tracking-tight text-ink">{meta.title}</h2>
              )}
              {!SELF_HEADING_TABS.has(activeTab) && meta.description && (
                <p className="mt-1 text-sm text-ink-soft">{meta.description}</p>
              )}
            </div>

            {activeTab === 'my-profile' && (
              <motion.div
                initial={{ opacity: 0, y: 10 }}
                animate={{ opacity: 1, y: 0 }}
                className="space-y-8"
              >
                <div className="space-y-5">
                  {/* Personal identity header */}
                  <div className="rounded-2xl border border-edge bg-panel p-4 sm:p-5 shadow-sm">
                    <div className="flex flex-wrap items-center gap-4">
                      <div className="relative w-20 h-20 shrink-0 overflow-hidden rounded-full border border-edge bg-panel-2">
                      {profilePhotoPreview ? (
                        <img 
                          src={profilePhotoPreview} 
                          alt="Profile Preview" 
                          className="w-full h-full object-cover"
                        />
                      ) : user?.profile_photo?.url ? (
                        <img 
                          src={user.profile_photo.url} 
                          alt="Profile Photo" 
                          className="w-full h-full object-cover"
                          onError={() => console.error('Profile photo failed to load:', user.profile_photo.url)}
                        />
                      ) : (
                        <div className="w-full h-full flex items-center justify-center bg-gradient-to-br from-brand to-brand-2">
                          <span className="text-2xl font-semibold text-on-brand">
                            {profileForm.name?.charAt(0) || 'U'}
                          </span>
                        </div>
                      )}
                    </div>
                    <div className="min-w-0 flex-1">
                      <p className="font-display text-xl font-bold text-ink truncate">{profileForm.name || 'Not provided'}</p>
                      <p className="text-sm text-ink-soft truncate">{user?.email}</p>
                      <p className="mt-0.5 text-xs text-ink-mute">Personal account{ownerRole ? ` · ${ownerRole}` : ''}</p>
                    </div>
                  </div>

                  <div className="mt-4 flex flex-wrap gap-3">
                      <input
                        type="file"
                        accept="image/*"
                        onChange={(e) => {
                          const file = e.target.files?.[0] || null;
                          setProfilePhotoFile(file);
                          if (file) {
                            const reader = new FileReader();
                            reader.onloadend = () => {
                              setProfilePhotoPreview(reader.result as string);
                            };
                            reader.readAsDataURL(file);
                          }
                        }}
                        className="hidden"
                        id="profile-photo-upload"
                      />
                      <label htmlFor="profile-photo-upload" className="px-4 py-2 border border-edge bg-panel-2 hover:bg-brand/10 rounded-lg text-sm font-medium text-ink transition-colors cursor-pointer">
                        Change photo
                      </label>
                      {profilePhotoFile && (
                        <>
                          <button
                            onClick={handleProfilePhotoUpload}
                            className="px-4 py-2 bg-gradient-to-r from-brand to-brand-2 text-on-brand rounded-lg text-sm font-semibold hover:opacity-90 transition-opacity"
                          >
                            Save Photo
                          </button>
                          <button
                            onClick={() => {
                              setProfilePhotoFile(null);
                              setProfilePhotoPreview(null);
                            }}
                            className="px-4 py-2 text-ink-soft hover:text-bad text-sm font-medium transition-colors"
                          >
                            Cancel
                          </button>
                        </>
                      )}
                      <button
                        onClick={handleProfilePhotoRemove}
                        className="px-4 py-2 text-ink-soft hover:text-bad text-sm font-medium transition-colors"
                      >
                        Remove
                      </button>
                    </div>
                  </div>

                  {/* Personal information */}
                  <section className="rounded-2xl border border-edge bg-panel p-4 sm:p-5 shadow-sm">
                    <div className="mb-4 flex items-start justify-between gap-3">
                      <div>
                        <h3 className="font-semibold text-ink">Personal information</h3>
                        <p className="text-xs text-ink-soft">Your identity is shared across your TYBUEL experiences.</p>
                      </div>
                      {!isEditingProfile && (
                        <button
                          onClick={() => setIsEditingProfile(true)}
                          className="rounded-lg border border-edge bg-panel-2 px-3 py-1.5 text-sm font-medium text-ink transition-colors hover:bg-brand/10"
                        >
                          Edit
                        </button>
                      )}
                    </div>
                    <div className="grid gap-4 sm:grid-cols-2">
                    <div>
                      <label className="block text-sm font-medium text-text-secondary mb-2">Full Name</label>
                      {isEditingProfile ? (
                        <input
                          type="text"
                          value={profileForm.name}
                          onChange={(e) => setProfileForm({ ...profileForm, name: e.target.value })}
                          className="w-full bg-card border border-border-light text-text-primary rounded-xl px-4 py-3 focus:outline-none focus:border-accent-gold/50 transition-all text-sm"
                        />
                      ) : (
                        <p className="text-text-primary">{profileForm.name || 'Not provided'}</p>
                      )}
                    </div>
                    <div>
                      <label className="block text-sm font-medium text-text-secondary mb-2">Email Address</label>
                      {isEditingProfile ? (
                        <input
                          type="email"
                          value={profileForm.email}
                          onChange={(e) => setProfileForm({ ...profileForm, email: e.target.value })}
                          className="w-full bg-card border border-border-light text-text-primary rounded-xl px-4 py-3 focus:outline-none focus:border-accent-gold/50 transition-all text-sm"
                        />
                      ) : (
                        <p className="text-text-primary">{profileForm.email}</p>
                      )}
                    </div>
                    </div>
                    {isEditingProfile && (
                      <div className="flex gap-3 mt-4">
                        <button
                          onClick={handleSaveProfile}
                          className="px-4 py-2 bg-gradient-to-r from-brand to-brand-2 text-on-brand rounded-xl text-sm font-semibold hover:opacity-90 transition-opacity"
                        >
                          Save Changes
                        </button>
                        <button
                          onClick={() => {
                            setIsEditingProfile(false);
                            setProfileForm({
                              name: user?.name || '',
                              email: user?.email || '',
                            });
                          }}
                          className="px-4 py-2 bg-card border border-border-light text-text-primary rounded-xl text-sm font-medium hover:bg-panel-2 transition-colors"
                        >
                          Cancel
                        </button>
                      </div>
                    )}

                    {saveSuccess && (
                      <div className="flex items-center gap-2 text-emerald-400 text-sm">
                        <CheckCircle className="w-4 h-4" />
                        <span>Changes saved successfully</span>
                      </div>
                    )}
                  </section>
                </div>
              </motion.div>
            )}

            {activeTab === 'salon-profile' && (
              <motion.div
                initial={{ opacity: 0, y: 10 }}
                animate={{ opacity: 1, y: 0 }}
                className="space-y-8"
              >
                  {/* Unified business identity: cover, logo, name and category */}
                  <div className="overflow-hidden rounded-2xl border border-edge bg-panel shadow-sm">
                    <div className="relative">
                      <div className="relative h-40 w-full overflow-hidden bg-panel-2 sm:h-48">
                        {coverImagePreview ? (
                          <img src={coverImagePreview} alt="Cover preview" className="h-full w-full object-cover" />
                        ) : activeProvider?.cover_image_url ? (
                          <MediaImage src={activeProvider.cover_image_url} alt={`${businessName} cover`} className="h-full w-full object-cover" />
                        ) : (
                          <div className="grid h-full w-full place-items-center text-sm text-ink-soft">
                            No cover photo yet
                          </div>
                        )}
                      </div>

                      <div className="absolute right-2 top-2 flex flex-wrap items-center justify-end gap-1.5">
                        <input
                          type="file"
                          accept="image/*"
                          onChange={(e) => {
                            const file = e.target.files?.[0] || null;
                            setCoverImageFile(file);
                            if (file) {
                              const reader = new FileReader();
                              reader.onloadend = () => {
                                setCoverImagePreview(reader.result as string);
                              };
                              reader.readAsDataURL(file);
                            }
                          }}
                          className="hidden"
                          id="cover-image-upload"
                        />
                        <label htmlFor="cover-image-upload" className={`${mediaButton} cursor-pointer shadow-sm hover:bg-panel-2`}>
                          Change cover
                        </label>
                        {isContextReady && providerId && <MediaPicker target="cover" entity={providerId} after={refreshUser} />}
                        {coverImageFile && (
                          <>
                            <button
                              type="button"
                              disabled={!isContextReady}
                              onClick={handleCoverImageUpload}
                              className={`${mediaPrimary} cursor-pointer shadow-sm`}
                            >
                              Save cover
                            </button>
                            <button
                              type="button"
                              onClick={() => {
                                setCoverImageFile(null);
                                setCoverImagePreview(null);
                              }}
                              className={`${mediaButton} cursor-pointer shadow-sm hover:bg-panel-2`}
                            >
                              Cancel
                            </button>
                          </>
                        )}
                      </div>
                    </div>

                    <div className="flex flex-wrap items-end gap-4 px-4 pb-4 sm:px-5">
                      <div className="relative -mt-10 shrink-0 overflow-hidden rounded-2xl border-[3px] border-brand bg-panel shadow-[0_10px_30px_rgba(0,0,0,0.22)] ring-4 ring-panel sm:-mt-12">
                        <div className="grid h-24 w-24 place-items-center overflow-hidden bg-gradient-to-br from-brand/15 to-brand-2/15 sm:h-28 sm:w-28">
                          {salonLogoPreview ? (
                            <img src={salonLogoPreview} alt="Logo preview" className="h-full w-full object-cover" />
                          ) : activeProvider?.logo_url ? (
                            <MediaImage src={activeProvider.logo_url} alt={`${businessName} logo`} className="h-full w-full object-cover" />
                          ) : (
                            <Building2 className="h-8 w-8 text-brand-ink" aria-hidden />
                          )}
                        </div>
                      </div>

                      <div className="min-w-0 flex-1 pb-1">
                        <h3 className="font-display text-xl font-bold tracking-tight text-ink truncate">
                          {businessName || 'Untitled business'}
                        </h3>
                        <p className="text-sm text-ink-soft">{businessCategory}</p>
                      </div>

                      <div className="flex flex-wrap items-center gap-2 pb-1">
                        {salonLogoFile ? (
                          <>
                            <button
                              type="button"
                              onClick={handleSalonLogoUpload}
                              className={`${mediaPrimary} cursor-pointer`}
                            >
                              Save logo
                            </button>
                            <button
                              type="button"
                              onClick={() => {
                                setSalonLogoFile(null);
                                setSalonLogoPreview(null);
                              }}
                              className={`${mediaButton} cursor-pointer hover:bg-panel-2`}
                            >
                              Cancel
                            </button>
                          </>
                        ) : (
                          <>
                            <input
                              type="file"
                              accept="image/*"
                              onChange={(e) => {
                                const file = e.target.files?.[0];
                                if (file) {
                                  setSalonLogoFile(file);
                                  const reader = new FileReader();
                                  reader.onloadend = () => {
                                    setSalonLogoPreview(reader.result as string);
                                  };
                                  reader.readAsDataURL(file);
                                }
                              }}
                              className="hidden"
                              id="salon-logo-upload"
                            />
                            <label htmlFor="salon-logo-upload" className={`${mediaButton} cursor-pointer hover:bg-panel-2`}>
                              Change logo
                            </label>
                            {isContextReady && providerId && <MediaPicker target="logo" entity={providerId} after={refreshUser} />}
                            <Link
                              href={`/${businessSlug}`}
                              className={`${mediaButton} cursor-pointer hover:bg-panel-2`}
                            >
                              View profile
                              <ExternalLink className="h-3.5 w-3.5" aria-hidden />
                            </Link>
                            {(activeProvider?.logo_url || salonLogoPreview) && (
                              <button
                                type="button"
                                onClick={handleSalonLogoRemove}
                                className={`${mediaButton} cursor-pointer text-ink-soft hover:border-bad/40 hover:text-bad`}
                              >
                                Remove logo
                              </button>
                            )}
                          </>
                        )}
                      </div>
                    </div>
                  </div>

                  <div className="space-y-5">

                  {/* Business information */}
                  <section className="rounded-2xl border border-edge bg-panel p-4 sm:p-5 shadow-sm">
                    <div className="mb-4">
                      <h3 className="font-semibold text-ink">Business information</h3>
                      <p className="text-xs text-ink-soft">How your {terminology.business.toLowerCase()} is described across TYBUEL.</p>
                    </div>
                    <div className="grid gap-4 sm:grid-cols-2">
                    <div className="sm:col-span-2">
                      <label className="block text-sm font-medium text-text-secondary mb-2">{terminology.business} Name</label>
                      {isEditingSalon ? (
                        <input
                          type="text"
                          value={salonForm.name}
                          onChange={(e) => setSalonForm({ ...salonForm, name: e.target.value })}
                          className="w-full bg-card border border-border-light text-text-primary rounded-xl px-4 py-3 focus:outline-none focus:border-accent-gold/50 transition-all text-sm"
                        />
                      ) : (
                        <p className="text-text-primary">{businessName || 'Not set'}</p>
                      )}
                    </div>
                    <div className="sm:col-span-2">
                      <label className="block text-sm font-medium text-text-secondary mb-2">Description</label>
                      {isEditingSalon ? (
                        <textarea
                          value={salonForm.description}
                          onChange={(e) => setSalonForm({ ...salonForm, description: e.target.value })}
                          rows={3}
                          className="w-full bg-card border border-border-light text-text-primary rounded-xl px-4 py-3 focus:outline-none focus:border-accent-gold/50 transition-all text-sm resize-none"
                        />
                      ) : (
                        <p className="text-text-primary">{activeProvider?.description || 'Add a description'}</p>
                      )}
                    </div>
                    </div>
                  </section>

                  {/* Contact information */}
                  <section className="rounded-2xl border border-edge bg-panel p-4 sm:p-5 shadow-sm">
                    <div className="mb-4">
                      <h3 className="font-semibold text-ink">Contact information</h3>
                      <p className="text-xs text-ink-soft">How customers can reach you.</p>
                    </div>
                    <div className="grid gap-4 sm:grid-cols-2">
                    <div>
                      <label className="block text-sm font-medium text-text-secondary mb-2">Phone</label>
                      {isEditingSalon ? (
                        <input
                          type="tel"
                          value={salonForm.phone}
                          onChange={(e) => setSalonForm({ ...salonForm, phone: e.target.value })}
                          className="w-full bg-card border border-border-light text-text-primary rounded-xl px-4 py-3 focus:outline-none focus:border-accent-gold/50 transition-all text-sm"
                        />
                      ) : (
                        <p className="text-text-primary">{activeProvider?.phone || 'Not set'}</p>
                      )}
                    </div>
                    <div>
                      <label className="block text-sm font-medium text-text-secondary mb-2">Email</label>
                      {isEditingSalon ? (
                        <input
                          type="email"
                          value={salonForm.email}
                          onChange={(e) => setSalonForm({ ...salonForm, email: e.target.value })}
                          className="w-full bg-card border border-border-light text-text-primary rounded-xl px-4 py-3 focus:outline-none focus:border-accent-gold/50 transition-all text-sm"
                        />
                      ) : (
                        <p className="text-text-primary">{activeProvider?.email || 'Not set'}</p>
                      )}
                    </div>
                    <div className="sm:col-span-2">
                      <label className="block text-sm font-medium text-text-secondary mb-2">Website</label>
                      {isEditingSalon ? (
                        <input
                          type="url"
                          value={salonForm.website}
                          onChange={(e) => setSalonForm({ ...salonForm, website: e.target.value })}
                          className="w-full bg-card border border-border-light text-text-primary rounded-xl px-4 py-3 focus:outline-none focus:border-accent-gold/50 transition-all text-sm"
                        />
                      ) : (
                        <p className="text-text-primary">{activeProvider?.website || 'Add website'}</p>
                      )}
                    </div>
                    </div>
                  </section>

                  {/* Address and location */}
                  <section className="rounded-2xl border border-edge bg-panel p-4 sm:p-5 shadow-sm">
                    <div className="mb-4">
                      <h3 className="font-semibold text-ink">Address and location</h3>
                      <p className="text-xs text-ink-soft">Where customers find your {terminology.business.toLowerCase()}.</p>
                    </div>
                    <div className="grid gap-4 sm:grid-cols-2">
                    <div className="sm:col-span-2">
                      <label className="block text-sm font-medium text-text-secondary mb-2">Address</label>
                      {isEditingSalon ? (
                        <input
                          type="text"
                          value={salonForm.address}
                          onChange={(e) => setSalonForm({ ...salonForm, address: e.target.value })}
                          className="w-full bg-card border border-border-light text-text-primary rounded-xl px-4 py-3 focus:outline-none focus:border-accent-gold/50 transition-all text-sm"
                        />
                      ) : (
                        <p className="text-text-primary">{businessAddress || 'Add address'}</p>
                      )}
                    </div>
                    <div>
                      <label className="block text-sm font-medium text-text-secondary mb-2">City</label>
                      {isEditingSalon ? (
                        <input
                          type="text"
                          value={salonForm.city}
                          onChange={(e) => setSalonForm({ ...salonForm, city: e.target.value })}
                          className="w-full bg-card border border-border-light text-text-primary rounded-xl px-4 py-3 focus:outline-none focus:border-accent-gold/50 transition-all text-sm"
                        />
                      ) : (
                        <p className="text-text-primary">{businessCity || 'Not set'}</p>
                      )}
                    </div>
                    <div>
                      <label className="block text-sm font-medium text-text-secondary mb-2">Country</label>
                      {isEditingSalon ? (
                        <input
                          type="text"
                          value={salonForm.country}
                          onChange={(e) => setSalonForm({ ...salonForm, country: e.target.value })}
                          className="w-full bg-card border border-border-light text-text-primary rounded-xl px-4 py-3 focus:outline-none focus:border-accent-gold/50 transition-all text-sm"
                        />
                      ) : (
                        <p className="text-text-primary">{businessCountry || 'Not set'}</p>
                      )}
                    </div>
                    {isEditingSalon && (
                      <button
                        onClick={() => setShowLocationPicker(true)}
                        className="sm:col-span-2 w-full px-4 py-3 border border-edge bg-panel-2 rounded-xl text-sm font-medium text-ink transition-colors flex items-center justify-center gap-2 hover:bg-brand/10"
                      >
                        <MapPin className="w-4 h-4" />
                        Pick location on map
                      </button>
                    )}
                    </div>
                  </section>

                  {/* Business gallery */}
                  <section className="rounded-2xl border border-edge bg-panel p-4 sm:p-5 shadow-sm">
                    <div className="mb-4 flex flex-wrap items-start justify-between gap-3">
                      <div>
                        <h3 className="font-semibold text-ink">Business gallery</h3>
                        <p className="text-xs text-ink-soft">Showcase your work, space, team, or style. Removing a photo here keeps it in your Media Library.</p>
                      </div>
                      <div className="flex flex-wrap gap-2">
                        <MediaPicker target="gallery" after={()=>void apiClient.getGallery().then(page=>setGallery(page.data||[]))}/>
                        <Link
                          href={`/${businessSlug}/media`}
                          className="inline-flex items-center gap-1.5 rounded-lg border border-edge bg-panel-2 px-3 py-1.5 text-sm font-medium text-ink transition-colors hover:bg-brand/10"
                        >
                          Manage gallery
                          <ExternalLink className="h-3.5 w-3.5" aria-hidden />
                        </Link>
                      </div>
                    </div>

                    <div className="grid grid-cols-3 gap-3 sm:grid-cols-4">
                      {gallery.slice(0, 8).map((image) => (
                        <div key={image.id} className="group relative aspect-square overflow-hidden rounded-lg bg-panel-2">
                          <GalleryPreview id={image.id} url={image.url} alt={image.alt_text || 'Gallery image'} />
                          <button
                            type="button"
                            className="absolute inset-x-1 bottom-1 rounded bg-panel/95 px-1 py-1 text-xs font-medium text-ink shadow-sm"
                            onClick={() => setGalleryConfirm({ kind: image.url ? 'unpublish' : 'publish', id: image.id })}
                          >
                            {image.url ? 'Unpublish' : 'Publish'}
                          </button>
                          <button
                            type="button"
                            aria-label="Remove from gallery"
                            onClick={() => setGalleryConfirm({ kind: 'delete', id: image.id })}
                            className="absolute right-1.5 top-1.5 grid h-6 w-6 place-items-center rounded-full bg-panel/90 text-ink-soft opacity-0 transition-opacity hover:text-bad group-hover:opacity-100 focus:opacity-100"
                          >
                            <X className="h-3 w-3" aria-hidden />
                          </button>
                        </div>
                      ))}
                      <div className="flex aspect-square items-center justify-center rounded-lg border-2 border-dashed border-edge transition-colors hover:border-brand/50">
                        <input
                          type="file"
                          accept="image/*"
                          onChange={(e) => setGalleryFile(e.target.files?.[0] || null)}
                          className="hidden"
                          id="gallery-upload"
                        />
                        <label htmlFor="gallery-upload" className="flex cursor-pointer flex-col items-center gap-1 text-xs text-ink-mute">
                          <Plus className="h-5 w-5" aria-hidden />
                          <span>Add</span>
                        </label>
                      </div>
                    </div>

                    {galleryFile && (
                      <div className="mt-3 flex gap-3">
                        <button
                          onClick={handleGalleryUpload}
                          className="px-4 py-2 bg-gradient-to-r from-brand to-brand-2 text-on-brand rounded-lg text-sm font-semibold hover:opacity-90 transition-opacity"
                        >
                          Upload photo
                        </button>
                        <button
                          onClick={() => setGalleryFile(null)}
                          className="px-4 py-2 border border-edge bg-panel-2 text-ink-soft rounded-lg text-sm font-medium transition-colors hover:text-ink"
                        >
                          Cancel
                        </button>
                      </div>
                    )}

                    {galleryError && <p className="mt-3 text-sm text-bad">{galleryError}</p>}

                    {galleryConfirm && (
                      <ConfirmSheet
                        title={
                          galleryConfirm.kind === 'delete'
                            ? 'Remove this photo from your gallery?'
                            : galleryConfirm.kind === 'publish'
                              ? 'Publish this business image?'
                              : 'Unpublish this business image?'
                        }
                        description={
                          galleryConfirm.kind === 'delete'
                            ? 'Only this gallery placement is removed — the photo stays in your Media Library.'
                            : galleryConfirm.kind === 'publish'
                              ? 'This image becomes publicly visible. Do not publish customer photos here.'
                              : 'This image stops being publicly visible. It stays in your Media Library.'
                        }
                        confirmLabel={galleryConfirm.kind === 'delete' ? 'Remove' : galleryConfirm.kind === 'publish' ? 'Publish' : 'Unpublish'}
                        destructive={galleryConfirm.kind !== 'publish'}
                        onConfirm={runGalleryAction}
                        close={() => setGalleryConfirm(null)}
                      />
                    )}
                  </section>

                  {showLocationPicker && (
                    <div className="fixed inset-0 bg-black/80 backdrop-blur-sm z-50 flex items-center justify-center p-4 md:p-8">
                      <div className="w-full max-w-3xl max-h-[90vh] overflow-y-auto">
                        <LocationPicker
                          initialLocation={{
                            address: salonForm.address,
                            city: salonForm.city,
                            country: salonForm.country,
                            lat: salonForm.lat ? parseFloat(salonForm.lat) : undefined,
                            lng: salonForm.lng ? parseFloat(salonForm.lng) : undefined,
                          }}
                          brandColors={{
                            primary: brandExperience?.primary_color,
                            secondary: brandExperience?.secondary_color,
                            accent: brandExperience?.accent_color,
                          }}
                          onLocationSelect={(location) => {
                            setSalonForm({
                              ...salonForm,
                              address: location.address,
                              city: location.city,
                              country: location.country,
                              lat: location.lat.toString(),
                              lng: location.lng.toString(),
                            });
                            setShowLocationPicker(false);
                          }}
                          onCancel={() => setShowLocationPicker(false)}
                        />
                      </div>
                    </div>
                  )}

                  {isEditingSalon && (
                    <div className="flex gap-3 pt-4">
                      <button
                        onClick={handleSaveSalon}
                        className="px-4 py-2 bg-gradient-to-r from-brand to-brand-2 text-on-brand rounded-xl text-sm font-semibold hover:opacity-90 transition-opacity"
                      >
                        Save Changes
                      </button>
                      <button
                        onClick={() => {
                          setIsEditingSalon(false);
                          setSalonForm(salonFormFrom(activeProvider));
                        }}
                        className="px-4 py-2 bg-card border border-border-light text-text-primary rounded-xl text-sm font-medium hover:bg-panel-2 transition-colors"
                      >
                        Cancel
                      </button>
                    </div>
                  )}

                  {saveSuccess && (
                    <div className="flex items-center gap-2 text-emerald-400 text-sm">
                      <CheckCircle className="w-4 h-4" />
                      <span>Changes saved successfully</span>
                    </div>
                  )}
                </div>
              </motion.div>
            )}

            {activeTab === 'notifications' && (
              <motion.div
                initial={{ opacity: 0, x: 20 }}
                animate={{ opacity: 1, x: 0 }}
                className="space-y-6"
              >
                {[
                  { label: 'Email notifications for new bookings', key: 'emailBookings' },
                  { label: 'SMS notifications for reminders', key: 'smsReminders' },
                  { label: 'Push notifications for updates', key: 'pushUpdates' },
                  { label: 'Weekly summary reports', key: 'weeklyReports' },
                ].map((item) => (
                  <div key={item.key} className="flex items-center justify-between py-3 border-b border-border-light">
                    <span className="text-text-primary">{item.label}</span>
                    <GlassSwitch
                      checked={!!notificationSettings[item.key as keyof typeof notificationSettings]}
                      onCheckedChange={(v) => handlePrefChange(item.key, v)}
                      aria-label={item.label}
                    />
                  </div>
                ))}
              </motion.div>
            )}

            {activeTab === 'security' && (
              <motion.div
                initial={{ opacity: 0, x: 20 }}
                animate={{ opacity: 1, x: 0 }}
                className="space-y-5"
              >
                <div className="rounded-2xl border border-edge bg-panel p-5 shadow-sm">
                  <div className="flex items-start gap-4">
                    <div className="grid h-11 w-11 shrink-0 place-items-center rounded-xl bg-panel-2">
                      <Lock className="h-5 w-5 text-ink-mute" aria-hidden />
                    </div>
                    <div>
                      <h3 className="font-semibold text-ink">No security settings yet</h3>
                      <p className="mt-1 text-sm text-ink-soft">
                        Password changes, active sessions and two-factor authentication are not available in
                        this workspace yet. There is nothing to configure here, and your existing account
                        access is unchanged.
                      </p>
                    </div>
                  </div>
                </div>
              </motion.div>
            )}

            {activeTab === 'staff-roster' && (
              <motion.div
                initial={{ opacity: 0, x: 20 }}
                animate={{ opacity: 1, x: 0 }}
              >
                <StaffRosterTab />
              </motion.div>
            )}

            {activeTab === 'operating-hours' && (
              <motion.div
                initial={{ opacity: 0, x: 20 }}
                animate={{ opacity: 1, x: 0 }}
              >
                <OperatingHoursTab />
              </motion.div>
            )}

            {activeTab === 'holidays-closures' && (
              <motion.div
                initial={{ opacity: 0, x: 20 }}
                animate={{ opacity: 1, x: 0 }}
              >
                <ScheduleExceptionsTab />
              </motion.div>
            )}

            {activeTab === 'booking-rules' && (
              <motion.div
                initial={{ opacity: 0, x: 20 }}
                animate={{ opacity: 1, x: 0 }}
              >
                <BookingRulesTab />
              </motion.div>
            )}

            {activeTab === 'payment-methods' && (
              <motion.div
                initial={{ opacity: 0, x: 20 }}
                animate={{ opacity: 1, x: 0 }}
              >
                <PaymentMethodsTab />
              </motion.div>
            )}

            {activeTab === 'add-ons' && (
              <motion.div
                initial={{ opacity: 0, x: 20 }}
                animate={{ opacity: 1, x: 0 }}
              >
                <AddOnsTab />
              </motion.div>
            )}

            {activeTab === 'appearance' && (
              <motion.div
                initial={{ opacity: 0, x: 20 }}
                animate={{ opacity: 1, x: 0 }}
                className="space-y-6"
              >
                <div>
                  <label className="block text-text-secondary font-medium mb-3">Theme Preset</label>
                  <ThemeSwitcher />
                </div>

                <div>
                  <label className="block text-text-primary/70 font-medium mb-3">Accent Color</label>
                  <div className="flex gap-4">
                    {['var(--accent-gold)', 'var(--warn)', '#2F7A5C', '#6366F1'].map((color) => (
                      <button
                        key={color}
                        onClick={() => setAccentColor(color)}
                        className="w-10 h-10 rounded-full border-2 transition-all hover:scale-110"
                        style={{
                          backgroundColor: color,
                          borderColor: accentColor === color ? 'white' : 'transparent',
                        }}
                      />
                    ))}
                  </div>
                </div>
              </motion.div>
            )}

            {activeTab === 'branding' && (
              <motion.div
                initial={{ opacity: 0, x: 20 }}
                animate={{ opacity: 1, x: 0 }}
                className="space-y-6"
              >
                {/* Experience background — real preview of how it shapes the experience */}
                <div className="rounded-2xl border border-edge bg-panel p-4 sm:p-5 shadow-sm">
                  <div className="mb-4 flex flex-wrap items-start justify-between gap-3">
                    <div>
                      <h3 className="font-semibold text-ink">Experience background</h3>
                      <p className="text-xs text-ink-soft">This image shapes the visual world of your {terminology.business.toLowerCase()}’s digital experience.</p>
                    </div>
                    <div className="flex flex-wrap gap-2">
                      {brandExperience?.id && <MediaPicker target="background" entity={brandExperience.id} after={()=>void apiClient.get('/v1/brand-experience').then(data=>setBrandExperience(data.brand||data))}/>}
                      <input
                        type="file"
                        accept="image/*"
                        onChange={(e) => {
                          const file = e.target.files?.[0] || null;
                          setBackgroundImageFile(file);
                          if (file) {
                            const reader = new FileReader();
                            reader.onloadend = () => {
                              setBackgroundImagePreview(reader.result as string);
                            };
                            reader.readAsDataURL(file);
                          }
                        }}
                        className="hidden"
                        id="background-image-upload"
                      />
                      <label htmlFor="background-image-upload" className="cursor-pointer rounded-lg border border-edge bg-panel-2 px-3 py-1.5 text-sm font-medium text-ink transition-colors hover:bg-brand/10">
                        Change background
                      </label>
                      {backgroundImageFile && (
                        <>
                          <button
                            onClick={handleBackgroundImageUpload}
                            className="rounded-lg bg-gradient-to-r from-brand to-brand-2 px-3 py-1.5 text-sm font-semibold text-on-brand transition-opacity hover:opacity-90"
                          >
                            Save background
                          </button>
                          <button
                            onClick={() => {
                              setBackgroundImageFile(null);
                              setBackgroundImagePreview(null);
                            }}
                            className="rounded-lg border border-edge bg-panel-2 px-3 py-1.5 text-sm font-medium text-ink-soft transition-colors hover:text-ink"
                          >
                            Cancel
                          </button>
                        </>
                      )}
                    </div>
                  </div>

                  <div className="relative overflow-hidden rounded-xl border border-edge">
                    <div className="relative h-44 w-full sm:h-52">
                      {backgroundImagePreview ? (
                        <img src={backgroundImagePreview} alt="Background preview" className="h-full w-full object-cover" />
                      ) : brandExperience?.background_image ? (
                        <MediaImage src={brandExperience.background_image} alt="Experience background" className="h-full w-full object-cover" />
                      ) : (
                        <div
                          className="h-full w-full"
                          style={{
                            background: `linear-gradient(135deg, ${brandExperience?.primary_color || '#1f2937'}, ${brandExperience?.secondary_color || '#111827'})`,
                          }}
                        />
                      )}
                      <div className="absolute inset-0 bg-gradient-to-t from-black/70 via-black/10 to-black/20" />

                      {/* Theme colours reflected in the preview */}
                      <div className="absolute left-3 top-3 flex items-center gap-1.5 rounded-full bg-black/45 px-2.5 py-1 text-[11px] font-medium text-white backdrop-blur-sm">
                        {[brandExperience?.primary_color, brandExperience?.secondary_color, brandExperience?.accent_color].filter(Boolean).map((color) => (
                          <span key={color} className="h-2.5 w-2.5 rounded-full border border-white/40" style={{ backgroundColor: color }} />
                        ))}
                        Theme preview
                      </div>

                      <div className="absolute inset-x-0 bottom-0 flex items-end gap-3 p-4">
                        <div className="grid h-11 w-11 shrink-0 place-items-center overflow-hidden rounded-xl border border-white/30 bg-white/15">
                          {activeProvider?.logo_url ? (
                            <MediaImage src={activeProvider.logo_url} alt={`${businessName} logo`} className="h-full w-full object-cover" />
                          ) : (
                            <Building2 className="h-5 w-5 text-white" aria-hidden />
                          )}
                        </div>
                        <div className="min-w-0">
                          <p className="truncate font-display text-lg font-bold text-white drop-shadow-sm">{businessName || 'Your business'}</p>
                          <p className="truncate text-xs text-white/80">{businessCategory}</p>
                        </div>
                      </div>
                    </div>
                  </div>

                  <p className="mt-3 text-xs text-ink-mute">Changes apply across your customer-facing {terminology.business.toLowerCase()} experience.</p>
                </div>

                <div className="rounded-2xl border border-edge bg-panel p-4 sm:p-5 shadow-sm">
                  <div className="flex items-start gap-4">
                    <div className="grid h-11 w-11 shrink-0 place-items-center rounded-xl bg-warn/15">
                      <Globe className="h-5 w-5 text-warn" />
                    </div>
                    <div className="flex-1">
                      <h3 className="font-semibold text-ink">Advanced branding</h3>
                      <p className="text-sm text-ink-soft mb-3">Customize experience family, colors, fonts, and more.</p>
                      <Link
                        href={routes.settings + '/branding'}
                        className="inline-flex items-center gap-2 rounded-lg bg-gradient-to-r from-brand to-brand-2 px-4 py-2 text-sm font-semibold text-on-brand hover:opacity-90 transition-opacity"
                      >
                        Customize branding
                        <ChevronRight className="h-4 w-4" aria-hidden />
                      </Link>
                    </div>
                  </div>
                </div>
              </motion.div>
            )}

            {activeTab === 'locations' && (
              <motion.div
                initial={{ opacity: 0, x: 20 }}
                animate={{ opacity: 1, x: 0 }}
                className="space-y-4"
              >
                <div className="flex flex-wrap items-center justify-between gap-2">
                  {adaptiveWorkspace.canAccessGovernanceInSettings && (
                    <Link
                      href={`${ORGANIZATION_CONSOLE_ROUTE}/locations`}
                      className="text-xs font-medium text-accent-gold hover:underline"
                    >
                      Manage all in Console →
                    </Link>
                  )}
                </div>
                <div className="space-y-2.5">
                  {(activeProvider?.locations ?? []).map((loc: any) => (
                    <div
                      key={loc.id}
                      className="flex flex-wrap items-center justify-between gap-3 p-4 rounded-xl bg-panel border border-border-light"
                    >
                      <div className="min-w-0">
                        <div className="flex items-center gap-2">
                          <p className="text-sm font-semibold text-text-primary truncate">{loc.name}</p>
                          {loc.is_primary && (
                            <span className="px-2 py-0.5 rounded-full text-[10px] font-medium bg-accent-gold/15 text-accent-gold">
                              Primary
                            </span>
                          )}
                        </div>
                        <p className="text-xs text-text-secondary truncate mt-0.5">
                          {[loc.address, loc.city, loc.country].filter(Boolean).join(', ') || 'No address set'}
                        </p>
                      </div>
                      <button
                        type="button"
                        onClick={() =>
                          setConfigLocation({
                            ...loc,
                            provider_id: activeProvider?.id,
                            provider: activeProvider
                              ? {
                                  id: activeProvider.id,
                                  display_name: businessName,
                                  slug: activeProvider.slug,
                                }
                              : null,
                          })
                        }
                        className="px-3 py-1.5 rounded-lg bg-panel-2 border border-edge text-xs font-medium text-ink hover:border-brand transition-colors cursor-pointer"
                      >
                        Configure
                      </button>
                    </div>
                  ))}
                  {(!activeProvider?.locations || activeProvider.locations.length === 0) && (
                    <p className="text-sm text-text-secondary">No locations found for this business.</p>
                  )}
                </div>
              </motion.div>
            )}

            {activeTab === 'membership' && (
              <motion.div
                initial={{ opacity: 0, x: 20 }}
                animate={{ opacity: 1, x: 0 }}
                className="space-y-6"
              >
                <div className="bg-gradient-to-br from-accent-gold/10 via-accent-gold/5 to-transparent border border-accent-gold/25 rounded-xl p-6">
                  <div className="flex items-start gap-4">
                    <div className="w-12 h-12 rounded-xl bg-gradient-to-br from-accent-gold to-accent-gold-2 flex items-center justify-center flex-shrink-0">
                      <Crown className="w-6 h-6 text-black" />
                    </div>
                    <div className="flex-1">
                      <h3 className="text-text-primary font-semibold mb-1">Your Workspace</h3>
                      <p className="text-text-secondary text-sm mb-4">Manage your subscription, view usage, and upgrade your plan.</p>
                      <Link
                        href={routes.settings + '/membership'}
                        className="inline-flex items-center gap-2 px-4 py-2 bg-gradient-to-r from-brand to-brand-2 text-on-brand rounded-lg text-sm font-semibold hover:opacity-90 transition-opacity"
                      >
                        Manage Membership
                        <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                          <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M9 5l7 7-7 7" />
                        </svg>
                      </Link>
                    </div>
                  </div>
                </div>

                <div className="space-y-4">
                  <div className="flex items-center justify-between py-3 border-b border-border-light">
                    <div>
                      <p className="text-text-primary font-medium">Current Plan</p>
                      <p className="text-text-secondary text-xs">View your current subscription details</p>
                    </div>
                    <Link href={routes.settings + '/membership'} className="text-accent-gold text-sm font-medium hover:underline">
                      View Details →
                    </Link>
                  </div>

                  <div className="flex items-center justify-between py-3 border-b border-border-light">
                    <div>
                      <p className="text-text-primary font-medium">Usage & Limits</p>
                      <p className="text-text-secondary text-xs">Check your current usage against plan limits</p>
                    </div>
                    <Link href={routes.settings + '/membership'} className="text-accent-gold text-sm font-medium hover:underline">
                      View Usage →
                    </Link>
                  </div>

                  <div className="flex items-center justify-between py-3">
                    <div>
                      <p className="text-text-primary font-medium">Upgrade Plan</p>
                      <p className="text-text-secondary text-xs">Upgrade to access more features</p>
                    </div>
                    <Link href={routes.settings + '/membership'} className="text-accent-gold text-sm font-medium hover:underline">
                      Upgrade →
                    </Link>
                  </div>

                  {adaptiveWorkspace.canAccessGovernanceInSettings && (
                    <>
                      <div className="flex items-center justify-between py-3 border-t border-border-light">
                        <div>
                          <p className="text-text-primary font-medium">Organization Governance</p>
                          <p className="text-text-secondary text-xs">Manage organization ownership, people, and administration</p>
                        </div>
                        <Link href={ORGANIZATION_CONSOLE_ROUTE} className="text-accent-gold text-sm font-medium hover:underline">
                          Open Governance →
                        </Link>
                      </div>
                      <div className="flex items-center justify-between py-3 border-t border-border-light">
                        <div>
                          <p className="text-text-primary font-medium">Add Another Business</p>
                          <p className="text-text-secondary text-xs">Expand your organization with an additional business</p>
                        </div>
                        <button
                          type="button"
                          onClick={() => setIsAddBusinessOpen(true)}
                          className="text-accent-gold text-sm font-medium hover:underline cursor-pointer"
                        >
                          Add Business →
                        </button>
                      </div>
                    </>
                  )}
                </div>
              </motion.div>
            )}
          </div>
        </div>
      </div>

      {/* Success Toast */}
      <AnimatePresence>
        {saveSuccess && (
          <motion.div
            initial={{ opacity: 0, y: 50 }}
            animate={{ opacity: 1, y: 0 }}
            exit={{ opacity: 0, y: 50 }}
            className="fixed bottom-8 right-8 bg-green-500/20 border border-green-500/30 rounded-xl p-4 flex items-center gap-3"
          >
            <CheckCircle className="w-5 h-5 text-green-400" />
            <span className="text-green-400 font-medium">Settings saved successfully!</span>
          </motion.div>
        )}
      </AnimatePresence>
      <CreateBusinessModal
        open={isAddBusinessOpen}
        onClose={() => setIsAddBusinessOpen(false)}
      />
      <LocationConfigModal
        location={configLocation}
        onClose={() => setConfigLocation(null)}
        onUpdated={() => {
          void refreshUser();
        }}
      />
    </DashboardLayout>
  );
}

function GalleryPreview({ id, url, alt }: { id: string; url?: string; alt: string }) {
  const [preview, setPreview] = useState<string>();
  useEffect(() => {
    if (url) return;
    let current = true;
    let objectUrl: string | undefined;
    apiClient.galleryPreview(id).then(blob => {
      if (current) {
        objectUrl = URL.createObjectURL(blob);
        setPreview(objectUrl);
      }
    }).catch(() => { if (current) setPreview(undefined); });
    return () => {
      current = false;
      if (objectUrl) URL.revokeObjectURL(objectUrl);
    };
  }, [id, url]);
  return <MediaImage src={url || preview} alt={alt} className="size-full object-cover" />;
}
