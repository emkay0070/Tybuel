'use client';

import { useState } from 'react';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { apiClient } from '@/lib/api-client';
import {
  Loader2, Users, UserX, MoreVertical, ChevronDown,
  Shield, Star, Clock, GitBranch, Settings2, X, Save,
} from 'lucide-react';
import { useRole } from '@/contexts/RoleContext';

// Provider-scoped assignment roles — the canonical set stored in
// specialist_assignments.role. Legacy lowercase values from older drafts
// (staff / receptionist) are normalised for display only.
const ROLE_OPTIONS = [
  { value: 'OWNER', label: 'Owner' },
  { value: 'MANAGER', label: 'Manager' },
  { value: 'SENIOR_SPECIALIST', label: 'Senior Specialist' },
  { value: 'SPECIALIST', label: 'Specialist' },
  { value: 'TRAINEE', label: 'Trainee' },
] as const;

const ROLE_LABELS: Record<string, string> = Object.fromEntries(
  ROLE_OPTIONS.map((r) => [r.value, r.label]),
);

const ROLE_COLORS: Record<string, string> = {
  OWNER: 'bg-purple-500/20 text-purple-600 border-purple-500/30',
  MANAGER: 'bg-blue-500/20 text-blue-600 border-blue-500/30',
  SENIOR_SPECIALIST: 'bg-emerald-500/20 text-emerald-600 border-emerald-500/30',
  SPECIALIST: 'bg-green-500/20 text-green-600 border-green-500/30',
  TRAINEE: 'bg-orange-500/20 text-orange-600 border-orange-500/30',
};

/** Map any stored role (canonical or legacy lowercase) to the canonical set. */
function normalizeRole(role?: string | null): string {
  const key = (role ?? '').toUpperCase();
  if (ROLE_LABELS[key]) return key;

  const legacy: Record<string, string> = {
    STAFF: 'SPECIALIST',
    RECEPTIONIST: 'SPECIALIST',
  };

  return legacy[key] ?? 'SPECIALIST';
}

const DAYS_OF_WEEK = [
  'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday',
];

type ScheduleMode = 'INHERIT' | 'CUSTOM';

interface DaySchedule {
  day_of_week: string;
  open_time: string;
  close_time: string;
  is_closed: boolean;
}

