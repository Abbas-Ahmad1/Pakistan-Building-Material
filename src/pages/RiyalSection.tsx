import React, { useCallback, useEffect, useRef, useState } from 'react';
import { AlertCircle, Ban, Coins } from 'lucide-react';
import { apiRequest } from '../services/api';
import { idempotencyKeyFor, IdempotencyRef } from '../utils/idempotency';
import { karachiToday } from '../utils/format';

// Riyal received / sold + profit (migrations 043 + 049, ADMIN only).
// Taken at Rs. 73, sold at Rs. 74: profit is the difference, locked
// on the sale row at the pool moving-average cost when it was sold
// (R-03), so a later receipt never restates it. List follows the
// page date filter; balance/profit cards are all-time positions.
const rs = (n: number) => `Rs. ${Number(n || 0).toLocaleString()}`;
const sar = (n: number) => `${Number(n || 0).toLocaleString()} Riyal`;
// R-11: shop date is Asia/Karachi, not the device timezone.
const todayKarachi = karachiToday;

interface RiyalTxn {
  id: number;
  type: 'RECEIVED' | 'SOLD';
  riyal_amount: number;
  rate: number;
  rs_amount: number;
  profit: number | null;
  avg_cost_rate_snapshot?: number | null;
  cost_rs_snapshot?: number | null;
  profit_rs_snapshot?: number | null;
  txn_date: string;
  note: string | null;
  source_request_id?: number | null;
  source_order_id?: number | null;
  is_auto?: boolean;
  status: 'ACTIVE' | 'VOID';
  branch_name?: string | null;
  created_by_name?: string | null;
}

interface RiyalSummary {
  received_riyal: number;
  received_rs: number;
  sold_riyal: number;
  sold_rs: number;
  balance_riyal: number;
  avg_cost_rate: number;
  received_avg_rate?: number;
  balance_cost_rs?: number;
  sold_cost_rs?: number;
  total_profit: number;
}

