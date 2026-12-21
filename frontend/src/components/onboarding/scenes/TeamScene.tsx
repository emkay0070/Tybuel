'use client';

import { useState, useEffect } from 'react';
import { useOnboarding } from '@/contexts/OnboardingContext';
import { apiClient } from '@/lib/api-client';
import { motion, AnimatePresence } from 'framer-motion';
import { Plus, X, User, Phone, Briefcase, Upload, Loader2, ShieldCheck } from 'lucide-react';
import SceneLayout from './SceneLayout';

// The craft options are the canonical professions reference from the database
// (/api/v1/professions) — not a hardcoded list — so the dropdown is DB-driven
// and the selection can be persisted against the specialist on completion.
interface Profession {
  id: string;
  name: string;
  slug?: string;
}

export default function TeamScene() {
  const { staff, setStaff } = useOnboarding();
  const [showForm, setShowForm] = useState(false);
  const [draft, setDraft] = useState({ name: '', professionId: '', phone: '', photo: '', jobTitle: '', assignmentRole: 'SPECIALIST' });
  const [professions, setProfessions] = useState<Profession[]>([]);
  const [loadingProfessions, setLoadingProfessions] = useState(true);

  // Canonical assignment roles offered in the wizard. These are relationship
  // roles on the SpecialistAssignment (server-validated); they are NOT login
  // access roles (ProviderUser.role) and NOT the profession. INVITATIONS ARE
  // OPTIONAL/DEFERRED — nobody is sent an invite from this step.
  const ASSIGNMENT_ROLES = [
    { value: 'MANAGER',            label: 'Manager' },
    { value: 'SENIOR_SPECIALIST',  label: 'Senior specialist' },
    { value: 'SPECIALIST',         label: 'Specialist' },
    { value: 'TRAINEE',            label: 'Trainee' },
  ];

  useEffect(() => {
    let active = true;
    apiClient
      .getProfessions()
      .then((res) => {
        if (!active) return;
        const list: Profession[] = Array.isArray(res) ? res : res?.data ?? [];
        setProfessions(list);
      })
      .catch((err) => console.error('Failed to load professions:', err))
      .finally(() => {
        if (active) setLoadingProfessions(false);
      });
    return () => {
      active = false;
    };
  }, []);

  const addMember = () => {
    const profession = professions.find((p) => p.id === draft.professionId);
    if (draft.name && profession) {
      setStaff([
        ...staff,
        {
          id: Date.now().toString(),
          name: draft.name,
          // Display label for the profile card only (the profession name).
          // The persisted identity is profession_id; authority is
          // assignment_role; job_title is a free-text designation.
          role: profession.name,
          profession_id: profession.id,
          assignment_role: draft.assignmentRole,
          job_title: draft.jobTitle.trim() || undefined,
          phone: draft.phone,
          photo: draft.photo,
        },
      ]);
      setDraft({ name: '', professionId: '', phone: '', photo: '', jobTitle: '', assignmentRole: 'SPECIALIST' });
      setShowForm(false);
    }
  };

  const removeMember = (id: string) => setStaff(staff.filter((m) => m.id !== id));

  const handlePhoto = (e: React.ChangeEvent<HTMLInputElement>) => {
    const file = e.target.files?.[0];
    if (file) {
      const reader = new FileReader();
      reader.onloadend = () => setDraft({ ...draft, photo: reader.result as string });
      reader.readAsDataURL(file);
    }
  };

  const inputClass =
    'w-full px-4 py-3 rounded-xl bg-field border border-field-border hover:border-field-border-hover text-ink placeholder:text-ink-mute text-sm focus:outline-none focus:border-brand focus:ring-2 focus:ring-brand/20 transition-all duration-200 shadow-sm';

  return (
    <SceneLayout nextLabel={staff.length > 0 ? 'Continue' : 'Skip for now'}>
      <div className="text-center mb-8">
        <p className="text-brand-ink text-xs font-semibold tracking-widest uppercase mb-3 font-mono">Your Team</p>
        <h2 className="font-display text-3xl md:text-4xl font-bold text-ink mb-3">
          Who&apos;s on your team?
        </h2>
        <p className="text-ink-soft text-base">
          Don&apos;t worry — you can always invite more people later.
        </p>
      </div>

      {/* Team grid */}
      <div className="grid grid-cols-2 sm:grid-cols-3 gap-3 mb-4">
        <AnimatePresence>
          {staff.map((m) => (
            <motion.div
              key={m.id}
              initial={{ opacity: 0, scale: 0.9 }}
              animate={{ opacity: 1, scale: 1 }}
              exit={{ opacity: 0, scale: 0.9 }}
              className="relative bg-panel border border-edge rounded-2xl p-4 text-center group shadow-sm"
            >
              <button
                type="button"
                onClick={() => removeMember(m.id)}
                className="absolute top-2 right-2 w-6 h-6 rounded-full bg-bad/15 text-bad hover:bg-bad/25 opacity-0 group-hover:opacity-100 transition-all flex items-center justify-center cursor-pointer"
                aria-label={`Remove ${m.name}`}
              >
                <X className="w-3 h-3" />
              </button>
              {m.photo ? (
                <img src={m.photo} alt={m.name} className="w-14 h-14 rounded-xl mx-auto mb-2 object-cover" />
              ) : (
                <div className="w-14 h-14 rounded-xl bg-brand/15 border border-brand/25 mx-auto mb-2 flex items-center justify-center">
                  <User className="w-7 h-7 text-brand-ink" />
                </div>
              )}
              <div className="text-sm font-semibold text-ink truncate">{m.name}</div>
              <div className="text-xs text-ink-soft truncate">{m.role}</div>
              {m.job_title && (
                <div className="text-xs text-ink-mute truncate">{m.job_title}</div>
              )}
            </motion.div>
          ))}
        </AnimatePresence>

        {/* Add card */}
        <button
          type="button"
          onClick={() => setShowForm(true)}
          className="border-2 border-dashed border-field-border rounded-2xl p-4 flex flex-col items-center justify-center gap-2 hover:border-brand hover:bg-panel-2 transition-all duration-300 min-h-[120px] cursor-pointer bg-panel/60"
        >
          <div className="w-10 h-10 rounded-full bg-panel-2 border border-edge flex items-center justify-center">
            <Plus className="w-5 h-5 text-brand-ink" />
          </div>
          <span className="text-xs font-medium text-ink-soft">Add member</span>
        </button>
      </div>

      {/* Add member modal */}
      <AnimatePresence>
        {showForm && (
          <motion.div
            initial={{ opacity: 0 }}
            animate={{ opacity: 1 }}
            exit={{ opacity: 0 }}
            className="fixed inset-0 bg-[var(--overlay)] backdrop-blur-sm z-50 flex items-end sm:items-center justify-center p-4"
          >
            <motion.div
              initial={{ opacity: 0, y: 40 }}
              animate={{ opacity: 1, y: 0 }}
              exit={{ opacity: 0, y: 40 }}
              className="bg-panel border border-edge rounded-3xl p-6 w-full max-w-sm shadow-2xl"
            >
              <div className="flex items-center justify-between mb-5">
                <h3 className="font-display text-lg font-bold text-ink">Add Team Member</h3>
                <button
                  type="button"
                  onClick={() => setShowForm(false)}
                  className="p-2 rounded-xl text-ink-soft hover:text-ink hover:bg-panel-2 transition-all cursor-pointer"
                >
                  <X className="w-4 h-4" />
                </button>
              </div>

              <div className="space-y-3">
                <label className="flex items-center gap-3 cursor-pointer group">
                  <input type="file" accept="image/*" onChange={handlePhoto} className="hidden" />
                  <div className="w-14 h-14 rounded-xl border-2 border-dashed border-field-border group-hover:border-brand transition-colors flex items-center justify-center overflow-hidden flex-shrink-0 bg-field">
                    {draft.photo ? (
                      <img src={draft.photo} alt="preview" className="w-full h-full object-cover" />
                    ) : (
                      <Upload className="w-5 h-5 text-ink-mute" />
                    )}
                  </div>
                  <span className="text-xs text-ink-soft">Add photo (optional)</span>
                </label>

                <div className="relative">
                  <User className="absolute left-3.5 top-1/2 -translate-y-1/2 w-4 h-4 text-ink-mute pointer-events-none" />
                  <input
                    type="text"
                    value={draft.name}
                    onChange={(e) => setDraft({ ...draft, name: e.target.value })}
                    placeholder="Full name"
                    className={`${inputClass} pl-10`}
                  />
                </div>

                <div className="relative">
                  <Briefcase className="absolute left-3.5 top-1/2 -translate-y-1/2 w-4 h-4 text-ink-mute pointer-events-none" />
                  <select
                    value={draft.professionId}
                    onChange={(e) => setDraft({ ...draft, professionId: e.target.value })}
                    disabled={loadingProfessions}
                    className={`${inputClass} pl-10 appearance-none cursor-pointer disabled:opacity-60`}
                  >
                    <option value="" className="bg-panel text-ink">
                      {loadingProfessions ? 'Loading professions…' : 'Select profession…'}
                    </option>
                    {professions.map((p) => (
                      <option key={p.id} value={p.id} className="bg-panel text-ink">{p.name}</option>
                    ))}
                  </select>
                  {loadingProfessions && (
                    <Loader2 className="absolute right-3.5 top-1/2 -translate-y-1/2 w-4 h-4 text-ink-mute animate-spin pointer-events-none" />
                  )}
                </div>

                <div className="relative">
                  <Briefcase className="absolute left-3.5 top-1/2 -translate-y-1/2 w-4 h-4 text-ink-mute pointer-events-none" />
                  <input
                    type="text"
                    value={draft.jobTitle}
                    onChange={(e) => setDraft({ ...draft, jobTitle: e.target.value })}
                    placeholder="Job title (e.g. Senior Stylist) — optional"
                    className={`${inputClass} pl-10`}
                  />
                </div>

                <div className="relative">
                  <ShieldCheck className="absolute left-3.5 top-1/2 -translate-y-1/2 w-4 h-4 text-ink-mute pointer-events-none" />
                  <select
                    value={draft.assignmentRole}
                    onChange={(e) => setDraft({ ...draft, assignmentRole: e.target.value })}
                    className={`${inputClass} pl-10 appearance-none cursor-pointer`}
                  >
                    {ASSIGNMENT_ROLES.map((r) => (
                      <option key={r.value} value={r.value} className="bg-panel text-ink">{r.label}</option>
                    ))}
                  </select>
                </div>

                <div className="relative">
                  <Phone className="absolute left-3.5 top-1/2 -translate-y-1/2 w-4 h-4 text-ink-mute pointer-events-none" />
                  <input
                    type="tel"
                    value={draft.phone}
                    onChange={(e) => setDraft({ ...draft, phone: e.target.value })}
                    placeholder="Phone (optional)"
                    className={`${inputClass} pl-10`}
                  />
                </div>

                <p className="text-ink-mute text-xs leading-relaxed">
                  Profession is their craft, the role is their responsibility in your{' '}
                  {`business`}, and the job title is your own wording. Invitations are
                  optional — you can invite them later.
                </p>
              </div>

              <button
                type="button"
                onClick={addMember}
                disabled={!draft.name || !draft.professionId}
                className="w-full mt-5 py-3 rounded-2xl bg-brand-gradient text-on-brand font-semibold text-sm hover:brightness-110 transition-all disabled:opacity-40 disabled:cursor-not-allowed cursor-pointer shadow-lg shadow-brand/20"
              >
                Add to Team
              </button>
            </motion.div>
          </motion.div>
        )}
      </AnimatePresence>
    </SceneLayout>
  );
}
