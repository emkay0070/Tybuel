'use client';

import { MediaPicker } from '@/components/media/MediaLibrary';
import { MediaAssetImage } from '@/components/ui/MediaImage';
import { useState } from 'react';
import { motion, AnimatePresence } from 'framer-motion';
import { Clock, DollarSign, Star, Edit, Trash2, Scissors, Building2, Award, X } from 'lucide-react';
import SideDrawer from '../shared/SideDrawer';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { apiClient } from '@/lib/api-client';

interface ServiceDrawerProps {
  isOpen: boolean;
  onClose: () => void;
  service: {
    id: string;
    name: string;
    description?: string;
    price: number;
    duration: number;
    category?: string;
    craft_taxonomy_name?: string;
    craft_taxonomy_id?: string;
    craft_taxonomy_slug?: string;
    skill_level: string;
    image_url?: string;
    image_media_id?: string;
    provider_id?: string;
    provider_name: string;
    role: string;
    employment_type: string;
    provider_type: string;
    can_manage_provider: boolean;
    can_create_services: boolean;
    reputation?: {
      average_rating: number;
      review_count: number;
    };
  };
  onRemoveFromMyServices?: () => void;
}

export default function ServiceDrawer({
  isOpen,
  onClose,
  service,
  onRemoveFromMyServices,
}: ServiceDrawerProps) {
  const [isEditing, setIsEditing] = useState(false);
  const [editForm, setEditForm] = useState({
    name: '',
    price: '',
    duration: '',
    category: '',
    description: '',
    craft_taxonomy_id: '',
  });
  const [isSubmitting, setIsSubmitting] = useState(false);
  const [showTaxonomySelector, setShowTaxonomySelector] = useState(false);
  const [taxonomySearch, setTaxonomySearch] = useState('');
  const queryClient = useQueryClient();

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

  const canEditService = service?.can_manage_provider || service?.can_create_services;

  if (!service) {
    return null;
  }

  const handleEdit = () => {
    setEditForm({
      name: service.name,
      price: service.price.toString(),
      duration: service.duration.toString(),
      category: service.category || '',
      description: service.description || '',
      craft_taxonomy_id: service.craft_taxonomy_id || '',
    });
    setIsEditing(true);
  };

  const handleSaveEdit = async () => {
    setIsSubmitting(true);
    try {
      await apiClient.put(`/v1/specialist-portal/craft/services/${service.id}`, {
        name: editForm.name,
        price: parseFloat(editForm.price),
        duration: parseInt(editForm.duration),
        category: editForm.category || null,
        description: editForm.description || null,
        craft_taxonomy_id: editForm.craft_taxonomy_id || null,
      });
      queryClient.invalidateQueries({ queryKey: ['specialist-craft'] });
      setIsEditing(false);
      onClose();
    } catch (e) {
      console.error('Failed to update service', e);
    } finally {
      setIsSubmitting(false);
    }
  };

  return (
    <SideDrawer isOpen={isOpen} onClose={onClose}>
      <AnimatePresence>
        {!isEditing ? (
          <motion.div
            initial={{ opacity: 0 }}
            animate={{ opacity: 1 }}
            exit={{ opacity: 0 }}
            className="p-6 space-y-6"
          >
            {/* Service Image - Spatial Card */}
            {service.image_url || service.image_media_id ? (
              <motion.div 
                whileHover={{ scale: 1.02, y: -4 }}
                transition={{ type: "spring", stiffness: 300, damping: 20 }}
                className="relative h-52 rounded-2xl overflow-hidden border border-edge backdrop-blur-xl shadow-2xl"
              >
                <MediaAssetImage
                  src={service.image_url}
                  mediaId={service.image_media_id}
                  actor="specialist"
                  alt={service.name}
                  className="w-full h-full object-cover"
                  placeholder={<Scissors className="w-14 h-14 text-ink-mute" />}
                />
                <div className="absolute inset-0 bg-gradient-to-t from-black/60 via-transparent to-transparent" />
              </motion.div>
            ) : (
              <motion.div 
                whileHover={{ scale: 1.02, y: -4 }}
                transition={{ type: "spring", stiffness: 300, damping: 20 }}
                className="h-52 rounded-2xl bg-panel-2 border border-edge backdrop-blur-xl flex items-center justify-center"
              >
                <Scissors className="w-14 h-14 text-ink-mute" />
              </motion.div>
            )}

            <MediaPicker actor="specialist" target="craft" entity={service.id}/>
            {/* Service Name & Craft Taxonomy */}
            <div>
              <h3 className="text-xl font-bold text-ink mb-2">{service.name}</h3>
              {service.craft_taxonomy_name && (
                <div className="flex items-center gap-2 text-sm text-brand-ink">
                  <Award className="w-4 h-4" />
                  <span>{service.craft_taxonomy_name}</span>
                </div>
              )}
              {service.description && (
                <p className="text-sm text-ink-soft mt-2">{service.description}</p>
              )}
            </div>

            {/* Price & Duration - Spatial Cards */}
            <div className="grid grid-cols-2 gap-4">
              <motion.div 
                whileHover={{ scale: 1.05, y: -2 }}
                className="bg-panel-2 border border-edge backdrop-blur-xl rounded-2xl p-5 shadow-lg"
              >
                <div className="flex items-center gap-2 text-ink-soft mb-2">
                  <DollarSign className="w-4 h-4" />
                  <span className="text-xs uppercase tracking-wider">Price</span>
                </div>
                <p className="text-xl font-bold text-ink">
                  UGX {service.price?.toLocaleString('en-UG', { minimumFractionDigits: 0, maximumFractionDigits: 0 })}
                </p>
              </motion.div>
              <motion.div 
                whileHover={{ scale: 1.05, y: -2 }}
                className="bg-panel-2 border border-edge backdrop-blur-xl rounded-2xl p-5 shadow-lg"
              >
                <div className="flex items-center gap-2 text-ink-soft mb-2">
                  <Clock className="w-4 h-4" />
                  <span className="text-xs uppercase tracking-wider">Duration</span>
                </div>
                <p className="text-xl font-bold text-ink">
                  {service.duration} min
                </p>
              </motion.div>
            </div>

            {/* Divider */}
            <div className="border-t border-edge-soft" />

            {/* Your Expertise - Spatial Pill */}
            <div>
              <h4 className="text-sm font-medium text-ink-soft mb-3">Your Expertise</h4>
              <motion.div 
                whileHover={{ scale: 1.05 }}
                className={`inline-flex px-4 py-2 rounded-full text-sm font-medium backdrop-blur-xl border ${
                  service.skill_level === 'expert' ? 'bg-brand/20 border-brand/30 text-brand-ink' :
                  service.skill_level === 'advanced' ? 'bg-purple-500/20 border-purple-500/30 text-purple-400' :
                  service.skill_level === 'intermediate' ? 'bg-blue-500/20 border-blue-500/30 text-blue-400' :
                  'bg-ok/20 border-ok/30 text-ok'
                }`}>
                {service.skill_level.charAt(0).toUpperCase() + service.skill_level.slice(1)}
              </motion.div>
            </div>

            {/* Customer Evidence (Reputation) */}
            {service.reputation && service.reputation.review_count > 0 && (
              <>
                <div className="border-t border-edge-soft" />
                <div>
                  <h4 className="text-sm font-medium text-ink-soft mb-3">Customer Evidence</h4>
                  <div className="flex items-center gap-3">
                    <div className="flex items-center gap-1">
                      <Star className="w-4 h-4 text-accent-gold fill-accent-gold" />
                      <span className="font-semibold text-ink">
                        {service.reputation.average_rating.toFixed(1)}
                      </span>
                    </div>
                    <span className="text-ink-mute">
                      · {service.reputation.review_count} reviews
                    </span>
                  </div>
                </div>
              </>
            )}

            {/* Divider */}
            <div className="border-t border-edge-soft" />

            {/* Provider Context */}
            <div>
              <h4 className="text-sm font-medium text-ink-soft mb-3">Provider</h4>
              <div className="flex items-center gap-3">
                <div className="w-10 h-10 rounded-full bg-brand/15 flex items-center justify-center">
                  <Building2 className="w-5 h-5 text-brand-ink" />
                </div>
                <div>
                  <p className="font-medium text-ink">{service.provider_name}</p>
                  <p className="text-xs text-ink-mute capitalize">
                    {service.provider_type === 'independent_specialist' ? 'Independent' : `${service.role} · ${service.employment_type}`}
                  </p>
                </div>
              </div>
            </div>

            {/* Actions - Spatial Buttons */}
            <div className="space-y-3 pt-4">
              {canEditService && (
                <motion.button
                  whileHover={{ scale: 1.02, y: -2 }}
                  whileTap={{ scale: 0.98 }}
                  onClick={handleEdit}
                  className="w-full flex items-center justify-center gap-2 px-4 py-3.5 rounded-xl bg-panel-2 border border-edge backdrop-blur-xl hover:border-brand/50 hover:text-brand-ink transition-all text-ink shadow-lg cursor-pointer"
                >
                  <Edit className="w-4 h-4" />
                  Edit Service
                </motion.button>
              )}

              {!canEditService && onRemoveFromMyServices && (
                <motion.button
                  whileHover={{ scale: 1.02, y: -2 }}
                  whileTap={{ scale: 0.98 }}
                  onClick={() => {
                    onRemoveFromMyServices();
                    onClose();
                  }}
                  className="w-full flex items-center justify-center gap-2 px-4 py-3.5 rounded-xl bg-panel-2 border border-edge backdrop-blur-xl hover:border-bad/50 hover:text-bad transition-all text-ink shadow-lg cursor-pointer"
                >
                  <Trash2 className="w-4 h-4" />
                  Remove from My Services
                </motion.button>
              )}
            </div>
          </motion.div>
        ) : (
          <motion.div
            initial={{ opacity: 0, x: 20 }}
            animate={{ opacity: 1, x: 0 }}
            exit={{ opacity: 0, x: -20 }}
            transition={{ type: "spring", stiffness: 300, damping: 30 }}
            className="p-6 space-y-5"
          >
            <div className="flex items-center justify-between">
              <h2 className="text-lg font-bold text-ink">Edit Service</h2>
              <button onClick={() => setIsEditing(false)} className="text-ink-soft hover:text-ink cursor-pointer">
                <X className="w-5 h-5" />
              </button>
            </div>

            <motion.div
              initial={{ opacity: 0, y: 10 }}
              animate={{ opacity: 1, y: 0 }}
              transition={{ delay: 0.1 }}
            >
              <label className="block text-sm font-medium text-ink-soft mb-2">Service Name</label>
              <motion.input
                whileFocus={{ scale: 1.01 }}
                type="text"
                value={editForm.name}
                onChange={(e) => setEditForm({ ...editForm, name: e.target.value })}
                className="w-full bg-panel-2 border border-edge backdrop-blur-xl rounded-xl px-4 py-3 text-ink focus:outline-none focus:border-brand/50 transition-all placeholder:text-ink-mute"
              />
            </motion.div>

            <motion.div
              initial={{ opacity: 0, y: 10 }}
              animate={{ opacity: 1, y: 0 }}
              transition={{ delay: 0.2 }}
            >
              <label className="block text-sm font-medium text-ink-soft mb-2">What kind of service is this?</label>
              {!showTaxonomySelector ? (
                <motion.button
                  whileHover={{ scale: 1.02, y: -2 }}
                  whileTap={{ scale: 0.98 }}
                  onClick={() => setShowTaxonomySelector(true)}
                  className="w-full p-3 bg-panel-2 border border-edge backdrop-blur-xl rounded-xl text-left text-ink-soft hover:border-brand/50 hover:text-ink transition-all cursor-pointer"
                >
                  {editForm.craft_taxonomy_id 
                    ? (() => {
                      const selected = filteredTaxonomy.find((t: any) => t.id === editForm.craft_taxonomy_id);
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
                    className="w-full bg-panel-2 border border-edge backdrop-blur-xl rounded-xl px-4 py-3 text-ink placeholder:text-ink-mute focus:outline-none focus:border-brand/50 transition-all"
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
                        onClick={() => {
                          setEditForm({ ...editForm, craft_taxonomy_id: item.id });
                          setShowTaxonomySelector(false);
                          setTaxonomySearch('');
                        }}
                        className={`w-full text-left p-3 rounded-xl text-sm transition-all backdrop-blur-xl cursor-pointer ${
                          editForm.craft_taxonomy_id === item.id
                            ? 'bg-brand/20 border border-brand/40 text-ink shadow-lg shadow-brand/10'
                            : 'bg-panel-2 border border-edge hover:border-brand/30 text-ink-soft'
                        }`}
                      >
                        <p className="font-medium">{item.name}</p>
                        <p className="text-xs text-ink-mute">{item.rootName} → {item.categoryName}</p>
                      </motion.button>
                    ))}
                  </div>
                  <motion.button
                    whileHover={{ scale: 1.05 }}
                    onClick={() => {
                      setShowTaxonomySelector(false);
                      setEditForm({ ...editForm, craft_taxonomy_id: '' });
                    }}
                    className="text-xs text-ink-mute hover:text-ink-soft transition-colors cursor-pointer"
                  >
                    Clear selection
                  </motion.button>
                </div>
              )}
            </motion.div>

            <motion.div 
              initial={{ opacity: 0, y: 10 }}
              animate={{ opacity: 1, y: 0 }}
              transition={{ delay: 0.3 }}
              className="grid grid-cols-2 gap-4"
            >
              <div>
                <label className="block text-sm font-medium text-ink-soft mb-2">Price (UGX)</label>
                <motion.input
                  whileFocus={{ scale: 1.01 }}
                  type="number"
                  value={editForm.price}
                  onChange={(e) => setEditForm({ ...editForm, price: e.target.value })}
                  className="w-full bg-panel-2 border border-edge backdrop-blur-xl rounded-xl px-4 py-3 text-ink focus:outline-none focus:border-brand/50 transition-all placeholder:text-ink-mute"
                />
              </div>
              <div>
                <label className="block text-sm font-medium text-ink-soft mb-2">Duration (mins)</label>
                <motion.input
                  whileFocus={{ scale: 1.01 }}
                  type="number"
                  value={editForm.duration}
                  onChange={(e) => setEditForm({ ...editForm, duration: e.target.value })}
                  className="w-full bg-panel-2 border border-edge backdrop-blur-xl rounded-xl px-4 py-3 text-ink focus:outline-none focus:border-brand/50 transition-all placeholder:text-ink-mute"
                />
              </div>
            </motion.div>

            <motion.div
              initial={{ opacity: 0, y: 10 }}
              animate={{ opacity: 1, y: 0 }}
              transition={{ delay: 0.4 }}
            >
              <label className="block text-sm font-medium text-ink-soft mb-2">Description</label>
              <motion.textarea
                whileFocus={{ scale: 1.01 }}
                value={editForm.description}
                onChange={(e) => setEditForm({ ...editForm, description: e.target.value })}
                rows={2}
                className="w-full bg-panel-2 border border-edge backdrop-blur-xl rounded-xl px-4 py-3 text-ink focus:outline-none focus:border-brand/50 transition-all resize-none placeholder:text-ink-mute"
              />
            </motion.div>

            <motion.div
              initial={{ opacity: 0, y: 10 }}
              animate={{ opacity: 1, y: 0 }}
              transition={{ delay: 0.5 }}
            >
              <label className="block text-sm font-medium text-ink-soft mb-2">Menu Category (Optional)</label>
              <motion.input
                whileFocus={{ scale: 1.01 }}
                type="text"
                value={editForm.category}
                onChange={(e) => setEditForm({ ...editForm, category: e.target.value })}
                className="w-full bg-panel-2 border border-edge backdrop-blur-xl rounded-xl px-4 py-3 text-ink focus:outline-none focus:border-brand/50 transition-all placeholder:text-ink-mute"
              />
            </motion.div>

            <motion.button
              initial={{ opacity: 0, y: 10 }}
              animate={{ opacity: 1, y: 0 }}
              transition={{ delay: 0.6 }}
              whileHover={{ scale: 1.02, y: -2 }}
              whileTap={{ scale: 0.98 }}
              onClick={handleSaveEdit}
              disabled={isSubmitting}
              className="w-full py-3.5 rounded-xl bg-gradient-to-r from-brand to-brand-2 text-on-brand font-semibold text-sm hover:opacity-90 transition-all disabled:opacity-40 disabled:cursor-not-allowed shadow-lg shadow-brand/20 cursor-pointer"
            >
              {isSubmitting ? 'Saving...' : 'Save Changes'}
            </motion.button>
          </motion.div>
        )}
      </AnimatePresence>
    </SideDrawer>
  );
}
