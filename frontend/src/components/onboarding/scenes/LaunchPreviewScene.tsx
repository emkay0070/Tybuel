'use client';

import { useOnboarding } from '@/contexts/OnboardingContext';
import { useCategory } from '@/contexts/CategoryContext';
import { motion } from 'framer-motion';
import { ArrowLeft, ArrowRight, Check, Store, Phone, MapPin, Clock, Users, Sparkles } from 'lucide-react';
import ProviderProfileRenderer from '@/components/provider/ProviderProfileRenderer';

function formatPrice(price: number | string): string {
  if (price === '' || price === null || price === undefined) return 'TBD';
  const amount = Number(price);
  if (Number.isNaN(amount)) return String(price);
  if (amount === 0) return 'Free';
  return `UGX ${amount.toLocaleString('en-UG', { minimumFractionDigits: 0, maximumFractionDigits: 0 })}`;
}

export default function LaunchPreviewScene() {
  const { providerData, services, staff, workspaceData, goNext, goPrev } = useOnboarding();
  const { terminology, category } = useCategory();

  // Never surface the raw slug — resolve the readable category label.
  const displayCategory = category?.short_name || category?.name || providerData.category || terminology.business;
  const activeServices = services.filter((s) => s.enabled !== false);
  const hours = workspaceData.workingDays
    .map((day) => ({ day, ...(workspaceData.openingHours[day] ?? { open: '', close: '' }) }))
    .filter((h) => h.open && h.close);

  const previewProviderData = { ...providerData, category: displayCategory };

  return (
    <div className="w-full min-h-full px-4 py-10 lg:py-14">
      <div className="max-w-6xl mx-auto">
        {/* Header */}
        <motion.div
          initial={{ opacity: 0, y: 16 }}
          animate={{ opacity: 1, y: 0 }}
          transition={{ duration: 0.5 }}
          className="text-center mb-10"
        >
          <div className="inline-flex items-center gap-2 px-3 py-1.5 rounded-full bg-brand/12 border border-brand/30 mb-5">
            <Sparkles className="w-4 h-4 text-brand-ink" />
            <span className="text-brand-ink text-xs font-semibold tracking-wide">
              Your world is live
            </span>
          </div>
          <h2 className="font-display text-3xl md:text-4xl font-bold text-ink mb-3">
            Meet {providerData.name || `your ${terminology.business.toLowerCase()}`} ✨
          </h2>
          <p className="text-ink-soft text-base max-w-lg mx-auto">
            Everything you entered, exactly as your {terminology.customerPlural.toLowerCase()} will see it.
            Review it, then choose the tools to help it grow.
          </p>
        </motion.div>

        <div className="grid grid-cols-1 lg:grid-cols-[minmax(0,1fr)_400px] gap-8 items-start">
          {/* === Recap === */}
          <motion.div
            initial={{ opacity: 0, y: 16 }}
            animate={{ opacity: 1, y: 0 }}
            transition={{ duration: 0.5, delay: 0.08 }}
            className="space-y-5"
          >
            {/* Business */}
            <section className="p-5 rounded-2xl bg-panel border border-edge shadow-sm">
              <h3 className="flex items-center gap-2 text-ink font-semibold mb-4">
                <Store className="w-4 h-4 text-brand-ink" />
                The business
              </h3>
              <div className="space-y-3 text-sm">
                <div className="flex items-start justify-between gap-4">
                  <span className="text-ink-mute">Name</span>
                  <span className="text-ink font-medium text-right">{providerData.name || '—'}</span>
                </div>
                <div className="flex items-start justify-between gap-4">
                  <span className="text-ink-mute">Type</span>
                  <span className="text-ink font-medium text-right">{displayCategory}</span>
                </div>
                {providerData.vibe && (
                  <div className="flex items-start justify-between gap-4">
                    <span className="text-ink-mute">Vibe</span>
                    <span className="text-ink font-medium text-right">{providerData.vibe}</span>
                  </div>
                )}
                {providerData.description && (
                  <div className="pt-1">
                    <span className="text-ink-mute block mb-1">Story</span>
                    <p className="text-ink-soft leading-relaxed">{providerData.description}</p>
                  </div>
                )}
              </div>
            </section>

            {/* Contact */}
            <section className="p-5 rounded-2xl bg-panel border border-edge shadow-sm">
              <h3 className="flex items-center gap-2 text-ink font-semibold mb-4">
                <Phone className="w-4 h-4 text-brand-ink" />
                How to reach you
              </h3>
              <div className="space-y-3 text-sm">
                <div className="flex items-center gap-2 text-ink-soft">
                  <Phone className="w-3.5 h-3.5 text-ink-mute" />
                  {providerData.phone || <span className="text-ink-mute italic">Not provided</span>}
                </div>
                <div className="flex items-center gap-2 text-ink-soft">
                  <MapPin className="w-3.5 h-3.5 text-ink-mute" />
                  {providerData.address || <span className="text-ink-mute italic">Not provided</span>}
                </div>
              </div>
            </section>

            {/* Services */}
            <section className="p-5 rounded-2xl bg-panel border border-edge shadow-sm">
              <h3 className="flex items-center gap-2 text-ink font-semibold mb-4">
                <Sparkles className="w-4 h-4 text-brand-ink" />
                {activeServices.length} service{activeServices.length === 1 ? '' : 's'}
              </h3>
              {activeServices.length > 0 ? (
                <ul className="space-y-2">
                  {activeServices.map((s) => (
                    <li key={s.id} className="flex items-center justify-between gap-4 text-sm">
                      <span className="text-ink-soft truncate">
                        {s.name}
                        <span className="text-ink-mute"> · {s.duration} min</span>
                      </span>
                      <span className="text-ink font-medium shrink-0">{formatPrice(s.price)}</span>
                    </li>
                  ))}
                </ul>
              ) : (
                <p className="text-ink-mute text-sm italic">No services added yet.</p>
              )}
            </section>

            {/* Team */}
            <section className="p-5 rounded-2xl bg-panel border border-edge shadow-sm">
              <h3 className="flex items-center gap-2 text-ink font-semibold mb-4">
                <Users className="w-4 h-4 text-brand-ink" />
                {staff.length} team member{staff.length === 1 ? '' : 's'}
              </h3>
              {staff.length > 0 ? (
                <ul className="space-y-2">
                  {staff.map((m) => (
                    <li key={m.id} className="flex items-center gap-3 text-sm">
                      <span className="w-7 h-7 rounded-lg bg-brand/15 border border-brand/25 flex items-center justify-center text-brand-ink text-xs font-semibold shrink-0 overflow-hidden">
                        {m.photo ? (
                          <img src={m.photo} alt={m.name} className="w-full h-full object-cover" />
                        ) : (
                          m.name.charAt(0).toUpperCase()
                        )}
                      </span>
                      <span className="text-ink font-medium">{m.name}</span>
                      <span className="text-ink-mute">{m.role}</span>
                    </li>
                  ))}
                </ul>
              ) : (
                <p className="text-ink-mute text-sm italic">No team members added yet.</p>
              )}
            </section>

            {/* Hours */}
            <section className="p-5 rounded-2xl bg-panel border border-edge shadow-sm">
              <h3 className="flex items-center gap-2 text-ink font-semibold mb-4">
                <Clock className="w-4 h-4 text-brand-ink" />
                Opening hours
              </h3>
              {hours.length > 0 ? (
                <ul className="grid grid-cols-1 sm:grid-cols-2 gap-2">
                  {hours.map((h) => (
                    <li key={h.day} className="flex items-center justify-between text-sm text-ink-soft">
                      <span className="capitalize">{h.day}</span>
                      <span className="text-ink font-medium">{h.open} – {h.close}</span>
                    </li>
                  ))}
                </ul>
              ) : (
                <p className="text-ink-mute text-sm italic">No opening hours set yet.</p>
              )}
            </section>
          </motion.div>

          {/* === Live preview === */}
          <motion.div
            initial={{ opacity: 0, y: 16 }}
            animate={{ opacity: 1, y: 0 }}
            transition={{ duration: 0.5, delay: 0.16 }}
            className="flex flex-col items-center gap-4"
          >
            <p className="text-ink-soft text-xs flex items-center gap-1.5">
              <Check className="w-3.5 h-3.5 text-brand-ink" />
              Live preview of your public page
            </p>
            <div className="flex justify-center">
              <div className="w-[375px] h-[812px] bg-canvas rounded-[3rem] border-[8px] border-[#1A073D] overflow-hidden shadow-2xl relative flex flex-col ring-1 ring-brand/25 shrink-0 transform scale-[0.85] sm:scale-95 lg:scale-90 origin-top">
                <div className="absolute top-0 inset-x-0 h-7 flex justify-center z-50">
                  <div className="w-32 h-6 bg-[#1A073D] rounded-b-3xl" />
                </div>
                <ProviderProfileRenderer
                  mode="preview"
                  providerData={previewProviderData}
                  hours={hours}
                  services={services}
                  team={staff}
                />
              </div>
            </div>
          </motion.div>
        </div>

        {/* Navigation */}
        <motion.div
          initial={{ opacity: 0 }}
          animate={{ opacity: 1 }}
          transition={{ delay: 0.3 }}
          className="flex items-center justify-between mt-10 gap-3"
        >
          <button
            type="button"
            onClick={goPrev}
            className="flex items-center gap-2 px-4 py-2.5 rounded-xl bg-panel border border-edge text-ink-soft hover:text-ink hover:bg-panel-2 transition-all duration-200 text-sm cursor-pointer shadow-sm"
          >
            <ArrowLeft className="w-4 h-4" />
            Back
          </button>

          <button
            type="button"
            onClick={goNext}
            className="flex items-center gap-2 px-6 py-3 rounded-2xl bg-brand-gradient text-on-brand font-semibold text-sm hover:brightness-110 active:scale-[0.97] transition-all duration-200 shadow-xl shadow-brand/25 cursor-pointer"
          >
            Continue
            <ArrowRight className="w-4 h-4" />
          </button>
        </motion.div>
      </div>
    </div>
  );
}
