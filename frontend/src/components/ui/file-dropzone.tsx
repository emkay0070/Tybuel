'use client';

import React, { useCallback, useRef, useState } from 'react';
import { UploadCloud, File as FileIcon, X } from 'lucide-react';
import { cn } from '@/lib/utils';

export interface FileDropzoneProps {
  /** Called with the accepted files */
  onFiles: (files: File[]) => void;
  /** Accepted MIME types, e.g. 'image/*' */
  accept?: string;
  multiple?: boolean;
  disabled?: boolean;
  className?: string;
  hint?: string;
}

/**
 * Accessible drag-and-drop file upload zone.
 *
 * Renders a labelled drop target that also works via keyboard (Enter/Space
 * opens the native file picker). Colors derive from semantic theme tokens so
 * it works across all experience families.
 */
export function FileDropzone({
  onFiles,
  accept = 'image/*',
  multiple = true,
  disabled = false,
  className,
  hint = 'Drag & drop, or click to browse',
}: FileDropzoneProps) {
  const inputRef = useRef<HTMLInputElement>(null);
  const [dragging, setDragging] = useState(false);

  const handleDrop = useCallback(
    (e: React.DragEvent) => {
      e.preventDefault();
      setDragging(false);
      if (disabled) return;
      const dropped = Array.from(e.dataTransfer.files ?? []);
      if (dropped.length > 0) onFiles(multiple ? dropped : dropped.slice(0, 1));
    },
    [disabled, multiple, onFiles],
  );

  const handleChange = useCallback(
    (e: React.ChangeEvent<HTMLInputElement>) => {
      const selected = Array.from(e.target.files ?? []);
      if (selected.length > 0) onFiles(multiple ? selected : selected.slice(0, 1));
      e.target.value = '';
    },
    [multiple, onFiles],
  );

  return (
    <div
      role="button"
      tabIndex={disabled ? -1 : 0}
      aria-disabled={disabled}
      onClick={() => !disabled && inputRef.current?.click()}
      onKeyDown={(e) => {
        if (!disabled && (e.key === 'Enter' || e.key === ' ')) {
          e.preventDefault();
          inputRef.current?.click();
        }
      }}
      onDragOver={(e) => {
        e.preventDefault();
        if (!disabled) setDragging(true);
      }}
      onDragLeave={() => setDragging(false)}
      onDrop={handleDrop}
      className={cn(
        'flex cursor-pointer flex-col items-center justify-center gap-2 rounded-2xl border-2 border-dashed px-6 py-8 text-center transition-colors',
        'focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--focus)]',
        dragging ? 'border-[var(--focus)] bg-brand/10' : 'border-edge bg-panel/40',
        disabled && 'cursor-not-allowed opacity-50',
        className,
      )}
    >
      <div className="flex h-11 w-11 items-center justify-center rounded-full bg-panel-2 text-brand-ink">
        <UploadCloud className="h-5 w-5" aria-hidden />
      </div>
      <div className="space-y-0.5">
        <p className="text-sm font-semibold text-ink">Drop files here</p>
        <p className="text-xs text-ink-soft">{hint}</p>
      </div>
      <input
        ref={inputRef}
        type="file"
        accept={accept}
        multiple={multiple}
        disabled={disabled}
        onChange={handleChange}
        className="sr-only"
        aria-label="Choose files"
      />
    </div>
  );
}

/** Compact row summarising a single pending file with a remove action. */
export function FileChip({
  file,
  onRemove,
  className,
}: {
  file: File;
  onRemove?: () => void;
  className?: string;
}) {
  return (
    <div
      className={cn(
        'flex items-center gap-2 rounded-lg border border-edge-soft bg-panel px-3 py-2 text-sm',
        className,
      )}
    >
      <FileIcon className="h-4 w-4 shrink-0 text-ink-soft" aria-hidden />
      <span className="min-w-0 flex-1 truncate text-ink">{file.name}</span>
      <span className="shrink-0 text-xs text-ink-mute">{(file.size / 1024).toFixed(0)} KB</span>
      {onRemove && (
        <button
          type="button"
          onClick={onRemove}
          aria-label={`Remove ${file.name}`}
          className="rounded-full p-1 text-ink-soft transition-colors hover:bg-panel-2 hover:text-ink focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--focus)]"
        >
          <X className="h-3.5 w-3.5" />
        </button>
      )}
    </div>
  );
}
