'use client';

import { useEffect, useId, useRef, useState, type ReactNode } from 'react';
import { motion, AnimatePresence } from 'framer-motion';
import { LayoutGrid, X } from 'lucide-react';

export interface ControlCentreAction {
  id: string;
  label: string;
  description?: string;
  icon: ReactNode;
  onSelect: () => void;
  disabled?: boolean;
}

interface FloatingControlCentreProps {
  actions: ControlCentreAction[];
  storageKey?: string;
  title?: string;
  subtitle?: string;
}

interface DockPosition {
  side: 'left' | 'right';
  bottom: number;
}

const DEFAULT_POS: DockPosition = { side: 'right', bottom: 96 };
const DRAG_THRESHOLD = 6;
const BTN_SIZE = 52;
const EDGE_MARGIN = 16;

function clampBottom(bottom: number): number {
  if (typeof window === 'undefined') return DEFAULT_POS.bottom;
  const isMobile = window.innerWidth < 1024;
  const minBottom = isMobile ? 88 : 20;
  const maxBottom = Math.max(minBottom, window.innerHeight - BTN_SIZE - 84);
  return Math.min(maxBottom, Math.max(minBottom, Math.round(bottom)));
}

export default function FloatingControlCentre({
  actions,
  storageKey = 'tybuel_control_centre_pos',
  title = 'Control Centre',
  subtitle = 'Quick actions',
}: FloatingControlCentreProps) {
  const [open, setOpen] = useState(false);
  const [pos, setPos] = useState<DockPosition>(DEFAULT_POS);
  const [dragOffset, setDragOffset] = useState<{ x: number; y: number } | null>(null);
  const [mounted, setMounted] = useState(false);

  const menuId = useId();
  const triggerRef = useRef<HTMLButtonElement>(null);
  const menuRef = useRef<HTMLDivElement>(null);
  const pointerState = useRef<{
    id: number;
    startX: number;
    startY: number;
    originLeft: number;
    originTop: number;
    moved: boolean;
  } | null>(null);

  // Restore saved edge-docked position after mount
  useEffect(() => {
    setMounted(true);
    try {
      const raw = localStorage.getItem(storageKey);
      if (raw) {
        const parsed = JSON.parse(raw) as Partial<DockPosition>;
        const side = parsed.side === 'left' ? 'left' : 'right';
        const bottom = typeof parsed.bottom === 'number' ? clampBottom(parsed.bottom) : DEFAULT_POS.bottom;
        setPos({ side, bottom });
      } else {
        setPos({
          side: 'right',
          bottom: window.innerWidth < 1024 ? 92 : 24,
        });
      }
    } catch {
      // ignore storage errors
    }
  }, [storageKey]);

  // Re-clamp on viewport resize
  useEffect(() => {
    if (!mounted) return;
    const onResize = () => setPos(prev => ({ ...prev, bottom: clampBottom(prev.bottom) }));
    window.addEventListener('resize', onResize);
    return () => window.removeEventListener('resize', onResize);
  }, [mounted]);

  // Close on Escape and outside click, restore focus on Escape
  useEffect(() => {
    if (!open) return;
    const onKeyDown = (e: KeyboardEvent) => {
      if (e.key === 'Escape') {
        e.preventDefault();
        setOpen(false);
        triggerRef.current?.focus();
      }
    };
    const onPointerDown = (e: PointerEvent) => {
      const target = e.target as Node;
      if (
        menuRef.current &&
        !menuRef.current.contains(target) &&
        triggerRef.current &&
        !triggerRef.current.contains(target)
      ) {
        setOpen(false);
      }
    };
    window.addEventListener('keydown', onKeyDown);
    window.addEventListener('pointerdown', onPointerDown);
    return () => {
      window.removeEventListener('keydown', onKeyDown);
      window.removeEventListener('pointerdown', onPointerDown);
    };
  }, [open]);

  if (!mounted || actions.length === 0) return null;

  const handlePointerDown = (e: React.PointerEvent<HTMLButtonElement>) => {
    if (e.button !== 0 && e.pointerType === 'mouse') return;
    const rect = e.currentTarget.getBoundingClientRect();
    pointerState.current = {
      id: e.pointerId,
      startX: e.clientX,
      startY: e.clientY,
      originLeft: rect.left,
      originTop: rect.top,
      moved: false,
    };
    e.currentTarget.setPointerCapture(e.pointerId);
  };

  const handlePointerMove = (e: React.PointerEvent<HTMLButtonElement>) => {
    const st = pointerState.current;
    if (!st || st.id !== e.pointerId) return;
    const dx = e.clientX - st.startX;
    const dy = e.clientY - st.startY;
    if (!st.moved && Math.hypot(dx, dy) > DRAG_THRESHOLD) {
      st.moved = true;
      setOpen(false);
    }
    if (st.moved) {
      const nextLeft = Math.min(window.innerWidth - BTN_SIZE - 8, Math.max(8, st.originLeft + dx));
      const nextTop = Math.min(window.innerHeight - BTN_SIZE - 8, Math.max(8, st.originTop + dy));
      setDragOffset({ x: nextLeft, y: nextTop });
    }
  };

  const handlePointerUp = (e: React.PointerEvent<HTMLButtonElement>) => {
    const st = pointerState.current;
    if (!st || st.id !== e.pointerId) return;
    e.currentTarget.releasePointerCapture(e.pointerId);
    pointerState.current = null;

    if (!st.moved) {
      setOpen(prev => !prev);
      setDragOffset(null);
      return;
    }

    const finalLeft = dragOffset?.x ?? st.originLeft;
    const finalTop = dragOffset?.y ?? st.originTop;
    const side: 'left' | 'right' = finalLeft + BTN_SIZE / 2 < window.innerWidth / 2 ? 'left' : 'right';
    const bottom = clampBottom(window.innerHeight - (finalTop + BTN_SIZE));
    const nextPos = { side, bottom };
    setPos(nextPos);
    setDragOffset(null);
    try {
      localStorage.setItem(storageKey, JSON.stringify(nextPos));
    } catch {
      // ignore storage errors
    }
  };

  const anchorStyle: React.CSSProperties = dragOffset
    ? { left: dragOffset.x, top: dragOffset.y }
    : {
        [pos.side]: `max(${EDGE_MARGIN}px, env(safe-area-inset-${pos.side}))`,
        bottom: `calc(${pos.bottom}px + env(safe-area-inset-bottom, 0px))`,
      };

  const menuAlignClass = pos.side === 'right' ? 'right-0' : 'left-0';

  return (
    <div
      className="fixed z-40 touch-none select-none"
      style={anchorStyle}
    >
      <AnimatePresence>
        {open && (
          <motion.div
            ref={menuRef}
            id={menuId}
            role="menu"
            aria-label={title}
            initial={{ opacity: 0, scale: 0.96, y: 8 }}
            animate={{ opacity: 1, scale: 1, y: 0 }}
            exit={{ opacity: 0, scale: 0.96, y: 6 }}
            transition={{ duration: 0.16, ease: [0.2, 0.7, 0.2, 1] }}
            className={`absolute bottom-[64px] w-[236px] overflow-hidden rounded-[22px] p-2 ${menuAlignClass} spatial-dialog`}
            style={{
              backgroundColor: 'color-mix(in srgb, var(--spatial-surface-solid) 78%, transparent)',
            }}
          >
            <div className="flex items-center justify-between px-2.5 pt-1.5 pb-2">
              <span className="text-xs font-semibold text-ink">{title}</span>
              <span className="text-[11px] text-ink-soft">{subtitle}</span>
            </div>

            <div className="space-y-1">
              {actions.map(action => (
                <button
                  key={action.id}
                  type="button"
                  role="menuitem"
                  disabled={action.disabled}
                  onClick={() => {
                    setOpen(false);
                    action.onSelect();
                    triggerRef.current?.focus();
                  }}
                  className="flex w-full items-center gap-3 rounded-2xl px-2.5 py-2.5 text-left transition-colors hover:bg-[var(--spatial-surface-hover)] focus:outline-none focus-visible:ring-2 focus-visible:ring-brand/50 disabled:cursor-not-allowed disabled:opacity-45"
                >
                  <span className="grid size-8 shrink-0 place-items-center rounded-xl bg-brand/10 text-brand-ink">
                    {action.icon}
                  </span>
                  <span className="min-w-0 flex-1">
                    <span className="block truncate text-sm font-medium text-ink">{action.label}</span>
                    {action.description && (
                      <span className="block truncate text-[11px] text-ink-soft">{action.description}</span>
                    )}
                  </span>
                </button>
              ))}
            </div>

            <p className="mt-1.5 border-t border-[var(--spatial-divider)] px-2.5 pt-2 pb-1 text-[10px] text-ink-soft">
              Drag the floating control to move it.
            </p>
          </motion.div>
        )}
      </AnimatePresence>

      <button
        ref={triggerRef}
        type="button"
        aria-haspopup="menu"
        aria-expanded={open}
        aria-controls={open ? menuId : undefined}
        aria-label={open ? 'Close Control Centre' : 'Open Control Centre'}
        onPointerDown={handlePointerDown}
        onPointerMove={handlePointerMove}
        onPointerUp={handlePointerUp}
        className="spatial-dialog grid size-[52px] cursor-grab place-items-center rounded-[18px] text-brand-ink transition-transform active:scale-95 active:cursor-grabbing focus:outline-none focus-visible:ring-2 focus-visible:ring-brand/60"
        style={{
          backgroundColor: open
            ? 'var(--brand)'
            : 'color-mix(in srgb, var(--spatial-surface-solid) 78%, transparent)',
          color: open ? 'var(--on-brand)' : 'var(--brand-ink)',
        }}
      >
        {open ? <X size={20} /> : <LayoutGrid size={20} />}
      </button>
    </div>
  );
}
