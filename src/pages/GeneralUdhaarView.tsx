import React, { useState, useEffect, useRef, useCallback } from 'react';
import {
  HandCoins,
  RefreshCw,
  AlertCircle,
  Ban,
  X,
  CheckCircle2,
} from 'lucide-react';
import { apiRequest } from '../services/api';
import { idempotencyKeyFor, IdempotencyRef } from '../utils/idempotency';
import { karachiToday } from '../utils/format';

// General Udhaar: general cash loans to relatives / acquaintances.
// Not goods khata, not a sale, not an expense — money given from
// the drawer that must come back. ADMIN only.

interface Summary {
  total_given: number;
  total_repaid: number;
  balance_receivable: number;
  given_today: number;
  repaid_today: number;
}

interface Loan {
  id: number;
  borrower_name: string;
  mobile?: string | null;
  amount: number;
  repaid_amount: number;
  balance: number;
  loan_date: string;
  note?: string | null;
  status: 'ACTIVE' | 'CLEARED' | 'VOID';
  branch_name?: string | null;
  created_by_name?: string | null;
}

interface Repayment {
  id: number;
  loan_id: number;
  borrower_name?: string | null;
  amount: number;
  repay_date: string;
  note?: string | null;
  status: 'ACTIVE' | 'VOID';
  received_by_name?: string | null;
}

const rs = (n: number) => `Rs. ${Number(n || 0).toLocaleString()}`;
// R-11: shop date is Asia/Karachi, not the device timezone.
const todayKarachi = karachiToday;

