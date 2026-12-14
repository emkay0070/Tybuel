'use client';

import { createContext, useContext, useState, useCallback, useEffect, useRef, ReactNode } from 'react';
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
  // Craft / display label captured in the team step (e.g. the profession
  // name). Purely a display value — never an authorization role.
  role: string;
  // The chosen profession from the DB-backed professions reference
  // (/api/v1/professions). Persisted to the specialist record on completion.
  profession_id?: string;
  // Explicit canonical assignment role (OWNER | MANAGER | SENIOR_SPECIALIST |
  // SPECIALIST | TRAINEE) chosen in the wizard. Server-validated strictly;
  // absent on drafts saved before this field existed.
  assignment_role?: string;
  // Free-text business-specific designation ("Senior Stylist"). Display only.
  job_title?: string;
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
//
// This list is the canonical scene vocabulary and MUST stay in sync with
// config('onboarding.scenes') on the backend: `current_scene` is validated
// against that list when persisted (PR-2 D9).
export const SCENES = [
  'welcome',
  'provider-identity',
  'provider-story',
  'provider-contact',
  'business-profile',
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
  'business-profile': 'salon',
  'provider-contact': 'salon',
  'services': 'services',
  'team': 'team',
  'workspace': 'wallet',
  'launch-preview': 'salon',
  'membership': 'membership',
};

// Fallback resume position for sessions persisted before `current_scene`
// existed: the legacy six-value `current_step` vocabulary is coarser than the
// scene list, so it maps to the first scene of that draft section (PR-2 D9 —
// legacy draft compatibility).
const LEGACY_STEP_TO_SCENE: Partial<Record<string, Scene>> = {
  'salon': 'provider-identity',
  'services': 'services',
  'team': 'team',
  'wallet': 'workspace',
  'membership': 'membership',
};

