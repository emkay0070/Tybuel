'use client';

import { useState, useEffect, Suspense } from 'react';
import { useRouter, useSearchParams } from 'next/navigation';
import { motion } from 'framer-motion';
import { CheckCircle2, User, Mail, Lock, Phone, ArrowRight, Loader2, ArrowLeft, Star } from 'lucide-react';
import { portalApiClient } from '@/lib/portal-api-client';
import { usePortalAuth } from '@/contexts/PortalAuthContext';
import TybuelLogo, { TybuelMark } from '@/components/ui/TybuelLogo';
import { ThemeToggleButton } from '@/components/ui/ThemeToggleButton';

function CreateAccountContent() {
  const router = useRouter();
  const { login } = usePortalAuth();
  const searchParams = useSearchParams();
  const salonSlug = searchParams.get('salon') || '';
  const invitationToken = searchParams.get('invitation_token') || '';
  const [providerId, setProviderId] = useState<string>('');

  const [step, setStep] = useState<'details' | 'verify' | 'success'>('details');
  const [formData, setFormData] = useState({
    name: '',
    email: '',
    phone: '',
    password: '',
    confirmPassword: '',
  });
  const [isLoading, setIsLoading] = useState(false);
  const [error, setError] = useState('');
  const [existingCustomer, setExistingCustomer] = useState<{
    name: string;
    phone: string;
    email?: string;
    visits: number;
    salon?: { name?: string };
  } | null>(null);

  useEffect(() => {
    if (salonSlug && !invitationToken) {
      portalApiClient
        .get(`/providers/${salonSlug}`)
        .then((provider) => {
          setProviderId(provider.id);
        })
        .catch(() => {
          setError('Salon not found');
        });
    }
  }, [salonSlug, invitationToken]);

  const handleChange = (e: React.ChangeEvent<HTMLInputElement>) => {
    setFormData((prev) => ({ ...prev, [e.target.name]: e.target.value }));
    setError('');
  };

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    setError('');

    if (formData.password !== formData.confirmPassword) {
      setError('Passwords do not match');
      return;
    }

    if (formData.password.length < 8) {
      setError('Password must be at least 8 characters');
      return;
    }

    setIsLoading(true);

    try {
      if (invitationToken) {
        await portalApiClient.post('/portal/accept-invitation', {
          invitation_token: invitationToken,
          email: formData.email,
          password: formData.password,
        });
        setStep('success');
      } else {
        if (!providerId) {
          setError('Provider information is required. Please access this page from a provider link.');
          setIsLoading(false);
          return;
        }

        const result = await portalApiClient.register({
          email: formData.email,
          password: formData.password,
          phone: formData.phone,
          provider_id: providerId,
          name: formData.name,
        });

        if (result.is_new_customer === false) {
          setExistingCustomer(result.customer);
          setStep('verify');
        } else {
          setStep('success');
        }
      }
    } catch (err: unknown) {
      const apiErr = err as { response?: { data?: { message?: string } } };
      setError(apiErr?.response?.data?.message || 'Failed to create account. Please try again.');
    } finally {
      setIsLoading(false);
    }
  };

  const handleLinkAccount = async () => {
    setIsLoading(true);
    try {
      await login(formData.email, formData.password);
      router.push('/portal/home');
    } catch (err) {
      setError('Failed to link account');
      setIsLoading(false);
    }
  };

  const inputClass =
    'w-full pl-11 pr-4 py-2.5 bg-field border border-field-border hover:border-field-border-hover rounded-xl text-sm text-ink placeholder:text-ink-mute focus:outline-none focus:border-brand focus:ring-2 focus:ring-brand/20 transition-all shadow-sm';

  return (
    <div className="min-h-screen w-full bg-canvas text-ink flex flex-col md:grid md:grid-cols-12 overflow-x-hidden relative font-sans">
      {/* LEFT COLUMN: REGISTRATION FORM PANEL */}
      <div className="col-span-12 md:col-span-5 lg:col-span-4 flex flex-col justify-between p-6 sm:p-10 z-10 bg-canvas border-r border-edge-soft min-h-screen">
        {/* Top Header Section */}
        <div className="flex items-center justify-between">
          <button
            onClick={() => router.push('/portal/login')}
            className="flex items-center gap-2 text-xs text-ink-soft hover:text-brand transition-colors duration-200 group cursor-pointer"
          >
            <ArrowLeft className="w-4 h-4 group-hover:-translate-x-1 transition-transform" />
            <span>Back to sign in</span>
          </button>
          <ThemeToggleButton size="sm" />
        </div>

        {/* Center Registration Form Container */}
        <div className="w-full max-w-sm mx-auto my-auto py-8">
          <div className="mb-6">
            <TybuelLogo size="md" animated />
          </div>

          {step === 'details' && (
            <motion.div
              initial={{ opacity: 0, x: -10 }}
              animate={{ opacity: 1, x: 0 }}
              className="w-full"
            >
              <h1 className="text-2xl font-bold font-display text-ink mb-2 tracking-tight">
                {invitationToken ? 'Accept Invitation' : 'Create Account'}
              </h1>
              <p className="text-ink-soft text-xs sm:text-sm mb-6">
                {invitationToken
                  ? 'Set up your portal credentials to manage your workspace duties.'
                  : 'Join your salon workspace and manage appointments online.'}
              </p>

              <form onSubmit={handleSubmit} className="space-y-4">
                {!invitationToken && (
                  <div>
                    <label className="block text-xs font-semibold text-ink-soft mb-1.5 uppercase tracking-wider font-mono">
                      Full Name
                    </label>
                    <div className="relative">
                      <User className="absolute left-3.5 top-1/2 -translate-y-1/2 w-4 h-4 text-ink-mute" />
                      <input
                        type="text"
                        name="name"
                        value={formData.name}
                        onChange={handleChange}
                        className={inputClass}
                        placeholder="Sophia Lin"
                        required
                      />
                    </div>
                  </div>
                )}

                <div>
                  <label className="block text-xs font-semibold text-ink-soft mb-1.5 uppercase tracking-wider font-mono">
                    Email Address
                  </label>
                  <div className="relative">
                    <Mail className="absolute left-3.5 top-1/2 -translate-y-1/2 w-4 h-4 text-ink-mute" />
                    <input
                      type="email"
                      name="email"
                      value={formData.email}
                      onChange={handleChange}
                      className={inputClass}
                      placeholder="sophia@example.com"
                      required
                    />
                  </div>
                </div>

                {!invitationToken && (
                  <div>
                    <label className="block text-xs font-semibold text-ink-soft mb-1.5 uppercase tracking-wider font-mono">
                      Phone Number
                    </label>
                    <div className="relative">
                      <Phone className="absolute left-3.5 top-1/2 -translate-y-1/2 w-4 h-4 text-ink-mute" />
                      <input
                        type="tel"
                        name="phone"
                        value={formData.phone}
                        onChange={handleChange}
                        className={inputClass}
                        placeholder="+256 700 000 000"
                        required
                      />
                    </div>
                  </div>
                )}

                <div>
                  <label className="block text-xs font-semibold text-ink-soft mb-1.5 uppercase tracking-wider font-mono">
                    Password
                  </label>
                  <div className="relative">
                    <Lock className="absolute left-3.5 top-1/2 -translate-y-1/2 w-4 h-4 text-ink-mute" />
                    <input
                      type="password"
                      name="password"
                      value={formData.password}
                      onChange={handleChange}
                      className={inputClass}
                      placeholder="At least 8 characters"
                      required
                    />
                  </div>
                </div>

                <div>
                  <label className="block text-xs font-semibold text-ink-soft mb-1.5 uppercase tracking-wider font-mono">
                    Confirm Password
                  </label>
                  <div className="relative">
                    <Lock className="absolute left-3.5 top-1/2 -translate-y-1/2 w-4 h-4 text-ink-mute" />
                    <input
                      type="password"
                      name="confirmPassword"
                      value={formData.confirmPassword}
                      onChange={handleChange}
                      className={inputClass}
                      placeholder="Confirm your password"
                      required
                    />
                  </div>
                </div>

                {error && (
                  <div className="p-3 bg-bad/10 border border-bad/25 rounded-xl text-bad text-xs font-medium">
                    {error}
                  </div>
                )}

                <button
                  type="submit"
                  disabled={isLoading}
                  className="w-full py-3 bg-brand-gradient text-on-brand rounded-xl font-semibold hover:brightness-110 transition-all duration-300 disabled:opacity-50 disabled:cursor-not-allowed flex items-center justify-center gap-2 cursor-pointer shadow-lg shadow-brand/25"
                >
                  {isLoading ? (
                    <>
                      <Loader2 className="w-4 h-4 animate-spin text-on-brand" />
                      <span>Creating account...</span>
                    </>
                  ) : (
                    <>
                      <span>{invitationToken ? 'Accept Invitation' : 'Register Account'}</span>
                      <ArrowRight className="w-4 h-4 text-on-brand" />
                    </>
                  )}
                </button>
              </form>
            </motion.div>
          )}

          {step === 'verify' && existingCustomer && (
            <motion.div
              initial={{ opacity: 0, scale: 0.95 }}
              animate={{ opacity: 1, scale: 1 }}
              className="w-full"
            >
              <div className="text-center mb-6">
                <div className="w-14 h-14 rounded-full bg-brand/15 flex items-center justify-center mx-auto mb-4 border border-brand/25">
                  <User className="w-7 h-7 text-brand" />
                </div>
                <h2 className="text-xl font-bold font-display text-ink mb-2">Profile Found!</h2>
                <p className="text-ink-soft text-xs">
                  We matched your details with a client profile at {existingCustomer.salon?.name || 'your salon'}.
                </p>
              </div>

              <div className="bg-panel border border-edge rounded-xl p-4 mb-6">
                <div className="flex items-center gap-3 mb-3">
                  <CheckCircle2 className="w-4.5 h-4.5 text-brand" />
                  <span className="text-ink font-medium text-sm">{existingCustomer.name}</span>
                </div>
                <div className="text-xs text-ink-soft space-y-1 font-mono">
                  <p>{existingCustomer.phone}</p>
                  {existingCustomer.email && <p>{existingCustomer.email}</p>}
                  <p>{existingCustomer.visits} visits recorded</p>
                </div>
              </div>

              <p className="text-ink-soft text-xs leading-relaxed mb-6">
                Click below to sync your previous appointment history and service preferences with your login credentials.
              </p>

              <button
                onClick={handleLinkAccount}
                disabled={isLoading}
                className="w-full py-3 bg-brand-gradient text-on-brand rounded-xl font-semibold hover:brightness-110 transition-all duration-300 disabled:opacity-50 disabled:cursor-not-allowed flex items-center justify-center gap-2 cursor-pointer shadow-lg shadow-brand/25"
              >
                {isLoading ? (
                  <>
                    <Loader2 className="w-4 h-4 animate-spin text-on-brand" />
                    <span>Syncing profile...</span>
                  </>
                ) : (
                  <>
                    <span>Link Profile &amp; Log In</span>
                    <ArrowRight className="w-4 h-4 text-on-brand" />
                  </>
                )}
              </button>
            </motion.div>
          )}

          {step === 'success' && (
            <motion.div
              initial={{ opacity: 0, scale: 0.95 }}
              animate={{ opacity: 1, scale: 1 }}
              className="text-center w-full"
            >
              <div className="w-16 h-16 rounded-2xl bg-panel border border-brand/30 flex items-center justify-center mx-auto mb-6 shadow-xl shadow-brand/20">
                <TybuelMark size={40} />
              </div>
              <h2 className="text-2xl font-bold font-display text-ink mb-2">Account Ready!</h2>
              <p className="text-ink-soft text-xs sm:text-sm mb-8 leading-relaxed">
                Your portal account has been successfully initialized. You can now manage appointments and client settings.
              </p>

              <button
                onClick={() => router.push('/portal/home')}
                className="w-full py-3 bg-brand-gradient text-on-brand rounded-xl font-semibold hover:brightness-110 transition-all duration-300 flex items-center justify-center gap-2 cursor-pointer shadow-lg shadow-brand/25"
              >
                <span>Go to dashboard</span>
                <ArrowRight className="w-4 h-4 text-on-brand" />
              </button>
            </motion.div>
          )}
        </div>

        {/* Bottom Footer Section */}
        <div className="text-left">
          <p className="text-[10px] text-ink-mute font-mono">
            Powered by TYBUEL &middot; EOXY STUDIO. Secure SSL Encrypted.
          </p>
        </div>
      </div>

      {/* RIGHT COLUMN: HIGH-END SALON IMAGE BANNER (dark atmospheric showcase) */}
      <div className="hidden md:block md:col-span-7 lg:col-span-8 relative h-screen overflow-hidden bg-[#050112]">
        <img
          src="/images/salon-barber.jpg"
          alt="Premium Salon Station"
          className="absolute inset-0 w-full h-full object-cover opacity-55 mix-blend-luminosity hover:mix-blend-normal transition-all duration-1000"
        />
        <div className="absolute inset-0 bg-gradient-to-t from-[#050112] via-[#0F0224]/45 to-transparent z-10 pointer-events-none" />
        <div className="absolute inset-0 bg-gradient-to-r from-[#050112]/80 via-transparent to-transparent z-10 pointer-events-none" />

        <div className="absolute bottom-12 left-12 right-12 z-20 max-w-lg">
          <div className="p-8 rounded-2xl border border-white/15 backdrop-blur-xl bg-[#0F0224]/75 shadow-2xl">
            <div className="flex gap-1 mb-4">
              {[...Array(5)].map((_, i) => (
                <Star key={i} className="w-4 h-4 text-[#F59E0B] fill-[#F59E0B]" />
              ))}
            </div>

            <p className="text-[#F9F6FF]/90 text-sm leading-relaxed mb-6 font-medium font-sans italic">
              &ldquo;Setting up our salon workspace took less than five minutes. Our clients are completely amazed by the styling of their scheduling screens, and payments process seamlessly.&rdquo;
            </p>

            <div className="flex items-center gap-3">
              <div className="w-8 h-8 rounded-full bg-gradient-to-tr from-[#7C1CF0] to-[#3A0299] flex items-center justify-center text-xs font-bold text-white font-display">
                SL
              </div>
              <div className="flex flex-col">
                <span className="text-xs font-bold text-[#F9F6FF]">Sophia Lin</span>
                <span className="text-[10px] text-[#CDB7F6]">Colorist &amp; Owner, Luminary Lab</span>
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>
  );
}

export default function CreateAccountPage() {
  return (
    <Suspense
      fallback={
        <div className="min-h-screen flex items-center justify-center bg-canvas">
          <Loader2 className="w-8 h-8 text-brand animate-spin" />
        </div>
      }
    >
      <CreateAccountContent />
    </Suspense>
  );
}
