'use client';

import { useState, useEffect, useMemo } from 'react';
import { motion } from 'framer-motion';
import { X, CheckCircle2, ChevronRight, Scissors, Users, Calendar, Wallet, AlertCircle } from 'lucide-react';
import { useRouter } from 'next/navigation';
import Link from 'next/link';
import { apiClient } from '@/lib/api-client';
import { useCategory } from '@/contexts/CategoryContext';
import { useRole } from '@/contexts/RoleContext';
import { providerRoutes } from '@/lib/routes';

interface ChecklistItem {
  id: string;
  label: string;
  description: string;
  completed: boolean;
  action: string;
  icon: string; // Store icon name as string
}

const iconMap: Record<string, any> = {
  Scissors,
  Users,
  Calendar,
  Wallet,
  CreditCard,
};

interface OnboardingChecklistProps {
  variant?: 'full' | 'banner' | 'center';
}

export default function OnboardingChecklist({ variant = 'full' }: OnboardingChecklistProps) {
  const [checklist, setChecklist] = useState<ChecklistItem[]>([]);
  const [isVisible, setIsVisible] = useState(false);
  const [isLoading, setIsLoading] = useState(true);
  const router = useRouter();
  const { terminology } = useCategory();
  const { providerSlug, isLoading: isRoleLoading } = useRole();
  const routes = useMemo(() => providerRoutes(providerSlug), [providerSlug]);

  const defaultChecklist = useMemo<ChecklistItem[]>(() => [
    {
      id: 'salon',
      label: `${terminology.business} Created`,
      description: `Your ${terminology.business.toLowerCase()} profile is set up`,
      completed: false,
      action: `${routes.settings}?tab=salon-profile`,
      icon: 'Scissors',
    },
    {
      id: 'team',
      label: 'Team Added',
      description: `Add your ${terminology.specialistPlural.toLowerCase()}`,
      completed: false,
      action: routes.staff,
      icon: 'Users',
    },
    {
      id: 'services',
      label: 'Services Added',
      description: 'Configure your service menu',
      completed: false,
      action: routes.services,
      icon: 'Calendar',
    },
    {
      id: 'wallet',
      label: 'Configure Wallet',
      description: 'Set up payment methods',
      completed: false,
      action: `${routes.settings}?tab=payment-methods`,
      icon: 'Wallet',
    },
  ], [routes, terminology]);

  // Fetch onboarding status from backend
  useEffect(() => {
    if (isRoleLoading) return;

    const fetchOnboardingStatus = async () => {
      try {
        const session = await apiClient.getOnboardingSession();
        
        // Map backend status to checklist completion
        const updatedChecklist = defaultChecklist.map(item => {
          let completed = false;
          
          if (session.completed_steps?.includes(item.id)) {
            completed = true;
          }
          
          // Check specific conditions
          if (item.id === 'salon' && session.salon_created) {
            completed = true;
          }
          if (item.id === 'team' && session.team_added) {
            completed = true;
          }
          if (item.id === 'services' && session.services_added) {
            completed = true;
          }
          if (item.id === 'wallet' && session.wallet_configured) {
            completed = true;
          }
          if (item.id === 'booking' && session.first_booking_created) {
            completed = true;
          }
          
          return { ...item, completed };
        });
        
        setChecklist(updatedChecklist);
        
        // The onboarding wizard is authoritative. Once it is completed, do
        // not keep asking the owner to repeat optional setup or create a booking.
        const dismissed = localStorage.getItem('onboarding_checklist_dismissed');
        const allComplete = session.completed || updatedChecklist.every(item => item.completed);
        
        if (!dismissed && !allComplete) {
          setIsVisible(true);
        } else {
          setIsVisible(false);
        }
      } catch (error) {
        console.error('Failed to fetch onboarding status:', error);
        // Retain locally saved completion flags, but always use the canonical
        // task set and provider-scoped destinations above.
        const saved = localStorage.getItem('onboarding_checklist');
        let savedItems: ChecklistItem[] = [];
        try {
          savedItems = saved ? JSON.parse(saved) as ChecklistItem[] : [];
        } catch {
          savedItems = [];
        }
        const completedById = new Map(savedItems.map((item) => [item.id, item.completed]));
        const fallbackChecklist = defaultChecklist.map((item) => ({
          ...item,
          completed: completedById.get(item.id) ?? false,
        }));
        setChecklist(fallbackChecklist);
        const dismissed = localStorage.getItem('onboarding_checklist_dismissed');
        setIsVisible(!dismissed && !fallbackChecklist.every((item) => item.completed));
      } finally {
        setIsLoading(false);
      }
    };

    fetchOnboardingStatus();
  }, [defaultChecklist, isRoleLoading]);

  const handleDismiss = () => {
    setIsVisible(false);
    localStorage.setItem('onboarding_checklist_dismissed', 'true');
  };

  const handleItemClick = (item: ChecklistItem) => {
    if (!item.completed) {
      router.push(item.action);
    }
  };

  const completedCount = checklist.filter((item) => item.completed).length;
  const progress = checklist.length ? (completedCount / checklist.length) * 100 : 100;
  const nextAction = checklist.find((item) => !item.completed)?.action ?? routes.settings;

  const [isExpanded, setIsExpanded] = useState(true);

  if (isLoading || !isVisible || progress === 100) {
    return null;
  }

  if (variant === 'center') {
    // Compact form for the notification centre: progress + the steps still owed.
    const remaining = checklist.filter((item) => !item.completed);
    return (
      <div className="border-b border-edge-soft bg-warn/[0.06] p-3.5">
        <div className="flex items-start justify-between gap-3">
          <div className="flex items-start gap-2.5">
            <span className="grid size-7 shrink-0 place-items-center rounded-full bg-warn/15">
              <AlertCircle className="size-3.5 text-warn" />
            </span>
            <div className="min-w-0">
              <p className="text-sm font-semibold text-ink">Getting started</p>
              <p className="mt-0.5 text-xs text-ink-soft">
                {remaining.length} of {checklist.length} steps left · {Math.round(progress)}% complete
              </p>
            </div>
          </div>
          <button
            type="button"
            onClick={handleDismiss}
            aria-label="Dismiss getting started"
            className="rounded-lg p-1 text-ink-soft transition-colors hover:bg-panel-2 hover:text-ink cursor-pointer"
          >
            <X className="size-3.5" />
          </button>
        </div>

        <div className="mt-2.5 h-1.5 overflow-hidden rounded-full bg-panel-2">
          <motion.div
            initial={{ width: 0 }}
            animate={{ width: `${progress}%` }}
            transition={{ duration: 0.5, delay: 0.1 }}
            className="h-full bg-gradient-to-r from-gold to-amber-400"
          />
        </div>

        {remaining.length > 0 ? (
          <ul className="mt-2.5 space-y-1">
            {remaining.map((item) => {
              const Icon = iconMap[item.icon] || Scissors;
              return (
                <li key={item.id}>
                  <button
                    type="button"
                    onClick={() => handleItemClick(item)}
                    className="group flex w-full cursor-pointer items-center gap-2.5 rounded-xl px-2 py-2 text-left transition-colors hover:bg-panel-2"
                  >
                    <span className="grid size-6 shrink-0 place-items-center rounded-lg bg-warn/10 text-warn">
                      <Icon className="size-3.5" />
                    </span>
                    <span className="min-w-0 flex-1">
                      <span className="block truncate text-xs font-medium text-ink">{item.label}</span>
                      <span className="block truncate text-[11px] text-ink-soft">{item.description}</span>
                    </span>
                    <ChevronRight className="size-3.5 shrink-0 text-ink-mute transition-colors group-hover:text-ink" />
                  </button>
                </li>
              );
            })}
          </ul>
        ) : (
          <p className="mt-2.5 text-xs text-ink-soft">All steps complete — nothing left to set up.</p>
        )}
      </div>
    );
  }

  if (variant === 'banner') {
    return (
      <div className="relative w-full mb-5 bg-warn/10 border border-warn/30 rounded-2xl p-3.5 sm:p-4 pr-10 sm:pr-4 flex flex-col sm:flex-row sm:items-center justify-between gap-3 shadow-sm">
        <div className="flex items-start sm:items-center gap-3 min-w-0">
          <div className="w-9 h-9 rounded-full bg-warn/20 flex items-center justify-center shrink-0">
            <AlertCircle className="w-4 h-4 text-warn" />
          </div>
          <div className="min-w-0">
            <h4 className="text-sm font-bold text-ink">Incomplete Setup Actions</h4>
            <p className="text-xs text-ink-soft mt-0.5">You have {checklist.length - completedCount} tasks left to complete your {terminology.business.toLowerCase()} setup.</p>
          </div>
        </div>
        <div className="flex items-center gap-2 shrink-0">
          <Link href={nextAction} className="w-full sm:w-auto text-center px-3.5 py-2 bg-warn text-on-brand text-xs sm:text-sm font-semibold rounded-xl hover:brightness-110 transition whitespace-nowrap">
            Complete Setup
          </Link>
          <button
            onClick={handleDismiss}
            aria-label="Dismiss setup banner"
            className="absolute top-3 right-3 sm:static p-1.5 rounded-lg text-ink-soft hover:text-ink hover:bg-panel-2 transition-colors cursor-pointer"
          >
            <X className="w-4 h-4" />
          </button>
        </div>
      </div>
    );
  }

  return (
    <div className="w-full mb-6">
      <div className="bg-card border border-border-light rounded-3xl p-6 shadow-xl relative overflow-hidden">
        {/* Background glow */}
        <div className="absolute top-0 right-0 w-64 h-64 bg-gold/10 rounded-full blur-3xl -translate-y-1/2 translate-x-1/2 pointer-events-none" />

        <div className="flex items-center justify-between mb-6 relative z-10">
          <div>
            <h3 className="text-lg font-bold text-text-primary">Getting Started</h3>
            <p className="text-sm text-text-secondary mt-1">Set up your {terminology.business.toLowerCase()}</p>
          </div>
          
          <div className="flex flex-col items-end">
            <div className="text-sm font-medium text-text-secondary mb-2">
              <span className="text-gold mr-1">{Math.round(progress)}%</span>
              <span>Complete</span>
            </div>
            <div className="w-32 h-1.5 bg-surface rounded-full overflow-hidden border border-border-light">
              <motion.div
                initial={{ width: 0 }}
                animate={{ width: `${progress}%` }}
                transition={{ duration: 0.5, delay: 0.2 }}
                className="h-full bg-gradient-to-r from-gold to-amber-400"
              />
            </div>
          </div>
        </div>

        <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-5 gap-3 relative z-10">
          {checklist.map((item, index) => {
            const Icon = iconMap[item.icon] || Scissors;
            return (
              <button
                key={item.id}
                onClick={() => handleItemClick(item)}
                disabled={item.completed}
                className={`flex flex-col items-start p-4 rounded-2xl transition-all text-left border ${
                  item.completed
                    ? 'bg-surface/50 border-border-light opacity-60 cursor-default'
                    : 'bg-surface border-border-light hover:border-gold/30 hover:bg-white/[0.02] cursor-pointer group'
                }`}
              >
                <div className={`w-8 h-8 rounded-xl flex items-center justify-center mb-3 transition-colors ${
                  item.completed 
                    ? 'bg-green-500/20 text-green-400' 
                    : 'bg-white/[0.04] text-text-secondary group-hover:text-gold group-hover:bg-gold/10'
                }`}>
                  {item.completed ? <CheckCircle2 className="w-4 h-4" /> : <Icon className="w-4 h-4" />}
                </div>
                
                <h4 className={`text-sm font-medium mb-1 ${item.completed ? 'text-text-secondary line-through' : 'text-text-primary'}`}>
                  {item.label}
                </h4>
                
                {!item.completed && (
                  <p className="text-xs text-text-secondary line-clamp-2 mt-auto">
                    {item.description}
                  </p>
                )}
              </button>
            );
          })}
        </div>
      </div>
    </div>
  );
}