function SpecialistScheduleDrawer({
  providerId,
  specialist,
  onClose,
}: {
  providerId: string;
  specialist: any;
  onClose: () => void;
}) {
  const queryClient = useQueryClient();
  const [scheduleMode, setScheduleMode] = useState<ScheduleMode>('INHERIT');
  const [schedules, setSchedules] = useState<DaySchedule[]>(
    DAYS_OF_WEEK.map(d => ({ day_of_week: d, open_time: '09:00', close_time: '18:00', is_closed: false })),
  );

  const { isLoading } = useQuery({
    queryKey: ['assignment-schedule', providerId, specialist.id],
    queryFn: () => apiClient.getAssignmentSchedule(providerId, specialist.id),
    onSuccess: (data: any) => {
      setScheduleMode(data?.schedule_mode ?? 'INHERIT');
      if (data?.data?.length) {
        const loaded: DaySchedule[] = DAYS_OF_WEEK.map(day => {
          const existing = data.data.find((s: any) => s.day_of_week === day);
          if (existing) {
            return {
              day_of_week: day,
              open_time: existing.open_time?.substring(0, 5) ?? '09:00',
              close_time: existing.close_time?.substring(0, 5) ?? '18:00',
              is_closed: !!existing.is_closed,
            };
          }
          return { day_of_week: day, open_time: '09:00', close_time: '18:00', is_closed: false };
        });
        setSchedules(loaded);
      }
    },
  } as any);

  const saveMutation = useMutation({
    mutationFn: () =>
      apiClient.updateAssignmentSchedule(
        providerId,
        specialist.id,
        scheduleMode,
        scheduleMode === 'CUSTOM' ? schedules : undefined,
      ),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['assignment-schedule', providerId, specialist.id] });
    },
  });

  const toggle = (day: string) =>
    setSchedules(p => p.map(s => s.day_of_week === day ? { ...s, is_closed: !s.is_closed } : s));

  const changeTime = (day: string, field: 'open_time' | 'close_time', v: string) =>
    setSchedules(p => p.map(s => s.day_of_week === day ? { ...s, [field]: v } : s));

  const name = specialist.display_name ?? specialist.name ?? 'Specialist';

  return (
    <>
      {/* Backdrop */}
      <div className="fixed inset-0 bg-black/60 z-40" onClick={onClose} />

      {/* Drawer */}
      <div className="fixed right-0 top-0 h-full w-full max-w-md bg-card border-l border-border-light z-50 flex flex-col shadow-2xl">
        {/* Header */}
        <div className="flex items-center justify-between px-6 py-5 border-b border-border-light">
          <div>
            <h3 className="text-text-primary font-semibold flex items-center gap-2">
              <Clock className="w-4 h-4 text-accent-gold" />
              Working Hours
            </h3>
            <p className="text-text-secondary text-xs mt-0.5">{name}</p>
          </div>
          <button onClick={onClose} className="w-8 h-8 flex items-center justify-center rounded-lg hover:bg-panel-2 text-text-secondary">
            <X className="w-4 h-4" />
          </button>
        </div>

        {/* Content */}
        <div className="flex-1 overflow-y-auto px-6 py-5 space-y-5">
          {isLoading ? (
            <div className="flex justify-center py-12">
              <Loader2 className="w-6 h-6 animate-spin text-accent-gold" />
            </div>
          ) : (
            <>
              {/* Mode selector */}
              <div className="space-y-3">
                <p className="text-sm font-medium text-text-primary">Schedule Source</p>
                <div className="grid grid-cols-2 gap-3">
                  {(['INHERIT', 'CUSTOM'] as ScheduleMode[]).map(mode => (
                    <button
                      key={mode}
                      onClick={() => setScheduleMode(mode)}
                      className={`flex items-start gap-2 p-3 rounded-xl border text-left transition-all ${
                        scheduleMode === mode
                          ? 'border-accent-gold bg-accent-gold/10'
                          : 'border-border-light bg-panel-2 hover:border-border-medium'
                      }`}
                    >
                      {mode === 'INHERIT'
                        ? <GitBranch className={`w-4 h-4 mt-0.5 flex-shrink-0 ${scheduleMode === mode ? 'text-accent-gold' : 'text-text-secondary'}`} />
                        : <Settings2 className={`w-4 h-4 mt-0.5 flex-shrink-0 ${scheduleMode === mode ? 'text-accent-gold' : 'text-text-secondary'}`} />
                      }
                      <div>
                        <p className={`text-xs font-semibold ${scheduleMode === mode ? 'text-accent-gold' : 'text-text-primary'}`}>
                          {mode === 'INHERIT' ? 'Salon Hours' : 'Custom Hours'}
                        </p>
                        <p className="text-[10px] text-text-secondary mt-0.5 leading-tight">
                          {mode === 'INHERIT'
                            ? 'Follow the salon\'s hours.'
                            : 'Set personal hours.'}
                        </p>
                      </div>
                    </button>
                  ))}
                </div>

                {scheduleMode === 'INHERIT' && (
                  <div className="px-4 py-3 rounded-lg bg-blue-500/10 border border-blue-500/20 text-xs text-blue-500">
                    {name} will follow the salon operating hours. Switch to Custom to set personal hours.
                  </div>
                )}
              </div>

              {/* Day schedule editor */}
              {scheduleMode === 'CUSTOM' && (
                <div className="bg-card border border-border-light rounded-xl overflow-hidden">
                  {schedules.map((s, i) => (
                    <div key={s.day_of_week} className={`p-3 ${i !== schedules.length - 1 ? 'border-b border-border-light' : ''}`}>
                      <div className="flex items-center justify-between mb-2">
                        <span className="text-text-primary text-sm font-medium">{s.day_of_week}</span>
                        <button
                          onClick={() => toggle(s.day_of_week)}
                          className={`w-10 h-5 rounded-full transition-colors flex items-center p-0.5 ${
                            !s.is_closed ? 'bg-accent-gold' : 'bg-panel-2 border border-border-light'
                          }`}
                        >
                          <div className={`w-4 h-4 rounded-full bg-foreground transition-transform ${!s.is_closed ? 'translate-x-5' : 'translate-x-0.5'}`} />
                        </button>
                      </div>
                      {s.is_closed ? (
                        <div className="text-center text-xs text-bad bg-red-500/10 border border-red-500/20 rounded-lg py-1.5">Closed</div>
                      ) : (
                        <div className="flex items-center gap-2">
                          <input
                            type="time"
                            value={s.open_time}
                            onChange={e => changeTime(s.day_of_week, 'open_time', e.target.value)}
                            className="flex-1 bg-field border border-field-border rounded-lg px-2 py-1.5 text-text-primary text-xs focus:outline-none focus:border-accent-gold"
                          />
                          <span className="text-text-secondary text-xs">–</span>
                          <input
                            type="time"
                            value={s.close_time}
                            onChange={e => changeTime(s.day_of_week, 'close_time', e.target.value)}
                            className="flex-1 bg-field border border-field-border rounded-lg px-2 py-1.5 text-text-primary text-xs focus:outline-none focus:border-accent-gold"
                          />
                        </div>
                      )}
                    </div>
                  ))}
                </div>
              )}
            </>
          )}
        </div>

        {/* Footer */}
        <div className="px-6 py-4 border-t border-border-light space-y-2">
          {saveMutation.isSuccess && <p className="text-ok text-xs text-center">Schedule saved!</p>}
          {saveMutation.isError && <p className="text-bad text-xs text-center">Failed to save. Try again.</p>}
          <button
            onClick={() => saveMutation.mutate()}
            disabled={saveMutation.isPending}
            className="w-full flex items-center justify-center gap-2 py-2.5 bg-gradient-to-r from-brand to-brand-2 text-on-brand text-sm font-semibold rounded-xl hover:opacity-90 disabled:opacity-50 transition-opacity"
          >
            {saveMutation.isPending ? <Loader2 className="w-4 h-4 animate-spin" /> : <Save className="w-4 h-4" />}
            Save Schedule
          </button>
        </div>
      </div>
    </>
  );
}

