'use client';

import { useEffect, useState, type ComponentPropsWithoutRef, type CSSProperties, type ReactNode } from 'react';
import { ImageOff } from 'lucide-react';
import { apiClient } from '@/lib/api-client';

type Props = Omit<ComponentPropsWithoutRef<'img'>, 'src'> & {
  src?: string | null;
  /**
   * Called once when the browser could not decode this source, so a caller that
   * knows another delivery path (the signed-in file endpoint) can take over
   * instead of leaving the tile blank.
   */
  onFail?: () => void;
};

const UUID = /^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/i;

// Keep the original image box when a remote or historical reference fails.
export function MediaImage({ src, alt = '', className, style, onFail, ...props }: Props) {
  const [failed, setFailed] = useState<string>();
  const [notified, setNotified] = useState(false);

  // A source that changes (for example right after publication) must be able to
  // load again — never inherit a failure recorded for the previous source.
  useEffect(() => {
    setFailed(undefined);
    setNotified(false);
  }, [src]);

  const unavailable = !src || failed === src || UUID.test(src);

  function fail() {
    if (!src) return;
    setFailed(src);
    if (!notified) {
      setNotified(true);
      onFail?.();
    }
  }

  if (unavailable) {
    return (
      <span className={className} style={{ ...style, display: 'grid', placeItems: 'center' }}
        role={alt ? 'img' : undefined} aria-label={alt || undefined} aria-hidden={!alt}>
        {alt.trim().charAt(0).toUpperCase() || <ImageOff size={16} aria-hidden />}
      </span>
    );
  }
  // eslint-disable-next-line @next/next/no-img-element
  return <img {...props} src={src} alt={alt} className={className} style={style} onError={fail} />;
}

export type MediaDeliveryActor = 'business' | 'specialist' | 'platform';

type AssetProps = {
  /** Canonical public delivery URL from the API contract (`image_url`, `logo_url`, …). */
  src?: string | null;
  /** Canonical media key from the same contract — never rendered, only used to deliver. */
  mediaId?: string | null;
  /** Signed-in identity used for the secondary delivery path; omit on public pages. */
  actor?: MediaDeliveryActor | null;
  alt?: string;
  className?: string;
  style?: CSSProperties;
  /** Drawn only when no delivery path can produce an image. */
  placeholder?: ReactNode;
};

/**
 * Renders an asset through the shared `MediaImage` and guarantees delivery for
 * public, private and unpublished media alike: when the public URL is missing
 * or refused, an authenticated owner reads the same file through the canonical
 * media endpoint instead of falling back to an empty box.
 */
export function MediaAssetImage({ src, mediaId, actor, alt = '', className, style, placeholder }: AssetProps) {
  const [publicRefused, setPublicRefused] = useState(false);
  const [signedIn, setSignedIn] = useState<string>();
  const [unavailable, setUnavailable] = useState(false);

  useEffect(() => {
    setPublicRefused(false);
    setSignedIn(undefined);
    setUnavailable(false);
  }, [src, mediaId, actor]);

  const useSignedInPath = !!mediaId && !!actor && (!src || publicRefused);

  useEffect(() => {
    if (!useSignedInPath) return;
    const control = new AbortController();
    let active = true;
    apiClient
      .mediaRequest<Blob>(actor as MediaDeliveryActor, `/media/${mediaId}/file`, {
        responseType: 'blob',
        signal: control.signal,
      })
      .then((blob) => {
        if (!active) return;
        if (blob && blob.size) setSignedIn(URL.createObjectURL(blob));
        else setUnavailable(true);
      })
      .catch(() => { if (active) setUnavailable(true); });
    return () => { active = false; control.abort(); };
  }, [useSignedInPath, mediaId, actor]);

  // Revoke a little after the element is gone: revoking synchronously can abort
  // an in-flight or StrictMode-remounted <img> and log a spurious load failure.
  useEffect(() => {
    if (!signedIn) return;
    const url = signedIn;
    return () => { window.setTimeout(() => URL.revokeObjectURL(url), 5000); };
  }, [signedIn]);

  const box = (extra: string) => ({ className: [className, extra].filter(Boolean).join(' '), style });

  if (src && !publicRefused) {
    return <MediaImage className={className} style={style} src={src} alt={alt} onFail={() => setPublicRefused(true)} />;
  }
  if (signedIn) {
    return <MediaImage className={className} style={style} src={signedIn} alt={alt} onFail={() => setUnavailable(true)} />;
  }
  if (useSignedInPath && !unavailable) {
    return (
      <span {...box('grid place-items-center bg-panel-2 text-xs text-ink-soft')}
        role={alt ? 'img' : undefined} aria-label={alt || undefined} aria-hidden={!alt}>
        Loading…
      </span>
    );
  }
  if (placeholder !== undefined) {
    return <span {...box('grid place-items-center')} aria-hidden={!alt} aria-label={alt || undefined}>{placeholder}</span>;
  }
  return (
    <span {...box('grid place-items-center')}
      role={alt ? 'img' : undefined} aria-label={alt || undefined} aria-hidden={!alt}>
      {alt.trim().charAt(0).toUpperCase() || <ImageOff size={16} aria-hidden />}
    </span>
  );
}
