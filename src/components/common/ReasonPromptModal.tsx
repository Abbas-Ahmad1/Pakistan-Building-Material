import React, { useId, useState } from 'react';
import { X } from 'lucide-react';
import { useEscapeKey } from '../../hooks/useEscapeKey';

/**
 * Shared in-app replacement for window.prompt (F-20). Native prompts
 * silently abort on Cancel (and are blocked/ugly in some webviews),
 * so the caller could not tell "user cancelled" from "empty reason".
 * Here Cancel/Escape/X explicitly cancel (nothing is submitted), a
 * required reason shows an inline error instead of silently doing
 * nothing, and the dialog is labelled for screen readers.
 */
export const ReasonPromptModal: React.FC<{
  title: string;
  message: string;
  label?: string;
  required?: boolean;
  confirmLabel?: string;
  busy?: boolean;
  onCancel: () => void;
  onConfirm: (reason: string) => void;
}> = ({
  title,
  message,
  label = 'Reason',
  required = false,
  confirmLabel = 'Confirm',
  busy = false,
  onCancel,
  onConfirm,
}) => {
  const [reason, setReason] = useState('');
  const [error, setError] = useState<string | null>(null);
  const titleId = useId();
  const messageId = useId();
  const inputId = useId();
  const errorId = useId();
  useEscapeKey(onCancel, !busy);

  const submit = () => {
    if (required && !reason.trim()) {
      setError(`${label} is required. Enter it, or press Cancel to stop.`);
      return;
    }
    onConfirm(reason.trim());
  };

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/40 px-4">
      <div
        className="w-full max-w-sm rounded-2xl bg-white p-5 shadow-xl"
        role="dialog"
        aria-modal="true"
        aria-labelledby={titleId}
        aria-describedby={messageId}
      >
        <div className="mb-2 flex items-start justify-between gap-3">
          <h3 id={titleId} className="text-sm font-bold text-stone-900">{title}</h3>
          <button
            type="button"
            onClick={onCancel}
            disabled={busy}
            className="p-1.5 text-stone-400 hover:text-stone-700 disabled:opacity-50"
            aria-label={`Cancel: ${title}`}
          >
            <X className="w-4 h-4" aria-hidden="true" />
          </button>
        </div>
        <p id={messageId} className="mb-3 text-xs text-stone-600">{message}</p>
        <label htmlFor={inputId} className="mb-1 block text-xs font-bold text-stone-700">
          {label}{required ? ' *' : ' (optional)'}
        </label>
        <textarea
          id={inputId}
          value={reason}
          autoFocus
          rows={3}
          aria-required={required || undefined}
          aria-invalid={error ? true : undefined}
          aria-describedby={error ? errorId : undefined}
          onChange={(e) => { setReason(e.target.value); setError(null); }}
          className="w-full rounded-lg border border-stone-300 px-3 py-2.5 text-sm text-stone-900 focus:outline-none focus:ring-2 focus:ring-amber-600/30"
        />
        {error && (
          <p id={errorId} role="alert" className="mt-1.5 text-xs font-semibold text-rose-700">{error}</p>
        )}
        <div className="mt-4 flex gap-2">
          <button
            type="button"
            onClick={onCancel}
            disabled={busy}
            className="flex-1 rounded-lg border border-stone-300 bg-white py-2.5 text-sm font-bold text-stone-700 hover:bg-stone-50 disabled:opacity-50"
          >
            Cancel
          </button>
          <button
            type="button"
            onClick={submit}
            disabled={busy}
            aria-label={`${confirmLabel}: ${title}`}
            className="flex-1 rounded-lg bg-amber-800 py-2.5 text-sm font-bold text-white hover:bg-amber-900 disabled:opacity-50"
          >
            {busy ? 'Working...' : confirmLabel}
          </button>
        </div>
      </div>
    </div>
  );
};
