'use client';

import { createContext, useContext, useState, useCallback, useRef, ReactNode } from 'react';
import { apiClient } from '@/lib/api-client';

interface ProviderData {
  name: string;
  logo?: string;
  logo_url?: string;
  phone: string;
  email: string;
  address: string;
  lat?: number;
  lng?: number;
  timezone: string;
  currency: string;
  description: string;
  providerType: string; // Canonical key from the selected business category; empty until selected
  category: string; // Now stores category slug instead of category name
  vibe: string;
  businessType: string;
  teamSize: string;
  branches: string;
  draftSlug: string;
  slugAvailable: boolean | null;
}

interface StaffMember {
  id: string;
  name: string;
  // Craft / display label captured in the team step (e.g. "Stylist"). The
  // backend normalizes it to the canonical assignment role; it is never an
  // authorization role.
  role: string;
  // The chosen profession from the DB-backed professions reference
  // (/api/v1/professions). Persisted to the specialist record on completion.
  profession_id?: string;
  phone: string;
  // Optional throughout the contract: the backend persists email as nullable
  // and onboarding never requires it.
  email?: string;
  photo?: string;
}

interface Service {
  id: string;
  name: string;
  category: string;
  price: number | string;
  duration: number;
  enabled: boolean;
}

interface WorkspaceData {
  workingDays: string[];
  openingHours: { [key: string]: { open: string; close: string } };
  appointmentDuration: number;
  paymentMethods: string[];
}

// All flat scenes in order. The business type is chosen before the account is
// created (register screen) and carried in as `?category=<slug>`, so there is
// no second, in-onboarding category step here.
export const SCENES = [
  'welcome',
  'provider-identity',
  'provider-story',
  'provider-contact',
  'services',
  'team',
  'workspace',
  'launch-preview',
  'membership',
  'celebration',
] as const;

export type Scene = typeof SCENES[number];

// Which backend step each scene belongs to (for draft saving)
const SCENE_TO_DRAFT_STEP: Partial<Record<Scene, string>> = {
  'provider-identity': 'salon',
  'provider-story': 'salon',
  'provider-contact': 'salon',
  'services': 'services',
  'team': 'team',
  'workspace': 'wallet',
  'launch-preview': 'salon',
  'membership': 'membership',
};

// Scene metadata for progress header
export const SCENE_META: Record<Scene, { label: string; group: string }> = {
  'welcome':           { label: 'Welcome',      group: 'Start' },
  'provider-identity': { label: 'Your brand',   group: 'Space' },
  'provider-story':    { label: 'Your story',   group: 'Space' },
  'provider-contact':  { label: 'Contact',      group: 'Space' },
  'services':          { label: 'Services',     group: 'Services' },
  'team':              { label: 'Your team',    group: 'Team' },
  'workspace':         { label: 'Workspace',    group: 'Workspace' },
  'launch-preview':    { label: 'Preview',      group: 'Launch' },
  'membership':        { label: 'Plan',         group: 'Plan' },
  'celebration':       { label: 'Done!',        group: 'Done' },
};

interface OnboardingContextType {
  scene: Scene;
  sceneIndex: number;
  totalScenes: number;
  progress: number;
  providerData: ProviderData;
  staff: StaffMember[];
  services: Service[];
  workspaceData: WorkspaceData;
  selectedPlanId: string | null;
  loading: boolean;
  isSaving: boolean;
  goNext: () => void;
  goPrev: () => void;
  nextStep: () => void;
  prevStep: () => void;
  setProviderData: (data: ProviderData) => void;
  setStaff: (staff: StaffMember[]) => void;
  setServices: (services: Service[]) => void;
  setWorkspaceData: (data: WorkspaceData) => void;
  setSelectedPlanId: (planId: string | null) => void;
  autoSave: (step: string, data: any) => void;
  completeOnboarding: () => Promise<any>;
  resetOnboarding: () => void;
  showMobilePreview: boolean;
  setShowMobilePreview: (show: boolean) => void;
}

const OnboardingContext = createContext<OnboardingContextType | undefined>(undefined);

const defaultProviderData: ProviderData = {
  name: '',
  phone: '',
  email: '',
  address: '',
  timezone: 'Africa/Kampala',
  currency: 'UGX',
  description: '',
  providerType: '',
  category: '',
  vibe: '',
  businessType: '',
  teamSize: '',
  branches: 'one',
  draftSlug: '',
  slugAvailable: null,
};

const defaultWorkspaceData: WorkspaceData = {
  workingDays: ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'],
  openingHours: {
    monday:    { open: '09:00', close: '18:00' },
    tuesday:   { open: '09:00', close: '18:00' },
    wednesday: { open: '09:00', close: '18:00' },
    thursday:  { open: '09:00', close: '18:00' },
    friday:    { open: '09:00', close: '18:00' },
    saturday:  { open: '09:00', close: '18:00' },
    sunday:    { open: '09:00', close: '18:00' },
  },
  appointmentDuration: 30,
  paymentMethods: ['cash'],
};

