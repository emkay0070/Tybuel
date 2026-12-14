'use client';

import { useState, useEffect } from 'react';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { apiClient } from '@/lib/api-client';
import { Loader2, Save, Clock, Rocket, ShieldAlert } from 'lucide-react';
import { useRole } from '@/contexts/RoleContext';
import ScheduleMigrationBanner from './ScheduleMigrationBanner';

const DAYS_OF_WEEK = [
  'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday',
];

interface Schedule {
  day_of_week: string;
  open_time: string | null;
  close_time: string | null;
  is_closed: boolean;
}

type ScheduleMode = 'INHERIT' | 'CUSTOM';
type PublishStatus = 'EMPTY' | 'ACTIVE' | 'DRAFT';

function hoursComplete(schedules: Schedule[]) {
  return schedules.every(s => (s.is_closed || (s.open_time && s.close_time)));
}

export default function OperatingHoursTab() {
  const { providerId, isLoading: roleLoading } = useRole();
  const queryClient = useQueryClient();
  const [schedules, setSchedules] = useState<Schedule[]>([]);
  const [publishStatus, setPublishStatus] = useState<PublishStatus>('EMPTY');
  const [hasMultipleBranches, setHasMultipleBranches] = useState(false);
  const [backendProviderId, setBackendProviderId] = useState<string | null>(null);

  const validProviderId = providerId && providerId !== 'null' && providerId !== 'undefined' ? providerId : null;

  const { data: salonData } = useQuery({
    queryKey: ['provider-with-data', validProviderId],
    queryFn: () => apiClient.getProviderSchedules(validProviderId!),
    enabled: !!validProviderId && !roleLoading,
  });

  useEffect(() => {
    if (salonData) {
      // The schedules endpoint echoes provider_id; older responses may not,
      // so fall back to the context id (the endpoint only serves the
      // provider that matches the caller's context anyway).
      setBackendProviderId(salonData.provider_id ?? validProviderId);
      // For now, assume single location. In future, check provider's salon count
      setHasMultipleBranches(false);
    }
  }, [salonData, validProviderId]);

  // Fetch schedules based on whether it's single or multi-location
  const { data, isLoading } = useQuery({
    queryKey: hasMultipleBranches ? ['location-schedules', validProviderId] : ['provider-schedules', backendProviderId],
    queryFn: () => {
      if (!backendProviderId) {
        throw new Error('Provider ID is required to fetch schedules');
      }
      return hasMultipleBranches
        ? apiClient.getProviderSchedules(validProviderId!)
        : apiClient.getProviderSchedules(backendProviderId);
    },
    enabled: !!validProviderId && !roleLoading && !!backendProviderId,
  });

  useEffect(() => {
    if (data) {
      setPublishStatus((data.publish_status as PublishStatus) ?? 'EMPTY');

      const backendSchedules: any[] = data.data ?? [];
      const initialSchedules = DAYS_OF_WEEK.map(day => {
        const existing = backendSchedules.find((s: any) => s.day_of_week === day);
        if (existing) {
          const openTime = existing.open_time ? existing.open_time.substring(0, 5) : '';
          const closeTime = existing.close_time ? existing.close_time.substring(0, 5) : '';
          return { day_of_week: day, open_time: openTime, close_time: closeTime, is_closed: existing.is_closed };
        }
        return { day_of_week: day, open_time: '09:00', close_time: '18:00', is_closed: false };
      });
      setSchedules(initialSchedules);
    } else if (!isLoading) {
      setSchedules(DAYS_OF_WEEK.map(day => ({
        day_of_week: day, open_time: '09:00', close_time: '18:00', is_closed: false,
      })));
    }
  }, [data, isLoading]);

  const willSaveAsDraft = !hoursComplete(schedules);
  const canSave = !!validProviderId && !roleLoading;

  const updateMutation = useMutation({
    mutationFn: () => {
      if (!backendProviderId) {
        throw new Error('Provider ID is required to update schedules');
      }
      return hasMultipleBranches
        ? apiClient.updateProviderSchedules(validProviderId!, 'CUSTOM', schedules)
        : apiClient.updateProviderSchedules(backendProviderId, JSON.stringify(schedules));
    },
    onSuccess: (resp: any) => {
      queryClient.invalidateQueries({ queryKey: hasMultipleBranches ? ['location-schedules', validProviderId] : ['provider-schedules', backendProviderId] });
      if (resp?.publish_status) setPublishStatus(resp.publish_status);
    },
  });

  const publishMutation = useMutation({
    mutationFn: () => {
      if (!backendProviderId) {
        throw new Error('Provider ID is required to publish schedules');
      }
      return hasMultipleBranches
        ? apiClient.publishProviderSchedules(validProviderId!)
        : apiClient.publishProviderSchedules(backendProviderId);
    },
    onSuccess: (resp: any) => {
      queryClient.invalidateQueries({ queryKey: hasMultipleBranches ? ['location-schedules', validProviderId] : ['provider-schedules', backendProviderId] });
      if (resp?.publish_status) setPublishStatus(resp.publish_status);
    },
  });

  const handleToggleClosed = (day: string) => {
    setSchedules(prev => prev.map(s =>
      s.day_of_week === day ? { ...s, is_closed: !s.is_closed } : s,
    ));
  };

  const handleTimeChange = (day: string, field: 'open_time' | 'close_time', value: string) => {
    setSchedules(prev => prev.map(s =>
      s.day_of_week === day ? { ...s, [field]: value } : s,
    ));
  };

  if (roleLoading || isLoading) {
    return (
      <div className="flex justify-center items-center py-20">
        <Loader2 className="w-8 h-8 text-[#FFD700] animate-spin" />
      </div>
    );
  }

  if (!validProviderId) {
    return (
      <div className="flex flex-col justify-center items-center py-20 text-center space-y-3">
        <ShieldAlert className="w-10 h-10 text-warn" />
        <h3 className="text-lg font-semibold text-text-primary">No salon selected</h3>
        <p className="text-sm text-text-secondary max-w-md">
          Salon context is not available. Please sign out and back in, or complete onboarding.
        </p>
      </div>
    );
  }

  return (
    <div className="space-y-6">
      <ScheduleMigrationBanner />
      <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4 mb-6">
        <div>
          <h2 className="text-xl font-semibold text-text-primary mb-1 flex items-center gap-2">
            <Clock className="w-5 h-5 text-[#FFD700]" />
            Operating Hours
            <span className={`ml-2 inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-mono uppercase tracking-wider ${
              publishStatus === 'ACTIVE'
                ? 'bg-emerald-500/10 text-ok ring-1 ring-emerald-500/30'
                : publishStatus === 'DRAFT'
                ? 'bg-amber-500/10 text-warn ring-1 ring-amber-500/30'
                : 'bg-panel-2 text-text-secondary ring-1 ring-border-light'
            }`}>
              {publishStatus === 'ACTIVE' && <span className="w-1.5 h-1.5 rounded-full bg-emerald-400" />}
              {publishStatus === 'DRAFT' && <span className="w-1.5 h-1.5 rounded-full bg-amber-400 animate-pulse" />}
              {publishStatus === 'ACTIVE' ? 'Published' : publishStatus === 'DRAFT' ? 'Draft — not live' : 'Not configured'}
            </span>
          </h2>
          <p className="text-sm text-text-secondary">Configure when your salon is open for bookings.</p>
        </div>

        <div className="flex items-center gap-2">
          {publishStatus === 'DRAFT' && (
            <button
              onClick={() => publishMutation.mutate()}
              disabled={!canSave || publishMutation.isPending}
              className="flex items-center gap-2 px-4 py-2 bg-gradient-to-r from-emerald-500 to-emerald-600 text-white font-semibold rounded-lg hover:opacity-90 disabled:opacity-50 transition-opacity"
            >
              {publishMutation.isPending ? <Loader2 className="w-4 h-4 animate-spin" /> : <Rocket className="w-4 h-4" />}
              Publish
            </button>
          )}
          <button
            onClick={() => updateMutation.mutate()}
            disabled={!canSave || updateMutation.isPending}
            className="flex items-center gap-2 px-4 py-2 bg-gradient-to-r from-[#FFD700] to-[#C9A227] text-black font-semibold rounded-lg hover:opacity-90 disabled:opacity-50 transition-opacity"
          >
            {updateMutation.isPending ? <Loader2 className="w-4 h-4 animate-spin" /> : <Save className="w-4 h-4" />}
            {willSaveAsDraft ? 'Save Draft' : 'Save Changes'}
          </button>
        </div>
      </div>

      {willSaveAsDraft && (
        <div className="rounded-xl px-4 py-3 bg-amber-500/10 border border-amber-500/20 text-warn text-sm">
          This schedule is missing open or close times on some days — it will be saved as a draft and will not affect bookings until you click <strong>Publish</strong>.
        </div>
      )}

      {/* Schedule Editor */}
      <div>
        <div className="bg-card border border-border-light rounded-xl p-1 overflow-hidden">
          {schedules.map((schedule, index) => (
            <div
              key={schedule.day_of_week}
              className={`flex flex-col sm:flex-row sm:items-center justify-between p-4 ${index !== schedules.length - 1 ? 'border-b border-border-light' : ''}`}
            >
                <div className="flex items-center justify-between w-full sm:w-1/3 mb-4 sm:mb-0">
                  <span className="text-text-primary font-medium w-28">{schedule.day_of_week}</span>

                  {/* Toggle switch */}
                  <button
                    onClick={() => handleToggleClosed(schedule.day_of_week)}
                    className={`w-12 h-6 rounded-full transition-colors flex items-center p-0.5 ${
                      !schedule.is_closed ? 'bg-[#FFD700]' : 'bg-panel-2 border border-border-light'
                    }`}
                  >
                    <div
                      className={`w-5 h-5 rounded-full bg-foreground transition-transform ${
                        !schedule.is_closed ? 'translate-x-6' : 'translate-x-0.5'
                      }`}
                    />
                  </button>
                </div>

                <div className="flex items-center gap-4 w-full sm:w-auto">
                  {schedule.is_closed ? (
                    <div className="px-4 py-2 rounded-lg bg-red-500/10 text-bad text-sm font-medium w-full sm:w-[240px] text-center border border-red-500/20">
                      Closed
                    </div>
                  ) : (
                    <div className="flex items-center gap-3 w-full sm:w-auto justify-between sm:justify-start">
                      <input
                        type="time"
                        value={schedule.open_time || ''}
                        onChange={(e) => handleTimeChange(schedule.day_of_week, 'open_time', e.target.value)}
                        className="bg-field border border-field-border rounded-lg px-3 py-2 text-text-primary text-sm focus:outline-none focus:border-[#FFD700] w-[110px]"
                      />
                      <span className="text-text-secondary text-sm">to</span>
                      <input
                        type="time"
                        value={schedule.close_time || ''}
                        onChange={(e) => handleTimeChange(schedule.day_of_week, 'close_time', e.target.value)}
                        className="bg-field border border-field-border rounded-lg px-3 py-2 text-text-primary text-sm focus:outline-none focus:border-[#FFD700] w-[110px]"
                      />
                    </div>
                  )}
                </div>
              </div>
            ))}
          </div>
      </div>

      {(updateMutation.isSuccess || publishMutation.isSuccess) && (
        <div className="text-ok text-sm text-right mt-2">
          {publishMutation.isSuccess ? 'Schedule published and applied to bookings.' : (willSaveAsDraft ? 'Draft saved — publish when ready.' : 'Schedules successfully updated!')}
        </div>
      )}
      {(updateMutation.isError || publishMutation.isError) && (
        <div className="text-bad text-sm text-right mt-2">
          {(updateMutation.error as any)?.response?.data?.message || (publishMutation.error as any)?.response?.data?.message || 'Failed to update schedules. Please try again.'}
        </div>
      )}
    </div>
  );
}
