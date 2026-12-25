'use client';

import { use, useState, useEffect } from 'react';
import { useRouter } from 'next/navigation';
import {
  ArrowRight,
  MapPin,
  User,
  CheckCircle,
  XCircle,
  Building2,
  Shield,
  AlertCircle,
} from 'lucide-react';
import { apiClient } from '@/lib/api-client';
import {
  authorityScopeLabel,
  organizationRoleLabel,
  providerRoleLabel,
  resolveLandingRoute,
} from '@/lib/organization';
import { motion } from 'framer-motion';
import TybuelLogo, { TybuelMark } from '@/components/ui/TybuelLogo';
import { ThemeToggleButton } from '@/components/ui/ThemeToggleButton';

interface InvitationData {
  organization_name?: string | null;
  organization_role?: string | null;
  provider_name?: string | null;
  salon_name?: string | null;
  provider_id?: string | null;
  provider_slug?: string | null;
  role: string;
  authority_scope?: string | null;
  location?: string | null;
  locations?: Array<{ id: string; name: string }>;
  email?: string | null;
  invited_by?: string | null;
  is_organization_invitation?: boolean;
}

export default function StaffInvitePage({ params }: { params: Promise<{ token: string }> }) {
  const { token } = use(params);
  const [invitation, setInvitation] = useState<InvitationData | null>(null);
  const [signedInEmail, setSignedInEmail] = useState<string | null>(null);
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
    const fetchInviteAndSession = async () => {
      try {
        const data = (await apiClient.getInvitation(token)) as InvitationData;
        setInvitation(data);
        if (data.email) setEmail(data.email);

        // Check if a User is already signed in so matching-email accounts can accept
        // without re-entering their password (enforced server-side as well).
        const hasToken =
          typeof window !== 'undefined' && Boolean(localStorage.getItem('auth_token'));
        if (hasToken) {
          try {
            const me = await apiClient.getCurrentUser();
            const currentEmail = me?.user?.email;
            if (typeof currentEmail === 'string' && currentEmail.trim().length > 0) {
              setSignedInEmail(currentEmail.trim());
            }
          } catch {
            // Not signed in or token expired; fall back to unauthenticated acceptance.
          }
        }

        setLoading(false);
      } catch (err: unknown) {
        const apiErr = err as { response?: { data?: { message?: string } } };
        setError(
          apiErr?.response?.data?.message || 'Invalid, revoked, or expired invitation link.',
        );
        setLoading(false);
      }
    };
    fetchInviteAndSession();
  }, [token]);

  const normalizedInviteEmail = (invitation?.email ?? '').trim().toLowerCase();
  const normalizedSignedInEmail = (signedInEmail ?? '').trim().toLowerCase();
  const isAuthenticated = normalizedSignedInEmail.length > 0;
  const authenticatedEmailMatches =
    isAuthenticated &&
    (normalizedInviteEmail.length === 0 || normalizedSignedInEmail === normalizedInviteEmail);
  const authenticatedEmailMismatch =
    isAuthenticated &&
    normalizedInviteEmail.length > 0 &&
    normalizedSignedInEmail !== normalizedInviteEmail;

  const isOrgInvitation = Boolean(invitation?.is_organization_invitation);
  const orgName = invitation?.organization_name || 'your organization';
  const providerName = invitation?.provider_name || invitation?.salon_name || null;
  const primaryTitle = isOrgInvitation ? orgName : providerName || 'TYBUEL';

  const handleDecline = () => router.push('/');

  // Never silently adopt whatever session happens to be open: switching
  // accounts clears the ambient session so acceptance runs as the invited
  // identity (or a fresh account) instead.
  const handleSwitchAccount = async () => {
    try {
      await apiClient.logout();
    } catch {
      // Clearing locally is enough even if the server call fails.
    }
    localStorage.removeItem('auth_token');
    localStorage.removeItem('provider_id');
    localStorage.removeItem('organization_id');
    localStorage.removeItem('location_id');
    setSignedInEmail(null);
    window.location.reload();
  };

  const handleAuthenticatedAccept = async () => {
    setError('');
    setSubmitting(true);
    try {
      await apiClient.acceptInvitation(token, {});
      setShowSuccess(true);
    } catch (err: unknown) {
      const apiErr = err as { response?: { data?: { message?: string } } };
      setError(apiErr?.response?.data?.message || 'Failed to accept invitation.');
      setSubmitting(false);
    }
  };

  const handleAccept = () => {
    if (authenticatedEmailMatches) {
      handleAuthenticatedAccept();
      return;
    }
    setShowRegistration(true);
  };

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    setError('');
    setSubmitting(true);

    try {
      await apiClient.acceptInvitation(token, { name, email, password });
      setShowSuccess(true);
    } catch (err: unknown) {
      const apiErr = err as { response?: { data?: { message?: string } } };
      setError(apiErr?.response?.data?.message || 'Failed to accept invitation.');
      setSubmitting(false);
    }
  };

  const handleContinue = async () => {
    // Business workforce invitation: land in the inviting business workspace.
    const workspaceSlug = invitation?.provider_slug || null;
    if (!isOrgInvitation && workspaceSlug) {
      const target = `/${workspaceSlug}/dashboard`;
      if (isAuthenticated) {
        router.push(target);
        return;
      }
      // Fresh acceptance has no session yet — continue through login and
      // return straight into the inviting workspace afterwards.
      router.push(`/login?returnTo=${encodeURIComponent(target)}`);
      return;
    }
    if (isAuthenticated && isOrgInvitation) {
      try {
        const me = await apiClient.getCurrentUser();
        router.push(resolveLandingRoute(me));
      } catch {
        router.push('/dashboard');
      }
      return;
    }
    router.push('/login');
  };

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
        <div className="absolute top-6 right-6">
          <ThemeToggleButton size="sm" />
        </div>
        <div className="bg-panel border border-edge rounded-2xl p-8 max-w-md w-full text-center shadow-xl">
          <XCircle className="w-12 h-12 text-bad mx-auto mb-4" />
          <p className="text-bad font-medium mb-2">This invitation is no longer available</p>
          <p className="text-ink-soft text-sm mb-6">{error}</p>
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
        <div className="absolute top-6 right-6">
          <ThemeToggleButton size="sm" />
        </div>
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
            Welcome to <span className="text-brand-ink font-semibold">{primaryTitle}</span>.
          </p>
          {isOrgInvitation ? (
            <div className="text-ink-soft text-sm mb-6 space-y-1">
              <p>
                Organization role:{' '}
                <span className="text-brand-ink font-semibold">
                  {organizationRoleLabel(invitation?.organization_role)}
                </span>
              </p>
              {providerName && (
                <p>
                  Provider access at{' '}
                  <span className="text-ink font-medium">{providerName}</span>:{' '}
                  <span className="text-brand-ink font-semibold">
                    {providerRoleLabel(invitation?.role)}
                  </span>
                </p>
              )}
            </div>
          ) : (
            <p className="text-ink-soft text-sm mb-6">
              Your TYBUEL account is ready and you&apos;ve joined the team as{' '}
              <span className="text-brand-ink font-semibold capitalize">{invitation?.role}</span>.
            </p>
          )}
          <button
            onClick={handleContinue}
            className="w-full bg-brand-gradient text-on-brand font-semibold rounded-xl px-4 py-3.5 hover:brightness-110 transition-all shadow-lg shadow-brand/25 cursor-pointer"
          >
            Continue to TYBUEL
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
              <span className="text-ink-soft text-sm font-medium">{primaryTitle}</span>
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
                  Let&apos;s get your
                  <br />
                  <span className="bg-gradient-to-r from-brand-lilac via-brand-orchid to-brand-vivid bg-clip-text text-transparent">
                    account ready
                  </span>
                </h2>
              </motion.div>
            </div>
          </div>
        </div>

        <div className="w-full lg:w-[50%] flex flex-col justify-between relative z-10 p-6 sm:p-10 bg-canvas">
          <div className="flex items-center justify-between">
            <div className="lg:hidden">
              <TybuelLogo size="sm" />
            </div>
            <div className="hidden lg:block" />
            <ThemeToggleButton size="sm" />
          </div>

          <div className="max-w-[440px] w-full mx-auto my-auto py-8">
            <div className="mb-8 text-center lg:text-left">
              <h1 className="font-display text-2xl sm:text-3xl font-bold text-ink tracking-tight mb-2">
                Accept Invitation
              </h1>
              <p className="text-ink-soft text-sm">
                Create a new account or enter your existing TYBUEL password to join{' '}
                <span className="text-ink font-medium">{primaryTitle}</span>.
              </p>
            </div>

            {error && (
              <div className="mb-6 p-4 bg-bad/10 border border-bad/25 rounded-xl text-bad text-sm">
                {error}
              </div>
            )}

            <form onSubmit={handleSubmit} className="space-y-5">
              <div>
                <label className="block text-xs font-semibold uppercase tracking-wider text-ink-soft font-mono mb-2">
                  Email
                </label>
                <div className="relative">
                  <input
                    type="email"
                    value={email}
                    onChange={(e) => setEmail(e.target.value)}
                    readOnly={Boolean(invitation?.email)}
                    placeholder="jane@example.com"
                    required
                    className={fieldClass}
                  />
                  {invitation?.email && (
                    <div className="mt-1.5 text-ok text-xs flex items-center gap-1">
                      <CheckCircle className="w-3.5 h-3.5" />
                      <span>Invitation email locked to {invitation.email}</span>
                    </div>
                  )}
                </div>
              </div>

              <div>
                <label className="block text-xs font-semibold uppercase tracking-wider text-ink-soft font-mono mb-2">
                  Your name
                </label>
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
                <label className="block text-xs font-semibold uppercase tracking-wider text-ink-soft font-mono mb-2">
                  Password
                </label>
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
                {submitting ? 'Submitting...' : 'Accept invitation'}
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

  const getRoleHeadline = () => {
    if (isOrgInvitation) {
      return `You're invited to ${orgName}`;
    }
    switch (invitation?.role) {
      case 'manager':
        return "You're joining as a Manager";
      case 'receptionist':
        return "You're joining as a Receptionist";
      default:
        return "You're invited";
    }
  };

  const locationLabels: string[] = [];
  if (invitation?.locations && invitation.locations.length > 0) {
    for (const loc of invitation.locations) {
      locationLabels.push(loc.name);
    }
  } else if (invitation?.location) {
    locationLabels.push(invitation.location);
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
            <span className="text-ink-soft text-base font-semibold tracking-tight">
              {primaryTitle}
            </span>
          </div>

          <div>
            <motion.div
              initial={{ opacity: 0, y: 30 }}
              animate={{ opacity: 1, y: 0 }}
              transition={{ delay: 0.25, duration: 0.7 }}
            >
              <p className="text-brand-orchid text-xs font-semibold tracking-[0.28em] uppercase mb-5 font-mono">
                Invitation
              </p>
              <h2 className="font-display text-4xl xl:text-5xl font-bold text-ink leading-tight mb-5">
                {getRoleHeadline()}
              </h2>
              <p className="text-ink-soft text-lg max-w-md">
                {isOrgInvitation
                  ? `Review your organization role${providerName ? ` and operational access at ${providerName}` : ''} before accepting.`
                  : `Join the team at ${primaryTitle} on TYBUEL and start managing your schedule with ease.`}
              </p>
            </motion.div>
          </div>
        </div>
      </div>

      <div className="w-full lg:w-1/2 flex flex-col justify-between relative z-10 p-6 sm:p-8 lg:p-14 bg-canvas">
        <div className="flex items-center justify-between">
          <div className="lg:hidden">
            <TybuelLogo size="sm" />
          </div>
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
              <Building2 className="w-8 h-8 text-brand-ink" />
            </div>
            <h1 className="font-display text-3xl font-bold text-ink mb-2">{getRoleHeadline()}</h1>
            <p className="text-ink-soft text-base">
              Join <span className="text-brand-ink font-semibold">{primaryTitle}</span>
            </p>
          </div>

          {error && (
            <div className="mb-6 p-4 bg-bad/10 border border-bad/25 rounded-xl text-bad text-sm">
              {error}
            </div>
          )}

          {authenticatedEmailMismatch && (
            <div className="mb-6 p-4 bg-amber-500/10 border border-amber-500/25 rounded-xl text-amber-400 text-sm flex items-start gap-2.5">
              <AlertCircle className="w-4 h-4 shrink-0 mt-0.5" />
              <span>
                You are signed in as <span className="font-semibold">{signedInEmail}</span>, but
                this invitation was sent to{' '}
                <span className="font-semibold">{invitation?.email}</span>. Sign out or open this
                link in a private window to accept with the invited account.
              </span>
            </div>
          )}

          <div className="bg-panel border border-edge rounded-3xl p-7 sm:p-8 mb-8 shadow-lg space-y-6">
            {isOrgInvitation && (
              <div className="flex items-start gap-4">
                <div className="w-12 h-12 rounded-2xl bg-brand/12 border border-brand/25 flex items-center justify-center flex-shrink-0">
                  <Shield className="w-6 h-6 text-brand-ink" />
                </div>
                <div className="flex-1">
                  <p className="text-ink-soft font-medium mb-1 text-xs uppercase font-mono">
                    Organization membership
                  </p>
                  <p className="text-ink font-semibold text-base">{orgName}</p>
                  <p className="text-brand-ink font-display font-bold text-lg">
                    {organizationRoleLabel(invitation?.organization_role)}
                  </p>
                </div>
              </div>
            )}

            {(providerName || !isOrgInvitation) && (
              <div className="flex items-start gap-4">
                <div className="w-12 h-12 rounded-2xl bg-brand/12 border border-brand/25 flex items-center justify-center flex-shrink-0">
                  <User className="w-6 h-6 text-brand-ink" />
                </div>
                <div className="flex-1">
                  <p className="text-ink-soft font-medium mb-1 text-xs uppercase font-mono">
                    {isOrgInvitation ? 'Provider operational access' : 'Your role'}
                  </p>
                  {providerName && (
                    <p className="text-ink font-semibold text-base">{providerName}</p>
                  )}
                  <p className="text-brand-ink font-display font-bold text-lg">
                    {providerRoleLabel(invitation?.role)}
                    {invitation?.authority_scope
                      ? ` · ${authorityScopeLabel(invitation.authority_scope)}`
                      : ''}
                  </p>
                </div>
              </div>
            )}

            {(locationLabels.length > 0 || invitation?.authority_scope === 'provider_wide') && (
              <div className="flex items-start gap-4">
                <div className="w-12 h-12 rounded-2xl bg-brand/12 border border-brand/25 flex items-center justify-center flex-shrink-0">
                  <MapPin className="w-6 h-6 text-brand-ink" />
                </div>
                <div className="flex-1">
                  <p className="text-ink-soft font-medium mb-1 text-xs uppercase font-mono">
                    Location access
                  </p>
                  {invitation?.authority_scope === 'provider_wide' ? (
                    <p className="text-ink text-sm font-semibold">
                      All locations within this Provider
                    </p>
                  ) : (
                    <p className="text-ink text-sm font-semibold">{locationLabels.join(', ')}</p>
                  )}
                </div>
              </div>
            )}

            {authenticatedEmailMatches && (
              <div className="border-t border-edge-soft pt-4 text-xs text-ink-soft space-y-3">
                <div className="flex items-center gap-2">
                  <CheckCircle className="w-4 h-4 text-emerald-400 shrink-0" />
                  <span>
                    Signed in as <span className="font-medium text-ink">{signedInEmail}</span> —
                    accepting will join THIS account
                    {normalizedInviteEmail.length === 0
                      ? ' (this link is not addressed to a specific email).'
                      : ' (this invitation was sent to this address).'}
                  </span>
                </div>
                <button
                  onClick={handleSwitchAccount}
                  disabled={submitting}
                  className="underline text-brand-ink hover:text-ink transition-colors cursor-pointer disabled:opacity-50"
                >
                  Use a different account
                </button>
              </div>
            )}
          </div>

          <div className="flex gap-4">
            <button
              onClick={handleAccept}
              disabled={submitting || authenticatedEmailMismatch}
              className="flex-1 bg-brand-gradient text-on-brand font-semibold rounded-2xl px-6 py-4 hover:brightness-110 transition-all shadow-lg shadow-brand/25 flex justify-center items-center gap-2.5 text-base cursor-pointer disabled:opacity-50 disabled:cursor-not-allowed"
            >
              {submitting
                ? 'Accepting...'
                : isAuthenticated
                  ? `Accept as ${signedInEmail}`
                  : 'Accept invitation'}
              {!submitting && <ArrowRight className="w-5 h-5" />}
            </button>
            <button
              onClick={handleDecline}
              disabled={submitting}
              className="flex-1 bg-panel border border-edge text-ink-soft font-semibold rounded-2xl px-6 py-4 hover:bg-panel-2 hover:text-ink transition-all text-base cursor-pointer disabled:opacity-50"
            >
              Decline
            </button>
          </div>

          {invitation?.email && (
            <div className="mt-8 text-center">
              <p className="text-ink-soft text-sm">
                This invitation was sent to{' '}
                <span className="text-brand-ink font-semibold">{invitation.email}</span>
              </p>
            </div>
          )}
        </motion.div>

        <div className="text-center">
          <p className="text-ink-mute text-xs font-mono">TYBUEL &middot; EOXY STUDIO</p>
        </div>
      </div>
    </div>
  );
}
