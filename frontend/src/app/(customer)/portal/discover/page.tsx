'use client';

import { MediaImage } from '@/components/ui/MediaImage';
import { motion } from 'framer-motion';
import { Search, Scissors, Clock, Star, ArrowRight, DollarSign, Heart, User, Map as MapIcon } from 'lucide-react';
import { usePortalAuth } from '@/contexts/PortalAuthContext';
import { portalApiClient } from '@/lib/portal-api-client';
import { useQuery } from '@tanstack/react-query';
import { useState } from 'react';
import { useRouter } from 'next/navigation';
import { ProviderDiscoveryMap } from '@/components/discovery/ProviderDiscoveryMap';
import ServiceDetailsDrawer from '@/components/discovery/ServiceDetailsDrawer';
import SpecialistDetailsDrawer from '@/components/discovery/SpecialistDetailsDrawer';
import ProviderDetailsDrawer from '@/components/discovery/ProviderDetailsDrawer';

type Professional = {
  kind: 'specialist' | 'provider';
  id: string;
  name: string;
  sub: string;
  photo?: string | null;
  raw: any;
};

function ProfessionalCard({ item, onOpen }: { item: Professional; onOpen: (item: Professional) => void }) {
  return (
    <div
      className="bg-panel border border-edge rounded-2xl overflow-hidden cursor-pointer group hover:border-brand/40 transition-all"
      onClick={() => onOpen(item)}
    >
      <div className="aspect-[4/3] relative overflow-hidden bg-gradient-to-br from-brand/15 via-panel-2 to-brand-2/10 flex items-center justify-center">
        {item.photo ? (
          <MediaImage
            src={item.photo}
            alt={item.name}
            className="w-full h-full object-cover group-hover:scale-105 transition-transform duration-300"
          />
        ) : (
          <div className="w-14 h-14 rounded-full bg-panel border border-edge flex items-center justify-center">
            <User className="w-7 h-7 text-ink-mute" />
          </div>
        )}
      </div>
      <div className="p-4">
        <h3 className="font-semibold text-ink truncate">{item.name}</h3>
        <p className="text-sm text-ink-soft truncate">{item.sub}</p>
        <span
          className="mt-2 inline-flex items-center gap-1 text-sm font-medium"
          style={{ color: 'var(--brand-primary, var(--brand))' }}
        >
          View profile
          <ArrowRight className="w-3.5 h-3.5" />
        </span>
      </div>
    </div>
  );
}