export const GeneralUdhaarView: React.FC = () => {
  const [summary, setSummary] = useState<Summary>({
    total_given: 0,
    total_repaid: 0,
    balance_receivable: 0,
    given_today: 0,
    repaid_today: 0,
  });
  const [loans, setLoans] = useState<Loan[]>([]);
  const [repayments, setRepayments] = useState<Repayment[]>([]);
  // M-09 pagination: each list pages separately against its server
  // total; fetchData (refresh / after a mutation) resets both to the
  // first page.
  const PAGE_SIZE = 50;
  const [loansTotal, setLoansTotal] = useState<number | null>(null);
  const [repaymentsTotal, setRepaymentsTotal] = useState<number | null>(null);
  const [loansHasMore, setLoansHasMore] = useState(false);
  const [repaymentsHasMore, setRepaymentsHasMore] = useState(false);
  const [loadingMore, setLoadingMore] = useState<'loans' | 'repayments' | null>(null);
  const [loadMoreError, setLoadMoreError] = useState<string | null>(null);
  const [isLoading, setIsLoading] = useState(true);
  const [pageError, setPageError] = useState<string | null>(null);
  const [successMessage, setSuccessMessage] = useState<string | null>(null);

  const [form, setForm] = useState({ borrower_name: '', mobile: '', amount: '', note: '' });
  const [formError, setFormError] = useState<string | null>(null);
  const [isSaving, setIsSaving] = useState(false);
  const loanIdempotencyRef = useRef<IdempotencyRef>(null);

  const [repayTarget, setRepayTarget] = useState<Loan | null>(null);
  const [repayForm, setRepayForm] = useState({ amount: '', note: '' });
  const [repayError, setRepayError] = useState<string | null>(null);
  const [isRepaying, setIsRepaying] = useState(false);
  const repayIdempotencyRef = useRef<IdempotencyRef>(null);

  const [voidLoanTarget, setVoidLoanTarget] = useState<Loan | null>(null);
  const [voidRepayTarget, setVoidRepayTarget] = useState<Repayment | null>(null);
  const [voidError, setVoidError] = useState<string | null>(null);
  const [isVoiding, setIsVoiding] = useState(false);

  type UdhaarData = {
    summary: Summary;
    loans: Loan[];
    repayments: Repayment[];
    loans_total?: number;
    repayments_total?: number;
  };

  const applyTotals = (
    data: UdhaarData,
    loansLoaded: number,
    repaymentsLoaded: number,
    loansPageRows: number,
    repaymentsPageRows: number,
    // On a single-list Load More the other list's hasMore is left as-is
    // when the server sent no total for it (its page here is limit=1).
    updateLoans = true,
    updateRepayments = true
  ) => {
    const lTotal =
      data.loans_total !== undefined && data.loans_total !== null
        ? Number(data.loans_total)
        : loansPageRows >= PAGE_SIZE
          ? null
          : loansLoaded;
    const rTotal =
      data.repayments_total !== undefined && data.repayments_total !== null
        ? Number(data.repayments_total)
        : repaymentsPageRows >= PAGE_SIZE
          ? null
          : repaymentsLoaded;
    if (updateLoans || data.loans_total !== undefined) {
      setLoansTotal(lTotal);
      setLoansHasMore(lTotal !== null ? loansLoaded < lTotal : loansPageRows >= PAGE_SIZE);
    }
    if (updateRepayments || data.repayments_total !== undefined) {
      setRepaymentsTotal(rTotal);
      setRepaymentsHasMore(rTotal !== null ? repaymentsLoaded < rTotal : repaymentsPageRows >= PAGE_SIZE);
    }
  };

  const fetchData = useCallback(async () => {
    setIsLoading(true);
    try {
      const res = await apiRequest<UdhaarData>(
        `/api/general-udhaar?loans_limit=${PAGE_SIZE}&loans_offset=0&repayments_limit=${PAGE_SIZE}&repayments_offset=0`
      );
      if (res.success && res.data) {
        if (res.data.summary) setSummary(res.data.summary);
        const nextLoans = Array.isArray(res.data.loans) ? res.data.loans : [];
        const nextRepayments = Array.isArray(res.data.repayments) ? res.data.repayments : [];
        setLoans(nextLoans);
        setRepayments(nextRepayments);
        applyTotals(res.data, nextLoans.length, nextRepayments.length, nextLoans.length, nextRepayments.length);
        setLoadMoreError(null);
        setPageError(null);
      } else {
        setPageError(res.message || 'Could not load general udhaar. Please try again.');
      }
    } catch (err: any) {
      setPageError(err?.message || 'Could not load general udhaar. Please try again.');
    } finally {
      setIsLoading(false);
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  // Load the next page of ONE list. The other list is requested with
  // limit=1 (totals/summary stay current) and its rows are ignored, so
  // already-loaded pages of that list are not disturbed.
  const loadMore = async (kind: 'loans' | 'repayments') => {
    if (loadingMore) return;
    setLoadingMore(kind);
    setLoadMoreError(null);
    try {
      const url =
        kind === 'loans'
          ? `/api/general-udhaar?loans_limit=${PAGE_SIZE}&loans_offset=${loans.length}&repayments_limit=1&repayments_offset=0`
          : `/api/general-udhaar?loans_limit=1&loans_offset=0&repayments_limit=${PAGE_SIZE}&repayments_offset=${repayments.length}`;
      const res = await apiRequest<UdhaarData>(url);
      if (res.success && res.data) {
        if (res.data.summary) setSummary(res.data.summary);
        if (kind === 'loans') {
          const rows = Array.isArray(res.data.loans) ? res.data.loans : [];
          const merged = [...loans, ...rows.filter((r) => !loans.some((x) => x.id === r.id))];
          setLoans(merged);
          applyTotals(res.data, merged.length, repayments.length, rows.length, 0, true, false);
          if (rows.length === 0 || merged.length === loans.length) setLoansHasMore(false);
        } else {
          const rows = Array.isArray(res.data.repayments) ? res.data.repayments : [];
          const merged = [...repayments, ...rows.filter((r) => !repayments.some((x) => x.id === r.id))];
          setRepayments(merged);
          applyTotals(res.data, loans.length, merged.length, 0, rows.length, false, true);
          if (rows.length === 0 || merged.length === repayments.length) setRepaymentsHasMore(false);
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
    kind: 'loans' | 'repayments',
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

  const submitLoan = async (e: React.FormEvent) => {
    e.preventDefault();
    setFormError(null);
    setSuccessMessage(null);

    if (!form.borrower_name.trim()) {
      setFormError('Enter the name of the person taking udhaar.');
      focusField('udhaar-borrower-name');
      return;
    }
    const mobile = form.mobile.trim();
    if (mobile && !/^(\+92|0)3\d{9}$/.test(mobile.replace(/[\s-]/g, ''))) {
      setFormError('Enter a valid mobile number, e.g. 03001234567, or leave it empty.');
      focusField('udhaar-mobile');
      return;
    }
    const amount = Number(form.amount);
    if (!amount || amount <= 0) {
      setFormError('Enter an amount greater than zero.');
      focusField('udhaar-amount');
      return;
    }

    const payload = {
      borrower_name: form.borrower_name.trim(),
      mobile: mobile || undefined,
      amount,
      note: form.note.trim() || undefined,
      loan_date: todayKarachi(),
    };
    const key = idempotencyKeyFor(loanIdempotencyRef, payload, 'general-udhaar');

    setIsSaving(true);
    try {
      const res = await apiRequest('/api/general-udhaar/loans', {
        method: 'POST',
        headers: { 'Idempotency-Key': key },
        body: JSON.stringify(payload),
      });
      if (res.success) {
        loanIdempotencyRef.current = null;
        setForm({ borrower_name: '', mobile: '', amount: '', note: '' });
        setSuccessMessage(res.message || 'Udhaar recorded.');
        await fetchData();
      } else {
        setFormError(res.message || 'Could not record the udhaar. Please try again.');
      }
    } catch (err: any) {
      setFormError(err?.message || 'Could not record the udhaar. Please try again.');
    } finally {
      setIsSaving(false);
    }
  };

  const openRepay = (loan: Loan) => {
    setRepayTarget(loan);
    setRepayForm({ amount: String(loan.balance || ''), note: '' });
    setRepayError(null);
    repayIdempotencyRef.current = null;
    focusField('udhaar-repay-amount');
  };

  const submitRepayment = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!repayTarget) return;
    setRepayError(null);
    setSuccessMessage(null);

    const amount = Number(repayForm.amount);
    if (!amount || amount <= 0) {
      setRepayError('Enter an amount greater than zero.');
      focusField('udhaar-repay-amount');
      return;
    }
    if (amount > repayTarget.balance + 0.005) {
      setRepayError(`Amount is more than the remaining balance (${rs(repayTarget.balance)}).`);
      focusField('udhaar-repay-amount');
      return;
    }

    const payload = {
      amount,
      note: repayForm.note.trim() || undefined,
      repay_date: todayKarachi(),
    };
    const key = idempotencyKeyFor(
      repayIdempotencyRef,
      { loan_id: repayTarget.id, ...payload },
      'general-udhaar-repay'
    );

    setIsRepaying(true);
    try {
      const res = await apiRequest(`/api/general-udhaar/loans/${repayTarget.id}/repayments`, {
        method: 'POST',
        headers: { 'Idempotency-Key': key },
        body: JSON.stringify(payload),
      });
      if (res.success) {
        repayIdempotencyRef.current = null;
        setRepayTarget(null);
        setSuccessMessage(res.message || 'Repayment recorded.');
        await fetchData();
      } else {
        setRepayError(res.message || 'Could not record the repayment. Please try again.');
      }
    } catch (err: any) {
      setRepayError(err?.message || 'Could not record the repayment. Please try again.');
    } finally {
      setIsRepaying(false);
    }
  };

  const confirmVoid = async () => {
    const url = voidLoanTarget
      ? `/api/general-udhaar/loans/${voidLoanTarget.id}/void`
      : voidRepayTarget
        ? `/api/general-udhaar/repayments/${voidRepayTarget.id}/void`
        : null;
    if (!url) return;
    setVoidError(null);
    setIsVoiding(true);
    try {
      const res = await apiRequest(url, {
        method: 'POST',
        body: JSON.stringify({}),
      });
      if (res.success) {
        setVoidLoanTarget(null);
        setVoidRepayTarget(null);
        setSuccessMessage(res.message || 'Entry voided.');
        await fetchData();
      } else {
        setVoidError(res.message || 'Could not void this entry. Please try again.');
      }
    } catch (err: any) {
      setVoidError(err?.message || 'Could not void this entry. Please try again.');
    } finally {
      setIsVoiding(false);
    }
  };

  const cards = [
    { label: 'Balance Receivable', value: summary.balance_receivable },
    { label: 'Total Given', value: summary.total_given },
    { label: 'Total Repaid', value: summary.total_repaid },
    { label: 'Given Today', value: summary.given_today },
  ];

  const statusBadge = (loan: Loan) => {
    if (loan.status === 'CLEARED') {
      return (
        <span className="ml-2 px-2 py-0.5 rounded text-[11px] font-bold bg-emerald-100 text-emerald-700 inline-flex items-center gap-1">
          <CheckCircle2 className="w-3 h-3" /> CLEARED
        </span>
      );
    }
    if (loan.status === 'VOID') {
      return (
        <span className="ml-2 px-2 py-0.5 rounded text-[11px] font-bold bg-stone-200 text-stone-600">VOID</span>
      );
    }
    return (
      <span className="ml-2 px-2 py-0.5 rounded text-[11px] font-bold bg-amber-100 text-amber-800">ACTIVE</span>
    );
  };

  return (
    <div className="p-4 sm:p-6 space-y-4 w-full max-w-6xl mx-auto min-w-0 overflow-x-hidden box-border">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div className="min-w-0">
          <h1 className="text-xl font-black text-stone-900 flex items-center gap-2">
            <HandCoins className="w-6 h-6 text-amber-700 shrink-0" />
            General Udhaar
          </h1>
          <p className="text-xs text-stone-500 mt-1">
            General cash loans to relatives and acquaintances. Cash goes out of your open drawer
            shift and comes back on repayment. This is not a sale or expense. Admin only.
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
            <p className={`text-lg sm:text-xl font-black mt-1 truncate ${card.label === 'Balance Receivable' && card.value > 0 ? 'text-amber-700' : 'text-stone-900'}`}>
              {rs(card.value)}
            </p>
          </div>
        ))}
      </div>
      <p className="text-[11px] text-stone-500">
        Repaid today {rs(summary.repaid_today)} · Balance receivable is the udhaar still to come back.
      </p>

      {/* Give udhaar */}
      <div className="bg-white rounded-xl border border-stone-200 shadow-xs overflow-hidden">
        <div className="p-4 bg-[#ead9bd] border-b border-amber-300/70 border-l-4 border-l-amber-700 text-stone-900">
          <h2 className="font-bold text-sm flex items-center gap-2">
            <HandCoins className="w-4 h-4" /> Give Udhaar
          </h2>
          <p className="text-[11px] text-stone-600">
            Cash comes out of your open drawer shift today.
          </p>
        </div>
        <form onSubmit={submitLoan} className="p-4 space-y-3">
          {formError && (
            <div role="alert" className="p-3 rounded-lg bg-red-50 border border-red-200 text-red-800 text-xs font-semibold flex items-start gap-2">
              <AlertCircle className="w-4 h-4 shrink-0 mt-0.5" />
              <span>{formError}</span>
            </div>
          )}
          <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
            <div>
              <label htmlFor="udhaar-borrower-name" className="block text-xs font-bold text-stone-700 mb-1">
                Name <span className="text-rose-600">*</span>
              </label>
              <input
                id="udhaar-borrower-name"
                type="text"
                value={form.borrower_name}
                onChange={(e) => setForm({ ...form, borrower_name: e.target.value })}
                placeholder="e.g. Ahmad (cousin)"
                className="w-full min-w-0 box-border px-3 py-2 bg-white border border-stone-300 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-amber-600/30"
              />
            </div>
            <div>
              <label htmlFor="udhaar-mobile" className="block text-xs font-bold text-stone-700 mb-1">
                Mobile (optional)
              </label>
              <input
                id="udhaar-mobile"
                type="tel"
                inputMode="tel"
                value={form.mobile}
                onChange={(e) => setForm({ ...form, mobile: e.target.value })}
                placeholder="03001234567"
                className="w-full min-w-0 box-border px-3 py-2 bg-white border border-stone-300 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-amber-600/30"
              />
            </div>
            <div>
              <label htmlFor="udhaar-amount" className="block text-xs font-bold text-stone-700 mb-1">
                Amount (Rs.) <span className="text-rose-600">*</span>
              </label>
              <input
                id="udhaar-amount"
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
              <label htmlFor="udhaar-note" className="block text-xs font-bold text-stone-700 mb-1">
                Note (optional)
              </label>
              <input
                id="udhaar-note"
                type="text"
                value={form.note}
                onChange={(e) => setForm({ ...form, note: e.target.value })}
                placeholder="e.g. For home need"
                className="w-full min-w-0 box-border px-3 py-2 bg-white border border-stone-300 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-amber-600/30"
              />
            </div>
          </div>
          <button
            type="submit"
            disabled={isSaving}
            className="w-full sm:w-auto px-5 py-2.5 bg-amber-700 hover:bg-amber-800 disabled:opacity-50 text-white rounded-lg text-sm font-bold"
          >
            {isSaving ? 'Saving...' : 'Give Udhaar'}
          </button>
        </form>
      </div>

      {/* Loans list */}
      <div className="bg-white rounded-xl border border-stone-200 shadow-xs overflow-hidden">
        <div className="p-4 bg-[#ead9bd] border-b border-amber-300/70 border-l-4 border-l-amber-700 text-stone-900">
          <h2 className="font-bold text-sm">Udhaar Given</h2>
          <p className="text-[11px] text-stone-600">
            Active udhaar first. Record repayment when money comes back, full or partial.
          </p>
        </div>
        {isLoading ? (
          <div className="py-10 text-center text-stone-400 text-xs">Loading...</div>
        ) : loans.length === 0 ? (
          <div className="py-10 text-center text-stone-400 text-xs px-4">
            No udhaar given yet. Use Give Udhaar above when you hand over cash.
          </div>
        ) : (
          <div className="divide-y divide-stone-100">
            {loans.map((loan) => (
              <div
                key={loan.id}
                className={`p-3 sm:p-4 flex flex-wrap items-start justify-between gap-2 ${loan.status === 'VOID' ? 'opacity-50' : ''}`}
              >
                <div className="min-w-0">
                  <p className="text-sm font-black text-stone-900 break-words">
                    {loan.borrower_name}
                    {statusBadge(loan)}
                    <span className="ml-2 text-xs font-bold text-stone-500">{loan.loan_date}</span>
                  </p>
                  <p className="text-[11px] text-stone-500 break-words">
                    Given {rs(loan.amount)} · Repaid {rs(loan.repaid_amount)}
                    {loan.mobile ? ` · ${loan.mobile}` : ''}
                    {loan.note ? ` · ${loan.note}` : ''}
                  </p>
                </div>
                <div className="flex flex-wrap items-center gap-2 shrink-0">
                  <span className={`text-sm font-black ${loan.balance > 0 ? 'text-amber-700' : 'text-stone-900'}`}>
                    {loan.status === 'VOID' ? rs(loan.amount) : `Baqi ${rs(loan.balance)}`}
                  </span>
                  {loan.status === 'ACTIVE' && loan.balance > 0 && (
                    <button
                      type="button"
                      onClick={() => openRepay(loan)}
                      className="whitespace-nowrap px-3 py-1.5 bg-emerald-700 hover:bg-emerald-800 text-white rounded-lg text-[11px] font-bold"
                    >
                      Repayment
                    </button>
                  )}
                  {loan.status !== 'VOID' && loan.repaid_amount <= 0 && (
                    <button
                      type="button"
                      onClick={() => { setVoidLoanTarget(loan); setVoidError(null); }}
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
        {!isLoading && loadMoreFooter('loans', loans.length, loansTotal, loansHasMore, 'udhaar entries')}
      </div>

      {loadMoreError && (
        <div role="alert" className="p-3.5 rounded-lg bg-red-50 border border-red-200 text-red-800 text-xs font-semibold flex items-start gap-2">
          <AlertCircle className="w-4 h-4 shrink-0 mt-0.5" />
          <span>{loadMoreError}</span>
        </div>
      )}

      {/* Repayments list */}
      <div className="bg-white rounded-xl border border-stone-200 shadow-xs overflow-hidden">
        <div className="p-4 bg-[#ead9bd] border-b border-amber-300/70 border-l-4 border-l-amber-700 text-stone-900">
          <h2 className="font-bold text-sm">Repayments Received</h2>
          <p className="text-[11px] text-stone-600">Cash received back into the drawer.</p>
        </div>
        {isLoading ? (
          <div className="py-10 text-center text-stone-400 text-xs">Loading...</div>
        ) : repayments.length === 0 ? (
          <div className="py-10 text-center text-stone-400 text-xs px-4">
            No repayment received yet.
          </div>
        ) : (
          <div className="divide-y divide-stone-100">
            {repayments.map((repayment) => (
              <div
                key={repayment.id}
                className={`p-3 sm:p-4 flex flex-wrap items-start justify-between gap-2 ${repayment.status === 'VOID' ? 'opacity-50' : ''}`}
              >
                <div className="min-w-0">
                  <p className="text-sm font-black text-stone-900 break-words">
                    {repayment.borrower_name || `Loan #${repayment.loan_id}`}
                    <span className="ml-2 text-xs font-bold text-stone-500">{repayment.repay_date}</span>
                    {repayment.status === 'VOID' && (
                      <span className="ml-2 px-2 py-0.5 rounded text-[11px] font-bold bg-stone-200 text-stone-600">VOID</span>
                    )}
                  </p>
                  <p className="text-[11px] text-stone-500 break-words">
                    {repayment.received_by_name ? `Received by ${repayment.received_by_name}` : ''}
                    {repayment.note ? ` · ${repayment.note}` : ''}
                  </p>
                </div>
                <div className="flex items-center gap-2 shrink-0">
                  <span className="text-sm font-black text-emerald-700">{rs(repayment.amount)}</span>
                  {repayment.status === 'ACTIVE' && (
                    <button
                      type="button"
                      onClick={() => { setVoidRepayTarget(repayment); setVoidError(null); }}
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
        {!isLoading && loadMoreFooter('repayments', repayments.length, repaymentsTotal, repaymentsHasMore, 'repayments')}
      </div>

      {/* Repayment modal */}
      {repayTarget && (
        <div className="fixed inset-0 z-50 flex items-end sm:items-center justify-center bg-black/50 p-3">
          <div className="bg-white rounded-xl shadow-xl w-full max-w-md p-5 space-y-3 max-h-[92dvh] overflow-y-auto">
            <div className="flex items-start justify-between gap-3">
              <h3 className="font-black text-stone-900 text-sm">
                Repayment from {repayTarget.borrower_name}
              </h3>
              <button
                type="button"
                aria-label="Close"
                onClick={() => setRepayTarget(null)}
                className="shrink-0 p-1 text-stone-500 hover:text-stone-900"
              >
                <X className="w-4 h-4" />
              </button>
            </div>
            <p className="text-xs text-stone-600">
              Remaining balance {rs(repayTarget.balance)}. Cash goes into your open drawer shift
              today. Full repayment clears the udhaar.
            </p>
            <form onSubmit={submitRepayment} className="space-y-3">
              {repayError && (
                <div role="alert" className="p-3 rounded-lg bg-red-50 border border-red-200 text-red-800 text-xs font-semibold flex items-start gap-2">
                  <AlertCircle className="w-4 h-4 shrink-0 mt-0.5" />
                  <span>{repayError}</span>
                </div>
              )}
              <div>
                <label htmlFor="udhaar-repay-amount" className="block text-xs font-bold text-stone-700 mb-1">
                  Amount (Rs.) <span className="text-rose-600">*</span>
                </label>
                <input
                  id="udhaar-repay-amount"
                  type="number"
                  inputMode="decimal"
                  min="0"
                  step="any"
                  value={repayForm.amount}
                  onChange={(e) => setRepayForm({ ...repayForm, amount: e.target.value })}
                  placeholder="0"
                  className="w-full min-w-0 box-border px-3 py-2 bg-white border border-stone-300 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-amber-600/30"
                />
              </div>
              <div>
                <label htmlFor="udhaar-repay-note" className="block text-xs font-bold text-stone-700 mb-1">
                  Note (optional)
                </label>
                <input
                  id="udhaar-repay-note"
                  type="text"
                  value={repayForm.note}
                  onChange={(e) => setRepayForm({ ...repayForm, note: e.target.value })}
                  placeholder="e.g. Half returned"
                  className="w-full min-w-0 box-border px-3 py-2 bg-white border border-stone-300 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-amber-600/30"
                />
              </div>
              <div className="flex gap-2">
                <button
                  type="button"
                  onClick={() => setRepayTarget(null)}
                  className="flex-1 px-4 py-2.5 border border-stone-300 rounded-lg text-sm font-bold hover:bg-stone-50"
                >
                  Cancel
                </button>
                <button
                  type="submit"
                  disabled={isRepaying}
                  className="flex-1 px-4 py-2.5 bg-emerald-700 hover:bg-emerald-800 disabled:opacity-50 text-white rounded-lg text-sm font-bold"
                >
                  {isRepaying ? 'Saving...' : 'Record Repayment'}
                </button>
              </div>
            </form>
          </div>
        </div>
      )}

      {/* Void confirm */}
      {(voidLoanTarget || voidRepayTarget) && (
        <div className="fixed inset-0 z-50 flex items-end sm:items-center justify-center bg-black/50 p-3">
          <div className="bg-white rounded-xl shadow-xl w-full max-w-md p-5 space-y-3">
            <div className="flex items-start justify-between gap-3">
              <h3 className="font-black text-stone-900 text-sm">
                {voidLoanTarget ? 'Void this udhaar?' : 'Void this repayment?'}
              </h3>
              <button
                type="button"
                aria-label="Close"
                onClick={() => { setVoidLoanTarget(null); setVoidRepayTarget(null); }}
                className="shrink-0 p-1 text-stone-500 hover:text-stone-900"
              >
                <X className="w-4 h-4" />
              </button>
            </div>
            <p className="text-xs text-stone-600">
              {voidLoanTarget
                ? `${rs(voidLoanTarget.amount)} given to ${voidLoanTarget.borrower_name} on ${voidLoanTarget.loan_date} will be reversed and drawer cash restored. Only possible while that drawer shift is still open.`
                : `${rs(voidRepayTarget!.amount)} repayment from ${voidRepayTarget!.borrower_name || 'borrower'} on ${voidRepayTarget!.repay_date} will be reversed; the udhaar balance goes back up. Only possible while that drawer shift is still open.`}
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
                onClick={() => { setVoidLoanTarget(null); setVoidRepayTarget(null); }}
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
                {isVoiding ? 'Voiding...' : 'Void Entry'}
              </button>
            </div>
          </div>
        </div>
      )}
    </div>
  );
};
