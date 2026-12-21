'use client';

import { useState, useEffect } from 'react';
import Link from 'next/link';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Building2, X, Loader2, AlertCircle } from 'lucide-react';
import { apiClient } from '@/lib/api-client';
import { useRole } from '@/contexts/RoleContext';
import { ORGANIZATION_SUBSCRIPTION_ROUTE } from '@/lib/organization';

interface CreateBusinessModalProps {
  open: boolean;
  onClose: () => void;
  onCreated?: (result: any) => void;
}

export default function CreateBusinessModal({
  open,
  onClose,
  onCreated,
}: CreateBusinessModalProps) {
  const queryClient = useQueryClient();
  const { refreshUser, activeOrganization } = useRole();

  const [name, setName] = useState('');
  const [categorySlug, setCategorySlug] = useState('');
  const [address, setAddress] = useState('');
  const [city, setCity] = useState('');
  const [country, setCountry] = useState('');
  const [phone, setPhone] = useState('');
  const [email, setEmail] = useState('');
  const [errorMsg, setErrorMsg] = useState<string | null>(null);
  const [limitReached, setLimitReached] = useState<{ limit?: number; current?: number } | null>(null);

  const { data: categoriesData, isLoading: loadingCategories } = useQuery({
    queryKey: ['business-categories', 'launch'],
    queryFn: () => apiClient.getBusinessCategories({ launch: true }),
    enabled: open,
    staleTime: 60_000,
  });

  const categories: Array<{ slug: string; name: string; provider_type?: string }> =
    Array.isArray(categoriesData?.categories)
      ? categoriesData.categories
      : Array.isArray(categoriesData?.data)
        ? categoriesData.data
        : Array.isArray(categoriesData)
          ? categoriesData
          : [];

  useEffect(() => {
    if (open && !categorySlug && categories.length > 0) {
      const firstBusiness = categories.find((c) => c.provider_type !== 'independent_specialist') ?? categories[0];
      if (firstBusiness?.slug) setCategorySlug(firstBusiness.slug);
    }
  }, [open, categorySlug, categories]);

  const mutation = useMutation({
    mutationFn: () =>
      apiClient.createOrganizationProvider({
        name: name.trim(),
        category_slug: categorySlug,
        address: address.trim(),
        city: city.trim() || undefined,
        country: country.trim() || undefined,
        phone: phone.trim() || undefined,
        email: email.trim() || undefined,
      }),
    onSuccess: async (result) => {
      setErrorMsg(null);
      setLimitReached(null);
      await Promise.all([
        queryClient.invalidateQueries({ queryKey: ['organization', 'console'] }),
        queryClient.invalidateQueries({ queryKey: ['organization', 'providers'] }),
        queryClient.invalidateQueries({ queryKey: ['organization', 'locations'] }),
      ]);
      await refreshUser();
      onCreated?.(result);
      setName('');
      setAddress('');
      setCity('');
      setCountry('');
      setPhone('');
      setEmail('');
      onClose();
    },
    onError: (err: any) => {
      const data = err?.response?.data;
      if (data?.error === 'BRANCH_LIMIT_EXCEEDED') {
        setLimitReached({ limit: data.limit, current: data.current });
        setErrorMsg(data.message || 'Branch limit reached for your current plan.');
        return;
      }
      const firstValidation = data?.errors
        ? Object.values(data.errors).flat()[0]
        : null;
      setErrorMsg(
        (typeof firstValidation === 'string' && firstValidation) ||
          data?.message ||
          'Could not create business. Please check your details.'
      );
    },
  });

  if (!open) return null;

  const handleSubmit = (e: React.FormEvent) => {
    e.preventDefault();
    setErrorMsg(null);
    setLimitReached(null);
    if (!name.trim() || !categorySlug || !address.trim()) {
      setErrorMsg('Business name, category, and primary address are required.');
      return;
    }
    mutation.mutate();
  };

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-3 sm:p-4 bg-[var(--overlay)] backdrop-blur-sm">
      <div className="w-full max-w-lg bg-panel border border-edge rounded-2xl shadow-2xl overflow-hidden max-h-[90dvh] flex flex-col">
        <div className="flex items-center justify-between px-5 py-4 border-b border-edge-soft">
          <div className="flex items-center gap-2.5">
            <div className="w-8 h-8 rounded-lg bg-brand/15 text-brand-ink flex items-center justify-center">
              <Building2 className="w-4 h-4" />
            </div>
            <div>
              <h2 className="font-display text-base font-bold text-ink">Add Business</h2>
              {activeOrganization?.name && (
                <p className="text-[11px] text-ink-mute truncate">{activeOrganization.name}</p>
              )}
            </div>
          </div>
          <button
            type="button"
            onClick={onClose}
            className="p-1.5 rounded-lg text-ink-soft hover:text-ink hover:bg-panel-2 transition-colors cursor-pointer"
          >
            <X className="w-4 h-4" />
          </button>
        </div>

        <form onSubmit={handleSubmit} className="p-5 space-y-3.5 max-h-[80vh] overflow-y-auto">
          {errorMsg && (
            <div className="p-3 rounded-xl bg-bad/10 border border-bad/25 text-bad text-xs flex items-start gap-2">
              <AlertCircle className="w-4 h-4 shrink-0 mt-0.5" />
              <div className="space-y-1">
                <p>{errorMsg}</p>
                {limitReached && (
                  <p className="text-ink-soft">
                    Current usage: {limitReached.current ?? 0} / {limitReached.limit ?? 0} locations.{' '}
                    <Link
                      href={ORGANIZATION_SUBSCRIPTION_ROUTE}
                      onClick={onClose}
                      className="text-brand-ink font-semibold hover:underline"
                    >
                      Upgrade plan →
                    </Link>
                  </p>
                )}
              </div>
            </div>
          )}

          <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <div>
              <label className="block text-xs font-medium text-ink-soft mb-1">Business Name *</label>
              <input
                type="text"
                value={name}
                onChange={(e) => setName(e.target.value)}
                placeholder="e.g. Aura Spa"
                className="w-full px-3 py-2 rounded-xl bg-panel-2 border border-edge text-sm text-ink focus:outline-none focus:border-brand"
                required
              />
            </div>

            <div>
              <label className="block text-xs font-medium text-ink-soft mb-1">Category *</label>
              <select
                value={categorySlug}
                onChange={(e) => setCategorySlug(e.target.value)}
                disabled={loadingCategories}
                className="w-full px-3 py-2 rounded-xl bg-panel-2 border border-edge text-sm text-ink focus:outline-none focus:border-brand"
                required
              >
                {loadingCategories ? (
                  <option value="">Loading…</option>
                ) : (
                  categories
                    .filter((c) => c.provider_type !== 'independent_specialist')
                    .map((cat) => (
                      <option key={cat.slug} value={cat.slug}>
                        {cat.name}
                      </option>
                    ))
                )}
              </select>
            </div>
          </div>

          <div>
            <label className="block text-xs font-medium text-ink-soft mb-1">Primary Address *</label>
            <input
              type="text"
              value={address}
              onChange={(e) => setAddress(e.target.value)}
              placeholder="Street address"
              className="w-full px-3 py-2 rounded-xl bg-panel-2 border border-edge text-sm text-ink focus:outline-none focus:border-brand"
              required
            />
          </div>

          <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <div>
              <label className="block text-xs font-medium text-ink-soft mb-1">City</label>
              <input
                type="text"
                value={city}
                onChange={(e) => setCity(e.target.value)}
                placeholder="City"
                className="w-full px-3 py-2 rounded-xl bg-panel-2 border border-edge text-sm text-ink focus:outline-none focus:border-brand"
              />
            </div>
            <div>
              <label className="block text-xs font-medium text-ink-soft mb-1">Country</label>
              <input
                type="text"
                value={country}
                onChange={(e) => setCountry(e.target.value)}
                placeholder="Country"
                className="w-full px-3 py-2 rounded-xl bg-panel-2 border border-edge text-sm text-ink focus:outline-none focus:border-brand"
              />
            </div>
          </div>

          <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <div>
              <label className="block text-xs font-medium text-ink-soft mb-1">Phone</label>
              <input
                type="text"
                value={phone}
                onChange={(e) => setPhone(e.target.value)}
                placeholder="+256…"
                className="w-full px-3 py-2 rounded-xl bg-panel-2 border border-edge text-sm text-ink focus:outline-none focus:border-brand"
              />
            </div>
            <div>
              <label className="block text-xs font-medium text-ink-soft mb-1">Email</label>
              <input
                type="email"
                value={email}
                onChange={(e) => setEmail(e.target.value)}
                placeholder="hello@business.com"
                className="w-full px-3 py-2 rounded-xl bg-panel-2 border border-edge text-sm text-ink focus:outline-none focus:border-brand"
              />
            </div>
          </div>

          <div className="flex items-center justify-end gap-2 pt-2 border-t border-edge-soft">
            <button
              type="button"
              onClick={onClose}
              className="px-4 py-2 rounded-xl border border-edge text-sm font-medium text-ink-soft hover:text-ink hover:bg-panel-2 transition-colors cursor-pointer"
            >
              Cancel
            </button>
            <button
              type="submit"
              disabled={mutation.isPending}
              className="inline-flex items-center gap-2 px-4 py-2 rounded-xl bg-brand-gradient text-on-brand text-sm font-semibold shadow-md hover:brightness-110 disabled:opacity-60 transition cursor-pointer"
            >
              {mutation.isPending && <Loader2 className="w-4 h-4 animate-spin" />}
              Create Business
            </button>
          </div>
        </form>
      </div>
    </div>
  );
}
