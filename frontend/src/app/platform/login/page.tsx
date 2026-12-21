'use client';

import { useEffect, useState } from 'react';
import { useRouter } from 'next/navigation';
import { Eye, EyeOff, Loader2, Lock, ShieldCheck } from 'lucide-react';
import { apiClient } from '@/lib/api-client';
import TybuelLogo, { TybuelMark } from '@/components/ui/TybuelLogo';
import { ThemeToggleButton } from '@/components/ui/ThemeToggleButton';

const PLATFORM_HOME = '/platform';

/**
 * TYBUEL Platform Gate — the restricted administrative authentication entry
 * point at /platform/login.
 *
 * Deliberately excludes public registration, business onboarding, provider
 * selection, organization creation, and customer/specialist registration.
 * Access is granted by the backend only when the identity has a verified email
 * AND an authorized platform governance role.
 */
export default function PlatformLoginPage() {
  const router = useRouter();
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [showPassword, setShowPassword] = useState(false);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState('');

  // An already-authorized platform administrator is sent straight into the
  // workspace; ordinary identities simply remain at the gate.
  useEffect(() => {
    const token = typeof window !== 'undefined' ? localStorage.getItem('auth_token') : null;
    if (!token) return;

    let cancelled = false;
    apiClient
      .getCurrentUser()
      .then((me) => {
        if (!cancelled && me?.platform_capabilities?.role) {
          router.replace(PLATFORM_HOME);
        }
      })
      .catch(() => {
        /* Not an authorized platform identity — stay at the gate. */
      });

    return () => {
      cancelled = true;
    };
  }, [router]);

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    setError('');
    setLoading(true);

    try {
      const response = await apiClient.platformLogin(email, password);
      router.replace(response?.next_route || PLATFORM_HOME);
    } catch (err: unknown) {
      const apiErr = err as {
        response?: { status?: number; data?: { message?: string; errors?: Record<string, string[]> } };
      };
      const fieldError = apiErr?.response?.data?.errors?.email?.[0];
      setError(
        fieldError ||
          apiErr?.response?.data?.message ||
          'Platform sign-in failed. Please check your credentials and try again.'
      );
    } finally {
      setLoading(false);
    }
  };

  return (
    <div className="min-h-[100dvh] bg-canvas text-ink relative flex flex-col">
      <div className="flex items-center justify-between px-5 sm:px-8 py-5">
        <div className="flex items-center gap-2.5">
          <div className="w-9 h-9 rounded-xl bg-panel-2 border border-edge flex items-center justify-center">
            <TybuelMark size={20} />
          </div>
          <span className="font-display text-sm font-bold tracking-tight text-ink">TYBUEL</span>
          <span className="px-1.5 py-0.5 rounded-md bg-brand/15 border border-brand/25 text-[9px] font-mono uppercase tracking-wider text-brand-ink font-semibold">
            Platform
          </span>
        </div>
        <ThemeToggleButton size="sm" />
      </div>

      <div className="flex-1 flex items-center justify-center px-5 py-8">
        <div className="w-full max-w-[430px]">
          <div className="bg-panel border border-edge rounded-2xl p-6 sm:p-8 shadow-xl">
            <div className="flex flex-col items-center text-center">
              <TybuelLogo size="md" showTrademark />
              <div className="mt-6 w-12 h-12 rounded-2xl bg-brand/15 border border-brand/30 flex items-center justify-center">
                <ShieldCheck className="w-6 h-6 text-brand-ink" />
              </div>
              <h1 className="font-display text-xl sm:text-2xl font-bold text-ink mt-4">
                Platform Administration
              </h1>
              <p className="text-sm text-ink-soft mt-1.5 leading-relaxed">
                Restricted sign-in for authorized TYBUEL platform administrators.
              </p>
            </div>

            {error && (
              <div className="mt-6 bg-bad/10 border border-bad/25 rounded-xl p-3.5 flex items-start gap-2.5">
                <Lock className="w-4 h-4 text-bad shrink-0 mt-0.5" />
                <p className="text-bad text-xs font-medium leading-relaxed">{error}</p>
              </div>
            )}

            <form onSubmit={handleSubmit} className="mt-6 space-y-5">
              <div>
                <label
                  htmlFor="platform-email"
                  className="block mb-2 text-xs tracking-widest uppercase text-ink-soft font-semibold font-mono"
                >
                  Email
                </label>
                <input
                  id="platform-email"
                  type="email"
                  value={email}
                  onChange={(e) => setEmail(e.target.value)}
                  autoComplete="username"
                  className="w-full px-4 py-3 rounded-xl bg-field border border-field-border hover:border-field-border-hover text-ink placeholder:text-ink-mute focus:outline-none focus:border-brand focus:ring-2 focus:ring-brand/20 transition-all duration-200 shadow-sm"
                  placeholder="administrator@tybuel.io"
                  required
                />
              </div>

              <div>
                <label
                  htmlFor="platform-password"
                  className="block mb-2 text-xs tracking-widest uppercase text-ink-soft font-semibold font-mono"
                >
                  Password
                </label>
                <div className="relative">
                  <input
                    id="platform-password"
                    type={showPassword ? 'text' : 'password'}
                    value={password}
                    onChange={(e) => setPassword(e.target.value)}
                    autoComplete="current-password"
                    className="w-full pl-4 pr-11 py-3 rounded-xl bg-field border border-field-border hover:border-field-border-hover text-ink placeholder:text-ink-mute focus:outline-none focus:border-brand focus:ring-2 focus:ring-brand/20 transition-all duration-200 shadow-sm"
                    placeholder="••••••••"
                    required
                  />
                  <button
                    type="button"
                    onClick={() => setShowPassword((s) => !s)}
                    aria-label={showPassword ? 'Hide password' : 'Show password'}
                    className="absolute right-3.5 top-1/2 -translate-y-1/2 text-ink-mute hover:text-brand-ink transition-colors duration-200 cursor-pointer"
                  >
                    {showPassword ? <EyeOff size={16} /> : <Eye size={16} />}
                  </button>
                </div>
              </div>

              <button
                type="submit"
                disabled={loading}
                className="w-full py-3.5 rounded-xl font-semibold text-on-brand transition-all duration-300 bg-brand-gradient shadow-lg shadow-brand/25 hover:brightness-110 cursor-pointer disabled:opacity-50 disabled:cursor-not-allowed inline-flex items-center justify-center gap-2"
              >
                {loading ? (
                  <>
                    <Loader2 className="w-4 h-4 animate-spin" />
                    <span>Verifying platform access…</span>
                  </>
                ) : (
                  <span>Sign in to Platform Administration</span>
                )}
              </button>
            </form>

            <div className="mt-6 pt-4 border-t border-edge-soft">
              <p className="text-[11px] text-ink-mute text-center leading-relaxed">
                This is a restricted administrative entry point. Customer, Specialist and ordinary
                business sign-in are not available here.
              </p>
            </div>
          </div>

          <p className="text-center text-ink-mute text-[11px] tracking-[0.26em] uppercase font-mono mt-6">
            EOXY STUDIO · YO.EXPERIENCE
          </p>
        </div>
      </div>
    </div>
  );
}
