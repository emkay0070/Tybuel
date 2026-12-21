'use client';

import { useState } from 'react';
import { useRouter } from 'next/navigation';
import { motion } from 'framer-motion';
import {
  Mail, Lock, ArrowRight, Loader2, ArrowLeft,
  Star, Scissors, Building2, Eye, EyeOff,
} from 'lucide-react';
import { usePortalAuth } from '@/contexts/PortalAuthContext';
import TybuelLogo from '@/components/ui/TybuelLogo';
import { ThemeToggleButton } from '@/components/ui/ThemeToggleButton';

export default function PortalLoginPage() {
  const router = useRouter();
  const { login: portalLogin } = usePortalAuth();

  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [showPassword, setShowPassword] = useState(false);
  const [isLoading, setIsLoading] = useState(false);
  const [error, setError] = useState('');

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    setError('');
    setIsLoading(true);

    try {
      await portalLogin(email, password);
      router.push('/portal/home');
    } catch (err: unknown) {
      const apiErr = err as { response?: { data?: { message?: string } } };
      const msg = apiErr?.response?.data?.message;
      setError(msg || 'Invalid email or password. Please try again.');
    } finally {
      setIsLoading(false);
    }
  };

  return (
    <div className="min-h-screen w-full bg-canvas text-ink flex flex-col md:grid md:grid-cols-12 overflow-x-hidden relative font-sans">
      {/* ── LEFT PANEL ── */}
      <div className="col-span-12 md:col-span-5 lg:col-span-4 flex flex-col justify-between p-6 sm:p-10 z-10 bg-canvas border-r border-edge-soft min-h-screen">
        {/* Header */}
        <div className="flex items-center justify-between">
          <button
            onClick={() => router.push('/')}
            className="flex items-center gap-2 text-xs text-ink-soft hover:text-brand-ink transition-colors duration-200 group cursor-pointer"
          >
            <ArrowLeft className="w-4 h-4 group-hover:-translate-x-1 transition-transform" />
            <span>Back to home</span>
          </button>
          <ThemeToggleButton size="sm" />
        </div>

        <div className="w-full max-w-sm mx-auto my-auto py-10">
          {/* Logo */}
          <div className="flex flex-col gap-1.5 mb-8">
            <TybuelLogo size="md" animated />
            <span className="text-[10px] text-brand-ink uppercase tracking-[0.24em] font-mono font-semibold pl-11">
              Client Portal
            </span>
          </div>

          <motion.div
            initial={{ opacity: 0, x: -12 }}
            animate={{ opacity: 1, x: 0 }}
            transition={{ duration: 0.25 }}
          >
            <h1 className="text-2xl font-bold font-display text-ink mb-1 tracking-tight">Welcome back</h1>
            <p className="text-ink-soft text-sm mb-8">Sign in to book and manage your appointments</p>

            <form onSubmit={handleSubmit} className="space-y-4">
              {/* Email */}
              <div>
                <label className="block text-xs font-semibold text-ink-soft mb-1.5 uppercase tracking-wider font-mono">
                  Email Address
                </label>
                <div className="relative">
                  <Mail className="absolute left-3.5 top-1/2 -translate-y-1/2 w-4 h-4 text-ink-mute" />
                  <input
                    id="login-email"
                    type="email"
                    value={email}
                    onChange={(e) => { setEmail(e.target.value); setError(''); }}
                    className="w-full pl-10 pr-4 py-2.5 bg-field border border-field-border hover:border-field-border-hover rounded-xl text-sm text-ink placeholder:text-ink-mute focus:outline-none focus:border-brand focus:ring-2 focus:ring-brand/20 transition-all shadow-sm"
                    placeholder="you@example.com"
                    required
                    autoComplete="email"
                  />
                </div>
              </div>

              {/* Password */}
              <div>
                <label className="block text-xs font-semibold text-ink-soft mb-1.5 uppercase tracking-wider font-mono">
                  Password
                </label>
                <div className="relative">
                  <Lock className="absolute left-3.5 top-1/2 -translate-y-1/2 w-4 h-4 text-ink-mute" />
                  <input
                    id="login-password"
                    type={showPassword ? 'text' : 'password'}
                    value={password}
                    onChange={(e) => { setPassword(e.target.value); setError(''); }}
                    className="w-full pl-10 pr-10 py-2.5 bg-field border border-field-border hover:border-field-border-hover rounded-xl text-sm text-ink placeholder:text-ink-mute focus:outline-none focus:border-brand focus:ring-2 focus:ring-brand/20 transition-all shadow-sm"
                    placeholder="••••••••"
                    required
                    autoComplete="current-password"
                  />
                  <button
                    type="button"
                    onClick={() => setShowPassword(!showPassword)}
                    aria-label={showPassword ? 'Hide password' : 'Show password'}
                    className="absolute right-3 top-1/2 -translate-y-1/2 text-ink-mute hover:text-brand-ink transition-colors cursor-pointer"
                  >
                    {showPassword ? <EyeOff className="w-4 h-4" /> : <Eye className="w-4 h-4" />}
                  </button>
                </div>
              </div>

              {/* Error */}
              {error && (
                <motion.div
                  initial={{ opacity: 0, y: -4 }}
                  animate={{ opacity: 1, y: 0 }}
                  className="p-3 bg-bad/10 border border-bad/25 rounded-xl text-bad text-xs font-medium"
                >
                  {error}
                </motion.div>
              )}

              {/* Submit */}
              <button
                type="submit"
                disabled={isLoading}
                className="w-full py-3 bg-brand-gradient text-on-brand rounded-xl font-semibold hover:brightness-110 transition-all duration-300 disabled:opacity-50 disabled:cursor-not-allowed flex items-center justify-center gap-2 cursor-pointer shadow-lg shadow-brand/25"
              >
                {isLoading ? (
                  <>
                    <Loader2 className="w-4 h-4 animate-spin text-on-brand" />
                    <span>Signing in...</span>
                  </>
                ) : (
                  <>
                    <span>Sign In</span>
                    <ArrowRight className="w-4 h-4 text-on-brand" />
                  </>
                )}
              </button>
            </form>

            <div className="mt-6 pt-5 border-t border-edge-soft text-center">
              <p className="text-ink-soft text-xs">
                No account yet?{' '}
                <button
                  type="button"
                  onClick={() => router.push('/portal/create-account')}
                  className="text-brand-ink font-semibold hover:underline bg-transparent border-none cursor-pointer"
                >
                  Create one
                </button>
              </p>
            </div>

            {/* Other login links */}
            <div className="mt-8 pt-6 border-t border-edge-soft space-y-3">
              <p className="text-ink-mute text-xs text-center uppercase tracking-wider font-mono">Other portals</p>
              <div className="space-y-2">
                <button
                  type="button"
                  onClick={() => router.push('/specialist-portal/login')}
                  className="w-full flex items-center justify-center gap-2 p-3 rounded-xl bg-panel border border-edge hover:bg-panel-2 hover:border-brand/40 transition-all text-ink-soft hover:text-ink text-xs font-medium cursor-pointer"
                >
                  <Scissors className="w-4 h-4 text-brand-ink" />
                  <span>Specialist Portal</span>
                </button>
                <button
                  type="button"
                  onClick={() => router.push('/login')}
                  className="w-full flex items-center justify-center gap-2 p-3 rounded-xl bg-panel border border-edge hover:bg-panel-2 hover:border-brand/40 transition-all text-ink-soft hover:text-ink text-xs font-medium cursor-pointer"
                >
                  <Building2 className="w-4 h-4 text-brand-ink" />
                  <span>Salon / Staff Portal</span>
                </button>
              </div>
            </div>
          </motion.div>
        </div>

        {/* Footer */}
        <p className="text-[10px] text-ink-mute font-mono">
          Powered by TYBUEL &middot; EOXY STUDIO &middot; SSL Secured
        </p>
      </div>

      {/* ── RIGHT PANEL (dark cinematic showcase) ── */}
      <div className="hidden md:block md:col-span-7 lg:col-span-8 relative h-screen overflow-hidden bg-canvas">
        <img
          src="/images/salon-auth.jpg"
          alt="Premium Salon Interior"
          className="absolute inset-0 w-full h-full object-cover opacity-55 mix-blend-luminosity hover:mix-blend-normal transition-all duration-1000"
        />
        <div className="absolute inset-0 bg-gradient-to-t from-canvas via-[#0F0224]/45 to-transparent z-10 pointer-events-none" />
        <div className="absolute inset-0 bg-gradient-to-r from-canvas/80 via-transparent to-transparent z-10 pointer-events-none" />

        <div className="absolute bottom-12 left-12 right-12 z-20 max-w-lg">
          <div className="p-8 rounded-2xl border border-white/15 backdrop-blur-xl bg-[#0F0224]/75 shadow-2xl">
            <div className="flex gap-1 mb-4">
              {[...Array(5)].map((_, i) => (
                <Star key={i} className="w-4 h-4 text-[#F59E0B] fill-[#F59E0B]" />
              ))}
            </div>
            <p className="text-ink/90 text-sm leading-relaxed mb-6 font-medium font-sans italic">
              &ldquo;TYBUEL transformed how we interact with our customers. The connected booking
              interface alone increased our client retention and reservations by 34% in less than three weeks.&rdquo;
            </p>
            <div className="flex items-center gap-3">
              <div className="w-8 h-8 rounded-full bg-gradient-to-tr from-brand-vivid to-brand-deep flex items-center justify-center text-xs font-bold text-white font-display">
                JN
              </div>
              <div className="flex flex-col">
                <span className="text-xs font-bold text-ink">Julian Noir</span>
                <span className="text-[10px] text-ink-soft">Master Stylist, The Atelier Noir</span>
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>
  );
}
