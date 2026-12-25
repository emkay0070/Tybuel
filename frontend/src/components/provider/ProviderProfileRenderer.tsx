import { MediaImage } from '@/components/ui/MediaImage';
import { motion } from 'framer-motion';
import { MapPin, Phone, Clock, Star, Users, Check } from 'lucide-react';

export interface ProviderProfileProps {
  mode: 'preview' | 'public';
  providerData: {
    name: string;
    logo?: string;
    logo_url?: string;
    description?: string;
    category?: string;
    vibe?: string;
    phone?: string;
    address?: string;
  };
  services: { id: string; name: string; category: string; price: number | string; duration: number; enabled?: boolean }[];
  team: { id: string; name: string; role: string; photo?: string }[];
  // Opening hours captured in onboarding; optional so the renderer stays usable
  // anywhere a profile is shown without a workspace payload.
  hours?: { day: string; open: string; close: string }[];
}

export default function ProviderProfileRenderer({ mode, providerData, services, team, hours = [] }: ProviderProfileProps) {
  const isPreview = mode === 'preview';

  const activeServices = services.filter(s => s.enabled !== false);

  // Fallback defaults for empty states during preview
  const displayName = providerData.name || providerData.category || 'Your Space';
  const displayCategory = providerData.category || 'Beauty & Wellness';
  const displayVibe = providerData.vibe || 'Premium Experience';

  return (
    <div className="w-full h-full bg-[#0A0A0C] text-white overflow-y-auto flex flex-col font-sans">
      {/* Header / Cover */}
      <div className="relative w-full pt-[40%] bg-gradient-to-br from-[#1C1C22] to-[#0A0A0C] border-b border-white/[0.04]">
        {/* Abstract Pattern overlay */}
        <div className="absolute inset-0 opacity-20 bg-[radial-gradient(ellipse_at_center,_var(--tw-gradient-stops))] from-accent-gold/10 via-transparent to-transparent" />
        
        {/* Logo overlapping the bottom edge */}
        <div className="absolute -bottom-10 left-6">
          <div className="w-24 h-24 rounded-2xl bg-[#1C1C22] border border-white/10 flex items-center justify-center overflow-hidden shadow-2xl">
            {providerData.logo_url ? (
              <MediaImage src={providerData.logo_url} alt="Logo" className="w-full h-full object-cover" />
            ) : (
              <span className="text-3xl font-light text-white/30">
                {displayName.charAt(0).toUpperCase()}
              </span>
            )}
          </div>
        </div>
      </div>

      <div className="px-6 pt-14 pb-8 flex-1 flex flex-col gap-8">
        {/* Title & Info */}
        <div className="flex flex-col gap-3">
          <h1 className="text-3xl font-semibold tracking-tight text-white">{displayName}</h1>
          <div className="flex flex-wrap items-center gap-3 text-sm text-white/60">
            <span className="px-2 py-0.5 rounded-md bg-white/[0.04] border border-white/[0.04] text-white/80">
              {displayCategory}
            </span>
            <span className="flex items-center gap-1.5">
              <Star className="w-3.5 h-3.5 text-accent-gold" />
              {displayVibe}
            </span>
          </div>

          {providerData.description && (
            <p className="text-white/70 text-sm leading-relaxed mt-2 max-w-lg">
              {providerData.description}
            </p>
          )}

          <div className="flex flex-col gap-2 mt-2 text-sm text-white/50">
            {providerData.address && (
              <div className="flex items-center gap-2">
                <MapPin className="w-4 h-4" />
                {providerData.address}
              </div>
            )}
            {providerData.phone && (
              <div className="flex items-center gap-2">
                <Phone className="w-4 h-4" />
                {providerData.phone}
              </div>
            )}
          </div>
        </div>

        {/* CTA (Disabled in preview) */}
        <div className="mt-2">
          <button 
            className="w-full sm:w-auto px-8 py-3.5 bg-gradient-to-r from-brand to-brand-2 text-on-brand font-semibold rounded-xl hover:opacity-90 transition disabled:opacity-50 disabled:cursor-not-allowed"
            disabled={isPreview}
          >
            Book Appointment
          </button>
        </div>

        <div className="h-px w-full bg-white/[0.04]" />

        {/* Opening hours */}
        {hours.length > 0 && (
          <div className="flex flex-col gap-4">
            <h2 className="text-lg font-medium text-white/90 flex items-center gap-2">
              <Clock className="w-5 h-5 text-white/50" />
              Opening Hours
            </h2>
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-2">
              {hours.map((h) => (
                <div key={h.day} className="flex items-center justify-between px-4 py-2.5 rounded-xl bg-white/[0.02] border border-white/[0.04] text-sm">
                  <span className="text-white/70 capitalize">{h.day}</span>
                  <span className="text-white/90 font-medium">{h.open} – {h.close}</span>
                </div>
              ))}
            </div>
          </div>
        )}

        {/* Services */}
        <div className="flex flex-col gap-4">
          <h2 className="text-lg font-medium text-white/90">Services</h2>
          {activeServices.length > 0 ? (
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
              {activeServices.map(service => (
                <div key={service.id} className="p-4 rounded-xl bg-white/[0.02] border border-white/[0.04] flex justify-between items-start">
                  <div className="flex flex-col gap-1">
                    <span className="font-medium text-white/90">{service.name}</span>
                    <span className="text-xs text-white/50">{service.category} • {service.duration} min</span>
                  </div>
                  <span className="font-semibold text-accent-gold">
                    {service.price === 0 ? 'Free' : (service.price === '' ? 'TBD' : `UGX ${Number(service.price).toLocaleString('en-UG', { minimumFractionDigits: 0, maximumFractionDigits: 0 })}`)}
                  </span>
                </div>
              ))}
            </div>
          ) : (
            <div className="text-sm text-white/40 italic p-4 rounded-xl border border-dashed border-white/10 text-center">
              No services added yet.
            </div>
          )}
        </div>

        {/* Team */}
        {team.length > 0 && (
          <div className="flex flex-col gap-4 mt-4">
            <h2 className="text-lg font-medium text-white/90 flex items-center gap-2">
              <Users className="w-5 h-5 text-white/50" />
              Our Team
            </h2>
            <div className="flex overflow-x-auto gap-4 pb-4 snap-x">
              {team.map(member => (
                <div key={member.id} className="flex flex-col items-center gap-2 min-w-[80px] snap-start">
                  <div className="w-16 h-16 rounded-full bg-[#1C1C22] border border-white/10 flex items-center justify-center overflow-hidden">
                    {member.photo ? (
                      <MediaImage src={member.photo} alt={member.name} className="w-full h-full object-cover" />
                    ) : (
                      <span className="text-lg font-medium text-white/30">{member.name.charAt(0).toUpperCase()}</span>
                    )}
                  </div>
                  <div className="flex flex-col items-center text-center">
                    <span className="text-sm font-medium text-white/90">{member.name.split(' ')[0]}</span>
                    <span className="text-[10px] text-white/50">{member.role}</span>
                  </div>
                </div>
              ))}
            </div>
          </div>
        )}
      </div>
    </div>
  );
}
