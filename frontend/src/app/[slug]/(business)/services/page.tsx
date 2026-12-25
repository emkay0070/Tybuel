'use client';

import { MediaPicker } from '@/components/media/MediaLibrary';
import { MediaAssetImage, MediaImage } from '@/components/ui/MediaImage';
import { useEffect, useState, use } from 'react';
import { useRouter } from 'next/navigation';
import {
  Scissors, Search, Plus, Clock, X, Edit, Upload, ChevronLeft, ChevronRight, LayoutGrid, List,

} from 'lucide-react';
import { apiClient } from '@/lib/api-client';
import { motion, AnimatePresence } from 'framer-motion';
import DashboardLayout from '@/components/DashboardLayout';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useRole } from '@/contexts/RoleContext';
import { DEFAULT_CURRENCY, formatCurrency } from '@/lib/currency';
import { ServicesSkeleton } from '@/components/ui/DirectorySkeletons';

const durationLabel = (minutes: number) => minutes > 0 ? minutes + ' min' : 'Duration not set';

// Service details — Assigned professionals.
// Writes the SAME canonical specialist_service allocation the Team member
// details Services section writes (replace semantics for this service only).
type AllocRow = { id:string; name:string; specialist_id?:string|null };
function AssignedProfessionals({serviceId,providerId,canManage}:{serviceId:string;providerId:string;canManage:boolean}){
  const cache=useQueryClient();
  const [saving,setSaving]=useState(false);
  const [msg,setMsg]=useState('');
  const [err,setErr]=useState('');
  const detail=useQuery({
    queryKey:['service-detail',serviceId],
    queryFn:()=>apiClient.get('/v1/services/'+serviceId),
  });
  const staffQuery=useQuery({
    queryKey:['staff',providerId,'directory'],
    queryFn:()=>apiClient.getStaff({provider_id:providerId,directory:1}),
    enabled:!!providerId,
  });
  const allocatedSpecialistIds:string[]=(detail.data?.available_specialists??[]).map((s:{id:string})=>s.id);
  // Eligible professionals = team members holding a professional assignment.
  const candidates:AllocRow[]=(staffQuery.data??[]).filter((s:AllocRow)=>!!s.specialist_id);
  const [picked,setPicked]=useState<string[]|null>(null); // staff ids
  const checked=picked??candidates.filter(s=>allocatedSpecialistIds.includes(s.specialist_id!)).map(s=>s.id);

  async function save(){
    setSaving(true);setMsg('');setErr('');
    try{
      await apiClient.put('/v1/services/'+serviceId+'/professionals',{staff_ids:checked});
      await cache.invalidateQueries({queryKey:['service-detail',serviceId]});
      setPicked(null);
      setMsg('Assigned professionals updated.');
    }catch(e){
      const d=(e as {response?:{data?:{message?:string}}})?.response?.data;
      setErr(d?.message||'Could not update allocations.');
    }finally{setSaving(false);}
  }

  return <section className="border-t border-edge pt-5" aria-label="Assigned professionals">
    <div className="flex items-center justify-between gap-2">
      <h4 className="text-sm font-semibold text-ink">Assigned professionals</h4>
      <span className="text-xs text-ink-soft">{checked.length} allocated</span>
    </div>
    {detail.isLoading||staffQuery.isLoading
      ? <p className="mt-2 text-sm text-ink-soft">Loading…</p>
      : candidates.length===0
        ? <p className="mt-2 text-sm text-ink-soft">No professionals in this business yet. Enable professional responsibilities on a team member first.</p>
        :<>
          {allocatedSpecialistIds.length===0&&picked===null&&
            <p className="mt-2 text-sm text-ink-soft">No professional is allocated to this service yet — bookings cannot select a performer for it.</p>}
          <div className="mt-2 max-h-44 space-y-1 overflow-y-auto">
            {candidates.map(s=>{
              const on=checked.includes(s.id);
              return <label key={s.id} className={'flex min-h-10 cursor-pointer items-center gap-3 rounded-xl px-2 text-sm '+(on?'bg-brand/10 font-medium':'hover:bg-brand/20')}>
                <input type="checkbox" className="size-4 accent-brand" checked={on} disabled={!canManage||saving}
                  onChange={()=>setPicked(on?checked.filter(id=>id!==s.id):[...checked,s.id])}/>
                <span className="min-w-0 truncate text-ink">{s.name}</span>
              </label>;
            })}
          </div>
          {canManage&&<button type="button" onClick={save} disabled={saving}
            className="mt-3 min-h-11 w-full rounded-xl bg-brand px-4 text-sm font-semibold text-on-brand transition hover:brightness-95 disabled:opacity-50">
            {saving?'Saving…':'Save allocations'}
          </button>}
          {!canManage&&<p className="mt-2 text-xs text-ink-soft">Only owners and managers can change allocations.</p>}
        </>}
    {msg&&<p role="status" className="mt-2 text-xs text-ok">{msg}</p>}
    {err&&<p role="alert" className="mt-2 text-xs text-bad">{err}</p>}
  </section>;
}
const serviceImage = (service: Service) => service.image_url || '';
type Craft = { id: string; name: string };
type Taxonomy = { name:string; children:{name:string;children:Craft[]}[] };