// Scene metadata for progress header
export const SCENE_META: Record<Scene, { label: string; group: string }> = {
  'welcome':           { label: 'Welcome',         group: 'Start' },
  'provider-identity': { label: 'Your brand',      group: 'Space' },
  'provider-story':    { label: 'Your story',      group: 'Space' },
  'business-profile':  { label: 'Business profile', group: 'Space' },
  'provider-contact':  { label: 'Contact',         group: 'Space' },
  'services':          { label: 'Services',        group: 'Services' },
  'team':              { label: 'Your team',       group: 'Team' },
  'workspace':         { label: 'Workspace',       group: 'Workspace' },
  'launch-preview':    { label: 'Preview',         group: 'Launch' },
  'membership':        { label: 'Plan',            group: 'Plan' },
  'celebration':       { label: 'Done!',           group: 'Done' },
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
  // True once the saved server-side draft has been fetched and applied (or
  // the fetch has definitively failed). Until then autosave is suspended so
  // the empty initial state can never overwrite a saved draft (PR-2 D1).
  hydrated: boolean;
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
  const [hydrated, setHydrated] = useState(false);
  const [loading, setLoading] = useState(false);
  const [isSaving, setIsSaving] = useState(false);
  const [showMobilePreview, setShowMobilePreview] = useState(false);

  // Debounce timer ref for autosave
  const saveTimer = useRef<ReturnType<typeof setTimeout> | null>(null);
  const slugTimer = useRef<ReturnType<typeof setTimeout> | null>(null);
  // Autosave stays disabled until the saved draft has been hydrated, so the
  // empty initial state can never overwrite a persisted draft (PR-2 D1).
  const autosaveEnabled = useRef(false);
  const hydratedRef = useRef(false);

  const scene = SCENES[sceneIndex];
  const totalScenes = SCENES.length;
  // Exclude welcome and celebration from progress calculation
  const progressScenes = SCENES.filter(s => s !== 'welcome' && s !== 'celebration');
  const progressIndex = progressScenes.indexOf(scene as (typeof progressScenes)[number]);
  const progress = progressIndex < 0 ? 0 : Math.round(((progressIndex + 1) / progressScenes.length) * 100);

  // ── Server-side rehydration (PR-2 D1 / D9) ────────────────────────────────
  // On mount, restore the saved draft (scene, all draft slices, identity,
  // location, team) BEFORE autosave is enabled. Autosave is gated on
  // `hydrated` so this empty initial state can never overwrite the saved
  // draft while the fetch is still in flight. An interrupted or failed fetch
  // still enables autosave (a fresh user must be able to start saving), and
  // any single failed save is retried on the next interaction by autoSave().
  useEffect(() => {
    let cancelled = false;

    (async () => {
      try {
        const session = await apiClient.getOnboardingSession();
        if (cancelled) return;

        if (session && !session.completed) {
          const draft = session.draft_data ?? {};

          // 1. Provider/identity/location slice (legacy 'salon' key, newer
          //    drafts may use 'business').
          const salon = draft.salon ?? draft.business ?? null;
          if (salon && typeof salon === 'object') {
            const restored: Partial<ProviderData> = {};
            const keys: (keyof ProviderData)[] = [
              'name', 'logo', 'logo_url', 'phone', 'email', 'address', 'lat',
              'lng', 'timezone', 'currency', 'description', 'vibe',
              'businessType', 'teamSize', 'branches', 'draftSlug',
            ];
            const salonRecord = salon as Record<string, unknown>;
            for (const key of keys) {
              if (salonRecord[key] !== undefined) {
                (restored as Record<string, unknown>)[key] = salonRecord[key];
              }
            }
            // Never let an empty persisted value clobber a live selection
            // (e.g. ?category=… resolved before hydration finished).
            if (typeof salon.category === 'string' && salon.category) {
              restored.category = salon.category;
            }
            if (typeof salon.providerType === 'string' && salon.providerType) {
              restored.providerType = salon.providerType;
            }

            setProviderDataState(prev => {
              const merged = { ...prev, ...restored };
              // Slug availability is a live check, never restored.
              merged.slugAvailable = null;
              return merged;
            });
          }

          // 2. Team, services, workspace (opening hours) slices.
          if (Array.isArray(draft.team)) setStaffState(draft.team);
          if (Array.isArray(draft.services)) setServicesState(draft.services);
          if (draft.wallet && typeof draft.wallet === 'object') {
            setWorkspaceDataState(prev => ({ ...prev, ...draft.wallet }));
          }

          // 3. Membership selection.
          if (draft.membership && typeof draft.membership === 'object') {
            const planId = (draft.membership as { plan_id?: string }).plan_id;
            if (planId) setSelectedPlanId(planId);
          }

          // 4. Resume position: canonical scene id first; fall back to the
          //    legacy step vocabulary for drafts saved before it existed.
          const sceneId = typeof session.current_scene === 'string'
            ? session.current_scene
            : LEGACY_STEP_TO_SCENE[session.current_step as string];
          if (sceneId) {
            const idx = (SCENES as readonly string[]).indexOf(sceneId);
            if (idx >= 0) setSceneIndex(idx);
          }
        }
      } catch {
        // No saved session (or the request failed): start fresh. Autosave is
        // still enabled below so a brand-new user can begin immediately.
      } finally {
        if (!cancelled) {
          hydratedRef.current = true;
          setHydrated(true);
          autosaveEnabled.current = true;
        }
      }
    })();

    return () => {
      cancelled = true;
    };
  }, []);

  // ── Resume cursor persistence (PR-2 D9) ───────────────────────────────────
  // Every scene change is persisted server-side so a refresh resumes on the
  // same scene. Fire-and-forget: a failed cursor write only costs the exact
  // resume position on the next refresh, never draft data.
  useEffect(() => {
    if (!hydrated) return;
    const sceneId = SCENES[sceneIndex];
    apiClient.saveOnboardingScene(sceneId).catch(() => {
      // Silent — see above; draft autosave is independent of the cursor.
    });
  }, [sceneIndex, hydrated]);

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
    const nextData = { ...data };
    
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
        hydrated,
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
