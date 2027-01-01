import React, { useEffect, useState } from 'react';
import { TOKEN_KEY } from '../../services/api';

// Optional Hawala proof picture (migration 047), ADMIN only.
// There is no public URL for a proof: the picture is fetched
// from the authenticated endpoint with the staff token and
// shown from a blob object URL. Thumbnail here, click for the
// full picture in an overlay. A failed load says so visibly
// instead of showing a broken image.
export const ProofPicture: React.FC<{ endpoint: string; label?: string }> = ({
  endpoint,
  label = 'Proof picture',
}) => {
  const [url, setUrl] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [open, setOpen] = useState(false);

  useEffect(() => {
    let objectUrl: string | null = null;
    let cancelled = false;
    (async () => {
      try {
        const token = localStorage.getItem(TOKEN_KEY);
        const res = await fetch(endpoint, {
          headers: token ? { Authorization: `Bearer ${token}` } : {},
        });
        if (!res.ok) throw new Error(`HTTP ${res.status}`);
        const blob = await res.blob();
        if (cancelled) return;
        objectUrl = URL.createObjectURL(blob);
        setUrl(objectUrl);
      } catch {
        if (!cancelled) setError('Proof picture could not be loaded.');
      }
    })();
    return () => {
      cancelled = true;
      if (objectUrl) URL.revokeObjectURL(objectUrl);
    };
  }, [endpoint]);

  if (error) {
    return <p role="alert" className="text-[11px] font-semibold text-rose-700">{error}</p>;
  }
  if (!url) {
    return <p className="text-[11px] text-stone-500" role="status">Loading proof picture...</p>;
  }
  return (
    <>
      <button
        type="button"
        onClick={() => setOpen(true)}
        className="inline-flex items-center gap-2 text-left"
        aria-label={`View ${label} full size`}
      >
        <img
          src={url}
          alt={label}
          className="h-16 w-16 rounded-lg border border-stone-300 object-cover bg-stone-50"
        />
        <span className="text-[11px] font-bold text-amber-800 underline">View proof picture</span>
      </button>
      {open && (
        <div
          className="fixed inset-0 z-50 flex items-center justify-center bg-black/70 p-4"
          role="dialog"
          aria-modal="true"
          aria-label={label}
          onClick={() => setOpen(false)}
        >
          <div className="max-h-full max-w-3xl overflow-auto rounded-xl bg-white p-3" onClick={(e) => e.stopPropagation()}>
            <div className="mb-2 flex items-center justify-between gap-3">
              <span className="text-xs font-black text-stone-800">{label}</span>
              <button
                type="button"
                onClick={() => setOpen(false)}
                className="px-3 py-1.5 border border-stone-300 rounded-lg text-xs font-bold"
              >
                Close
              </button>
            </div>
            <img src={url} alt={label} className="max-w-full h-auto rounded-lg" />
          </div>
        </div>
      )}
    </>
  );
};
