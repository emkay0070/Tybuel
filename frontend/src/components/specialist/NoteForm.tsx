'use client';

import { motion } from 'framer-motion';
import { MessageSquare, Save, X, Tag, Eye, EyeOff, Star } from 'lucide-react';
import { useState } from 'react';
import { apiClient } from '@/lib/api-client';

interface Customer {
  id: string;
  name: string;
  email: string;
  phone: string;
}

interface NoteFormProps {
  customer: Customer;
  providerId: string;
  specialistId: string;
  bookingId?: string;
  onCancel: () => void;
  onSuccess: () => void;
}

export default function NoteForm({ customer, providerId, specialistId, bookingId, onCancel, onSuccess }: NoteFormProps) {
  const [isSubmitting, setIsSubmitting] = useState(false);
  const [formData, setFormData] = useState({
    note: '',
    note_type: 'general',
    tags: [] as string[],
    is_private: false,
    is_important: false,
    customer_visible: true,
  });

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    setIsSubmitting(true);

    try {
      await apiClient.post('/v1/notes', {
        customer_id: customer.id,
        specialist_id: specialistId,
        provider_id: providerId,
        booking_id: bookingId,
        ...formData,
      });

      onSuccess();
    } catch (error) {
      console.error('Error creating note:', error);
      alert('Failed to create note. Please try again.');
    } finally {
      setIsSubmitting(false);
    }
  };

  const handleTagToggle = (tag: string) => {
    setFormData(prev => ({
      ...prev,
      tags: prev.tags.includes(tag)
        ? prev.tags.filter(t => t !== tag)
        : [...prev.tags, tag],
    }));
  };

  const availableTags = ['preference', 'allergy', 'style', 'behavior', 'payment', 'feedback'];

  return (
    <motion.div
      initial={{ opacity: 0, y: 20 }}
      animate={{ opacity: 1, y: 0 }}
      className="bg-panel border border-edge-soft rounded-2xl p-6"
    >
      <div className="flex items-center justify-between mb-6">
        <div>
          <h2 className="text-xl font-bold text-ink flex items-center gap-2">
            <MessageSquare className="w-5 h-5 text-brand-ink" />
            Specialist Note
          </h2>
          <p className="text-sm text-ink-soft mt-1">
            For: {customer.name}
          </p>
        </div>
        <button
          onClick={onCancel}
          className="p-2 rounded-lg hover:bg-panel-2 text-ink-soft transition-colors cursor-pointer"
        >
          <X className="w-5 h-5" />
        </button>
      </div>

      <form onSubmit={handleSubmit} className="space-y-6">
        {/* Note Content */}
        <div>
          <label className="block text-sm font-medium text-ink-soft mb-2">
            Note
          </label>
          <textarea
            value={formData.note}
            onChange={(e) => setFormData({ ...formData, note: e.target.value })}
            className="w-full px-4 py-3 bg-panel-2 border border-edge-soft rounded-xl text-ink placeholder:text-ink-mute focus:outline-none focus:border-brand/50 resize-none"
            rows={5}
            placeholder="Write your note here..."
            required
          />
        </div>

        {/* Note Type */}
        <div>
          <label className="block text-sm font-medium text-ink-soft mb-2">
            Note Type
          </label>
          <select
            value={formData.note_type}
            onChange={(e) => setFormData({ ...formData, note_type: e.target.value })}
            className="w-full px-4 py-3 bg-panel-2 border border-edge-soft rounded-xl text-ink focus:outline-none focus:border-brand/50"
          >
            <option value="general">General</option>
            <option value="preference">Preference</option>
            <option value="observation">Observation</option>
            <option value="recommendation">Recommendation</option>
          </select>
        </div>

        {/* Tags */}
        <div>
          <label className="block text-sm font-medium text-ink-soft mb-2">
            Tags
          </label>
          <div className="flex flex-wrap gap-2">
            {availableTags.map((tag) => (
              <button
                key={tag}
                type="button"
                onClick={() => handleTagToggle(tag)}
                className={`px-4 py-2 rounded-lg border transition-colors cursor-pointer ${
                  formData.tags.includes(tag)
                    ? 'border-brand bg-brand/20 text-brand-ink'
                    : 'border-edge-soft bg-panel-2 text-ink-soft hover:border-brand/50'
                }`}
              >
                <Tag className="w-4 h-4 inline mr-1" />
                {tag}
              </button>
            ))}
          </div>
        </div>

        {/* Visibility Options */}
        <div className="space-y-4 pt-4 border-t border-edge">
          <h3 className="text-sm font-medium text-ink-soft">Visibility Options</h3>
          
          <div className="space-y-3">
            <label className="flex items-center gap-3 cursor-pointer">
              <input
                type="checkbox"
                checked={formData.is_private}
                onChange={(e) => setFormData({ ...formData, is_private: e.target.checked })}
                className="w-5 h-5 rounded border-edge text-brand-ink focus:ring-brand accent-brand"
              />
              <div className="flex-1">
                <div className="flex items-center gap-2">
                  <EyeOff className="w-4 h-4 text-ink-soft" />
                  <span className="text-ink font-medium">Private Note</span>
                </div>
                <p className="text-xs text-ink-soft mt-1">Only visible to you</p>
              </div>
            </label>

            <label className="flex items-center gap-3 cursor-pointer">
              <input
                type="checkbox"
                checked={formData.is_important}
                onChange={(e) => setFormData({ ...formData, is_important: e.target.checked })}
                className="w-5 h-5 rounded border-edge text-brand-ink focus:ring-brand accent-brand"
              />
              <div className="flex-1">
                <div className="flex items-center gap-2">
                  <Star className="w-4 h-4 text-brand-ink" />
                  <span className="text-ink font-medium">Important</span>
                </div>
                <p className="text-xs text-ink-soft mt-1">Highlight this note</p>
              </div>
            </label>

            <label className="flex items-center gap-3 cursor-pointer">
              <input
                type="checkbox"
                checked={formData.customer_visible}
                onChange={(e) => setFormData({ ...formData, customer_visible: e.target.checked })}
                className="w-5 h-5 rounded border-edge text-brand-ink focus:ring-brand accent-brand"
              />
              <div className="flex-1">
                <div className="flex items-center gap-2">
                  <Eye className="w-4 h-4 text-ink-soft" />
                  <span className="text-ink font-medium">Customer Visible</span>
                </div>
                <p className="text-xs text-ink-soft mt-1">Customer can see this note</p>
              </div>
            </label>
          </div>
        </div>

        {/* Actions */}
        <div className="flex gap-3 pt-4">
          <button
            type="button"
            onClick={onCancel}
            className="flex-1 px-4 py-3 rounded-xl bg-panel-2 border border-edge text-ink font-medium hover:bg-panel-2/80 transition-colors cursor-pointer"
          >
            Cancel
          </button>
          <button
            type="submit"
            disabled={isSubmitting}
            className="flex-1 px-4 py-3 rounded-xl bg-gradient-to-r from-brand to-brand-2 text-on-brand font-medium hover:opacity-90 transition-opacity disabled:opacity-50 disabled:cursor-not-allowed flex items-center justify-center gap-2 cursor-pointer"
          >
            <Save className="w-5 h-5" />
            {isSubmitting ? 'Saving...' : 'Save Note'}
          </button>
        </div>
      </form>
    </motion.div>
  );
}