export function OnboardingProvider({ children }: { children: ReactNode }) {
  const [sceneIndex, setSceneIndex] = useState(0);
  const [providerData, setProviderDataState] = useState<ProviderData>(defaultProviderData);
  const [staff, setStaffState] = useState<StaffMember[]>([]);
  const [services, setServicesState] = useState<Service[]>([]);
  const [workspaceData, setWorkspaceDataState] = useState<WorkspaceData>(defaultWorkspaceData);
  const [selectedPlanId, setSelectedPlanId] = useState<string | null>(null);
  const [loading, setLoading] = useState(false);
  const [isSaving, setIsSaving] = useState(false);
  const [showMobilePreview, setShowMobilePreview] = useState(false);

  // Debounce timer ref for autosave
  const saveTimer = useRef<ReturnType<typeof setTimeout> | null>(null);
  const slugTimer = useRef<ReturnType<typeof setTimeout> | null>(null);
  const autosaveEnabled = useRef(true);

  const scene = SCENES[sceneIndex];
  const totalScenes = SCENES.length;
  // Exclude welcome and celebration from progress calculation
  const progressScenes = SCENES.filter(s => s !== 'welcome' && s !== 'celebration');
  const progressIndex = progressScenes.indexOf(scene as any);
  const progress = progressIndex < 0 ? 0 : Math.round(((progressIndex + 1) / progressScenes.length) * 100);

  // Debounced autosave — fires 800ms after the last call
  const autoSave = useCallback((step: string, data: any) => {
    if (!autosaveEnabled.current) return;
    if (saveTimer.current) clearTimeout(saveTimer.current);
    saveTimer.current = setTimeout(async () => {
      if (!autosaveEnabled.current) return;
      try {
        setIsSaving(true);
        await apiClient.saveOnboardingDraft(step, data);
      } catch {
        // Silent fail — we'll save again on next interaction
      } finally {
        setIsSaving(false);
      }
    }, 800);
  }, []);

  // Setters with autosave built in
  const setProviderData = useCallback((data: ProviderData) => {
    let nextData = { ...data };
    
    // Check if name changed to derive slug
    if (nextData.name !== providerData.name) {
      const derivedSlug = nextData.name.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/(^-|-$)+/g, '');
      nextData.draftSlug = derivedSlug;
      nextData.slugAvailable = null;
      
      if (slugTimer.current) clearTimeout(slugTimer.current);
      if (derivedSlug && derivedSlug.length >= 3) {
        slugTimer.current = setTimeout(async () => {
          try {
            const res = await apiClient.checkSlug(derivedSlug);
            setProviderDataState(prev => ({
              ...prev,
              slugAvailable: res.available,
              draftSlug: res.available ? derivedSlug : (res.suggestions?.[0] || derivedSlug + '-1')
            }));
          } catch (e) {
            console.error('Failed to check slug', e);
          }
        }, 600);
      }
    }
    
    setProviderDataState(nextData);
    autoSave('salon', nextData);
  }, [autoSave, providerData.name]);

  const setStaff = useCallback((newStaff: StaffMember[]) => {
    setStaffState(newStaff);
    autoSave('team', newStaff);
  }, [autoSave]);

  const setServices = useCallback((newServices: Service[]) => {
    setServicesState(newServices);
    autoSave('services', newServices);
  }, [autoSave]);

  const setWorkspaceData = useCallback((data: WorkspaceData) => {
    setWorkspaceDataState(data);
    autoSave('wallet', data);
  }, [autoSave]);

  const goNext = useCallback(() => {
    setSceneIndex(prev => Math.min(prev + 1, SCENES.length - 1));
  }, []);

  const goPrev = useCallback(() => {
    setSceneIndex(prev => Math.max(prev - 1, 0));
  }, []);

  const resetOnboarding = useCallback(() => {
    setSceneIndex(0);
    setProviderDataState(defaultProviderData);
    setStaffState([]);
    setServicesState([]);
    setWorkspaceDataState(defaultWorkspaceData);
    setSelectedPlanId(null);
  }, []);

  const completeOnboarding = useCallback(async () => {
    setLoading(true);
    autosaveEnabled.current = false;
    if (saveTimer.current) {
      clearTimeout(saveTimer.current);
      saveTimer.current = null;
    }

    try {
      // Final sync of membership plan
      await apiClient.saveOnboardingDraft('membership', { plan_id: selectedPlanId });
      const result = await apiClient.completeOnboarding();
      return result;
    } catch (error) {
      autosaveEnabled.current = true;
      throw error;
    } finally {
      setLoading(false);
    }
  }, [selectedPlanId]);

  return (
    <OnboardingContext.Provider
      value={{
        scene,
        sceneIndex,
        totalScenes,
        progress,
        providerData,
        staff,
        services,
        workspaceData,
        selectedPlanId,
        loading,
        isSaving,
        goNext,
        goPrev,
        nextStep: goNext,
        prevStep: goPrev,
        setProviderData,
        setStaff,
        setServices,
        setWorkspaceData,
        setSelectedPlanId,
        autoSave,
        completeOnboarding,
        resetOnboarding,
        showMobilePreview,
        setShowMobilePreview,
      }}
    >
      {children}
    </OnboardingContext.Provider>
  );
}

export function useOnboarding() {
  const context = useContext(OnboardingContext);
  if (context === undefined) {
    throw new Error('useOnboarding must be used within an OnboardingProvider');
  }
  return context;
}
