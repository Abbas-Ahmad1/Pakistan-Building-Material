import React, { useState, useEffect, useRef, useCallback } from 'react';
import {
  ArrowLeftRight,
  Plus,
  RefreshCw,
  X,
  AlertCircle,
  HandCoins,
  Ban,
  ClipboardList,
  Trash2,
  CheckCircle2,
  Printer,
} from 'lucide-react';
import { apiRequest } from '../services/api';
import { useAuth } from '../context/AuthContext';
import { useSettings } from '../context/SettingsContext';
import { idempotencyKeyFor, IdempotencyRef } from '../utils/idempotency';
import { amountInWords, formatRsTrim as rs, karachiDatePlus, karachiToday } from '../utils/format';
import { HawalaFormAdmin } from './HawalaFormAdmin';
import { ProofPicture } from '../components/common/ProofPicture';
import { ReasonPromptModal } from '../components/common/ReasonPromptModal';
import { RiyalSection } from './RiyalSection';

// Wadi-AL-Maidan Group: a person in Saudi Arabia sends money through the
// client (hawala operator); the shop pays the receiver here from
// shop cash. The client settles later or keeps advance money with
// the shop. Client balance = advance + settlement - paid out.

interface HawalaPayment {
  id: number;
  branch_id: number;
  branch_name?: string;
  sender_name: string;
  sender_mobile?: string | null;
  payment_method?: string | null;
  payment_account_number?: string | null;
  receiver_name: string;
  receiver_mobile: string;
  receiver_cnic?: string | null;
  amount: number;
  payment_date: string;
  created_at?: string;
  status: 'ACTIVE' | 'VOID';
  note: string | null;
  created_by_name?: string;
}

interface ClientFund {
  id: number;
  branch_id: number;
  type: 'ADVANCE' | 'SETTLEMENT';
  amount: number;
  method: string;
  fund_date: string;
  status?: 'ACTIVE' | 'REVERSED';
  reversal_reason?: string | null;
  note: string | null;
  branch_name?: string;
  created_by_name?: string;
}

interface OrderReceiver {
  id: number;
  order_id: number;
  // Order-level payment method (migration 046), attached when the
  // pay modal opens so it can say whether drawer cash moves (R-01).
  payment_method?: string | null;
  payment_account_number?: string | null;
  receiver_name: string;
  receiver_mobile: string;
  receiver_cnic: string | null;
  receiver_address: string | null;
  amount: number;
  status: 'PENDING' | 'PAID' | 'VOID';
  paid_at: string | null;
  paid_by_name?: string | null;
}

interface HawalaOrder {
  id: number;
  branch_id: number;
  sender_name: string;
  sender_mobile?: string | null;
  payment_method?: string | null;
  payment_account_number?: string | null;
  has_proof?: boolean;
  total_amount: number;
  order_date: string;
  note: string | null;
  status: 'ACTIVE' | 'VOID';
  branch_name?: string | null;
  receivers: OrderReceiver[];
  receivers_count: number;
  paid_count: number;
  paid_amount: number;
  pending_count: number;
  pending_amount: number;
}

interface HawalaSummary {
  month: string;
  total_paid_out: number;
  total_advance: number;
  total_settlement: number;
  total_received_from_client: number;
  client_balance: number;
  global_client_balance?: number | null;
  available_to_pay?: number;
  client_balance_note?: string;
  pending_receivable: number;
  payments_count: number;
  month_paid_out: number;
  total_orders_count: number;
  total_orders_amount: number;
  order_paid_out: number;
  order_receivers_paid_count: number;
  pending_receivers_amount: number;
  pending_receivers_count: number;
  date_from?: string | null;
  date_to?: string | null;
  range_paid_out?: number;
}

// CNIC: 13 digits, shown as 35202-1234567-1. Cashiers receive it masked
// from the server (35202-*******-1); a masked value means one is recorded.
const cnicDigits = (v: string) => v.replace(/\D/g, '');
const isValidCnic = (v: string) => cnicDigits(v).length === 13;
const formatCnic = (v: string) => {
  const d = cnicDigits(v).slice(0, 13);
  if (d.length <= 5) return d;
  if (d.length <= 12) return `${d.slice(0, 5)}-${d.slice(5)}`;
  return `${d.slice(0, 5)}-${d.slice(5, 12)}-${d.slice(12)}`;
};
const maskCnic = (v?: string | null) => {
  if (!v) return '—';
  if (v.includes('*')) return v;
  const d = cnicDigits(v);
  return d.length === 13 ? `${d.slice(0, 5)}-*******-${d.slice(12)}` : v;
};
const paymentMethodLabel = (m?: string | null) =>
  m === 'BANK' ? 'Bank Account' : m === 'JAZZCASH' ? 'JazzCash' : m === 'EASYPAISA' ? 'Easypaisa' : 'Cash';
interface HawalaReceipt {
  // SEC-14/BIZ-22: every printed receipt carries a unique reference
  // (direct payment id, or order+receiver id) and its status, so a
  // paper copy can be matched to exactly one record later.
  receipt_no: string;
  status: string;
  title: string;
  sender_name: string;
  sender_mobile?: string | null;
  payment_method?: string | null;
  payment_account_number?: string | null;
  receiver_name: string;
  receiver_mobile: string;
  receiver_cnic?: string | null;
  amount: number;
  date_time: string;
  paid_by?: string | null;
  branch_id?: number | null;
  branch_name?: string | null;
  note?: string | null;
}
// R-11: shop date is Asia/Karachi, not the device timezone.
const todayKarachi = karachiToday;
const currentMonth = () => todayKarachi().slice(0, 7);
// Date-range presets (Abbas 2026-12-31). Week starts Monday.
const presetRange = (preset: string): { from: string; to: string } => {
  const today = todayKarachi();
  if (preset === 'today') return { from: today, to: today };
  if (preset === 'week') {
    const [y, m, d] = today.split('-').map(Number);
    const day = (new Date(Date.UTC(y, m - 1, d)).getUTCDay() + 6) % 7;
    return { from: karachiDatePlus(-day), to: today };
  }
  if (preset === 'month') return { from: `${currentMonth()}-01`, to: today };
  return { from: '', to: '' };
};

