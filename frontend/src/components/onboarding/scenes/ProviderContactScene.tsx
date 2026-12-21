'use client';

import { useOnboarding } from '@/contexts/OnboardingContext';
import { useCategory } from '@/contexts/CategoryContext';
import { Phone, Mail, Clock, DollarSign, MapPin } from 'lucide-react';
import SceneLayout from './SceneLayout';
import LocationPicker from '@/components/shared/LocationPicker';
import { useCallback } from 'react';

const timezones = [
  'Africa/Kampala',
  'Africa/Nairobi',
  'Africa/Lagos',
  'Africa/Johannesburg',
  'Europe/London',
  'America/New_York',
  'America/Los_Angeles',
];

const currencies = [
  { code: 'UGX', name: 'Ugandan Shilling' },
  { code: 'KES', name: 'Kenyan Shilling' },
  { code: 'NGN', name: 'Nigerian Naira' },
  { code: 'USD', name: 'US Dollar' },
  { code: 'EUR', name: 'Euro' },
  { code: 'GBP', name: 'British Pound' },
];

const inputClass =
  'w-full px-5 py-4 rounded-2xl bg-field border border-field-border hover:border-field-border-hover text-ink placeholder:text-ink-mute focus:outline-none focus:border-brand focus:ring-2 focus:ring-brand/20 transition-all duration-200 shadow-sm';

const iconClass = 'absolute left-4 top-1/2 -translate-y-1/2 w-4 h-4 text-ink-mute pointer-events-none';

export default function ProviderContactScene() {
  const { providerData, setProviderData } = useOnboarding();
  const { terminology } = useCategory();

  const update = (field: string, value: string | number) => {
    setProviderData({ ...providerData, [field]: value });
  };

  const handleLocationChange = useCallback(
    (lat: number, lng: number, resolvedAddress?: string) => {
      setProviderData({
        ...providerData,
        lat,
        lng,
        ...(resolvedAddress && !providerData.address.trim() ? { address: resolvedAddress } : {}),
      });
    },
    [providerData, setProviderData],
  );

  const handleAddressSelect = useCallback(
    (address: string) => {
      setProviderData({ ...providerData, address });
    },
    [providerData, setProviderData],
  );

  // A primary Location without an address cannot be found or booked by a
  // customer, so completion requires one (PR-2 D5). Map coordinates are
  // optional enrichment — never required, never fabricated.
  const isValid = !!providerData.email && !!providerData.address.trim();

  return (
    <SceneLayout nextDisabled={!isValid}>
      <div className="text-center mb-10">
        <p className="text-brand-ink text-xs font-semibold tracking-widest uppercase mb-3 font-mono">
          Your {terminology.business}
        </p>
        <h2 className="font-display text-3xl md:text-4xl font-bold text-ink mb-3">
          Where is your {terminology.business.toLowerCase()} located?
        </h2>
        <p className="text-ink-soft text-base">
          Contact details and location — shown to clients when they book.
        </p>
      </div>

      <div className="space-y-4">
        {/* Address — required so every onboarded business has a valid primary Location */}
        <div>
          <label className="block text-xs font-semibold text-ink-soft tracking-widest uppercase mb-2 font-mono">
            Address <span className="text-brand-ink">*</span>
          </label>
          <div className="relative">
            <MapPin className={iconClass} />
            <input
              type="text"
              value={providerData.address}
              onChange={(e) => update('address', e.target.value)}
              placeholder="Street, area, city"
              className={`${inputClass} pl-11`}
            />
          </div>
          <p className="text-ink-mute text-xs mt-1.5">
            Required — this is how clients find and book your {terminology.business.toLowerCase()}.
          </p>
        </div>

        {/* Phone */}
        <div>
          <label className="block text-xs font-semibold text-ink-soft tracking-widest uppercase mb-2 font-mono">
            Phone
          </label>
          <div className="relative">
            <Phone className={iconClass} />
            <input
              type="tel"
              value={providerData.phone}
              onChange={(e) => update('phone', e.target.value)}
              placeholder="+256 700 000 000"
              className={`${inputClass} pl-11`}
            />
          </div>
        </div>

        {/* Email */}
        <div>
          <label className="block text-xs font-semibold text-ink-soft tracking-widest uppercase mb-2 font-mono">
            Email
          </label>
          <div className="relative">
            <Mail className={iconClass} />
            <input
              type="email"
              value={providerData.email}
              onChange={(e) => update('email', e.target.value)}
              placeholder="hello@yoursalon.com"
              className={`${inputClass} pl-11`}
            />
          </div>
        </div>

        {/* Geolocation Detection & Map — optional enrichment only (PR-2 D5) */}
        <div>
          <LocationPicker
            lat={providerData.lat}
            lng={providerData.lng}
            onLocationChange={handleLocationChange}
            onAddressSelect={handleAddressSelect}
          />
          <p className="text-ink-mute text-xs mt-1.5">
            Optional — dropping a pin improves directions, but your address alone is enough.
          </p>
        </div>

        {/* Timezone + Currency row */}
        <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
          <div>
            <label className="block text-xs font-semibold text-ink-soft tracking-widest uppercase mb-2 font-mono">
              Timezone
            </label>
            <div className="relative">
              <Clock className={iconClass} />
              <select
                value={providerData.timezone}
                onChange={(e) => update('timezone', e.target.value)}
                className={`${inputClass} pl-11 appearance-none cursor-pointer`}
              >
                {timezones.map((tz) => (
                  <option key={tz} value={tz} className="bg-panel text-ink">
                    {tz}
                  </option>
                ))}
              </select>
            </div>
          </div>

          <div>
            <label className="block text-xs font-semibold text-ink-soft tracking-widest uppercase mb-2 font-mono">
              Currency
            </label>
            <div className="relative">
              <DollarSign className={iconClass} />
              <select
                value={providerData.currency}
                onChange={(e) => update('currency', e.target.value)}
                className={`${inputClass} pl-11 appearance-none cursor-pointer`}
              >
                {currencies.map((c) => (
                  <option key={c.code} value={c.code} className="bg-panel text-ink">
                    {c.code} — {c.name}
                  </option>
                ))}
              </select>
            </div>
          </div>
        </div>
      </div>
    </SceneLayout>
  );
}