export default function DiscoverPage() {
  const { customer } = usePortalAuth();
  const router = useRouter();
  const [searchQuery, setSearchQuery] = useState('');
  const [selectedCategory, setSelectedCategory] = useState<string | null>(null);
  const [favorites, setFavorites] = useState<Set<string>>(new Set());
  const [viewMode, setViewMode] = useState<'list' | 'map'>('list');

  // Drawer state
  const [serviceDrawerOpen, setServiceDrawerOpen] = useState(false);
  const [specialistDrawerOpen, setSpecialistDrawerOpen] = useState(false);
  const [salonDrawerOpen, setSalonDrawerOpen] = useState(false);
  const [selectedService, setSelectedService] = useState<any>(null);
  const [selectedSpecialist, setSelectedSpecialist] = useState<any>(null);
  const [selectedProvider, setSelectedProvider] = useState<any>(null);

  const { data: featuredContent, isLoading: featuredLoading } = useQuery({
    queryKey: ['discover-featured'],
    queryFn: () => portalApiClient.get('/discover/featured'),
  });

  const { data: trendingContent, isLoading: trendingLoading } = useQuery({
    queryKey: ['discover-trending'],
    queryFn: () => portalApiClient.get('/discover/trending'),
  });

  const { data: specialists } = useQuery({
    queryKey: ['portal-specialists'],
    queryFn: () => portalApiClient.get('/specialists'),
  });

  const { data: salons } = useQuery({
    queryKey: ['portal-salons'],
    queryFn: () => portalApiClient.get('/salons'),
  });

  const { data: searchResults, isLoading: searchLoading } = useQuery({
    queryKey: ['universal-search', searchQuery],
    queryFn: () => portalApiClient.get(`/search?q=${encodeURIComponent(searchQuery)}`),
    enabled: !!customer && searchQuery.length >= 2,
  });

  // Normalize data - handle both direct arrays and paginated responses
  const specialistsData: any[] = Array.isArray(specialists) ? specialists : specialists?.data || [];
  const salonsData: any[] = Array.isArray(salons) ? salons : salons?.data || [];

  // Featured/trending payloads use the `providers` key (`salons` kept as fallback)
  const featuredProviders: any[] = featuredContent?.providers || featuredContent?.salons || [];
  const trendingProviders: any[] = trendingContent?.providers || trendingContent?.salons || [];
  const featuredSpecialists: any[] = featuredContent?.specialists || [];
  const trendingSpecialists: any[] = trendingContent?.specialists || [];
  const trendingServices: any[] = trendingContent?.services || [];

  const toSpecialist = (s: any): Professional => ({
    kind: 'specialist',
    id: s.id,
    name: s.name || 'Specialist',
    sub: s.role || s.specialties?.[0] || 'Specialist',
    photo: s.photo_url || s.photo,
    raw: s,
  });

  const toProvider = (p: any): Professional => ({
    kind: 'provider',
    id: p.id,
    name: p.display_name || p.name || 'Business',
    sub:
      p.city ||
      (typeof p.business_category === 'string' ? p.business_category : p.business_category?.name) ||
      'Business',
    photo: p.logo_url || p.logo || p.avatar,
    raw: p,
  });

  const dedupe = (items: Professional[]) => {
    const seen = new Set<string>();
    return items.filter((item) => {
      const key = `${item.kind}-${item.id}`;
      if (seen.has(key)) return false;
      seen.add(key);
      return true;
    });
  };

  const categoryLower = selectedCategory?.toLowerCase();
  const matchesCategory = (item: Professional) => {
    if (!categoryLower) return true;
    const haystack = [
      item.name,
      item.sub,
      item.raw?.category,
      ...(Array.isArray(item.raw?.specialties) ? item.raw.specialties : []),
    ]
      .filter(Boolean)
      .map((value) => String(value).toLowerCase());
    return haystack.some((value) => value.includes(categoryLower));
  };

  // "Professionals near you" — featured first, then trending, then directory
  const professionals = dedupe([
    ...featuredSpecialists.map(toSpecialist),
    ...trendingSpecialists.map(toSpecialist),
    ...specialistsData.map(toSpecialist),
    ...featuredProviders.map(toProvider),
    ...trendingProviders.map(toProvider),
    ...salonsData.map(toProvider),
  ])
    .filter(matchesCategory)
    .slice(0, 8);

  const visibleTrendingServices = selectedCategory
    ? trendingServices.filter(
        (service: any) => String(service.category || '').toLowerCase() === categoryLower
      )
    : trendingServices;

  const toggleFavorite = (serviceId: string) => {
    setFavorites((prev) => {
      const newFavorites = new Set(prev);
      if (newFavorites.has(serviceId)) {
        newFavorites.delete(serviceId);
      } else {
        newFavorites.add(serviceId);
      }
      return newFavorites;
    });
  };

  const handleOpenService = (service: any) => {
    setSelectedService(service);
    setServiceDrawerOpen(true);
  };

  const handleOpenSpecialist = (specialist: any) => {
    setSelectedSpecialist(specialist);
    setSpecialistDrawerOpen(true);
  };

  const handleOpenProvider = (provider: any) => {
    setSelectedProvider(provider);
    setSalonDrawerOpen(true);
  };

  const handleOpenProfessional = (item: Professional) => {
    if (item.kind === 'specialist') {
      handleOpenSpecialist(item.raw);
    } else {
      handleOpenProvider(item.raw);
    }
  };

  if (featuredLoading || trendingLoading) {
    return (
      <div className="min-h-[50vh] flex items-center justify-center">
        <div className="text-ink-soft">Loading...</div>
      </div>
    );
  }

  return (
    <div className="space-y-6">
      {/* Scrollable strips (category chips) keep native scrolling but hide the track */}
      <style>{`
        .discover-chips { scrollbar-width: none; }
        .discover-chips::-webkit-scrollbar { display: none; }
      `}</style>
      {/* Header — brand, tagline, headline */}
      <motion.div
        initial={{ opacity: 0, y: 20 }}
        animate={{ opacity: 1, y: 0 }}
        className="flex items-start justify-between gap-4"
      >
        <div>
          <p
            className="font-display text-lg font-bold tracking-tight"
            style={{ color: 'var(--brand-primary, var(--brand))' }}
          >
            TYBUEL
          </p>
          <p className="text-ink-soft mt-0.5">Your beauty &amp; wellness space</p>
          <h1 className="mt-2 text-3xl sm:text-5xl font-display font-bold tracking-tight text-ink leading-[1.1]">
            Discover your next look.
          </h1>
        </div>
        <button
          onClick={() => setViewMode(viewMode === 'list' ? 'map' : 'list')}
          className="flex-shrink-0 flex items-center gap-2 px-4 py-2 bg-panel border border-edge rounded-full text-sm font-medium text-ink-soft hover:text-ink hover:border-edge-strong transition-all"
        >
          {viewMode === 'list' ? (
            <>
              <MapIcon className="w-4 h-4" />
              <span className="hidden sm:inline">Map View</span>
            </>
          ) : (
            <>
              <Search className="w-4 h-4" />
              <span className="hidden sm:inline">List View</span>
            </>
          )}
        </button>
      </motion.div>

      {/* Map View */}
      {viewMode === 'map' && (
        <motion.div
          initial={{ opacity: 0, y: 20 }}
          animate={{ opacity: 1, y: 0 }}
          className="rounded-2xl overflow-hidden border border-edge"
        >
          <div className="h-[600px]">
            <ProviderDiscoveryMap
              onBook={(provider) => router.push(`/portal/bookings/new?provider_id=${provider.id}`)}
            />
          </div>
        </motion.div>
      )}

      {/* List View */}
      {viewMode === 'list' && (
        <>
          {/* Universal Search Bar */}
          <motion.div
            initial={{ opacity: 0, y: 20 }}
            animate={{ opacity: 1, y: 0 }}
            transition={{ delay: 0.1 }}
          >
            <div className="relative">
              <Search className="absolute left-5 top-1/2 -translate-y-1/2 w-5 h-5 text-ink-mute pointer-events-none" />
              <input
                type="text"
                placeholder="Find a service or professional"
                value={searchQuery}
                onChange={(e) => setSearchQuery(e.target.value)}
                className="w-full pl-13 pr-5 py-4 bg-panel border border-edge rounded-full text-ink placeholder:text-ink-soft focus:outline-none focus:border-brand focus:ring-2 focus:ring-brand/25 transition-all shadow-sm"
              />
            </div>
          </motion.div>

          {/* Search Results */}
          {searchQuery.length >= 2 && (
            <motion.div
              initial={{ opacity: 0, y: 20 }}
              animate={{ opacity: 1, y: 0 }}
              transition={{ delay: 0.15 }}
            >
              {searchLoading ? (
                <div className="text-ink-soft">Searching...</div>
              ) : searchResults && searchResults.total > 0 ? (
                <div className="space-y-6">
                  {/* Providers */}
                  {searchResults.providers && searchResults.providers.length > 0 && (
                    <div>
                      <h2 className="text-xl font-bold text-ink mb-4">Providers</h2>
                      <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
                        {searchResults.providers.map((provider: any) => (
                          <div
                            key={provider.id}
                            className="bg-panel border border-edge rounded-2xl p-6 cursor-pointer hover:border-brand/40 transition-all"
                            onClick={() => handleOpenProvider(provider)}
                          >
                            <div className="flex items-center gap-4">
                              <div
                                className="w-14 h-14 rounded-full flex items-center justify-center text-on-brand text-lg font-bold flex-shrink-0"
                                style={{
                                  background:
                                    'linear-gradient(to bottom right, var(--brand-primary, var(--brand)), var(--brand-secondary, var(--brand-2)))',
                                }}
                              >
                                {provider.logo_url ? <MediaImage src={provider.logo_url} alt={provider.display_name} className="size-full rounded-[inherit] object-cover" /> : provider.display_name?.charAt(0)}
                              </div>
                              <div className="flex-1 min-w-0">
                                <h3 className="font-semibold text-ink truncate">
                                  {provider.display_name}
                                </h3>
                                <p className="text-xs text-ink-soft capitalize">
                                  {provider.type_label}
                                </p>
                                <div className="flex items-center gap-1">
                                  <Star
                                    className="w-3 h-3"
                                    style={{ color: 'var(--brand-primary, var(--brand))' }}
                                    fill="currentColor"
                                  />
                                  <span className="text-sm text-ink-soft">
                                    {provider.rating || '0.0'}
                                  </span>
                                  <span className="text-xs text-ink-soft">
                                    ({provider.review_count || 0})
                                  </span>
                                </div>
                              </div>
                            </div>
                          </div>
                        ))}
                      </div>
                    </div>
                  )}

                  {/* Specialists */}
                  {searchResults.specialists && searchResults.specialists.length > 0 && (
                    <div>
                      <h2 className="text-xl font-bold text-ink mb-4">Specialists</h2>
                      <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
                        {searchResults.specialists.map((specialist: any) => (
                          <div
                            key={specialist.id}
                            className="bg-panel border border-edge rounded-2xl p-6 cursor-pointer hover:border-brand/40 transition-all"
                            onClick={() => handleOpenSpecialist(specialist)}
                          >
                            <div className="flex items-center gap-4">
                              <div
                                className="w-14 h-14 rounded-full flex items-center justify-center text-on-brand text-lg font-bold flex-shrink-0"
                                style={{
                                  background:
                                    'linear-gradient(to bottom right, var(--brand-primary, var(--brand)), var(--brand-secondary, var(--brand-2)))',
                                }}
                              >
                                {specialist.photo_url ? <MediaImage src={specialist.photo_url} alt={specialist.name} className="size-full rounded-[inherit] object-cover" /> : specialist.name?.charAt(0)}
                              </div>
                              <div className="flex-1 min-w-0">
                                <h3 className="font-semibold text-ink truncate">
                                  {specialist.name}
                                </h3>
                                <p className="text-xs text-ink-soft">{specialist.role}</p>
                                {specialist.provider && (
                                  <p className="text-xs text-ink-soft">
                                    {specialist.provider.display_name}
                                  </p>
                                )}
                                <div className="flex items-center gap-1">
                                  <Star
                                    className="w-3 h-3"
                                    style={{ color: 'var(--brand-primary, var(--brand))' }}
                                    fill="currentColor"
                                  />
                                  <span className="text-sm text-ink-soft">
                                    {specialist.rating || '0.0'}
                                  </span>
                                  <span className="text-xs text-ink-soft">
                                    ({specialist.review_count || 0})
                                  </span>
                                </div>
                              </div>
                            </div>
                          </div>
                        ))}
                      </div>
                    </div>
                  )}

                  {/* Services */}
                  {searchResults.services && searchResults.services.length > 0 && (
                    <div>
                      <h2 className="text-xl font-bold text-ink mb-4">Services</h2>
                      <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 gap-3">
                        {searchResults.services.map((service: any) => (
                          <MagazineServiceCard
                            key={service.id}
                            service={service}
                            featured={false}
                            isFavorited={favorites.has(service.id)}
                            onFavorite={() => toggleFavorite(service.id)}
                            onOpen={() => handleOpenService(service)}
                          />
                        ))}
                      </div>
                    </div>
                  )}
                </div>
              ) : (
                <div className="bg-panel border border-edge rounded-2xl p-12 text-center">
                  <Search className="w-16 h-16 text-ink-mute mx-auto mb-4" />
                  <h3 className="text-xl font-semibold text-ink mb-2">No results found</h3>
                  <p className="text-ink-soft">Try a different search term</p>
                </div>
              )}
            </motion.div>
          )}

          {/* Default Feeds (shown when no search) */}
          {searchQuery.length < 2 && (
            <>
              {/* Category chips */}
              <motion.div
                initial={{ opacity: 0, y: 20 }}
                animate={{ opacity: 1, y: 0 }}
                transition={{ delay: 0.15 }}
                className="discover-chips flex gap-2.5 overflow-x-auto pb-1 -mx-1 px-1"
              >
                <button
                  onClick={() => setSelectedCategory(null)}
                  className={`flex-shrink-0 px-5 py-2.5 rounded-full text-sm font-medium border transition-all ${
                    selectedCategory === null
                      ? 'bg-brand text-on-brand border-brand shadow-sm'
                      : 'bg-panel text-ink-soft border-edge hover:text-ink hover:border-edge-strong'
                  }`}
                >
                  All
                </button>
                {['Hair', 'Barber', 'Nails', 'Spa', 'Massage', 'Facial', 'Makeup', 'Wellness'].map(
                  (category) => (
                    <button
                      key={category}
                      onClick={() => setSelectedCategory(category)}
                      className={`flex-shrink-0 px-5 py-2.5 rounded-full text-sm font-medium border transition-all ${
                        selectedCategory === category
                          ? 'bg-brand text-on-brand border-brand shadow-sm'
                          : 'bg-panel text-ink-soft border-edge hover:text-ink hover:border-edge-strong'
                      }`}
                    >
                      {category}
                    </button>
                  )
                )}
              </motion.div>

              {/* Experience hero */}
              <motion.div
                initial={{ opacity: 0, y: 20 }}
                animate={{ opacity: 1, y: 0 }}
                transition={{ delay: 0.2 }}
                className="relative overflow-hidden rounded-3xl"
                style={{
                  background:
                    'linear-gradient(135deg, var(--brand-primary, var(--brand)) 0%, var(--brand-secondary, var(--brand-2)) 55%, var(--brand-deep) 100%)',
                }}
              >
                <div className="absolute -right-14 -top-20 w-56 h-56 rounded-full bg-white/10 pointer-events-none" />
                <div className="absolute right-24 -bottom-24 w-44 h-44 rounded-full bg-white/10 pointer-events-none" />
                <div className="relative p-7 sm:p-10">
                  <p className="text-xs font-semibold tracking-[0.18em] uppercase text-white/85">
                    The TYBUEL Experience
                  </p>
                  <h2 className="mt-3 text-3xl sm:text-4xl font-display font-bold text-white leading-tight max-w-[14ch]">
                    Make time for yourself.
                  </h2>
                  <button
                    onClick={() => router.push('/portal/bookings/new')}
                    className="mt-6 inline-flex items-center gap-2 bg-white font-semibold px-7 py-3 rounded-full shadow-lg hover:shadow-xl hover:gap-3 transition-all"
                    style={{ color: 'var(--brand-primary, var(--brand))' }}
                  >
                    Explore
                    <ArrowRight className="w-4 h-4" />
                  </button>
                </div>
              </motion.div>

              {/* Professionals near you */}
              <motion.div
                initial={{ opacity: 0, y: 20 }}
                animate={{ opacity: 1, y: 0 }}
                transition={{ delay: 0.3 }}
              >
                <h2 className="text-xl font-bold text-ink mb-4">Professionals near you</h2>
                {professionals.length > 0 ? (
                  <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 gap-4">
                    {professionals.map((item) => (
                      <ProfessionalCard
                        key={`${item.kind}-${item.id}`}
                        item={item}
                        onOpen={handleOpenProfessional}
                      />
                    ))}
                  </div>
                ) : (
                  <div className="bg-panel border border-edge rounded-2xl p-8 text-center text-ink-soft">
                    No professionals {selectedCategory ? `in ${selectedCategory}` : 'yet'} — check
                    back soon.
                  </div>
                )}
              </motion.div>

              {/* Trending Services */}
              {visibleTrendingServices.length > 0 && (
                <motion.div
                  initial={{ opacity: 0, y: 20 }}
                  animate={{ opacity: 1, y: 0 }}
                  transition={{ delay: 0.4 }}
                >
                  <h2 className="text-xl font-bold text-ink mb-4">Trending Services</h2>
                  <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 gap-3">
                    {visibleTrendingServices.map((service: any) => (
                      <MagazineServiceCard
                        key={service.id}
                        service={service}
                        featured={false}
                        isFavorited={favorites.has(service.id)}
                        onFavorite={() => toggleFavorite(service.id)}
                        onOpen={() => handleOpenService(service)}
                      />
                    ))}
                  </div>
                </motion.div>
              )}
            </>
          )}
        </>
      )}

      {/* Drawers */}
      {selectedService && (
        <ServiceDetailsDrawer
          isOpen={serviceDrawerOpen}
          onClose={() => setServiceDrawerOpen(false)}
          service={selectedService}
        />
      )}

      {selectedSpecialist && (
        <SpecialistDetailsDrawer
          isOpen={specialistDrawerOpen}
          onClose={() => setSpecialistDrawerOpen(false)}
          specialist={selectedSpecialist}
        />
      )}

      {selectedProvider && (
        <ProviderDetailsDrawer
          isOpen={salonDrawerOpen}
          onClose={() => setSalonDrawerOpen(false)}
          provider={selectedProvider}
        />
      )}
    </div>
  );
}

