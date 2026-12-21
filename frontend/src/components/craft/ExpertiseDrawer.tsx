'use client';

import { useState } from 'react';
import { motion, AnimatePresence } from 'framer-motion';
import { Star, Edit, Trash2, Award, X } from 'lucide-react';
import SideDrawer from '../shared/SideDrawer';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { apiClient } from '@/lib/api-client';

interface ExpertiseDrawerProps {
  isOpen: boolean;
  onClose: () => void;
  expertise: {
    id: string;
    name: string;
    skill_level: string;
    craft_taxonomy_name?: string;
    craft_taxonomy_id?: string;
    craft_taxonomy_slug?: string;
    reputation?: {
      average_rating: number;
      review_count: number;
    };
    related_services?: Array<{
      id: string;
      name: string;
      provider_name: string;
    }>;
  };
}

const skillLevels = [
  { value: 'beginner', label: 'Beginner' },
  { value: 'intermediate', label: 'Intermediate' },
  { value: 'advanced', label: 'Advanced' },
  { value: 'expert', label: 'Expert' },
];

export default function ExpertiseDrawer({
  isOpen,
  onClose,
  expertise,
}: ExpertiseDrawerProps) {
  const [isEditing, setIsEditing] = useState(false);
  const [editForm, setEditForm] = useState({
    name: '',
    skill_level: '',
    craft_taxonomy_id: '',
  });
  const [isCustom, setIsCustom] = useState(false);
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

  if (!expertise) {
    return null;
  }

  const handleEdit = () => {
    setEditForm({
      name: expertise.name,
      skill_level: expertise.skill_level,
      craft_taxonomy_id: expertise.craft_taxonomy_id || '',
    });
    setIsCustom(!expertise.craft_taxonomy_id);
    setIsEditing(true);
  };

  const handleSaveEdit = async () => {
    setIsSubmitting(true);
    try {
      const payload: any = {
        name: editForm.name,
        skill_level: editForm.skill_level,
      };
      if (!isCustom && editForm.craft_taxonomy_id) {
        payload.craft_taxonomy_id = editForm.craft_taxonomy_id;
      }
      await apiClient.put(`/v1/specialist-portal/craft/expertise/${expertise.id}`, payload);
      queryClient.invalidateQueries({ queryKey: ['specialist-craft'] });
      setIsEditing(false);
      onClose();
    } catch (e) {
      console.error('Failed to update expertise', e);
    } finally {
      setIsSubmitting(false);
    }
  };

  const handleDelete = async () => {
    if (!confirm('Are you sure you want to remove this expertise?')) return;
    
    try {
      await apiClient.delete(`/v1/specialist-portal/craft/expertise/${expertise.id}`);
      queryClient.invalidateQueries({ queryKey: ['specialist-craft'] });
      onClose();
    } catch (e) {
      console.error('Failed to delete expertise', e);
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
            {/* Expertise Header - Spatial Card */}
            <motion.div 
              whileHover={{ scale: 1.02, y: -2 }}
              className="flex items-center gap-4 p-4 bg-panel-2 border border-edge backdrop-blur-xl rounded-2xl shadow-lg"
            >
              <div className="w-14 h-14 rounded-full bg-brand/15 border border-brand/25 flex items-center justify-center">
                <Award className="w-7 h-7 text-brand-ink" />
              </div>
              <div>
                <h3 className="text-xl font-bold text-ink">{expertise.name}</h3>
                {expertise.craft_taxonomy_name && (
                  <p className="text-sm text-brand-ink">{expertise.craft_taxonomy_name}</p>
                )}
              </div>
            </motion.div>

            {/* Skill Level - Spatial Pill */}
            <div>
              <h4 className="text-sm font-medium text-ink-soft mb-3">Your Level</h4>
              <motion.div 
                whileHover={{ scale: 1.05 }}
                className={`inline-flex px-5 py-2.5 rounded-full text-sm font-medium backdrop-blur-xl border ${
                  expertise.skill_level === 'expert' ? 'bg-brand/20 border-brand/30 text-brand-ink' :
                  expertise.skill_level === 'advanced' ? 'bg-purple-500/20 border-purple-500/30 text-purple-400' :
                  expertise.skill_level === 'intermediate' ? 'bg-blue-500/20 border-blue-500/30 text-blue-400' :
                  'bg-ok/20 border-ok/30 text-ok'
                }`}>
                {expertise.skill_level ? expertise.skill_level.charAt(0).toUpperCase() + expertise.skill_level.slice(1) : 'Unknown'}
              </motion.div>
            </div>

            {/* Customer Evidence (Reputation) */}
            {expertise.reputation && expertise.reputation.review_count > 0 && (
              <>
                <div className="border-t border-edge-soft" />
                <div>
                  <h4 className="text-sm font-medium text-ink-soft mb-3">Customer Evidence</h4>
                  <div className="flex items-center gap-3">
                    <div className="flex items-center gap-1">
                      <Star className="w-4 h-4 text-accent-gold fill-accent-gold" />
                      <span className="font-semibold text-ink">
                        {expertise.reputation.average_rating.toFixed(1)}
                      </span>
                    </div>
                    <span className="text-ink-mute">
                      · {expertise.reputation.review_count} reviews
                    </span>
                  </div>
                </div>
              </>
            )}

            {/* Related Services - Spatial Cards */}
            {expertise.related_services && expertise.related_services.length > 0 && (
              <>
                <div className="border-t border-edge" />
                <div>
                  <h4 className="text-sm font-medium text-ink-soft mb-3">Related Services</h4>
                  <div className="space-y-2">
                    {expertise.related_services.map((service, index: any) => (
                      <motion.div 
                        key={service.id}
                        initial={{ opacity: 0, x: -10 }}
                        animate={{ opacity: 1, x: 0 }}
                        transition={{ delay: index * 0.1 }}
                        whileHover={{ scale: 1.02, x: 4 }}
                        className="bg-panel-2 border border-edge backdrop-blur-xl rounded-xl p-4 cursor-pointer"
                      >
                        <p className="font-medium text-ink text-sm">{service.name}</p>
                        <p className="text-xs text-ink-mute">{service.provider_name}</p>
                      </motion.div>
                    ))}
                  </div>
                </div>
              </>
            )}

            {/* Actions - Spatial Buttons */}
            <div className="space-y-3 pt-4 border-t border-edge">
              <motion.button
                whileHover={{ scale: 1.02, y: -2 }}
                whileTap={{ scale: 0.98 }}
                onClick={handleEdit}
                className="w-full flex items-center justify-center gap-2 px-4 py-3.5 rounded-xl bg-panel-2 border border-edge backdrop-blur-xl hover:border-brand/50 hover:text-brand-ink transition-all text-ink shadow-lg cursor-pointer"
              >
                <Edit className="w-4 h-4" />
                Edit Expertise
              </motion.button>
              <motion.button
                whileHover={{ scale: 1.02, y: -2 }}
                whileTap={{ scale: 0.98 }}
                onClick={handleDelete}
                className="w-full flex items-center justify-center gap-2 px-4 py-3.5 rounded-xl bg-panel-2 border border-edge backdrop-blur-xl hover:border-bad/50 hover:text-bad transition-all text-ink shadow-lg cursor-pointer"
              >
                <Trash2 className="w-4 h-4" />
                Remove Expertise
              </motion.button>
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
              <h2 className="text-lg font-bold text-ink">Edit Expertise</h2>
              <button onClick={() => setIsEditing(false)} className="text-ink-soft hover:text-ink cursor-pointer">
                <X className="w-5 h-5" />
              </button>
            </div>

            <motion.div
              initial={{ opacity: 0, y: 10 }}
              animate={{ opacity: 1, y: 0 }}
              transition={{ delay: 0.1 }}
            >
              <label className="block text-sm font-medium text-ink-soft mb-2">Expertise Name</label>
              {!isCustom ? (
                <motion.button
                  whileHover={{ scale: 1.02, y: -2 }}
                  whileTap={{ scale: 0.98 }}
                  onClick={() => setIsCustom(true)}
                  className="w-full p-3 bg-panel-2 border border-edge backdrop-blur-xl rounded-xl text-left text-ink-soft hover:border-brand/50 hover:text-ink transition-all cursor-pointer"
                >
                  + Create custom expertise
                </motion.button>
              ) : (
                <motion.input
                  whileFocus={{ scale: 1.01 }}
                  type="text"
                  value={editForm.name}
                  onChange={(e) => setEditForm({ ...editForm, name: e.target.value })}
                  placeholder="e.g. Bohemian Knotless Braiding"
                  className="w-full bg-panel-2 border border-edge backdrop-blur-xl rounded-xl px-4 py-3 text-ink focus:outline-none focus:border-brand/50 transition-all placeholder:text-ink-mute"
                />
              )}
            </motion.div>

            {!isCustom && (
              <motion.div
                initial={{ opacity: 0, y: 10 }}
                animate={{ opacity: 1, y: 0 }}
                transition={{ delay: 0.2 }}
              >
                <label className="block text-sm font-medium text-ink-soft mb-2">Select from Craft Taxonomy</label>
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
                      : '+ Select from craft taxonomy'
                    }
                  </motion.button>
                ) : (
                  <div className="space-y-3">
                    <motion.input
                      whileFocus={{ scale: 1.01 }}
                      type="text"
                      value={taxonomySearch}
                      onChange={(e) => setTaxonomySearch(e.target.value)}
                      placeholder="Search expertise..."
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
                            setEditForm({ ...editForm, craft_taxonomy_id: item.id, name: item.name });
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
            )}

            <motion.div
              initial={{ opacity: 0, y: 10 }}
              animate={{ opacity: 1, y: 0 }}
              transition={{ delay: 0.3 }}
            >
              <label className="block text-sm font-medium text-ink-soft mb-2">Skill Level</label>
              <div className="grid grid-cols-2 gap-2">
                {skillLevels.map((level, index: any) => (
                  <motion.button
                    key={level.value}
                    initial={{ opacity: 0, scale: 0.9 }}
                    animate={{ opacity: 1, scale: 1 }}
                    transition={{ delay: 0.3 + index * 0.05 }}
                    whileHover={{ scale: 1.05, y: -2 }}
                    whileTap={{ scale: 0.95 }}
                    onClick={() => setEditForm({ ...editForm, skill_level: level.value })}
                    className={`px-4 py-2.5 rounded-xl text-sm font-medium transition-all backdrop-blur-xl border cursor-pointer ${
                      editForm.skill_level === level.value
                        ? 'bg-brand border-brand text-on-brand shadow-lg shadow-brand/20'
                        : 'bg-panel-2 border-edge text-ink-soft hover:border-brand/30 hover:text-ink'
                    }`}
                  >
                    {level.label}
                  </motion.button>
                ))}
              </div>
            </motion.div>

            <motion.button
              initial={{ opacity: 0, y: 10 }}
              animate={{ opacity: 1, y: 0 }}
              transition={{ delay: 0.4 }}
              whileHover={{ scale: 1.02, y: -2 }}
              whileTap={{ scale: 0.98 }}
              onClick={handleSaveEdit}
              disabled={isSubmitting || !editForm.name.trim()}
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
