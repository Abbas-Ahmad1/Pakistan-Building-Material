import React, { useState, useEffect, useRef, useCallback } from 'react';
import {
  Truck,
  RefreshCw,
  AlertCircle,
  HandCoins,
  Ban,
  X,
} from 'lucide-react';
import { apiRequest } from '../services/api';
import { useAuth } from '../context/AuthContext';
import { idempotencyKeyFor, IdempotencyRef } from '../utils/idempotency';
import { formatRsTrim as rs, karachiToday } from '../utils/format';

// Loading / Unloading: the customer pays the loading fee on the
// bill, but the money belongs to the mazdoor. The shop holds it as
// amanat and pays it out from the drawer; it is not shop income.

interface Summary {
  billed_today: number;
  billed_month: number;
  billed_total: number;
  paid_today: number;
  paid_month: number;
  paid_total: number;
  balance_payable: number;
  future_billed_excluded?: number;
}

interface FeeEntry {
  id: number;
  invoice_number: string;
  sale_date: string;
  loading_fee: number;
  branch_name?: string | null;
  customer_name?: string | null;
}

interface MazdoorPayment {
  id: number;
  mazdoor_name: string;
  amount: number;
  payment_date: string;
  status: 'ACTIVE' | 'VOID';
  notes?: string | null;
  branch_name?: string | null;
  paid_by_name?: string | null;
}

// R-11: shop date is Asia/Karachi, not the device timezone.
const todayKarachi = karachiToday;