function MagazineServiceCard({
  service,
  featured,
  isFavorited,
  onFavorite,
  onOpen,
}: {
  service: any;
  featured: boolean;
  isFavorited: boolean;
  onFavorite: () => void;
  onOpen: () => void;
}) {
  return (
    <div
      className="bg-panel border border-edge overflow-hidden cursor-pointer group hover:border-brand/40 transition-all rounded-2xl"
      style={{
        boxShadow: featured
          ? 'var(--shadow-md, 0 4px 12px rgba(0,0,0,0.08))'
          : 'var(--shadow-sm, 0 2px 8px rgba(0,0,0,0.05))',
      }}
      onClick={onOpen}
    >
      <div className="relative h-28 bg-gradient-to-br from-brand/10 to-brand-2/10 flex items-center justify-center overflow-hidden">
        <Scissors className="w-12 h-12 text-brand-ink group-hover:scale-110 transition-transform duration-300" />
        <div className="absolute top-2 right-2">
          <Heart
            className={`w-4 h-4 transition-colors ${isFavorited ? 'fill-red-500 text-red-500' : 'text-ink-soft hover:text-red-500'}`}
            onClick={(e) => {
              e.stopPropagation();
              onFavorite();
            }}
          />
        </div>
      </div>
      <div className="p-4">
        <div className="flex items-center gap-2 mb-2">
          <span
            className="text-xs font-medium px-2 py-0.5 rounded-full"
            style={{
              backgroundColor: 'color-mix(in srgb, var(--brand-primary, var(--brand)) 14%, transparent)',
              color: 'var(--brand-primary, var(--brand))',
            }}
          >
            {service.category || 'Service'}
          </span>
          {service.rating && (
            <div className="flex items-center gap-1">
              <Star
                className="w-3 h-3"
                style={{ color: 'var(--brand-primary, var(--brand))' }}
                fill="currentColor"
              />
              <span className="text-xs text-ink-soft">{service.rating}</span>
            </div>
          )}
        </div>
        <h3 className="font-semibold text-sm text-ink mb-1 line-clamp-1">{service.name}</h3>
        <p className="text-xs text-ink-soft mb-3 line-clamp-1">
          {service.description || 'Professional service'}
        </p>
        <div className="flex items-center justify-between">
          <div className="flex items-center gap-1 text-xs text-ink-soft">
            <Clock className="w-3 h-3" />
            <span>{service.duration} min</span>
          </div>
          <div
            className="flex items-center gap-1 text-sm font-semibold"
            style={{ color: 'var(--brand-primary, var(--brand))' }}
          >
            <DollarSign className="w-3 h-3" />
            <span>{service.price}</span>
          </div>
        </div>
      </div>
    </div>
  );
}
