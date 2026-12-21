'use client';

import { use, useState, useEffect } from 'react';
import { useRouter } from 'next/navigation';
import { ArrowRight, Sparkles, XCircle, CheckCircle, Briefcase, MapPin } from 'lucide-react';
import { apiClient } from '@/lib/api-client';
import { motion } from 'framer-motion';
import TybuelLogo, { TybuelMark } from '@/components/ui/TybuelLogo';
import { ThemeToggleButton } from '@/components/ui/ThemeToggleButton';

interface InvitationData {
  salon_name: string;
  role: string;
  location?: string;
  email: string;
  invited_by?: string;
}

export default function SpecialistInvitePage({ params }: { params: Promise<{ token: string }> }) {
  const { token } = use(params);
  const [invitation, setInvitation] = useState<InvitationData | null>(null);
  const [email, setEmail] = useState('');
  const [name, setName] = useState('');
  const [password, setPassword] = useState('');
  const [error, setError] = useState('');
  const [loading, setLoading] = useState(true);
  const [submitting, setSubmitting] = useState(false);
  const [showRegistration, setShowRegistration] = useState(false);
  const [showSuccess, setShowSuccess] = useState(false);
  const router = useRouter();

  useEffect(() => {
    const fetchInvite = async () => {
      try {
        const data = await apiClient.getInvitation(token);
        setInvitation(data);
        if (data.email) setEmail(data.email);
        setLoading(false);
      } catch {
        setError('Invalid or expired invitation link.');
        setLoading(false);
      }
    };
    fetchInvite();
  }, [token]);

  const handleAccept = () => setShowRegistration(true);
  const handleDecline = () => router.push('/');

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    setError('');
    setSubmitting(true);

    try {
      await apiClient.acceptInvitation(token, { name, email, password });
      setShowSuccess(true);
    } catch (err: unknown) {
      const apiErr = err as { response?: { data?: { message?: string } } };
      setError(apiErr?.response?.data?.message || 'Failed to create account');
      setSubmitting(false);
    }
  };

  const handleContinue = () => router.push('/specialist-portal/login');

  if (loading) {
    return (
      <div className="min-h-screen flex items-center justify-center bg-canvas">
        <div className="w-10 h-10 border-4 border-brand/25 border-t-brand rounded-full animate-spin" />
      </div>
    );
  }

  if (error && !invitation) {
    return (
      <div className="min-h-screen flex items-center justify-center bg-canvas p-6 relative">
        <div className="absolute top-6 right-6"><ThemeToggleButton size="sm" /></div>
        <div className="bg-panel border border-edge rounded-2xl p-8 max-w-md w-full text-center shadow-xl">
          <XCircle className="w-12 h-12 text-bad mx-auto mb-4" />
          <p className="text-bad font-medium mb-2">This invitation is no longer available</p>
          <p className="text-ink-soft text-sm mb-6">It may have expired, been accepted, or been cancelled.</p>
          <button
            onClick={() => router.push('/')}
            className="text-brand-ink hover:underline transition-colors text-sm font-semibold cursor-pointer"
          >
            Go to TYBUEL
          </button>
        </div>
      </div>
    );
  }

  if (showSuccess) {
    return (
      <div className="min-h-screen flex items-center justify-center bg-canvas p-6 relative">
        <div className="absolute top-6 right-6"><ThemeToggleButton size="sm" /></div>
        <motion.div
          initial={{ opacity: 0, scale: 0.95 }}
          animate={{ opacity: 1, scale: 1 }}
          transition={{ duration: 0.3 }}
          className="bg-panel border border-edge rounded-2xl p-8 max-w-md w-full text-center shadow-xl"
        >
          <div className="flex justify-center mb-6">
            <TybuelMark size={52} variant="badge" />
          </div>
          <h2 className="font-display text-2xl font-bold text-ink mb-2">You&apos;re in.</h2>
          <p className="text-ink-soft text-sm mb-3">
            Welcome to <span className="text-brand-ink font-semibold">{invitation?.salon_name}</span>.
          </p>
          <p className="text-ink-soft text-sm mb-6">
            Your specialist account is ready and you&apos;ve joined the team on TYBUEL.
          </p>
          <button
            onClick={handleContinue}
            className="w-full bg-brand-gradient text-on-brand font-semibold rounded-xl px-4 py-3.5 hover:brightness-110 transition-all shadow-lg shadow-brand/25 cursor-pointer"
          >
            Continue to Specialist Portal
          </button>
        </motion.div>
      </div>
    );
  }

  const fieldClass =
    'w-full bg-field border border-field-border hover:border-field-border-hover text-ink placeholder:text-ink-mute rounded-xl px-4 py-3 focus:outline-none focus:border-brand focus:ring-2 focus:ring-brand/20 transition-all text-sm shadow-sm';

  if (showRegistration) {
    return (
      <div className="min-h-screen flex overflow-hidden bg-canvas text-ink">
        <div className="hidden lg:flex lg:w-[50%] relative overflow-hidden bg-canvas">
          <div
            className="absolute inset-0 bg-cover bg-center bg-no-repeat opacity-55"
            style={{ backgroundImage: `url('/images/salon-styling.jpg')` }}
          />
          <div className="absolute inset-0 bg-gradient-to-r from-canvas/40 via-[#0F0224]/45 to-canvas/85" />
          <div className="absolute inset-0 bg-gradient-to-t from-canvas/90 via-transparent to-canvas/50" />

          <div className="relative z-10 flex flex-col justify-between p-10 w-full">
            <div className="flex items-center justify-between">
              <TybuelLogo size="md" tone="light" animated />
              <span className="text-ink-soft text-sm font-medium">{invitation?.salon_name}</span>
            </div>

            <div>
              <motion.div
                initial={{ opacity: 0, y: 20 }}
                animate={{ opacity: 1, y: 0 }}
                transition={{ delay: 0.25, duration: 0.7 }}
              >
                <p className="text-brand-orchid text-xs font-semibold tracking-[0.2em] uppercase mb-4 font-mono">
                  Welcome to TYBUEL
                </p>
                <h2 className="font-display text-4xl font-bold text-ink leading-tight mb-6">
                  Let&apos;s get your<br />
                  <span className="bg-gradient-to-r from-brand-lilac via-brand-orchid to-brand-vivid bg-clip-text text-transparent">
                    profile ready
                  </span>
                </h2>
              </motion.div>
            </div>
          </div>
        </div>

        <div className="w-full lg:w-[50%] flex flex-col justify-between relative z-10 p-6 sm:p-10 bg-canvas">
          <div className="flex items-center justify-between">
            <div className="lg:hidden"><TybuelLogo size="sm" /></div>
            <div className="hidden lg:block" />
            <ThemeToggleButton size="sm" />
          </div>

          <div className="max-w-[440px] w-full mx-auto my-auto py-8">
            <div className="mb-8 text-center lg:text-left">
              <div className="flex items-center justify-center lg:justify-start gap-2 mb-2">
                <Sparkles className="w-5 h-5 text-brand-ink" />
                <h1 className="font-display text-2xl sm:text-3xl font-bold text-ink tracking-tight">Create Your Profile</h1>
              </div>
              <p className="text-ink-soft text-sm">
                Complete your specialist profile to access your dedicated workspace and manage your appointments.
              </p>
            </div>

            {error && (
              <div className="mb-6 p-4 bg-bad/10 border border-bad/25 rounded-xl text-bad text-sm">
                {error}
              </div>
            )}

            <form onSubmit={handleSubmit} className="space-y-5">
              <div>
                <label className="block text-xs font-semibold uppercase tracking-wider text-ink-soft font-mono mb-2">Email</label>
                <input
                  type="email"
                  value={email}
                  onChange={(e) => setEmail(e.target.value)}
                  placeholder="jane@example.com"
                  required
                  className={fieldClass}
                />
                {email && (
                  <div className="mt-1.5 text-ok text-xs flex items-center gap-1">
                    <CheckCircle className="w-3.5 h-3.5" />
                    <span>Invitation email verified</span>
                  </div>
                )}
              </div>

              <div>
                <label className="block text-xs font-semibold uppercase tracking-wider text-ink-soft font-mono mb-2">Your name</label>
                <input
                  type="text"
                  value={name}
                  onChange={(e) => setName(e.target.value)}
                  placeholder="Jane Doe"
                  required
                  className={fieldClass}
                />
              </div>

              <div>
                <label className="block text-xs font-semibold uppercase tracking-wider text-ink-soft font-mono mb-2">Create a password</label>
                <input
                  type="password"
                  value={password}
                  onChange={(e) => setPassword(e.target.value)}
                  placeholder="••••••••"
                  required
                  minLength={8}
                  className={fieldClass}
                />
              </div>

              <button
                type="submit"
                disabled={submitting}
                className="w-full bg-brand-gradient text-on-brand font-semibold rounded-xl px-4 py-3.5 hover:brightness-110 transition-all shadow-lg shadow-brand/25 flex justify-center items-center gap-2 mt-4 disabled:opacity-50 disabled:cursor-not-allowed cursor-pointer"
              >
                {submitting ? 'Creating profile...' : 'Create profile & accept invitation'}
                {!submitting && <ArrowRight className="w-4 h-4" />}
              </button>
            </form>
          </div>

          <div className="text-center lg:text-left">
            <p className="text-ink-mute text-xs font-mono">TYBUEL &middot; EOXY STUDIO</p>
          </div>
        </div>
      </div>
    );
  }

  return (
    <div className="min-h-screen flex overflow-hidden bg-canvas text-ink">
      <div className="hidden lg:flex lg:w-1/2 relative overflow-hidden bg-canvas">
        <div
          className="absolute inset-0 bg-cover bg-center bg-no-repeat opacity-55"
          style={{ backgroundImage: `url('/images/salon-styling.jpg')` }}
        />
        <div className="absolute inset-0 bg-gradient-to-r from-canvas/40 via-[#0F0224]/45 to-canvas/90" />
        <div className="absolute inset-0 bg-gradient-to-t from-canvas/90 via-transparent to-canvas/50" />

        <div className="relative z-10 flex flex-col justify-between p-12 w-full">
          <div className="flex items-center justify-between">
            <TybuelLogo size="md" tone="light" animated />
            <span className="text-ink-soft text-base font-semibold tracking-tight">{invitation?.salon_name}</span>
          </div>

          <div>
            <motion.div
              initial={{ opacity: 0, y: 30 }}
              animate={{ opacity: 1, y: 0 }}
              transition={{ delay: 0.25, duration: 0.7 }}
            >
              <p className="text-brand-orchid text-xs font-semibold tracking-[0.28em] uppercase mb-5 font-mono">
                Specialist Invitation
              </p>
              <h2 className="font-display text-4xl xl:text-5xl font-bold text-ink leading-tight mb-5">
                <span className="text-brand-lilac">{invitation?.salon_name}</span> wants you on their team
              </h2>
              <p className="text-ink-soft text-lg max-w-md">
                Build your professional identity and grow your career with {invitation?.salon_name} on TYBUEL.
              </p>
            </motion.div>
          </div>
        </div>
      </div>

      <div className="w-full lg:w-1/2 flex flex-col justify-between relative z-10 p-6 sm:p-8 lg:p-14 bg-canvas">
        <div className="flex items-center justify-between">
          <div className="lg:hidden"><TybuelLogo size="sm" /></div>
          <div className="hidden lg:block" />
          <ThemeToggleButton size="sm" />
        </div>

        <motion.div
          initial={{ opacity: 0, x: 24 }}
          animate={{ opacity: 1, x: 0 }}
          transition={{ duration: 0.55 }}
          className="max-w-xl mx-auto w-full my-auto py-8"
        >
          <div className="lg:hidden text-center mb-8">
            <div className="w-16 h-16 rounded-2xl bg-panel border border-edge flex items-center justify-center shadow-lg mx-auto mb-4">
              <Briefcase className="w-8 h-8 text-brand-ink" />
            </div>
            <h1 className="font-display text-3xl font-bold text-ink mb-2">
              <span className="text-brand-ink">{invitation?.salon_name}</span> wants you on their team
            </h1>
            <p className="text-ink-soft text-base">Specialist invitation</p>
          </div>

          <div className="bg-panel border border-edge rounded-3xl p-7 sm:p-8 mb-8 shadow-lg">
            <div className="grid md:grid-cols-2 gap-6 mb-8">
              <div className="flex items-start gap-4">
                <div className="w-14 h-14 rounded-2xl bg-brand/12 border border-brand/25 flex items-center justify-center flex-shrink-0">
                  <Briefcase className="w-7 h-7 text-brand-ink" />
                </div>
                <div className="flex-1">
                  <p className="text-ink-soft font-medium mb-1 text-xs uppercase font-mono">Your role</p>
                  <p className="text-brand-ink font-display font-bold text-xl capitalize">Specialist</p>
                </div>
              </div>

              {invitation?.location && (
                <div className="flex items-start gap-4">
                  <div className="w-14 h-14 rounded-2xl bg-brand/12 border border-brand/25 flex items-center justify-center flex-shrink-0">
                    <MapPin className="w-7 h-7 text-brand-ink" />
                  </div>
                  <div className="flex-1">
                    <p className="text-ink-soft font-medium mb-1 text-xs uppercase font-mono">Location</p>
                    <p className="text-ink text-lg font-semibold">{invitation.location}</p>
                  </div>
                </div>
              )}
            </div>

            <div className="border-t border-edge-soft pt-6">
              <p className="text-ink-mute text-xs mb-5 uppercase tracking-wider font-mono">Build your professional identity</p>
              <ul className="grid sm:grid-cols-2 gap-3.5 text-sm text-ink-soft">
                <li className="flex items-center gap-2.5">
                  <CheckCircle className="w-5 h-5 text-ok flex-shrink-0" />
                  <span>Manage your craft</span>
                </li>
                <li className="flex items-center gap-2.5">
                  <CheckCircle className="w-5 h-5 text-ok flex-shrink-0" />
                  <span>Grow your career</span>
                </li>
                <li className="flex items-center gap-2.5">
                  <CheckCircle className="w-5 h-5 text-ok flex-shrink-0" />
                  <span>Access your dedicated workspace</span>
                </li>
                <li className="flex items-center gap-2.5">
                  <CheckCircle className="w-5 h-5 text-ok flex-shrink-0" />
                  <span>Manage your appointments</span>
                </li>
              </ul>
            </div>
          </div>

          <div className="flex gap-4">
            <button
              onClick={handleAccept}
              className="flex-1 bg-brand-gradient text-on-brand font-semibold rounded-2xl px-6 py-4 hover:brightness-110 transition-all shadow-lg shadow-brand/25 flex justify-center items-center gap-2.5 text-base cursor-pointer"
            >
              Accept &amp; join
              <ArrowRight className="w-5 h-5" />
            </button>
            <button
              onClick={handleDecline}
              className="flex-1 bg-panel border border-edge text-ink-soft font-semibold rounded-2xl px-6 py-4 hover:bg-panel-2 hover:text-ink transition-all text-base cursor-pointer"
            >
              Decline
            </button>
          </div>

          <div className="mt-8 text-center">
            <p className="text-ink-soft text-sm">
              This invitation was sent to <span className="text-brand-ink font-semibold">{invitation?.email}</span>
            </p>
          </div>
        </motion.div>

        <div className="text-center">
          <p className="text-ink-mute text-xs font-mono">TYBUEL &middot; EOXY STUDIO</p>
        </div>
      </div>
    </div>
  );
}
