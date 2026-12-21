'use client';

import { useState } from 'react';
import {
  AlertCircle,
  Building2,
  Check,
  Edit2,
  Loader2,
  Plus,
  Save,
  Shield,
  Smartphone,
  X,
} from 'lucide-react';
import type { AdminPaymentMethod } from './types';

interface PaymentMethodsManagerProps {
  methods: AdminPaymentMethod[];
  canManage: boolean;
  isSaving: boolean;
  error: string | null;
  onCreateMethod: (payload: Record<string, unknown>, onDone: () => void) => void;
  onUpdateMethod: (id: string, payload: Record<string, unknown>, onDone: () => void) => void;
}

const CATEGORY_OPTIONS = [
  { value: 'mtn_momo', label: 'MTN Mobile Money' },
  { value: 'airtel_money', label: 'Airtel Money' },
  { value: 'bank_deposit', label: 'Bank Deposit' },
  { value: 'other_manual', label: 'Other Authorized Manual Method' },
];

export function PaymentMethodsManager({
  methods,
  canManage,
  isSaving,
  error,
  onCreateMethod,
  onUpdateMethod,
}: PaymentMethodsManagerProps) {
  const [showCreate, setShowCreate] = useState(false);
  const [createForm, setCreateForm] = useState({
    name: '',
    type: '',
    method_category: 'mtn_momo',
    currency: 'UGX',
    recipient_name: '',
    destination: '',
    instructions: '',
    description: '',
    sort_order: 1,
    is_active: false,
  });

  const [editingId, setEditingId] = useState<string | null>(null);
  const [editForm, setEditForm] = useState<{
    name: string;
    method_category: string;
    currency: string;
    recipient_name: string;
    destination: string;
    instructions: string;
    sort_order: number;
    is_active: boolean;
  } | null>(null);

  const startEdit = (method: AdminPaymentMethod) => {
    setEditingId(method.id);
    setEditForm({
      name: method.name,
      method_category: method.method_category ?? 'other_manual',
      currency: method.currency ?? 'UGX',
      recipient_name: method.recipient_name ?? '',
      destination: method.destination ?? '',
      instructions: method.instructions ?? '',
      sort_order: method.sort_order ?? 0,
      is_active: method.is_active,
    });
  };

  const handleCreateSubmit = (e: React.FormEvent) => {
    e.preventDefault();
    onCreateMethod(
      {
        name: createForm.name.trim(),
        type: createForm.type.trim(),
        method_category: createForm.method_category,
        verification_mode: 'manual',
        currency: createForm.currency,
        recipient_name: createForm.recipient_name.trim() || null,
        destination: createForm.destination.trim() || null,
        instructions: createForm.instructions.trim() || null,
        description: createForm.description.trim() || null,
        sort_order: Number(createForm.sort_order) || 0,
        is_active: createForm.is_active,
      },
      () => {
        setShowCreate(false);
        setCreateForm({
          name: '',
          type: '',
          method_category: 'mtn_momo',
          currency: 'UGX',
          recipient_name: '',
          destination: '',
          instructions: '',
          description: '',
          sort_order: 1,
          is_active: false,
        });
      },
    );
  };

  return (
    <div className="space-y-6">
      <div className="flex flex-wrap items-center justify-between gap-4">
        <div>
          <h2 className="text-lg font-bold text-ink">TYBUEL Subscription Collection Accounts</h2>
          <p className="text-xs text-ink-soft mt-0.5">
            Configure platform manual deposit channels for Organization and Specialist subscriptions. Earlier payment destination snapshots remain preserved on edit or disable.
          </p>
        </div>

        {canManage && (
          <button
            type="button"
            onClick={() => setShowCreate((prev) => !prev)}
            className="inline-flex items-center gap-2 px-4 py-2 rounded-xl bg-gradient-to-r from-brand to-brand-2 text-on-brand text-xs font-semibold hover:opacity-90 transition-opacity cursor-pointer"
          >
            <Plus className="w-4 h-4" />
            <span>Add Manual Method</span>
          </button>
        )}
      </div>

      {error && (
        <div className="rounded-xl border border-rose-500/30 bg-rose-500/10 p-3.5 text-xs text-rose-300 flex items-start gap-2">
          <AlertCircle className="w-4 h-4 shrink-0 mt-0.5 text-rose-400" />
          <span>{error}</span>
        </div>
      )}

      {showCreate && canManage && (
        <form
          onSubmit={handleCreateSubmit}
          className="bg-panel border border-brand/30 rounded-2xl p-5 space-y-4"
        >
          <div className="flex items-center justify-between">
            <h3 className="text-sm font-bold text-ink">New Manual Deposit Channel</h3>
            <button
              type="button"
              onClick={() => setShowCreate(false)}
              className="p-1 text-ink-soft hover:text-ink cursor-pointer"
            >
              <X className="w-4 h-4" />
            </button>
          </div>

          <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4 text-xs">
            <div className="space-y-1">
              <label className="block text-ink-soft font-medium">Display Name *</label>
              <input
                type="text"
                required
                value={createForm.name}
                onChange={(e) => setCreateForm({ ...createForm, name: e.target.value })}
                placeholder="e.g. MTN Mobile Money"
                className="w-full px-3 py-2 rounded-xl bg-panel-2 border border-edge text-ink"
              />
            </div>

            <div className="space-y-1">
              <label className="block text-ink-soft font-medium">Unique Type Key *</label>
              <input
                type="text"
                required
                value={createForm.type}
                onChange={(e) => setCreateForm({ ...createForm, type: e.target.value })}
                placeholder="e.g. mtn_momo_ug"
                className="w-full px-3 py-2 rounded-xl bg-panel-2 border border-edge text-ink font-mono"
              />
            </div>

            <div className="space-y-1">
              <label className="block text-ink-soft font-medium">Method Category *</label>
              <select
                value={createForm.method_category}
                onChange={(e) => setCreateForm({ ...createForm, method_category: e.target.value })}
                className="w-full px-3 py-2 rounded-xl bg-panel-2 border border-edge text-ink"
              >
                {CATEGORY_OPTIONS.map((opt) => (
                  <option key={opt.value} value={opt.value}>
                    {opt.label}
                  </option>
                ))}
              </select>
            </div>

            <div className="space-y-1">
              <label className="block text-ink-soft font-medium">Recipient / Account Name</label>
              <input
                type="text"
                value={createForm.recipient_name}
                onChange={(e) => setCreateForm({ ...createForm, recipient_name: e.target.value })}
                placeholder="Configured account name"
                className="w-full px-3 py-2 rounded-xl bg-panel-2 border border-edge text-ink"
              />
            </div>

            <div className="space-y-1">
              <label className="block text-ink-soft font-medium">Payment Destination</label>
              <input
                type="text"
                value={createForm.destination}
                onChange={(e) => setCreateForm({ ...createForm, destination: e.target.value })}
                placeholder="Merchant code, phone, or account #"
                className="w-full px-3 py-2 rounded-xl bg-panel-2 border border-edge text-ink font-mono"
              />
            </div>

            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-1">
                <label className="block text-ink-soft font-medium">Currency</label>
                <select
                  value={createForm.currency}
                  onChange={(e) => setCreateForm({ ...createForm, currency: e.target.value })}
                  className="w-full px-3 py-2 rounded-xl bg-panel-2 border border-edge text-ink"
                >
                  <option value="UGX">UGX</option>
                </select>
              </div>
              <div className="space-y-1">
                <label className="block text-ink-soft font-medium">Sort Order</label>
                <input
                  type="number"
                  min={0}
                  value={createForm.sort_order}
                  onChange={(e) =>
                    setCreateForm({ ...createForm, sort_order: Number(e.target.value) })
                  }
                  className="w-full px-3 py-2 rounded-xl bg-panel-2 border border-edge text-ink"
                />
              </div>
            </div>
          </div>

          <div className="space-y-1 text-xs">
            <label className="block text-ink-soft font-medium">Payment Instructions</label>
            <textarea
              rows={2}
              value={createForm.instructions}
              onChange={(e) => setCreateForm({ ...createForm, instructions: e.target.value })}
              placeholder="Clear step-by-step instructions shown to customers at checkout."
              className="w-full px-3 py-2 rounded-xl bg-panel-2 border border-edge text-ink"
            />
          </div>

          <div className="flex flex-wrap items-center justify-between gap-4 pt-1">
            <label className="inline-flex items-center gap-2 text-xs text-ink cursor-pointer">
              <input
                type="checkbox"
                checked={createForm.is_active}
                onChange={(e) => setCreateForm({ ...createForm, is_active: e.target.checked })}
                className="rounded border-edge"
              />
              <span>Enable immediately (requires Recipient Name &amp; Destination)</span>
            </label>

            <button
              type="submit"
              disabled={isSaving}
              className="inline-flex items-center gap-2 px-4 py-2 rounded-xl bg-brand text-on-brand text-xs font-semibold hover:opacity-90 disabled:opacity-50 cursor-pointer"
            >
              {isSaving && <Loader2 className="w-3.5 h-3.5 animate-spin" />}
              <span>Create Channel</span>
            </button>
          </div>
        </form>
      )}

      {methods.length === 0 ? (
        <div className="bg-panel border border-edge rounded-2xl p-8 text-center text-sm text-ink-soft">
          No platform payment methods configured yet.
        </div>
      ) : (
        <div className="space-y-4">
          {methods.map((method) => {
            const isEditing = editingId === method.id && editForm !== null;
            const isBank = method.method_category === 'bank_deposit';

            return (
              <div
                key={method.id}
                className="bg-panel border border-edge rounded-2xl p-5 space-y-4"
              >
                <div className="flex flex-wrap items-start justify-between gap-4">
                  <div className="flex items-start gap-3.5">
                    <div className="w-10 h-10 rounded-xl bg-brand/15 flex items-center justify-center text-brand-ink shrink-0">
                      {isBank ? <Building2 className="w-5 h-5" /> : <Smartphone className="w-5 h-5" />}
                    </div>
                    <div>
                      <div className="flex flex-wrap items-center gap-2">
                        <h3 className="text-base font-bold text-ink">{method.name}</h3>
                        <span className="px-2 py-0.5 rounded-full text-[11px] font-mono bg-panel-2 border border-edge text-ink-soft">
                          {method.type}
                        </span>
                        <span className="px-2 py-0.5 rounded-full text-[11px] bg-panel-2 border border-edge text-ink-soft">
                          {method.currency ?? 'UGX'}
                        </span>
                        {method.is_active ? (
                          <span className="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-[11px] font-semibold bg-emerald-500/10 text-emerald-400 border border-emerald-500/25">
                            <Check className="w-3 h-3" /> Active
                          </span>
                        ) : (
                          <span className="px-2.5 py-0.5 rounded-full text-[11px] font-semibold bg-panel-2 text-ink-mute border border-edge">
                            Disabled
                          </span>
                        )}
                      </div>
                      {!isEditing && (
                        <div className="mt-2 grid grid-cols-1 sm:grid-cols-3 gap-x-6 gap-y-1 text-xs text-ink-soft">
                          <p>
                            Recipient:{' '}
                            <span className="text-ink font-medium">
                              {method.recipient_name || 'Not configured'}
                            </span>
                          </p>
                          <p>
                            Destination:{' '}
                            <span className="text-ink font-mono font-medium">
                              {method.destination || 'Not configured'}
                            </span>
                          </p>
                          <p>
                            Order: <span className="text-ink font-medium">{method.sort_order}</span>
                          </p>
                          {method.instructions && (
                            <p className="sm:col-span-3 text-ink-mute mt-1">
                              Instructions: {method.instructions}
                            </p>
                          )}
                        </div>
                      )}
                    </div>
                  </div>

                  {canManage && !isEditing && (
                    <div className="flex items-center gap-2">
                      <button
                        type="button"
                        disabled={isSaving}
                        onClick={() =>
                          onUpdateMethod(method.id, { is_active: !method.is_active }, () => {})
                        }
                        className="px-3 py-1.5 rounded-lg border border-edge text-xs font-medium text-ink-soft hover:text-ink hover:bg-panel-2 transition-colors cursor-pointer"
                      >
                        {method.is_active ? 'Disable' : 'Enable'}
                      </button>
                      <button
                        type="button"
                        onClick={() => startEdit(method)}
                        className="p-2 rounded-lg bg-brand/15 text-brand-ink hover:bg-brand/25 transition-colors cursor-pointer"
                        title="Edit payment method"
                      >
                        <Edit2 className="w-4 h-4" />
                      </button>
                    </div>
                  )}
                </div>

                {isEditing && editForm && (
                  <div className="rounded-xl border border-edge bg-panel-2/40 p-4 space-y-4">
                    <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3 text-xs">
                      <div className="space-y-1">
                        <label className="block text-ink-soft font-medium">Display Name</label>
                        <input
                          type="text"
                          value={editForm.name}
                          onChange={(e) => setEditForm({ ...editForm, name: e.target.value })}
                          className="w-full px-3 py-2 rounded-lg bg-panel border border-edge text-ink"
                        />
                      </div>
                      <div className="space-y-1">
                        <label className="block text-ink-soft font-medium">Category</label>
                        <select
                          value={editForm.method_category}
                          onChange={(e) =>
                            setEditForm({ ...editForm, method_category: e.target.value })
                          }
                          className="w-full px-3 py-2 rounded-lg bg-panel border border-edge text-ink"
                        >
                          {CATEGORY_OPTIONS.map((opt) => (
                            <option key={opt.value} value={opt.value}>
                              {opt.label}
                            </option>
                          ))}
                        </select>
                      </div>
                      <div className="space-y-1">
                        <label className="block text-ink-soft font-medium">Recipient Name</label>
                        <input
                          type="text"
                          value={editForm.recipient_name}
                          onChange={(e) =>
                            setEditForm({ ...editForm, recipient_name: e.target.value })
                          }
                          className="w-full px-3 py-2 rounded-lg bg-panel border border-edge text-ink"
                        />
                      </div>
                      <div className="space-y-1">
                        <label className="block text-ink-soft font-medium">Destination</label>
                        <input
                          type="text"
                          value={editForm.destination}
                          onChange={(e) =>
                            setEditForm({ ...editForm, destination: e.target.value })
                          }
                          className="w-full px-3 py-2 rounded-lg bg-panel border border-edge text-ink font-mono"
                        />
                      </div>
                      <div className="space-y-1">
                        <label className="block text-ink-soft font-medium">Currency</label>
                        <select
                          value={editForm.currency}
                          onChange={(e) => setEditForm({ ...editForm, currency: e.target.value })}
                          className="w-full px-3 py-2 rounded-lg bg-panel border border-edge text-ink"
                        >
                          <option value="UGX">UGX</option>
                        </select>
                      </div>
                      <div className="space-y-1">
                        <label className="block text-ink-soft font-medium">Sort Order</label>
                        <input
                          type="number"
                          min={0}
                          value={editForm.sort_order}
                          onChange={(e) =>
                            setEditForm({ ...editForm, sort_order: Number(e.target.value) })
                          }
                          className="w-full px-3 py-2 rounded-lg bg-panel border border-edge text-ink"
                        />
                      </div>
                    </div>

                    <div className="space-y-1 text-xs">
                      <label className="block text-ink-soft font-medium">Instructions</label>
                      <textarea
                        rows={2}
                        value={editForm.instructions}
                        onChange={(e) => setEditForm({ ...editForm, instructions: e.target.value })}
                        className="w-full px-3 py-2 rounded-lg bg-panel border border-edge text-ink"
                      />
                    </div>

                    <div className="flex flex-wrap items-center justify-between gap-4">
                      <label className="inline-flex items-center gap-2 text-xs text-ink cursor-pointer">
                        <input
                          type="checkbox"
                          checked={editForm.is_active}
                          onChange={(e) =>
                            setEditForm({ ...editForm, is_active: e.target.checked })
                          }
                          className="rounded border-edge"
                        />
                        <span>Method Enabled</span>
                      </label>

                      <div className="flex items-center gap-2">
                        <button
                          type="button"
                          onClick={() => {
                            setEditingId(null);
                            setEditForm(null);
                          }}
                          className="px-3 py-1.5 rounded-lg border border-edge text-xs text-ink-soft hover:text-ink cursor-pointer"
                        >
                          Cancel
                        </button>
                        <button
                          type="button"
                          disabled={isSaving}
                          onClick={() =>
                            onUpdateMethod(method.id, editForm, () => {
                              setEditingId(null);
                              setEditForm(null);
                            })
                          }
                          className="inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-lg bg-brand text-on-brand text-xs font-semibold hover:opacity-90 disabled:opacity-50 cursor-pointer"
                        >
                          <Save className="w-3.5 h-3.5" />
                          <span>Save Changes</span>
                        </button>
                      </div>
                    </div>
                  </div>
                )}
              </div>
            );
          })}
        </div>
      )}

      <div className="rounded-2xl border border-edge bg-panel-2/30 p-4 flex items-start gap-3 text-xs text-ink-soft">
        <Shield className="w-4 h-4 text-brand-ink shrink-0 mt-0.5" />
        <span>
          Only authorized platform administrators with payment method permissions can configure TYBUEL collection accounts. Disabled methods cannot accept new deposits, while historical payment review remains intact.
        </span>
      </div>
    </div>
  );
}
