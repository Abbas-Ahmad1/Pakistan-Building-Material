import React, { useCallback, useEffect, useState } from 'react';
import { apiRequest } from '../services/api';
import { ProofPicture } from '../components/common/ProofPicture';
import { formatMoneyTrim, formatRsTrim as rs } from '../utils/format';
import { ReasonPromptModal } from '../components/common/ReasonPromptModal';

// ADMIN-only: pending online-form requests + form link management
// (migration 037). Approve creates the normal hawala order.
const fmtRiyal = (n: number) => `${formatMoneyTrim(n)} Riyal`;
const paymentMethodLabel = (m?: string | null) =>
  m === 'BANK' ? 'Bank Account' : m === 'JAZZCASH' ? 'JazzCash' : m === 'EASYPAISA' ? 'Easypaisa' : 'Cash';

interface ReqReceiver { id: number; receiver_name: string; mobile: string; address: string | null; amount: number; riyal_amount?: number | null }
interface HawalaRequest {
  id: number; sender_name: string; sender_mobile?: string | null; riyal_rate?: number | null; riyal_total?: number | null;
  payment_method?: string | null; payment_account_number?: string | null; has_proof?: boolean; label: string; total_amount: number;
  note: string | null; status: string; created_at: string; receivers: ReqReceiver[];
}
interface FormLink { id: number; label: string; branch_name?: string; is_active: number; pending_count: number; created_at: string }

