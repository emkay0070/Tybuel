'use client';

import { useState } from 'react';
import Link from 'next/link';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import {
  Building2,
  CreditCard,
  Loader2,
  Mail,
  Phone,
  ArrowRight,
  CheckCircle2,
  AlertCircle,
} from 'lucide-react';
import { apiClient } from '@/lib/api-client';
import { useOrganizationConsole } from '@/hooks/useOrganizationConsole';
import {
  ORGANIZATION_SUBSCRIPTION_ROUTE,
  isOrganizationAdmin,
  type UpdateOrganizationRequest,
} from '@/lib/organization';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';

function extractErrorMessage(error: unknown, fallback: string): string {
  if (error && typeof error === 'object') {
    const err = error as {
      response?: { data?: { message?: string; errors?: Record<string, string[]> } };
      message?: string;
    };
    const fieldErrors = err.response?.data?.errors;
    if (fieldErrors) {
      const first = Object.values(fieldErrors).flat()[0];
      if (first) return first;
    }
    if (err.response?.data?.message) return err.response.data.message;
    if (err.message) return err.message;
  }
  return fallback;
}

export default function ConsoleSettingsPage() {
  const queryClient = useQueryClient();
  const { data, isLoading, isError, refetch } = useOrganizationConsole();

  const organization = data?.organization;
  const canEdit = isOrganizationAdmin(data?.context);

  const [draft, setDraft] = useState<{
    orgId: string;
    name: string;
    email: string;
    phone: string;
    description: string;
  } | null>(null);

  const [formError, setFormError] = useState<string | null>(null);
  const [successMessage, setSuccessMessage] = useState<string | null>(null);

  const activeDraft = draft && organization && draft.orgId === organization.id ? draft : null;
  const name = activeDraft ? activeDraft.name : (organization?.name ?? '');
  const email = activeDraft ? activeDraft.email : (organization?.email ?? '');
  const phone = activeDraft ? activeDraft.phone : (organization?.phone ?? '');
  const description = activeDraft ? activeDraft.description : (organization?.description ?? '');

  const updateField = (
    field: 'name' | 'email' | 'phone' | 'description',
    value: string,
  ) => {
    if (!organization) return;
    setDraft({
      orgId: organization.id,
      name,
      email,
      phone,
      description,
      [field]: value,
    });
    if (formError) setFormError(null);
    if (successMessage) setSuccessMessage(null);
  };

  const updateMutation = useMutation({
    mutationFn: (payload: UpdateOrganizationRequest) =>
      apiClient.updateOrganization(payload),
    onSuccess: (res) => {
      const updated = res.organization;
      setDraft({
        orgId: updated.id,
        name: updated.name ?? '',
        email: updated.email ?? '',
        phone: updated.phone ?? '',
        description: updated.description ?? '',
      });
      setFormError(null);
      setSuccessMessage('Organization settings saved.');
      queryClient.invalidateQueries({ queryKey: ['organization', 'console'] });
    },
    onError: (error) => {
      setSuccessMessage(null);
      setFormError(extractErrorMessage(error, 'Could not save organization settings.'));
    },
  });

  const handleSubmit = (event: React.FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    if (!canEdit || updateMutation.isPending) return;

    const trimmedName = name.trim();
    const trimmedEmail = email.trim();
    const trimmedPhone = phone.trim();
    const trimmedDescription = description.trim();

    if (!trimmedName) {
      setSuccessMessage(null);
      setFormError('Organization name is required.');
      return;
    }

    if (trimmedEmail && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(trimmedEmail)) {
      setSuccessMessage(null);
      setFormError('Enter a valid organization email address.');
      return;
    }

    setFormError(null);
    setSuccessMessage(null);

    updateMutation.mutate({
      name: trimmedName,
      email: trimmedEmail || null,
      phone: trimmedPhone || null,
      description: trimmedDescription || null,
    });
  };

  if (isLoading) {
    return (
      <div className="bg-panel border border-edge rounded-2xl p-8 flex items-center gap-3">
        <Loader2 className="w-5 h-5 animate-spin text-brand-ink" />
        <p className="text-ink-soft text-sm">Loading organization settings…</p>
      </div>
    );
  }

  if (isError || !organization) {
    return (
      <div className="bg-panel border border-edge rounded-2xl p-8 space-y-4">
        <div className="flex items-center gap-2 text-rose-400">
          <AlertCircle className="w-5 h-5 shrink-0" />
          <p className="text-sm font-medium">We could not load your organization settings.</p>
        </div>
        <Button type="button" variant="secondary" size="sm" onClick={() => refetch()}>
          Retry
        </Button>
      </div>
    );
  }

  return (
    <div className="space-y-8 max-w-3xl">
      <header>
        <h1 className="font-display text-2xl font-bold text-ink">Organization settings</h1>
        <p className="text-ink-soft text-sm mt-1">
          Manage your organization&apos;s commercial profile and administrative contact details.
        </p>
      </header>

      {/* Organization Profile & Contact Form */}
      <form
        onSubmit={handleSubmit}
        noValidate
        className="bg-panel border border-edge rounded-2xl p-6 space-y-5"
      >
        <div>
          <h2 className="text-ink text-base font-semibold">Profile &amp; contact information</h2>
          <p className="text-ink-soft text-xs mt-1">
            Business locations, booking hours, and customer-facing details are managed per business.
          </p>
        </div>

        <Input
          label="Organization name"
          type="text"
          maxLength={255}
          placeholder="Your Organization"
          value={name}
          onChange={(e) => updateField('name', e.target.value)}
          disabled={!canEdit || updateMutation.isPending}
          icon={<Building2 className="w-4 h-4" />}
        />

        <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
          <Input
            label="Organization email"
            type="email"
            maxLength={255}
            placeholder="billing@example.com"
            value={email}
            onChange={(e) => updateField('email', e.target.value)}
            disabled={!canEdit || updateMutation.isPending}
            icon={<Mail className="w-4 h-4" />}
          />

          <Input
            label="Organization phone"
            type="tel"
            maxLength={50}
            placeholder="+1 (555) 000-0000"
            value={phone}
            onChange={(e) => updateField('phone', e.target.value)}
            disabled={!canEdit || updateMutation.isPending}
            icon={<Phone className="w-4 h-4" />}
          />
        </div>

        <div className="space-y-1.5">
          <label
            htmlFor="organization-description"
            className="block text-ink text-sm font-medium"
          >
            Description
          </label>
          <textarea
            id="organization-description"
            rows={4}
            maxLength={2000}
            placeholder="Optional commercial summary for your organization"
            value={description}
            onChange={(e) => updateField('description', e.target.value)}
            disabled={!canEdit || updateMutation.isPending}
            className="w-full rounded-xl border border-field-border bg-field px-3.5 py-2.5 text-sm text-ink placeholder:text-ink-mute shadow-sm transition-colors outline-none hover:border-field-border-hover focus:border-[var(--focus)] focus:ring-2 focus:ring-[var(--focus)]/20 disabled:opacity-50"
          />
        </div>

        {formError && (
          <div className="flex items-center gap-2 rounded-xl border border-rose-500/30 bg-rose-500/10 px-3.5 py-2.5 text-sm text-rose-400">
            <AlertCircle className="w-4 h-4 shrink-0" />
            <span>{formError}</span>
          </div>
        )}

        {successMessage && (
          <div className="flex items-center gap-2 rounded-xl border border-emerald-500/30 bg-emerald-500/10 px-3.5 py-2.5 text-sm text-emerald-400">
            <CheckCircle2 className="w-4 h-4 shrink-0" />
            <span>{successMessage}</span>
          </div>
        )}

        {canEdit ? (
          <div className="flex justify-end pt-1">
            <Button
              type="submit"
              variant="primary"
              size="sm"
              disabled={updateMutation.isPending}
            >
              {updateMutation.isPending ? (
                <>
                  <Loader2 className="w-4 h-4 animate-spin" />
                  Saving…
                </>
              ) : (
                'Save changes'
              )}
            </Button>
          </div>
        ) : (
          <p className="text-xs text-ink-mute">
            Only Organization Owners and Admins can edit organization settings.
          </p>
        )}
      </form>

      {/* Read-only Organization Identity */}
      <section className="bg-panel border border-edge rounded-2xl p-6 space-y-4">
        <h2 className="text-ink text-base font-semibold">Organization details</h2>
        <dl className="grid grid-cols-1 sm:grid-cols-3 gap-4 text-sm">
          <div className="rounded-xl border border-edge-soft bg-panel-2/40 p-3.5">
            <dt className="text-ink-mute text-xs uppercase tracking-wide">Slug</dt>
            <dd className="text-ink font-mono text-xs mt-1 break-all">
              {organization.slug || '—'}
            </dd>
          </div>
          <div className="rounded-xl border border-edge-soft bg-panel-2/40 p-3.5">
            <dt className="text-ink-mute text-xs uppercase tracking-wide">Type</dt>
            <dd className="text-ink font-medium mt-1 capitalize">
              {organization.type || '—'}
            </dd>
          </div>
          <div className="rounded-xl border border-edge-soft bg-panel-2/40 p-3.5">
            <dt className="text-ink-mute text-xs uppercase tracking-wide">Status</dt>
            <dd className="text-ink font-medium mt-1 capitalize">
              {organization.status || '—'}
            </dd>
          </div>
        </dl>
      </section>

      {/* Subscription & Billing link */}
      <section className="bg-panel border border-edge rounded-2xl p-6 flex flex-wrap items-center justify-between gap-4">
        <div className="flex items-center gap-3">
          <div className="w-10 h-10 rounded-xl bg-brand/15 text-brand-ink border border-brand/25 flex items-center justify-center shrink-0">
            <CreditCard className="w-5 h-5" />
          </div>
          <div>
            <h2 className="text-ink text-sm font-semibold">Subscription &amp; Billing</h2>
            <p className="text-ink-soft text-xs mt-0.5">
              Manage your organization&apos;s plan, trial status, and invoices.
            </p>
          </div>
        </div>
        <Link
          href={ORGANIZATION_SUBSCRIPTION_ROUTE}
          className="inline-flex items-center gap-1.5 text-sm font-medium text-brand-ink hover:underline"
        >
          Manage subscription
          <ArrowRight className="w-4 h-4" />
        </Link>
      </section>
    </div>
  );
}