export const HawalaView: React.FC = () => {
  const { user, branches } = useAuth();
  const { settings } = useSettings();
  const [receipt, setReceipt] = useState<HawalaReceipt | null>(null);
  const isAdmin = user?.role === 'ADMIN';

  const [payments, setPayments] = useState<HawalaPayment[]>([]);
  const [funds, setFunds] = useState<ClientFund[]>([]);
  const [orders, setOrders] = useState<HawalaOrder[]>([]);
  const [ordersError, setOrdersError] = useState<string | null>(null);
  const [togglingReceiverId, setTogglingReceiverId] = useState<number | null>(null);
  const [summary, setSummary] = useState<HawalaSummary>({
    month: currentMonth(),
    total_paid_out: 0,
    total_advance: 0,
    total_settlement: 0,
    total_received_from_client: 0,
    client_balance: 0,
    pending_receivable: 0,
    payments_count: 0,
    month_paid_out: 0,
    total_orders_count: 0,
    total_orders_amount: 0,
    order_paid_out: 0,
    order_receivers_paid_count: 0,
    pending_receivers_amount: 0,
    pending_receivers_count: 0,
  });
  const [isLoading, setIsLoading] = useState(true);
  const [pageError, setPageError] = useState<string | null>(null);
  const [successMessage, setSuccessMessage] = useState<string | null>(null);

  // FE-01 pagination/search: server pages + totals, Load More appends.
  // Orders page separately so a pending order older than the newest
  // page stays reachable (search by sender/receiver/mobile too).
  const PAYMENTS_PAGE = 50;
  const ORDERS_PAGE = 25;
  const FUNDS_PAGE = 50;
  const [paymentsTotal, setPaymentsTotal] = useState<number | null>(null);
  const [ordersTotal, setOrdersTotal] = useState<number | null>(null);
  const [fundsTotal, setFundsTotal] = useState<number | null>(null);
  const [loadingMore, setLoadingMore] = useState<'payments' | 'orders' | 'funds' | null>(null);
  const [search, setSearch] = useState('');
  const [debouncedSearch, setDebouncedSearch] = useState('');
  useEffect(() => {
    const t = setTimeout(() => setDebouncedSearch(search.trim()), 300);
    return () => clearTimeout(t);
  }, [search]);

  // Filters
  const [filterStatus, setFilterStatus] = useState('ACTIVE');
  const [datePreset, setDatePreset] = useState<'all' | 'today' | 'week' | 'month' | 'custom'>('all');
  const [dateFrom, setDateFrom] = useState('');
  const [dateTo, setDateTo] = useState('');
  const applyPreset = (preset: 'all' | 'today' | 'week' | 'month' | 'custom') => {
    setDatePreset(preset);
    if (preset !== 'custom') {
      const r = presetRange(preset);
      setDateFrom(r.from);
      setDateTo(r.to);
    } else if (!dateFrom && !dateTo) {
      setDateFrom(todayKarachi());
      setDateTo(todayKarachi());
    }
  };
  const periodLabel = datePreset === 'all'
    ? 'All Time'
    : datePreset === 'today' ? 'Today'
    : datePreset === 'week' ? 'This Week'
    : datePreset === 'month' ? 'This Month'
    : 'Selected Dates';

  // Payment modal
  const [showPaymentModal, setShowPaymentModal] = useState(false);
  const [paymentForm, setPaymentForm] = useState({
    sender_name: '',
    receiver_name: '',
    receiver_mobile: '',
    receiver_cnic: '',
    amount: '',
    note: '',
  });
  const [paymentError, setPaymentError] = useState<string | null>(null);
  const [isSavingPayment, setIsSavingPayment] = useState(false);
  const paymentIdempotencyRef = useRef<IdempotencyRef>(null);

  // Client money modal
  const [showFundModal, setShowFundModal] = useState(false);
  const [fundForm, setFundForm] = useState({
    type: 'ADVANCE',
    amount: '',
    method: 'Cash',
    fund_date: todayKarachi(),
    note: '',
  });
  const [fundError, setFundError] = useState<string | null>(null);
  const [isSavingFund, setIsSavingFund] = useState(false);
  const fundIdempotencyRef = useRef<IdempotencyRef>(null);

  // Order modal (sender + receiver checklist)
  const emptyReceiverRow = () => ({ name: '', mobile: '', cnic: '', address: '', amount: '' });
  const [showOrderModal, setShowOrderModal] = useState(false);
  const [orderForm, setOrderForm] = useState({
    sender_name: '',
    order_date: todayKarachi(),
    note: '',
    receivers: [emptyReceiverRow()],
  });
  const [orderError, setOrderError] = useState<string | null>(null);
  const [isSavingOrder, setIsSavingOrder] = useState(false);
  const orderIdempotencyRef = useRef<IdempotencyRef>(null);
  const [voidOrderTarget, setVoidOrderTarget] = useState<HawalaOrder | null>(null);
  // Pay-confirm modal: ticking a receiver asks for their CNIC first
  // (proof of who received the cash) before any money moves.
  const [payTarget, setPayTarget] = useState<OrderReceiver | null>(null);
  const [payCnic, setPayCnic] = useState('');
  const [payCnicChangeConfirmed, setPayCnicChangeConfirmed] = useState(false);
  const [payError, setPayError] = useState<string | null>(null);
  const [isPayingReceiver, setIsPayingReceiver] = useState(false);
  const payReceiverIdempotencyRef = useRef<IdempotencyRef>(null);
  const [isVoidingOrder, setIsVoidingOrder] = useState(false);

  // Void confirm
  const [voidTarget, setVoidTarget] = useState<HawalaPayment | null>(null);
  const [reverseFundTarget, setReverseFundTarget] = useState<ClientFund | null>(null);
  const [voidError, setVoidError] = useState<string | null>(null);
  const [isVoiding, setIsVoiding] = useState(false);

  const buildParams = useCallback((paymentsOffset: number, ordersOffset: number, fundsOffset: number) => {
    const params = new URLSearchParams({
      status: filterStatus,
      month: currentMonth(),
      limit: String(PAYMENTS_PAGE),
      offset: String(paymentsOffset),
      orders_limit: String(ORDERS_PAGE),
      orders_offset: String(ordersOffset),
      funds_limit: String(FUNDS_PAGE),
      funds_offset: String(fundsOffset),
    });
    if (debouncedSearch) params.set('search', debouncedSearch);
    if (dateFrom) params.set('date_from', dateFrom);
    if (dateTo) params.set('date_to', dateTo);
    return params;
  }, [filterStatus, debouncedSearch, dateFrom, dateTo]);

  // Loaded-row counts, so a refresh after paying a receiver keeps
  // every Load-More page on screen (a pending order found via Load
  // More must not vanish when ticked).
  const loadedCountsRef = useRef({ payments: 0, orders: 0, funds: 0 });
  loadedCountsRef.current = { payments: payments.length, orders: orders.length, funds: funds.length };

  const fetchData = useCallback(async (keepLoaded = false) => {
    setIsLoading(true);
    try {
      const params = buildParams(0, 0, 0);
      if (keepLoaded) {
        params.set('limit', String(Math.min(500, Math.max(PAYMENTS_PAGE, loadedCountsRef.current.payments))));
        params.set('orders_limit', String(Math.min(500, Math.max(ORDERS_PAGE, loadedCountsRef.current.orders))));
        params.set('funds_limit', String(Math.min(500, Math.max(FUNDS_PAGE, loadedCountsRef.current.funds))));
      }
      const res = await apiRequest<HawalaPayment[]>(`/api/hawala?${params.toString()}`);
      if (res.success) {
        setPayments(Array.isArray(res.data) ? res.data : []);
        setPaymentsTotal(res.total !== undefined && res.total !== null ? Number(res.total) : null);
        setOrdersTotal(res.orders_total !== undefined && res.orders_total !== null ? Number(res.orders_total) : null);
        setFundsTotal(res.funds_total !== undefined && res.funds_total !== null ? Number(res.funds_total) : null);
        setFunds(Array.isArray(res.funds) ? res.funds : []);
        setOrders(Array.isArray(res.orders) ? res.orders : []);
        if (res.summary && typeof res.summary === 'object') {
          setSummary((prev) => {
            const merged: any = { ...prev, ...res.summary };
            for (const k of Object.keys(merged)) {
              if (k !== 'month' && k !== 'client_balance_note' && k !== 'date_from' && k !== 'date_to' && merged[k] !== null && merged[k] !== undefined) {
                const n = Number(merged[k]);
                merged[k] = Number.isFinite(n) ? n : 0;
              }
            }
            return merged;
          });
        }
        setPageError(null);
      } else {
        setPageError(res.message || 'Could not load Wadi-AL-Maidan Group record. Please try again.');
      }
    } catch (err: any) {
      setPageError(err?.message || 'Could not load Wadi-AL-Maidan Group record. Please try again.');
    } finally {
      setIsLoading(false);
    }
  }, [buildParams]);

  // Append the next page of one list; the other lists stay as loaded.
  const loadMore = async (kind: 'payments' | 'orders' | 'funds') => {
    if (loadingMore) return;
    setLoadingMore(kind);
    try {
      const params = kind === 'payments'
        ? buildParams(payments.length, 0, 0)
        : kind === 'orders'
        ? buildParams(0, orders.length, 0)
        : buildParams(0, 0, funds.length);
      const res = await apiRequest<HawalaPayment[]>(`/api/hawala?${params.toString()}`);
      if (res.success) {
        if (kind === 'payments') {
          const rows = Array.isArray(res.data) ? res.data : [];
          setPayments((prev) => [...prev, ...rows.filter((r) => !prev.some((x) => x.id === r.id))]);
          if (res.total !== undefined && res.total !== null) setPaymentsTotal(Number(res.total));
        } else if (kind === 'orders') {
          const rows: HawalaOrder[] = Array.isArray(res.orders) ? res.orders : [];
          setOrders((prev) => [...prev, ...rows.filter((r) => !prev.some((x) => x.id === r.id))]);
          if (res.orders_total !== undefined && res.orders_total !== null) setOrdersTotal(Number(res.orders_total));
        } else {
          const rows: ClientFund[] = Array.isArray(res.funds) ? res.funds : [];
          setFunds((prev) => [...prev, ...rows.filter((r) => !prev.some((x) => x.id === r.id))]);
          if (res.funds_total !== undefined && res.funds_total !== null) setFundsTotal(Number(res.funds_total));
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

  const submitPayment = async (e: React.FormEvent) => {
    e.preventDefault();
    setPaymentError(null);
    setSuccessMessage(null);

    if (!paymentForm.sender_name.trim()) {
      setPaymentError('Enter the sender name (the person who sent money from Saudi Arabia).');
      focusField('hawala-payment-sender');
      return;
    }
    if (!paymentForm.receiver_name.trim()) {
      setPaymentError('Enter the receiver name (the person being paid here).');
      focusField('hawala-payment-receiver');
      return;
    }
    const mobileDigits = paymentForm.receiver_mobile.replace(/\D/g, '');
    if (mobileDigits.length < 10) {
      setPaymentError('Enter a valid receiver mobile number, e.g. 03001234567.');
      focusField('hawala-payment-mobile');
      return;
    }
    if (paymentForm.receiver_cnic.trim() && !isValidCnic(paymentForm.receiver_cnic)) {
      setPaymentError('Receiver CNIC must be 13 digits, e.g. 35202-1234567-1, or leave it empty.');
      focusField('hawala-payment-cnic');
      return;
    }
    const amount = Number(paymentForm.amount);
    if (!amount || amount <= 0) {
      setPaymentError('Enter the amount paid to the receiver.');
      focusField('hawala-payment-amount');
      return;
    }

    const payload = {
      sender_name: paymentForm.sender_name.trim(),
      receiver_name: paymentForm.receiver_name.trim(),
      receiver_mobile: paymentForm.receiver_mobile.trim(),
      receiver_cnic: paymentForm.receiver_cnic.trim() ? formatCnic(paymentForm.receiver_cnic) : undefined,
      amount,
      payment_date: todayKarachi(),
      note: paymentForm.note.trim() || undefined,
    };

    setIsSavingPayment(true);
    try {
      const key = idempotencyKeyFor(paymentIdempotencyRef, payload, 'hawala-payment');
      const res = await apiRequest('/api/hawala/payments', {
        method: 'POST',
        headers: { 'Idempotency-Key': key },
        body: JSON.stringify(payload),
      });
      if (res.success) {
        paymentIdempotencyRef.current = null;
        setShowPaymentModal(false);
        setPaymentForm({ sender_name: '', receiver_name: '', receiver_mobile: '', receiver_cnic: '', amount: '', note: '' });
        setSuccessMessage(res.message || 'Wadi-AL-Maidan Group payment recorded.');
        fetchData(true);
      } else {
        setPaymentError(res.message || 'Could not record the Wadi-AL-Maidan Group payment. Please check the details and try again.');
      }
    } catch (err: any) {
      setPaymentError(err?.message || 'Could not record the Wadi-AL-Maidan Group payment. Please try again.');
    } finally {
      setIsSavingPayment(false);
    }
  };

  const submitFund = async (e: React.FormEvent) => {
    e.preventDefault();
    setFundError(null);
    setSuccessMessage(null);

    const amount = Number(fundForm.amount);
    if (!amount || amount <= 0) {
      setFundError('Enter the amount received from the client.');
      focusField('hawala-fund-amount');
      return;
    }
    if (!fundForm.fund_date) {
      setFundError('Select the date the client money was received.');
      focusField('hawala-fund-date');
      return;
    }

    const payload = {
      type: fundForm.type,
      amount,
      method: fundForm.method,
      fund_date: fundForm.fund_date,
      note: fundForm.note.trim() || undefined,
    };

    setIsSavingFund(true);
    try {
      const key = idempotencyKeyFor(fundIdempotencyRef, payload, 'hawala-fund');
      const res = await apiRequest('/api/hawala/funds', {
        method: 'POST',
        headers: { 'Idempotency-Key': key },
        body: JSON.stringify(payload),
      });
      if (res.success) {
        fundIdempotencyRef.current = null;
        setShowFundModal(false);
        setFundForm({ type: 'ADVANCE', amount: '', method: 'Cash', fund_date: todayKarachi(), note: '' });
        setSuccessMessage(res.message || 'Client money recorded.');
        fetchData(true);
      } else {
        setFundError(res.message || 'Could not record the client money. Please check the details and try again.');
      }
    } catch (err: any) {
      setFundError(err?.message || 'Could not record the client money. Please try again.');
    } finally {
      setIsSavingFund(false);
    }
  };


  const orderTotal = orderForm.receivers.reduce((sum, r) => sum + (Number(r.amount) || 0), 0);

  const updateReceiverRow = (index: number, field: string, value: string) => {
    setOrderForm((prev) => ({
      ...prev,
      receivers: prev.receivers.map((r, i) => (i === index ? { ...r, [field]: value } : r)),
    }));
    setOrderError(null);
  };

  const submitOrder = async (e: React.FormEvent) => {
    e.preventDefault();
    setOrderError(null);
    setSuccessMessage(null);

    if (!orderForm.sender_name.trim()) {
      setOrderError('Enter the sender name (the person who sent money from Saudi Arabia).');
      focusField('hawala-order-sender');
      return;
    }
    if (!orderForm.order_date) {
      setOrderError('Select the order date.');
      focusField('hawala-order-date');
      return;
    }
    for (let i = 0; i < orderForm.receivers.length; i++) {
      const r = orderForm.receivers[i];
      if (!r.name.trim()) {
        setOrderError(`Enter receiver ${i + 1} name.`);
        focusField(`hawala-order-receiver-${i}-name`);
        return;
      }
      if (r.mobile.replace(/\D/g, '').length < 10) {
        setOrderError(`Enter a valid mobile number for receiver ${i + 1} (${r.name.trim()}), e.g. 03001234567.`);
        focusField(`hawala-order-receiver-${i}-mobile`);
        return;
      }
      if (r.cnic.trim() && !isValidCnic(r.cnic)) {
        setOrderError(`Enter a valid 13-digit CNIC for receiver ${i + 1} (${r.name.trim()}), e.g. 35202-1234567-1, or leave it blank.`);
        focusField(`hawala-order-receiver-${i}-cnic`);
        return;
      }
      if (!Number(r.amount) || Number(r.amount) <= 0) {
        setOrderError(`Enter the amount for receiver ${i + 1} (${r.name.trim()}).`);
        focusField(`hawala-order-receiver-${i}-amount`);
        return;
      }
    }

    const payload = {
      sender_name: orderForm.sender_name.trim(),
      order_date: orderForm.order_date,
      note: orderForm.note.trim() || undefined,
      receivers: orderForm.receivers.map((r) => ({
        name: r.name.trim(),
        mobile: r.mobile.trim(),
        cnic: r.cnic.trim() ? formatCnic(r.cnic) : undefined,
        address: r.address.trim() || undefined,
        amount: Number(r.amount),
      })),
    };

    setIsSavingOrder(true);
    try {
      const key = idempotencyKeyFor(orderIdempotencyRef, payload, 'hawala-order');
      const res = await apiRequest('/api/hawala/orders', {
        method: 'POST',
        headers: { 'Idempotency-Key': key },
        body: JSON.stringify(payload),
      });
      if (res.success) {
        orderIdempotencyRef.current = null;
        setShowOrderModal(false);
        setOrderForm({ sender_name: '', order_date: todayKarachi(), note: '', receivers: [emptyReceiverRow()] });
        setSuccessMessage(res.message || 'Wadi-AL-Maidan Group order recorded.');
        fetchData(true);
      } else {
        setOrderError(res.message || 'Could not record the Wadi-AL-Maidan Group order. Please check the details and try again.');
      }
    } catch (err: any) {
      setOrderError(err?.message || 'Could not record the Wadi-AL-Maidan Group order. Please try again.');
    } finally {
      setIsSavingOrder(false);
    }
  };

  // Tick opens the CNIC confirm modal first (proof of who received
  // the cash); confirming pays from the open shift. Untick (ADMIN)
  // reverses directly. On failure the checkbox stays as it was
  // (state comes from the server list).
  const toggleReceiver = async (receiver: OrderReceiver, order?: HawalaOrder) => {
    if (togglingReceiverId !== null || isPayingReceiver) return;
    if (receiver.status === 'PENDING') {
      setOrdersError(null);
      setSuccessMessage(null);
      setPayError(null);
      // Prefill a known full CNIC (ADMIN). A masked one (cashier)
      // stays blank: leaving it blank uses the recorded CNIC.
      setPayCnic(receiver.receiver_cnic && !receiver.receiver_cnic.includes('*')
        ? receiver.receiver_cnic
        : '');
      setPayCnicChangeConfirmed(false);
      setPayTarget({
        ...receiver,
        payment_method: order?.payment_method ?? 'CASH',
        payment_account_number: order?.payment_account_number ?? null,
      });
      return;
    }
    if (!isAdmin) return;
    setOrdersError(null);
    setSuccessMessage(null);
    setTogglingReceiverId(receiver.id);
    try {
      const res = await apiRequest(
        `/api/hawala/receivers/${receiver.id}/unpay`,
        { method: 'POST', body: JSON.stringify({}) }
      );
      if (res.success) {
        setSuccessMessage(res.message || 'Receiver is Pending again.');
        await fetchData(true);
      } else {
        setOrdersError(res.message || 'Could not update this receiver. Please try again.');
      }
    } catch (err: any) {
      setOrdersError(err?.message || 'Could not update this receiver. Please try again.');
    } finally {
      setTogglingReceiverId(null);
    }
  };

  const submitPayReceiver = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!payTarget) return;
    const recordedMasked = !!payTarget.receiver_cnic?.includes('*');
    if (!payCnic.trim() && !recordedMasked) {
      setPayError(`Enter the receiver CNIC for ${payTarget.receiver_name} before paying, e.g. 35202-1234567-1. The CNIC is the proof this person received the money.`);
      focusField('hawala-pay-cnic');
      return;
    }
    if (payCnic.trim() && !isValidCnic(payCnic)) {
      setPayError(`Enter a valid 13-digit CNIC for ${payTarget.receiver_name}, e.g. 35202-1234567-1. The receiver stays Pending until the CNIC is recorded.`);
      focusField('hawala-pay-cnic');
      return;
    }
    setPayError(null);
    setIsPayingReceiver(true);
    try {
      const payPayload = payCnic.trim()
        ? { cnic: formatCnic(payCnic), ...(payCnicChangeConfirmed ? { cnic_change_confirmed: true } : {}) }
        : {};
      const res = await apiRequest(`/api/hawala/receivers/${payTarget.id}/pay`, {
        method: 'POST',
        headers: {
          'Idempotency-Key': idempotencyKeyFor(
            payReceiverIdempotencyRef,
            { receiver_id: payTarget.id, ...payPayload },
            'hawala-receiver-pay'
          ),
        },
        body: JSON.stringify(payPayload),
      });
      if (res.success) {
        payReceiverIdempotencyRef.current = null;
        setPayTarget(null);
        setPayCnic('');
        setPayCnicChangeConfirmed(false);
        setSuccessMessage(res.message || 'Receiver marked Paid.');
        await fetchData(true);
      } else {
        setPayError(res.message || 'Could not mark this receiver Paid. Please try again.');
      }
    } catch (err: any) {
      setPayError(err?.message || 'Could not mark this receiver Paid. Please try again.');
    } finally {
      setIsPayingReceiver(false);
    }
  };

  const submitVoidOrder = async () => {
    if (!voidOrderTarget) return;
    setOrdersError(null);
    setSuccessMessage(null);
    setIsVoidingOrder(true);
    try {
      const res = await apiRequest(`/api/hawala/orders/${voidOrderTarget.id}/void`, {
        method: 'POST',
        body: JSON.stringify({}),
      });
      if (res.success) {
        setVoidOrderTarget(null);
        setSuccessMessage(res.message || 'Wadi-AL-Maidan Group order voided.');
        fetchData(true);
      } else {
        setVoidOrderTarget(null);
        setOrdersError(res.message || 'Could not void this Wadi-AL-Maidan Group order.');
      }
    } catch (err: any) {
      setVoidOrderTarget(null);
      setOrdersError(err?.message || 'Could not void this Wadi-AL-Maidan Group order.');
    } finally {
      setIsVoidingOrder(false);
    }
  };

  const submitVoid = async () => {
    if (!voidTarget) return;
    setVoidError(null);
    setSuccessMessage(null);
    setIsVoiding(true);
    try {
      const res = await apiRequest(`/api/hawala/payments/${voidTarget.id}/void`, {
        method: 'POST',
        body: JSON.stringify({}),
      });
      if (res.success) {
        setVoidTarget(null);
        setSuccessMessage(res.message || 'Wadi-AL-Maidan Group payment voided.');
        fetchData(true);
      } else {
        setVoidError(res.message || 'Could not void this Wadi-AL-Maidan Group payment.');
      }
    } catch (err: any) {
      setVoidError(err?.message || 'Could not void this Wadi-AL-Maidan Group payment.');
    } finally {
      setIsVoiding(false);
    }
  };

  // BIZ-16: ADMIN reversal of a wrong client fund entry.
  const reverseFund = async (fund: ClientFund, reason: string) => {
    setPageError(null);
    setSuccessMessage(null);
    try {
      const res = await apiRequest(`/api/hawala/funds/${fund.id}/reverse`, {
        method: 'POST',
        body: JSON.stringify({ reason: reason.trim() }),
      });
      if (res.success) {
        setSuccessMessage(res.message || 'Client fund entry reversed.');
        fetchData();
      } else {
        setPageError(res.message || 'Could not reverse this client fund entry.');
      }
    } catch (err: any) {
      setPageError(err?.message || 'Could not reverse this client fund entry.');
    }
  };

  const inputClass =
    'w-full min-w-0 px-3 py-2.5 bg-white border border-stone-300 rounded-lg text-sm text-stone-900 placeholder-stone-400 focus:outline-none focus:border-amber-600 focus:ring-2 focus:ring-amber-600/20';
  const labelClass = 'block text-xs font-bold text-stone-700 mb-1';
  // BIZ-17: one client for the whole shop — the balance that
  // matters is GLOBAL across branches; branch figures are activity.
  // M-16: global figures are ADMIN-only; a cashier only receives
  // available_to_pay (the payout ceiling), never the global position.
  const globalBalance = summary.global_client_balance ?? null;
  const availableToPay = summary.available_to_pay ?? Math.max(0, globalBalance ?? 0);
  const receivable = (globalBalance ?? 0) < 0;

  return (
    <div className="flex-1 w-full min-w-0 overflow-x-hidden box-border p-3 sm:p-6 lg:p-8 bg-stone-50 overflow-y-auto space-y-4">
      {/* Header */}
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div className="min-w-0">
          <h1 className="text-xl lg:text-2xl font-black text-stone-900 tracking-tight flex items-center gap-2">
            <ArrowLeftRight className="w-6 h-6 text-amber-600 shrink-0" />
            <span>Wadi-AL-Maidan Group</span>
          </h1>
          <p className="text-xs text-stone-600 mt-0.5">
            Money sent from Saudi Arabia is paid to the receiver here from shop cash. The client settles later, or keeps advance money with the shop.
          </p>
        </div>
        <div className="flex flex-wrap gap-2">
          <button
            type="button"
            onClick={() => { setOrderError(null); setShowOrderModal(true); }}
            className="shrink-0 whitespace-nowrap inline-flex items-center gap-1.5 px-3.5 py-2 bg-emerald-700 hover:bg-emerald-800 text-white rounded-lg text-xs font-bold shadow-xs transition-colors"
          >
            <ClipboardList className="w-4 h-4" />
            <span>New Order</span>
          </button>
          <button
            type="button"
            onClick={() => { setPaymentError(null); setShowPaymentModal(true); }}
            className="shrink-0 whitespace-nowrap inline-flex items-center gap-1.5 px-3.5 py-2 bg-amber-700 hover:bg-amber-800 text-white rounded-lg text-xs font-bold shadow-xs transition-colors"
          >
            <Plus className="w-4 h-4" />
            <span>Pay Receiver</span>
          </button>
          <button
            type="button"
            onClick={() => { setFundError(null); setShowFundModal(true); }}
            className="shrink-0 whitespace-nowrap inline-flex items-center gap-1.5 px-3.5 py-2 bg-stone-900 hover:bg-stone-800 text-white rounded-lg text-xs font-bold shadow-xs transition-colors"
          >
            <HandCoins className="w-4 h-4" />
            <span>Client Money</span>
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

      {/* Date filter: cards + lists follow it; global balance stays global */}
      <div className="bg-white border border-stone-200 rounded-xl p-3 space-y-2 min-w-0">
        <div className="flex flex-wrap items-center gap-2">
          <span className="text-xs font-black text-stone-700 shrink-0">Date Filter</span>
          {([
            ['today', 'Today'],
            ['week', 'This Week'],
            ['month', 'This Month'],
            ['all', 'All'],
            ['custom', 'Custom Dates'],
          ] as const).map(([value, label]) => (
            <button
              key={value}
              type="button"
              onClick={() => applyPreset(value)}
              className={`shrink-0 whitespace-nowrap px-3 py-1.5 rounded-lg text-xs font-bold border transition-colors ${
                datePreset === value
                  ? 'bg-amber-700 text-white border-amber-700'
                  : 'bg-white text-stone-700 border-stone-300 hover:bg-stone-50'
              }`}
            >
              {label}
            </button>
          ))}
          {datePreset !== 'all' && (
            <span className="text-[11px] font-semibold text-stone-500">
              Showing {dateFrom || '...'} to {dateTo || '...'} — global client balance below does not change with dates.
            </span>
          )}
        </div>
        {datePreset === 'custom' && (
          <div className="flex flex-wrap gap-2">
            <label className="flex items-center gap-2 text-xs font-bold text-stone-700">
              From
              <input
                type="date"
                aria-label="Date from"
                value={dateFrom}
                max={dateTo || undefined}
                onChange={(e) => setDateFrom(e.target.value)}
                className="min-w-0 px-3 py-2 bg-white border border-stone-300 rounded-lg text-xs font-semibold focus:outline-none focus:ring-2 focus:ring-amber-600/30"
              />
            </label>
            <label className="flex items-center gap-2 text-xs font-bold text-stone-700">
              To
              <input
                type="date"
                aria-label="Date to"
                value={dateTo}
                min={dateFrom || undefined}
                onChange={(e) => setDateTo(e.target.value)}
                className="min-w-0 px-3 py-2 bg-white border border-stone-300 rounded-lg text-xs font-semibold focus:outline-none focus:ring-2 focus:ring-amber-600/30"
              />
            </label>
            {dateFrom && dateTo && dateFrom > dateTo && (
              <span role="alert" className="text-[11px] font-bold text-rose-700 self-center">
                Start date must be on or before end date.
              </span>
            )}
          </div>
        )}
      </div>

      {/* Summary */}
      <div className="grid grid-cols-2 lg:grid-cols-4 gap-2 sm:gap-3 min-w-0">
        <div className="bg-white border border-stone-200 rounded-xl p-3">
          <span className="block text-[11px] uppercase font-bold text-stone-500">Paid Out — {periodLabel} ({summary.payments_count} payments)</span>
          <span className="text-lg font-black text-stone-900">{rs(summary.total_paid_out)}</span>
        </div>
        <div className="bg-white border border-stone-200 rounded-xl p-3">
          <span className="block text-[11px] uppercase font-bold text-stone-500">
            {isAdmin
              ? (receivable ? 'Receivable from Client (Global)' : 'Advance Balance — Client Money with Shop (Global)')
              : 'Client Balance Available to Pay'}
          </span>
          <span className={`text-lg font-black ${isAdmin && receivable ? 'text-rose-700' : 'text-emerald-700'}`}>
            {rs(isAdmin ? Math.abs(globalBalance ?? 0) : availableToPay)}
          </span>
          <span className="block text-[11px] text-stone-500">
            {isAdmin
              ? 'One client for all branches — this balance is global. Branch figures show branch activity only.'
              : 'You may pay out up to this balance. Above it, an ADMIN must pay.'}
          </span>
        </div>
        <div className="bg-white border border-stone-200 rounded-xl p-3">
          <span className="block text-[11px] uppercase font-bold text-stone-500">Received from Client — {periodLabel}</span>
          <span className="text-lg font-black text-emerald-700">{rs(summary.total_received_from_client)}</span>
          <span className="block text-[11px] text-stone-500">
            Advance {rs(summary.total_advance)} · Settlement {rs(summary.total_settlement)}
          </span>
        </div>
        <div className="bg-white border border-stone-200 rounded-xl p-3">
          <span className="block text-[11px] uppercase font-bold text-stone-500">Paid Out — {periodLabel}</span>
          <span className="text-lg font-black text-stone-900">{rs(summary.range_paid_out ?? summary.total_paid_out)}</span>
        </div>
        <div className="bg-white border border-stone-200 rounded-xl p-3">
          <span className="block text-[11px] uppercase font-bold text-stone-500">Orders — {periodLabel}</span>
          <span className="text-lg font-black text-stone-900">{summary.total_orders_count}</span>
        </div>
        <div className="bg-white border border-stone-200 rounded-xl p-3">
          <span className="block text-[11px] uppercase font-bold text-stone-500">Order Amount — {periodLabel}</span>
          <span className="text-lg font-black text-stone-900">{rs(summary.total_orders_amount)}</span>
        </div>
        <div className="bg-white border border-stone-200 rounded-xl p-3">
          <span className="block text-[11px] uppercase font-bold text-stone-500">Paid to Receivers — {periodLabel} ({summary.order_receivers_paid_count})</span>
          <span className="text-lg font-black text-emerald-700">{rs(summary.order_paid_out)}</span>
        </div>
        <div className="bg-white border border-stone-200 rounded-xl p-3">
          <span className="block text-[11px] uppercase font-bold text-stone-500">Pending Receivers — {periodLabel} ({summary.pending_receivers_count})</span>
          <span className="text-lg font-black text-amber-700">{rs(summary.pending_receivers_amount)}</span>
        </div>
      </div>

      {isAdmin && <HawalaFormAdmin onChanged={() => fetchData(true)} />}

      {isAdmin && <RiyalSection dateFrom={dateFrom} dateTo={dateTo} />}

      {/* Filters */}
      <div className="flex flex-wrap gap-2">
        <input
          type="search"
          aria-label="Search orders and payments by sender, receiver or mobile"
          placeholder="Search sender, receiver or mobile..."
          value={search}
          onChange={(e) => setSearch(e.target.value)}
          className="flex-1 min-w-[200px] px-3 py-2 bg-white border border-stone-300 rounded-lg text-xs focus:outline-none focus:ring-2 focus:ring-amber-600/30"
        />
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
      </div>


      {/* Orders with receiver checklist */}
      <div className="bg-white rounded-xl border border-stone-200 shadow-xs overflow-hidden">
        <div className="p-4 bg-[#ead9bd] border-b border-amber-300/70 border-l-4 border-l-amber-700 text-stone-900">
          <h2 className="font-bold text-sm">Wadi-AL-Maidan Group Orders</h2>
          <p className="text-[11px] text-stone-500">
            One order, many receivers. Tick the checkbox when the person is paid and enter their CNIC as proof — Cash orders go out of your open drawer shift; Bank/JazzCash/Easypaisa orders need no shift and move no drawer cash.
          </p>
        </div>
        {ordersError && (
          <div role="alert" className="m-3 p-3.5 rounded-lg bg-red-50 border border-red-200 text-red-800 text-xs font-semibold flex items-start gap-2">
            <AlertCircle className="w-4 h-4 shrink-0 mt-0.5" />
            <span>{ordersError}</span>
          </div>
        )}
        {orders.length === 0 ? (
          <div className="py-10 text-center text-stone-400 text-xs px-4">
            {debouncedSearch
              ? `No Wadi-AL-Maidan Group orders match "${debouncedSearch}". Clear the search to see all orders.`
              : 'No Wadi-AL-Maidan Group orders yet. Use the New Order button when one order has money for several people.'}
          </div>
        ) : (
          <div className="divide-y divide-stone-200">
            {orders.map((order) => (
              <div key={order.id} className={`p-3 sm:p-4 space-y-2 ${order.status === 'VOID' ? 'opacity-50' : ''}`}>
                <div className="flex flex-wrap items-start justify-between gap-2">
                  <div className="min-w-0">
                    <p className="text-sm font-black text-stone-900">
                      {order.sender_name}
                      {order.sender_mobile && (
                        <span className="ml-2 text-xs font-bold text-stone-500">{order.sender_mobile}</span>
                      )}
                      <span className="ml-2 text-xs font-bold text-stone-500">{order.order_date}</span>
                      {order.status === 'VOID' && (
                        <span className="ml-2 px-2 py-0.5 rounded text-[11px] font-bold bg-stone-200 text-stone-600">VOID</span>
                      )}
                    </p>
                    <p className="text-[11px] text-stone-500">
                      Order total {rs(order.total_amount)} · Paid {order.paid_count}/{order.receivers_count} ({rs(order.paid_amount)})
                      {order.pending_count > 0 && <> · Pending {order.pending_count} ({rs(order.pending_amount)})</>}
                      {order.note && <> · {order.note}</>}
                    </p>
                    <p className="text-[11px] font-semibold text-stone-600">
                      Payment: {paymentMethodLabel(order.payment_method)}
                      {order.payment_method && order.payment_method !== 'CASH' && order.payment_account_number
                        ? ` · ${order.payment_account_number}` : ''}
                    </p>
                    {isAdmin && order.has_proof && (
                      <div className="mt-1.5">
                        <ProofPicture endpoint={`/api/hawala/orders/${order.id}/proof`} label={`Proof picture for order #${order.id}`} />
                      </div>
                    )}
                  </div>
                  {isAdmin && order.status === 'ACTIVE' && order.paid_count === 0 && (
                    <button
                      type="button"
                      onClick={() => setVoidOrderTarget(order)}
                      className="shrink-0 whitespace-nowrap inline-flex items-center gap-1 px-2.5 py-1.5 border border-rose-300 text-rose-700 hover:bg-rose-50 rounded-lg text-[11px] font-bold transition-colors"
                    >
                      <Ban className="w-3.5 h-3.5" />
                      <span>Void Order</span>
                    </button>
                  )}
                </div>
                <ul className="space-y-1.5">
                  {(Array.isArray(order.receivers) ? order.receivers : []).map((r) => {
                    const paid = r.status === 'PAID';
                    const disabled =
                      togglingReceiverId !== null ||
                      order.status === 'VOID' ||
                      r.status === 'VOID' ||
                      (paid && !isAdmin);
                    return (
                      <li
                        key={r.id}
                        className={`flex items-start gap-2.5 rounded-lg border px-3 py-2.5 ${
                          paid ? 'bg-emerald-50 border-emerald-200' : 'bg-white border-stone-200'
                        }`}
                      >
                        <input
                          type="checkbox"
                          checked={paid}
                          disabled={disabled}
                          onChange={() => toggleReceiver(r, order)}
                          aria-label={`Mark ${r.receiver_name} as paid`}
                          className="mt-0.5 h-5 w-5 shrink-0 accent-emerald-700"
                        />
                        <div className="min-w-0 flex-1">
                          <p className="text-xs font-bold text-stone-900">
                            {r.receiver_name}
                            <span className="ml-2 font-semibold text-stone-500">{r.receiver_mobile}</span>
                          </p>
                          {r.receiver_address && (
                            <p className="text-[11px] text-stone-500">{r.receiver_address}</p>
                          )}
                          {r.receiver_cnic && (
                            <p className="text-[11px] text-stone-500">CNIC {r.receiver_cnic}</p>
                          )}
                          {paid && (
                            <p className="text-[11px] font-semibold text-emerald-700 inline-flex items-center gap-1">
                              <CheckCircle2 className="w-3.5 h-3.5" />
                              Paid{r.paid_at ? ` · ${r.paid_at.slice(0, 10)}` : ''}
                              {r.paid_by_name ? ` · by ${r.paid_by_name}` : ''}
                            </p>
                          )}
                        </div>
                        <div className="shrink-0 text-right space-y-1">
                          <span className="block whitespace-nowrap text-xs font-black text-stone-900">{rs(r.amount)}</span>
                          {paid && (
                            <button
                              type="button"
                              onClick={() => setReceipt({
                                receipt_no: `HWL-O${order.id}-R${r.id}`,
                                status: r.status,
                                title: 'Wadi-AL-Maidan Group Payment Receipt',
                                sender_name: order.sender_name,
                                sender_mobile: order.sender_mobile,
                                payment_method: order.payment_method,
                                payment_account_number: order.payment_account_number,
                                receiver_name: r.receiver_name,
                                receiver_mobile: r.receiver_mobile,
                                receiver_cnic: r.receiver_cnic,
                                amount: r.amount,
                                date_time: r.paid_at || order.order_date,
                                paid_by: r.paid_by_name,
                                branch_id: order.branch_id,
                                branch_name: order.branch_name,
                                note: order.note,
                              })}
                              className="inline-flex items-center gap-1 px-2 py-1 border border-stone-300 text-stone-700 hover:bg-stone-50 rounded-lg text-[11px] font-bold"
                            >
                              <Printer className="w-3.5 h-3.5" /> Receipt
                            </button>
                          )}
                        </div>
                      </li>
                    );
                  })}
                </ul>
              </div>
            ))}
          </div>
        )}
      {ordersTotal !== null && orders.length < ordersTotal && (
        <div className="p-3 border-t border-stone-200 flex flex-wrap items-center justify-between gap-2">
          <span className="text-[11px] text-stone-500">Showing {orders.length} of {ordersTotal}</span>
          <button type="button" onClick={() => loadMore('orders')} disabled={loadingMore === 'orders'}
            className="px-4 py-2 bg-amber-700 hover:bg-amber-800 disabled:opacity-50 text-white rounded-lg text-xs font-bold">
            {loadingMore === 'orders' ? 'Loading...' : 'Load More'}
          </button>
        </div>
      )}
      </div>

      {/* Payments list */}
      <div className="bg-white rounded-xl border border-stone-200 shadow-xs overflow-hidden">
        <div className="p-4 bg-[#ead9bd] border-b border-amber-300/70 border-l-4 border-l-amber-700 text-stone-900">
          <h2 className="font-bold text-sm">Payments to Receivers</h2>
          <p className="text-[11px] text-stone-500">Every Wadi-AL-Maidan Group payout from shop cash, newest first.</p>
        </div>
        {isLoading && payments.length === 0 ? (
          <div className="py-12 text-center text-stone-400 text-xs">
            <RefreshCw className="w-6 h-6 animate-spin mx-auto mb-2 text-amber-600" />
            Loading Wadi-AL-Maidan Group record...
          </div>
        ) : payments.length === 0 ? (
          <div className="py-10 text-center text-stone-400 text-xs px-4">
            {debouncedSearch
              ? `No Wadi-AL-Maidan Group payments match "${debouncedSearch}". Clear the search to see all payments.`
              : 'No Wadi-AL-Maidan Group payments yet. When money arrives from Saudi Arabia, record the payout with the Pay Receiver button.'}
          </div>
        ) : (
          <div className="overflow-x-auto">
            <table className="w-full min-w-[820px] text-left border-collapse text-xs">
              <thead>
                <tr className="bg-stone-50 text-stone-600 font-bold uppercase border-b border-stone-200 text-[11px] tracking-wider">
                  <th className="py-3 px-4">Date</th>
                  <th className="py-3 px-4">Sender (Saudi Arabia)</th>
                  <th className="py-3 px-4">Receiver</th>
                  <th className="py-3 px-4">Note</th>
                  <th className="py-3 px-4 text-right">Amount</th>
                  <th className="py-3 px-4">Status</th>
                  <th className="py-3 px-4 text-right">Action</th>
                </tr>
              </thead>
              <tbody>
                {payments.map((p) => (
                  <tr key={p.id} className={`border-b border-stone-100 ${p.status === 'VOID' ? 'opacity-50' : ''}`}>
                    <td className="py-3 px-4 whitespace-nowrap">{p.payment_date}</td>
                    <td className="py-3 px-4 font-semibold text-stone-900">{p.sender_name}</td>
                    <td className="py-3 px-4">
                      <span className="font-semibold text-stone-900">{p.receiver_name}</span>
                      <span className="block text-stone-500">{p.receiver_mobile}</span>
                      {p.receiver_cnic && <span className="block text-stone-500">CNIC {p.receiver_cnic}</span>}
                    </td>
                    <td className="py-3 px-4 text-stone-500">{p.note || '—'}</td>
                    <td className="py-3 px-4 text-right font-black text-stone-900">{rs(p.amount)}</td>
                    <td className="py-3 px-4">
                      <span className={`px-2 py-0.5 rounded text-[11px] font-bold ${p.status === 'VOID' ? 'bg-stone-200 text-stone-600' : 'bg-emerald-100 text-emerald-800'}`}>
                        {p.status}
                      </span>
                    </td>
                    <td className="py-3 px-4 text-right">
                      <div className="flex items-center justify-end gap-1.5">
                        {p.status === 'ACTIVE' && (
                          <button
                            type="button"
                            onClick={() => setReceipt({
                              receipt_no: `HWL-P${p.id}`,
                              status: p.status === 'ACTIVE' ? 'PAID' : p.status,
                              title: 'Wadi-AL-Maidan Group Payment Receipt',
                              sender_name: p.sender_name,
                              receiver_name: p.receiver_name,
                              receiver_mobile: p.receiver_mobile,
                              receiver_cnic: p.receiver_cnic,
                              amount: p.amount,
                              date_time: p.created_at || p.payment_date,
                              paid_by: p.created_by_name,
                              branch_id: p.branch_id,
                              branch_name: p.branch_name,
                              note: p.note,
                            })}
                            className="shrink-0 whitespace-nowrap inline-flex items-center gap-1 px-2.5 py-1.5 border border-stone-300 text-stone-700 hover:bg-stone-50 rounded-lg text-[11px] font-bold transition-colors"
                          >
                            <Printer className="w-3.5 h-3.5" />
                            <span>Receipt</span>
                          </button>
                        )}
                        {isAdmin && p.status === 'ACTIVE' && (
                          <button
                            type="button"
                            onClick={() => { setVoidError(null); setVoidTarget(p); }}
                            className="shrink-0 whitespace-nowrap inline-flex items-center gap-1 px-2.5 py-1.5 border border-rose-300 text-rose-700 hover:bg-rose-50 rounded-lg text-[11px] font-bold transition-colors"
                          >
                            <Ban className="w-3.5 h-3.5" />
                            <span>Void</span>
                          </button>
                        )}
                      </div>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      {paymentsTotal !== null && payments.length < paymentsTotal && (
        <div className="p-3 border-t border-stone-200 flex flex-wrap items-center justify-between gap-2">
          <span className="text-[11px] text-stone-500">Showing {payments.length} of {paymentsTotal}</span>
          <button type="button" onClick={() => loadMore('payments')} disabled={loadingMore === 'payments'}
            className="px-4 py-2 bg-amber-700 hover:bg-amber-800 disabled:opacity-50 text-white rounded-lg text-xs font-bold">
            {loadingMore === 'payments' ? 'Loading...' : 'Load More'}
          </button>
        </div>
      )}
      </div>

      {/* Client funds */}
      <div className="bg-white rounded-xl border border-stone-200 shadow-xs overflow-hidden">
        <div className="p-4 bg-[#ead9bd] border-b border-amber-300/70 border-l-4 border-l-amber-700 text-stone-900">
          <h2 className="font-bold text-sm">Client Money Received</h2>
          <p className="text-[11px] text-stone-500">Advance kept with the shop and settlements sent by the client, newest first.</p>
        </div>
        {funds.length === 0 ? (
          <div className="py-10 text-center text-stone-400 text-xs px-4">No client money received yet.</div>
        ) : (
          <div className="overflow-x-auto">
            <table className="w-full min-w-[640px] text-left border-collapse text-xs">
              <thead>
                <tr className="bg-stone-50 text-stone-600 font-bold uppercase border-b border-stone-200 text-[11px] tracking-wider">
                  <th className="py-3 px-4">Date</th>
                  <th className="py-3 px-4">Type</th>
                  <th className="py-3 px-4">Method</th>
                  <th className="py-3 px-4">Note</th>
                  <th className="py-3 px-4 text-right">Amount</th>
                  <th className="py-3 px-4 text-right">Action</th>
                </tr>
              </thead>
              <tbody>
                {funds.map((f) => (
                  <tr key={f.id} className="border-b border-stone-100">
                    <td className="py-3 px-4 whitespace-nowrap">{f.fund_date}</td>
                    <td className="py-3 px-4">
                      <span className={`px-2 py-0.5 rounded text-[11px] font-bold ${f.type === 'ADVANCE' ? 'bg-amber-100 text-amber-800' : 'bg-emerald-100 text-emerald-800'}`}>
                        {f.type === 'ADVANCE' ? 'Advance' : 'Settlement'}
                      </span>
                    </td>
                    <td className="py-3 px-4">{f.method}</td>
                    <td className="py-3 px-4 text-stone-500">
                      {f.status === 'REVERSED'
                        ? `Reversed${f.reversal_reason ? `: ${f.reversal_reason}` : ''}`
                        : (f.note || '—')}
                    </td>
                    <td className={`py-3 px-4 text-right font-black ${f.status === 'REVERSED' ? 'text-stone-400 line-through' : 'text-emerald-700'}`}>{rs(f.amount)}</td>
                    <td className="py-3 px-4 text-right">
                      {isAdmin && f.status !== 'REVERSED' && (
                        <button
                          type="button"
                          onClick={() => setReverseFundTarget(f)}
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
      {fundsTotal !== null && funds.length < fundsTotal && (
        <div className="p-3 border-t border-stone-200 flex flex-wrap items-center justify-between gap-2">
          <span className="text-[11px] text-stone-500">Showing {funds.length} of {fundsTotal}</span>
          <button type="button" onClick={() => loadMore('funds')} disabled={loadingMore === 'funds'}
            className="px-4 py-2 bg-amber-700 hover:bg-amber-800 disabled:opacity-50 text-white rounded-lg text-xs font-bold">
            {loadingMore === 'funds' ? 'Loading...' : 'Load More'}
          </button>
        </div>
      )}
      </div>


      {/* ================= MODAL: NEW ORDER ================= */}
      {showOrderModal && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-stone-900/60 backdrop-blur-xs p-4">
          <div className="bg-white rounded-xl shadow-2xl max-w-lg w-full max-h-[90dvh] overflow-y-auto p-5 space-y-4">
            <div className="flex items-start justify-between gap-3">
              <div>
                <h3 className="text-base font-bold text-stone-900">New Wadi-AL-Maidan Group Order</h3>
                <p className="text-[11px] text-stone-500">
                  Add every receiver with name, mobile, address and amount. CNIC is optional now but required when you pay them. No cash moves now — tick each receiver later when you pay them.
                </p>
              </div>
              <button
                type="button"
                onClick={() => setShowOrderModal(false)}
                className="shrink-0 text-stone-400 hover:text-stone-900"
                aria-label="Close"
              >
                <X className="w-5 h-5" />
              </button>
            </div>

            <form onSubmit={submitOrder} className="space-y-3" noValidate>
              <div>
                <label htmlFor="hawala-order-sender" className={labelClass}>
                  Sender Name (Saudi Arabia) <span className="text-rose-600 font-black">*</span>
                </label>
                <input
                  id="hawala-order-sender"
                  type="text"
                  autoComplete="name"
                  placeholder="e.g. Muhammad Ahmad"
                  value={orderForm.sender_name}
                  onChange={(e) => { setOrderForm({ ...orderForm, sender_name: e.target.value }); setOrderError(null); }}
                  className={inputClass}
                />
              </div>

              <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                  <label htmlFor="hawala-order-date" className={labelClass}>
                    Order Date <span className="text-rose-600 font-black">*</span>
                  </label>
                  <input
                    id="hawala-order-date"
                    type="date"
                    max={todayKarachi()}
                    value={orderForm.order_date}
                    onChange={(e) => { setOrderForm({ ...orderForm, order_date: e.target.value }); setOrderError(null); }}
                    className={inputClass}
                  />
                </div>
                <div>
                  <label htmlFor="hawala-order-note" className={labelClass}>Note (optional)</label>
                  <input
                    id="hawala-order-note"
                    type="text"
                    placeholder="e.g. Token / reference number"
                    value={orderForm.note}
                    onChange={(e) => { setOrderForm({ ...orderForm, note: e.target.value }); setOrderError(null); }}
                    className={inputClass}
                  />
                </div>
              </div>

              <div className="space-y-3">
                <p className="text-xs font-bold text-stone-700">
                  Receivers <span className="text-rose-600 font-black">*</span>
                </p>
                {orderForm.receivers.map((r, i) => (
                  <div key={i} className="rounded-lg border border-stone-200 bg-stone-50 p-3 space-y-2">
                    <div className="flex items-center justify-between gap-2">
                      <span className="text-[11px] font-black uppercase text-stone-500">Receiver {i + 1}</span>
                      {orderForm.receivers.length > 1 && (
                        <button
                          type="button"
                          onClick={() => {
                            setOrderForm({ ...orderForm, receivers: orderForm.receivers.filter((_, j) => j !== i) });
                            setOrderError(null);
                          }}
                          className="shrink-0 whitespace-nowrap inline-flex items-center gap-1 px-2 py-1 border border-rose-300 text-rose-700 hover:bg-rose-50 rounded-lg text-[11px] font-bold"
                          aria-label={`Remove receiver ${i + 1}`}
                        >
                          <Trash2 className="w-3.5 h-3.5" />
                          <span>Remove</span>
                        </button>
                      )}
                    </div>
                    <div>
                      <label htmlFor={`hawala-order-receiver-${i}-name`} className={labelClass}>
                        Receiver Name <span className="text-rose-600 font-black">*</span>
                      </label>
                      <input
                        id={`hawala-order-receiver-${i}-name`}
                        type="text"
                        autoComplete="name"
                        placeholder="Person who will receive cash here"
                        value={r.name}
                        onChange={(e) => updateReceiverRow(i, 'name', e.target.value)}
                        className={inputClass}
                      />
                    </div>
                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-2">
                      <div>
                        <label htmlFor={`hawala-order-receiver-${i}-mobile`} className={labelClass}>
                          Mobile Number <span className="text-rose-600 font-black">*</span>
                        </label>
                        <input
                          id={`hawala-order-receiver-${i}-mobile`}
                          type="tel"
                          inputMode="tel"
                          autoComplete="tel"
                          placeholder="03001234567"
                          value={r.mobile}
                          onChange={(e) => updateReceiverRow(i, 'mobile', e.target.value)}
                          className={inputClass}
                        />
                      </div>
                      <div>
                        <label htmlFor={`hawala-order-receiver-${i}-amount`} className={labelClass}>
                          Amount (Rs.) <span className="text-rose-600 font-black">*</span>
                        </label>
                        <input
                          id={`hawala-order-receiver-${i}-amount`}
                          type="number"
                          min="1"
                          step="any"
                          inputMode="decimal"
                          placeholder="e.g. 50000"
                          value={r.amount}
                          onChange={(e) => updateReceiverRow(i, 'amount', e.target.value)}
                          className={inputClass}
                        />
                      </div>
                    </div>
                    <div>
                      <label htmlFor={`hawala-order-receiver-${i}-cnic`} className={labelClass}>CNIC (optional, required at payment)</label>
                      <input
                        id={`hawala-order-receiver-${i}-cnic`}
                        type="text"
                        inputMode="numeric"
                        autoComplete="off"
                        placeholder="35202-1234567-1"
                        value={r.cnic}
                        onChange={(e) => updateReceiverRow(i, 'cnic', formatCnic(e.target.value))}
                        className={inputClass}
                      />
                    </div>
                    <div>
                      <label htmlFor={`hawala-order-receiver-${i}-address`} className={labelClass}>Address (optional)</label>
                      <input
                        id={`hawala-order-receiver-${i}-address`}
                        type="text"
                        autoComplete="street-address"
                        placeholder="Village / area, city"
                        value={r.address}
                        onChange={(e) => updateReceiverRow(i, 'address', e.target.value)}
                        className={inputClass}
                      />
                    </div>
                  </div>
                ))}
                <button
                  type="button"
                  onClick={() => {
                    setOrderForm({ ...orderForm, receivers: [...orderForm.receivers, emptyReceiverRow()] });
                    setOrderError(null);
                  }}
                  className="shrink-0 whitespace-nowrap inline-flex items-center gap-1.5 px-3 py-2 border border-stone-300 bg-white text-stone-700 rounded-lg text-xs font-bold hover:bg-stone-50"
                >
                  <Plus className="w-4 h-4" />
                  <span>Add Receiver</span>
                </button>
              </div>

              <div className="flex flex-wrap items-center justify-between gap-2 rounded-lg bg-stone-900 text-white px-3.5 py-2.5">
                <span className="text-xs font-bold">Order Total ({orderForm.receivers.length} receiver{orderForm.receivers.length === 1 ? '' : 's'})</span>
                <span className="text-base font-black">{rs(orderTotal)}</span>
              </div>

              {orderError && (
                <div role="alert" className="p-3 bg-rose-50 border border-rose-200 rounded-lg text-rose-800 text-xs font-semibold flex items-start gap-2">
                  <AlertCircle className="w-4 h-4 shrink-0 mt-0.5" />
                  <span>{orderError}</span>
                </div>
              )}

              <div className="flex flex-wrap justify-end gap-2 pt-2">
                <button
                  type="button"
                  onClick={() => setShowOrderModal(false)}
                  className="shrink-0 whitespace-nowrap px-4 py-2 border border-stone-300 text-stone-700 rounded-lg text-xs font-semibold hover:bg-stone-50"
                >
                  Cancel
                </button>
                <button
                  type="submit"
                  disabled={isSavingOrder}
                  className="shrink-0 whitespace-nowrap px-4 py-2 bg-emerald-700 hover:bg-emerald-800 disabled:opacity-60 text-white rounded-lg text-xs font-bold"
                >
                  {isSavingOrder ? 'Saving...' : 'Save Order'}
                </button>
              </div>
            </form>
          </div>
        </div>
      )}

      {/* ================= MODAL: PAY RECEIVER CNIC CONFIRM ================= */}
      {payTarget && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-stone-900/60 backdrop-blur-xs p-4">
          <div className="bg-white rounded-xl shadow-2xl max-w-md w-full max-h-[90dvh] overflow-y-auto p-5 space-y-4">
            <div className="flex items-start justify-between gap-3">
              <div>
                <h3 className="text-base font-bold text-stone-900">Pay {payTarget.receiver_name} — {rs(payTarget.amount)}</h3>
                <p className="text-[11px] text-stone-500">
                  {payTarget.payment_method && payTarget.payment_method !== 'CASH'
                    ? <>Pay via {paymentMethodLabel(payTarget.payment_method)}
                        {payTarget.payment_account_number ? ` · ${payTarget.payment_account_number}` : ''}.
                        No open drawer shift is needed and no drawer cash moves.
                        Enter the receiver CNIC as proof this person received the money.</>
                    : 'Cash goes out of your open drawer shift. Enter the receiver CNIC as proof this person received the money.'}
                </p>
              </div>
              <button
                type="button"
                onClick={() => { setPayTarget(null); setPayError(null); }}
                className="shrink-0 text-stone-400 hover:text-stone-900"
                aria-label="Close"
              >
                <X className="w-5 h-5" />
              </button>
            </div>
            <form onSubmit={submitPayReceiver} className="space-y-3" noValidate>
              <div>
                <label htmlFor="hawala-pay-cnic" className={labelClass}>
                  Receiver CNIC <span className="text-rose-600 font-black">*</span>
                </label>
                <input
                  id="hawala-pay-cnic"
                  type="text"
                  inputMode="numeric"
                  autoComplete="off"
                  autoFocus
                  placeholder="35202-1234567-1"
                  value={payCnic}
                  onChange={(e) => { setPayCnic(formatCnic(e.target.value)); setPayError(null); }}
                  className={inputClass}
                />
                {payTarget.receiver_cnic?.includes('*') && (
                  <p className="mt-1 text-[11px] text-stone-500">
                    CNIC already recorded ({payTarget.receiver_cnic}). Leave blank to use it, or enter the full CNIC to update it.
                  </p>
                )}
                {payTarget.receiver_cnic && payCnic.trim() && isValidCnic(payCnic)
                  && (payTarget.receiver_cnic.includes('*') || formatCnic(payCnic) !== payTarget.receiver_cnic) && (
                  <label className="mt-2 flex items-start gap-2 text-[11px] font-semibold text-amber-900 bg-amber-50 border border-amber-200 rounded-lg px-2 py-1.5">
                    <input
                      type="checkbox"
                      checked={payCnicChangeConfirmed}
                      onChange={(e) => { setPayCnicChangeConfirmed(e.target.checked); setPayError(null); }}
                      className="mt-0.5"
                    />
                    <span>
                      If this CNIC is different from the recorded CNIC ({payTarget.receiver_cnic}), I confirm the change after checking the receiver identity.
                    </span>
                  </label>
                )}
              </div>
              {payError && (
                <div role="alert" className="p-3 bg-rose-50 border border-rose-200 rounded-lg text-rose-800 text-xs font-semibold flex items-start gap-2">
                  <AlertCircle className="w-4 h-4 shrink-0 mt-0.5" />
                  <span>{payError}</span>
                </div>
              )}
              <div className="flex flex-wrap justify-end gap-2 pt-1">
                <button
                  type="button"
                  onClick={() => { setPayTarget(null); setPayError(null); }}
                  className="shrink-0 whitespace-nowrap px-4 py-2 border border-stone-300 text-stone-700 rounded-lg text-xs font-semibold hover:bg-stone-50"
                >
                  Cancel
                </button>
                <button
                  type="submit"
                  disabled={isPayingReceiver}
                  className="shrink-0 whitespace-nowrap px-4 py-2 bg-emerald-700 hover:bg-emerald-800 disabled:opacity-60 text-white rounded-lg text-xs font-bold"
                >
                  {isPayingReceiver ? 'Paying...' : 'Confirm Payment'}
                </button>
              </div>
            </form>
          </div>
        </div>
      )}

      {/* ================= MODAL: VOID ORDER CONFIRM ================= */}
      {voidOrderTarget && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-stone-900/60 backdrop-blur-xs p-4">
          <div className="bg-white rounded-xl shadow-2xl max-w-md w-full p-5 space-y-4">
            <h3 className="text-base font-bold text-stone-900">Void this Wadi-AL-Maidan Group order?</h3>
            <p className="text-xs text-stone-600">
              Order from {voidOrderTarget.sender_name}, {rs(voidOrderTarget.total_amount)} for {voidOrderTarget.receivers_count} receiver(s).
              No receiver has been paid yet, so voiding only removes the checklist and its pending totals.
            </p>
            <div className="flex flex-wrap justify-end gap-2">
              <button
                type="button"
                onClick={() => setVoidOrderTarget(null)}
                className="shrink-0 whitespace-nowrap px-4 py-2 border border-stone-300 text-stone-700 rounded-lg text-xs font-semibold hover:bg-stone-50"
              >
                Cancel
              </button>
              <button
                type="button"
                onClick={submitVoidOrder}
                disabled={isVoidingOrder}
                className="shrink-0 whitespace-nowrap px-4 py-2 bg-rose-600 hover:bg-rose-700 disabled:opacity-60 text-white rounded-lg text-xs font-bold"
              >
                {isVoidingOrder ? 'Voiding...' : 'Void Order'}
              </button>
            </div>
          </div>
        </div>
      )}


      {/* ================= MODAL: HAWALA RECEIPT ================= */}
      {receipt && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-stone-900/60 backdrop-blur-xs p-4">
          <div className="bg-white rounded-xl shadow-2xl max-w-sm w-full max-h-[90dvh] overflow-y-auto p-5 space-y-4">
            <div data-print-area className="text-stone-900">
              <div className="text-center border-b border-dashed border-stone-300 pb-3">
                <h3 className="text-base font-black">{settings?.store_name || 'Store'}</h3>
                {(() => {
                  // L-15: branch's own address/phone when known, else
                  // the global store settings.
                  const receiptBranch = (Array.isArray(branches) ? branches : []).find((b) => b.id === Number(receipt.branch_id));
                  const addr = receiptBranch?.address || settings?.address;
                  const phone = receiptBranch?.phone || settings?.phone;
                  return (
                    <>
                      {addr && <p className="text-[11px] text-stone-500">{addr}</p>}
                      {phone && <p className="text-[11px] text-stone-500">Phone: {phone}</p>}
                    </>
                  );
                })()}
                <p className="text-xs font-bold mt-1">{receipt.title}</p>
                <p className="text-[11px] font-semibold text-stone-600">
                  Receipt No: {receipt.receipt_no} · Status: {receipt.status}
                </p>
              </div>
              <dl className="text-xs space-y-1.5 py-3">
                <div className="flex justify-between gap-3"><dt className="text-stone-500">Sender</dt><dd className="font-semibold text-right">{receipt.sender_name}</dd></div>
                {receipt.sender_mobile && (
                  <div className="flex justify-between gap-3"><dt className="text-stone-500">Sender Mobile</dt><dd className="font-semibold text-right">{receipt.sender_mobile}</dd></div>
                )}
                {receipt.payment_method && (
                  <div className="flex justify-between gap-3"><dt className="text-stone-500">Payment Method</dt><dd className="font-semibold text-right">{paymentMethodLabel(receipt.payment_method)}{receipt.payment_method !== 'CASH' && receipt.payment_account_number ? ` · ${receipt.payment_account_number}` : ''}</dd></div>
                )}
                <div className="flex justify-between gap-3"><dt className="text-stone-500">Receiver</dt><dd className="font-semibold text-right">{receipt.receiver_name}</dd></div>
                <div className="flex justify-between gap-3"><dt className="text-stone-500">Mobile</dt><dd className="font-semibold text-right">{receipt.receiver_mobile}</dd></div>
                <div className="flex justify-between gap-3"><dt className="text-stone-500">CNIC</dt><dd className="font-semibold text-right">{maskCnic(receipt.receiver_cnic)}</dd></div>
                <div className="flex justify-between gap-3"><dt className="text-stone-500">Date / Time</dt><dd className="font-semibold text-right">{receipt.date_time}</dd></div>
                {receipt.branch_name && (
                  <div className="flex justify-between gap-3"><dt className="text-stone-500">Branch</dt><dd className="font-semibold text-right">{receipt.branch_name}</dd></div>
                )}
                {receipt.paid_by && (
                  <div className="flex justify-between gap-3"><dt className="text-stone-500">Paid by</dt><dd className="font-semibold text-right">{receipt.paid_by}</dd></div>
                )}
              </dl>
              <div className="border-t border-dashed border-stone-300 pt-3 flex justify-between items-center">
                <span className="text-xs font-bold">Amount Paid</span>
                <span className="text-base font-black">{rs(receipt.amount)}</span>
              </div>
              <p className="text-[11px] text-stone-600 mt-1">
                In words: <span className="font-semibold">{amountInWords(receipt.amount)}</span>
              </p>
              <p className="text-center text-[11px] text-stone-500 mt-4">
                Received by: ____________________
              </p>
              <p className="text-center text-[10px] text-stone-400 mt-3">
                Software design and develop by Abbas | WhatsApp: 0307 007 0074
              </p>
            </div>
            <div className="flex flex-wrap justify-end gap-2 no-print">
              <button
                type="button"
                onClick={() => setReceipt(null)}
                className="shrink-0 whitespace-nowrap px-4 py-2 border border-stone-300 text-stone-700 rounded-lg text-xs font-semibold hover:bg-stone-50"
              >
                Close
              </button>
              <button
                type="button"
                onClick={() => window.print()}
                className="shrink-0 whitespace-nowrap inline-flex items-center gap-1.5 px-4 py-2 bg-amber-700 hover:bg-amber-800 text-white rounded-lg text-xs font-bold"
              >
                <Printer className="w-4 h-4" /> Print Receipt
              </button>
            </div>
          </div>
        </div>
      )}

      {/* ================= MODAL: PAY RECEIVER ================= */}
      {showPaymentModal && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-stone-900/60 backdrop-blur-xs p-4">
          <div className="bg-white rounded-xl shadow-2xl max-w-md w-full max-h-[90dvh] overflow-y-auto p-5 space-y-4">
            <div className="flex items-start justify-between gap-3">
              <div>
                <h3 className="text-base font-bold text-stone-900">Pay Receiver — Wadi-AL-Maidan Group Payment</h3>
                <p className="text-[11px] text-stone-500">
                  Cash is paid from your open drawer shift and becomes receivable from the client until settled.
                </p>
              </div>
              <button
                type="button"
                onClick={() => setShowPaymentModal(false)}
                className="shrink-0 text-stone-400 hover:text-stone-900"
                aria-label="Close"
              >
                <X className="w-5 h-5" />
              </button>
            </div>

            <form onSubmit={submitPayment} className="space-y-3" noValidate>
              <div>
                <label htmlFor="hawala-payment-sender" className={labelClass}>
                  Sender Name (Saudi Arabia) <span className="text-rose-600 font-black">*</span>
                </label>
                <input
                  id="hawala-payment-sender"
                  type="text"
                  autoComplete="name"
                  placeholder="e.g. Muhammad Ahmad"
                  value={paymentForm.sender_name}
                  onChange={(e) => { setPaymentForm({ ...paymentForm, sender_name: e.target.value }); setPaymentError(null); }}
                  className={inputClass}
                />
              </div>

              <div>
                <label htmlFor="hawala-payment-receiver" className={labelClass}>
                  Receiver Name <span className="text-rose-600 font-black">*</span>
                </label>
                <input
                  id="hawala-payment-receiver"
                  type="text"
                  autoComplete="name"
                  placeholder="Person being paid here"
                  value={paymentForm.receiver_name}
                  onChange={(e) => { setPaymentForm({ ...paymentForm, receiver_name: e.target.value }); setPaymentError(null); }}
                  className={inputClass}
                />
              </div>

              <div>
                <label htmlFor="hawala-payment-mobile" className={labelClass}>
                  Receiver Mobile Number <span className="text-rose-600 font-black">*</span>
                </label>
                <input
                  id="hawala-payment-mobile"
                  type="tel"
                  inputMode="tel"
                  autoComplete="tel"
                  placeholder="03001234567"
                  value={paymentForm.receiver_mobile}
                  onChange={(e) => { setPaymentForm({ ...paymentForm, receiver_mobile: e.target.value }); setPaymentError(null); }}
                  className={inputClass}
                />
              </div>

              <div>
                <label htmlFor="hawala-payment-cnic" className={labelClass}>
                  Receiver CNIC (optional)
                </label>
                <input
                  id="hawala-payment-cnic"
                  type="text"
                  inputMode="numeric"
                  autoComplete="off"
                  placeholder="35202-1234567-1"
                  value={paymentForm.receiver_cnic}
                  onChange={(e) => { setPaymentForm({ ...paymentForm, receiver_cnic: formatCnic(e.target.value) }); setPaymentError(null); }}
                  className={inputClass}
                />
                <p className="text-[11px] text-stone-500 mt-1">Optional proof that this person received the cash.</p>
              </div>

              <div>
                <label htmlFor="hawala-payment-amount" className={labelClass}>
                  Amount Paid (Rs.) <span className="text-rose-600 font-black">*</span>
                </label>
                <input
                  id="hawala-payment-amount"
                  type="number"
                  min="1"
                  step="any"
                  inputMode="decimal"
                  placeholder="e.g. 50000"
                  value={paymentForm.amount}
                  onChange={(e) => { setPaymentForm({ ...paymentForm, amount: e.target.value }); setPaymentError(null); }}
                  className={inputClass}
                />
                {!isAdmin && (
                  <p className="text-[11px] text-stone-500 mt-1">
                    Client balance available: <span className="font-bold text-stone-700">{rs(availableToPay)}</span>.
                    A cashier can pay only up to this balance; above it an ADMIN must pay.
                  </p>
                )}
              </div>

              <div>
                <label htmlFor="hawala-payment-note" className={labelClass}>Note (optional)</label>
                <input
                  id="hawala-payment-note"
                  type="text"
                  placeholder="e.g. Token / reference number"
                  value={paymentForm.note}
                  onChange={(e) => { setPaymentForm({ ...paymentForm, note: e.target.value }); setPaymentError(null); }}
                  className={inputClass}
                />
              </div>

              {paymentError && (
                <div role="alert" className="p-3 bg-rose-50 border border-rose-200 rounded-lg text-rose-800 text-xs font-semibold flex items-start gap-2">
                  <AlertCircle className="w-4 h-4 shrink-0 mt-0.5" />
                  <span>{paymentError}</span>
                </div>
              )}

              <div className="flex flex-wrap justify-end gap-2 pt-2">
                <button
                  type="button"
                  onClick={() => setShowPaymentModal(false)}
                  className="shrink-0 whitespace-nowrap px-4 py-2 border border-stone-300 text-stone-700 rounded-lg text-xs font-semibold hover:bg-stone-50"
                >
                  Cancel
                </button>
                <button
                  type="submit"
                  disabled={isSavingPayment}
                  className="shrink-0 whitespace-nowrap px-4 py-2 bg-amber-700 hover:bg-amber-800 disabled:opacity-60 text-white rounded-lg text-xs font-bold"
                >
                  {isSavingPayment ? 'Saving...' : 'Pay & Record'}
                </button>
              </div>
            </form>
          </div>
        </div>
      )}

      {/* ================= MODAL: CLIENT MONEY ================= */}
      {showFundModal && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-stone-900/60 backdrop-blur-xs p-4">
          <div className="bg-white rounded-xl shadow-2xl max-w-md w-full max-h-[90dvh] overflow-y-auto p-5 space-y-4">
            <div className="flex items-start justify-between gap-3">
              <div>
                <h3 className="text-base font-bold text-stone-900">Client Money Received</h3>
                <p className="text-[11px] text-stone-500">
                  Advance is client money kept with the shop. Settlement is money sent after payments. Cash goes into your open drawer shift; Bank does not touch the drawer.
                </p>
              </div>
              <button
                type="button"
                onClick={() => setShowFundModal(false)}
                className="shrink-0 text-stone-400 hover:text-stone-900"
                aria-label="Close"
              >
                <X className="w-5 h-5" />
              </button>
            </div>

            <form onSubmit={submitFund} className="space-y-3" noValidate>
              <div>
                <label htmlFor="hawala-fund-type" className={labelClass}>
                  Type <span className="text-rose-600 font-black">*</span>
                </label>
                <select
                  id="hawala-fund-type"
                  value={fundForm.type}
                  onChange={(e) => { setFundForm({ ...fundForm, type: e.target.value }); setFundError(null); }}
                  className={inputClass}
                >
                  <option value="ADVANCE">Advance (kept with shop)</option>
                  <option value="SETTLEMENT">Settlement (sent after payments)</option>
                </select>
              </div>

              <div>
                <label htmlFor="hawala-fund-amount" className={labelClass}>
                  Amount Received (Rs.) <span className="text-rose-600 font-black">*</span>
                </label>
                <input
                  id="hawala-fund-amount"
                  type="number"
                  min="1"
                  step="any"
                  inputMode="decimal"
                  placeholder="e.g. 200000"
                  value={fundForm.amount}
                  onChange={(e) => { setFundForm({ ...fundForm, amount: e.target.value }); setFundError(null); }}
                  className={inputClass}
                />
              </div>

              <div>
                <label htmlFor="hawala-fund-method" className={labelClass}>
                  Received By <span className="text-rose-600 font-black">*</span>
                </label>
                <select
                  id="hawala-fund-method"
                  value={fundForm.method}
                  onChange={(e) => { setFundForm({ ...fundForm, method: e.target.value }); setFundError(null); }}
                  className={inputClass}
                >
                  <option value="Cash">Cash</option>
                  {isAdmin && <option value="Bank">Bank</option>}
                </select>
                {!isAdmin && (
                  <p className="text-[11px] text-stone-500 mt-1">Bank client money can only be recorded by an ADMIN.</p>
                )}
              </div>

              <div>
                <label htmlFor="hawala-fund-date" className={labelClass}>
                  Date Received <span className="text-rose-600 font-black">*</span>
                </label>
                <input
                  id="hawala-fund-date"
                  type="date"
                  max={todayKarachi()}
                  value={fundForm.fund_date}
                  onChange={(e) => { setFundForm({ ...fundForm, fund_date: e.target.value }); setFundError(null); }}
                  className={inputClass}
                />
                {fundForm.method === 'Cash' && (
                  <p className="text-[11px] text-stone-500 mt-1">Cash client money goes into today's drawer, so the date must be today.</p>
                )}
              </div>

              <div>
                <label htmlFor="hawala-fund-note" className={labelClass}>Note (optional)</label>
                <input
                  id="hawala-fund-note"
                  type="text"
                  placeholder="e.g. Advance for December payments"
                  value={fundForm.note}
                  onChange={(e) => { setFundForm({ ...fundForm, note: e.target.value }); setFundError(null); }}
                  className={inputClass}
                />
              </div>

              {fundError && (
                <div role="alert" className="p-3 bg-rose-50 border border-rose-200 rounded-lg text-rose-800 text-xs font-semibold flex items-start gap-2">
                  <AlertCircle className="w-4 h-4 shrink-0 mt-0.5" />
                  <span>{fundError}</span>
                </div>
              )}

              <div className="flex flex-wrap justify-end gap-2 pt-2">
                <button
                  type="button"
                  onClick={() => setShowFundModal(false)}
                  className="shrink-0 whitespace-nowrap px-4 py-2 border border-stone-300 text-stone-700 rounded-lg text-xs font-semibold hover:bg-stone-50"
                >
                  Cancel
                </button>
                <button
                  type="submit"
                  disabled={isSavingFund}
                  className="shrink-0 whitespace-nowrap px-4 py-2 bg-stone-900 hover:bg-stone-800 disabled:opacity-60 text-white rounded-lg text-xs font-bold"
                >
                  {isSavingFund ? 'Saving...' : 'Record Client Money'}
                </button>
              </div>
            </form>
          </div>
        </div>
      )}

      {/* ================= MODAL: VOID CONFIRM ================= */}
      {reverseFundTarget && (
        <ReasonPromptModal
          title="Reverse client fund entry"
          message={`Reverse this ${reverseFundTarget.type === 'ADVANCE' ? 'advance' : 'settlement'} of ${rs(reverseFundTarget.amount)}?`}
          required
          confirmLabel="Reverse"
          onCancel={() => setReverseFundTarget(null)}
          onConfirm={(reason) => { const fund = reverseFundTarget; setReverseFundTarget(null); reverseFund(fund, reason); }}
        />
      )}
      {voidTarget && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-stone-900/60 backdrop-blur-xs p-4">
          <div className="bg-white rounded-xl shadow-2xl max-w-md w-full p-5 space-y-4">
            <h3 className="text-base font-bold text-stone-900">Void this Wadi-AL-Maidan Group payment?</h3>
            <p className="text-xs text-stone-600">
              {rs(voidTarget.amount)} paid to {voidTarget.receiver_name} (sent by {voidTarget.sender_name}) on {voidTarget.payment_date}.
              Voiding puts the cash back into the drawer count and removes it from the client receivable.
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
                {isVoiding ? 'Voiding...' : 'Void Payment'}
              </button>
            </div>
          </div>
        </div>
      )}
    </div>
  );
};