export default function StaffRosterTab() {
  const { providerId } = useRole();
  const queryClient = useQueryClient();
  const [openMenuId, setOpenMenuId] = useState<string | null>(null);
  const [editingId, setEditingId] = useState<string | null>(null);
  const [newRole, setNewRole] = useState<string>('');
  const [scheduleDrawerSpecialist, setScheduleDrawerSpecialist] = useState<any | null>(null);
  const { providerSlug } = useRole();

  const { data, isLoading } = useQuery({
    queryKey: ['provider-specialists', providerId, providerSlug],
    queryFn: () => apiClient.getProviderSpecialistsWithFallback(providerId || undefined, providerSlug || undefined),
    enabled: !!providerId || !!providerSlug,
  });

  const updateMutation = useMutation({
    mutationFn: ({ id, data }: { id: string; data: any }) =>
      apiClient.updateProviderSpecialist(providerId!, id, data),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['provider-specialists', providerId] });
      setEditingId(null);
    },
  });

  const removeMutation = useMutation({
    mutationFn: (id: string) => apiClient.removeProviderSpecialist(providerId!, id),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['provider-specialists', providerId] });
    },
  });

  const specialists: any[] = Array.isArray(data) ? data : (data?.data ?? []);

  if (isLoading) {
    return (
      <div className="flex justify-center items-center py-20">
        <Loader2 className="w-8 h-8 text-accent-gold animate-spin" />
      </div>
    );
  }

  return (
    <div className="space-y-6">
      <div className="flex items-center justify-between">
        <div>
          <h2 className="text-xl font-semibold text-text-primary mb-1 flex items-center gap-2">
            <Users className="w-5 h-5 text-accent-gold" />
            Staff Roster
          </h2>
          <p className="text-sm text-text-secondary">
            Manage your team members and their roles at this location.
          </p>
        </div>
        <span className="text-sm text-text-secondary">
          {specialists.length} member{specialists.length !== 1 ? 's' : ''}
        </span>
      </div>

      {specialists.length === 0 ? (
        <div className="flex flex-col items-center justify-center py-16 text-center">
          <Users className="w-12 h-12 text-text-secondary/30 mb-4" />
          <p className="text-text-secondary text-sm">No team members assigned to this location yet.</p>
          <p className="text-text-secondary/50 text-xs mt-1">Invite specialists from the Specialists page.</p>
        </div>
      ) : (
        <div className="space-y-3">
          {specialists.map((specialist: any) => {
            const role = normalizeRole(specialist.pivot?.role);
            const isActive = specialist.pivot?.active !== false;
            const isEditing = editingId === specialist.id;

            return (
              <div
                key={specialist.id}
                className={`bg-card border rounded-xl p-4 transition-all ${
                  isActive ? 'border-border-light' : 'border-border-light opacity-50'
                }`}
              >
                <div className="flex items-center gap-4">
                  {/* Avatar */}
                  <div className="w-10 h-10 rounded-full bg-gradient-to-br from-accent-gold/30 to-accent-gold-2/10 flex items-center justify-center flex-shrink-0 border border-accent-gold/20">
                    <span className="text-accent-gold font-semibold text-sm">
                      {(specialist.display_name ?? specialist.name ?? '?')[0].toUpperCase()}
                    </span>
                  </div>

                  {/* Info */}
                  <div className="flex-1 min-w-0">
                    <div className="flex items-center gap-2 flex-wrap">
                      <p className="text-text-primary font-medium text-sm truncate">
                        {specialist.display_name ?? specialist.name ?? 'Unknown'}
                      </p>
                      {specialist.rating && (
                        <span className="flex items-center gap-1 text-xs text-accent-gold">
                          <Star className="w-3 h-3 fill-current" />
                          {Number(specialist.rating).toFixed(1)}
                        </span>
                      )}
                    </div>
                    <p className="text-text-secondary text-xs truncate">
                      {specialist.handle ? `@${specialist.handle}` : specialist.email ?? ''}
                    </p>
                  </div>

                  {/* Role badge */}
                  {isEditing ? (
                    <div className="flex items-center gap-2">
                      <select
                        value={newRole}
                        onChange={(e) => setNewRole(e.target.value)}
                        className="bg-field border border-accent-gold/40 rounded-lg px-2 py-1 text-text-primary text-sm focus:outline-none focus:border-accent-gold"
                      >
                        {ROLE_OPTIONS.map(({ value, label }) => (
                          <option key={value} value={value}>{label}</option>
                        ))}
                      </select>
                      <button
                        onClick={() => updateMutation.mutate({ id: specialist.id, data: { role: newRole } })}
                        disabled={updateMutation.isPending}
                        className="px-3 py-1 bg-brand text-on-brand text-xs font-semibold rounded-lg hover:opacity-90 disabled:opacity-50"
                      >
                        {updateMutation.isPending ? <Loader2 className="w-3 h-3 animate-spin" /> : 'Save'}
                      </button>
                      <button
                        onClick={() => setEditingId(null)}
                        className="text-text-secondary text-xs hover:text-text-primary"
                      >
                        Cancel
                      </button>
                    </div>
                  ) : (
                    <span className={`px-2 py-0.5 rounded-full text-xs font-medium border ${ROLE_COLORS[role] ?? ROLE_COLORS.staff}`}>
                      {ROLE_LABELS[role] ?? role}
                    </span>
                  )}

                  {/* Actions dropdown */}
                  {!isEditing && (
                    <div className="relative">
                      <button
                        onClick={() => setOpenMenuId(openMenuId === specialist.id ? null : specialist.id)}
                        className="w-8 h-8 rounded-lg flex items-center justify-center hover:bg-panel-2 text-text-secondary transition-colors"
                      >
                        <MoreVertical className="w-4 h-4" />
                      </button>
                      {openMenuId === specialist.id && (
                        <div className="absolute right-0 top-full mt-1 w-48 bg-card border border-border-light rounded-xl shadow-xl z-10 overflow-hidden">
                          <button
                            onClick={() => {
                              setEditingId(specialist.id);
                              setNewRole(role);
                              setOpenMenuId(null);
                            }}
                            className="w-full text-left px-4 py-2.5 text-sm text-text-primary hover:bg-panel-2 flex items-center gap-2"
                          >
                            <Shield className="w-3.5 h-3.5 text-text-secondary" />
                            Change Role
                          </button>
                          <button
                            onClick={() => {
                              setScheduleDrawerSpecialist(specialist);
                              setOpenMenuId(null);
                            }}
                            className="w-full text-left px-4 py-2.5 text-sm text-text-primary hover:bg-panel-2 flex items-center gap-2"
                          >
                            <Clock className="w-3.5 h-3.5 text-text-secondary" />
                            Manage Hours
                          </button>
                          <button
                            onClick={() => {
                              updateMutation.mutate({ id: specialist.id, data: { active: !isActive } });
                              setOpenMenuId(null);
                            }}
                            className="w-full text-left px-4 py-2.5 text-sm text-text-primary hover:bg-panel-2 flex items-center gap-2"
                          >
                            <ChevronDown className="w-3.5 h-3.5 text-text-secondary" />
                            {isActive ? 'Deactivate' : 'Activate'}
                          </button>
                          <button
                            onClick={() => {
                              if (confirm(`Remove ${specialist.display_name ?? specialist.name} from this salon?`)) {
                                removeMutation.mutate(specialist.id);
                              }
                              setOpenMenuId(null);
                            }}
                            className="w-full text-left px-4 py-2.5 text-sm text-bad hover:bg-red-500/10 flex items-center gap-2"
                          >
                            <UserX className="w-3.5 h-3.5" />
                            Remove
                          </button>
                        </div>
                      )}
                    </div>
                  )}
                </div>
              </div>
            );
          })}
        </div>
      )}

      {/* Schedule Drawer */}
      {scheduleDrawerSpecialist && providerId && (
        <SpecialistScheduleDrawer
          providerId={providerId}
          specialist={scheduleDrawerSpecialist}
          onClose={() => setScheduleDrawerSpecialist(null)}
        />
      )}

      {/* Click outside to close menu */}
      {openMenuId && (
        <div className="fixed inset-0 z-0" onClick={() => setOpenMenuId(null)} />
      )}
    </div>
  );
}