interface Service {
  id: string;
  name: string;
  description: string;
  price: number;
  duration: number;
  category: string;
  active: boolean;
  image_path?: string;
  image_media_id?: string | null;
  bookings_count?: number;
  activity?: Record<string,number>;
  image_url?: string;
  craft_taxonomy_id?: string;
}

export default function SalonServicesPage({ params }: { params: Promise<{ slug: string }> }) {
  const { slug } = use(params);
  const router = useRouter();
  const { providerId, locationId, user, activeProvider, providerAccessError, isLoading: isRoleLoading, role, capabilities } = useRole();
  const isContextReady = !isRoleLoading && !!providerId && !providerAccessError && activeProvider?.slug?.toLowerCase() === slug.toLowerCase();
  const canManage = capabilities?.manage_staff ?? ['owner','manager'].includes(role ?? '');
  const [status,setStatus] = useState('all');
  const [sections,setSections] = useState(false);
  const [saveError,setSaveError] = useState('');
  const [saving,setSaving] = useState(false);
  const preference = 'tybuel:service-form:'+user?.id;
  const changeLayout = (value:boolean) => {
    setSections(value);
    try { localStorage.setItem(preference,value?'sections':'steps'); } catch { /* Session only */ }
  };
  const [searchTerm, setSearchTerm] = useState('');
  const [isModalOpen, setIsModalOpen] = useState(false);
  const [activeCategory, setActiveCategory] = useState('All Services');
  const [viewMode, setViewMode] = useState<'list' | 'grid'>('grid');
  const [requestedPage, setCurrentPage] = useState(1);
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

  // Fetch craft taxonomy for service categorization
  const { data: taxonomyData } = useQuery({
    queryKey: ['craft-taxonomy'],
    queryFn: () => apiClient.get('/v1/specialist-portal/craft/taxonomy'),
  });

  const taxonomy: Taxonomy[] = taxonomyData?.taxonomy ?? [];

  const filteredTaxonomy = taxonomy.flatMap((root: Taxonomy) =>
    root.children.flatMap((category) =>
      category.children.map((item) => ({
        ...item,
        categoryName: category.name,
        rootName: root.name,
      }))
    )
  ).filter((item) =>
    item.name.toLowerCase().includes(taxonomySearch.toLowerCase()) ||
    item.categoryName.toLowerCase().includes(taxonomySearch.toLowerCase())
  );

  const openEditor = () => {
    try { setSections(localStorage.getItem(preference)==='sections'); } catch { /* Keep default */ }
    setIsModalOpen(true);
  };

  const { data, isLoading, isError, refetch } = useQuery<Service[]>({
    queryKey: ['services', providerId, locationId, 'directory'],
    queryFn: () => apiClient.getServices({ provider_id: providerId, location_id: locationId || undefined, activity: 1 }),
    enabled: isContextReady,
  });
  const services = (data ?? []).map(service => ({...service, category: service.category || 'Uncategorized'}));

  // Compute dynamic categories
  const categoriesMap = services.reduce((acc, service) => {
    acc[service.category] = (acc[service.category] || 0) + 1;
    return acc;
  }, Object.create(null) as Record<string, number>);

  const categoryList = [
    { name: 'All Services', count: services.length },
    ...Object.entries(categoriesMap).map(([name, count]) => ({ name, count }))
  ];

  const filteredServices = services.filter(service => {
    const matchesSearch = service.name.toLowerCase().includes(searchTerm.toLowerCase()) ||
                          service.category.toLowerCase().includes(searchTerm.toLowerCase());
    const matchesCategory = activeCategory === 'All Services' || service.category === activeCategory;
    return matchesSearch && matchesCategory && (status==="all" || service.active===(status==="active"));
  });

  const totalPages = Math.max(1, Math.ceil(filteredServices.length / itemsPerPage));
  const currentPage = Math.min(requestedPage,totalPages);
  const paginatedServices = filteredServices.slice((currentPage - 1) * itemsPerPage, currentPage * itemsPerPage);

  // The details drawer must reflect the live list so an assignment made from the
  // media picker shows up straight away instead of the snapshot taken on open.
  const detailService = selectedService ? services.find(s => s.id === selectedService.id) ?? selectedService : null;

  const openEditModal = (service: Service) => {
    setCurrentStep(1);
    setSaveError('');
    setShowTaxonomySelector(false);
    setTaxonomySearch('');
    setFormData({
      name: service.name,
      description: service.description ?? '',
      price: service.price?.toString() ?? '',
      duration: service.duration > 0 ? String(service.duration) : '',
      category: service.category,
      craft_taxonomy_id: service.craft_taxonomy_id ?? '',
      active: service.active,
      image: null,
      image_preview: serviceImage(service),
    });
    setEditingServiceId(service.id);
    openEditor();
  };

  const openDetails = (service: Service) => {
    setSelectedService(service);
    setIsDetailsOpen(true);
  };

  const handleAddService = async (e: React.FormEvent) => {
    e.preventDefault();

    if (saving) return;
    if (!formData.name.trim()) {setCurrentStep(1);setSaveError('Enter a service name.');return}
    if (!sections && currentStep===1) {setCurrentStep(2);return}
    if (!formData.price || Number(formData.price)<0 || !Number.isInteger(Number(formData.duration)) || Number(formData.duration)<1) {
      setCurrentStep(2);setSaveError('Enter a price and a duration of at least one minute.');return
    }
    if (!sections && currentStep===2) {setCurrentStep(3);return}
    setSaveError('');
    setSaving(true);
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

      if (editingServiceId) await apiClient.updateService(editingServiceId, data);
      else await apiClient.createService(data);

      setIsModalOpen(false);
      setEditingServiceId(null);
      setCurrentPage(1);
      setFormData({ name: '', description: '', price: '', duration: '', category: '', craft_taxonomy_id: '', active: true, image: null, image_preview: '' });
      setShowTaxonomySelector(false);
      setTaxonomySearch('');
      setCurrentStep(1);
      queryClient.invalidateQueries({ queryKey: ['services', providerId] });
    } catch (err) {
      console.error('Failed to save service:', err);
      setSaveError('Unable to save. Check the fields and image size, then try again.');
    } finally {
      setSaving(false);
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
                {user.providers.map((p: {id:string;name:string;display_name?:string;slug:string}) => (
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

  if (isRoleLoading || !user) return <ServicesSkeleton/>;
  if (isLoading) return <DashboardLayout><ServicesSkeleton/></DashboardLayout>;
  const exportServices = () => {
    const quote = (v:unknown) => '"'+String(v??'').replace(/^([\s]*[=+@-])/,"'$1").replaceAll('"','""')+'"';
    const csv = [['Service','Category','Price ('+DEFAULT_CURRENCY+')','Duration (min)','Status','Bookings'],
      ...filteredServices.map(s=>[s.name,s.category,s.price,s.duration>0?s.duration:'',s.active?'Active':'Inactive',s.bookings_count])]
      .map(row=>row.map(quote).join(',')).join('\r\n');
    const link=document.createElement('a');
    link.href=URL.createObjectURL(new Blob([csv],{type:'text/csv;charset=utf-8'}));
    link.download='services.csv';link.click();setTimeout(()=>URL.revokeObjectURL(link.href),1000);
  };

  return (
    <DashboardLayout>
      <div className="max-w-[1600px] mx-auto font-sans pb-12 overflow-x-hidden">
        {/* Page Header */}
        <div className="flex items-center justify-between gap-2 mb-4">
          <div>
            <h1 className="font-display text-2xl font-semibold text-ink tracking-tight">Services</h1>

          </div>
          <div className="flex items-center gap-2">
            <button aria-label="Export services" onClick={exportServices} disabled={!filteredServices.length} className="inline-flex items-center gap-2 px-3.5 py-2 min-h-[38px] bg-panel text-ink border border-edge rounded-xl font-medium hover:bg-panel-2 transition-colors text-xs sm:text-sm whitespace-nowrap cursor-pointer">
              <Upload className="w-4 h-4 shrink-0" />
              <span className="hidden sm:inline">Export</span>
            </button>
            <button onClick={() => {
              setEditingServiceId(null);
              setSaveError('');
              setFormData({ name: '', description: '', price: '', duration: '', category: '', craft_taxonomy_id: '', active: true, image: null, image_preview: '' });
              setShowTaxonomySelector(false);
              setTaxonomySearch('');
              setCurrentStep(1);
              openEditor();
            }} className="inline-flex items-center gap-2 px-3.5 py-2 min-h-[38px] bg-brand-gradient text-on-brand rounded-xl font-semibold hover:brightness-110 transition shadow-sm text-xs sm:text-sm whitespace-nowrap cursor-pointer" aria-label="Add service">
              <Plus className="w-4 h-4 shrink-0" />
              <span>Add Service</span>
            </button>
          </div>
        </div>

        {/* Main Content Area: Master/Detail Layout */}
        <div className="flex flex-col lg:flex-row gap-3 lg:gap-6 items-start">

          {/* Left Column: Categories */}
          <div className="w-full lg:w-[280px] xl:w-[320px] flex flex-col shrink-0 space-y-4 lg:space-y-6">
            <div className="bg-panel border border-edge rounded-2xl p-4 backdrop-blur-md">
              <div className="flex items-center justify-between mb-3 lg:mb-4 px-2">
                <h3 className="text-ink font-medium text-sm">Categories</h3>
                <span className="text-xs text-ink-soft">Set in service details</span>

              </div>
              {/* Horizontal on mobile, vertical on desktop */}
              <div className="flex flex-row lg:flex-col gap-2 lg:gap-1 overflow-x-auto lg:overflow-visible pb-2 lg:pb-0 scrollbar-hide">
                {categoryList.map((category) => (
                  <button
                    key={category.name}
                    onClick={() => {setActiveCategory(category.name);setCurrentPage(1)}}
                    className={`shrink-0 lg:w-full flex items-center justify-between px-4 lg:px-3 py-2 lg:py-2.5 rounded-full lg:rounded-xl text-sm transition-colors ${
                      activeCategory === category.name
                        ? 'bg-brand text-on-brand lg:bg-brand/10 lg:border-l-2 lg:border-brand lg:text-ink font-medium'
                        : 'bg-panel lg:bg-transparent text-ink-soft hover:bg-brand/10 lg:hover:bg-panel hover:text-ink lg:border-l-2 lg:border-transparent'
                    }`}
                  >
                    <span>{category.name}</span>
                    <span className={`hidden lg:inline text-xs ${activeCategory === category.name ? 'text-brand-ink' : 'text-ink-soft'}`}>
                      {category.count}
                    </span>
                  </button>
                ))}
              </div>
            </div>

          </div>

          {/* Right Column: Services List */}
          <div className="w-full lg:flex-1 min-w-0 bg-panel border border-edge rounded-2xl flex flex-col overflow-hidden">

            {/* Toolbar */}
            <div className="flex flex-wrap items-center gap-2 border-b border-edge p-3">
              <div className="relative min-w-0 basis-full md:flex-1 md:min-w-40">
                <Search className="w-4 h-4 text-ink-soft absolute left-3 top-1/2 -translate-y-1/2" />
                <input
                  aria-label="Search services" type="search"
                  placeholder="Search services..."
                  value={searchTerm}
                  onChange={(e) => {setSearchTerm(e.target.value);setCurrentPage(1)}}
                  className="w-full min-h-11 pl-9 pr-4 py-2 bg-panel-2 border border-edge rounded-lg text-ink placeholder-ink-soft/60 focus:outline-none focus:border-brand/50 transition-colors text-sm"
                />
              </div>
              <div className="flex items-center justify-between gap-2 w-full md:w-auto">
                <select aria-label="Filter by status" value={status} onChange={e=>{setStatus(e.target.value);setCurrentPage(1)}} className="min-h-11 min-w-0 flex-1 rounded-xl border border-edge bg-panel px-3 text-sm text-ink focus:ring-brand">

                  <option value="all">All statuses</option>
                  <option value="active">Active</option>
                  <option value="inactive">Inactive</option>
                </select>
                <div className="flex items-center bg-panel-2 border border-edge rounded-lg p-1">
                  <button  aria-label="list view" aria-pressed={viewMode === 'list'}
                    onClick={() => setViewMode('list')}
                    className={`p-2.5 rounded-lg ${viewMode === 'list' ? 'bg-brand text-on-brand' : 'text-ink-soft hover:text-ink'}`}
                  >
                    <List className="w-4 h-4" />
                  </button>
                  <button  aria-label="grid view" aria-pressed={viewMode === 'grid'}
                    onClick={() => setViewMode('grid')}
                    className={`p-2.5 rounded-lg ${viewMode === 'grid' ? 'bg-brand text-on-brand' : 'text-ink-soft hover:text-ink'}`}
                  >
                    <LayoutGrid className="w-4 h-4" />
                  </button>
                </div>
              </div>
            </div>

            {/* Services Content */}
            <div className="flex-1 overflow-x-auto overflow-y-auto">
              {isError ?
                <p role="alert" className="p-6">Services unavailable. <button className="underline" onClick={()=>refetch()}>Retry</button></p>
                : !paginatedServices.length ? (
                  <div className="p-8 text-center text-ink-soft">
                    {services.length ? <><p>No matching services</p><button className="mt-3 text-brand-ink underline" onClick={()=>{setCurrentPage(1);setSearchTerm('');setActiveCategory('All Services');setStatus('all')}}>Clear filters</button></> : 'Add your first service to get started.'}
                  </div>
                ) : (
                  <div className={viewMode==='grid'?'grid grid-cols-[repeat(auto-fill,minmax(min(100%,240px),1fr))] gap-4 p-4':'divide-y divide-edge'}>
                    {paginatedServices.map(service=>(
                      <article key={service.id} className={'relative min-w-0 hover:bg-brand/5 '+(viewMode==='grid'?'rounded-2xl border border-edge bg-panel shadow-sm':'')}>
                        <button onClick={()=>openDetails(service)} className={'flex w-full gap-3 p-4 text-left '+(viewMode==='grid'?'flex-col':'items-center pr-14')}>
                          <span className="grid size-11 shrink-0 place-items-center overflow-hidden rounded-xl bg-brand/10 text-brand-ink">
                            <MediaAssetImage alt="" src={service.image_url} mediaId={service.image_media_id} actor="business" className="size-full object-cover" placeholder={<Scissors size={20}/>}/>
                          </span>
                          <span className="min-w-0 flex-1 break-words">
                            <strong className="block text-base font-semibold text-ink">{service.name}</strong>
                            <span className="mt-1 flex flex-wrap items-center gap-1.5 text-xs text-ink-soft">{service.category} · <Clock size={13}/>{durationLabel(service.duration)}</span>
                            <span className={'mt-2 block text-xs '+(service.active?'text-ok':'text-ink-soft')}>{service.active?'Active':'Inactive'}</span>
                            {viewMode==='list'&&<span className="mt-1 block font-semibold sm:hidden">{formatCurrency(service.price)}</span>}
                          </span>
                          <span className={viewMode==='grid'?'flex w-full flex-wrap items-center justify-between gap-2 border-t border-edge pt-3':'hidden text-right sm:block'}>
                            <strong className="text-ink">{formatCurrency(service.price)}</strong>
                            {service.bookings_count!=null&&<span className="block text-xs text-ink-soft">{service.bookings_count} {service.bookings_count===1?'booking':'bookings'}</span>}
                          </span>
                        </button>
                        <button aria-label={'Edit '+service.name} onClick={()=>openEditModal(service)} className="absolute right-2 top-2 grid size-11 place-items-center rounded-xl text-ink-soft hover:bg-brand/10"><Edit size={16}/></button>
                      </article>
                    ))}
                  </div>
                )}

            </div>

            {/* Pagination Controls */}
            {totalPages > 1 && (
              <div className="p-3 sm:p-4 border-t border-edge flex flex-col sm:flex-row items-center justify-between gap-3 sm:gap-0 bg-panel-2">
                <p className="text-ink-soft text-xs">
                  Showing {(currentPage - 1) * itemsPerPage + 1} to {Math.min(currentPage * itemsPerPage, filteredServices.length)} of {filteredServices.length} services
                </p>
                <div className="flex items-center gap-1">
                  <button
                    onClick={() => setCurrentPage(p => Math.max(1, p - 1))}
                    disabled={currentPage === 1}
                    className="p-1.5 border border-edge rounded bg-panel text-ink-soft hover:text-ink disabled:opacity-30 transition-colors"
                  >
                    <ChevronLeft className="w-4 h-4" />
                  </button>
                  {Array.from({ length: totalPages }).map((_, i) => (
                    <button
                      key={i}
                      onClick={() => setCurrentPage(i + 1)}
                      className={`w-7 h-7 flex items-center justify-center rounded text-xs font-medium transition-colors ${
                        currentPage === i + 1
                          ? 'bg-brand/20 text-brand-ink border border-brand/30'
                          : 'text-ink-soft hover:bg-brand/10 border border-transparent hover:border-edge'
                      }`}
                    >
                      {i + 1}
                    </button>
                  ))}
                  <button
                    onClick={() => setCurrentPage(p => Math.min(totalPages, p + 1))}
                    disabled={currentPage === totalPages}
                    className="p-1.5 border border-edge rounded bg-panel text-ink-soft hover:text-ink disabled:opacity-30 transition-colors"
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
              className="bg-panel border border-edge rounded-2xl p-4 sm:p-6 w-full max-w-md shadow-2xl max-h-[90dvh] overflow-y-auto"
            >
              <div className="flex items-center justify-between mb-6">
                <h2 className="text-xl font-semibold text-ink">{editingServiceId ? 'Edit Service' : 'New Service'}</h2>
                <button aria-label="Close service editor" onClick={() => setIsModalOpen(false)} className="p-2 rounded-lg bg-panel-2 hover:bg-brand/10 border border-edge transition-colors">
                  <X className="w-4 h-4 text-ink-soft" />
                </button>
              </div>

              <div className="mb-4 flex rounded-xl bg-panel-2 p-1">
                {['Step by step','Sections'].map((label,index)=>(
                  <button type="button" key={label} aria-pressed={sections===(index===1)} onClick={()=>changeLayout(index===1)}
                    className={'min-h-10 flex-1 rounded-lg text-sm '+(sections===(index===1)?'bg-panel font-semibold text-brand-ink shadow-sm':'text-ink-soft')}>{label}</button>
                ))}
              </div>
              {!sections&&<div className="mb-5 flex items-center gap-2 text-xs text-ink-soft">
                <span>Step {currentStep} of 3</span>
                {[1,2,3].map(i=><span key={i} className={'h-1 flex-1 rounded-full '+(currentStep>=i?'bg-brand':'bg-edge')}/>)}
              </div>}
              {saveError&&<p role="alert" className="mb-3 text-sm text-red-600">{saveError}</p>}

              <form onSubmit={handleAddService} className="space-y-4">

                  {/* Step 1: Basic Info */}
                  {sections&&<button type="button" aria-expanded={currentStep===1} className="flex min-h-11 w-full items-center justify-between border-b border-edge py-2 text-sm font-semibold text-ink" onClick={()=>setCurrentStep(1)}>Service & image<ChevronRight size={16} className={currentStep===1?'rotate-90':''}/></button>}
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
                        <label className="block text-ink-soft text-xs font-semibold uppercase tracking-wider mb-2">Service Image</label>
                        <div className="flex items-center gap-4">
                          <div className="w-16 h-16 rounded-xl bg-panel-2 border border-edge overflow-hidden flex items-center justify-center shrink-0">
                            {formData.image_preview ? (
                              <MediaImage src={formData.image_preview} alt="Preview" className="w-full h-full object-cover" />
                            ) : (
                              <Upload className="w-5 h-5 text-ink-soft" />
                            )}
                          </div>
                          <div className="flex-1">
                            <label className="cursor-pointer inline-flex items-center justify-center px-4 py-2 bg-panel-2 border border-edge rounded-lg text-ink hover:bg-brand/10 transition-colors text-sm font-medium">
                              <span>Choose Image</span>
                              <input
                                type="file"
                                accept="image/*"
                                className="hidden"
                                onChange={(e) => {
                                  const file = e.target.files?.[0];
                                  if (file) {
                                    if (file.size > 2*1024*1024) { setSaveError('Choose an image up to 2 MB.'); return; }
                                    setSaveError('');
                                    setFormData({
                                      ...formData,
                                      image: file,
                                      image_preview: URL.createObjectURL(file)
                                    });
                                  }
                                }}
                              />
                            </label>
                            <p className="text-[11px] text-ink-soft mt-1.5">Max 2MB. Optional.</p>
                          </div>
                        </div>
                      </motion.div>

                      <motion.div
                        initial={{ opacity: 0, y: 10 }}
                        animate={{ opacity: 1, y: 0 }}
                        transition={{ delay: 0.2 }}
                      >
                        <label className="block text-ink-soft text-xs font-semibold uppercase tracking-wider mb-1.5">Service Name</label>
                        <motion.input
                          whileFocus={{ scale: 1.01 }}
                          type="text"
                          required
                          value={formData.name}
                          onChange={(e) => setFormData({ ...formData, name: e.target.value })}
                          className="w-full px-3 py-2 bg-panel-2 border border-edge rounded-xl text-ink placeholder-ink-soft/60 focus:outline-none focus:border-brand/50 transition-colors text-sm"
                        />
                      </motion.div>

                      <motion.div
                        initial={{ opacity: 0, y: 10 }}
                        animate={{ opacity: 1, y: 0 }}
                        transition={{ delay: 0.3 }}
                      >
                        <label className="block text-ink-soft text-xs font-semibold uppercase tracking-wider mb-1.5">What kind of service is this?</label>
                        {!showTaxonomySelector ? (
                          <motion.button
                            whileHover={{ scale: 1.02, y: -2 }}
                            whileTap={{ scale: 0.98 }}
                            type="button"
                            onClick={() => setShowTaxonomySelector(true)}
                            className="w-full p-3 bg-panel-2 border border-edge rounded-xl text-left text-ink-soft hover:border-brand/50 hover:text-ink transition-colors text-sm"
                          >
                            {formData.craft_taxonomy_id
                              ? (() => {
                                const selected = filteredTaxonomy.find((t) => t.id === formData.craft_taxonomy_id);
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
                              className="w-full px-3 py-2 bg-panel-2 border border-edge rounded-xl text-ink placeholder-ink-soft/60 focus:outline-none focus:border-brand/50 transition-colors text-sm"
                            />
                            <div className="space-y-2 max-h-48 overflow-y-auto pr-1">
                              {filteredTaxonomy.slice(0, 10).map((item, index) => (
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
                                      ? 'bg-brand/20 border border-brand/40 text-ink shadow-lg shadow-brand/10'
                                      : 'bg-panel-2 border border-edge hover:border-brand/30 text-ink-soft'
                                  }`}
                                >
                                  <p className="font-medium">{item.name}</p>
                                  <p className="text-xs text-ink-soft">{item.rootName} → {item.categoryName}</p>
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
                              className="text-xs text-ink-soft hover:text-ink transition-colors"
                            >
                              Clear selection
                            </motion.button>
                          </div>
                        )}
                      </motion.div>

                      {!sections&&<motion.div
                        initial={{ opacity: 0, y: 10 }}
                        animate={{ opacity: 1, y: 0 }}
                        transition={{ delay: 0.4 }}
                        className="flex gap-3 pt-3"
                      >
                        <button
                          type="button"
                          onClick={() => setIsModalOpen(false)}
                          className="flex-1 px-4 py-2.5 bg-panel border border-edge rounded-xl text-ink hover:bg-white/5 transition-colors font-medium text-sm"
                        >
                          Cancel
                        </button>
                        <motion.button
                          whileHover={{ scale: 1.02 }}
                          whileTap={{ scale: 0.98 }}
                          type="submit" disabled={saving}

                          className="flex-1 px-4 py-2.5 bg-brand text-on-brand rounded-xl font-bold hover:opacity-90 transition-opacity shadow-lg shadow-brand/20 text-sm"
                        >
                          Next
                        </motion.button>
                      </motion.div>}
                    </motion.div>
                  )}

                  {/* Step 2: Pricing */}
                  {sections&&<button type="button" aria-expanded={currentStep===2} className="flex min-h-11 w-full items-center justify-between border-b border-edge py-2 text-sm font-semibold text-ink" onClick={()=>setCurrentStep(2)}>Price & duration<ChevronRight size={16} className={currentStep===2?'rotate-90':''}/></button>}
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
                          <label className="block text-ink-soft text-xs font-semibold uppercase tracking-wider mb-1.5">Price ({DEFAULT_CURRENCY})</label>
                          <motion.input
                            whileFocus={{ scale: 1.01 }}
                            type="number"
                            required
                            min="0"
                            value={formData.price}
                            onChange={(e) => setFormData({ ...formData, price: e.target.value })}
                            className="w-full px-3 py-2 bg-panel-2 border border-edge rounded-xl text-ink placeholder-ink-soft/60 focus:outline-none focus:border-brand/50 transition-colors text-sm"
                          />
                        </div>

                        <div>
                          <label className="block text-ink-soft text-xs font-semibold uppercase tracking-wider mb-1.5">Duration (mins)</label>
                          <motion.input
                            whileFocus={{ scale: 1.01 }}
                            type="number"
                            required
                            min="1"
                            value={formData.duration}
                            onChange={(e) => setFormData({ ...formData, duration: e.target.value })}
                            className="w-full px-3 py-2 bg-panel-2 border border-edge rounded-xl text-ink placeholder-ink-soft/60 focus:outline-none focus:border-brand/50 transition-colors text-sm"
                          />
                        </div>
                      </motion.div>

                      {!sections&&<motion.div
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
                          className="flex-1 px-4 py-2.5 bg-panel border border-edge rounded-xl text-ink hover:bg-white/5 transition-colors font-medium text-sm"
                        >
                          Back
                        </motion.button>
                        <motion.button
                          whileHover={{ scale: 1.02 }}
                          whileTap={{ scale: 0.98 }}
                          type="submit" disabled={saving}

                          className="flex-1 px-4 py-2.5 bg-brand text-on-brand rounded-xl font-bold hover:opacity-90 transition-opacity shadow-lg shadow-brand/20 text-sm"
                        >
                          Next
                        </motion.button>
                      </motion.div>}
                    </motion.div>
                  )}

                  {/* Step 3: Details */}
                  {sections&&<button type="button" aria-expanded={currentStep===3} className="flex min-h-11 w-full items-center justify-between border-b border-edge py-2 text-sm font-semibold text-ink" onClick={()=>setCurrentStep(3)}>Description & availability<ChevronRight size={16} className={currentStep===3?'rotate-90':''}/></button>}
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
                        <label className="block text-ink-soft text-xs font-semibold uppercase tracking-wider mb-1.5">Description</label>
                        <motion.textarea
                          whileFocus={{ scale: 1.01 }}

                          value={formData.description ?? ""}
                          onChange={(e) => setFormData({ ...formData, description: e.target.value })}
                          rows={2}
                          className="w-full px-3 py-2 bg-panel-2 border border-edge rounded-xl text-ink placeholder-ink-soft/60 focus:outline-none focus:border-brand/50 transition-colors resize-none text-sm"
                        />
                      </motion.div>

                      <motion.div
                        initial={{ opacity: 0, y: 10 }}
                        animate={{ opacity: 1, y: 0 }}
                        transition={{ delay: 0.2 }}
                      >
                        <label className="block text-ink-soft text-xs font-semibold uppercase tracking-wider mb-1.5">Menu Category (Optional)</label>
                        <motion.input
                          whileFocus={{ scale: 1.01 }}
                          type="text"
                          value={formData.category}
                          onChange={(e) => setFormData({ ...formData, category: e.target.value })}
                          className="w-full px-3 py-2 bg-panel-2 border border-edge rounded-xl text-ink placeholder-ink-soft/60 focus:outline-none focus:border-brand/50 transition-colors text-sm"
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
                              className="peer appearance-none w-5 h-5 border border-border-medium rounded bg-panel-2 checked:bg-brand checked:border-brand transition-colors cursor-pointer"
                            />
                            <svg className="absolute w-3.5 h-3.5 pointer-events-none hidden peer-checked:block text-on-brand left-[3px] top-[3px]" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="4" strokeLinecap="round" strokeLinejoin="round">
                              <polyline points="20 6 9 17 4 12"></polyline>
                            </svg>
                          </div>
                          <span className="text-ink text-sm font-medium group-hover:text-brand-ink transition-colors">Active Service</span>
                        </label>
                      </motion.div>

                      {!sections&&<motion.div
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
                          className="flex-1 px-4 py-2.5 bg-panel border border-edge rounded-xl text-ink hover:bg-white/5 transition-colors font-medium text-sm"
                        >
                          Back
                        </motion.button>
                        <motion.button
                          whileHover={{ scale: 1.02 }}
                          whileTap={{ scale: 0.98 }}
                          type="submit" disabled={saving}
                          className="flex-1 px-4 py-2.5 bg-brand text-on-brand rounded-xl font-bold hover:opacity-90 transition-opacity shadow-lg shadow-brand/20 text-sm"
                        >
                          {editingServiceId ? 'Save Changes' : 'Save Service'}
                        </motion.button>
                      </motion.div>}
                    </motion.div>
                  )}
                  {sections&&<button disabled={saving} type="submit" className="min-h-11 w-full rounded-xl bg-brand font-semibold text-on-brand">{saving?'Saving…':'Save service'}</button>}
              </form>
            </motion.div>
          </motion.div>
        )}
      </AnimatePresence>

      {/* Service Details Drawer */}
      <AnimatePresence>
        {isDetailsOpen && selectedService && detailService && (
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
              className="fixed inset-y-0 right-0 w-full md:w-[464px] bg-surface border-l border-edge shadow-2xl z-50 flex flex-col"
            >
              <div className="p-4 sm:p-6 border-b border-edge flex items-center justify-between bg-surface">
                <h2 className="text-xl font-semibold text-ink">Service Details</h2>
                <button onClick={() => setIsDetailsOpen(false)} className="p-2 rounded-lg hover:bg-brand/10 transition-colors">
                  <X className="w-5 h-5 text-ink-soft" />
                </button>
              </div>

              <div className="flex-1 overflow-y-auto">
                <MediaPicker target="service" entity={detailService.id}/>
                <MediaAssetImage src={detailService.image_url} mediaId={detailService.image_media_id} actor="business" alt={detailService.name} className="w-full max-h-56 object-cover" placeholder={<span className="flex w-full items-center gap-2 px-6 py-8 text-sm text-ink-soft"><Scissors size={16}/>No photo yet</span>}/>

                <div className="p-6">
                  <div className="flex items-start justify-between mb-4">
                    <div>
                      <h3 className="text-2xl font-bold text-ink mb-2">{selectedService.name}</h3>
                      <div className="flex items-center gap-3">
                        <span className="bg-brand/10 text-brand-ink text-xs px-2.5 py-1 rounded-md font-medium border border-brand/20">
                          {selectedService.category}
                        </span>
                        <div className="flex items-center gap-1.5 text-ink-soft text-sm">
                          <Clock className="w-4 h-4" /> {durationLabel(selectedService.duration)}
                        </div>
                      </div>
                    </div>
                    <div className="text-right">
                      <div className="text-xl font-bold text-ink mb-1">{formatCurrency(selectedService.price)}</div>
                      <span className={`text-[10px] px-2 py-1 rounded font-medium border inline-block ${
                        selectedService.active
                          ? 'bg-emerald-500/10 text-emerald-400 border-emerald-500/20'
                          : 'bg-red-500/10 text-red-400 border-red-500/20'
                      }`}>
                        {selectedService.active ? 'Active' : 'Inactive'}
                      </span>
                    </div>
                  </div>

                  <p className="mb-5 whitespace-pre-wrap text-sm text-ink-soft">
                    {selectedService.description || 'No description provided.'}
                  </p>

                  <AssignedProfessionals serviceId={detailService.id} providerId={providerId ?? ''} canManage={canManage}/>

                  {selectedService.activity&&<section className="border-t border-edge pt-5">
                    <div className="flex justify-between text-sm text-ink-soft">Total bookings<strong className="text-ink">{selectedService.bookings_count}</strong></div>
                    <h4 className="mt-6 text-sm font-semibold">Appointments · Last 7 days</h4>
                    <div className="mt-3 grid grid-cols-7 gap-1">
                      {Object.entries(selectedService.activity).map(([day,count])=>(
                        <div key={day} title={day} className="flex flex-col items-center gap-2 text-xs text-ink-soft">
                          <strong className="text-ink">{count}</strong>
                          <span className="flex h-16 w-3 items-end rounded-full bg-brand/10"><span className="w-full rounded-full bg-brand" style={{height:String(100*count/Math.max(1,...Object.values(selectedService.activity!)))+'%'}}/></span>
                          {new Date(day+'T12:00:00').toLocaleDateString('en-GB',{weekday:'short'})}
                        </div>
                      ))}
                    </div>
                  </section>}

                </div>
              </div>

              <div className="p-4 sm:p-6 border-t border-edge bg-surface">
                <button
                  onClick={() => {
                    setIsDetailsOpen(false);
                    openEditModal(selectedService);
                  }}
                  className="w-full flex items-center justify-center gap-2 px-4 py-3 bg-brand text-on-brand rounded-xl font-medium hover:brightness-95 transition-colors shadow-lg"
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
