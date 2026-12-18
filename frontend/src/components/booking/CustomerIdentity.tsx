'use client';

import { useState } from 'react';
import { UserRound } from 'lucide-react';
import type { ClientIdentity } from './schedule';

interface Props {
  client?: ClientIdentity;
  displayName: string;
  profileBase?: string;
  /** Only an authorized customer avatar, never a staff or timeline image. */
  photoUrl?: string;
  caption?: string;
  avatarOnly?: boolean;
}

export default function CustomerIdentity({client, displayName, profileBase, photoUrl, caption, avatarOnly}: Props) {
  const [failed, setFailed] = useState<string>();
  const registered = client?.identity === 'registered';
  const name = (client?.name || displayName).trim();
  const anonymous = !registered && (!name || /^(walk[- ]?in( guest)?|guest|anonymous|customer)$/i.test(name));
  const words = name.split(/\s+/);
  const initials = [words[0], ...(words.length > 1 ? words.slice(-1) : [])]
    .map(word => Array.from(word)[0]).join('').toLocaleUpperCase();
  const profile = !anonymous && client?.identity && client.id && profileBase
    ? profileBase + '#' + encodeURIComponent(client.id) : null;
  const avatar = <div aria-hidden="true" className={'grid shrink-0 place-items-center overflow-hidden rounded-full border border-brand/20 bg-brand/10 font-bold text-ink ' + (avatarOnly ? 'size-10 text-sm' : 'size-14 text-lg')}>
      {registered && photoUrl && failed !== photoUrl
        ? <img src={photoUrl} alt="" width={56} height={56} referrerPolicy="no-referrer" className="size-full object-cover" onError={()=>setFailed(photoUrl)}/>
        : anonymous || !initials ? <UserRound size={23}/> : initials}
    </div>;
  if (avatarOnly) return avatar;
  return <div className="flex min-w-0 items-center gap-3">{avatar}
    <div className="min-w-0">
      <h3 className="break-words font-display text-lg font-semibold leading-tight text-ink">{name || 'Anonymous customer'}</h3>
      <p className="mt-1 text-xs text-ink-soft">{caption ?? (registered ? 'Registered customer' : anonymous ? 'Anonymous customer' : client?.identity === 'guest' ? 'Guest customer' : 'Customer')}</p>
      {profile && <a href={profile} className="inline-flex min-h-8 items-center text-sm font-medium text-ink underline decoration-brand underline-offset-4">View client profile</a>}
    </div>
  </div>;
}
