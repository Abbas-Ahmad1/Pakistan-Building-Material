import React, { useState, useEffect, useRef, useCallback } from 'react';
import {
  Ticket,
  Plus,
  RefreshCw,
  X,
  AlertCircle,
  HandCoins,
  Ban,
} from 'lucide-react';
import { apiRequest } from '../services/api';
import { useAuth } from '../context/AuthContext';
import { idempotencyKeyFor, IdempotencyRef } from '../utils/idempotency';
import { formatRsTrim as rs, karachiToday } from '../utils/format';
import { ReasonPromptModal } from '../components/common/ReasonPromptModal';

// Paint Card Claims: prize cards from paint cans. The shop pays the
// painter/customer cash from the drawer and claims it back from the
// company/supplier, so every payout is a receivable, not an expense.

interface SupplierOption {
  id: number;
  name: string;
  company: string;
}

interface CardReturn {
  id: number;
  supplier_id: number;
  supplier_company: string;
  supplier_name: string;
  branch_id: number;
  branch_name?: string;
  card_amount: number;
  card_number: string | null;
  paid_to_name: string;
  paid_to_mobile: string;
  return_date: string;
  status: 'ACTIVE' | 'VOID';
  created_by_name?: string;
}

interface ClaimRow {
  supplier_id: number;
  company: string;
  name: string;
  cards_count: number;
  total_paid_out: number;
  claim_received: number;
  claim_outstanding: number;
}

interface Settlement {
  id: number;
  supplier_id: number;
  supplier_company: string;
  amount: number;
  method: string;
  settlement_date: string;
  status?: 'ACTIVE' | 'REVERSED';
  reversal_reason?: string | null;
  note: string | null;
  branch_name?: string;
  created_by_name?: string;
}

// R-11: shop date is Asia/Karachi, not the device timezone.
const todayKarachi = karachiToday;
const currentMonth = () => todayKarachi().slice(0, 7);

