'use client';

import { useState } from 'react';
import Link from 'next/link';
import { apiClient } from '@/lib/api-client';
import { resolveLandingRoute } from '@/lib/organization';
import { useRouter } from 'next/navigation';
import { Eye, EyeOff } from 'lucide-react';
import { motion } from 'framer-motion';
import TybuelLogo from '@/components/ui/TybuelLogo';
import { ThemeToggleButton } from '@/components/ui/ThemeToggleButton';

export default function LoginPage() {
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [showPassword, setShowPassword] = useState(false);
  const [error, setError] = useState('');
  const [loading, setLoading] = useState(false);
  const router = useRouter();

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    setError('');
    setLoading(true);

    try {
      const response = await apiClient.login(email, password);

      if (response.account_type === 'specialist') {
        localStorage.setItem('specialist_auth_token', response.token);
      } else if (response.account_type === 'portal') {
        localStorage.setItem('portal_auth_token', response.token);
      } else {
        localStorage.setItem('auth_token', response.token);
      }

      const nextRoute = response.next_route || '/dashboard';

      // Organization owners/admins land in the Console. The login response does
      // not carry the Organization context, so resolve it from the authenticated
      // session; fall back to the backend route when it cannot be resolved.
      if (response.account_type === 'user') {
        try {
          const me = await apiClient.getCurrentUser();
          router.push(resolveLandingRoute(me));
          return;
        } catch {
          router.push(nextRoute);
          return;
        }
      }

      router.push(nextRoute);
    } catch (err: unknown) {
      const apiErr = err as { response?: { data?: { message?: string } } };
      setError(apiErr?.response?.data?.message || 'Login failed');
    } finally {
      setLoading(false);
    }
  };

  return (
    <div className="min-h-screen flex relative overflow-hidden bg-canvas text-ink">
      {/* Left side - Editorial brand experience (always dark atmospheric panel over photo) */}
      <div className="hidden lg:flex lg:w-1/2 relative min-h-screen overflow-hidden bg-canvas">
        <div
          className="absolute inset-0 bg-cover bg-center bg-no-repeat opacity-55"
          style={{ backgroundImage: `url('/images/salon-dark.jpg')` }}
        />
        <div className="absolute inset-0 bg-gradient-to-t from-canvas/95 via-[#0F0224]/75 to-[#1A073D]/55" />
        <div className="absolute inset-0 bg-[radial-gradient(circle_at_25%_25%,rgba(124,28,240,0.28)_0%,rgba(14,13,18,0.65)_70%)]" />

        <motion.div
          className="relative z-10 flex flex-col justify-between p-14 xl:p-16 h-full w-full"
          initial={{ opacity: 0, scale: 1.03 }}
          animate={{ opacity: 1, scale: 1 }}
          transition={{ duration: 1.0, ease: [0.25, 0.1, 0.25, 1] }}
        >
          {/* Logo treatment */}
          <div>
            <TybuelLogo size="lg" showTagline showTrademark animated tone="light" />
          </div>

          {/* Editorial content */}
          <div className="space-y-8">
            <motion.div
              initial={{ opacity: 0, y: 20 }}
              animate={{ opacity: 1, y: 0 }}
              transition={{ duration: 0.8, delay: 0.25 }}
            >
              <h2 className="font-display text-4xl xl:text-5xl font-bold text-ink leading-tight mb-5">
                BEAUTY &amp; WELLNESS,<br />
                <span className="bg-gradient-to-r from-brand-lilac via-brand-orchid to-brand-vivid bg-clip-text text-transparent">
                  CONNECTED.
                </span>
              </h2>
              <p className="text-lg text-ink-soft leading-relaxed max-w-md font-light">
                Everything your business needs to operate beautifully in the TYBUEL ecosystem.
              </p>
            </motion.div>
          </div>

          {/* Subtle testimonial */}
          <motion.div
            initial={{ opacity: 0, y: 20 }}
            animate={{ opacity: 1, y: 0 }}
            transition={{ duration: 0.8, delay: 0.55 }}
            className="pt-8 border-t border-white/10"
          >
            <div className="flex items-center gap-1 mb-3">
              {[...Array(5)].map((_, i) => (
                <span key={i} className="text-[#F59E0B] text-sm">★</span>
              ))}
            </div>
            <p className="text-ink-soft text-sm italic font-light leading-relaxed max-w-sm">
              &ldquo;Cinematic, refined and remarkably powerful. An entire ecosystem in our hands.&rdquo;
            </p>
            <p className="text-ink-mute text-xs mt-2 tracking-wide font-mono uppercase">
              — TYBUEL by EOXY STUDIO
            </p>
          </motion.div>
        </motion.div>
      </div>

      {/* Right side - Form (Theme-aware Noir & Light) */}
      <div className="w-full lg:w-1/2 flex flex-col justify-between p-6 sm:p-8 lg:p-12 bg-canvas min-h-screen relative">
        {/* Top bar */}
        <div className="flex items-center justify-between">
          <div className="lg:hidden">
            <TybuelLogo size="sm" animated />
          </div>
          <div className="hidden lg:block" />
          <ThemeToggleButton size="sm" />
        </div>

        <motion.div
          className="w-full max-w-[400px] mx-auto my-auto py-8"
          initial={{ opacity: 0, x: 20 }}
          animate={{ opacity: 1, x: 0 }}
          transition={{ duration: 0.7, delay: 0.2 }}
        >
          <div className="mb-10">
            <h1 className="font-display text-2xl sm:text-3xl font-bold text-ink mb-2 tracking-tight">
              Welcome back.
            </h1>
            <p className="text-ink-soft text-sm">
              Continue where you left off.
            </p>
          </div>

          {error && (
            <motion.div
              initial={{ opacity: 0, y: -10 }}
              animate={{ opacity: 1, y: 0 }}
              className="bg-bad/10 border border-bad/25 rounded-xl p-3.5 mb-6"
            >
              <p className="text-bad text-xs font-medium">{error}</p>
            </motion.div>
          )}

          <form onSubmit={handleSubmit} className="space-y-5">
            <div>
              <label className="block mb-2 text-xs tracking-widest uppercase text-ink-soft font-semibold font-mono">
                Email
              </label>
              <div className="relative">
                <input
                  type="email"
                  value={email}
                  onChange={(e) => setEmail(e.target.value)}
                  className="w-full px-4 py-3 rounded-xl bg-field border border-field-border hover:border-field-border-hover text-ink placeholder:text-ink-mute focus:outline-none focus:border-brand focus:ring-2 focus:ring-brand/20 transition-all duration-200 shadow-sm"
                  placeholder="you@example.com"
                  required
                />
              </div>
            </div>

            <div>
              <label className="block mb-2 text-xs tracking-widest uppercase text-ink-soft font-semibold font-mono">
                Password
              </label>
              <div className="relative">
                <input
                  type={showPassword ? 'text' : 'password'}
                  value={password}
                  onChange={(e) => setPassword(e.target.value)}
                  className="w-full pl-4 pr-11 py-3 rounded-xl bg-field border border-field-border hover:border-field-border-hover text-ink placeholder:text-ink-mute focus:outline-none focus:border-brand focus:ring-2 focus:ring-brand/20 transition-all duration-200 shadow-sm"
                  placeholder="••••••••"
                  required
                />
                <button
                  type="button"
                  onClick={() => setShowPassword(!showPassword)}
                  aria-label={showPassword ? 'Hide password' : 'Show password'}
                  className="absolute right-3.5 top-1/2 -translate-y-1/2 text-ink-mute hover:text-brand-ink transition-colors duration-200 cursor-pointer"
                >
                  {showPassword ? <EyeOff size={16} /> : <Eye size={16} />}
                </button>
              </div>
            </div>

            <div className="pt-2">
              <motion.button
                type="submit"
                disabled={loading}
                className="w-full py-3.5 rounded-xl font-semibold text-on-brand transition-all duration-300 bg-brand-gradient shadow-lg shadow-brand/25 hover:brightness-110 cursor-pointer disabled:opacity-50"
                whileHover={{ scale: 1.015 }}
                whileTap={{ scale: 0.985 }}
              >
                {loading ? 'Signing in...' : 'Sign in →'}
              </motion.button>
            </div>
          </form>

          <div className="mt-8 space-y-4">
            <div className="text-center">
              <Link
                href="/forgot-password"
                className="text-ink-soft text-sm hover:text-brand-ink transition-colors duration-200"
              >
                Forgot password?
              </Link>
            </div>
            <div className="pt-4 border-t border-edge-soft">
              <p className="text-ink-soft text-sm text-center">
                New to TYBUEL?{' '}
                <Link
                  href="/register"
                  className="text-brand-ink hover:underline font-semibold transition-colors duration-200"
                >
                  Create your space →
                </Link>
              </p>
            </div>
            <div className="pt-3 border-t border-edge-soft text-center">
              <p className="text-ink-mute text-xs">
                Customer or specialist?{' '}
                <Link
                  href="/portal/login"
                  className="text-ink-soft hover:text-brand-ink font-medium transition-colors duration-200"
                >
                  Sign in here →
                </Link>
              </p>
            </div>
          </div>
        </motion.div>

        <div className="text-center">
          <p className="text-ink-mute text-xs tracking-[0.26em] uppercase font-mono">
            EOXY STUDIO &middot; YO.EXPERIENCE
          </p>
        </div>
      </div>
    </div>
  );
}
