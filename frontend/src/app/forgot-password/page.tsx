'use client';

import { useState } from 'react';
import Link from 'next/link';
import { apiClient } from '@/lib/api-client';
import { Mail, ArrowLeft, CheckCircle, ArrowRight } from 'lucide-react';
import { motion } from 'framer-motion';
import TybuelLogo from '@/components/ui/TybuelLogo';
import { ThemeToggleButton } from '@/components/ui/ThemeToggleButton';

export default function ForgotPasswordPage() {
  const [email, setEmail] = useState('');
  const [error, setError] = useState('');
  const [success, setSuccess] = useState(false);
  const [loading, setLoading] = useState(false);

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    setError('');
    setLoading(true);

    try {
      await apiClient.forgotPassword(email);
      setSuccess(true);
    } catch (err: unknown) {
      const apiErr = err as { response?: { data?: { message?: string } } };
      setError(apiErr?.response?.data?.message || 'Failed to send reset email');
    } finally {
      setLoading(false);
    }
  };

  if (success) {
    return (
      <div className="min-h-screen flex overflow-hidden bg-canvas items-center justify-center p-6 relative">
        <div className="absolute top-6 right-6 z-20">
          <ThemeToggleButton size="sm" />
        </div>
        <div className="pointer-events-none absolute -top-32 left-1/2 -translate-x-1/2 w-[500px] h-[300px] rounded-full bg-brand-vivid/12 blur-[120px]" />

        <motion.div
          initial={{ opacity: 0, scale: 0.95 }}
          animate={{ opacity: 1, scale: 1 }}
          className="bg-panel border border-edge rounded-3xl p-10 shadow-2xl w-full max-w-md text-center relative z-10"
        >
          <div className="flex items-center justify-center mb-8">
            <div className="bg-brand/15 border border-brand/25 rounded-full p-4">
              <CheckCircle className="w-10 h-10 text-brand" />
            </div>
          </div>
          <h1 className="font-display text-3xl font-bold text-ink mb-4 tracking-tight">Check Your Email</h1>
          <p className="text-ink-soft mb-8 leading-relaxed text-sm">
            We&apos;ve sent a password reset link to <span className="text-ink font-semibold">{email}</span>.
            Please check your inbox and follow the instructions.
          </p>
          <Link
            href="/login"
            className="inline-flex items-center justify-center w-full py-3.5 rounded-xl font-semibold text-on-brand bg-brand-gradient hover:brightness-110 active:scale-[0.98] transition-all duration-300 shadow-lg shadow-brand/25"
          >
            Back to Login
          </Link>
        </motion.div>
      </div>
    );
  }

  return (
    <div className="min-h-screen flex overflow-hidden bg-canvas text-ink">
      {/* Left: Image Panel (dark editorial overlay) */}
      <div className="hidden lg:flex lg:w-[50%] relative overflow-hidden bg-[#050112]">
        <div
          className="absolute inset-0 bg-cover bg-center bg-no-repeat opacity-60"
          style={{ backgroundImage: `url('/images/salon-station.jpg')` }}
        />
        <div className="absolute inset-0 bg-gradient-to-r from-[#050112]/40 via-[#0F0224]/50 to-[#050112]/90" />
        <div className="absolute inset-0 bg-gradient-to-t from-[#050112]/95 via-transparent to-[#050112]/50" />

        <div className="relative z-10 flex flex-col justify-between p-12 w-full h-full">
          <div>
            <TybuelLogo size="md" showTagline animated tone="light" />
          </div>

          <div className="mb-10">
            <motion.div
              initial={{ opacity: 0, y: 20 }}
              animate={{ opacity: 1, y: 0 }}
              transition={{ delay: 0.25, duration: 0.7 }}
            >
              <h2 className="font-display text-4xl font-bold text-[#F9F6FF] leading-tight mb-4">
                Regain Access to<br />
                <span className="bg-gradient-to-r from-[#D5A2FE] via-[#AD61F9] to-[#7C1CF0] bg-clip-text text-transparent">
                  Your Space
                </span>
              </h2>
              <p className="text-[#CDB7F6] text-base max-w-sm leading-relaxed">
                Enter your email and we&apos;ll help you securely reset your password.
              </p>
            </motion.div>
          </div>
        </div>
      </div>

      {/* Right: Form Panel */}
      <div className="flex-1 flex flex-col justify-between p-6 lg:p-12 bg-canvas relative">
        <div className="flex items-center justify-between">
          <div className="lg:hidden">
            <TybuelLogo size="sm" />
          </div>
          <div className="hidden lg:block" />
          <ThemeToggleButton size="sm" />
        </div>

        <motion.div
          initial={{ opacity: 0, x: 20 }}
          animate={{ opacity: 1, x: 0 }}
          transition={{ duration: 0.6, ease: [0.16, 1, 0.3, 1] }}
          className="w-full max-w-md mx-auto my-auto relative z-10 py-8"
        >
          <div className="mb-10">
            <h1 className="font-display text-3xl sm:text-4xl font-bold text-ink tracking-tight mb-2">
              Forgot Password
            </h1>
            <p className="text-ink-soft text-sm sm:text-base">
              Enter your email to receive a reset link
            </p>
          </div>

          {error && (
            <motion.div
              initial={{ opacity: 0, y: -8 }}
              animate={{ opacity: 1, y: 0 }}
              className="bg-bad/10 border border-bad/25 rounded-xl p-4 mb-6"
            >
              <p className="text-bad text-sm">{error}</p>
            </motion.div>
          )}

          <form onSubmit={handleSubmit} className="space-y-6">
            <div className="space-y-2">
              <label className="block text-xs font-semibold tracking-widest uppercase text-ink-soft font-mono">
                Email Address
              </label>
              <div className="relative group">
                <Mail className="absolute left-4 top-1/2 -translate-y-1/2 w-4 h-4 text-ink-mute group-focus-within:text-brand transition-colors duration-200" />
                <input
                  type="email"
                  value={email}
                  onChange={(e) => setEmail(e.target.value)}
                  className="w-full pl-11 pr-4 py-3.5 rounded-xl bg-field border border-field-border hover:border-field-border-hover text-ink placeholder:text-ink-mute focus:outline-none focus:border-brand focus:ring-2 focus:ring-brand/20 transition-all duration-200 text-sm shadow-sm"
                  placeholder="you@example.com"
                  required
                />
              </div>
            </div>

            <button
              type="submit"
              disabled={loading}
              className="w-full py-3.5 rounded-xl font-semibold text-on-brand bg-brand-gradient hover:brightness-110 active:scale-[0.98] transition-all duration-300 shadow-lg shadow-brand/25 flex items-center justify-center gap-2 cursor-pointer disabled:opacity-50"
            >
              {loading ? (
                <span className="flex items-center gap-2">
                  <svg className="animate-spin w-4 h-4" viewBox="0 0 24 24" fill="none">
                    <circle className="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" strokeWidth="4"/>
                    <path className="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"/>
                  </svg>
                  Sending...
                </span>
              ) : (
                <>Send Reset Link <ArrowRight className="w-4 h-4" /></>
              )}
            </button>
          </form>

          <div className="mt-8">
            <Link
              href="/login"
              className="inline-flex items-center text-ink-soft hover:text-brand text-sm font-medium transition-colors group"
            >
              <ArrowLeft className="w-4 h-4 mr-2 group-hover:-translate-x-1 transition-transform" />
              Back to Login
            </Link>
          </div>
        </motion.div>

        <div className="text-center">
          <p className="text-ink-mute text-xs tracking-[0.26em] uppercase font-mono">
            TYBUEL &middot; EOXY STUDIO
          </p>
        </div>
      </div>
    </div>
  );
}