export const RiyalSection: React.FC<{ dateFrom: string; dateTo: string }> = ({ dateFrom, dateTo }) => {
  const [rows, setRows] = useState<RiyalTxn[]>([]);
  const [summary, setSummary] = useState<RiyalSummary>({
    received_riyal: 0, received_rs: 0, sold_riyal: 0, sold_rs: 0,
    balance_riyal: 0, avg_cost_rate: 0, total_profit: 0,
  });
  const [error, setError] = useState<string | null>(null);
  const [message, setMessage] = useState<string | null>(null);
  const [isLoading, setIsLoading] = useState(true);
  // F-04: the list is paged (100/page, backend `total`); Load More
  // appends instead of silently hiding older entries past 100.
  const PAGE_SIZE = 100;
  const [totalCount, setTotalCount] = useState<number | null>(null);
  const rowsLengthRef = useRef(0);
  rowsLengthRef.current = rows.length;
  const [isLoadingMore, setIsLoadingMore] = useState(false);
  const [form, setForm] = useState({
    type: 'RECEIVED' as 'RECEIVED' | 'SOLD',
    riyal_amount: '',
    rate: '',
    txn_date: todayKarachi(),
    note: '',
  });
  const [formError, setFormError] = useState<string | null>(null);
  const [isSaving, setIsSaving] = useState(false);
  const idempotencyRef = useRef<IdempotencyRef>(null);
  const [voidTarget, setVoidTarget] = useState<RiyalTxn | null>(null);
  const [voidError, setVoidError] = useState<string | null>(null);
  const [isVoiding, setIsVoiding] = useState(false);

  const load = useCallback(async (append = false) => {
    if (append) setIsLoadingMore(true); else setIsLoading(true);
    try {
      const params = new URLSearchParams({
        limit: String(PAGE_SIZE),
        offset: String(append ? rowsLengthRef.current : 0),
      });
      if (dateFrom) params.set('date_from', dateFrom);
      if (dateTo) params.set('date_to', dateTo);
      const res = await apiRequest(`/api/hawala/riyal?${params.toString()}`);
      if (res.success) {
        const page: RiyalTxn[] = Array.isArray(res.data) ? res.data : [];
        setRows((prev) =>
          append ? [...prev, ...page.filter((r) => !prev.some((x) => x.id === r.id))] : page
        );
        setTotalCount(
          res.total !== undefined && res.total !== null ? Number(res.total) : null
        );
        if (res.summary && typeof res.summary === 'object') {
          setSummary((prev) => {
            const merged: any = { ...prev, ...res.summary };
            for (const k of Object.keys(merged)) {
              const n = Number(merged[k]);
              merged[k] = Number.isFinite(n) ? n : 0;
            }
            return merged;
          });
        }
        setError(null);
      } else {
        setError(res.message || 'Could not load Riyal record. Please try again.');
      }
    } catch (e: any) {
      setError(e?.message || 'Could not load Riyal record. Please try again.');
    } finally {
      setIsLoading(false);
      setIsLoadingMore(false);
    }
  }, [dateFrom, dateTo]);

  useEffect(() => { load(); }, [load]);

  const focusField = (id: string) => {
    window.setTimeout(() => document.getElementById(id)?.focus(), 50);
  };

  const submit = async (e: React.FormEvent) => {
    e.preventDefault();
    setFormError(null);
    setMessage(null);
    const riyalAmount = Number(form.riyal_amount);
    const rate = Number(form.rate);
    if (!riyalAmount || riyalAmount <= 0) {
      setFormError('Enter the Riyal amount.');
      focusField('riyal-amount');
      return;
    }
    if (!rate || rate <= 0 || rate > 1000) {
      setFormError('Enter the rate in Rs. per Riyal, e.g. 74.50.');
      focusField('riyal-rate');
      return;
    }
    if (!form.txn_date || form.txn_date > todayKarachi()) {
      setFormError('Enter a valid date, today or earlier.');
      focusField('riyal-date');
      return;
    }
    if (form.type === 'SOLD' && riyalAmount > summary.balance_riyal + 0.004) {
      setFormError(
        `Cannot sell ${riyalAmount.toLocaleString()} Riyal: only ${Number(summary.balance_riyal || 0).toLocaleString()} Riyal is in balance. Record the Riyal received first.`
      );
      focusField('riyal-amount');
      return;
    }
    const payload = {
      type: form.type,
      riyal_amount: riyalAmount,
      rate,
      txn_date: form.txn_date,
      note: form.note.trim() || undefined,
    };
    setIsSaving(true);
    try {
      const key = idempotencyKeyFor(idempotencyRef, payload, 'riyal-transaction');
      const res = await apiRequest('/api/hawala/riyal', {
        method: 'POST',
        headers: { 'Idempotency-Key': key },
        body: JSON.stringify(payload),
      });
      if (res.success) {
        idempotencyRef.current = null;
        setForm({ ...form, riyal_amount: '', rate: '', note: '' });
        setMessage(res.message || 'Riyal entry recorded.');
        load();
      } else {
        setFormError(res.message || 'Could not record the Riyal entry. Please check the details and try again.');
      }
    } catch (err: any) {
      setFormError(err?.message || 'Could not record the Riyal entry. Please try again.');
    } finally {
      setIsSaving(false);
    }
  };

  const confirmVoid = async () => {
    if (!voidTarget) return;
    setVoidError(null);
    setIsVoiding(true);
    try {
      const res = await apiRequest(`/api/hawala/riyal/${voidTarget.id}/void`, {
        method: 'POST',
        body: JSON.stringify({}),
      });
      if (res.success) {
        setVoidTarget(null);
        setMessage(res.message || 'Riyal entry voided.');
        load();
      } else {
        setVoidError(res.message || 'Could not void this Riyal entry.');
      }
    } catch (err: any) {
      setVoidError(err?.message || 'Could not void this Riyal entry.');
    } finally {
      setIsVoiding(false);
    }
  };

  const inputClass =
    'w-full min-w-0 box-border px-3 py-2.5 bg-white border border-stone-300 rounded-lg text-sm text-stone-900 placeholder-stone-400 focus:outline-none focus:border-amber-600 focus:ring-2 focus:ring-amber-600/20';
  const labelClass = 'block text-xs font-bold text-stone-700 mb-1';
  const previewRs = Number(form.riyal_amount) > 0 && Number(form.rate) > 0
    ? Number(form.riyal_amount) * Number(form.rate)
    : 0;

  return (
    <div className="bg-white rounded-xl border border-stone-200 shadow-xs overflow-hidden w-full min-w-0">
      <div className="p-4 bg-[#ead9bd] border-b border-amber-300/70 border-l-4 border-l-amber-700 text-stone-900">
        <h2 className="font-bold text-sm flex items-center gap-2">
          <Coins className="w-4 h-4" /> Riyal Received / Sold — Profit
        </h2>
        <p className="text-[11px] text-stone-600">
          Approved form requests add Riyal Received automatically at the entered rate. Record Riyal sold here when you sell it. Each sale's profit is locked at the average cost of the Riyal pool when it was sold, so later receipts never change it. Cards are all-time; the list follows the date filter above.
        </p>
      </div>

      <div className="p-3 sm:p-4 space-y-3 min-w-0">
        {error && (
          <div role="alert" className="p-3 rounded-lg bg-red-50 border border-red-200 text-red-800 text-xs font-semibold flex items-start gap-2">
            <AlertCircle className="w-4 h-4 shrink-0 mt-0.5" />
            <span>{error}</span>
          </div>
        )}
        {message && (
          <div className="p-3 rounded-lg bg-emerald-50 border border-emerald-200 text-emerald-800 text-xs font-semibold">{message}</div>
        )}

        <div className="grid grid-cols-2 lg:grid-cols-4 gap-2 sm:gap-3 min-w-0">
          <div className="border border-stone-200 rounded-xl p-3 min-w-0">
            <span className="block text-[11px] uppercase font-bold text-stone-500">Riyal Received</span>
            <span className="text-base sm:text-lg font-black text-stone-900">{sar(summary.received_riyal)}</span>
            <span className="block text-[11px] text-stone-500">{rs(summary.received_rs)}{summary.balance_riyal > 0 && summary.avg_cost_rate > 0 ? ` · pool avg Rs. ${summary.avg_cost_rate} / Riyal` : summary.received_avg_rate ? ` · avg Rs. ${summary.received_avg_rate} / Riyal` : ''}</span>
          </div>
          <div className="border border-stone-200 rounded-xl p-3 min-w-0">
            <span className="block text-[11px] uppercase font-bold text-stone-500">Riyal Sold</span>
            <span className="text-base sm:text-lg font-black text-stone-900">{sar(summary.sold_riyal)}</span>
            <span className="block text-[11px] text-stone-500">{rs(summary.sold_rs)}</span>
          </div>
          <div className="border border-stone-200 rounded-xl p-3 min-w-0">
            <span className="block text-[11px] uppercase font-bold text-stone-500">Riyal Balance</span>
            <span className="text-base sm:text-lg font-black text-amber-700">{sar(summary.balance_riyal)}</span>
            <span className="block text-[11px] text-stone-500">Still to sell</span>
          </div>
          <div className="border border-stone-200 rounded-xl p-3 min-w-0">
            <span className="block text-[11px] uppercase font-bold text-stone-500">Total Riyal Profit</span>
            <span className={`text-base sm:text-lg font-black ${summary.total_profit >= 0 ? 'text-emerald-700' : 'text-rose-700'}`}>{rs(summary.total_profit)}</span>
            <span className="block text-[11px] text-stone-500">Locked at sale-time average cost</span>
          </div>
        </div>

        <form onSubmit={submit} className="space-y-3">
          {formError && (
            <div role="alert" className="p-3 rounded-lg bg-red-50 border border-red-200 text-red-800 text-xs font-semibold flex items-start gap-2">
              <AlertCircle className="w-4 h-4 shrink-0 mt-0.5" />
              <span>{formError}</span>
            </div>
          )}
          <div className="grid grid-cols-2 gap-2">
            {(['RECEIVED', 'SOLD'] as const).map((t) => (
              <button
                key={t}
                type="button"
                onClick={() => { setForm({ ...form, type: t }); setFormError(null); }}
                className={`px-3 py-2.5 rounded-lg text-xs font-bold border transition-colors ${
                  form.type === t
                    ? 'bg-amber-700 text-white border-amber-700'
                    : 'bg-white text-stone-700 border-stone-300 hover:bg-stone-50'
                }`}
              >
                {t === 'RECEIVED' ? 'Riyal Received' : 'Riyal Sold'}
              </button>
            ))}
          </div>
          <div className="grid grid-cols-1 sm:grid-cols-4 gap-3">
            <div className="min-w-0">
              <label htmlFor="riyal-amount" className={labelClass}>
                Riyal Amount <span className="text-rose-600">*</span>
              </label>
              <input
                id="riyal-amount"
                type="number"
                inputMode="decimal"
                min="0"
                step="0.01"
                value={form.riyal_amount}
                onChange={(e) => { setForm({ ...form, riyal_amount: e.target.value }); setFormError(null); }}
                placeholder="e.g. 1000"
                className={inputClass}
              />
            </div>
            <div className="min-w-0">
              <label htmlFor="riyal-rate" className={labelClass}>
                Rate (Rs. per Riyal) <span className="text-rose-600">*</span>
              </label>
              <input
                id="riyal-rate"
                type="number"
                inputMode="decimal"
                min="0"
                step="0.0001"
                value={form.rate}
                onChange={(e) => { setForm({ ...form, rate: e.target.value }); setFormError(null); }}
                placeholder="e.g. 74.50"
                className={inputClass}
              />
            </div>
            <div className="min-w-0">
              <label htmlFor="riyal-date" className={labelClass}>
                Date <span className="text-rose-600">*</span>
              </label>
              <input
                id="riyal-date"
                type="date"
                max={todayKarachi()}
                value={form.txn_date}
                onChange={(e) => { setForm({ ...form, txn_date: e.target.value }); setFormError(null); }}
                className={inputClass}
              />
            </div>
            <div className="min-w-0">
              <label htmlFor="riyal-note" className={labelClass}>Note (optional)</label>
              <input
                id="riyal-note"
                type="text"
                value={form.note}
                onChange={(e) => setForm({ ...form, note: e.target.value })}
                placeholder="Optional"
                className={inputClass}
              />
            </div>
          </div>
          {previewRs > 0 && (
            <p className="text-[11px] font-semibold text-stone-600">
              {Number(form.riyal_amount).toLocaleString()} Riyal x Rs. {form.rate} = {rs(Math.round(previewRs * 100) / 100)}
            </p>
          )}
          <button
            type="submit"
            disabled={isSaving}
            className="w-full sm:w-auto px-5 py-2.5 bg-amber-700 hover:bg-amber-800 disabled:opacity-50 text-white rounded-lg text-sm font-bold"
          >
            {isSaving ? 'Saving...' : form.type === 'RECEIVED' ? 'Record Riyal Received' : 'Record Riyal Sold'}
          </button>
        </form>

        {isLoading ? (
          <div className="py-8 text-center text-stone-400 text-xs">Loading...</div>
        ) : rows.length === 0 ? (
          <div className="py-8 text-center text-stone-400 text-xs px-4">
            No Riyal entries in this period yet.
          </div>
        ) : (
          <div className="overflow-x-auto max-w-full">
            <table className="w-full text-xs min-w-[640px]">
              <thead>
                <tr className="text-left text-stone-500 border-b border-stone-200">
                  <th className="py-2.5 px-3 font-bold">Date</th>
                  <th className="py-2.5 px-3 font-bold">Type</th>
                  <th className="py-2.5 px-3 font-bold text-right">Riyal</th>
                  <th className="py-2.5 px-3 font-bold text-right">Rate</th>
                  <th className="py-2.5 px-3 font-bold text-right">Amount</th>
                  <th className="py-2.5 px-3 font-bold text-right">Profit</th>
                  <th className="py-2.5 px-3 font-bold">Note</th>
                  <th className="py-2.5 px-3 font-bold text-right">Action</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-stone-100">
                {rows.map((r) => (
                  <tr key={r.id} className={r.status === 'VOID' ? 'opacity-50' : ''}>
                    <td className="py-2.5 px-3 whitespace-nowrap">{r.txn_date}</td>
                    <td className="py-2.5 px-3 whitespace-nowrap">
                      <span className={`px-2 py-0.5 rounded text-[11px] font-bold ${r.type === 'RECEIVED' ? 'bg-emerald-100 text-emerald-800' : 'bg-amber-100 text-amber-800'}`}>
                        {r.type === 'RECEIVED' ? 'Received' : 'Sold'}
                      </span>
                      {r.is_auto && (
                        <span className="ml-1 px-2 py-0.5 rounded text-[11px] font-bold bg-sky-100 text-sky-800">
                          Auto{r.source_request_id ? ` · Form #${r.source_request_id}` : ''}
                        </span>
                      )}
                      {r.status === 'VOID' && (
                        <span className="ml-1 px-2 py-0.5 rounded text-[11px] font-bold bg-stone-200 text-stone-600">VOID</span>
                      )}
                    </td>
                    <td className="py-2.5 px-3 text-right font-bold whitespace-nowrap">{Number(r.riyal_amount).toLocaleString()}</td>
                    <td className="py-2.5 px-3 text-right whitespace-nowrap">Rs. {r.rate}</td>
                    <td className="py-2.5 px-3 text-right font-bold whitespace-nowrap">{rs(r.rs_amount)}</td>
                    <td className={`py-2.5 px-3 text-right font-bold whitespace-nowrap ${r.profit !== null && r.profit < 0 ? 'text-rose-700' : 'text-emerald-700'}`}>
                      {r.profit !== null ? rs(r.profit) : '—'}
                      {r.profit !== null && r.avg_cost_rate_snapshot ? (
                        <span className="block text-[10px] font-semibold text-stone-500">cost Rs. {r.avg_cost_rate_snapshot} / Riyal</span>
                      ) : null}
                    </td>
                    <td className="py-2.5 px-3 text-stone-500">{r.note || '—'}</td>
                    <td className="py-2.5 px-3 text-right">
                      {r.status === 'ACTIVE' && (
                        <button
                          type="button"
                          onClick={() => { setVoidTarget(r); setVoidError(null); }}
                          className="inline-flex items-center gap-1 px-2.5 py-1.5 border border-rose-300 text-rose-700 hover:bg-rose-50 rounded-lg text-[11px] font-bold"
                        >
                          <Ban className="w-3.5 h-3.5" /> Void
                        </button>
                      )}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
            <div className="flex items-center justify-between gap-3 py-2.5 px-1">
              <span className="text-[11px] text-stone-500">
                Showing <strong className="text-stone-800">{rows.length}</strong>
                {totalCount !== null ? (
                  <> of <strong className="text-stone-800">{totalCount}</strong> entries</>
                ) : (
                  <> entries{rows.length >= PAGE_SIZE ? ' (more may exist)' : ''}</>
                )}
              </span>
              {(totalCount !== null ? rows.length < totalCount : rows.length >= PAGE_SIZE) && (
                <button
                  type="button"
                  disabled={isLoadingMore}
                  onClick={() => load(true)}
                  className="px-3 py-1.5 border border-stone-300 hover:bg-stone-50 disabled:opacity-50 rounded-lg text-[11px] font-bold"
                >
                  {isLoadingMore ? 'Loading...' : 'Load More'}
                </button>
              )}
            </div>
          </div>
        )}
      </div>

      {voidTarget && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4">
          <div className="bg-white rounded-xl shadow-2xl max-w-md w-full p-5 space-y-4">
            <h3 className="font-black text-stone-900">Void Riyal Entry?</h3>
            <p className="text-xs text-stone-600">
              {voidTarget.type === 'RECEIVED' ? 'Received' : 'Sold'} {Number(voidTarget.riyal_amount).toLocaleString()} Riyal
              at Rs. {voidTarget.rate} on {voidTarget.txn_date} will be voided and removed from balance and profit.
            </p>
            {voidError && (
              <div role="alert" className="p-3 rounded-lg bg-red-50 border border-red-200 text-red-800 text-xs font-semibold flex items-start gap-2">
                <AlertCircle className="w-4 h-4 shrink-0 mt-0.5" />
                <span>{voidError}</span>
              </div>
            )}
            <div className="flex gap-2 justify-end">
              <button
                type="button"
                onClick={() => setVoidTarget(null)}
                className="px-4 py-2 border border-stone-300 rounded-lg text-xs font-bold hover:bg-stone-50"
              >
                Cancel
              </button>
              <button
                type="button"
                disabled={isVoiding}
                onClick={confirmVoid}
                className="px-4 py-2 bg-rose-700 hover:bg-rose-800 disabled:opacity-50 text-white rounded-lg text-xs font-bold"
              >
                {isVoiding ? 'Voiding...' : 'Void Entry'}
              </button>
            </div>
          </div>
        </div>
      )}
    </div>
  );
};
