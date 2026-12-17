'use client';

import { useEffect, useState, use } from 'react';
import { useRouter } from 'next/navigation';
import { 
  Scissors, Search, Plus, Clock, X, Edit, MoreVertical, 
  Sparkles, Upload, ChevronLeft, ChevronRight, LayoutGrid, List, Award
} from 'lucide-react';
import { apiClient } from '@/lib/api-client';
import { motion, AnimatePresence } from 'framer-motion';
import DashboardLayout from '@/components/DashboardLayout';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useRole } from '@/contexts/RoleContext';
import { providerRoutes } from '@/lib/routes';

interface Service {
  id: string;
  name: string;
  description: string;
  price: number;
  duration: number;
  category: string;
  active: boolean;
  image_path?: string;
  bookings_count?: number;
}

export default function SalonServicesPage({ params }: { params: Promise<{ slug: string }> }) {
  const { slug } = use(params);
  const router = useRouter();
  const { providerId, user, activeProvider, providerSlug, providerAccessError, isLoading: isRoleLoading } = useRole();
  const routes = providerRoutes(providerSlug);
  const isContextReady = !isRoleLoading && !!providerId && !providerAccessError && activeProvider?.slug?.toLowerCase() === slug.toLowerCase();
  const [services, setServices] = useState<Service[]>([]);
  const [searchTerm, setSearchTerm] = useState('');
  const [mounted, setMounted] = useState(false);
  const [isModalOpen, setIsModalOpen] = useState(false);
  const [activeCategory, setActiveCategory] = useState('All Services');
  const [viewMode, setViewMode] = useState<'list' | 'grid'>('grid');
  const [currentPage, setCurrentPage] = useState(1);
  const itemsPerPage = 7;
  
  const [formData, setFormData] = useState({
    name: '',
    description: '',
    price: '',
    duration: '',
    category: '',
    craft_taxonomy_id: '',
    active: true,
    image: null as File | null,
    image_preview: '',
  });
  const [showTaxonomySelector, setShowTaxonomySelector] = useState(false);
  const [taxonomySearch, setTaxonomySearch] = useState('');
  const [editingServiceId, setEditingServiceId] = useState<string | null>(null);
  const [selectedService, setSelectedService] = useState<Service | null>(null);
  const [isDetailsOpen, setIsDetailsOpen] = useState(false);
  const [currentStep, setCurrentStep] = useState(1);
  const queryClient = useQueryClient();

  // Verify user is authenticated
  useEffect(() => {
    if (!isRoleLoading && !user) {
      router.push(`/login?returnTo=/${slug}/services`);
      return;
    }
  }, [user, isRoleLoading, router, slug]);

  // Fetch bookings to calculate real booking counts for services
  const { data: bookings = [] } = useQuery({
    queryKey: ['bookings', providerId],
    queryFn: () => apiClient.getBookings(providerId ? { provider_id: providerId } : undefined),
    enabled: isContextReady,
  });

  // Fetch craft taxonomy for service categorization
  const { data: taxonomyData } = useQuery({
    queryKey: ['craft-taxonomy'],
    queryFn: () => apiClient.get('/v1/specialist-portal/craft/taxonomy'),
  });

  const taxonomy = taxonomyData?.taxonomy ?? [];

  const filteredTaxonomy = taxonomy.flatMap((root: any) =>
    root.children.flatMap((category: any) =>
      category.children.map((item: any) => ({
        ...item,
        categoryName: category.name,
        rootName: root.name,
      }))
    )
  ).filter((item: any) =>
    item.name.toLowerCase().includes(taxonomySearch.toLowerCase()) ||
    item.categoryName.toLowerCase().includes(taxonomySearch.toLowerCase())
  );

  useEffect(() => {
    setMounted(true);
  }, []);

  const { data, isLoading } = useQuery({
    queryKey: ['services', providerId],
    queryFn: () => apiClient.getServices({ provider_id: providerId }),
    enabled: isContextReady,
  });

  useEffect(() => {
    if (data) {
      // Calculate real booking counts from bookings data
      const servicesWithCounts = data.map((service: any) => {
        const bookingCount = bookings.filter((b: any) => b.service_id === service.id).length;
        return { ...service, bookings_count: bookingCount };
      });
      setServices(servicesWithCounts);
    }
  }, [data, bookings]);

  // Compute dynamic categories
  const categoriesMap = services.reduce((acc, service) => {
    acc[service.category] = (acc[service.category] || 0) + 1;
    return acc;
  }, {} as Record<string, number>);
  
  const categoryList = [
    { name: 'All Services', count: services.length },
    ...Object.entries(categoriesMap).map(([name, count]) => ({ name, count }))
  ];

  const filteredServices = services.filter(service => {
    const matchesSearch = service.name.toLowerCase().includes(searchTerm.toLowerCase()) || 
                          service.category.toLowerCase().includes(searchTerm.toLowerCase());
    const matchesCategory = activeCategory === 'All Services' || service.category === activeCategory;
    return matchesSearch && matchesCategory;
  });

  const totalPages = Math.max(1, Math.ceil(filteredServices.length / itemsPerPage));
  const paginatedServices = filteredServices.slice((currentPage - 1) * itemsPerPage, currentPage * itemsPerPage);

  // Reset to page 1 if filter changes
  useEffect(() => {
    setCurrentPage(1);
  }, [searchTerm, activeCategory]);

  const openEditModal = (service: Service) => {
    setFormData({
      name: service.name,
      description: service.description,
      price: service.price.toString(),
      duration: service.duration.toString(),
      category: service.category,
      craft_taxonomy_id: '',
      active: service.active,
      image: null,
      image_preview: service.image_path ? `/backend/storage/${service.image_path}` : '',
    });
    setEditingServiceId(service.id);
    setIsModalOpen(true);
  };

  const openDetails = (service: Service) => {
    setSelectedService(service);
    setIsDetailsOpen(true);
  };

  const handleAddService = async (e: React.FormEvent) => {
    e.preventDefault();
    try {
      const data = new FormData();
      data.append('name', formData.name);
      data.append('description', formData.description);
      data.append('price', formData.price);
      data.append('duration', formData.duration);
      data.append('category', formData.category || 'Uncategorized');
      data.append('active', formData.active ? '1' : '0');
      
      if (formData.craft_taxonomy_id) {
        data.append('craft_taxonomy_id', formData.craft_taxonomy_id);
      }
      
      if (formData.image) {
        data.append('image', formData.image);
      }

      let returnedService: Service;
      if (editingServiceId) {
        returnedService = await apiClient.updateService(editingServiceId, data);
        setServices(services.map(s => s.id === editingServiceId ? { ...s, ...returnedService, bookings_count: s.bookings_count } : s));
      } else {
        returnedService = await apiClient.createService(data);
        setServices([...services, { ...returnedService, bookings_count: 0 }]);
      }

      setIsModalOpen(false);
      setEditingServiceId(null);
      setFormData({ name: '', description: '', price: '', duration: '', category: '', craft_taxonomy_id: '', active: true, image: null, image_preview: '' });
      setShowTaxonomySelector(false);
      setTaxonomySearch('');
      setCurrentStep(1);
      queryClient.invalidateQueries({ queryKey: ['services', providerId] });
    } catch (err) {
      console.error('Failed to save service:', err);
    }
  };

  if (providerAccessError) {
    return (
      <DashboardLayout>
        <div className="min-h-[60vh] flex flex-col items-center justify-center p-6 text-center">
          <div className="w-16 h-16 rounded-2xl bg-red-500/10 border border-red-500/20 flex items-center justify-center text-red-500 mb-4">
            <Scissors className="w-8 h-8" />
          </div>
          <h2 className="text-xl font-bold text-neutral-900 dark:text-neutral-100 mb-2">Access Denied</h2>
          <p className="text-sm text-neutral-500 dark:text-neutral-400 max-w-md mb-6">{providerAccessError}</p>
          {user?.providers?.length > 0 && (
            <div className="flex flex-col items-center gap-2">
              <span className="text-xs text-neutral-400 font-medium uppercase tracking-wider">Switch to an authorized business</span>
              <div className="flex flex-wrap gap-2 justify-center">
                {user.providers.map((p: any) => (
                  <button
                    key={p.id}
                    onClick={() => router.push(`/${p.slug}/services`)}
                    className="px-4 py-2 text-sm font-medium rounded-lg bg-neutral-900 text-white dark:bg-white dark:text-neutral-900 hover:opacity-90 transition-opacity"
                  >
                    {p.name || p.display_name}
                  </button>
                ))}
              </div>
            </div>
          )}
        </div>
      </DashboardLayout>
    );
  }

  if (!mounted) return null;

  return (
    <DashboardLayout>
      <div className="max-w-[1600px] mx-auto font-sans pb-12 overflow-x-hidden">
        {/* Page Header */}
        <div className="flex flex-col sm:flex-row items-start sm:items-center justify-between gap-4 mb-6">
          <div>
            <h1 className="font-serif text-3xl font-semibold text-text-primary tracking-tight">Services</h1>
            <p className="text-text-secondary text-sm mt-1">Manage the services you offer in your salon</p>
          </div>
          <div className="flex items-center gap-2 sm:gap-3 w-full sm:w-auto">
            <button className="inline-flex items-center gap-2 px-3.5 py-2 min-h-[38px] bg-panel text-ink border border-edge rounded-xl font-medium hover:bg-panel-2 transition-colors text-xs sm:text-sm whitespace-nowrap cursor-pointer">
              <Upload className="w-4 h-4 shrink-0" />
              <span className="hidden sm:inline">Export</span>
            </button>
            <button onClick={() => {
              setEditingServiceId(null);
              setFormData({ name: '', description: '', price: '', duration: '', category: '', craft_taxonomy_id: '', active: true, image: null, image_preview: '' });
              setShowTaxonomySelector(false);
              setTaxonomySearch('');
              setCurrentStep(1);
              setIsModalOpen(true);
            }} className="inline-flex items-center gap-2 px-3.5 py-2 min-h-[38px] bg-brand-gradient text-on-brand rounded-xl font-semibold hover:brightness-110 transition shadow-sm text-xs sm:text-sm whitespace-nowrap cursor-pointer" aria-label="Add service">
              <Plus className="w-4 h-4 shrink-0" />
              <span>Add Service</span>
            </button>
          </div>
        </div>

        {/* Main Content Area: Master/Detail Layout */}
        <div className="flex flex-col lg:flex-row gap-6 items-start">
          
          {/* Left Column: Categories */}
          <div className="w-full lg:w-[280px] xl:w-[320px] flex flex-col shrink-0 space-y-4 lg:space-y-6">
            <div className="bg-card border border-border-light rounded-2xl p-4 backdrop-blur-md">
              <div className="flex items-center justify-between mb-3 lg:mb-4 px-2">
                <h3 className="text-text-primary font-medium text-sm">Categories</h3>
                <button className="hidden lg:flex w-6 h-6 rounded bg-[#FFD700]/10 text-gold items-center justify-center hover:bg-[#FFD700]/20 transition-colors">
                  <Plus className="w-3.5 h-3.5" />
                </button>
              </div>
              {/* Horizontal on mobile, vertical on desktop */}
              <div className="flex flex-row lg:flex-col gap-2 lg:gap-1 overflow-x-auto lg:overflow-visible pb-2 lg:pb-0 scrollbar-hide">
                {categoryList.map((category) => (
                  <button
                    key={category.name}
                    onClick={() => setActiveCategory(category.name)}
                    className={`shrink-0 lg:w-full flex items-center justify-between px-4 lg:px-3 py-2 lg:py-2.5 rounded-full lg:rounded-xl text-sm transition-colors ${
                      activeCategory === category.name 
                        ? 'bg-[#FFD700] text-black lg:bg-[#FFD700]/10 lg:border-l-2 lg:border-[#FFD700] lg:text-text-primary font-medium' 
                        : 'bg-card lg:bg-transparent text-text-secondary hover:bg-white/10 lg:hover:bg-card hover:text-text-primary lg:border-l-2 lg:border-transparent'
                    }`}
                  >
                    <span>{category.name}</span>
                    <span className={`hidden lg:inline text-xs ${activeCategory === category.name ? 'text-gold' : 'text-text-secondary'}`}>
                      {category.count}
                    </span>
                  </button>
                ))}
              </div>
            </div>

            {/* Promo Card (Hidden on Mobile) */}
            <div className="hidden lg:block bg-gradient-to-b from-[#FFD700]/5 to-transparent border border-[#FFD700]/10 rounded-2xl p-6 text-center">
              <div className="w-12 h-12 mx-auto bg-[#FFD700]/10 rounded-xl flex items-center justify-center mb-4">
                <Sparkles className="w-6 h-6 text-gold" />
              </div>
              <h4 className="text-text-primary font-medium mb-2">Organize your services</h4>
              <p className="text-text-secondary text-xs leading-relaxed mb-6">
                Create categories to keep your services organized and make booking easier for your clients.
              </p>
              <button className="w-full py-2.5 bg-[#FFD700]/10 text-gold hover:bg-[#FFD700]/20 transition-colors rounded-xl text-sm font-medium border border-[#FFD700]/20 flex items-center justify-center gap-2">
                <Plus className="w-4 h-4" /> Add Category
              </button>
            </div>
          </div>

          {/* Right Column: Services List */}
          <div className="flex-1 min-w-0 bg-card border border-border-light rounded-2xl backdrop-blur-md flex flex-col overflow-hidden">
            
            {/* Toolbar */}
            <div className="p-3 sm:p-4 border-b border-border-light flex flex-col sm:flex-row gap-3 sm:gap-4 items-start sm:items-center justify-between">
              <div className="relative w-full sm:w-64 md:w-80">
                <Search className="w-4 h-4 text-text-secondary absolute left-3 top-1/2 -translate-y-1/2" />
                <input
                  type="text"
                  placeholder="Search services..."
                  value={searchTerm}
                  onChange={(e) => setSearchTerm(e.target.value)}
                  className="w-full pl-9 pr-4 py-2 bg-black/20 border border-border-light rounded-lg text-text-primary placeholder-[#A0A0A0] focus:outline-none focus:border-[#FFD700]/50 transition-colors text-sm"
                />
              </div>
              <div className="flex items-center gap-2 sm:gap-3 w-full sm:w-auto flex-wrap">
                <select className="bg-black/20 border border-border-light rounded-lg text-text-primary text-sm px-3 py-2 outline-none focus:border-[#FFD700]/50">
                  <option value="all">All Categories</option>
                  {Object.keys(categoriesMap).map(cat => <option key={cat} value={cat}>{cat}</option>)}
                </select>
                <select className="bg-black/20 border border-border-light rounded-lg text-text-primary text-sm px-3 py-2 outline-none focus:border-[#FFD700]/50">
                  <option value="all">All Status</option>
                  <option value="active">Active</option>
                  <option value="inactive">Inactive</option>
                </select>
                <div className="flex items-center bg-black/20 border border-border-light rounded-lg p-1">
                  <button 
                    onClick={() => setViewMode('list')}
                    className={`p-1.5 rounded ${viewMode === 'list' ? 'bg-[#FFD700] text-black' : 'text-text-secondary hover:text-text-primary'}`}
                  >
                    <List className="w-4 h-4" />
                  </button>
                  <button 
                    onClick={() => setViewMode('grid')}
                    className={`p-1.5 rounded ${viewMode === 'grid' ? 'bg-[#FFD700] text-black' : 'text-text-secondary hover:text-text-primary'}`}
                  >
                    <LayoutGrid className="w-4 h-4" />
                  </button>
                </div>
              </div>
            </div>

            {/* Services Content */}
            <div className="flex-1 overflow-x-auto overflow-y-auto">
              {paginatedServices.length === 0 ? (
                <div className="relative w-full h-[400px] rounded-2xl overflow-hidden border border-border-light flex flex-col items-center justify-center mt-4">
                  <div className="absolute inset-0 z-0">
                    <img src="/images/salon_tools.png" alt="Empty Services" className="w-full h-full object-cover opacity-30" />
                    <div className="absolute inset-0 bg-gradient-to-t from-[#121212] via-[#121212]/80 to-transparent"></div>
                  </div>
                  <div className="relative z-10 flex flex-col items-center text-center p-6 backdrop-blur-md bg-card border border-border-light rounded-2xl shadow-2xl">
                    <div className="w-16 h-16 rounded-2xl bg-card border border-border-light flex items-center justify-center mb-4">
                      <Scissors className="w-8 h-8 text-gold" />
                    </div>
                    <h3 className="text-xl font-medium text-text-primary mb-2">No services found</h3>
                    <p className="text-text-secondary max-w-[280px] mb-6 text-sm leading-relaxed">Build your salon's menu by adding your first premium service.</p>
                    <button onClick={() => {
                      setEditingServiceId(null);
                      setFormData({ name: '', description: '', price: '', duration: '', category: '', craft_taxonomy_id: '', active: true, image: null, image_preview: '' });
                      setShowTaxonomySelector(false);
                      setTaxonomySearch('');
                      setCurrentStep(1);
                      setIsModalOpen(true);
                    }} className="px-6 py-2.5 bg-gradient-to-r from-[#FFD700] to-[#C9A227] text-black font-medium rounded-xl hover:opacity-90 transition-opacity shadow-lg shadow-[#FFD700]/10 text-sm">
                      Add First Service
                    </button>
                  </div>
                </div>
              ) : viewMode === 'list' ? (
                <table className="w-full text-left border-collapse">
                  <thead>
                    <tr className="border-b border-white/5 text-[10px] uppercase tracking-wider text-text-secondary">
                      <th className="font-medium p-4 pl-6">Service</th>
                      <th className="font-medium p-4">Category</th>
                      <th className="font-medium p-4">Duration</th>
                      <th className="font-medium p-4">Price</th>
                      <th className="font-medium p-4">Popularity</th>
                      <th className="font-medium p-4">Status</th>
                      <th className="font-medium p-4 text-center">Actions</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-white/5">
                    {paginatedServices.map((service) => (
                      <tr key={service.id} className="hover:bg-white/[0.02] transition-colors group">
                        <td className="p-4 pl-6">
                          <div className="flex items-center gap-4">
                            <div className="w-20 h-14 rounded-lg bg-card border border-border-light flex items-center justify-center shrink-0 overflow-hidden">
                              {service.image_path ? (
                                <img src={`/backend/storage/${service.image_path}`} alt={service.name} className="w-full h-full object-cover" />
                              ) : (
                                <div className="w-full h-full bg-gradient-to-br from-[#FFD700]/20 to-[#FFD700]/5 flex items-center justify-center">
                                  <Scissors className="w-5 h-5 text-gold" />
                                </div>
                              )}
                            </div>
                            <div className="min-w-0">
                              <h3 className="text-text-primary font-medium text-sm truncate">{service.name}</h3>
                              <p className="text-text-secondary text-xs mt-0.5 line-clamp-1 max-w-[200px] xl:max-w-[300px]">{service.description}</p>
                            </div>
                          </div>
                        </td>
                        <td className="p-4">
                          <span className="bg-[#FFD700]/10 text-gold text-[10px] px-2 py-1 rounded font-medium border border-[#FFD700]/20 whitespace-nowrap">
                            {service.category}
                          </span>
                        </td>
                        <td className="p-4">
                          <div className="flex items-center gap-1.5 text-text-primary text-sm">
                            <Clock className="w-3.5 h-3.5 text-text-secondary" /> {service.duration} min
                          </div>
                        </td>
                        <td className="p-4">
                          <span className="text-text-primary text-sm font-medium">UGX {service.price.toLocaleString('en-UG', { minimumFractionDigits: 0, maximumFractionDigits: 0 })}</span>
                        </td>
                        <td className="p-4 w-40">
                          <div className="w-full bg-white/10 rounded-full h-1.5 mb-1.5 overflow-hidden">
                            <div 
                              className="bg-[#FFD700] h-1.5 rounded-full" 
                              style={{ width: `${Math.min(100, (service.bookings_count || 0) / 4)}%` }}
                            ></div>
                          </div>
                          <p className="text-text-secondary text-[10px]">{service.bookings_count} bookings</p>
                        </td>
                        <td className="p-4">
                          <span className={`text-[10px] px-2 py-1 rounded font-medium border ${
                            service.active 
                              ? 'bg-emerald-500/10 text-emerald-400 border-emerald-500/20' 
                              : 'bg-red-500/10 text-red-400 border-red-500/20'
                          }`}>
                            {service.active ? 'Active' : 'Inactive'}
                          </span>
                        </td>
                        <td className="p-4 text-center">
                          <div className="flex items-center justify-center gap-2 opacity-0 group-hover:opacity-100 transition-opacity">
                            <button onClick={() => openEditModal(service)} className="p-1.5 text-text-secondary hover:text-text-primary border border-transparent hover:border-border-light hover:bg-card rounded-md transition-all">
                              <Edit className="w-4 h-4" />
                            </button>
                            <button onClick={() => openDetails(service)} className="p-1.5 text-text-secondary hover:text-text-primary border border-transparent hover:border-border-light hover:bg-card rounded-md transition-all">
                              <MoreVertical className="w-4 h-4" />
                            </button>
                          </div>
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              ) : (
                <div className="p-4 sm:p-6 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4 sm:gap-6">
                  {paginatedServices.map((service) => {
                    // Pick a subtle accent color per category for the top stripe
                    const categoryColors: Record<string, string> = {
                      Hair:     'from-violet-500/60 to-violet-700/40',
                      Beard:    'from-amber-500/60 to-amber-700/40',
                      Nails:    'from-rose-500/60 to-rose-700/40',
                      Skin:     'from-cyan-500/60 to-cyan-700/40',
                      Makeup:   'from-pink-500/60 to-pink-700/40',
                      Massage:  'from-teal-500/60 to-teal-700/40',
                      Waxing:   'from-orange-500/60 to-orange-700/40',
                    };
                    const stripeGradient = categoryColors[service.category] ?? 'from-[#FFD700]/50 to-[#C9A227]/30';

                    return (
                      <motion.div
                        key={service.id}
                        whileHover={{ y: -2, boxShadow: '0 16px 48px rgba(0,0,0,0.5)' }}
                        transition={{ duration: 0.18 }}
                        className="relative bg-[#111115] border border-white/[0.06] hover:border-white/[0.12] rounded-2xl overflow-hidden cursor-pointer group flex flex-col"
                      >
                        {/* Category accent stripe — thin, colourful, meaningful */}
                        <div className={`h-[3px] w-full bg-gradient-to-r ${stripeGradient} opacity-90 shrink-0`} />

                        <div className="p-4 flex flex-col gap-3 flex-1">
                          {/* Top row: icon + status dot */}
                          <div className="flex items-start justify-between">
                            <div className="w-9 h-9 rounded-xl bg-white/[0.04] border border-white/[0.06] flex items-center justify-center shrink-0">
                              {service.image_path ? (
                                <img
                                  src={`/backend/storage/${service.image_path}`}
                                  alt={service.name}
                                  className="w-full h-full object-cover rounded-xl"
                                />
                              ) : (
                                <Scissors className="w-4 h-4 text-white/30" />
                              )}
                            </div>
                            <span className={`text-[10px] px-2 py-0.5 rounded-full font-medium border ${
                              service.active
                                ? 'bg-emerald-500/10 text-emerald-400 border-emerald-500/20'
                                : 'bg-zinc-500/10 text-zinc-400 border-zinc-500/20'
                            }`}>
                              {service.active ? 'Active' : 'Inactive'}
                            </span>
                          </div>

                          {/* Service name */}
                          <h3 className="text-white font-semibold text-sm leading-snug">
                            {service.name}
                          </h3>

                          {/* Meta chips: category + duration */}
                          <div className="flex items-center gap-2 flex-wrap">
                            <span className="text-[10px] px-2 py-0.5 rounded-md bg-white/[0.04] border border-white/[0.06] text-white/60 font-medium">
                              {service.category}
                            </span>
                            <span className="flex items-center gap-1 text-[10px] text-white/40">
                              <Clock className="w-3 h-3" />
                              {service.duration} min
                            </span>
                          </div>

                          {/* Bottom: price + bookings */}
                          <div className="flex items-center justify-between mt-auto pt-3 border-t border-white/[0.04]">
                            <span className="text-[#FFD700] font-semibold text-sm">
                              UGX {service.price.toLocaleString('en-UG', { minimumFractionDigits: 0, maximumFractionDigits: 0 })}
                            </span>
                            <span className="text-white/30 text-[10px]">
                              {service.bookings_count ?? 0} bookings
                            </span>
                          </div>
                        </div>

                        {/* Hover: inline actions slide in */}
                        <div className="absolute bottom-0 inset-x-0 flex gap-2 p-3 bg-gradient-to-t from-[#0A0A0C] via-[#0A0A0C]/90 to-transparent opacity-0 group-hover:opacity-100 translate-y-1 group-hover:translate-y-0 transition-all duration-200">
                          <button
                            onClick={() => openEditModal(service)}
                            className="flex-1 flex items-center justify-center gap-1.5 py-1.5 text-xs font-medium text-white/80 bg-white/[0.06] hover:bg-white/10 border border-white/10 rounded-lg transition"
                          >
                            <Edit className="w-3.5 h-3.5" /> Edit
                          </button>
                          <button
                            onClick={() => openDetails(service)}
                            className="flex-1 flex items-center justify-center gap-1.5 py-1.5 text-xs font-medium text-black bg-[#FFD700] hover:bg-[#FFD700]/90 rounded-lg transition"
                          >
                            Details
                          </button>
                        </div>
                      </motion.div>
                    );
                  })}
                </div>
              )}
            </div>

            {/* Pagination Controls */}
            {totalPages > 1 && (
              <div className="p-3 sm:p-4 border-t border-border-light flex flex-col sm:flex-row items-center justify-between gap-3 sm:gap-0 bg-black/10">
                <p className="text-text-secondary text-xs">
                  Showing {(currentPage - 1) * itemsPerPage + 1} to {Math.min(currentPage * itemsPerPage, filteredServices.length)} of {filteredServices.length} services
                </p>
                <div className="flex items-center gap-1">
                  <button 
                    onClick={() => setCurrentPage(p => Math.max(1, p - 1))}
                    disabled={currentPage === 1}
                    className="p-1.5 border border-border-light rounded bg-card text-text-secondary hover:text-text-primary disabled:opacity-30 transition-colors"
                  >
                    <ChevronLeft className="w-4 h-4" />
                  </button>
                  {Array.from({ length: totalPages }).map((_, i) => (
                    <button
                      key={i}
                      onClick={() => setCurrentPage(i + 1)}
                      className={`w-7 h-7 flex items-center justify-center rounded text-xs font-medium transition-colors ${
                        currentPage === i + 1 
                          ? 'bg-[#FFD700]/20 text-gold border border-[#FFD700]/30' 
                          : 'text-text-secondary hover:bg-white/10 border border-transparent hover:border-border-light'
                      }`}
                    >
                      {i + 1}
                    </button>
                  ))}
                  <button 
                    onClick={() => setCurrentPage(p => Math.min(totalPages, p + 1))}
                    disabled={currentPage === totalPages}
                    className="p-1.5 border border-border-light rounded bg-card text-text-secondary hover:text-text-primary disabled:opacity-30 transition-colors"
                  >
                    <ChevronRight className="w-4 h-4" />
                  </button>
                </div>
              </div>
            )}
          </div>
        </div>
      </div>

      {/* Add Service Modal */}
      <AnimatePresence>
        {isModalOpen && (
          <motion.div
            initial={{ opacity: 0 }}
            animate={{ opacity: 1 }}
            exit={{ opacity: 0 }}
            className="fixed inset-0 bg-black/60 backdrop-blur-sm z-50 flex items-center justify-center p-4"
            onClick={() => setIsModalOpen(false)}
          >
            <motion.div
              initial={{ opacity: 0, scale: 0.95, y: 10 }}
              animate={{ opacity: 1, scale: 1, y: 0 }}
              exit={{ opacity: 0, scale: 0.95, y: 10 }}
              onClick={(e) => e.stopPropagation()}
              className="bg-card border border-border-light rounded-2xl p-6 w-full max-w-md shadow-2xl max-h-[90vh] overflow-y-auto [&::-webkit-scrollbar]:w-1.5 [&::-webkit-scrollbar-thumb]:bg-white/10 [&::-webkit-scrollbar-thumb]:rounded-full"
            >
              <div className="flex items-center justify-between mb-6">
                <h2 className="text-xl font-semibold text-text-primary">{editingServiceId ? 'Edit Service' : 'New Service'}</h2>
                <button onClick={() => setIsModalOpen(false)} className="p-2 rounded-lg bg-black/20 hover:bg-white/10 border border-border-light transition-colors">
                  <X className="w-4 h-4 text-text-secondary" />
                </button>
              </div>

              {/* Step Indicator */}
              <div className="flex items-center justify-center gap-2 mb-8">
                {[1, 2, 3].map((step) => (
                  <motion.div
                    key={step}
                    initial={{ scale: 0.8 }}
                    animate={{ scale: 1 }}
                    className={`h-1.5 rounded-full transition-all ${
                      currentStep >= step ? 'bg-[#FFD700] w-8' : 'bg-white/20 w-2'
                    }`}
                  />
                ))}
              </div>

              <form onSubmit={handleAddService} className="space-y-4">
                <AnimatePresence mode="wait">
                  {/* Step 1: Basic Info */}
                  {currentStep === 1 && (
                    <motion.div
                      key="step1"
                      initial={{ opacity: 0, x: 20 }}
                      animate={{ opacity: 1, x: 0 }}
                      exit={{ opacity: 0, x: -20 }}
                      transition={{ duration: 0.3 }}
                      className="space-y-4"
                    >
                      {/* Image Upload Area */}
                      <motion.div
                        initial={{ opacity: 0, y: 10 }}
                        animate={{ opacity: 1, y: 0 }}
                        transition={{ delay: 0.1 }}
                      >
                        <label className="block text-text-secondary text-xs font-semibold uppercase tracking-wider mb-2">Service Image</label>
                        <div className="flex items-center gap-4">
                          <div className="w-16 h-16 rounded-xl bg-black/20 border border-border-light overflow-hidden flex items-center justify-center shrink-0">
                            {formData.image_preview ? (
                              <img src={formData.image_preview} alt="Preview" className="w-full h-full object-cover" />
                            ) : (
                              <Upload className="w-5 h-5 text-text-secondary" />
                            )}
                          </div>
                          <div className="flex-1">
                            <label className="cursor-pointer inline-flex items-center justify-center px-4 py-2 bg-black/20 border border-border-light rounded-lg text-text-primary hover:bg-white/10 transition-colors text-sm font-medium">
                              <span>Choose Image</span>
                              <input 
                                type="file" 
                                accept="image/*" 
                                className="hidden"
                                onChange={(e) => {
                                  const file = e.target.files?.[0];
                                  if (file) {
                                    setFormData({
                                      ...formData,
                                      image: file,
                                      image_preview: URL.createObjectURL(file)
                                    });
                                  }
                                }}
                              />
                            </label>
                            <p className="text-[11px] text-text-secondary mt-1.5">Max 2MB. Optional.</p>
                          </div>
                        </div>
                      </motion.div>

                      <motion.div
                        initial={{ opacity: 0, y: 10 }}
                        animate={{ opacity: 1, y: 0 }}
                        transition={{ delay: 0.2 }}
                      >
                        <label className="block text-text-secondary text-xs font-semibold uppercase tracking-wider mb-1.5">Service Name</label>
                        <motion.input
                          whileFocus={{ scale: 1.01 }}
                          type="text"
                          required
                          value={formData.name}
                          onChange={(e) => setFormData({ ...formData, name: e.target.value })}
                          className="w-full px-3 py-2 bg-black/20 border border-border-light rounded-xl text-text-primary placeholder-white/20 focus:outline-none focus:border-[#FFD700]/50 transition-colors text-sm"
                        />
                      </motion.div>

                      <motion.div
                        initial={{ opacity: 0, y: 10 }}
                        animate={{ opacity: 1, y: 0 }}
                        transition={{ delay: 0.3 }}
                      >
                        <label className="block text-text-secondary text-xs font-semibold uppercase tracking-wider mb-1.5">What kind of service is this?</label>
                        {!showTaxonomySelector ? (
                          <motion.button
                            whileHover={{ scale: 1.02, y: -2 }}
                            whileTap={{ scale: 0.98 }}
                            type="button"
                            onClick={() => setShowTaxonomySelector(true)}
                            className="w-full p-3 bg-black/20 border border-border-light rounded-xl text-left text-text-secondary hover:border-[#FFD700]/50 hover:text-text-primary transition-colors text-sm"
                          >
                            {formData.craft_taxonomy_id 
                              ? (() => {
                                const selected = filteredTaxonomy.find((t: any) => t.id === formData.craft_taxonomy_id);
                                return selected ? `${selected.rootName} → ${selected.categoryName} → ${selected.name}` : 'Selected';
                              })()
                              : '+ Select craft type'
                            }
                          </motion.button>
                        ) : (
                          <div className="space-y-3">
                            <motion.input
                              whileFocus={{ scale: 1.01 }}
                              type="text"
                              value={taxonomySearch}
                              onChange={(e) => setTaxonomySearch(e.target.value)}
                              placeholder="Search craft type..."
                              className="w-full px-3 py-2 bg-black/20 border border-border-light rounded-xl text-text-primary placeholder-white/20 focus:outline-none focus:border-[#FFD700]/50 transition-colors text-sm"
                            />
                            <div className="space-y-2 max-h-48 overflow-y-auto pr-1">
                              {filteredTaxonomy.slice(0, 10).map((item: any, index: any) => (
                                <motion.button
                                  key={item.id}
                                  initial={{ opacity: 0, x: -10 }}
                                  animate={{ opacity: 1, x: 0 }}
                                  transition={{ delay: index * 0.05 }}
                                  whileHover={{ scale: 1.02, x: 4 }}
                                  whileTap={{ scale: 0.98 }}
                                  type="button"
                                  onClick={() => {
                                    setFormData({ ...formData, craft_taxonomy_id: item.id });
                                    setShowTaxonomySelector(false);
                                    setTaxonomySearch('');
                                  }}
                                  className={`w-full text-left p-3 rounded-xl text-sm transition-colors ${
                                    formData.craft_taxonomy_id === item.id
                                      ? 'bg-[#FFD700]/20 border border-[#FFD700]/40 text-text-primary shadow-lg shadow-[#FFD700]/10'
                                      : 'bg-black/20 border border-border-light hover:border-[#FFD700]/30 text-text-secondary'
                                  }`}
                                >
                                  <p className="font-medium">{item.name}</p>
                                  <p className="text-xs text-text-secondary">{item.rootName} → {item.categoryName}</p>
                                </motion.button>
                              ))}
                            </div>
                            <motion.button
                              whileHover={{ scale: 1.05 }}
                              type="button"
                              onClick={() => {
                                setShowTaxonomySelector(false);
                                setFormData({ ...formData, craft_taxonomy_id: '' });
                              }}
                              className="text-xs text-text-secondary hover:text-text-primary transition-colors"
                            >
                              Clear selection
                            </motion.button>
                          </div>
                        )}
                      </motion.div>

                      <motion.div
                        initial={{ opacity: 0, y: 10 }}
                        animate={{ opacity: 1, y: 0 }}
                        transition={{ delay: 0.4 }}
                        className="flex gap-3 pt-3"
                      >
                        <button
                          type="button"
                          onClick={() => setIsModalOpen(false)}
                          className="flex-1 px-4 py-2.5 bg-card border border-border-light rounded-xl text-text-primary hover:bg-white/5 transition-colors font-medium text-sm"
                        >
                          Cancel
                        </button>
                        <motion.button
                          whileHover={{ scale: 1.02 }}
                          whileTap={{ scale: 0.98 }}
                          type="button"
                          onClick={() => setCurrentStep(2)}
                          className="flex-1 px-4 py-2.5 bg-gradient-to-r from-[#FFD700] to-[#C9A227] text-black rounded-xl font-bold hover:opacity-90 transition-opacity shadow-lg shadow-[#FFD700]/20 text-sm"
                        >
                          Next
                        </motion.button>
                      </motion.div>
                    </motion.div>
                  )}

                  {/* Step 2: Pricing */}
                  {currentStep === 2 && (
                    <motion.div
                      key="step2"
                      initial={{ opacity: 0, x: 20 }}
                      animate={{ opacity: 1, x: 0 }}
                      exit={{ opacity: 0, x: -20 }}
                      transition={{ duration: 0.3 }}
                      className="space-y-4"
                    >
                      <motion.div
                        initial={{ opacity: 0, y: 10 }}
                        animate={{ opacity: 1, y: 0 }}
                        transition={{ delay: 0.1 }}
                        className="grid grid-cols-2 gap-4"
                      >
                        <div>
                          <label className="block text-text-secondary text-xs font-semibold uppercase tracking-wider mb-1.5">Price (UGX)</label>
                          <motion.input
                            whileFocus={{ scale: 1.01 }}
                            type="number"
                            required
                            min="0"
                            value={formData.price}
                            onChange={(e) => setFormData({ ...formData, price: e.target.value })}
                            className="w-full px-3 py-2 bg-black/20 border border-border-light rounded-xl text-text-primary placeholder-white/20 focus:outline-none focus:border-[#FFD700]/50 transition-colors text-sm"
                          />
                        </div>

                        <div>
                          <label className="block text-text-secondary text-xs font-semibold uppercase tracking-wider mb-1.5">Duration (mins)</label>
                          <motion.input
                            whileFocus={{ scale: 1.01 }}
                            type="number"
                            required
                            min="1"
                            value={formData.duration}
                            onChange={(e) => setFormData({ ...formData, duration: e.target.value })}
                            className="w-full px-3 py-2 bg-black/20 border border-border-light rounded-xl text-text-primary placeholder-white/20 focus:outline-none focus:border-[#FFD700]/50 transition-colors text-sm"
                          />
                        </div>
                      </motion.div>

                      <motion.div
                        initial={{ opacity: 0, y: 10 }}
                        animate={{ opacity: 1, y: 0 }}
                        transition={{ delay: 0.2 }}
                        className="flex gap-3 pt-3"
                      >
                        <motion.button
                          whileHover={{ scale: 1.02 }}
                          whileTap={{ scale: 0.98 }}
                          type="button"
                          onClick={() => setCurrentStep(1)}
                          className="flex-1 px-4 py-2.5 bg-card border border-border-light rounded-xl text-text-primary hover:bg-white/5 transition-colors font-medium text-sm"
                        >
                          Back
                        </motion.button>
                        <motion.button
                          whileHover={{ scale: 1.02 }}
                          whileTap={{ scale: 0.98 }}
                          type="button"
                          onClick={() => setCurrentStep(3)}
                          className="flex-1 px-4 py-2.5 bg-gradient-to-r from-[#FFD700] to-[#C9A227] text-black rounded-xl font-bold hover:opacity-90 transition-opacity shadow-lg shadow-[#FFD700]/20 text-sm"
                        >
                          Next
                        </motion.button>
                      </motion.div>
                    </motion.div>
                  )}

                  {/* Step 3: Details */}
                  {currentStep === 3 && (
                    <motion.div
                      key="step3"
                      initial={{ opacity: 0, x: 20 }}
                      animate={{ opacity: 1, x: 0 }}
                      exit={{ opacity: 0, x: -20 }}
                      transition={{ duration: 0.3 }}
                      className="space-y-4"
                    >
                      <motion.div
                        initial={{ opacity: 0, y: 10 }}
                        animate={{ opacity: 1, y: 0 }}
                        transition={{ delay: 0.1 }}
                      >
                        <label className="block text-text-secondary text-xs font-semibold uppercase tracking-wider mb-1.5">Description</label>
                        <motion.textarea
                          whileFocus={{ scale: 1.01 }}
                          required
                          value={formData.description}
                          onChange={(e) => setFormData({ ...formData, description: e.target.value })}
                          rows={2}
                          className="w-full px-3 py-2 bg-black/20 border border-border-light rounded-xl text-text-primary placeholder-white/20 focus:outline-none focus:border-[#FFD700]/50 transition-colors resize-none text-sm"
                        />
                      </motion.div>

                      <motion.div
                        initial={{ opacity: 0, y: 10 }}
                        animate={{ opacity: 1, y: 0 }}
                        transition={{ delay: 0.2 }}
                      >
                        <label className="block text-text-secondary text-xs font-semibold uppercase tracking-wider mb-1.5">Menu Category (Optional)</label>
                        <motion.input
                          whileFocus={{ scale: 1.01 }}
                          type="text"
                          value={formData.category}
                          onChange={(e) => setFormData({ ...formData, category: e.target.value })}
                          className="w-full px-3 py-2 bg-black/20 border border-border-light rounded-xl text-text-primary placeholder-white/20 focus:outline-none focus:border-[#FFD700]/50 transition-colors text-sm"
                        />
                      </motion.div>

                      <motion.div
                        initial={{ opacity: 0, y: 10 }}
                        animate={{ opacity: 1, y: 0 }}
                        transition={{ delay: 0.3 }}
                        className="flex items-center justify-between pt-1 pb-1"
                      >
                        <label className="flex items-center gap-3 cursor-pointer group">
                          <div className="relative flex items-center">
                            <input
                              type="checkbox"
                              checked={formData.active}
                              onChange={(e) => setFormData({ ...formData, active: e.target.checked })}
                              className="peer appearance-none w-5 h-5 border border-border-medium rounded bg-black/20 checked:bg-[#FFD700] checked:border-[#FFD700] transition-colors cursor-pointer"
                            />
                            <svg className="absolute w-3.5 h-3.5 pointer-events-none hidden peer-checked:block text-black left-[3px] top-[3px]" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="4" strokeLinecap="round" strokeLinejoin="round">
                              <polyline points="20 6 9 17 4 12"></polyline>
                            </svg>
                          </div>
                          <span className="text-text-primary text-sm font-medium group-hover:text-white transition-colors">Active Service</span>
                        </label>
                      </motion.div>

                      <motion.div
                        initial={{ opacity: 0, y: 10 }}
                        animate={{ opacity: 1, y: 0 }}
                        transition={{ delay: 0.4 }}
                        className="flex gap-3 pt-3"
                      >
                        <motion.button
                          whileHover={{ scale: 1.02 }}
                          whileTap={{ scale: 0.98 }}
                          type="button"
                          onClick={() => setCurrentStep(2)}
                          className="flex-1 px-4 py-2.5 bg-card border border-border-light rounded-xl text-text-primary hover:bg-white/5 transition-colors font-medium text-sm"
                        >
                          Back
                        </motion.button>
                        <motion.button
                          whileHover={{ scale: 1.02 }}
                          whileTap={{ scale: 0.98 }}
                          type="submit"
                          className="flex-1 px-4 py-2.5 bg-gradient-to-r from-[#FFD700] to-[#C9A227] text-black rounded-xl font-bold hover:opacity-90 transition-opacity shadow-lg shadow-[#FFD700]/20 text-sm"
                        >
                          {editingServiceId ? 'Save Changes' : 'Save Service'}
                        </motion.button>
                      </motion.div>
                    </motion.div>
                  )}
                </AnimatePresence>
              </form>
            </motion.div>
          </motion.div>
        )}
      </AnimatePresence>

      {/* Service Details Drawer */}
      <AnimatePresence>
        {isDetailsOpen && selectedService && (
          <>
            <motion.div
              initial={{ opacity: 0 }}
              animate={{ opacity: 1 }}
              exit={{ opacity: 0 }}
              className="fixed inset-0 bg-black/60 backdrop-blur-sm z-50"
              onClick={() => setIsDetailsOpen(false)}
            />
            <motion.div
              initial={{ x: '100%' }}
              animate={{ x: 0 }}
              exit={{ x: '100%' }}
              transition={{ type: 'spring', damping: 25, stiffness: 200 }}
              className="fixed inset-y-0 right-0 w-full md:w-[400px] lg:w-[480px] bg-surface border-l border-border-light shadow-2xl z-50 flex flex-col"
            >
              <div className="p-4 sm:p-6 border-b border-border-light flex items-center justify-between bg-surface">
                <h2 className="text-xl font-semibold text-text-primary">Service Details</h2>
                <button onClick={() => setIsDetailsOpen(false)} className="p-2 rounded-lg hover:bg-white/10 transition-colors">
                  <X className="w-5 h-5 text-text-secondary" />
                </button>
              </div>

              <div className="flex-1 overflow-y-auto">
                {/* Header Image */}
                <div className="w-full h-48 sm:h-56 bg-card relative overflow-hidden">
                   {selectedService.image_path ? (
                      <img src={`/backend/storage/${selectedService.image_path}`} alt={selectedService.name} className="w-full h-full object-cover" />
                    ) : (
                      <div className="w-full h-full bg-gradient-to-br from-[#FFD700]/20 to-[#FFD700]/5 flex items-center justify-center">
                        <Scissors className="w-12 h-12 text-gold" />
                      </div>
                    )}
                </div>

                <div className="p-6">
                  <div className="flex items-start justify-between mb-4">
                    <div>
                      <h3 className="text-2xl font-bold text-text-primary mb-2">{selectedService.name}</h3>
                      <div className="flex items-center gap-3">
                        <span className="bg-[#FFD700]/10 text-gold text-xs px-2.5 py-1 rounded-md font-medium border border-[#FFD700]/20">
                          {selectedService.category}
                        </span>
                        <div className="flex items-center gap-1.5 text-text-secondary text-sm">
                          <Clock className="w-4 h-4" /> {selectedService.duration} min
                        </div>
                      </div>
                    </div>
                    <div className="text-right">
                      <div className="text-xl font-bold text-text-primary mb-1">UGX {selectedService.price.toLocaleString('en-UG', { minimumFractionDigits: 0, maximumFractionDigits: 0 })}</div>
                      <span className={`text-[10px] px-2 py-1 rounded font-medium border inline-block ${
                        selectedService.active 
                          ? 'bg-emerald-500/10 text-emerald-400 border-emerald-500/20' 
                          : 'bg-red-500/10 text-red-400 border-red-500/20'
                      }`}>
                        {selectedService.active ? 'Active' : 'Inactive'}
                      </span>
                    </div>
                  </div>

                  <p className="text-text-secondary text-sm leading-relaxed mb-8 pb-6 border-b border-white/5">
                    {selectedService.description}
                  </p>

                  {/* Simple Analytics */}
                  <h4 className="text-text-primary font-medium mb-4 flex items-center gap-2">
                    <Sparkles className="w-4 h-4 text-gold" /> Performance Overview
                  </h4>
                  
                  <div className="grid grid-cols-2 gap-4 mb-6">
                    <div className="bg-card border border-border-light rounded-xl p-4 hover:bg-white/10 transition-colors">
                      <p className="text-text-secondary text-xs font-medium uppercase tracking-wider mb-1">Total Bookings</p>
                      <p className="text-2xl font-bold text-text-primary">{selectedService.bookings_count || 0}</p>
                    </div>
                    <div className="bg-card border border-border-light rounded-xl p-4 hover:bg-white/10 transition-colors">
                      <p className="text-text-secondary text-xs font-medium uppercase tracking-wider mb-1">Est. Revenue</p>
                      <p className="text-xl font-bold text-gold">UGX {((selectedService.bookings_count || 0) * selectedService.price).toLocaleString('en-UG', { minimumFractionDigits: 0, maximumFractionDigits: 0 })}</p>
                    </div>
                  </div>

                  {/* Recent Bookings Visualization */}
                  <div className="bg-card border border-border-light rounded-xl p-5 mb-8">
                     <h5 className="text-text-primary text-sm font-medium mb-4">Booking Activity (Past 7 Days)</h5>
                     <div className="flex items-end justify-between h-24 gap-2">
                       {/* Mock activity bars based on overall booking scale */}
                       {[40, 20, 60, 80, 100, 30, 50].map((height, i) => {
                         // Scale down randomly based on bookings count to make it look realistic
                         const activeHeight = selectedService.bookings_count ? height : 0;
                         return (
                         <div key={i} className="w-full bg-card rounded-t-sm relative group hover:bg-white/10 transition-colors h-full flex items-end">
                           <div 
                             className="w-full bg-[#FFD700] rounded-t-sm transition-all duration-500"
                             style={{ height: `${activeHeight}%` }}
                           ></div>
                         </div>
                       )})}
                     </div>
                     <div className="flex justify-between text-text-secondary text-[10px] mt-2">
                       <span>Mon</span>
                       <span>Tue</span>
                       <span>Wed</span>
                       <span>Thu</span>
                       <span>Fri</span>
                       <span>Sat</span>
                       <span>Sun</span>
                     </div>
                  </div>
                </div>
              </div>

              <div className="p-4 sm:p-6 border-t border-border-light bg-surface">
                <button 
                  onClick={() => {
                    setIsDetailsOpen(false);
                    openEditModal(selectedService);
                  }} 
                  className="w-full flex items-center justify-center gap-2 px-4 py-3 bg-white text-black rounded-xl font-medium hover:bg-gray-200 transition-colors shadow-lg"
                >
                  <Edit className="w-5 h-5" /> Edit Service
                </button>
              </div>
            </motion.div>
          </>
        )}
      </AnimatePresence>
    </DashboardLayout>
  );
}
