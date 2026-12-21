'use client';

import { useState, useEffect } from 'react';
import { useOnboarding } from '@/contexts/OnboardingContext';
import { motion, AnimatePresence } from 'framer-motion';
import { Scissors, Check, ChevronDown, ChevronUp, Loader2 } from 'lucide-react';
import SceneLayout from './SceneLayout';
import { apiClient } from '@/lib/api-client';

interface ServiceTemplate {
  id: string;
  slug: string;
  name: string;
  description?: string;
  icon?: string;
  is_recommended: boolean;
}

interface ServiceCategory {
  id: string;
  slug: string;
  name: string;
  short_name?: string;
  description?: string;
  icon?: string;
  templates: ServiceTemplate[];
}

export default function ServicesScene() {
  const { services, setServices, providerData } = useOnboarding();
  const [categories, setCategories] = useState<ServiceCategory[]>([]);
  const [loading, setLoading] = useState(true);
  const [openCategory, setOpenCategory] = useState<string | null>(null);

  useEffect(() => {
    const fetchServiceTemplates = async () => {
      if (!providerData.category) {
        setLoading(false);
        return;
      }

      try {
        const data = await apiClient.get('/v1/service-templates', { category_slug: providerData.category });

        if (data.data && data.data.length > 0) {
          const categoryData: ServiceCategory = {
            id: data.category.slug,
            slug: data.category.slug,
            name: data.category.name,
            short_name: data.category.short_name,
            description: data.category.description,
            icon: data.category.icon,
            templates: data.data.map((template: { slug: string; name: string; description?: string; icon?: string; is_recommended: boolean }) => ({
              id: template.slug,
              slug: template.slug,
              name: template.name,
              description: template.description,
              icon: template.icon,
              is_recommended: template.is_recommended,
            })),
          };

          setCategories([categoryData]);
          setOpenCategory(data.category.slug);
        }
      } catch (error) {
        console.error('Failed to fetch service templates:', error);
      } finally {
        setLoading(false);
      }
    };

    fetchServiceTemplates();
  }, [providerData.category]);

  const isEnabled = (id: string) => services.some((s) => s.id === id);

  const toggle = (cat: ServiceCategory, svc: ServiceTemplate) => {
    if (isEnabled(svc.id)) {
      setServices(services.filter((s) => s.id !== svc.id));
    } else {
      setServices([
        ...services,
        {
          id: svc.id,
          name: svc.name,
          category: cat.name,
          price: '',
          duration: 0,
          enabled: true,
        },
      ]);
    }
  };

  return (
    <SceneLayout nextLabel={services.length > 0 ? `Continue (${services.length} selected)` : 'Skip for now'}>
      <div className="text-center mb-8">
        <p className="text-brand-ink text-xs font-semibold tracking-widest uppercase mb-3 font-mono">Services</p>
        <h2 className="font-display text-3xl md:text-4xl font-bold text-ink mb-3">
          What services do you offer?
        </h2>
        <p className="text-ink-soft text-base">
          Tick the ones you offer. You can set exact prices after setup.
        </p>
      </div>

      {loading ? (
        <div className="flex items-center justify-center py-12">
          <Loader2 className="w-8 h-8 text-brand-ink animate-spin" />
        </div>
      ) : !providerData.category ? (
        <div className="text-center py-12">
          <p className="text-ink-soft text-sm">
            Please select a business category first to see recommended services.
          </p>
        </div>
      ) : categories.length === 0 ? (
        <div className="text-center py-12">
          <p className="text-ink-soft text-sm">
            No service templates available for this category yet.
          </p>
        </div>
      ) : (
        <div className="space-y-2">
          {categories.map((cat) => {
            const Icon = Scissors;
            const catSelected = cat.templates.filter((s) => isEnabled(s.id)).length;
            const isOpen = openCategory === cat.id;

            return (
              <div key={cat.id} className="rounded-2xl border border-edge bg-panel overflow-hidden shadow-sm">
                <button
                  type="button"
                  onClick={() => setOpenCategory(isOpen ? null : cat.id)}
                  className="w-full flex items-center justify-between px-5 py-4 hover:bg-panel-2 transition-colors cursor-pointer"
                >
                  <div className="flex items-center gap-3">
                    <Icon className="w-4 h-4 text-brand-ink" />
                    <span className="text-sm font-semibold text-ink">{cat.name}</span>
                    {catSelected > 0 && (
                      <span className="text-xs bg-brand/15 text-brand-ink px-2 py-0.5 rounded-full font-semibold">
                        {catSelected}
                      </span>
                    )}
                  </div>
                  {isOpen ? <ChevronUp className="w-4 h-4 text-ink-soft" /> : <ChevronDown className="w-4 h-4 text-ink-soft" />}
                </button>

                <AnimatePresence>
                  {isOpen && (
                    <motion.div
                      initial={{ height: 0, opacity: 0 }}
                      animate={{ height: 'auto', opacity: 1 }}
                      exit={{ height: 0, opacity: 0 }}
                      transition={{ duration: 0.25 }}
                      className="overflow-hidden border-t border-edge-soft"
                    >
                      <div className="px-5 py-3 space-y-2">
                        {cat.templates.map((svc) => {
                          const selected = isEnabled(svc.id);
                          const currentService = services.find((s) => s.id === svc.id);
                          const currentPrice = currentService ? currentService.price : '';

                          return (
                            <div
                              key={svc.id}
                              className={`flex flex-col md:flex-row md:items-center justify-between p-3.5 rounded-xl border transition-all duration-150 gap-3 ${
                                selected
                                  ? 'bg-brand/10 border-brand/35'
                                  : 'hover:bg-panel-2 border-transparent'
                              }`}
                            >
                              <div className="flex items-center gap-3">
                                <button
                                  type="button"
                                  onClick={() => toggle(cat, svc)}
                                  className={`w-5 h-5 rounded-md border flex items-center justify-center transition-all cursor-pointer ${
                                    selected ? 'bg-brand border-brand' : 'border-field-border bg-field'
                                  }`}
                                >
                                  {selected && <Check className="w-3 h-3 text-on-brand" />}
                                </button>
                                <div className="flex flex-col text-left">
                                  <span className={`text-sm font-medium ${selected ? 'text-ink' : 'text-ink-soft'}`}>
                                    {svc.name}
                                  </span>
                                  {svc.description && (
                                    <span className="text-xs text-ink-mute">{svc.description}</span>
                                  )}
                                </div>
                              </div>

                              {selected && (
                                <div className="flex items-center gap-2 pl-8 md:pl-0">
                                  <span className="text-xs text-brand-ink font-semibold font-mono">UGX</span>
                                  <input
                                    type="number"
                                    value={currentPrice}
                                    placeholder="Price"
                                    onChange={(e) => {
                                      const newPrice =
                                        e.target.value === '' ? '' : Math.max(0, parseInt(e.target.value) || 0);
                                      setServices(
                                        services.map((s) => (s.id === svc.id ? { ...s, price: newPrice } : s)),
                                      );
                                    }}
                                    className="w-28 px-3 py-1.5 rounded-lg bg-field border border-field-border text-ink focus:outline-none focus:border-brand focus:ring-2 focus:ring-brand/20 text-sm font-semibold text-right shadow-sm"
                                  />
                                </div>
                              )}
                            </div>
                          );
                        })}
                      </div>
                    </motion.div>
                  )}
                </AnimatePresence>
              </div>
            );
          })}
        </div>
      )}
    </SceneLayout>
  );
}
