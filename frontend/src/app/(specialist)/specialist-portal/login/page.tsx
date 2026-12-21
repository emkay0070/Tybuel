'use client';

import { motion } from 'framer-motion';
import { Mail, Lock, AlertCircle, Eye, EyeOff } from 'lucide-react';
import { useSpecialistAuth } from '@/contexts/SpecialistAuthContext';
import { useState } from 'react';
import Link from 'next/link';
import { useRouter } from 'next/navigation';
import TybuelLogo from '@/components/ui/TybuelLogo';
import { ThemeToggleButton } from '@/components/ui/ThemeToggleButton';

export default function SpecialistLoginPage() {
  const { login } = useSpecialistAuth();
  const router = useRouter();
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [showPassword, setShowPassword] = useState(false);
  const [error, setError] = useState('');
  const [isLoading, setIsLoading] = useState(false);

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    setError('');
    setIsLoading(true);

    try {
      await login(email, password);
      router.push('/specialist-portal');
    } catch (err: unknown) {
      setError(err instanceof Error ? err.message : 'Login failed');
    } finally {
      setIsLoading(false);
    }
  };

  return (
    <div className="min-h-screen bg-canvas text-ink flex flex-col items-center justify-center p-4 relative overflow-hidden">
      {/* Subtle brand aura */}
      <div className="pointer-events-none absolute -top-40 left-1/2 -translate-x-1/2 w-[520px] h-[320px] rounded-full bg-brand-vivid/12 blur-[120px]" />

      {/* Top right theme switcher */}
      <div className="absolute top-6 right-6 z-20">
        <ThemeToggleButton size="sm" />
      </div>

      <motion.div
        initial={{ opacity: 0, y: 20 }}
        animate={{ opacity: 1, y: 0 }}
        className="w-full max-w-md relative z-10"
      >
        <div className="bg-panel border border-edge rounded-2xl p-8 shadow-xl">
          {/* Official TYBUEL Brand Mark */}
          <div className="flex justify-center mb-6">
            <TybuelLogo size="lg" layout="stacked" variant="badge" animated />
          </div>

          {/* Header */}
          <div className="text-center mb-8">
            <h1 className="font-display text-2xl font-bold text-ink mb-1.5">Specialist Portal</h1>
            <p className="text-ink-soft text-sm">Sign in to access your workspace</p>
          </div>

          {/* Error Message */}
          {error && (
            <motion.div
              initial={{ opacity: 0, y: -10 }}
              animate={{ opacity: 1, y: 0 }}
              className="mb-4 p-3 bg-bad/10 border border-bad/25 rounded-xl flex items-center gap-2 text-bad text-sm"
            >
              <AlertCircle className="w-4 h-4 flex-shrink-0" />
              {error}
            </motion.div>
          )}

          {/* Form */}
          <form onSubmit={handleSubmit} className="space-y-4">
            <div>
              <label className="block text-xs font-semibold uppercase tracking-wider text-ink-soft font-mono mb-2">
                Email
              </label>
              <div className="relative">
                <Mail className="absolute left-3.5 top-1/2 -translate-y-1/2 w-4 h-4 text-ink-mute" />
                <input
                  type="email"
                  value={email}
                  onChange={(e) => setEmail(e.target.value)}
                  className="w-full pl-10 pr-4 py-3 bg-field border border-field-border hover:border-field-border-hover rounded-xl text-ink placeholder:text-ink-mute focus:outline-none focus:border-brand focus:ring-2 focus:ring-brand/20 transition-all shadow-sm"
                  placeholder="specialist@example.com"
                  required
                />
              </div>
            </div>

            <div>
              <label className="block text-xs font-semibold uppercase tracking-wider text-ink-soft font-mono mb-2">
                Password
              </label>
              <div className="relative">
                <Lock className="absolute left-3.5 top-1/2 -translate-y-1/2 w-4 h-4 text-ink-mute" />
                <input
                  type={showPassword ? 'text' : 'password'}
                  value={password}
                  onChange={(e) => setPassword(e.target.value)}
                  className="w-full pl-10 pr-10 py-3 bg-field border border-field-border hover:border-field-border-hover rounded-xl text-ink placeholder:text-ink-mute focus:outline-none focus:border-brand focus:ring-2 focus:ring-brand/20 transition-all shadow-sm"
                  placeholder="••••••••"
                  required
                />
                <button
                  type="button"
                  onClick={() => setShowPassword(!showPassword)}
                  aria-label={showPassword ? 'Hide password' : 'Show password'}
                  className="absolute right-3.5 top-1/2 -translate-y-1/2 text-ink-mute hover:text-brand-ink transition-colors cursor-pointer"
                >
                  {showPassword ? <EyeOff className="w-4 h-4" /> : <Eye className="w-4 h-4" />}
                </button>
              </div>
            </div>

            <button
              type="submit"
              disabled={isLoading}
              className="w-full py-3.5 bg-brand-gradient text-on-brand font-semibold rounded-xl hover:brightness-110 transition-all disabled:opacity-50 disabled:cursor-not-allowed cursor-pointer shadow-lg shadow-brand/25 mt-2"
            >
              {isLoading ? 'Signing in...' : 'Sign In'}
            </button>
          </form>

          {/* Footer */}
          <div className="mt-6 pt-5 border-t border-edge-soft text-center text-xs text-ink-soft space-y-2">
            <p>Need an account? Contact your salon administrator or register as a professional.</p>
            <Link href="/login" className="inline-block text-brand-ink hover:underline font-medium">
              Go to unified sign in →
            </Link>
          </div>
        </div>
      </motion.div>
    </div>
  );
}
