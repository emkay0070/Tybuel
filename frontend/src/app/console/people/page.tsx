'use client';

import { useEffect, useMemo, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import {
  Users,
  Mail,
  Crown,
  Shield,
  User as UserIcon,
  MoreVertical,
  Loader2,
  UserX,
  Plus,
  Building2,
  MapPin,
  Briefcase,
  ChevronDown,
  ChevronUp,
  IdCard,
  KeyRound,
  RefreshCw,
  Copy,
  Check,
  Link2,
  Send,
  Ban,
  Clock,
} from 'lucide-react';
import { apiClient } from '@/lib/api-client';
import { useOrganizationConsole } from '@/hooks/useOrganizationConsole';
import {
  ConfirmDialog,
  Dialog,
  DialogBody,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from '@/components/ui/select';
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuLabel,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import {
  authorityScopeLabel,
  extractUserIdFromWorkforceKey,
  isOrganizationAdmin,
  memberInitials,
  organizationRoleLabel,
  providerRoleLabel,
  specialistAssignmentRoleLabel,
  specialistAssignmentStatusLabel,
  workforceIdentityLabel,
  type CreateOrganizationInvitationRequest,
  type GrantProviderAccessRequest,
  type OrganizationAssignableRole,
  type OrganizationInvitation,
  type OrganizationLocationEntry,
  type OrganizationProvider,
  type ProviderAuthorityScope,
  type ProviderOperationalRole,
  type UpdateProviderAccessRequest,
  type WorkforcePerson,
  type WorkforceProviderAccess,
} from '@/lib/organization';

const PROVIDER_ROLES: ProviderOperationalRole[] = ['owner', 'manager', 'staff', 'receptionist'];

/**
 * Unified Organization Workforce Directory.
 *
 * Sourced from `GET /v1/organization/people/workforce`, which returns everyone
 * across the Organization's governance layer (OrganizationMembership) and its
 * owned Providers (ProviderUser, Staff, SpecialistAssignment) without merging
 * independent permission layers.
 */
export default function ConsolePeoplePage() {
  const queryClient = useQueryClient();

  const { data: consoleData } = useOrganizationConsole();
  const canManage = isOrganizationAdmin(consoleData?.context);
  const isCallerOwner = consoleData?.context?.is_owner === true;

  const {
    data: workforceData,
    isLoading,
    isError,
    refetch: refetchWorkforce,
  } = useQuery({
    queryKey: ['organization', 'people', 'workforce'],
    queryFn: () => apiClient.getOrganizationWorkforce(),
    retry: false,
  });

  const { data: providersData } = useQuery({
    queryKey: ['organization', 'providers'],
    queryFn: () => apiClient.getOrganizationProviders(),
    enabled: canManage,
    retry: false,
  });

  const { data: locationsData } = useQuery({
    queryKey: ['organization', 'locations'],
    queryFn: () => apiClient.getOrganizationLocations(),
    enabled: canManage,
    retry: false,
  });

  const {
    data: invitationsData,
    isLoading: isInvitationsLoading,
    isError: isInvitationsError,
    refetch: refetchInvitations,
  } = useQuery({
    queryKey: ['organization', 'invitations'],
    queryFn: () => apiClient.getOrganizationInvitations(),
    enabled: canManage,
    retry: false,
  });

  const people: WorkforcePerson[] = useMemo(
    () => workforceData?.people ?? [],
    [workforceData?.people],
  );
  const providers: OrganizationProvider[] = useMemo(
    () => providersData?.providers ?? [],
    [providersData?.providers],
  );
  const allLocations: OrganizationLocationEntry[] = useMemo(
    () => locationsData?.locations ?? [],
    [locationsData?.locations],
  );

  // Track provider_user_id returned by POST /v1/organization/providers/{provider}/users
  // during this session when workforce() omits provider_user_id.
  const [sessionProviderUserIds, setSessionProviderUserIds] = useState<Record<string, string>>({});

  const ownerCountByProviderId = useMemo(() => {
    const counts = new Map<string, number>();
    for (const person of people) {
      for (const access of person.provider_access) {
        if (access.role === 'owner') {
          counts.set(access.provider_id, (counts.get(access.provider_id) ?? 0) + 1);
        }
      }
    }
    return counts;
  }, [people]);

  const [notice, setNotice] = useState<{ variant: 'success' | 'error'; message: string } | null>(
    null,
  );

  // Organization membership modals
  const [removeTarget, setRemoveTarget] = useState<WorkforcePerson | null>(null);
  const [isAddOpen, setIsAddOpen] = useState(false);
  const [addEmail, setAddEmail] = useState('');
  const [addRole, setAddRole] = useState<OrganizationAssignableRole>('org_member');
  const [addFormError, setAddFormError] = useState<string | null>(null);

  // Grant Provider access modal (C4B POST)
  const [grantTarget, setGrantTarget] = useState<WorkforcePerson | null>(null);
  const [grantProviderId, setGrantProviderId] = useState<string>('');
  const [grantRole, setGrantRole] = useState<ProviderOperationalRole>('staff');
  const [grantScope, setGrantScope] = useState<ProviderAuthorityScope>('location_scoped');
  const [grantLocationIds, setGrantLocationIds] = useState<string[]>([]);
  const [grantError, setGrantError] = useState<string | null>(null);

  // Edit Provider access modal (C4B PATCH)
  const [editTarget, setEditTarget] = useState<{
    person: WorkforcePerson;
    access: WorkforceProviderAccess;
    providerUserId: string;
  } | null>(null);
  const [editRole, setEditRole] = useState<ProviderOperationalRole>('staff');
  const [editScope, setEditScope] = useState<ProviderAuthorityScope>('location_scoped');
  const [editLocationIds, setEditLocationIds] = useState<string[]>([]);
  const [editError, setEditError] = useState<string | null>(null);

  // Sync Locations modal (C4B PUT)
  const [locationsTarget, setLocationsTarget] = useState<{
    person: WorkforcePerson;
    access: WorkforceProviderAccess;
    providerUserId: string;
  } | null>(null);
  const [syncLocationIds, setSyncLocationIds] = useState<string[]>([]);
  const [syncLocationsError, setSyncLocationsError] = useState<string | null>(null);

  // Revoke Provider access dialog (C4B DELETE)
  const [revokeTarget, setRevokeTarget] = useState<{
    person: WorkforcePerson;
    access: WorkforceProviderAccess;
    providerUserId: string;
  } | null>(null);

  useEffect(() => {
    if (!notice) return;
    const timer = window.setTimeout(() => setNotice(null), notice.variant === 'error' ? 7000 : 4500);
    return () => window.clearTimeout(timer);
  }, [notice]);

  const refreshDirectory = () => {
    queryClient.invalidateQueries({ queryKey: ['organization', 'people', 'workforce'] });
    queryClient.invalidateQueries({ queryKey: ['organization', 'members'] });
    queryClient.invalidateQueries({ queryKey: ['organization', 'people', 'provider-access'] });
  };

  // ---------------------------------------------------------------------------
  // Organization Invitations (M3-E2)
  // ---------------------------------------------------------------------------

  const invitations: OrganizationInvitation[] = useMemo(
    () => invitationsData?.invitations ?? [],
    [invitationsData?.invitations],
  );
  const locationNameById = useMemo(() => {
    const map = new Map<string, string>();
    for (const loc of allLocations) {
      if (loc.name) map.set(loc.id, loc.name);
    }
    return map;
  }, [allLocations]);

  const [sessionJoinUrls, setSessionJoinUrls] = useState<Record<string, string>>({});
  const [nowMs] = useState<number>(() => Date.now());
  const [copiedId, setCopiedId] = useState<string | null>(null);
  const [isInviteOpen, setIsInviteOpen] = useState(false);
  const [inviteEmail, setInviteEmail] = useState('');
  const [inviteOrgRole, setInviteOrgRole] = useState<OrganizationAssignableRole>('org_member');
  const [inviteWithProvider, setInviteWithProvider] = useState(false);
  const [inviteProviderId, setInviteProviderId] = useState('');
  const [inviteProviderRole, setInviteProviderRole] = useState<ProviderOperationalRole>('staff');
  const [inviteScope, setInviteScope] = useState<ProviderAuthorityScope>('location_scoped');
  const [inviteLocationIds, setInviteLocationIds] = useState<string[]>([]);
  const [inviteFormError, setInviteFormError] = useState<string | null>(null);
  const [createdInviteLink, setCreatedInviteLink] = useState<{
    id: string;
    email: string;
    joinUrl: string;
  } | null>(null);
  const [revokeInviteTarget, setRevokeInviteTarget] = useState<OrganizationInvitation | null>(null);

  const locationsForInviteProvider = useMemo(
    () => allLocations.filter((loc) => loc.provider_id === inviteProviderId),
    [allLocations, inviteProviderId],
  );

  const copyJoinUrl = async (id: string, url: string) => {
    try {
      await navigator.clipboard.writeText(url);
      setCopiedId(id);
      window.setTimeout(() => setCopiedId((curr) => (curr === id ? null : curr)), 2000);
    } catch {
      setNotice({ variant: 'error', message: 'Could not copy link to clipboard.' });
    }
  };

  const openInviteDialog = () => {
    setInviteEmail('');
    setInviteOrgRole('org_member');
    setInviteWithProvider(false);
    setInviteProviderId(providers[0]?.id ?? '');
    setInviteProviderRole('staff');
    setInviteScope('location_scoped');
    setInviteLocationIds([]);
    setInviteFormError(null);
    setCreatedInviteLink(null);
    setIsInviteOpen(true);
  };

  const closeInviteDialog = () => {
    setIsInviteOpen(false);
    setInviteFormError(null);
    setCreatedInviteLink(null);
  };

  const createInviteMutation = useMutation({
    mutationFn: (payload: CreateOrganizationInvitationRequest) =>
      apiClient.createOrganizationInvitation(payload),
    onSuccess: (res) => {
      setSessionJoinUrls((prev) => ({
        ...prev,
        [res.invitation.id]: res.join_url,
      }));
      setCreatedInviteLink({
        id: res.invitation.id,
        email: res.invitation.email ?? inviteEmail.trim().toLowerCase(),
        joinUrl: res.join_url,
      });
      queryClient.invalidateQueries({ queryKey: ['organization', 'invitations'] });
    },
    onError: (error) => {
      setInviteFormError(extractErrorMessage(error, 'Could not create invitation.'));
    },
  });

  const submitInvitePerson = (event: React.FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    if (createInviteMutation.isPending) return;

    const email = inviteEmail.trim().toLowerCase();
    if (!email || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
      setInviteFormError('Enter a valid email address.');
      return;
    }

    if (inviteWithProvider) {
      if (!inviteProviderId) {
        setInviteFormError('Select a Provider or disable Provider access.');
        return;
      }
      if (inviteScope === 'location_scoped' && inviteLocationIds.length === 0) {
        setInviteFormError('Select at least one Location for location-scoped access.');
        return;
      }
    }

    const payload: CreateOrganizationInvitationRequest = {
      email,
      organization_role: inviteOrgRole,
      ...(inviteWithProvider
        ? {
            provider_id: inviteProviderId,
            provider_role: inviteProviderRole,
            authority_scope: inviteScope,
            ...(inviteScope === 'location_scoped' ? { location_ids: inviteLocationIds } : {}),
          }
        : {}),
    };

    setInviteFormError(null);
    createInviteMutation.mutate(payload);
  };

  const resendInviteMutation = useMutation({
    mutationFn: (invitationId: string) => apiClient.resendOrganizationInvitation(invitationId),
    onSuccess: (res) => {
      setSessionJoinUrls((prev) => ({
        ...prev,
        [res.invitation.id]: res.join_url,
      }));
      queryClient.invalidateQueries({ queryKey: ['organization', 'invitations'] });
      setNotice({
        variant: 'success',
        message: 'New invitation link generated and ready to copy.',
      });
    },
    onError: (error) => {
      setNotice({
        variant: 'error',
        message: extractErrorMessage(error, 'Could not resend invitation.'),
      });
    },
  });

  const revokeInviteMutation = useMutation({
    mutationFn: (invitationId: string) => apiClient.revokeOrganizationInvitation(invitationId),
    onSuccess: () => {
      setRevokeInviteTarget(null);
      queryClient.invalidateQueries({ queryKey: ['organization', 'invitations'] });
      setNotice({
        variant: 'success',
        message: 'Invitation revoked.',
      });
    },
    onError: (error) => {
      setRevokeInviteTarget(null);
      setNotice({
        variant: 'error',
        message: extractErrorMessage(error, 'Could not revoke invitation.'),
      });
    },
  });

  // ---------------------------------------------------------------------------
  // Organization Membership Mutations (M3-B preserved)
  // ---------------------------------------------------------------------------

  const orgRoleMutation = useMutation({
    mutationFn: ({ membershipId, role }: { membershipId: string; role: OrganizationAssignableRole }) =>
      apiClient.updateOrganizationMemberRole(membershipId, role),
    onSuccess: (_res, vars) => {
      refreshDirectory();
      setNotice({
        variant: 'success',
        message: `Organization role updated to ${organizationRoleLabel(vars.role)}.`,
      });
    },
    onError: (error) => {
      setNotice({
        variant: 'error',
        message: extractErrorMessage(error, 'We could not update that organization role.'),
      });
    },
  });

  const orgRemoveMutation = useMutation({
    mutationFn: (membershipId: string) => apiClient.removeOrganizationMember(membershipId),
    onSuccess: () => {
      refreshDirectory();
      setRemoveTarget(null);
      setNotice({ variant: 'success', message: 'Member removed from your organization.' });
    },
    onError: (error) => {
      setRemoveTarget(null);
      setNotice({
        variant: 'error',
        message: extractErrorMessage(error, 'We could not remove that member.'),
      });
    },
  });

  const openAddForm = () => {
    setAddEmail('');
    setAddRole('org_member');
    setAddFormError(null);
    setIsAddOpen(true);
  };

  const closeAddForm = () => {
    setIsAddOpen(false);
    setAddEmail('');
    setAddRole('org_member');
    setAddFormError(null);
  };

  const addOrgMemberMutation = useMutation({
    mutationFn: (payload: { email: string; role: OrganizationAssignableRole }) =>
      apiClient.addOrganizationMember(payload),
    onSuccess: (_res, vars) => {
      refreshDirectory();
      closeAddForm();
      setNotice({
        variant: 'success',
        message: `${vars.email} was added to your organization.`,
      });
    },
    onError: (error) => {
      setAddFormError(
        extractErrorMessage(error, 'We could not add that member. Please try again.'),
      );
    },
  });

  const submitAddMember = (event: React.FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    if (addOrgMemberMutation.isPending) return;

    const email = addEmail.trim().toLowerCase();
    if (!email) {
      setAddFormError('Enter the email address of an existing TYBUEL account.');
      return;
    }
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
      setAddFormError('Enter a valid email address.');
      return;
    }

    const existingMember = people.find((person) => {
      if (!person.organization_membership) return false;
      const personEmail = (person.email || '').trim().toLowerCase();
      return personEmail.length > 0 && personEmail === email;
    });

    if (existingMember?.organization_membership) {
      setAddFormError(
        `${email} already has an organization membership — ${organizationRoleLabel(
          existingMember.organization_membership.role,
        )} (${statusLabel(existingMember.organization_membership.status)}). Use the row actions to change their role instead.`,
      );
      return;
    }

    setAddFormError(null);
    addOrgMemberMutation.mutate({ email, role: addRole });
  };

  // ---------------------------------------------------------------------------
  // Provider Access Mutations (M3-C4B)
  // ---------------------------------------------------------------------------

  const openGrantDialog = (person: WorkforcePerson) => {
    const assignedIds = new Set(person.provider_access.map((a) => a.provider_id));
    const availableProviders = providers.filter((p) => !assignedIds.has(p.id));
    const firstProviderId = availableProviders[0]?.id ?? '';

    setGrantTarget(person);
    setGrantProviderId(firstProviderId);
    setGrantRole('staff');
    setGrantScope('location_scoped');
    setGrantLocationIds([]);
    setGrantError(null);
  };

  const closeGrantDialog = () => {
    setGrantTarget(null);
    setGrantProviderId('');
    setGrantRole('staff');
    setGrantScope('location_scoped');
    setGrantLocationIds([]);
    setGrantError(null);
  };

  const grantMutation = useMutation({
    mutationFn: ({
      providerId,
      payload,
    }: {
      providerId: string;
      payload: GrantProviderAccessRequest;
    }) => apiClient.grantOrganizationProviderAccess(providerId, payload),
    onSuccess: (res) => {
      const pu = res.provider_user;
      setSessionProviderUserIds((prev) => ({
        ...prev,
        [`${pu.user_id}:${pu.provider_id}`]: pu.id,
      }));
      refreshDirectory();
      closeGrantDialog();
      setNotice({
        variant: 'success',
        message: 'Provider operational access granted.',
      });
    },
    onError: (error) => {
      setGrantError(extractErrorMessage(error, 'Could not grant provider access.'));
    },
  });

  const submitGrantAccess = (event: React.FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    if (!grantTarget || grantMutation.isPending) return;

    const userId = extractUserIdFromWorkforceKey(grantTarget.id);
    if (userId === null) {
      setGrantError('Only authenticated User accounts can receive Provider operational access.');
      return;
    }
    if (!grantProviderId) {
      setGrantError('Select a Provider.');
      return;
    }

    const payload: GrantProviderAccessRequest = {
      user_id: userId,
      role: grantRole,
      authority_scope: grantScope,
      ...(grantScope === 'location_scoped' ? { location_ids: grantLocationIds } : {}),
    };

    setGrantError(null);
    grantMutation.mutate({ providerId: grantProviderId, payload });
  };

  const openEditDialog = (
    person: WorkforcePerson,
    access: WorkforceProviderAccess,
    providerUserId: string,
  ) => {
    setEditTarget({ person, access, providerUserId });
    setEditRole((PROVIDER_ROLES.includes(access.role as ProviderOperationalRole)
      ? access.role
      : 'staff') as ProviderOperationalRole);
    setEditScope(
      access.authority_scope === 'provider_wide' ? 'provider_wide' : 'location_scoped',
    );
    setEditLocationIds(access.locations.map((l) => l.id));
    setEditError(null);
  };

  const closeEditDialog = () => {
    setEditTarget(null);
    setEditError(null);
  };

  const updateProviderAccessMutation = useMutation({
    mutationFn: ({
      providerId,
      providerUserId,
      payload,
    }: {
      providerId: string;
      providerUserId: string;
      payload: UpdateProviderAccessRequest;
    }) => apiClient.updateOrganizationProviderAccess(providerId, providerUserId, payload),
    onSuccess: () => {
      refreshDirectory();
      closeEditDialog();
      setNotice({
        variant: 'success',
        message: 'Provider operational access updated.',
      });
    },
    onError: (error) => {
      setEditError(extractErrorMessage(error, 'Could not update provider access.'));
    },
  });

  const submitEditAccess = (event: React.FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    if (!editTarget || updateProviderAccessMutation.isPending) return;

    const payload: UpdateProviderAccessRequest = {
      role: editRole,
      authority_scope: editScope,
      ...(editScope === 'location_scoped' ? { location_ids: editLocationIds } : {}),
    };

    setEditError(null);
    updateProviderAccessMutation.mutate({
      providerId: editTarget.access.provider_id,
      providerUserId: editTarget.providerUserId,
      payload,
    });
  };

  const openLocationsDialog = (
    person: WorkforcePerson,
    access: WorkforceProviderAccess,
    providerUserId: string,
  ) => {
    setLocationsTarget({ person, access, providerUserId });
    setSyncLocationIds(access.locations.map((l) => l.id));
    setSyncLocationsError(null);
  };

  const closeLocationsDialog = () => {
    setLocationsTarget(null);
    setSyncLocationsError(null);
  };

  const syncLocationsMutation = useMutation({
    mutationFn: ({
      providerId,
      providerUserId,
      locationIds,
    }: {
      providerId: string;
      providerUserId: string;
      locationIds: string[];
    }) => apiClient.syncOrganizationProviderAccessLocations(providerId, providerUserId, locationIds),
    onSuccess: () => {
      refreshDirectory();
      closeLocationsDialog();
      setNotice({
        variant: 'success',
        message: 'Location assignments updated.',
      });
    },
    onError: (error) => {
      setSyncLocationsError(extractErrorMessage(error, 'Could not update location assignments.'));
    },
  });

  const submitSyncLocations = (event: React.FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    if (!locationsTarget || syncLocationsMutation.isPending) return;

    setSyncLocationsError(null);
    syncLocationsMutation.mutate({
      providerId: locationsTarget.access.provider_id,
      providerUserId: locationsTarget.providerUserId,
      locationIds: syncLocationIds,
    });
  };

  const revokeProviderAccessMutation = useMutation({
    mutationFn: ({
      providerId,
      providerUserId,
    }: {
      providerId: string;
      providerUserId: string;
    }) => apiClient.revokeOrganizationProviderAccess(providerId, providerUserId),
    onSuccess: () => {
      refreshDirectory();
      setRevokeTarget(null);
      setNotice({
        variant: 'success',
        message: 'Provider operational access revoked.',
      });
    },
    onError: (error) => {
      setRevokeTarget(null);
      setNotice({
        variant: 'error',
        message: extractErrorMessage(error, 'Could not revoke provider access.'),
      });
    },
  });

  const [transferTarget, setTransferTarget] = useState<WorkforcePerson | null>(null);

  const transferOwnershipMutation = useMutation({
    mutationFn: (membershipId: string) =>
      apiClient.transferOrganizationOwnership({ membership_id: membershipId }),
    onSuccess: (_res, _membershipId) => {
      queryClient.invalidateQueries({ queryKey: ['organization', 'console'] });
      queryClient.invalidateQueries({ queryKey: ['organization', 'people', 'workforce'] });
      queryClient.invalidateQueries({ queryKey: ['organization', 'members'] });
      setTransferTarget(null);
      setNotice({
        variant: 'success',
        message: 'Organization ownership transferred successfully.',
      });
    },
    onError: (error) => {
      setTransferTarget(null);
      setNotice({
        variant: 'error',
        message: extractErrorMessage(error, 'Could not transfer organization ownership.'),
      });
    },
  });

  const mutatingMembershipId: string | null = orgRoleMutation.isPending
    ? orgRoleMutation.variables?.membershipId ?? null
    : orgRemoveMutation.isPending
      ? orgRemoveMutation.variables ?? null
      : null;

  const changeOrgRole = (person: WorkforcePerson, role: OrganizationAssignableRole) => {
    const membership = person.organization_membership;
    if (!membership || membership.is_designated_owner) return;
    orgRoleMutation.mutate({ membershipId: membership.membership_id, role });
  };

  // Sort: Designated Owner -> Org Admin -> Org Member -> Non-member workforce; then by name.
  const ordered = useMemo(() => {
    const rank = (person: WorkforcePerson) => {
      const m = person.organization_membership;
      if (!m) return 3;
      if (m.is_designated_owner || m.role === 'org_owner') return 0;
      if (m.role === 'org_admin') return 1;
      return 2;
    };

    return [...people].sort((a, b) => {
      const byRank = rank(a) - rank(b);
      if (byRank !== 0) return byRank;
      const nameA = (a.name || a.email || a.id).toLowerCase();
      const nameB = (b.name || b.email || b.id).toLowerCase();
      return nameA.localeCompare(nameB);
    });
  }, [people]);

  const grantableProviders = useMemo(() => {
    if (!grantTarget) return [];
    const assigned = new Set(grantTarget.provider_access.map((a) => a.provider_id));
    return providers.filter((p) => !assigned.has(p.id));
  }, [grantTarget, providers]);

  const locationsForGrantProvider = useMemo(
    () => allLocations.filter((loc) => loc.provider_id === grantProviderId),
    [allLocations, grantProviderId],
  );

  const locationsForEditProvider = useMemo(
    () =>
      editTarget
        ? allLocations.filter((loc) => loc.provider_id === editTarget.access.provider_id)
        : [],
    [allLocations, editTarget],
  );

  const locationsForSyncProvider = useMemo(
    () =>
      locationsTarget
        ? allLocations.filter((loc) => loc.provider_id === locationsTarget.access.provider_id)
        : [],
    [allLocations, locationsTarget],
  );

  const editTargetIsLastOwner =
    editTarget !== null &&
    editTarget.access.role === 'owner' &&
    (ownerCountByProviderId.get(editTarget.access.provider_id) ?? 0) <= 1;

  return (
    <div className="space-y-6">
      <header className="flex items-start justify-between gap-4">
        <div>
          <h1 className="font-display text-2xl font-bold text-ink">People</h1>
          <p className="text-ink-soft text-sm mt-1">
            Organization members and operational workforce across all of your businesses.
            Organization roles, Provider access, and Location assignments are managed separately.
          </p>
        </div>
        {canManage && (
          <div className="flex flex-wrap items-center gap-2 shrink-0">
            <Button variant="secondary" size="sm" onClick={openInviteDialog}>
              <Link2 className="w-4 h-4" />
              Invite person
            </Button>
            <Button variant="primary" size="sm" onClick={openAddForm}>
              <Plus className="w-4 h-4" />
              Add member
            </Button>
          </div>
        )}
      </header>

      {notice && (
        <div
          role="status"
          className={`rounded-xl border px-4 py-3 text-sm ${
            notice.variant === 'success'
              ? 'border-emerald-500/25 bg-emerald-500/10 text-emerald-400'
              : 'border-red-500/25 bg-red-500/10 text-red-400'
          }`}
        >
          {notice.message}
        </div>
      )}

      {isLoading ? (
        <div className="bg-panel border border-edge rounded-2xl p-8 text-center">
          <p className="text-ink-soft text-sm">Loading workforce directory…</p>
        </div>
      ) : isError ? (
        <div className="bg-panel border border-edge rounded-2xl p-8 text-center space-y-3">
          <p className="text-ink-soft text-sm">
            We could not load your workforce directory right now.
          </p>
          <Button variant="secondary" size="sm" onClick={() => refetchWorkforce()}>
            <RefreshCw className="w-3.5 h-3.5" />
            Retry
          </Button>
        </div>
      ) : ordered.length === 0 ? (
        <div className="bg-panel border border-edge rounded-2xl p-10 text-center">
          <Users className="w-12 h-12 text-ink-mute/40 mx-auto mb-3" />
          <p className="text-ink font-semibold mb-1">No people yet</p>
          <p className="text-ink-soft text-sm">
            No organization members or provider workforce records were found.
          </p>
        </div>
      ) : (
        <div className="bg-panel border border-edge rounded-2xl divide-y divide-edge-soft overflow-hidden">
          {ordered.map((person) => {
            const userId = extractUserIdFromWorkforceKey(person.id);
            const assignedCount = person.provider_access.length;
            const canGrantMoreProviders =
              canManage &&
              person.identity_type === 'user' &&
              person.organization_membership?.status === 'active' &&
              userId !== null &&
              providers.length > assignedCount;

            return (
              <WorkforceRow
                key={person.id}
                person={person}
                userId={userId}
                canManage={canManage}
                isCallerOwner={isCallerOwner}
                canGrantMoreProviders={canGrantMoreProviders}
                sessionProviderUserIds={sessionProviderUserIds}
                ownerCountByProviderId={ownerCountByProviderId}
                isMutating={
                  mutatingMembershipId !== null &&
                  person.organization_membership?.membership_id === mutatingMembershipId
                }
                anyMutationPending={mutatingMembershipId !== null || transferOwnershipMutation.isPending}
                onChangeOrgRole={changeOrgRole}
                onRemoveOrgMember={setRemoveTarget}
                onTransferOwnership={setTransferTarget}
                onGrantProviderAccess={openGrantDialog}
                onEditProviderAccess={openEditDialog}
                onSyncLocations={openLocationsDialog}
                onRevokeProviderAccess={(p, access, providerUserId) =>
                  setRevokeTarget({ person: p, access, providerUserId })
                }
              />
            );
          })}
        </div>
      )}

      {canManage && (
        <section className="space-y-3 pt-2">
          <div className="flex items-center justify-between gap-3">
            <div>
              <h2 className="font-display text-lg font-semibold text-ink">Invitations</h2>
              <p className="text-xs text-ink-soft">
                Pending and recent invitations. Shareable links are available for invitations
                created or resent in this session.
              </p>
            </div>
          </div>

          {isInvitationsLoading ? (
            <div className="bg-panel border border-edge rounded-2xl p-6 text-center">
              <p className="text-ink-soft text-sm">Loading invitations…</p>
            </div>
          ) : isInvitationsError ? (
            <div className="bg-panel border border-edge rounded-2xl p-6 text-center space-y-2">
              <p className="text-ink-soft text-sm">Could not load invitations right now.</p>
              <Button variant="secondary" size="sm" onClick={() => refetchInvitations()}>
                <RefreshCw className="w-3.5 h-3.5" />
                Retry
              </Button>
            </div>
          ) : invitations.length === 0 ? (
            <div className="bg-panel border border-edge rounded-2xl p-6 text-center">
              <p className="text-ink-soft text-sm">No invitations issued yet.</p>
            </div>
          ) : (
            <div className="bg-panel border border-edge rounded-2xl divide-y divide-edge-soft overflow-hidden">
              {invitations.map((inv) => {
                const isExpiredByDate =
                  inv.status === 'pending' &&
                  inv.expires_at != null &&
                  new Date(inv.expires_at).getTime() <= nowMs;
                const displayStatus = isExpiredByDate ? 'expired' : inv.status;
                const isPending = inv.status === 'pending';
                const joinUrl = sessionJoinUrls[inv.id];
                const isMutatingInv =
                  (resendInviteMutation.isPending && resendInviteMutation.variables === inv.id) ||
                  (revokeInviteMutation.isPending && revokeInviteMutation.variables === inv.id);

                const assignedLocNames: string[] = [];
                if (inv.authority_scope === 'location_scoped') {
                  if (Array.isArray(inv.location_ids) && inv.location_ids.length > 0) {
                    for (const locId of inv.location_ids) {
                      assignedLocNames.push(locationNameById.get(locId) ?? 'Assigned location');
                    }
                  } else if (inv.location?.name) {
                    assignedLocNames.push(inv.location.name);
                  }
                }

                return (
                  <div
                    key={inv.id}
                    className="p-4 lg:p-5 flex flex-col sm:flex-row sm:items-center justify-between gap-3"
                  >
                    <div className="min-w-0 space-y-1.5">
                      <div className="flex flex-wrap items-center gap-2">
                        <span className="text-sm font-semibold text-ink truncate">
                          {inv.email || 'Open invitation'}
                        </span>
                        <InvitationStatusBadge status={displayStatus} />
                        {inv.organization_role && (
                          <span className="px-2 py-0.5 rounded-full text-[11px] font-medium bg-panel-2 border border-edge text-ink-soft">
                            Org: {organizationRoleLabel(inv.organization_role)}
                          </span>
                        )}
                      </div>

                      <div className="flex flex-wrap items-center gap-2 text-xs text-ink-soft">
                        {inv.provider_id && (
                          <span className="inline-flex items-center gap-1">
                            <Building2 className="w-3.5 h-3.5 text-ink-mute shrink-0" />
                            <span>
                              {inv.provider?.display_name || inv.provider?.slug || 'Provider'} ·{' '}
                              {providerRoleLabel(inv.role)}
                              {inv.authority_scope
                                ? ` (${authorityScopeLabel(inv.authority_scope)})`
                                : ''}
                            </span>
                          </span>
                        )}
                        {assignedLocNames.length > 0 && (
                          <span className="inline-flex items-center gap-1 text-ink-soft">
                            <MapPin className="w-3.5 h-3.5 text-ink-mute shrink-0" />
                            <span>{assignedLocNames.join(', ')}</span>
                          </span>
                        )}
                        {inv.expires_at && (
                          <span className="inline-flex items-center gap-1 text-ink-mute">
                            <Clock className="w-3.5 h-3.5 shrink-0" />
                            <span>
                              Expires {new Date(inv.expires_at).toLocaleDateString()}
                            </span>
                          </span>
                        )}
                      </div>
                    </div>

                    {isPending && (
                      <div className="flex flex-wrap items-center gap-2 shrink-0">
                        {joinUrl && !isExpiredByDate && (
                          <Button
                            type="button"
                            variant="secondary"
                            size="sm"
                            disabled={isMutatingInv}
                            onClick={() => copyJoinUrl(inv.id, joinUrl)}
                          >
                            {copiedId === inv.id ? (
                              <>
                                <Check className="w-3.5 h-3.5 text-emerald-400" />
                                Copied
                              </>
                            ) : (
                              <>
                                <Copy className="w-3.5 h-3.5" />
                                Copy link
                              </>
                            )}
                          </Button>
                        )}
                        <Button
                          type="button"
                          variant="secondary"
                          size="sm"
                          disabled={isMutatingInv || resendInviteMutation.isPending}
                          onClick={() => resendInviteMutation.mutate(inv.id)}
                        >
                          <Send className="w-3.5 h-3.5" />
                          Resend
                        </Button>
                        <Button
                          type="button"
                          variant="secondary"
                          size="sm"
                          disabled={isMutatingInv || revokeInviteMutation.isPending}
                          onClick={() => setRevokeInviteTarget(inv)}
                          className="text-red-400 hover:text-red-300"
                        >
                          <Ban className="w-3.5 h-3.5" />
                          Revoke
                        </Button>
                      </div>
                    )}
                  </div>
                );
              })}
            </div>
          )}
        </section>
      )}

      {/* Revoke Invitation Confirm */}
      <ConfirmDialog
        open={revokeInviteTarget !== null}
        onOpenChange={(open) => {
          if (!open && !revokeInviteMutation.isPending) setRevokeInviteTarget(null);
        }}
        title="Revoke invitation?"
        description={
          revokeInviteTarget ? (
            <>
              The invitation for{' '}
              <span className="font-medium text-ink">
                {revokeInviteTarget.email || 'this person'}
              </span>{' '}
              will be revoked and its link will no longer work.
            </>
          ) : undefined
        }
        confirmLabel="Revoke invitation"
        destructive
        loading={revokeInviteMutation.isPending}
        onConfirm={() => {
          if (revokeInviteTarget) revokeInviteMutation.mutate(revokeInviteTarget.id);
        }}
      />

      {/* Invite Person Dialog (M3-E2) */}
      <Dialog
        open={isInviteOpen}
        onOpenChange={(open) => {
          if (!open && !createInviteMutation.isPending) closeInviteDialog();
        }}
      >
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Invite person</DialogTitle>
            <DialogDescription>
              Create a shareable invitation link for someone to join your organization. Provider
              operational access is optional and configured separately from their organization role.
            </DialogDescription>
          </DialogHeader>

          {createdInviteLink ? (
            <DialogBody className="space-y-4">
              <div className="rounded-xl border border-emerald-500/25 bg-emerald-500/10 p-4 space-y-2">
                <p className="text-sm font-semibold text-emerald-400">
                  Invitation ready to share
                </p>
                <p className="text-xs text-ink-soft">
                  Copy and send this link directly to{' '}
                  <span className="font-medium text-ink">{createdInviteLink.email}</span>. No
                  email is sent automatically.
                </p>
              </div>

              <div className="space-y-2">
                <label className="block text-ink text-xs font-medium">Invitation link</label>
                <div className="flex items-center gap-2">
                  <input
                    type="text"
                    readOnly
                    value={createdInviteLink.joinUrl}
                    className="flex-1 rounded-xl border border-edge bg-panel-2 px-3 py-2 text-xs text-ink font-mono select-all"
                  />
                  <Button
                    type="button"
                    variant="primary"
                    size="sm"
                    onClick={() => copyJoinUrl(createdInviteLink.id, createdInviteLink.joinUrl)}
                  >
                    {copiedId === createdInviteLink.id ? (
                      <>
                        <Check className="w-3.5 h-3.5" />
                        Copied
                      </>
                    ) : (
                      <>
                        <Copy className="w-3.5 h-3.5" />
                        Copy link
                      </>
                    )}
                  </Button>
                </div>
              </div>

              <DialogFooter>
                <Button type="button" variant="primary" size="sm" onClick={closeInviteDialog}>
                  Done
                </Button>
              </DialogFooter>
            </DialogBody>
          ) : (
            <form onSubmit={submitInvitePerson} noValidate>
              <DialogBody className="space-y-4">
                <Input
                  label="Email address"
                  type="email"
                  autoComplete="off"
                  placeholder="name@example.com"
                  value={inviteEmail}
                  onChange={(event) => {
                    setInviteEmail(event.target.value);
                    if (inviteFormError) setInviteFormError(null);
                  }}
                  disabled={createInviteMutation.isPending}
                  icon={<Mail className="w-4 h-4" />}
                />

                <div className="space-y-2">
                  <label className="block text-ink text-sm font-medium">Organization role</label>
                  <Select
                    value={inviteOrgRole}
                    onValueChange={(value) => setInviteOrgRole(value as OrganizationAssignableRole)}
                    disabled={createInviteMutation.isPending}
                  >
                    <SelectTrigger>
                      <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                      <SelectItem value="org_member">Organization Member</SelectItem>
                      <SelectItem value="org_admin">Organization Admin</SelectItem>
                    </SelectContent>
                  </Select>
                </div>

                {providers.length > 0 && (
                  <div className="rounded-xl border border-edge bg-panel-2/40 p-3.5 space-y-3">
                    <label className="flex items-center gap-2.5 text-sm font-medium text-ink cursor-pointer">
                      <input
                        type="checkbox"
                        checked={inviteWithProvider}
                        disabled={createInviteMutation.isPending}
                        onChange={(e) => {
                          setInviteWithProvider(e.target.checked);
                          if (e.target.checked && !inviteProviderId && providers[0]) {
                            setInviteProviderId(providers[0].id);
                          }
                          if (inviteFormError) setInviteFormError(null);
                        }}
                        className="rounded border-edge"
                      />
                      <span>Also grant operational access to a Provider</span>
                    </label>

                    {inviteWithProvider && (
                      <div className="space-y-3 pt-1">
                        <div className="space-y-1.5">
                          <label className="block text-ink text-xs font-medium">Provider</label>
                          <Select
                            value={inviteProviderId}
                            onValueChange={(value) => {
                              setInviteProviderId(value);
                              setInviteLocationIds([]);
                            }}
                            disabled={createInviteMutation.isPending}
                          >
                            <SelectTrigger>
                              <SelectValue placeholder="Select a provider" />
                            </SelectTrigger>
                            <SelectContent>
                              {providers.map((provider) => (
                                <SelectItem key={provider.id} value={provider.id}>
                                  {provider.display_name || provider.slug || 'Provider'}
                                </SelectItem>
                              ))}
                            </SelectContent>
                          </Select>
                        </div>

                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                          <div className="space-y-1.5">
                            <label className="block text-ink text-xs font-medium">
                              Provider role
                            </label>
                            <Select
                              value={inviteProviderRole}
                              onValueChange={(value) =>
                                setInviteProviderRole(value as ProviderOperationalRole)
                              }
                              disabled={createInviteMutation.isPending}
                            >
                              <SelectTrigger>
                                <SelectValue />
                              </SelectTrigger>
                              <SelectContent>
                                {PROVIDER_ROLES.map((role) => (
                                  <SelectItem key={role} value={role}>
                                    {providerRoleLabel(role)}
                                  </SelectItem>
                                ))}
                              </SelectContent>
                            </Select>
                          </div>

                          <div className="space-y-1.5">
                            <label className="block text-ink text-xs font-medium">
                              Authority scope
                            </label>
                            <Select
                              value={inviteScope}
                              onValueChange={(value) => {
                                const next = value as ProviderAuthorityScope;
                                setInviteScope(next);
                                if (next === 'provider_wide') setInviteLocationIds([]);
                              }}
                              disabled={createInviteMutation.isPending}
                            >
                              <SelectTrigger>
                                <SelectValue />
                              </SelectTrigger>
                              <SelectContent>
                                <SelectItem value="location_scoped">Location-scoped</SelectItem>
                                <SelectItem value="provider_wide">
                                  Provider-wide (all locations)
                                </SelectItem>
                              </SelectContent>
                            </Select>
                          </div>
                        </div>

                        {inviteScope === 'location_scoped' && (
                          <LocationChecklist
                            locations={locationsForInviteProvider}
                            selectedIds={inviteLocationIds}
                            disabled={createInviteMutation.isPending}
                            onToggle={(id) =>
                              setInviteLocationIds((prev) =>
                                prev.includes(id)
                                  ? prev.filter((item) => item !== id)
                                  : [...prev, id],
                              )
                            }
                          />
                        )}
                      </div>
                    )}
                  </div>
                )}

                {inviteFormError && (
                  <div
                    role="alert"
                    className="rounded-xl border border-red-500/25 bg-red-500/10 px-4 py-3 text-sm text-red-400"
                  >
                    {inviteFormError}
                  </div>
                )}
              </DialogBody>

              <DialogFooter>
                <Button
                  type="button"
                  variant="secondary"
                  size="sm"
                  onClick={closeInviteDialog}
                  disabled={createInviteMutation.isPending}
                >
                  Cancel
                </Button>
                <Button
                  type="submit"
                  variant="primary"
                  size="sm"
                  disabled={createInviteMutation.isPending}
                >
                  {createInviteMutation.isPending ? 'Creating…' : 'Create invitation'}
                </Button>
              </DialogFooter>
            </form>
          )}
        </DialogContent>
      </Dialog>

      {/* Remove Organization Membership Confirm */}
      <ConfirmDialog
        open={removeTarget !== null}
        onOpenChange={(open) => {
          if (!open && !orgRemoveMutation.isPending) setRemoveTarget(null);
        }}
        title="Remove from organization?"
        description={
          removeTarget ? (
            <>
              <span className="font-medium text-ink">
                {displayPersonName(removeTarget)}
              </span>{' '}
              will lose their membership of this organization and its governance role.
              <br />
              <br />
              This removes their <span className="font-medium text-ink">organization membership</span>{' '}
              only — their global User or Specialist identity is not deleted.
            </>
          ) : undefined
        }
        confirmLabel="Remove member"
        destructive
        loading={orgRemoveMutation.isPending}
        onConfirm={() => {
          const membershipId = removeTarget?.organization_membership?.membership_id;
          if (membershipId) orgRemoveMutation.mutate(membershipId);
        }}
      />

      {/* Revoke Provider Operational Access Confirm */}
      <ConfirmDialog
        open={revokeTarget !== null}
        onOpenChange={(open) => {
          if (!open && !revokeProviderAccessMutation.isPending) setRevokeTarget(null);
        }}
        title="Revoke provider access?"
        description={
          revokeTarget ? (
            <>
              <span className="font-medium text-ink">
                {displayPersonName(revokeTarget.person)}
              </span>{' '}
              will lose operational access to{' '}
              <span className="font-medium text-ink">
                {revokeTarget.access.provider_name ||
                  revokeTarget.access.provider_slug ||
                  'this provider'}
              </span>{' '}
              and any location assignments under it.
              <br />
              <br />
              Their organization membership and staff profile are not deleted.
            </>
          ) : undefined
        }
        confirmLabel="Revoke access"
        destructive
        loading={revokeProviderAccessMutation.isPending}
        onConfirm={() => {
          if (!revokeTarget) return;
          revokeProviderAccessMutation.mutate({
            providerId: revokeTarget.access.provider_id,
            providerUserId: revokeTarget.providerUserId,
          });
        }}
      />

      {/* Add Existing Organization Member Dialog */}
      <Dialog
        open={isAddOpen}
        onOpenChange={(open) => {
          if (!open && !addOrgMemberMutation.isPending) closeAddForm();
        }}
      >
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Add organization member</DialogTitle>
            <DialogDescription>
              Add an <span className="font-medium text-ink">existing TYBUEL account</span> to this
              organization. Adding organization membership does not automatically grant access to
              any Provider or Location.
            </DialogDescription>
          </DialogHeader>

          <form onSubmit={submitAddMember} noValidate>
            <DialogBody className="space-y-4">
              <Input
                label="Email address"
                type="email"
                autoComplete="off"
                placeholder="name@example.com"
                value={addEmail}
                onChange={(event) => {
                  setAddEmail(event.target.value);
                  if (addFormError) setAddFormError(null);
                }}
                disabled={addOrgMemberMutation.isPending}
                icon={<Mail className="w-4 h-4" />}
              />

              <div className="space-y-2">
                <label className="block text-ink text-sm font-medium">Organization role</label>
                <Select
                  value={addRole}
                  onValueChange={(value) => setAddRole(value as OrganizationAssignableRole)}
                  disabled={addOrgMemberMutation.isPending}
                >
                  <SelectTrigger>
                    <SelectValue />
                  </SelectTrigger>
                  <SelectContent>
                    <SelectItem value="org_admin">Organization Admin</SelectItem>
                    <SelectItem value="org_member">Organization Member</SelectItem>
                  </SelectContent>
                </Select>
                <p className="text-ink-mute text-xs">
                  Admins can manage the organization and its people; members have organization
                  access without governance rights.
                </p>
              </div>

              {addFormError && (
                <div
                  role="alert"
                  className="rounded-xl border border-red-500/25 bg-red-500/10 px-4 py-3 text-sm text-red-400"
                >
                  {addFormError}
                </div>
              )}
            </DialogBody>

            <DialogFooter>
              <Button
                type="button"
                variant="secondary"
                size="sm"
                onClick={closeAddForm}
                disabled={addOrgMemberMutation.isPending}
              >
                Cancel
              </Button>
              <Button type="submit" variant="primary" size="sm" disabled={addOrgMemberMutation.isPending}>
                {addOrgMemberMutation.isPending ? 'Adding…' : 'Add member'}
              </Button>
            </DialogFooter>
          </form>
        </DialogContent>
      </Dialog>

      {/* Grant Provider Operational Access Dialog */}
      <Dialog
        open={grantTarget !== null}
        onOpenChange={(open) => {
          if (!open && !grantMutation.isPending) closeGrantDialog();
        }}
      >
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Grant provider access</DialogTitle>
            <DialogDescription>
              Grant{' '}
              <span className="font-medium text-ink">
                {grantTarget ? displayPersonName(grantTarget) : ''}
              </span>{' '}
              operational access to a Provider. This does not change their Organization role.
            </DialogDescription>
          </DialogHeader>

          <form onSubmit={submitGrantAccess} noValidate>
            <DialogBody className="space-y-4">
              <div className="space-y-2">
                <label className="block text-ink text-sm font-medium">Provider</label>
                <Select
                  value={grantProviderId}
                  onValueChange={(value) => {
                    setGrantProviderId(value);
                    setGrantLocationIds([]);
                  }}
                  disabled={grantMutation.isPending || grantableProviders.length === 0}
                >
                  <SelectTrigger>
                    <SelectValue placeholder="Select a provider" />
                  </SelectTrigger>
                  <SelectContent>
                    {grantableProviders.map((provider) => (
                      <SelectItem key={provider.id} value={provider.id}>
                        {provider.display_name || provider.slug || 'Provider'}
                      </SelectItem>
                    ))}
                  </SelectContent>
                </Select>
              </div>

              <div className="space-y-2">
                <label className="block text-ink text-sm font-medium">Provider role</label>
                <Select
                  value={grantRole}
                  onValueChange={(value) => setGrantRole(value as ProviderOperationalRole)}
                  disabled={grantMutation.isPending}
                >
                  <SelectTrigger>
                    <SelectValue />
                  </SelectTrigger>
                  <SelectContent>
                    {PROVIDER_ROLES.map((role) => (
                      <SelectItem key={role} value={role}>
                        {providerRoleLabel(role)}
                      </SelectItem>
                    ))}
                  </SelectContent>
                </Select>
              </div>

              <div className="space-y-2">
                <label className="block text-ink text-sm font-medium">Authority scope</label>
                <Select
                  value={grantScope}
                  onValueChange={(value) => {
                    const nextScope = value as ProviderAuthorityScope;
                    setGrantScope(nextScope);
                    if (nextScope === 'provider_wide') setGrantLocationIds([]);
                  }}
                  disabled={grantMutation.isPending}
                >
                  <SelectTrigger>
                    <SelectValue />
                  </SelectTrigger>
                  <SelectContent>
                    <SelectItem value="location_scoped">Location-scoped</SelectItem>
                    <SelectItem value="provider_wide">Provider-wide (all locations)</SelectItem>
                  </SelectContent>
                </Select>
              </div>

              {grantScope === 'location_scoped' && (
                <LocationChecklist
                  locations={locationsForGrantProvider}
                  selectedIds={grantLocationIds}
                  disabled={grantMutation.isPending}
                  onToggle={(id) =>
                    setGrantLocationIds((prev) =>
                      prev.includes(id) ? prev.filter((item) => item !== id) : [...prev, id],
                    )
                  }
                />
              )}

              {grantError && (
                <div
                  role="alert"
                  className="rounded-xl border border-red-500/25 bg-red-500/10 px-4 py-3 text-sm text-red-400"
                >
                  {grantError}
                </div>
              )}
            </DialogBody>

            <DialogFooter>
              <Button
                type="button"
                variant="secondary"
                size="sm"
                onClick={closeGrantDialog}
                disabled={grantMutation.isPending}
              >
                Cancel
              </Button>
              <Button
                type="submit"
                variant="primary"
                size="sm"
                disabled={grantMutation.isPending || !grantProviderId}
              >
                {grantMutation.isPending ? 'Granting…' : 'Grant access'}
              </Button>
            </DialogFooter>
          </form>
        </DialogContent>
      </Dialog>

      {/* Edit Provider Role & Scope Dialog */}
      <Dialog
        open={editTarget !== null}
        onOpenChange={(open) => {
          if (!open && !updateProviderAccessMutation.isPending) closeEditDialog();
        }}
      >
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Edit provider access</DialogTitle>
            <DialogDescription>
              Update operational role and scope for{' '}
              <span className="font-medium text-ink">
                {editTarget ? displayPersonName(editTarget.person) : ''}
              </span>{' '}
              at{' '}
              <span className="font-medium text-ink">
                {editTarget?.access.provider_name || editTarget?.access.provider_slug || 'Provider'}
              </span>
              .
            </DialogDescription>
          </DialogHeader>

          <form onSubmit={submitEditAccess} noValidate>
            <DialogBody className="space-y-4">
              <div className="space-y-2">
                <label className="block text-ink text-sm font-medium">Provider role</label>
                <Select
                  value={editRole}
                  onValueChange={(value) => setEditRole(value as ProviderOperationalRole)}
                  disabled={updateProviderAccessMutation.isPending || editTargetIsLastOwner}
                >
                  <SelectTrigger>
                    <SelectValue />
                  </SelectTrigger>
                  <SelectContent>
                    {PROVIDER_ROLES.map((role) => (
                      <SelectItem key={role} value={role}>
                        {providerRoleLabel(role)}
                      </SelectItem>
                    ))}
                  </SelectContent>
                </Select>
                {editTargetIsLastOwner && (
                  <p className="text-amber-400 text-xs">
                    This is the last Provider owner and cannot be demoted.
                  </p>
                )}
              </div>

              <div className="space-y-2">
                <label className="block text-ink text-sm font-medium">Authority scope</label>
                <Select
                  value={editScope}
                  onValueChange={(value) => {
                    const nextScope = value as ProviderAuthorityScope;
                    setEditScope(nextScope);
                    if (nextScope === 'provider_wide') setEditLocationIds([]);
                  }}
                  disabled={updateProviderAccessMutation.isPending}
                >
                  <SelectTrigger>
                    <SelectValue />
                  </SelectTrigger>
                  <SelectContent>
                    <SelectItem value="location_scoped">Location-scoped</SelectItem>
                    <SelectItem value="provider_wide">Provider-wide (all locations)</SelectItem>
                  </SelectContent>
                </Select>
              </div>

              {editScope === 'location_scoped' && (
                <LocationChecklist
                  locations={locationsForEditProvider}
                  selectedIds={editLocationIds}
                  disabled={updateProviderAccessMutation.isPending}
                  onToggle={(id) =>
                    setEditLocationIds((prev) =>
                      prev.includes(id) ? prev.filter((item) => item !== id) : [...prev, id],
                    )
                  }
                />
              )}

              {editError && (
                <div
                  role="alert"
                  className="rounded-xl border border-red-500/25 bg-red-500/10 px-4 py-3 text-sm text-red-400"
                >
                  {editError}
                </div>
              )}
            </DialogBody>

            <DialogFooter>
              <Button
                type="button"
                variant="secondary"
                size="sm"
                onClick={closeEditDialog}
                disabled={updateProviderAccessMutation.isPending}
              >
                Cancel
              </Button>
              <Button
                type="submit"
                variant="primary"
                size="sm"
                disabled={updateProviderAccessMutation.isPending}
              >
                {updateProviderAccessMutation.isPending ? 'Saving…' : 'Save changes'}
              </Button>
            </DialogFooter>
          </form>
        </DialogContent>
      </Dialog>

      {/* Sync Location Assignments Dialog */}
      <Dialog
        open={locationsTarget !== null}
        onOpenChange={(open) => {
          if (!open && !syncLocationsMutation.isPending) closeLocationsDialog();
        }}
      >
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Manage location assignments</DialogTitle>
            <DialogDescription>
              Select which locations{' '}
              <span className="font-medium text-ink">
                {locationsTarget ? displayPersonName(locationsTarget.person) : ''}
              </span>{' '}
              can access at{' '}
              <span className="font-medium text-ink">
                {locationsTarget?.access.provider_name ||
                  locationsTarget?.access.provider_slug ||
                  'Provider'}
              </span>
              .
            </DialogDescription>
          </DialogHeader>

          <form onSubmit={submitSyncLocations} noValidate>
            <DialogBody className="space-y-4">
              <LocationChecklist
                locations={locationsForSyncProvider}
                selectedIds={syncLocationIds}
                disabled={syncLocationsMutation.isPending}
                onToggle={(id) =>
                  setSyncLocationIds((prev) =>
                    prev.includes(id) ? prev.filter((item) => item !== id) : [...prev, id],
                  )
                }
              />

              {syncLocationsError && (
                <div
                  role="alert"
                  className="rounded-xl border border-red-500/25 bg-red-500/10 px-4 py-3 text-sm text-red-400"
                >
                  {syncLocationsError}
                </div>
              )}
            </DialogBody>

            <DialogFooter>
              <Button
                type="button"
                variant="secondary"
                size="sm"
                onClick={closeLocationsDialog}
                disabled={syncLocationsMutation.isPending}
              >
                Cancel
              </Button>
              <Button
                type="submit"
                variant="primary"
                size="sm"
                disabled={syncLocationsMutation.isPending}
              >
                {syncLocationsMutation.isPending ? 'Saving…' : 'Save locations'}
              </Button>
            </DialogFooter>
          </form>
        </DialogContent>
      </Dialog>

      {/* Transfer Organization Ownership Confirm */}
      <ConfirmDialog
        open={transferTarget !== null}
        onOpenChange={(open) => {
          if (!open && !transferOwnershipMutation.isPending) setTransferTarget(null);
        }}
        title="Transfer organization ownership?"
        description={
          transferTarget ? (
            <>
              <span className="font-medium text-ink">
                {displayPersonName(transferTarget)}
              </span>{' '}
              will become the designated Organization Owner (<span className="font-medium text-ink">org_owner</span>).
              <br />
              <br />
              Your Organization role will change to{' '}
              <span className="font-medium text-ink">Organization Admin (org_admin)</span>, and
              you will lose designated-owner privileges. Provider operational roles and Location
              assignments remain unchanged.
            </>
          ) : undefined
        }
        confirmLabel="Transfer ownership"
        destructive
        loading={transferOwnershipMutation.isPending}
        onConfirm={() => {
          const membershipId = transferTarget?.organization_membership?.membership_id;
          if (membershipId) transferOwnershipMutation.mutate(membershipId);
        }}
      />
    </div>
  );
}

function WorkforceRow({
  person,
  userId,
  canManage,
  isCallerOwner,
  canGrantMoreProviders,
  sessionProviderUserIds,
  ownerCountByProviderId,
  isMutating,
  anyMutationPending,
  onChangeOrgRole,
  onRemoveOrgMember,
  onTransferOwnership,
  onGrantProviderAccess,
  onEditProviderAccess,
  onSyncLocations,
  onRevokeProviderAccess,
}: {
  person: WorkforcePerson;
  userId: number | null;
  canManage: boolean;
  isCallerOwner: boolean;
  canGrantMoreProviders: boolean;
  sessionProviderUserIds: Record<string, string>;
  ownerCountByProviderId: Map<string, number>;
  isMutating: boolean;
  anyMutationPending: boolean;
  onChangeOrgRole: (person: WorkforcePerson, role: OrganizationAssignableRole) => void;
  onRemoveOrgMember: (person: WorkforcePerson) => void;
  onTransferOwnership: (person: WorkforcePerson) => void;
  onGrantProviderAccess: (person: WorkforcePerson) => void;
  onEditProviderAccess: (
    person: WorkforcePerson,
    access: WorkforceProviderAccess,
    providerUserId: string,
  ) => void;
  onSyncLocations: (
    person: WorkforcePerson,
    access: WorkforceProviderAccess,
    providerUserId: string,
  ) => void;
  onRevokeProviderAccess: (
    person: WorkforcePerson,
    access: WorkforceProviderAccess,
    providerUserId: string,
  ) => void;
}) {
  const [isExpanded, setIsExpanded] = useState(false);

  const name = displayPersonName(person);
  const membership = person.organization_membership;
  const isOrgOwner = membership?.is_designated_owner === true;

  const showOrgActions = canManage && membership !== null && !isOrgOwner;
  const showRowMenu = showOrgActions || canGrantMoreProviders;

  const summaryParts: string[] = [];
  if (person.provider_access.length > 0) {
    summaryParts.push(
      `${person.provider_access.length} ${
        person.provider_access.length === 1 ? 'Provider' : 'Providers'
      }`,
    );
  }
  if (person.staff_profiles.length > 0) {
    summaryParts.push(
      `${person.staff_profiles.length} ${
        person.staff_profiles.length === 1 ? 'Staff profile' : 'Staff profiles'
      }`,
    );
  }
  if (person.specialist_assignments.length > 0) {
    summaryParts.push(
      `${person.specialist_assignments.length} ${
        person.specialist_assignments.length === 1
          ? 'Specialist assignment'
          : 'Specialist assignments'
      }`,
    );
  }
  const detailSummary =
    summaryParts.length > 0 ? summaryParts.join(' · ') : 'No operational access assigned';

  return (
    <div className="p-4 lg:p-5">
      <div className="flex items-start gap-4">
        <div className="w-11 h-11 rounded-full bg-panel-2 border border-edge flex items-center justify-center shrink-0">
          <span className="text-ink-soft text-sm font-semibold">{memberInitials(name)}</span>
        </div>

        <div className="min-w-0 flex-1">
          <p className="text-ink font-semibold truncate">{name}</p>
          {person.email ? (
            <p className="text-ink-soft text-xs mt-1 flex items-center gap-1.5">
              <Mail className="w-3.5 h-3.5 shrink-0" />
              <span className="truncate">{person.email}</span>
            </p>
          ) : (
            <p className="text-ink-mute text-xs mt-1">No email on file</p>
          )}

          <div className="flex flex-wrap items-center gap-2 mt-2">
            {membership ? (
              <>
                <RoleBadge
                  role={membership.role}
                  label={isOrgOwner ? 'Owner' : organizationRoleLabel(membership.role)}
                  designatedOwner={isOrgOwner}
                />
                <StatusBadge status={membership.status} />
              </>
            ) : (
              <span className="px-2.5 py-0.5 rounded-full text-[11px] font-medium bg-panel-2 border border-edge text-ink-mute">
                No org membership
              </span>
            )}
            <span className="px-2.5 py-0.5 rounded-full text-[11px] font-medium bg-panel-2 border border-edge text-ink-soft">
              {workforceIdentityLabel(person.identity_type)}
            </span>
          </div>

          <div className="mt-2.5">
            <button
              type="button"
              aria-expanded={isExpanded}
              onClick={() => setIsExpanded((prev) => !prev)}
              className="inline-flex items-center gap-1.5 text-xs font-medium rounded-lg px-2 py-1 -ml-2 text-ink-soft hover:text-ink hover:bg-panel-2 transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--focus)]"
            >
              <Building2 className="w-3.5 h-3.5 shrink-0 text-ink-mute" />
              <span>{detailSummary}</span>
              {isExpanded ? (
                <ChevronUp className="w-3.5 h-3.5 shrink-0 text-ink-mute" />
              ) : (
                <ChevronDown className="w-3.5 h-3.5 shrink-0 text-ink-mute" />
              )}
            </button>
          </div>
        </div>

        {showRowMenu && (
          <div className="shrink-0">
            {isMutating ? (
              <div className="w-8 h-8 flex items-center justify-center">
                <Loader2 className="w-4 h-4 text-ink-mute animate-spin" />
              </div>
            ) : (
              <DropdownMenu>
                <DropdownMenuTrigger asChild>
                  <button
                    type="button"
                    aria-label={`Manage ${name}`}
                    disabled={anyMutationPending}
                    className="w-8 h-8 rounded-lg flex items-center justify-center text-ink-soft hover:bg-panel-2 hover:text-ink transition-colors disabled:opacity-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--focus)]"
                  >
                    <MoreVertical className="w-4 h-4" />
                  </button>
                </DropdownMenuTrigger>
                <DropdownMenuContent>
                  {canGrantMoreProviders && (
                    <>
                      <DropdownMenuLabel>Provider access</DropdownMenuLabel>
                      <DropdownMenuItem onSelect={() => onGrantProviderAccess(person)}>
                        <KeyRound className="w-3.5 h-3.5 text-ink-mute" />
                        Grant provider access
                      </DropdownMenuItem>
                      {showOrgActions && <DropdownMenuSeparator />}
                    </>
                  )}
                  {showOrgActions && membership && (
                    <>
                      <DropdownMenuLabel>Organization role</DropdownMenuLabel>
                      <DropdownMenuItem
                        disabled={membership.role === 'org_admin'}
                        onSelect={() => onChangeOrgRole(person, 'org_admin')}
                      >
                        <Shield className="w-3.5 h-3.5 text-ink-mute" />
                        Make admin
                      </DropdownMenuItem>
                      <DropdownMenuItem
                        disabled={membership.role === 'org_member'}
                        onSelect={() => onChangeOrgRole(person, 'org_member')}
                      >
                        <UserIcon className="w-3.5 h-3.5 text-ink-mute" />
                        Make member
                      </DropdownMenuItem>
                      <DropdownMenuSeparator />
                      {isCallerOwner && membership.status === 'active' && (
                        <DropdownMenuItem onSelect={() => onTransferOwnership(person)}>
                          <Crown className="w-3.5 h-3.5 text-amber-400" />
                          Transfer ownership
                        </DropdownMenuItem>
                      )}
                      <DropdownMenuItem destructive onSelect={() => onRemoveOrgMember(person)}>
                        <UserX className="w-3.5 h-3.5" />
                        Remove from organization
                      </DropdownMenuItem>
                    </>
                  )}
                </DropdownMenuContent>
              </DropdownMenu>
            )}
          </div>
        )}
      </div>

      {isExpanded && (
        <div className="mt-3 ml-15 pl-4 border-l border-edge space-y-4">
          {/* 1. Organization membership */}
          <div className="space-y-1.5">
            <p className="text-[11px] font-semibold uppercase tracking-wider text-ink-mute">
              Organization membership
            </p>
            {membership ? (
              <div className="flex flex-wrap items-center gap-2 text-xs text-ink-soft">
                <span>
                  Role:{' '}
                  <span className="font-medium text-ink">
                    {isOrgOwner ? 'Owner (designated)' : organizationRoleLabel(membership.role)}
                  </span>
                </span>
                <span>·</span>
                <span>
                  Status: <span className="font-medium text-ink">{statusLabel(membership.status)}</span>
                </span>
              </div>
            ) : (
              <p className="text-xs text-ink-mute">
                Not an organization member — operational access only.
              </p>
            )}
          </div>

          {/* 2. Provider operational access */}
          <div className="space-y-2">
            <div className="flex items-center justify-between gap-2">
              <p className="text-[11px] font-semibold uppercase tracking-wider text-ink-mute">
                Provider access
              </p>
              {canGrantMoreProviders && (
                <button
                  type="button"
                  onClick={() => onGrantProviderAccess(person)}
                  className="text-xs font-medium text-brand-ink hover:underline"
                >
                  + Grant provider access
                </button>
              )}
            </div>

            {person.provider_access.length === 0 ? (
              <p className="text-xs text-ink-mute">No Provider operational access assigned.</p>
            ) : (
              <div className="space-y-2">
                {person.provider_access.map((item) => {
                  const cachedId =
                    userId !== null
                      ? sessionProviderUserIds[`${userId}:${item.provider_id}`]
                      : undefined;
                  const providerUserId = item.provider_user_id ?? cachedId;
                  const isLastOwner =
                    item.role === 'owner' &&
                    (ownerCountByProviderId.get(item.provider_id) ?? 0) <= 1;

                  return (
                    <div
                      key={`${item.provider_id}-${item.role}`}
                      className="rounded-xl bg-panel-2/70 border border-edge px-3 py-2.5 space-y-2"
                    >
                      <div className="flex flex-wrap items-center justify-between gap-2">
                        <span className="text-xs font-semibold text-ink inline-flex items-center gap-1.5">
                          <Building2 className="w-3.5 h-3.5 text-ink-mute shrink-0" />
                          {item.provider_name || item.provider_slug || 'Provider'}
                        </span>
                        <div className="flex flex-wrap items-center gap-1.5">
                          <span className="px-2 py-0.5 rounded-full text-[11px] font-medium bg-panel border border-edge text-ink">
                            {providerRoleLabel(item.role)}
                          </span>
                          <span className="px-2 py-0.5 rounded-full text-[11px] font-medium bg-brand/10 border border-brand/25 text-brand-ink">
                            {authorityScopeLabel(item.authority_scope)}
                          </span>
                        </div>
                      </div>

                      <div className="flex flex-wrap items-center gap-1.5 text-xs text-ink-soft">
                        <MapPin className="w-3.5 h-3.5 text-ink-mute shrink-0" />
                        {item.authority_scope === 'provider_wide' ? (
                          <span>All locations within this Provider</span>
                        ) : item.locations.length > 0 ? (
                          <div className="flex flex-wrap items-center gap-1.5">
                            {item.locations.map((loc) => (
                              <span
                                key={loc.id}
                                className="px-2 py-0.5 rounded-md text-[11px] bg-panel border border-edge text-ink-soft"
                              >
                                {loc.name}
                              </span>
                            ))}
                          </div>
                        ) : (
                          <span className="text-ink-mute">No locations assigned</span>
                        )}
                      </div>

                      {canManage && providerUserId && (
                        <div className="flex flex-wrap items-center gap-3 pt-1 border-t border-edge-soft text-xs">
                          <button
                            type="button"
                            onClick={() => onEditProviderAccess(person, item, providerUserId)}
                            className="font-medium text-ink-soft hover:text-ink"
                          >
                            Edit role &amp; scope
                          </button>
                          {item.authority_scope === 'location_scoped' && (
                            <button
                              type="button"
                              onClick={() => onSyncLocations(person, item, providerUserId)}
                              className="font-medium text-ink-soft hover:text-ink"
                            >
                              Manage locations
                            </button>
                          )}
                          <button
                            type="button"
                            disabled={isLastOwner}
                            title={
                              isLastOwner
                                ? 'Last Provider owner cannot be revoked'
                                : undefined
                            }
                            onClick={() =>
                              onRevokeProviderAccess(person, item, providerUserId)
                            }
                            className="font-medium text-red-400 hover:text-red-300 disabled:opacity-40 disabled:cursor-not-allowed"
                          >
                            Revoke access
                          </button>
                        </div>
                      )}
                    </div>
                  );
                })}
              </div>
            )}
          </div>

          {/* 3. Staff profiles */}
          {person.staff_profiles.length > 0 && (
            <div className="space-y-2">
              <p className="text-[11px] font-semibold uppercase tracking-wider text-ink-mute">
                Staff profiles
              </p>
              <div className="space-y-2">
                {person.staff_profiles.map((staff) => (
                  <div
                    key={staff.staff_id}
                    className="rounded-xl bg-panel-2/70 border border-edge px-3 py-2.5 flex flex-wrap items-center justify-between gap-2"
                  >
                    <div className="space-y-0.5 min-w-0">
                      <span className="text-xs font-semibold text-ink inline-flex items-center gap-1.5">
                        <IdCard className="w-3.5 h-3.5 text-ink-mute shrink-0" />
                        {staff.provider_name || staff.provider_slug || 'Provider'} · {staff.name}
                      </span>
                      {staff.location && (
                        <p className="text-[11px] text-ink-soft flex items-center gap-1">
                          <MapPin className="w-3 h-3 text-ink-mute shrink-0" />
                          {staff.location.name}
                        </p>
                      )}
                    </div>
                    <span
                      className={`px-2 py-0.5 rounded-full text-[11px] font-medium border ${
                        staff.active
                          ? 'bg-emerald-500/10 text-emerald-400 border-emerald-500/25'
                          : 'bg-panel text-ink-mute border-edge'
                      }`}
                    >
                      {staff.active ? 'Active' : 'Inactive'}
                    </span>
                  </div>
                ))}
              </div>
            </div>
          )}

          {/* 4. Specialist assignments */}
          {person.specialist_assignments.length > 0 && (
            <div className="space-y-2">
              <p className="text-[11px] font-semibold uppercase tracking-wider text-ink-mute">
                Specialist assignments
              </p>
              <div className="space-y-2">
                {person.specialist_assignments.map((assignment) => (
                  <div
                    key={assignment.assignment_id}
                    className="rounded-xl bg-panel-2/70 border border-edge px-3 py-2.5 flex flex-wrap items-center justify-between gap-2"
                  >
                    <span className="text-xs font-semibold text-ink inline-flex items-center gap-1.5">
                      <Briefcase className="w-3.5 h-3.5 text-ink-mute shrink-0" />
                      {assignment.provider_name || assignment.provider_slug || 'Provider'}
                    </span>
                    <div className="flex flex-wrap items-center gap-1.5">
                      <span className="px-2 py-0.5 rounded-full text-[11px] font-medium bg-panel border border-edge text-ink">
                        {specialistAssignmentRoleLabel(assignment.role)}
                      </span>
                      <span
                        className={`px-2 py-0.5 rounded-full text-[11px] font-medium border ${
                          assignment.status.toUpperCase() === 'ACTIVE'
                            ? 'bg-emerald-500/10 text-emerald-400 border-emerald-500/25'
                            : 'bg-panel text-ink-mute border-edge'
                        }`}
                      >
                        {specialistAssignmentStatusLabel(assignment.status)}
                      </span>
                    </div>
                  </div>
                ))}
              </div>
            </div>
          )}
        </div>
      )}
    </div>
  );
}

function LocationChecklist({
  locations,
  selectedIds,
  disabled,
  onToggle,
}: {
  locations: OrganizationLocationEntry[];
  selectedIds: string[];
  disabled: boolean;
  onToggle: (locationId: string) => void;
}) {
  return (
    <div className="space-y-2">
      <label className="block text-ink text-sm font-medium">Assigned locations</label>
      {locations.length === 0 ? (
        <p className="text-xs text-ink-mute">No locations found for this provider.</p>
      ) : (
        <div className="max-h-48 overflow-y-auto rounded-xl border border-edge bg-panel-2/50 divide-y divide-edge-soft">
          {locations.map((loc) => {
            const checked = selectedIds.includes(loc.id);
            return (
              <label
                key={loc.id}
                className="flex items-center gap-2.5 px-3 py-2 text-sm text-ink cursor-pointer hover:bg-panel-2"
              >
                <input
                  type="checkbox"
                  checked={checked}
                  disabled={disabled}
                  onChange={() => onToggle(loc.id)}
                  className="rounded border-edge"
                />
                <span className="truncate">{loc.name || 'Unnamed location'}</span>
              </label>
            );
          })}
        </div>
      )}

      {selectedIds.length === 0 && (
        <p role="note" className="text-xs text-amber-400">
          With no locations selected, this user cannot access any Location until at least one is
          assigned.
        </p>
      )}
    </div>
  );
}

/** Organization governance role — visually distinct for Owner, Admin, Member. */
function RoleBadge({
  role,
  label,
  designatedOwner,
}: {
  role?: string | null;
  label: string;
  designatedOwner?: boolean;
}) {
  if (designatedOwner || role === 'org_owner') {
    return (
      <span className="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full text-[11px] font-semibold bg-amber-500/10 text-amber-400 border border-amber-500/25">
        <Crown className="w-3.5 h-3.5" />
        {label}
      </span>
    );
  }

  if (role === 'org_admin') {
    return (
      <span className="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full text-[11px] font-semibold bg-brand/15 text-brand-ink border border-brand/25">
        <Shield className="w-3.5 h-3.5" />
        {label}
      </span>
    );
  }

  return (
    <span className="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full text-[11px] font-medium bg-panel-2 text-ink-soft border border-edge">
      <UserIcon className="w-3.5 h-3.5" />
      {label}
    </span>
  );
}

function InvitationStatusBadge({ status }: { status?: string | null }) {
  const styles: Record<string, string> = {
    pending: 'bg-sky-500/10 text-sky-400 border-sky-500/25',
    accepted: 'bg-emerald-500/10 text-emerald-400 border-emerald-500/25',
    expired: 'bg-amber-500/10 text-amber-400 border-amber-500/25',
    revoked: 'bg-red-500/10 text-red-400 border-red-500/25',
  };

  const cls = (status && styles[status]) || 'bg-panel-2 text-ink-mute border-edge';

  return (
    <span className={`px-2.5 py-0.5 rounded-full text-[11px] font-medium border ${cls}`}>
      {statusLabel(status)}
    </span>
  );
}

/** Actual membership status, as stored (active / invited / suspended). */
function StatusBadge({ status }: { status?: string | null }) {
  const styles: Record<string, string> = {
    active: 'bg-emerald-500/10 text-emerald-400 border-emerald-500/25',
    invited: 'bg-sky-500/10 text-sky-400 border-sky-500/25',
    suspended: 'bg-red-500/10 text-red-400 border-red-500/25',
  };

  const cls = (status && styles[status]) || 'bg-panel-2 text-ink-mute border-edge';

  return (
    <span className={`px-2.5 py-0.5 rounded-full text-[11px] font-medium border ${cls}`}>
      {statusLabel(status)}
    </span>
  );
}

function displayPersonName(person: WorkforcePerson): string {
  const trimmed = (person.name || '').trim();
  if (trimmed.length > 0) return trimmed;
  if (person.email && person.email.trim().length > 0) return person.email.trim();
  if (person.identity_type === 'specialist') return 'Unnamed specialist';
  if (person.identity_type === 'staff_only') return 'Unnamed staff';
  return 'Unnamed person';
}

function statusLabel(status?: string | null): string {
  return status ? status.charAt(0).toUpperCase() + status.slice(1) : 'Unknown';
}

function extractErrorMessage(error: unknown, fallback: string): string {
  const message = (error as { response?: { data?: { message?: string } } })?.response?.data?.message;
  return typeof message === 'string' && message.trim().length > 0 ? message : fallback;
}