export const LoadingFeesView: React.FC = () => {
  const { user } = useAuth();
  const isAdmin = user?.role === 'ADMIN';

  const [summary, setSummary] = useState<Summary>({
    billed_today: 0,
    billed_month: 0,
    billed_total: 0,
    paid_today: 0,
    paid_month: 0,
    paid_total: 0,
    balance_payable: 0,
  });
  const [entries, setEntries] = useState<FeeEntry[]>([]);
  const [payments, setPayments] = useState<MazdoorPayment[]>([]);
  // M-09 pagination: each list pages separately against its server
  // total; fetchData (refresh / after a mutation) resets both to the
  // first page.
  const PAGE_SIZE = 50;
  const [entriesTotal, setEntriesTotal] = useState<number | null>(null);
  const [paymentsTotal, setPaymentsTotal] = useState<number | null>(null);
  const [entriesHasMore, setEntriesHasMore] = useState(false);
  const [paymentsHasMore, setPaymentsHasMore] = useState(false);
  const [loadingMore, setLoadingMore] = useState<'entries' | 'payments' | null>(null);
  const [loadMoreError, setLoadMoreError] = useState<string | null>(null);
  const [isLoading, setIsLoading] = useState(true);
  const [pageError, setPageError] = useState<string | null>(null);
  const [successMessage, setSuccessMessage] = useState<string | null>(null);

  const [form, setForm] = useState({ mazdoor_name: '', amount: '', notes: '' });
  const [formError, setFormError] = useState<string | null>(null);
  const [isSaving, setIsSaving] = useState(false);
  const payIdempotencyRef = useRef<IdempotencyRef>(null);

  const [voidTarget, setVoidTarget] = useState<MazdoorPayment | null>(null);
  const [voidError, setVoidError] = useState<string | null>(null);
  const [isVoiding, setIsVoiding] = useState(false);

  type LoadingFeesData = {
    summary: Summary;
    fee_entries: FeeEntry[];
    payments: MazdoorPayment[];
    entries_total?: number;
    payments_total?: number;
  };

  const applyTotals = (
    data: LoadingFeesData,
    entriesLoaded: number,
    paymentsLoaded: number,
    entriesPageRows: number,
    paymentsPageRows: number,
    // On a single-list Load More the other list's hasMore is left as-is
    // when the server sent no total for it (its page here is limit=1).
    updateEntries = true,
    updatePayments = true
  ) => {
    const eTotal =
      data.entries_total !== undefined && data.entries_total !== null
        ? Number(data.entries_total)
        : entriesPageRows >= PAGE_SIZE
          ? null
          : entriesLoaded;
    const pTotal =
      data.payments_total !== undefined && data.payments_total !== null
        ? Number(data.payments_total)
        : paymentsPageRows >= PAGE_SIZE
          ? null
          : paymentsLoaded;
    if (updateEntries || data.entries_total !== undefined) {
      setEntriesTotal(eTotal);
      setEntriesHasMore(eTotal !== null ? entriesLoaded < eTotal : entriesPageRows >= PAGE_SIZE);
    }
    if (updatePayments || data.payments_total !== undefined) {
      setPaymentsTotal(pTotal);
      setPaymentsHasMore(pTotal !== null ? paymentsLoaded < pTotal : paymentsPageRows >= PAGE_SIZE);
    }
  };

  const fetchData = useCallback(async () => {
    setIsLoading(true);
    try {
      const res = await apiRequest<LoadingFeesData>(
        `/api/loading-fees?entries_limit=${PAGE_SIZE}&entries_offset=0&payments_limit=${PAGE_SIZE}&payments_offset=0`
      );
      if (res.success && res.data) {
        if (res.data.summary) setSummary(res.data.summary);
        const nextEntries = Array.isArray(res.data.fee_entries) ? res.data.fee_entries : [];
        const nextPayments = Array.isArray(res.data.payments) ? res.data.payments : [];
        setEntries(nextEntries);
        setPayments(nextPayments);
        applyTotals(res.data, nextEntries.length, nextPayments.length, nextEntries.length, nextPayments.length);
        setLoadMoreError(null);
        setPageError(null);
      } else {
        setPageError(res.message || 'Could not load loading fees. Please try again.');
      }
    } catch (err: any) {
      setPageError(err?.message || 'Could not load loading fees. Please try again.');
    } finally {
      setIsLoading(false);
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  // Load the next page of ONE list. The other list is requested with
  // limit=1 (totals/summary stay current) and its rows are ignored, so
  // already-loaded pages of that list are not disturbed.
  const loadMore = async (kind: 'entries' | 'payments') => {
    if (loadingMore) return;
    setLoadingMore(kind);
    setLoadMoreError(null);
    try {
      const url =
        kind === 'entries'
          ? `/api/loading-fees?entries_limit=${PAGE_SIZE}&entries_offset=${entries.length}&payments_limit=1&payments_offset=0`
          : `/api/loading-fees?entries_limit=1&entries_offset=0&payments_limit=${PAGE_SIZE}&payments_offset=${payments.length}`;
      const res = await apiRequest<LoadingFeesData>(url);
      if (res.success && res.data) {
        if (res.data.summary) setSummary(res.data.summary);
        if (kind === 'entries') {
          const rows = Array.isArray(res.data.fee_entries) ? res.data.fee_entries : [];
          const merged = [...entries, ...rows.filter((r) => !entries.some((x) => x.id === r.id))];
          setEntries(merged);
          applyTotals(res.data, merged.length, payments.length, rows.length, 0, true, false);
          if (rows.length === 0 || merged.length === entries.length) setEntriesHasMore(false);
        } else {
          const rows = Array.isArray(res.data.payments) ? res.data.payments : [];
          const merged = [...payments, ...rows.filter((r) => !payments.some((x) => x.id === r.id))];
          setPayments(merged);
          applyTotals(res.data, entries.length, merged.length, 0, rows.length, false, true);
          if (rows.length === 0 || merged.length === payments.length) setPaymentsHasMore(false);
        }
      } else {
        setLoadMoreError(res.message || 'Could not load more rows. Loaded rows are unchanged.');
      }
    } catch (err: any) {
      setLoadMoreError(err?.message || 'Could not load more rows. Loaded rows are unchanged.');
    } finally {
      setLoadingMore(null);
    }
  };

  const loadMoreFooter = (
    kind: 'entries' | 'payments',
    loaded: number,
    total: number | null,
    hasMore: boolean,
    noun: string
  ) =>
    loaded > 0 ? (
      <div className="flex flex-wrap items-center justify-between gap-2 px-4 py-3 border-t border-stone-100 min-w-0">
        <span className="text-xs text-stone-500">
          Showing <strong className="text-stone-800">{loaded}</strong> of{' '}
          <strong className="text-stone-800">
            {total !== null ? total : hasMore ? `${loaded}+` : loaded}
          </strong>{' '}
          {noun}
        </span>
        {hasMore && (
          <button
            type="button"
            onClick={() => loadMore(kind)}
            disabled={loadingMore !== null}
            className="px-4 py-2 bg-amber-700 hover:bg-amber-800 disabled:opacity-50 text-white rounded-lg text-xs font-bold"
          >
            {loadingMore === kind ? 'Loading...' : 'Load More'}
          </button>
        )}
      </div>
    ) : null;

  useEffect(() => {
    fetchData();
  }, [fetchData]);

  const focusField = (id: string) => {
    window.setTimeout(() => document.getElementById(id)?.focus(), 50);
  };

  const submitPayment = async (e: React.FormEvent) => {
    e.preventDefault();
    setFormError(null);
    setSuccessMessage(null);

    if (!form.mazdoor_name.trim()) {
      setFormError('Enter the mazdoor name.');
      focusField('loading-mazdoor-name');
      return;
    }
    const amount = Number(form.amount);
    if (!amount || amount <= 0) {
      setFormError('Enter an amount greater than zero.');
      focusField('loading-amount');
      return;
    }
    if (amount > summary.balance_payable + 0.005) {
      setFormError(
        `Amount is more than the balance payable (${rs(Math.max(0, summary.balance_payable))}). ` +
          'Collect more loading fee first or pay a smaller amount.'
      );
      focusField('loading-amount');
      return;
    }

    const payload = {
      mazdoor_name: form.mazdoor_name.trim(),
      amount,
      notes: form.notes.trim() || undefined,
      payment_date: todayKarachi(),
    };
    const key = idempotencyKeyFor(payIdempotencyRef, payload, 'loading-fee');

    setIsSaving(true);
    try {
      const res = await apiRequest('/api/loading-fees/payments', {
        method: 'POST',
        headers: { 'Idempotency-Key': key },
        body: JSON.stringify(payload),
      });
      if (res.success) {
        payIdempotencyRef.current = null;
        setForm({ mazdoor_name: '', amount: '', notes: '' });
        setSuccessMessage(res.message || 'Mazdoor payment recorded.');
        await fetchData();
      } else {
        setFormError(res.message || 'Could not record the mazdoor payment. Please try again.');
      }
    } catch (err: any) {
      setFormError(err?.message || 'Could not record the mazdoor payment. Please try again.');
    } finally {
      setIsSaving(false);
    }
  };

  const confirmVoid = async () => {
    if (!voidTarget) return;
    setVoidError(null);
    setIsVoiding(true);
    try {
      const res = await apiRequest(`/api/loading-fees/payments/${voidTarget.id}/void`, {
        method: 'POST',
        body: JSON.stringify({}),
      });
      if (res.success) {
        setVoidTarget(null);
        setSuccessMessage(res.message || 'Mazdoor payment voided.');
        await fetchData();
      } else {
        setVoidError(res.message || 'Could not void this payment. Please try again.');
      }
    } catch (err: any) {
      setVoidError(err?.message || 'Could not void this payment. Please try again.');
    } finally {
      setIsVoiding(false);
    }
  };

  const cards = [
    { label: 'Billed Today', value: summary.billed_today },
    { label: 'Paid to Mazdoor Today', value: summary.paid_today },
    { label: 'Balance Payable', value: summary.balance_payable },
    { label: 'This Month Billed', value: summary.billed_month },
  ];

  return (
    <div className="p-4 sm:p-6 space-y-4 w-full max-w-6xl mx-auto min-w-0 overflow-x-hidden box-border">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div className="min-w-0">
          <h1 className="text-xl font-black text-stone-900 flex items-center gap-2">
            <Truck className="w-6 h-6 text-amber-700 shrink-0" />
            Loading / Unloading
          </h1>
          <p className="text-xs text-stone-500 mt-1">
            Customer pays the loading fee on the bill; the shop holds it for the mazdoor and pays
            it out from the drawer. This money is not shop income.
          </p>
        </div>
        <button
          type="button"
          onClick={fetchData}
          className="shrink-0 whitespace-nowrap inline-flex items-center gap-1.5 px-3 py-2 bg-white border border-stone-300 rounded-lg text-xs font-bold hover:bg-stone-50"
        >
          <RefreshCw className="w-3.5 h-3.5" /> Refresh
        </button>
      </div>

      {pageError && (
        <div role="alert" className="p-3.5 rounded-lg bg-red-50 border border-red-200 text-red-800 text-xs font-semibold flex items-start gap-2">
          <AlertCircle className="w-4 h-4 shrink-0 mt-0.5" />
          <span>{pageError}</span>
        </div>
      )}
      {successMessage && (
        <div role="status" className="p-3.5 rounded-lg bg-emerald-50 border border-emerald-200 text-emerald-800 text-xs font-semibold">
          {successMessage}
        </div>
      )}

      <div className="grid grid-cols-2 lg:grid-cols-4 gap-3 min-w-0">
        {cards.map((card) => (
          <div key={card.label} className="bg-white rounded-xl border border-stone-200 shadow-xs p-4 min-w-0">
            <p className="text-[11px] font-bold text-stone-500 uppercase tracking-wide">{card.label}</p>
            <p className={`text-lg sm:text-xl font-black mt-1 truncate ${card.label === 'Balance Payable' && card.value > 0 ? 'text-amber-700' : 'text-stone-900'}`}>
              {rs(card.value)}
            </p>
          </div>
        ))}
      </div>
      <p className="text-[11px] text-stone-500">
        Total billed up to today {rs(summary.billed_total)} · Total paid to mazdoor {rs(summary.paid_total)} ·
        This month paid {rs(summary.paid_month)}
        {Number(summary.future_billed_excluded || 0) > 0
          ? ` · Future-dated bills' loading fee ${rs(Number(summary.future_billed_excluded))} is not payable yet and is excluded above`
          : ''}
      </p>

      {/* Pay mazdoor */}
      <div className="bg-white rounded-xl border border-stone-200 shadow-xs overflow-hidden">
        <div className="p-4 bg-[#ead9bd] border-b border-amber-300/70 border-l-4 border-l-amber-700 text-stone-900">
          <h2 className="font-bold text-sm flex items-center gap-2">
            <HandCoins className="w-4 h-4" /> Pay Mazdoor
          </h2>
          <p className="text-[11px] text-stone-600">
            Cash comes out of your open drawer shift today. You cannot pay more than the balance
            payable ({rs(Math.max(0, summary.balance_payable))}).
          </p>
        </div>
        <form onSubmit={submitPayment} className="p-4 space-y-3">
          {formError && (
            <div role="alert" className="p-3 rounded-lg bg-red-50 border border-red-200 text-red-800 text-xs font-semibold flex items-start gap-2">
              <AlertCircle className="w-4 h-4 shrink-0 mt-0.5" />
              <span>{formError}</span>
            </div>
          )}
          <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
            <div>
              <label htmlFor="loading-mazdoor-name" className="block text-xs font-bold text-stone-700 mb-1">
                Mazdoor Name <span className="text-rose-600">*</span>
              </label>
              <input
                id="loading-mazdoor-name"
                type="text"
                value={form.mazdoor_name}
                onChange={(e) => setForm({ ...form, mazdoor_name: e.target.value })}
                placeholder="e.g. Ahmad"
                className="w-full min-w-0 box-border px-3 py-2 bg-white border border-stone-300 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-amber-600/30"
              />
            </div>
            <div>
              <label htmlFor="loading-amount" className="block text-xs font-bold text-stone-700 mb-1">
                Amount (Rs.) <span className="text-rose-600">*</span>
              </label>
              <input
                id="loading-amount"
                type="number"
                inputMode="decimal"
                min="0"
                step="any"
                value={form.amount}
                onChange={(e) => setForm({ ...form, amount: e.target.value })}
                placeholder="0"
                className="w-full min-w-0 box-border px-3 py-2 bg-white border border-stone-300 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-amber-600/30"
              />
            </div>
            <div>
              <label htmlFor="loading-notes" className="block text-xs font-bold text-stone-700 mb-1">
                Note (optional)
              </label>
              <input
                id="loading-notes"
                type="text"
                value={form.notes}
                onChange={(e) => setForm({ ...form, notes: e.target.value })}
                placeholder="e.g. Cement loading"
                className="w-full min-w-0 box-border px-3 py-2 bg-white border border-stone-300 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-amber-600/30"
              />
            </div>
          </div>
          <button
            type="submit"
            disabled={isSaving}
            className="w-full sm:w-auto px-5 py-2.5 bg-amber-700 hover:bg-amber-800 disabled:opacity-50 text-white rounded-lg text-sm font-bold"
          >
            {isSaving ? 'Saving...' : 'Pay Mazdoor'}
          </button>
        </form>
      </div>

      {/* Fee entries from bills */}
      <div className="bg-white rounded-xl border border-stone-200 shadow-xs overflow-hidden">
        <div className="p-4 bg-[#ead9bd] border-b border-amber-300/70 border-l-4 border-l-amber-700 text-stone-900">
          <h2 className="font-bold text-sm">Loading Fee Billed on Bills</h2>
          <p className="text-[11px] text-stone-600">Recent bills with a loading fee (billed basis: counts even if the customer has not paid yet).</p>
        </div>
        {isLoading ? (
          <div className="py-10 text-center text-stone-400 text-xs">Loading...</div>
        ) : entries.length === 0 ? (
          <div className="py-10 text-center text-stone-400 text-xs px-4">
            No loading fee billed yet. When a bill includes a loading fee, it will appear here.
          </div>
        ) : (
          <div className="overflow-x-auto max-w-full">
            <table className="w-full text-xs min-w-[560px]">
              <thead>
                <tr className="text-left text-stone-500 border-b border-stone-200">
                  <th className="py-2.5 px-4 font-bold">Invoice</th>
                  <th className="py-2.5 px-4 font-bold">Customer</th>
                  <th className="py-2.5 px-4 font-bold">Date</th>
                  <th className="py-2.5 px-4 font-bold text-right">Loading Fee</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-stone-100">
                {entries.map((entry) => (
                  <tr key={entry.id}>
                    <td className="py-2.5 px-4 font-bold text-stone-900 whitespace-nowrap">{entry.invoice_number}</td>
                    <td className="py-2.5 px-4 text-stone-600">{entry.customer_name || '-'}</td>
                    <td className="py-2.5 px-4 text-stone-600 whitespace-nowrap">
                      {String(entry.sale_date).slice(0, 10)}
                    </td>
                    <td className="py-2.5 px-4 text-right font-bold text-stone-900 whitespace-nowrap">
                      {rs(entry.loading_fee)}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
        {!isLoading && loadMoreFooter('entries', entries.length, entriesTotal, entriesHasMore, 'billed fee entries')}
      </div>

      {loadMoreError && (
        <div role="alert" className="p-3.5 rounded-lg bg-red-50 border border-red-200 text-red-800 text-xs font-semibold flex items-start gap-2">
          <AlertCircle className="w-4 h-4 shrink-0 mt-0.5" />
          <span>{loadMoreError}</span>
        </div>
      )}

      {/* Mazdoor payments */}
      <div className="bg-white rounded-xl border border-stone-200 shadow-xs overflow-hidden">
        <div className="p-4 bg-[#ead9bd] border-b border-amber-300/70 border-l-4 border-l-amber-700 text-stone-900">
          <h2 className="font-bold text-sm">Payments to Mazdoor</h2>
          <p className="text-[11px] text-stone-600">Cash paid out of the drawer to the mazdoor.</p>
        </div>
        {isLoading ? (
          <div className="py-10 text-center text-stone-400 text-xs">Loading...</div>
        ) : payments.length === 0 ? (
          <div className="py-10 text-center text-stone-400 text-xs px-4">
            No mazdoor payment yet. Use Pay Mazdoor above when you hand over the cash.
          </div>
        ) : (
          <div className="divide-y divide-stone-100">
            {payments.map((payment) => (
              <div
                key={payment.id}
                className={`p-3 sm:p-4 flex flex-wrap items-start justify-between gap-2 ${payment.status === 'VOID' ? 'opacity-50' : ''}`}
              >
                <div className="min-w-0">
                  <p className="text-sm font-black text-stone-900">
                    {payment.mazdoor_name}
                    <span className="ml-2 text-xs font-bold text-stone-500">{payment.payment_date}</span>
                    {payment.status === 'VOID' && (
                      <span className="ml-2 px-2 py-0.5 rounded text-[11px] font-bold bg-stone-200 text-stone-600">VOID</span>
                    )}
                  </p>
                  <p className="text-[11px] text-stone-500">
                    {payment.paid_by_name ? `Paid by ${payment.paid_by_name}` : ''}
                    {payment.notes ? ` · ${payment.notes}` : ''}
                  </p>
                </div>
                <div className="flex items-center gap-2 shrink-0">
                  <span className="text-sm font-black text-stone-900">{rs(payment.amount)}</span>
                  {isAdmin && payment.status === 'ACTIVE' && (
                    <button
                      type="button"
                      onClick={() => { setVoidTarget(payment); setVoidError(null); }}
                      className="whitespace-nowrap inline-flex items-center gap-1 px-2.5 py-1.5 border border-rose-300 text-rose-700 hover:bg-rose-50 rounded-lg text-[11px] font-bold"
                    >
                      <Ban className="w-3.5 h-3.5" /> Void
                    </button>
                  )}
                </div>
              </div>
            ))}
          </div>
        )}
        {!isLoading && loadMoreFooter('payments', payments.length, paymentsTotal, paymentsHasMore, 'mazdoor payments')}
      </div>

      {/* Void confirm */}
      {voidTarget && (
        <div className="fixed inset-0 z-50 flex items-end sm:items-center justify-center bg-black/50 p-3">
          <div className="bg-white rounded-xl shadow-xl w-full max-w-md p-5 space-y-3">
            <div className="flex items-start justify-between gap-3">
              <h3 className="font-black text-stone-900 text-sm">Void mazdoor payment?</h3>
              <button
                type="button"
                aria-label="Close"
                onClick={() => setVoidTarget(null)}
                className="shrink-0 p-1 text-stone-500 hover:text-stone-900"
              >
                <X className="w-4 h-4" />
              </button>
            </div>
            <p className="text-xs text-stone-600">
              {rs(voidTarget.amount)} paid to {voidTarget.mazdoor_name} on {voidTarget.payment_date}{' '}
              will be reversed: drawer cash and balance payable go back up. Only possible while
              that drawer shift is still open.
            </p>
            {voidError && (
              <div role="alert" className="p-3 rounded-lg bg-red-50 border border-red-200 text-red-800 text-xs font-semibold flex items-start gap-2">
                <AlertCircle className="w-4 h-4 shrink-0 mt-0.5" />
                <span>{voidError}</span>
              </div>
            )}
            <div className="flex gap-2">
              <button
                type="button"
                onClick={() => setVoidTarget(null)}
                className="flex-1 px-4 py-2.5 border border-stone-300 rounded-lg text-sm font-bold hover:bg-stone-50"
              >
                Cancel
              </button>
              <button
                type="button"
                onClick={confirmVoid}
                disabled={isVoiding}
                className="flex-1 px-4 py-2.5 bg-rose-700 hover:bg-rose-800 disabled:opacity-50 text-white rounded-lg text-sm font-bold"
              >
                {isVoiding ? 'Voiding...' : 'Void Payment'}
              </button>
            </div>
          </div>
        </div>
      )}
    </div>
  );
};