export const HawalaFormAdmin: React.FC<{ onChanged: () => void }> = ({ onChanged }) => {
  const [requests, setRequests] = useState<HawalaRequest[]>([]);
  const [links, setLinks] = useState<FormLink[]>([]);
  const [error, setError] = useState<string | null>(null);
  const [message, setMessage] = useState<string | null>(null);
  const [linkLabel, setLinkLabel] = useState('');
  const [pin, setPin] = useState('');
  const [created, setCreated] = useState<{ link: string; pin: string } | null>(null);
  const [busyId, setBusyId] = useState<number | null>(null);
  const [rejectTargetId, setRejectTargetId] = useState<number | null>(null);
  const [isInitialLoading, setIsInitialLoading] = useState(true);
  const [linksError, setLinksError] = useState<string | null>(null);
  const [isCreatingLink, setIsCreatingLink] = useState(false);
  // Pending-requests pagination (M-07): first page on load/refresh,
  // Load More appends further pages until the server total.
  const PAGE_SIZE = 20;
  const [requestsTotal, setRequestsTotal] = useState<number | null>(null);
  const [requestsHasMore, setRequestsHasMore] = useState(false);
  const [isLoadingMore, setIsLoadingMore] = useState(false);
  const [loadMoreError, setLoadMoreError] = useState<string | null>(null);

  const readTotal = (res: any, loaded: number): number | null => {
    const raw = res?.meta?.total ?? res?.total ?? res?.meta?.pending_count ?? res?.pending_count;
    return raw !== undefined && raw !== null && Number.isFinite(Number(raw))
      ? Number(raw)
      : loaded >= PAGE_SIZE
        ? null
        : loaded;
  };

  const load = useCallback(async () => {
    try {
      const [r, l] = await Promise.all([
        apiRequest(`/api/hawala/requests?status=PENDING&limit=${PAGE_SIZE}&offset=0`),
        apiRequest('/api/hawala/form-links'),
      ]);
      if (r.success) {
        const rows = Array.isArray(r.data) ? r.data : [];
        setRequests(rows);
        const total = readTotal(r, rows.length);
        setRequestsTotal(total);
        setRequestsHasMore(total !== null ? rows.length < total : rows.length >= PAGE_SIZE);
        setLoadMoreError(null);
      } else setError(r.message || 'Could not load pending requests.');
      if (l.success) {
        setLinks(Array.isArray(l.data) ? l.data : []);
        setLinksError(null);
      } else {
        // A failed link load must be visible, not an empty list that
        // looks like "no form link exists".
        setLinksError(l.message || 'Could not load form links. Please try again.');
      }
    } catch (e: any) { setError(e?.message || 'Could not load pending requests.'); }
    finally { setIsInitialLoading(false); }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);
  useEffect(() => { load(); }, [load]);

  const loadMoreRequests = async () => {
    if (isLoadingMore) return;
    setIsLoadingMore(true);
    setLoadMoreError(null);
    try {
      const res = await apiRequest(
        `/api/hawala/requests?status=PENDING&limit=${PAGE_SIZE}&offset=${requests.length}`
      );
      if (res.success) {
        const rows = Array.isArray(res.data) ? res.data : [];
        const merged = [...requests, ...rows.filter((x: HawalaRequest) => !requests.some((y) => y.id === x.id))];
        setRequests(merged);
        const total = readTotal(res, merged.length);
        setRequestsTotal(total);
        setRequestsHasMore(
          total !== null ? merged.length < total : rows.length >= PAGE_SIZE && merged.length > requests.length
        );
      } else {
        setLoadMoreError(res.message || 'Could not load more pending requests. Loaded requests are unchanged.');
      }
    } catch (e: any) {
      setLoadMoreError(e?.message || 'Could not load more pending requests. Loaded requests are unchanged.');
    } finally { setIsLoadingMore(false); }
  };

  const act = async (id: number, kind: 'approve' | 'reject', reason = '') => {
    // Reject goes through ReasonPromptModal (F-20): Cancel there must
    // NOT reject; only an explicit confirm (reason may be empty) does.
    if (kind === 'approve' && !window.confirm('Approve this request? A Wadi-AL-Maidan Group order will be created.')) return;
    setBusyId(id); setError(null);
    try {
      const res = await apiRequest(`/api/hawala/requests/${id}/${kind}`, {
        method: 'POST', body: JSON.stringify({ reason }),
      });
      if (res.success) {
        // R-21: auto-Riyal skip warning must not hide in the
        // green success box.
        if ((res.data as any)?.riyal_auto_warning) setError(res.message || (res.data as any).riyal_auto_warning);
        else setMessage(res.message || 'Done.');
        await load(); onChanged();
      }
      else setError(res.message || 'Could not complete. Please try again.');
    } catch (e: any) { setError(e?.message || 'Could not complete. Please try again.'); }
    finally { setBusyId(null); }
  };

  const createLink = async (e: React.FormEvent) => {
    e.preventDefault();
    if (isCreatingLink) return; // double-submit would deactivate the just-created link
    setError(null); setCreated(null);
    if (!linkLabel.trim()) { setError('Enter a label, e.g. Saudi Assistant.'); return; }
    if (!/^\d{4,6}$/.test(pin.trim())) { setError('PIN must be 4 to 6 digits.'); return; }
    setIsCreatingLink(true);
    try {
      const res = await apiRequest('/api/hawala/form-links', {
        method: 'POST', body: JSON.stringify({ label: linkLabel.trim(), pin: pin.trim() }),
      });
      if (res.success && res.data?.form_path) {
        setCreated({ link: `${window.location.origin}${window.location.pathname}${res.data.form_path}`, pin: res.data.pin });
        setLinkLabel(''); setPin(''); await load();
      } else setError(res.message || 'Could not create link.');
    } catch (e: any) { setError(e?.message || 'Could not create link.'); }
    finally { setIsCreatingLink(false); }
  };

  const deactivate = async (id: number) => {
    if (!window.confirm('Deactivate this form link? The assistant will not be able to submit.')) return;
    const res = await apiRequest(`/api/hawala/form-links/${id}/deactivate`, { method: 'POST', body: '{}' });
    if (res.success) { setMessage(res.message); await load(); } else setError(res.message || 'Could not deactivate.');
  };

  const input = 'w-full min-w-0 box-border px-3 py-2.5 bg-white border border-stone-300 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-amber-600/30';
  const label = 'block text-xs font-bold text-stone-700 mb-1';

  return (
    <div className="space-y-4">
      <div className="bg-white rounded-xl border border-stone-200 shadow-xs overflow-hidden">
        <div className="p-4 bg-[#ead9bd] border-b border-amber-300/70 border-l-4 border-l-amber-700">
          <h2 className="font-bold text-sm">Pending Requests (Online Form) — {requestsTotal ?? requests.length}</h2>
          <p className="text-[11px] text-stone-600">Approve creates the normal Wadi-AL-Maidan Group order with receiver checklist. Only ADMIN can approve or reject.</p>
        </div>
        <div className="p-4 space-y-3">
          {error && <div role="alert" className="p-3 rounded-lg bg-red-50 border border-red-200 text-red-800 text-xs font-semibold">{error}</div>}
          {message && <div role="status" className="p-3 rounded-lg bg-emerald-50 border border-emerald-200 text-emerald-800 text-xs font-semibold">{message}</div>}
          {isInitialLoading && <p className="text-xs text-stone-500" role="status">Loading pending requests...</p>}
          {!isInitialLoading && requests.length === 0 && !error && <p className="text-xs text-stone-500">No pending requests.</p>}
          {requests.map((r) => (
            <div key={r.id} className="border border-stone-200 rounded-xl p-3 space-y-2 min-w-0">
              <div className="flex flex-wrap items-center justify-between gap-2">
                <span className="text-sm font-black text-stone-900 break-words">
                  {r.sender_name}{r.sender_mobile ? ` (${r.sender_mobile})` : ''} <span className="text-stone-500 font-semibold">({r.label})</span>
                </span>
                <span className="text-sm font-black text-amber-800">{rs(r.total_amount)}</span>
              </div>
              <p className="text-[11px] text-stone-500">{r.created_at}{r.note ? ` · ${r.note}` : ''}</p>
              <p className="text-[11px] font-semibold text-stone-700">
                Payment: {paymentMethodLabel(r.payment_method)}
                {r.payment_method && r.payment_method !== 'CASH' && r.payment_account_number
                  ? ` · ${r.payment_account_number}` : ''}
              </p>
              {!!r.riyal_rate && Number(r.riyal_rate) > 0 && (
                <p className="text-[11px] font-semibold text-stone-600">
                  Riyal Rate: Rs. {Number(r.riyal_rate).toLocaleString(undefined, { maximumFractionDigits: 4 })} per Riyal
                  {' · '}{r.riyal_total ? fmtRiyal(r.riyal_total) : `approx. ${(Number(r.total_amount) / Number(r.riyal_rate)).toLocaleString(undefined, { maximumFractionDigits: 2 })} Riyal`}
                </p>
              )}
              {r.has_proof && (
                <ProofPicture endpoint={`/api/hawala/requests/${r.id}/proof`} label={`Proof picture for request #${r.id}`} />
              )}
              <div className="overflow-x-auto max-w-full">
                <table className="w-full min-w-[560px] text-xs">
                  <tbody>
                    {(Array.isArray(r.receivers) ? r.receivers : []).map((x) => (
                      <tr key={x.id} className="border-t border-stone-100">
                        <td className="py-1.5 pr-3 font-semibold">{x.receiver_name}</td>
                        <td className="py-1.5 pr-3 whitespace-nowrap">{x.mobile}</td>
                        <td className="py-1.5 pr-3 text-stone-500">{x.address || '—'}</td>
                        <td className="py-1.5 pr-3 text-right font-semibold whitespace-nowrap">{x.riyal_amount ? fmtRiyal(x.riyal_amount) : '—'}</td>
                        <td className="py-1.5 text-right font-bold whitespace-nowrap">{rs(x.amount)}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
              <div className="flex flex-wrap gap-2">
                <button type="button" disabled={busyId === r.id} onClick={() => act(r.id, 'approve')}
                  className="px-4 py-2 bg-emerald-700 hover:bg-emerald-800 disabled:opacity-50 text-white rounded-lg text-xs font-bold">Approve</button>
                <button type="button" disabled={busyId === r.id} onClick={() => setRejectTargetId(r.id)}
                  className="px-4 py-2 bg-white border border-rose-300 text-rose-700 rounded-lg text-xs font-bold">Reject</button>
              </div>
            </div>
          ))}
          {!isInitialLoading && requests.length > 0 && (
            <div className="flex flex-wrap items-center justify-between gap-2 min-w-0">
              <span className="text-xs text-stone-500">
                Showing <strong className="text-stone-800">{requests.length}</strong> of{' '}
                <strong className="text-stone-800">
                  {requestsTotal !== null ? requestsTotal : requestsHasMore ? `${requests.length}+` : requests.length}
                </strong> pending requests
              </span>
              {requestsHasMore && (
                <button type="button" onClick={loadMoreRequests} disabled={isLoadingMore}
                  className="px-4 py-2 bg-amber-700 hover:bg-amber-800 disabled:opacity-50 text-white rounded-lg text-xs font-bold">
                  {isLoadingMore ? 'Loading...' : 'Load More'}
                </button>
              )}
            </div>
          )}
          {loadMoreError && (
            <div role="alert" className="p-3 rounded-lg bg-red-50 border border-red-200 text-red-800 text-xs font-semibold">{loadMoreError}</div>
          )}
        </div>
      </div>

      <div className="bg-white rounded-xl border border-stone-200 shadow-xs overflow-hidden">
        <div className="p-4 bg-[#ead9bd] border-b border-amber-300/70 border-l-4 border-l-amber-700">
          <h2 className="font-bold text-sm">Form Links</h2>
          <p className="text-[11px] text-stone-600">One private link + PIN for the Saudi assistant. Creating a new link deactivates the old one. Link is shown only once.</p>
        </div>
        <div className="p-4 space-y-3">
          {linksError && (
            <div role="alert" className="p-3 rounded-lg bg-red-50 border border-red-200 text-red-800 text-xs font-semibold flex flex-wrap items-center justify-between gap-2">
              <span>Form links could not be loaded: {linksError} The list below may be empty or out of date.</span>
              <button type="button" onClick={load} className="px-3 py-1.5 bg-red-700 hover:bg-red-800 text-white rounded-lg font-bold shrink-0">Retry</button>
            </div>
          )}
          {isInitialLoading && <p className="text-xs text-stone-500" role="status">Loading form links...</p>}
          <form onSubmit={createLink} className="grid grid-cols-1 sm:grid-cols-3 gap-3">
            <div>
              <label className={label}>Label (e.g. Saudi Assistant) <span className="text-rose-600">*</span></label>
              <input className={input} value={linkLabel} onChange={(e) => setLinkLabel(e.target.value)} />
            </div>
            <div>
              <label className={label}>PIN (4-6 digits) <span className="text-rose-600">*</span></label>
              <input className={input} inputMode="numeric" value={pin}
                onChange={(e) => setPin(e.target.value.replace(/\D/g, '').slice(0, 6))} />
            </div>
            <div className="flex items-end">
              <button type="submit" disabled={isCreatingLink} className="w-full sm:w-auto px-5 py-2.5 bg-amber-700 hover:bg-amber-800 disabled:opacity-50 text-white rounded-lg text-sm font-bold">{isCreatingLink ? 'Creating...' : 'Create Link'}</button>
            </div>
          </form>
          {created && (
            <div className="p-3 rounded-lg bg-amber-50 border border-amber-300 text-xs space-y-1 break-all">
              <p className="font-bold text-amber-900">Copy now — this link will not be shown again:</p>
              <p>{created.link}</p>
              <p>PIN: <strong>{created.pin}</strong></p>
              <button type="button" className="font-bold text-amber-800 underline"
                onClick={() => navigator.clipboard?.writeText(`${created.link}\nPIN: ${created.pin}`)}>Copy link + PIN</button>
            </div>
          )}
          {links.map((l) => (
            <div key={l.id} className="flex flex-wrap items-center justify-between gap-2 border border-stone-200 rounded-lg px-3 py-2 text-xs">
              <span className="font-semibold break-words">{l.label}
                <span className="text-stone-500"> · {l.is_active ? 'Active' : 'Inactive'} · Pending {l.pending_count}</span>
              </span>
              {!!l.is_active && (
                <button type="button" onClick={() => deactivate(l.id)}
                  className="px-3 py-1.5 border border-rose-300 text-rose-700 rounded-lg font-bold">Deactivate</button>
              )}
            </div>
          ))}
        </div>
      </div>
      {rejectTargetId !== null && (
        <ReasonPromptModal
          title="Reject this request"
          message="The request will be rejected and no order will be created. Press Cancel to keep it pending."
          confirmLabel="Reject"
          busy={busyId === rejectTargetId}
          onCancel={() => setRejectTargetId(null)}
          onConfirm={(reason) => { const id = rejectTargetId; setRejectTargetId(null); act(id, 'reject', reason); }}
        />
      )}
    </div>
  );
};
