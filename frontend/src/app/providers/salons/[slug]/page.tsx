'use client';

import { MediaImage } from '@/components/ui/MediaImage';
import { useEffect, useState, use } from 'react';
import { useRouter } from 'next/navigation';
import { motion } from 'framer-motion';
import { MapPin, Phone, Mail, Clock, ArrowRight, Scissors, Star, Shield, Loader2, Menu, X } from 'lucide-react';
import { apiClient } from '@/lib/api-client';
import { TenantBrandProvider, useTenantBrand } from '@/contexts/TenantBrandContext';
import { CategoryProvider, useCategory } from '@/contexts/CategoryContext';

interface SalonData {
  id: string;
  name: string;
  slug: string;
  description: string;
  address: string;
  phone: string;
  email: string;
  logo: string | null;
  logo_url?: string;
  category_id?: string;
  category_slug?: string | null;
  business_category?: { name: string } | null;
}

interface Service {
  id: string;
  name: string;
  category: string;
  price: number;
  duration: number;
}

interface StaffMember {
  id: string;
  name: string;
  role: string;
}

function SalonLandingPageContent({ params }: { params: Promise<{ slug: string }> }) {
  const router = useRouter();
  const { brand } = useTenantBrand();
  const { setCategorySlug, terminology } = useCategory();
  const unwrappedParams = use(params);
  const [salon, setSalon] = useState<SalonData | null>(null);
  const [services, setServices] = useState<Service[]>([]);
  const [staff, setStaff] = useState<StaffMember[]>([]);
  const [isLoading, setIsLoading] = useState(true);
  const [mobileMenuOpen, setMobileMenuOpen] = useState(false);
  const [activeTab, setActiveTab] = useState('home');

  useEffect(() => {
    async function loadData() {
      try {
        const salonData = await apiClient.getProviderBySlug(unwrappedParams.slug);
        setSalon(salonData);

        setCategorySlug(salonData.category_slug ?? null);
        setServices(salonData.services ?? []);
        setStaff(await apiClient.getAssignableSpecialists(unwrappedParams.slug, salonData.primary_location_id));

        // Load scoped reviews for this salon
        const reviewsData = await apiClient.get(`/v1/reviews?subject_type=salon&subject_id=${salonData.id}`);
        setSalon(prev => prev ? { ...prev, reviews: reviewsData.data } : prev);
      } catch (err) {
        console.error("Failed to load salon data", err);
      } finally {
        setIsLoading(false);
      }
    }

    loadData();
  }, [unwrappedParams.slug, setCategorySlug]);

  if (isLoading) {
    return (
      <div className="min-h-screen bg-canvas flex items-center justify-center">
        <Loader2 className="w-10 h-10 text-brand-ink animate-spin" />
      </div>
    );
  }

  if (!salon) {
    return (
      <div className="min-h-screen bg-canvas flex flex-col items-center justify-center text-ink">
        <h1 className="text-3xl font-display font-bold mb-4">Destination Not Found</h1>
        <p className="text-ink-soft">We couldn't find a beauty or wellness destination with this URL.</p>
      </div>
    );
  }

  return (
    <div className="min-h-screen text-ink selection:bg-brand/30" style={{ backgroundColor: 'var(--brand-background, var(--canvas))' }}>
      {/* ── HEADER NAVIGATION ─────────────────────────────────────────── */}
      <header className="fixed top-0 left-0 right-0 z-50 bg-panel/80 backdrop-blur-xl border-b border-edge-soft">
        <div className="container mx-auto px-6 max-w-5xl">
          <div className="flex items-center justify-between h-16">
            {/* Logo */}
            <div className="flex items-center gap-3">
              {salon.logo_url ? (
                <MediaImage src={salon.logo_url} alt={salon.name} className="w-10 h-10 rounded-xl object-cover" />
              ) : (
                <div 
                  className="w-10 h-10 rounded-xl flex items-center justify-center text-lg font-display font-bold"
                  style={{ 
                    background: `linear-gradient(to bottom right, var(--brand-primary, var(--brand)), var(--brand-secondary, var(--brand-2)))`,
                    color: 'var(--on-brand)'
                  }}
                >
                  {salon.name.substring(0, 2)}
                </div>
              )}
              <span className="font-display font-semibold text-ink hidden sm:block">{salon.name}</span>
            </div>

            {/* Desktop Nav Tabs */}
            <nav className="hidden md:flex items-center gap-1">
              {[
                { id: 'home', label: 'Home' },
                { id: 'services', label: 'Services' },
                { id: 'team', label: 'Team' },
                { id: 'contact', label: 'Contact' },
              ].map((tab) => (
                <button
                  key={tab.id}
                  onClick={() => {
                    setActiveTab(tab.id);
                    const element = document.getElementById(tab.id);
                    if (element) {
                      element.scrollIntoView({ behavior: 'smooth' });
                    }
                  }}
                  className={`px-4 py-2 rounded-lg text-sm font-medium transition-all cursor-pointer ${
                    activeTab === tab.id
                      ? 'text-on-brand'
                      : 'text-ink-soft hover:text-ink'
                  }`}
                  style={{
                    background: activeTab === tab.id 
                      ? `linear-gradient(to right, var(--brand-primary, var(--brand)), var(--brand-secondary, var(--brand-2)))`
                      : 'transparent'
                  }}
                >
                  {tab.label}
                </button>
              ))}
            </nav>

            {/* Book Button (Desktop) */}
            <motion.button
              onClick={() => router.push(`/providers/${unwrappedParams.slug}/book`)}
              className="hidden md:block px-5 py-2 text-on-brand font-semibold rounded-xl text-sm cursor-pointer"
              style={{ 
                background: `linear-gradient(to right, var(--brand-primary, var(--brand)), var(--brand-secondary, var(--brand-2)))`,
                borderRadius: 'var(--brand-border-radius, 12px)'
              }}
            >
              Book Now
            </motion.button>

            {/* Mobile Menu Toggle */}
            <button
              onClick={() => setMobileMenuOpen(!mobileMenuOpen)}
              className="md:hidden p-2 text-ink-soft hover:text-ink cursor-pointer"
            >
              {mobileMenuOpen ? <X className="w-6 h-6" /> : <Menu className="w-6 h-6" />}
            </button>
          </div>

          {/* Mobile Menu */}
          {mobileMenuOpen && (
            <motion.div
              initial={{ opacity: 0, y: -10 }}
              animate={{ opacity: 1, y: 0 }}
              className="md:hidden py-4 border-t border-edge-soft"
            >
              <div className="flex flex-col gap-2">
                {[
                  { id: 'home', label: 'Home' },
                  { id: 'services', label: 'Services' },
                  { id: 'team', label: 'Team' },
                  { id: 'contact', label: 'Contact' },
                ].map((tab) => (
                  <button
                    key={tab.id}
                    onClick={() => {
                      setActiveTab(tab.id);
                      setMobileMenuOpen(false);
                      const element = document.getElementById(tab.id);
                      if (element) {
                        element.scrollIntoView({ behavior: 'smooth' });
                      }
                    }}
                    className={`px-4 py-3 rounded-lg text-left text-sm font-medium transition-all cursor-pointer ${
                      activeTab === tab.id
                        ? 'text-on-brand'
                        : 'text-ink-soft hover:text-ink'
                    }`}
                    style={{
                      background: activeTab === tab.id
                        ? `linear-gradient(to right, var(--brand-primary, var(--brand)), var(--brand-secondary, var(--brand-2)))`
                        : 'transparent'
                    }}
                  >
                    {tab.label}
                  </button>
                ))}
                <motion.button
                  onClick={() => {
                    setMobileMenuOpen(false);
                    router.push(`/providers/${unwrappedParams.slug}/book`);
                  }}
                  className="px-4 py-3 text-on-brand font-semibold rounded-lg text-sm mt-2 cursor-pointer"
                  style={{ 
                    background: `linear-gradient(to right, var(--brand-primary, var(--brand)), var(--brand-secondary, var(--brand-2)))`,
                    borderRadius: 'var(--brand-border-radius, 12px)'
                  }}
                >
                  Book Now
                </motion.button>
              </div>
            </motion.div>
          )}
        </div>
      </header>

      {/* ── HERO SECTION ─────────────────────────────────────────────── */}
      <section id="home" className="relative pt-32 pb-24 lg:pt-48 lg:pb-32 overflow-hidden border-b border-edge-soft">
        <div className="absolute inset-0 z-0">
          <div className="absolute inset-0 bg-canvas" />
          <div 
            className="absolute top-0 right-0 w-[800px] h-[800px] rounded-full blur-[120px] pointer-events-none"
            style={{ 
              background: `radial-gradient(ellipse, color-mix(in oklab, var(--brand-secondary, var(--brand-2)) 18%, transparent), transparent)`
            }}
          />
        </div>
        
        <div className="container relative z-10 mx-auto px-6 max-w-5xl text-center">
          <motion.div 
            initial={{ opacity: 0, y: 20 }}
            animate={{ opacity: 1, y: 0 }}
            className="inline-flex items-center gap-2 px-3 py-1.5 rounded-full border text-xs font-mono mb-8"
            style={{ 
              backgroundColor: 'color-mix(in oklab, var(--brand-primary, var(--brand)) 14%, transparent)',
              borderColor: 'color-mix(in oklab, var(--brand-primary, var(--brand)) 28%, transparent)',
              color: 'var(--brand-primary, var(--brand))'
            }}
          >
            <Star className="w-3.5 h-3.5 fill-current" />
            TYBUEL Partner
          </motion.div>
          
          <motion.h1 
            initial={{ opacity: 0, y: 30 }}
            animate={{ opacity: 1, y: 0 }}
            transition={{ delay: 0.1 }}
            className="font-display text-5xl md:text-7xl font-extrabold tracking-tight mb-6"
            style={{ fontFamily: 'var(--brand-font-heading, var(--font-space-grotesk))' }}
          >
            Welcome to <br className="hidden md:block" />
            <span 
              className="text-transparent bg-clip-text bg-gradient-to-r"
              style={{ 
                backgroundImage: `linear-gradient(to right, var(--brand-primary, var(--brand)), var(--brand-secondary, var(--brand-2)), var(--brand-primary, var(--brand)))`
              }}
            >
              {salon.name}
            </span>
          </motion.h1>
          {salon.business_category?.name && <p className="text-ink-soft">{salon.business_category.name}</p>}
          
          <motion.p 
            initial={{ opacity: 0, y: 30 }}
            animate={{ opacity: 1, y: 0 }}
            transition={{ delay: 0.2 }}
            className="text-lg md:text-xl text-ink-soft mb-10 max-w-2xl mx-auto leading-relaxed"
            style={{ fontFamily: 'var(--brand-font-body, var(--font-jakarta))' }}
          >
            {salon.description || "Experience elevated beauty and wellness. Our dedicated specialists are ready to care for your signature look and wellbeing."}
          </motion.p>
          
          <motion.button
            initial={{ opacity: 0, y: 30 }}
            animate={{ opacity: 1, y: 0 }}
            transition={{ delay: 0.3 }}
            onClick={() => router.push(`/book?provider_slug=${unwrappedParams.slug}`)}
            className="px-8 py-4 text-on-brand font-semibold rounded-2xl shadow-xl flex items-center justify-center gap-3 mx-auto group cursor-pointer transition-all"
            style={{ 
              background: `linear-gradient(to right, var(--brand-primary, var(--brand)), var(--brand-secondary, var(--brand-2)))`,
              borderRadius: 'var(--brand-border-radius, 16px)',
              boxShadow: '0 12px 32px color-mix(in oklab, var(--brand-primary, var(--brand)) 25%, transparent)'
            }}
            onMouseEnter={(e) => {
              e.currentTarget.style.filter = 'brightness(1.1)';
            }}
            onMouseLeave={(e) => {
              e.currentTarget.style.filter = 'brightness(1)';
            }}
          >
            {terminology.appointment === 'Appointment' ? 'Book an Appointment' : 'Book now'}
            <ArrowRight className="w-5 h-5 group-hover:translate-x-1 transition-transform" />
          </motion.button>
        </div>
      </section>

      {/* ── SERVICES SECTION ─────────────────────────────────────────── */}
      <section id="services" className="py-24 relative">
        <div className="container mx-auto px-6 max-w-5xl">
          <div className="text-center mb-16">
            <h2 
              className="font-display text-3xl font-bold mb-4"
              style={{ fontFamily: 'var(--brand-font-heading, var(--font-space-grotesk))' }}
            >
              Our Services
            </h2>
            <p className="text-ink-soft">Curated treatments for your ultimate care experience.</p>
          </div>
          
          <div className="grid md:grid-cols-2 gap-4">
            {services.slice(0, 6).map((service, i) => (
              <motion.div 
                key={service.id}
                initial={{ opacity: 0, y: 20 }}
                whileInView={{ opacity: 1, y: 0 }}
                viewport={{ once: true }}
                transition={{ delay: i * 0.05 }}
                className="bg-panel border border-edge-soft hover:bg-panel-2 hover:border-brand p-5 transition-colors flex justify-between items-center"
                style={{ 
                  borderRadius: 'var(--brand-border-radius, 16px)',
                  boxShadow: 'var(--brand-shadow-sm, var(--shadow-sm))'
                }}
              >
                <div>
                  <h4 className="font-display font-semibold text-ink mb-1">{service.name}</h4>
                  <p className="text-ink-mute text-sm">{service.duration} mins • {service.category}</p>
                </div>
                <div className="font-mono font-medium" style={{ color: 'var(--brand-primary, var(--brand))' }}>
                  UGX {service.price.toLocaleString('en-UG', { minimumFractionDigits: 0, maximumFractionDigits: 0 })}
                </div>
              </motion.div>
            ))}
          </div>
          
          {services.length === 0 && (
            <div className="text-center py-10 border border-dashed border-edge rounded-2xl">
              <p className="text-ink-mute">Services list is being updated.</p>
            </div>
          )}
        </div>
      </section>

      {/* ── TEAM SECTION ─────────────────────────────────────────────── */}
      {staff.length > 0 && (
        <section id="team" className="py-24 bg-panel/40 border-y border-edge-soft">
          <div className="container mx-auto px-6 max-w-5xl">
            <div className="text-center mb-16">
              <h2 
                className="font-display text-3xl font-bold mb-4"
                style={{ fontFamily: 'var(--brand-font-heading, var(--font-space-grotesk))' }}
              >
                Meet Our Specialists
              </h2>
              <p className="text-ink-soft">Dedicated practitioners behind your experience.</p>
            </div>
            
            <div className="grid grid-cols-2 md:grid-cols-4 gap-6">
              {staff.slice(0, 4).map((member, i) => (
                <motion.div 
                  key={member.id}
                  initial={{ opacity: 0, scale: 0.95 }}
                  whileInView={{ opacity: 1, scale: 1 }}
                  viewport={{ once: true }}
                  transition={{ delay: i * 0.1 }}
                  className="text-center"
                >
                  <div 
                    className="w-24 h-24 mx-auto border border-edge bg-panel-2 rounded-full mb-4 flex items-center justify-center text-2xl font-display font-bold text-ink-soft uppercase"
                    style={{ 
                      borderRadius: 'var(--brand-border-radius, 16px)'
                    }}
                  >
                    {member.name.substring(0, 2)}
                  </div>
                  <h4 className="font-display font-semibold text-ink">{member.name}</h4>
                  <p className="text-xs mt-1" style={{ color: 'var(--brand-primary, var(--brand))' }}>{member.role}</p>
                </motion.div>
              ))}
            </div>
          </div>
        </section>
      )}

      {/* ── ABOUT / CONTACT SECTION ──────────────────────────────────── */}
      <section id="contact" className="py-24 relative overflow-hidden">
        <div 
          className="absolute bottom-0 left-0 w-[600px] h-[600px] rounded-full blur-[100px] pointer-events-none"
          style={{ 
            background: `radial-gradient(ellipse, color-mix(in oklab, var(--brand-secondary, var(--brand-2)) 12%, transparent), transparent)`
          }}
        />
        
        <div className="container relative z-10 mx-auto px-6 max-w-5xl">
          <div 
            className="bg-panel border border-edge p-8 md:p-12"
            style={{ 
              borderRadius: 'var(--brand-border-radius, 24px)',
              boxShadow: 'var(--brand-shadow-lg, var(--shadow-lg))'
            }}
          >
            <div className="grid md:grid-cols-2 gap-12">
              <div>
                <h3 
                  className="font-display text-2xl font-bold mb-6"
                  style={{ fontFamily: 'var(--brand-font-heading, var(--font-space-grotesk))' }}
                >
                  Visit Us
                </h3>
                <p className="text-ink-soft mb-8 max-w-sm leading-relaxed">
                  Ready for your next treatment? Reach out to us or drop by our location.
                </p>
                <div className="space-y-4">
                  {salon.address && (
                    <div className="flex items-start gap-4">
                      <div 
                        className="p-2 bg-panel-2 border border-edge-soft rounded-xl shrink-0"
                        style={{ borderRadius: 'var(--brand-border-radius, 16px)' }}
                      >
                        <MapPin className="w-5 h-5" style={{ color: 'var(--brand-primary, var(--brand))' }} />
                      </div>
                      <div className="text-ink pt-1">{salon.address}</div>
                    </div>
                  )}
                  {salon.phone && (
                    <div className="flex items-center gap-4">
                      <div 
                        className="p-2 bg-panel-2 border border-edge-soft rounded-xl shrink-0"
                        style={{ borderRadius: 'var(--brand-border-radius, 16px)' }}
                      >
                        <Phone className="w-5 h-5" style={{ color: 'var(--brand-primary, var(--brand))' }} />
                      </div>
                      <div className="text-ink">{salon.phone}</div>
                    </div>
                  )}
                  {salon.email && (
                    <div className="flex items-center gap-4">
                      <div 
                        className="p-2 bg-panel-2 border border-edge-soft rounded-xl shrink-0"
                        style={{ borderRadius: 'var(--brand-border-radius, 16px)' }}
                      >
                        <Mail className="w-5 h-5" style={{ color: 'var(--brand-primary, var(--brand))' }} />
                      </div>
                      <div className="text-ink">{salon.email}</div>
                    </div>
                  )}
                </div>
              </div>
              <div 
                className="bg-panel-2 p-6 border border-edge-soft"
                style={{ 
                  borderRadius: 'var(--brand-border-radius, 16px)',
                  boxShadow: 'var(--brand-shadow-md, var(--shadow-md))'
                }}
              >
                <h4 
                  className="font-display font-semibold text-ink mb-6 flex items-center gap-2"
                  style={{ fontFamily: 'var(--brand-font-heading, var(--font-space-grotesk))' }}
                >
                  <Clock className="w-5 h-5" style={{ color: 'var(--brand-primary, var(--brand))' }} />
                  Business Hours
                </h4>
                <div className="space-y-3 text-sm">
                  {['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'].map(day => (
                    <div key={day} className="flex justify-between items-center border-b border-edge-soft pb-2 last:border-0 last:pb-0">
                      <span className="text-ink-soft">{day}</span>
                      <span className="text-ink">{day === 'Sunday' ? 'Closed' : '09:00 AM - 06:00 PM'}</span>
                    </div>
                  ))}
                </div>
              </div>
            </div>
          </div>
        </div>
      </section>
      
      <footer className="py-8 border-t border-edge-soft text-center text-ink-mute text-sm">
        <p>Powered by TYBUEL &middot; EOXY STUDIO</p>
      </footer>
    </div>
  );
}

export default function SalonLandingPage({ params }: { params: Promise<{ slug: string }> }) {
  const unwrappedParams = use(params);
  return (
    <TenantBrandProvider slug={unwrappedParams.slug}>
      <CategoryProvider>
        <SalonLandingPageContent params={params} />
      </CategoryProvider>
    </TenantBrandProvider>
  );
}