export const PaintCardsView: React.FC = () => {
  const { user } = useAuth();
  const isAdmin = user?.role === 'ADMIN';

  const [returns, setReturns] = useState<CardReturn[]>([]);
  const [claims, setClaims] = useState<ClaimRow[]>([]);
  const [settlements, setSettlements] = useState<Settlement[]>([]);
  const [suppliers, setSuppliers] = useState<SupplierOption[]>([]);
  const [summary, setSummary] = useState({
    month: currentMonth(),
    cards_returned: 0,
    paid_out: 0,
    claim_received: 0,
    claim_outstanding: 0,
  });
  const [isLoading, setIsLoading] = useState(true);
  const [pageError, setPageError] = useState<string | null>(null);
  const [successMessage, setSuccessMessage] = useState<string | null>(null);

  // FE-01 pagination/search: server pages + totals, Load More appends.
  const PAGE_SIZE = 50;
  const [returnsTotal, setReturnsTotal] = useState<number | null>(null);
  const [settlementsTotal, setSettlementsTotal] = useState<number | null>(null);
  const [loadingMore, setLoadingMore] = useState<'returns' | 'settlements' | null>(null);
  const [search, setSearch] = useState('');
  const [debouncedSearch, setDebouncedSearch] = useState('');
  useEffect(() => {
    const t = setTimeout(() => setDebouncedSearch(search.trim()), 300);
    return () => clearTimeout(t);
  }, [search]);

  // Filters
  const [filterSupplier, setFilterSupplier] = useState('all');
  const [filterStatus, setFilterStatus] = useState('ACTIVE');
  const [filterMonth, setFilterMonth] = useState(currentMonth());

  // Card return modal
  const [showReturnModal, setShowReturnModal] = useState(false);
  const [returnForm, setReturnForm] = useState({
    supplier_id: '',
    card_amount: '',
    card_number: '',
    paid_to_name: '',
    paid_to_mobile: '',
  });
  const [returnError, setReturnError] = useState<string | null>(null);
  const [isSavingReturn, setIsSavingReturn] = useState(false);
  const returnIdempotencyRef = useRef<IdempotencyRef>(null);

  // Claim settlement modal
  const [showSettleModal, setShowSettleModal] = useState(false);
  const [settleForm, setSettleForm] = useState({
    supplier_id: '',
    amount: '',
    method: 'Cash',
    settlement_date: todayKarachi(),
    bill_reference: '',
    note: '',
  });
  const [settleError, setSettleError] = useState<string | null>(null);
  const [isSavingSettle, setIsSavingSettle] = useState(false);
  const settleIdempotencyRef = useRef<IdempotencyRef>(null);

  // Void confirm
  const [voidTarget, setVoidTarget] = useState<CardReturn | null>(null);
  const [reverseTarget, setReverseTarget] = useState<Settlement | null>(null);
  const [voidError, setVoidError] = useState<string | null>(null);
  const [isVoiding, setIsVoiding] = useState(false);

  const buildParams = useCallback((returnsOffset: number, settlementsOffset: number) => {
    const params = new URLSearchParams({
      status: filterStatus,
      month: filterMonth,
      limit: String(PAGE_SIZE),
      offset: String(returnsOffset),
      settlements_limit: String(PAGE_SIZE),
      settlements_offset: String(settlementsOffset),
    });
    if (filterSupplier !== 'all') params.set('supplier_id', filterSupplier);
    if (debouncedSearch) params.set('search', debouncedSearch);
    return params;
  }, [filterSupplier, filterStatus, filterMonth, debouncedSearch]);

  // Loaded-row counts, so a refresh after a mutation keeps every
  // Load-More page on screen instead of snapping back to page 1.
  const loadedCountsRef = useRef({ returns: 0, settlements: 0 });
  loadedCountsRef.current = { returns: returns.length, settlements: settlements.length };

  const fetchData = useCallback(async (keepLoaded = false) => {
    setIsLoading(true);
    try {
      const params = buildParams(0, 0);
      if (keepLoaded) {
        params.set('limit', String(Math.min(500, Math.max(PAGE_SIZE, loadedCountsRef.current.returns))));
        params.set('settlements_limit', String(Math.min(500, Math.max(PAGE_SIZE, loadedCountsRef.current.settlements))));
      }
      const res = await apiRequest<CardReturn[]>(`/api/paint-cards?${params.toString()}`);
      if (res.success) {
        setReturns(Array.isArray(res.data) ? res.data : []);
        setReturnsTotal(res.total !== undefined && res.total !== null ? Number(res.total) : null);
        setSettlementsTotal(res.settlements_total !== undefined && res.settlements_total !== null ? Number(res.settlements_total) : null);
        setClaims(res.claims_by_supplier || []);
        setSettlements(res.settlements || []);
        setSuppliers(res.suppliers || []);
        if (res.summary) setSummary(res.summary);
        setPageError(null);
      } else {
        setPageError(res.message || 'Could not load paint card claims. Please try again.');
      }
    } catch (err: any) {
      setPageError(err?.message || 'Could not load paint card claims. Please try again.');
    } finally {
      setIsLoading(false);
    }
  }, [buildParams]);

  // Append the next page of one list; the other list stays as loaded.
  const loadMore = async (kind: 'returns' | 'settlements') => {
    if (loadingMore) return;
    setLoadingMore(kind);
    try {
      const params = kind === 'returns'
        ? buildParams(returns.length, 0)
        : buildParams(0, settlements.length);
      const res = await apiRequest<CardReturn[]>(`/api/paint-cards?${params.toString()}`);
      if (res.success) {
        if (kind === 'returns') {
          const rows = Array.isArray(res.data) ? res.data : [];
          setReturns((prev) => [...prev, ...rows.filter((r) => !prev.some((x) => x.id === r.id))]);
          if (res.total !== undefined && res.total !== null) setReturnsTotal(Number(res.total));
        } else {
          const rows: Settlement[] = res.settlements || [];
          setSettlements((prev) => [...prev, ...rows.filter((r) => !prev.some((x) => x.id === r.id))]);
          if (res.settlements_total !== undefined && res.settlements_total !== null) setSettlementsTotal(Number(res.settlements_total));
        }
        setPageError(null);
      } else {
        setPageError(res.message || 'Could not load more rows. Loaded rows are unchanged.');
      }
    } catch (err: any) {
      setPageError(err?.message || 'Could not load more rows. Loaded rows are unchanged.');
    } finally {
      setLoadingMore(null);
    }
  };

  useEffect(() => {
    fetchData();
  }, [fetchData]);

  const focusField = (id: string) => {
    window.setTimeout(() => document.getElementById(id)?.focus(), 50);
  };

  const submitReturn = async (e: React.FormEvent) => {
    e.preventDefault();
    setReturnError(null);
    setSuccessMessage(null);

    if (!returnForm.supplier_id) {
      setReturnError('Select the paint company / supplier for this card.');
      focusField('paint-return-supplier');
      return;
    }
    const amount = Number(returnForm.card_amount);
    if (![100, 150, 200, 500].includes(amount)) {
      setReturnError('Card amount must be Rs. 100, Rs. 150, Rs. 200 or Rs. 500 — company cards only come in these amounts.');
      focusField('paint-return-amount');
      return;
    }
    if (!returnForm.paid_to_name.trim()) {
      setReturnError('Enter the name of the person the card money was paid to.');
      focusField('paint-return-name');
      return;
    }
    const mobileDigits = returnForm.paid_to_mobile.replace(/\D/g, '');
    if (mobileDigits.length < 10) {
      setReturnError('Enter a valid mobile number for the person paid, e.g. 03001234567.');
      focusField('paint-return-mobile');
      return;
    }

    const payload = {
      supplier_id: Number(returnForm.supplier_id),
      card_amount: amount,
      card_number: returnForm.card_number.trim() || undefined,
      paid_to_name: returnForm.paid_to_name.trim(),
      paid_to_mobile: returnForm.paid_to_mobile.trim(),
      return_date: todayKarachi(),
    };

    setIsSavingReturn(true);
    try {
      const key = idempotencyKeyFor(returnIdempotencyRef, payload, 'paint-card');
      const res = await apiRequest('/api/paint-cards', {
        method: 'POST',
        headers: { 'Idempotency-Key': key },
        body: JSON.stringify(payload),
      });
      if (res.success) {
        returnIdempotencyRef.current = null;
        setShowReturnModal(false);
        setReturnForm({ supplier_id: '', card_amount: '', card_number: '', paid_to_name: '', paid_to_mobile: '' });
        setSuccessMessage(res.message || 'Card return recorded.');
        fetchData(true);
      } else {
        setReturnError(res.message || 'Could not record the card return. Please check the details and try again.');
      }
    } catch (err: any) {
      setReturnError(err?.message || 'Could not record the card return. Please try again.');
    } finally {
      setIsSavingReturn(false);
    }
  };

  const submitSettlement = async (e: React.FormEvent) => {
    e.preventDefault();
    setSettleError(null);
    setSuccessMessage(null);

    if (!settleForm.supplier_id) {
      setSettleError('Select the paint company / supplier the claim was received from.');
      focusField('paint-settle-supplier');
      return;
    }
    const amount = Number(settleForm.amount);
    if (!amount || amount <= 0) {
      setSettleError('Enter the claim amount received.');
      focusField('paint-settle-amount');
      return;
    }
    // BIZ-15: the claim cap is global (settlements are allocated
    // to branches oldest-first for reporting), so a branch claim
    // figure must not block a valid receipt here — the server
    // enforces the global outstanding cap.
    if (settleForm.method === 'Adjusted in Purchase Bill' && !settleForm.bill_reference.trim()) {
      setSettleError('Adjusted in Purchase Bill needs the purchase bill number it was adjusted against.');
      focusField('paint-settle-bill-ref');
      return;
    }
    if (!settleForm.settlement_date) {
      setSettleError('Select the date the claim money was received.');
      focusField('paint-settle-date');
      return;
    }

    const payload = {
      supplier_id: Number(settleForm.supplier_id),
      amount,
      method: settleForm.method,
      settlement_date: settleForm.settlement_date,
      bill_reference: settleForm.method === 'Adjusted in Purchase Bill'
        ? settleForm.bill_reference.trim() : undefined,
      note: settleForm.note.trim() || undefined,
    };

    setIsSavingSettle(true);
    try {
      const key = idempotencyKeyFor(settleIdempotencyRef, payload, 'paint-claim');
      const res = await apiRequest('/api/paint-cards/settlements', {
        method: 'POST',
        headers: { 'Idempotency-Key': key },
        body: JSON.stringify(payload),
      });
      if (res.success) {
        settleIdempotencyRef.current = null;
        setShowSettleModal(false);
        setSettleForm({ supplier_id: '', amount: '', method: 'Cash', settlement_date: todayKarachi(), bill_reference: '', note: '' });
        setSuccessMessage(res.message || 'Claim receipt recorded.');
        fetchData(true);
      } else {
        setSettleError(res.message || 'Could not record the claim receipt. Please check the details and try again.');
      }
    } catch (err: any) {
      setSettleError(err?.message || 'Could not record the claim receipt. Please try again.');
    } finally {
      setIsSavingSettle(false);
    }
  };

  // BIZ-16: ADMIN reversal of a wrong claim settlement.
  const reverseSettlement = async (st: Settlement, reason: string) => {
    setPageError(null);
    setSuccessMessage(null);
    try {
      const res = await apiRequest(`/api/paint-cards/settlements/${st.id}/reverse`, {
        method: 'POST',
        body: JSON.stringify({ reason: reason.trim() }),
      });
      if (res.success) {
        setSuccessMessage(res.message || 'Claim settlement reversed.');
        fetchData();
      } else {
        setPageError(res.message || 'Could not reverse this claim settlement.');
      }
    } catch (err: any) {
      setPageError(err?.message || 'Could not reverse this claim settlement.');
    }
  };

  const submitVoid = async () => {
    if (!voidTarget) return;
    setVoidError(null);
    setSuccessMessage(null);
    setIsVoiding(true);
    try {
      const res = await apiRequest(`/api/paint-cards/${voidTarget.id}/void`, {
        method: 'POST',
        body: JSON.stringify({}),
      });
      if (res.success) {
        setVoidTarget(null);
        setSuccessMessage(res.message || 'Card return voided.');
        fetchData(true);
      } else {
        setVoidError(res.message || 'Could not void this card return.');
      }
    } catch (err: any) {
      setVoidError(err?.message || 'Could not void this card return.');
    } finally {
      setIsVoiding(false);
    }
  };

  const inputClass =
    'w-full min-w-0 px-3 py-2.5 bg-white border border-stone-300 rounded-lg text-sm text-stone-900 placeholder-stone-400 focus:outline-none focus:border-amber-600 focus:ring-2 focus:ring-amber-600/20';
  const labelClass = 'block text-xs font-bold text-stone-700 mb-1';

  return (
    <div className="flex-1 p-3 sm:p-6 lg:p-8 bg-stone-50 overflow-y-auto space-y-4">
      {/* Header */}
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div className="min-w-0">
          <h1 className="text-xl lg:text-2xl font-black text-stone-900 tracking-tight flex items-center gap-2">
            <Ticket className="w-6 h-6 text-amber-600 shrink-0" />
            <span>Paint Card Claims</span>
          </h1>
          <p className="text-xs text-stone-600 mt-0.5">
            Prize cards returned by painters/customers. Cash paid from the drawer becomes a claim on the paint company until it is received back.
          </p>
        </div>
        <div className="flex flex-wrap gap-2">
          <button
            type="button"
            onClick={() => { setReturnError(null); setShowReturnModal(true); }}
            className="shrink-0 whitespace-nowrap inline-flex items-center gap-1.5 px-3.5 py-2 bg-amber-700 hover:bg-amber-800 text-white rounded-lg text-xs font-bold shadow-xs transition-colors"
          >
            <Plus className="w-4 h-4" />
            <span>Card Return</span>
          </button>
          <button
            type="button"
            onClick={() => { setSettleError(null); setShowSettleModal(true); }}
            className="shrink-0 whitespace-nowrap inline-flex items-center gap-1.5 px-3.5 py-2 bg-stone-900 hover:bg-stone-800 text-white rounded-lg text-xs font-bold shadow-xs transition-colors"
          >
            <HandCoins className="w-4 h-4" />
            <span>Claim Received</span>
          </button>
          <button
            type="button"
            onClick={() => fetchData(true)}
            title="Refresh"
            aria-label="Refresh"
            className="shrink-0 p-2 border border-stone-300 bg-white rounded-lg text-stone-600 hover:text-stone-900 hover:bg-stone-100 transition-colors"
          >
            <RefreshCw className={`w-4 h-4 ${isLoading ? 'animate-spin' : ''}`} />
          </button>
        </div>
      </div>

      {pageError && (
        <div role="alert" className="p-3.5 rounded-lg bg-red-50 border border-red-200 text-red-800 text-xs font-semibold flex items-start gap-2">
          <AlertCircle className="w-4 h-4 shrink-0 mt-0.5" />
          <span>{pageError}</span>
        </div>
      )}
      {successMessage && (
        <div className="p-3.5 rounded-lg bg-emerald-50 border border-emerald-200 text-emerald-800 text-xs font-semibold">
          {successMessage}
        </div>
      )}

      {/* Monthly summary */}
      <div className="grid grid-cols-2 lg:grid-cols-4 gap-2 sm:gap-3">
        <div className="bg-white border border-stone-200 rounded-xl p-3">
          <span className="block text-[11px] uppercase font-bold text-stone-500">Cards Returned (Month)</span>
          <span className="text-lg font-black text-stone-900">{summary.cards_returned}</span>
        </div>
        <div className="bg-white border border-stone-200 rounded-xl p-3">
          <span className="block text-[11px] uppercase font-bold text-stone-500">Paid Out (Month)</span>
          <span className="text-lg font-black text-stone-900">{rs(summary.paid_out)}</span>
        </div>
        <div className="bg-white border border-stone-200 rounded-xl p-3">
          <span className="block text-[11px] uppercase font-bold text-stone-500">Claim Received (Month)</span>
          <span className="text-lg font-black text-emerald-700">{rs(summary.claim_received)}</span>
        </div>
        <div className="bg-white border border-stone-200 rounded-xl p-3">
          <span className="block text-[11px] uppercase font-bold text-stone-500">Claim Outstanding (Total)</span>
          <span className="text-lg font-black text-rose-700">{rs(summary.claim_outstanding)}</span>
        </div>
      </div>

      {/* Filters */}
      <div className="flex flex-wrap gap-2">
        <input
          type="search"
          aria-label="Search card returns by name, mobile, card number or company"
          placeholder="Search name, mobile, card no. or company..."
          value={search}
          onChange={(e) => setSearch(e.target.value)}
          className="flex-1 min-w-[200px] px-3 py-2 bg-white border border-stone-300 rounded-lg text-xs focus:outline-none focus:ring-2 focus:ring-amber-600/30"
        />
        <select
          aria-label="Filter by paint company"
          value={filterSupplier}
          onChange={(e) => setFilterSupplier(e.target.value)}
          className="flex-1 min-w-[160px] px-3 py-2 bg-white border border-stone-300 rounded-lg text-xs font-semibold focus:outline-none focus:ring-2 focus:ring-amber-600/30"
        >
          <option value="all">All Companies</option>
          {suppliers.map((s) => (
            <option key={s.id} value={String(s.id)}>
              {s.company || s.name}
            </option>
          ))}
        </select>
        <select
          aria-label="Filter by status"
          value={filterStatus}
          onChange={(e) => setFilterStatus(e.target.value)}
          className="shrink-0 px-3 py-2 bg-white border border-stone-300 rounded-lg text-xs font-semibold focus:outline-none focus:ring-2 focus:ring-amber-600/30"
        >
          <option value="ACTIVE">Active</option>
          <option value="VOID">Void</option>
          <option value="ALL">All</option>
        </select>
        <input
          type="month"
          aria-label="Summary month"
          value={filterMonth}
          onChange={(e) => setFilterMonth(e.target.value || currentMonth())}
          className="shrink-0 px-3 py-2 bg-white border border-stone-300 rounded-lg text-xs font-semibold focus:outline-none focus:ring-2 focus:ring-amber-600/30"
        />
      </div>

      {/* Claim by company */}
      <div className="bg-white rounded-xl border border-stone-200 shadow-xs overflow-hidden">
        <div className="p-4 bg-[#ead9bd] border-b border-amber-300/70 border-l-4 border-l-amber-700 text-stone-900">
          <h2 className="font-bold text-sm">Claim by Company</h2>
          <p className="text-[11px] text-stone-500">How much each paint company still has to pay back.</p>
        </div>
        {claims.length === 0 ? (
          <div className="py-10 text-center text-stone-400 text-xs px-4">
            No card returns yet. When a painter returns a card, record it with the Card Return button.
          </div>
        ) : (
          <div className="overflow-x-auto">
            <table className="w-full min-w-[620px] text-left border-collapse text-xs">
              <thead>
                <tr className="bg-stone-50 text-stone-600 font-bold uppercase border-b border-stone-200 text-[11px] tracking-wider">
                  <th className="py-3 px-4">Company</th>
                  <th className="py-3 px-4 text-right">Cards</th>
                  <th className="py-3 px-4 text-right">Paid Out</th>
                  <th className="py-3 px-4 text-right">Claim Received</th>
                  <th className="py-3 px-4 text-right">Outstanding</th>
                </tr>
              </thead>
              <tbody>
                {claims.map((c) => (
                  <tr key={c.supplier_id} className="border-b border-stone-100">
                    <td className="py-3 px-4 font-bold text-stone-900">{c.company || c.name}</td>
                    <td className="py-3 px-4 text-right">{c.cards_count}</td>
                    <td className="py-3 px-4 text-right">{rs(c.total_paid_out)}</td>
                    <td className="py-3 px-4 text-right text-emerald-700 font-semibold">{rs(c.claim_received)}</td>
                    <td className="py-3 px-4 text-right text-rose-700 font-black">{rs(c.claim_outstanding)}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </div>

      {/* Card returns list */}
      <div className="bg-white rounded-xl border border-stone-200 shadow-xs overflow-hidden">
        <div className="p-4 bg-[#ead9bd] border-b border-amber-300/70 border-l-4 border-l-amber-700 text-stone-900">
          <h2 className="font-bold text-sm">Card Returns</h2>
          <p className="text-[11px] text-stone-500">Every card paid out, newest first.</p>
        </div>
        {isLoading && returns.length === 0 ? (
          <div className="py-12 text-center text-stone-400 text-xs">
            <RefreshCw className="w-6 h-6 animate-spin mx-auto mb-2 text-amber-600" />
            Loading paint card claims...
          </div>
        ) : returns.length === 0 ? (
          <div className="py-10 text-center text-stone-400 text-xs px-4">No card returns match this filter{debouncedSearch ? ` or search "${debouncedSearch}"` : ''}.</div>
        ) : (
          <div className="overflow-x-auto">
            <table className="w-full min-w-[760px] text-left border-collapse text-xs">
              <thead>
                <tr className="bg-stone-50 text-stone-600 font-bold uppercase border-b border-stone-200 text-[11px] tracking-wider">
                  <th className="py-3 px-4">Date</th>
                  <th className="py-3 px-4">Company</th>
                  <th className="py-3 px-4">Paid To</th>
                  <th className="py-3 px-4">Card No.</th>
                  <th className="py-3 px-4 text-right">Amount</th>
                  <th className="py-3 px-4">Status</th>
                  {isAdmin && <th className="py-3 px-4 text-right">Action</th>}
                </tr>
              </thead>
              <tbody>
                {returns.map((r) => (
                  <tr key={r.id} className={`border-b border-stone-100 ${r.status === 'VOID' ? 'opacity-50' : ''}`}>
                    <td className="py-3 px-4 whitespace-nowrap">{r.return_date}</td>
                    <td className="py-3 px-4 font-semibold text-stone-900">{r.supplier_company || r.supplier_name}</td>
                    <td className="py-3 px-4">
                      <span className="font-semibold text-stone-900">{r.paid_to_name}</span>
                      <span className="block text-stone-500">{r.paid_to_mobile}</span>
                    </td>
                    <td className="py-3 px-4">{r.card_number || '—'}</td>
                    <td className="py-3 px-4 text-right font-black text-stone-900">{rs(r.card_amount)}</td>
                    <td className="py-3 px-4">
                      <span className={`px-2 py-0.5 rounded text-[11px] font-bold ${r.status === 'VOID' ? 'bg-stone-200 text-stone-600' : 'bg-emerald-100 text-emerald-800'}`}>
                        {r.status}
                      </span>
                    </td>
                    {isAdmin && (
                      <td className="py-3 px-4 text-right">
                        {r.status === 'ACTIVE' && (
                          <button
                            type="button"
                            onClick={() => { setVoidError(null); setVoidTarget(r); }}
                            className="shrink-0 whitespace-nowrap inline-flex items-center gap-1 px-2.5 py-1.5 border border-rose-300 text-rose-700 hover:bg-rose-50 rounded-lg text-[11px] font-bold transition-colors"
                          >
                            <Ban className="w-3.5 h-3.5" />
                            <span>Void</span>
                          </button>
                        )}
                      </td>
                    )}
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      {returnsTotal !== null && returns.length < returnsTotal && (
        <div className="p-3 border-t border-stone-200 flex flex-wrap items-center justify-between gap-2">
          <span className="text-[11px] text-stone-500">Showing {returns.length} of {returnsTotal}</span>
          <button type="button" onClick={() => loadMore('returns')} disabled={loadingMore === 'returns'}
            className="px-4 py-2 bg-amber-700 hover:bg-amber-800 disabled:opacity-50 text-white rounded-lg text-xs font-bold">
            {loadingMore === 'returns' ? 'Loading...' : 'Load More'}
          </button>
        </div>
      )}
      </div>

      {/* Claim receipts */}
      <div className="bg-white rounded-xl border border-stone-200 shadow-xs overflow-hidden">
        <div className="p-4 bg-[#ead9bd] border-b border-amber-300/70 border-l-4 border-l-amber-700 text-stone-900">
          <h2 className="font-bold text-sm">Claim Received from Companies</h2>
          <p className="text-[11px] text-stone-500">Money paid back by paint companies, newest first.</p>
        </div>
        {settlements.length === 0 ? (
          <div className="py-10 text-center text-stone-400 text-xs px-4">No claim money received yet.</div>
        ) : (
          <div className="overflow-x-auto">
            <table className="w-full min-w-[640px] text-left border-collapse text-xs">
              <thead>
                <tr className="bg-stone-50 text-stone-600 font-bold uppercase border-b border-stone-200 text-[11px] tracking-wider">
                  <th className="py-3 px-4">Date</th>
                  <th className="py-3 px-4">Company</th>
                  <th className="py-3 px-4">Method</th>
                  <th className="py-3 px-4">Note</th>
                  <th className="py-3 px-4 text-right">Amount</th>
                  <th className="py-3 px-4 text-right">Action</th>
                </tr>
              </thead>
              <tbody>
                {settlements.map((st) => (
                  <tr key={st.id} className="border-b border-stone-100">
                    <td className="py-3 px-4 whitespace-nowrap">{st.settlement_date}</td>
                    <td className="py-3 px-4 font-semibold text-stone-900">{st.supplier_company}</td>
                    <td className="py-3 px-4">{st.method}</td>
                    <td className="py-3 px-4 text-stone-500">
                      {st.status === 'REVERSED'
                        ? `Reversed${st.reversal_reason ? `: ${st.reversal_reason}` : ''}`
                        : (st.note || '—')}
                    </td>
                    <td className={`py-3 px-4 text-right font-black ${st.status === 'REVERSED' ? 'text-stone-400 line-through' : 'text-emerald-700'}`}>{rs(st.amount)}</td>
                    <td className="py-3 px-4 text-right">
                      {isAdmin && st.status !== 'REVERSED' && (
                        <button
                          type="button"
                          onClick={() => setReverseTarget(st)}
                          className="shrink-0 whitespace-nowrap inline-flex items-center gap-1 px-2.5 py-1.5 border border-rose-300 text-rose-700 hover:bg-rose-50 rounded-lg text-[11px] font-bold transition-colors"
                        >
                          <Ban className="w-3.5 h-3.5" />
                          <span>Reverse</span>
                        </button>
                      )}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      {settlementsTotal !== null && settlements.length < settlementsTotal && (
        <div className="p-3 border-t border-stone-200 flex flex-wrap items-center justify-between gap-2">
          <span className="text-[11px] text-stone-500">Showing {settlements.length} of {settlementsTotal}</span>
          <button type="button" onClick={() => loadMore('settlements')} disabled={loadingMore === 'settlements'}
            className="px-4 py-2 bg-amber-700 hover:bg-amber-800 disabled:opacity-50 text-white rounded-lg text-xs font-bold">
            {loadingMore === 'settlements' ? 'Loading...' : 'Load More'}
          </button>
        </div>
      )}
      </div>

      {/* ================= MODAL: CARD RETURN ================= */}
      {showReturnModal && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-stone-900/60 backdrop-blur-xs p-4">
          <div className="bg-white rounded-xl shadow-2xl max-w-md w-full max-h-[90dvh] overflow-y-auto p-5 space-y-4">
            <div className="flex items-start justify-between gap-3">
              <div>
                <h3 className="text-base font-bold text-stone-900">Card Return — Pay Card Money</h3>
                <p className="text-[11px] text-stone-500">
                  Cash is paid from your open drawer shift and becomes a claim on the company.
                </p>
              </div>
              <button
                type="button"
                onClick={() => setShowReturnModal(false)}
                className="shrink-0 text-stone-400 hover:text-stone-900"
                aria-label="Close"
              >
                <X className="w-5 h-5" />
              </button>
            </div>

            <form onSubmit={submitReturn} className="space-y-3" noValidate>
              <div>
                <label htmlFor="paint-return-supplier" className={labelClass}>
                  Paint Company / Supplier <span className="text-rose-600 font-black">*</span>
                </label>
                <select
                  id="paint-return-supplier"
                  value={returnForm.supplier_id}
                  onChange={(e) => { setReturnForm({ ...returnForm, supplier_id: e.target.value }); setReturnError(null); }}
                  className={inputClass}
                >
                  <option value="">Select company...</option>
                  {suppliers.map((s) => (
                    <option key={s.id} value={String(s.id)}>
                      {s.company || s.name}
                    </option>
                  ))}
                </select>
                {suppliers.length === 0 && (
                  <p className="text-[11px] text-amber-800 font-semibold mt-1">
                    No suppliers found. An ADMIN must add the paint company in Suppliers first.
                  </p>
                )}
              </div>

              <div>
                <label htmlFor="paint-return-amount" className={labelClass}>
                  Card Amount (Rs.) <span className="text-rose-600 font-black">*</span>
                </label>
                <div className="flex flex-wrap gap-2 mb-2">
                  {[100, 150, 200, 500].map((preset) => (
                    <button
                      key={preset}
                      type="button"
                      onClick={() => { setReturnForm({ ...returnForm, card_amount: String(preset) }); setReturnError(null); }}
                      className={`shrink-0 whitespace-nowrap px-3 py-1.5 rounded-lg text-xs font-bold border transition-colors ${
                        returnForm.card_amount === String(preset)
                          ? 'bg-amber-700 text-white border-amber-700'
                          : 'bg-stone-50 text-stone-700 border-stone-300 hover:bg-stone-100'
                      }`}
                    >
                      Rs. {preset}
                    </button>
                  ))}
                </div>
                <input
                  id="paint-return-amount"
                  type="number"
                  min="1"
                  step="any"
                  inputMode="decimal"
                  placeholder="e.g. 150"
                  value={returnForm.card_amount}
                  onChange={(e) => { setReturnForm({ ...returnForm, card_amount: e.target.value }); setReturnError(null); }}
                  className={inputClass}
                />
              </div>

              <div>
                <label htmlFor="paint-return-name" className={labelClass}>
                  Paid To (Name) <span className="text-rose-600 font-black">*</span>
                </label>
                <input
                  id="paint-return-name"
                  type="text"
                  autoComplete="name"
                  placeholder="e.g. Painter Ahmad"
                  value={returnForm.paid_to_name}
                  onChange={(e) => { setReturnForm({ ...returnForm, paid_to_name: e.target.value }); setReturnError(null); }}
                  className={inputClass}
                />
              </div>

              <div>
                <label htmlFor="paint-return-mobile" className={labelClass}>
                  Paid To (Mobile Number) <span className="text-rose-600 font-black">*</span>
                </label>
                <input
                  id="paint-return-mobile"
                  type="tel"
                  inputMode="tel"
                  autoComplete="tel"
                  placeholder="03001234567"
                  value={returnForm.paid_to_mobile}
                  onChange={(e) => { setReturnForm({ ...returnForm, paid_to_mobile: e.target.value }); setReturnError(null); }}
                  className={inputClass}
                />
              </div>

              <div>
                <label htmlFor="paint-return-card-number" className={labelClass}>
                  Card Number / Code (if printed on card)
                </label>
                <input
                  id="paint-return-card-number"
                  type="text"
                  placeholder="Optional — stops the same card being paid twice"
                  value={returnForm.card_number}
                  onChange={(e) => { setReturnForm({ ...returnForm, card_number: e.target.value }); setReturnError(null); }}
                  className={inputClass}
                />
              </div>

              {returnError && (
                <div role="alert" className="p-3 bg-rose-50 border border-rose-200 rounded-lg text-rose-800 text-xs font-semibold flex items-start gap-2">
                  <AlertCircle className="w-4 h-4 shrink-0 mt-0.5" />
                  <span>{returnError}</span>
                </div>
              )}

              <div className="flex flex-wrap justify-end gap-2 pt-2">
                <button
                  type="button"
                  onClick={() => setShowReturnModal(false)}
                  className="shrink-0 whitespace-nowrap px-4 py-2 border border-stone-300 text-stone-700 rounded-lg text-xs font-semibold hover:bg-stone-50"
                >
                  Cancel
                </button>
                <button
                  type="submit"
                  disabled={isSavingReturn}
                  className="shrink-0 whitespace-nowrap px-4 py-2 bg-amber-700 hover:bg-amber-800 disabled:opacity-60 text-white rounded-lg text-xs font-bold"
                >
                  {isSavingReturn ? 'Saving...' : 'Pay & Record Card'}
                </button>
              </div>
            </form>
          </div>
        </div>
      )}

      {/* ================= MODAL: CLAIM RECEIVED ================= */}
      {showSettleModal && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-stone-900/60 backdrop-blur-xs p-4">
          <div className="bg-white rounded-xl shadow-2xl max-w-md w-full max-h-[90dvh] overflow-y-auto p-5 space-y-4">
            <div className="flex items-start justify-between gap-3">
              <div>
                <h3 className="text-base font-bold text-stone-900">Claim Received from Company</h3>
                <p className="text-[11px] text-stone-500">
                  Cash goes into your open drawer shift. Bank / purchase-bill adjustment does not touch the drawer.
                </p>
              </div>
              <button
                type="button"
                onClick={() => setShowSettleModal(false)}
                className="shrink-0 text-stone-400 hover:text-stone-900"
                aria-label="Close"
              >
                <X className="w-5 h-5" />
              </button>
            </div>

            <form onSubmit={submitSettlement} className="space-y-3" noValidate>
              <div>
                <label htmlFor="paint-settle-supplier" className={labelClass}>
                  Paint Company / Supplier <span className="text-rose-600 font-black">*</span>
                </label>
                <select
                  id="paint-settle-supplier"
                  value={settleForm.supplier_id}
                  onChange={(e) => { setSettleForm({ ...settleForm, supplier_id: e.target.value }); setSettleError(null); }}
                  className={inputClass}
                >
                  <option value="">Select company...</option>
                  {suppliers.map((s) => {
                    const claim = claims.find((c) => c.supplier_id === s.id);
                    return (
                      <option key={s.id} value={String(s.id)}>
                        {(s.company || s.name) + (claim ? ` — outstanding ${rs(claim.claim_outstanding)}` : '')}
                      </option>
                    );
                  })}
                </select>
              </div>

              <div>
                <label htmlFor="paint-settle-amount" className={labelClass}>
                  Amount Received (Rs.) <span className="text-rose-600 font-black">*</span>
                </label>
                <input
                  id="paint-settle-amount"
                  type="number"
                  min="1"
                  step="any"
                  inputMode="decimal"
                  placeholder="e.g. 1500"
                  value={settleForm.amount}
                  onChange={(e) => { setSettleForm({ ...settleForm, amount: e.target.value }); setSettleError(null); }}
                  className={inputClass}
                />
              </div>

              <div>
                <label htmlFor="paint-settle-method" className={labelClass}>
                  Received By <span className="text-rose-600 font-black">*</span>
                </label>
                <select
                  id="paint-settle-method"
                  value={settleForm.method}
                  onChange={(e) => { setSettleForm({ ...settleForm, method: e.target.value }); setSettleError(null); }}
                  className={inputClass}
                >
                  <option value="Cash">Cash</option>
                  <option value="Bank">Bank</option>
                  <option value="Adjusted in Purchase Bill">Adjusted in Purchase Bill</option>
                </select>
              </div>

              {settleForm.method === 'Adjusted in Purchase Bill' && (
                <div>
                  <label htmlFor="paint-settle-bill-ref" className={labelClass}>
                    Purchase Bill Number <span className="text-rose-600 font-black">*</span>
                  </label>
                  <input
                    id="paint-settle-bill-ref"
                    type="text"
                    placeholder="e.g. PO-20261229-0001"
                    value={settleForm.bill_reference}
                    onChange={(e) => { setSettleForm({ ...settleForm, bill_reference: e.target.value }); setSettleError(null); }}
                    className={inputClass}
                  />
                  <p className="text-[11px] text-stone-500 mt-1">The bill this claim was adjusted against, so the claim and supplier payable can be reconciled.</p>
                </div>
              )}

              <div>
                <label htmlFor="paint-settle-date" className={labelClass}>
                  Date Received <span className="text-rose-600 font-black">*</span>
                </label>
                <input
                  id="paint-settle-date"
                  type="date"
                  max={todayKarachi()}
                  value={settleForm.settlement_date}
                  onChange={(e) => { setSettleForm({ ...settleForm, settlement_date: e.target.value }); setSettleError(null); }}
                  className={inputClass}
                />
                {settleForm.method === 'Cash' && (
                  <p className="text-[11px] text-stone-500 mt-1">Cash claim money goes into today's drawer, so the date must be today.</p>
                )}
              </div>

              <div>
                <label htmlFor="paint-settle-note" className={labelClass}>Note (optional)</label>
                <input
                  id="paint-settle-note"
                  type="text"
                  placeholder="e.g. Claim for March cards, bill no. 123"
                  value={settleForm.note}
                  onChange={(e) => { setSettleForm({ ...settleForm, note: e.target.value }); setSettleError(null); }}
                  className={inputClass}
                />
              </div>

              {settleError && (
                <div role="alert" className="p-3 bg-rose-50 border border-rose-200 rounded-lg text-rose-800 text-xs font-semibold flex items-start gap-2">
                  <AlertCircle className="w-4 h-4 shrink-0 mt-0.5" />
                  <span>{settleError}</span>
                </div>
              )}

              <div className="flex flex-wrap justify-end gap-2 pt-2">
                <button
                  type="button"
                  onClick={() => setShowSettleModal(false)}
                  className="shrink-0 whitespace-nowrap px-4 py-2 border border-stone-300 text-stone-700 rounded-lg text-xs font-semibold hover:bg-stone-50"
                >
                  Cancel
                </button>
                <button
                  type="submit"
                  disabled={isSavingSettle}
                  className="shrink-0 whitespace-nowrap px-4 py-2 bg-stone-900 hover:bg-stone-800 disabled:opacity-60 text-white rounded-lg text-xs font-bold"
                >
                  {isSavingSettle ? 'Saving...' : 'Record Claim Received'}
                </button>
              </div>
            </form>
          </div>
        </div>
      )}

      {/* ================= MODAL: VOID CONFIRM ================= */}
      {reverseTarget && (
        <ReasonPromptModal
          title="Reverse claim receipt"
          message={`Reverse this claim receipt of ${rs(reverseTarget.amount)} from ${reverseTarget.supplier_company}?`}
          required
          confirmLabel="Reverse"
          onCancel={() => setReverseTarget(null)}
          onConfirm={(reason) => { const st = reverseTarget; setReverseTarget(null); reverseSettlement(st, reason); }}
        />
      )}
      {voidTarget && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-stone-900/60 backdrop-blur-xs p-4">
          <div className="bg-white rounded-xl shadow-2xl max-w-md w-full p-5 space-y-4">
            <h3 className="text-base font-bold text-stone-900">Void this card return?</h3>
            <p className="text-xs text-stone-600">
              {rs(voidTarget.card_amount)} paid to {voidTarget.paid_to_name} for{' '}
              {voidTarget.supplier_company || voidTarget.supplier_name} on {voidTarget.return_date}.
              Voiding puts the cash back into the drawer count and removes it from the company claim.
              This only works while that drawer shift is still open.
            </p>
            {voidError && (
              <div role="alert" className="p-3 bg-rose-50 border border-rose-200 rounded-lg text-rose-800 text-xs font-semibold flex items-start gap-2">
                <AlertCircle className="w-4 h-4 shrink-0 mt-0.5" />
                <span>{voidError}</span>
              </div>
            )}
            <div className="flex flex-wrap justify-end gap-2">
              <button
                type="button"
                onClick={() => setVoidTarget(null)}
                className="shrink-0 whitespace-nowrap px-4 py-2 border border-stone-300 text-stone-700 rounded-lg text-xs font-semibold hover:bg-stone-50"
              >
                Cancel
              </button>
              <button
                type="button"
                onClick={submitVoid}
                disabled={isVoiding}
                className="shrink-0 whitespace-nowrap px-4 py-2 bg-rose-600 hover:bg-rose-700 disabled:opacity-60 text-white rounded-lg text-xs font-bold"
              >
                {isVoiding ? 'Voiding...' : 'Void Card Return'}
              </button>
            </div>
          </div>
        </div>
      )}
    </div>
  );
};
