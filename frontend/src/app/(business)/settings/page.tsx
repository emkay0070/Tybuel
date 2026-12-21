'use client';

import { useState, useEffect } from 'react';
import { useQuery, useMutation } from '@tanstack/react-query';
import { apiClient } from '@/lib/api-client';
import { Settings, User, Bell, Lock, Globe, Palette, Save, CheckCircle, Crown, ChevronRight, Sparkles, Clock, ShieldAlert, CreditCard, Users, CalendarDays } from 'lucide-react';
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
import { useRouter } from 'next/navigation';
import { useRole } from '@/contexts/RoleContext';
import { Avatar } from '@/components/ui/Avatar';
import ThemeSwitcher from '@/components/ThemeSwitcher';
import OnboardingChecklist from '@/components/dashboard/OnboardingChecklist';
import ScheduleMigrationBanner from '@/components/settings/ScheduleMigrationBanner';
export default function SettingsPage() {
  const { user, providerId, providerSlug, activeProvider, isLoading } = useRole();
  const router = useRouter();
  const [activeTab, setActiveTab] = useState('profile');
  const [saveSuccess, setSaveSuccess] = useState(false);
  const [accentColor, setAccentColor] = useState('#FFD700');
  const [notificationSettings, setNotificationSettings] = useState({
    emailBookings: true,
    smsReminders: true,
    pushUpdates: false,
    weeklyReports: true,
  });

  // Redirect to slug-based URL if user has salon assignment
  useEffect(() => {
    if (isLoading) {
      // Wait for RoleContext to load
      return;
    }

    if (activeProvider?.slug) {
      console.log('[SettingsPage] Redirecting to slug-based URL:', activeProvider.slug);
      router.push(`/${activeProvider.slug}/settings`);
    } else if (providerSlug) {
      console.log('[SettingsPage] Redirecting to slug-based URL (fallback):', providerSlug);
      router.push(`/${providerSlug}/settings`);
    } else {
      console.warn('[SettingsPage] No active provider found, showing settings');
    }
  }, [activeProvider, providerSlug, isLoading, router]);

  const { data: prefData } = useQuery({
    queryKey: ['notification-preferences'],
    queryFn: () => apiClient.getNotificationPreferences(),
    enabled: !!providerId,
  });

  useEffect(() => {
    if (prefData?.preferences) {
      setNotificationSettings(prefData.preferences);
    }
  }, [prefData]);

  const updatePrefsMutation = useMutation({
    mutationFn: (newPrefs: any) => apiClient.updateNotificationPreferences(newPrefs),
  });

  const handlePrefChange = (key: string, value: boolean) => {
    const newPrefs = { ...notificationSettings, [key]: value };
    setNotificationSettings(newPrefs);
    updatePrefsMutation.mutate(newPrefs);
  };
  
  const { theme: nextTheme, setTheme: setNextTheme } = useNextTheme();

  const tabs = [
    { id: 'profile', label: 'Profile', icon: User },
    { id: 'notifications', label: 'Notifications', icon: Bell },
    { id: 'security', label: 'Security', icon: Lock },
    { id: 'appearance', label: 'Appearance', icon: Palette },
    { id: 'operating-hours', label: 'Operating Hours', icon: Clock },
    { id: 'holidays-closures', label: 'Holidays & Closures', icon: CalendarDays },
    { id: 'booking-rules', label: 'Booking Rules', icon: ShieldAlert },
    { id: 'payment-methods', label: 'Payment Methods', icon: CreditCard },
    { id: 'staff-roster', label: 'Staff Roster', icon: Users },
    { id: 'branding', label: 'Branding', icon: Globe },
    { id: 'membership', label: 'Membership', icon: Crown },
    { id: 'add-ons', label: 'Add-ons & Credits', icon: Sparkles },
  ];

  const SettingRow = ({ label, value, onClick }: { label: string, value?: string, onClick?: () => void }) => (
    <div 
      onClick={onClick}
      className={`flex items-center justify-between py-4 border-b border-edge-soft last:border-0 group ${onClick ? 'cursor-pointer hover:bg-panel-2/40 -mx-4 px-4 transition-colors' : ''}`}
    >
      <span className="text-sm font-medium text-ink/90">{label}</span>
      <div className="flex items-center gap-3">
        {value && <span className="text-sm text-ink-soft">{value}</span>}
        {onClick && <ChevronRight className="w-4 h-4 text-ink-soft/50 group-hover:text-ink/70 transition-colors" />}
      </div>
    </div>
  );

  return (
    <DashboardLayout>
      <div className="max-w-[1000px] mx-auto overflow-x-hidden font-sans">
        <div className="mb-6">
          <h1 className="text-3xl font-semibold text-ink tracking-tight mb-6">Settings</h1>
          <ScheduleMigrationBanner />
          <OnboardingChecklist variant="full" />
        </div>

        <div className="flex flex-col md:flex-row gap-10 items-start">
          {/* Sidebar */}
          <div className="w-full md:w-[220px] flex-shrink-0">
            <div className="flex flex-col gap-1">
              {tabs.map((tab) => (
                <button
                  key={tab.id}
                  onClick={() => setActiveTab(tab.id)}
                  className={`w-full flex items-center gap-3 px-3 py-2.5 rounded-lg transition-colors text-sm ${
                    activeTab === tab.id
                      ? 'bg-panel-2 text-ink font-medium'
                      : 'text-ink-soft hover:bg-panel-2/40 hover:text-ink'
                  }`}
                >
                  <tab.icon className={`w-4 h-4 shrink-0 ${activeTab === tab.id ? 'text-brand-ink' : 'text-ink-soft/70'}`} />
                  <span>{tab.label}</span>
                </button>
              ))}
            </div>
          </div>

          {/* Content */}
          <div className="flex-1 min-w-0 w-full">
            {activeTab === 'profile' && (
              <motion.div
                initial={{ opacity: 0, y: 10 }}
                animate={{ opacity: 1, y: 0 }}
                className="space-y-8"
              >
                <div>
                  <h2 className="text-lg font-medium text-ink mb-1">Your Profile</h2>
                  <p className="text-sm text-ink-soft mb-6">Manage your personal information and identity.</p>
                  
                  <div className="flex items-center gap-6 py-6 border-b border-edge-soft">
                    <Avatar 
                      name={user?.name || 'User'} 
                      size="2xl" 
                      shape="circle" 
                    />
                    <div>
                      <div className="flex gap-3 mt-1">
                        <button className="px-4 py-2 bg-panel-2/60 hover:bg-panel-2 border border-edge rounded-lg text-sm font-medium text-ink transition-colors">
                          Upload new picture
                        </button>
                        <button className="px-4 py-2 text-ink-soft hover:text-bad text-sm font-medium transition-colors">
                          Remove
                        </button>
                      </div>
                    </div>
                  </div>

                  <div className="mt-2">
                    <SettingRow label="Full Name" value={user?.name || 'Not provided'} onClick={() => {}} />
                    <SettingRow label="Email Address" value={user?.email || 'Not provided'} onClick={() => {}} />
                    <SettingRow label="Phone Number" value={user?.phone || 'Add phone number'} onClick={() => {}} />
                    <SettingRow label="Role" value={user?.role || 'Owner'} />
                  </div>
                </div>
              </motion.div>
            )}

            {activeTab === 'notifications' && (
              <motion.div
                initial={{ opacity: 0, x: 20 }}
                animate={{ opacity: 1, x: 0 }}
                className="space-y-6"
              >
                <h2 className="text-xl font-semibold text-ink mb-6">Notification Settings</h2>
                
                {[
                  { label: 'Email notifications for new bookings', key: 'emailBookings' },
                  { label: 'SMS notifications for reminders', key: 'smsReminders' },
                  { label: 'Push notifications for updates', key: 'pushUpdates' },
                  { label: 'Weekly summary reports', key: 'weeklyReports' },
                ].map((item) => (
                  <div key={item.key} className="flex items-center justify-between py-3 border-b border-edge-soft">
                    <span className="text-ink">{item.label}</span>
                    <button
                      onClick={() => handlePrefChange(item.key, !notificationSettings[item.key as keyof typeof notificationSettings])}
                      className={`w-12 h-6 rounded-full transition-colors flex items-center p-0.5 ${
                        notificationSettings[item.key as keyof typeof notificationSettings] ? 'bg-brand' : 'bg-panel-2 border border-edge'
                      }`}
                    >
                        <div
                          className={`w-5 h-5 rounded-full transition-transform shadow-sm ${
                            notificationSettings[item.key as keyof typeof notificationSettings] ? 'translate-x-6 bg-on-brand' : 'translate-x-0.5 bg-ink-soft'
                          }`}
                        />
                      </button>
                    </div>
                  ))}
                </motion.div>
              )}

              {activeTab === 'security' && (
                <motion.div
                  initial={{ opacity: 0, x: 20 }}
                  animate={{ opacity: 1, x: 0 }}
                  className="space-y-6"
                >
                  <h2 className="text-xl font-semibold text-ink mb-6">Security Settings</h2>
                  
                  <div>
                    <label className="block text-ink/70 font-medium mb-2">Current Password</label>
                    <input
                      type="password"
                      className="w-full px-4 py-3 bg-panel border border-edge-soft rounded-xl text-ink focus:outline-none focus:border-brand/40 transition-colors"
                    />
                  </div>

                  <div>
                    <label className="block text-ink/70 font-medium mb-2">New Password</label>
                    <input
                      type="password"
                      className="w-full px-4 py-3 bg-panel border border-edge-soft rounded-xl text-ink focus:outline-none focus:border-brand/40 transition-colors"
                    />
                  </div>

                  <div>
                    <label className="block text-ink/70 font-medium mb-2">Confirm New Password</label>
                    <input
                      type="password"
                      className="w-full px-4 py-3 bg-panel border border-edge-soft rounded-xl text-ink focus:outline-none focus:border-brand/40 transition-colors"
                    />
                  </div>

                  <button 
                    onClick={() => {
                      setSaveSuccess(true);
                      setTimeout(() => setSaveSuccess(false), 2000);
                    }}
                    className="flex items-center gap-2 px-6 py-3 bg-gradient-to-r from-brand to-brand-2 text-on-brand rounded-xl font-medium hover:opacity-90 transition-opacity"
                  >
                    <Save className="w-5 h-5" />
                    Update Password
                  </button>
                </motion.div>
              )}

              {activeTab === 'appearance' && (
                <motion.div
                  initial={{ opacity: 0, x: 20 }}
                  animate={{ opacity: 1, x: 0 }}
                  className="space-y-6"
                >
                  <h2 className="text-xl font-semibold text-ink mb-6">Appearance Settings</h2>

                  <div>
                    <label className="block text-ink-soft font-medium mb-3">Theme Preset</label>
                    <ThemeSwitcher />
                  </div>

                  <div>
                    <label className="block text-ink/70 font-medium mb-3">Accent Color</label>
                    <div className="flex gap-4">
                      {['#FFD700', '#FF622B', '#2F7A5C', '#6366F1'].map((color) => (
                        <button
                          key={color}
                          onClick={() => setAccentColor(color)}
                          className="w-10 h-10 rounded-full border-2 transition-all hover:scale-110"
                          style={{
                            backgroundColor: color,
                            borderColor: accentColor === color ? 'var(--ink)' : 'transparent',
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
                  <h2 className="text-xl font-semibold text-ink mb-6">Business Branding</h2>

                  <div className="bg-gradient-to-br from-brand/10 via-brand/5 to-transparent border border-brand/25 rounded-xl p-6">
                    <div className="flex items-start gap-4">
                      <div className="w-12 h-12 rounded-xl bg-gradient-to-br from-brand to-brand-2 flex items-center justify-center flex-shrink-0">
                        <Globe className="w-6 h-6 text-on-brand" />
                      </div>
                      <div className="flex-1">
                        <h3 className="text-ink font-semibold mb-1">Brand Experience</h3>
                        <p className="text-ink-soft text-sm mb-4">Customize your business visual identity with colors, fonts, and experience families.</p>
                        <Link
                          href="/settings/branding"
                          className="inline-flex items-center gap-2 px-4 py-2 bg-gradient-to-r from-brand to-brand-2 text-on-brand rounded-lg text-sm font-semibold hover:opacity-90 transition-opacity"
                        >
                          Customize Branding
                          <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M9 5l7 7-7 7" />
                          </svg>
                        </Link>
                      </div>
                    </div>
                  </div>

                  <div className="space-y-4">
                    <div className="flex items-center justify-between py-3 border-b border-edge-soft">
                      <div>
                        <p className="text-ink font-medium">Experience Family</p>
                        <p className="text-ink-soft text-xs">Choose your design language</p>
                      </div>
                      <Link href="/settings/branding" className="text-brand-ink text-sm font-medium hover:underline">
                        Customize →
                      </Link>
                    </div>

                    <div className="flex items-center justify-between py-3 border-b border-edge-soft">
                      <div>
                        <p className="text-ink font-medium">Brand Colors</p>
                        <p className="text-ink-soft text-xs">Primary, secondary, and accent colors</p>
                      </div>
                      <Link href="/settings/branding" className="text-brand-ink text-sm font-medium hover:underline">
                        Customize →
                      </Link>
                    </div>

                    <div className="flex items-center justify-between py-3 border-b border-edge-soft">
                      <div>
                        <p className="text-ink font-medium">Typography</p>
                        <p className="text-ink-soft text-xs">Heading and body fonts</p>
                      </div>
                      <Link href="/settings/branding" className="text-brand-ink text-sm font-medium hover:underline">
                        Customize →
                      </Link>
                    </div>

                    <div className="flex items-center justify-between py-3 border-b border-edge-soft">
                      <div>
                        <p className="text-ink font-medium">Logo & Images</p>
                        <p className="text-ink-soft text-xs">Upload your business logo and background</p>
                      </div>
                      <Link href="/settings/branding" className="text-brand-ink text-sm font-medium hover:underline">
                        Customize →
                      </Link>
                    </div>

                    <div className="flex items-center justify-between py-3">
                      <div>
                        <p className="text-ink font-medium">White Label</p>
                        <p className="text-ink-soft text-xs">Customize logo, colors and branding</p>
                      </div>
                      <Link href="/settings/branding" className="text-brand-ink text-sm font-medium hover:underline">
                        Customize →
                      </Link>
                    </div>
                  </div>
                </motion.div>
              )}

              {activeTab === 'membership' && (
                <motion.div
                  initial={{ opacity: 0, x: 20 }}
                  animate={{ opacity: 1, x: 0 }}
                  className="space-y-6"
                >
                  <h2 className="text-xl font-semibold text-ink mb-6">Membership & Billing</h2>

                  <div className="bg-gradient-to-br from-brand/10 via-brand/5 to-transparent border border-brand/25 rounded-xl p-6">
                    <div className="flex items-start gap-4">
                      <div className="w-12 h-12 rounded-xl bg-gradient-to-br from-brand to-brand-2 flex items-center justify-center flex-shrink-0">
                        <Crown className="w-6 h-6 text-on-brand" />
                      </div>
                      <div className="flex-1">
                        <h3 className="text-ink font-semibold mb-1">Your Workspace</h3>
                        <p className="text-ink-soft text-sm mb-4">Manage your subscription, view usage, and upgrade your plan.</p>
                        <Link
                          href="/settings/membership"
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
                    <div className="flex items-center justify-between py-3 border-b border-edge-soft">
                      <div>
                        <p className="text-ink font-medium">Current Plan</p>
                        <p className="text-ink-soft text-xs">View your current subscription details</p>
                      </div>
                      <Link href="/settings/membership" className="text-brand-ink text-sm font-medium hover:underline">
                        View →
                      </Link>
                    </div>

                    <div className="flex items-center justify-between py-3 border-b border-edge-soft">
                      <div>
                        <p className="text-ink font-medium">Usage & Limits</p>
                        <p className="text-ink-soft text-xs">Monitor your resource usage</p>
                      </div>
                      <Link href="/settings/membership" className="text-brand-ink text-sm font-medium hover:underline">
                        View →
                      </Link>
                    </div>

                    <div className="flex items-center justify-between py-3 border-b border-edge-soft">
                      <div>
                        <p className="text-ink font-medium">Billing History</p>
                        <p className="text-ink-soft text-xs">View past invoices and payments</p>
                      </div>
                      <Link href="/settings/membership" className="text-brand-ink text-sm font-medium hover:underline">
                        View →
                      </Link>
                    </div>

                    <div className="flex items-center justify-between py-3">
                      <div>
                        <p className="text-ink font-medium">Payment Methods</p>
                        <p className="text-ink-soft text-xs">Manage your payment options</p>
                      </div>
                      <Link href="/settings/membership" className="text-brand-ink text-sm font-medium hover:underline">
                        View →
                      </Link>
                    </div>
                  </div>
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

              {activeTab === 'staff-roster' && (
                <motion.div
                  initial={{ opacity: 0, x: 20 }}
                  animate={{ opacity: 1, x: 0 }}
                >
                  <StaffRosterTab />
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
            className="fixed bottom-8 right-8 bg-ok/20 border border-ok/30 rounded-xl p-4 flex items-center gap-3"
          >
            <CheckCircle className="w-5 h-5 text-ok" />
            <span className="text-ok font-medium">Settings saved successfully!</span>
          </motion.div>
        )}
      </AnimatePresence>
    </DashboardLayout>
  );
}
