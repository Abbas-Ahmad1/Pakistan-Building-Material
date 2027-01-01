import React, { useState, useEffect, useRef } from 'react';
import { idempotencyKeyFor, IdempotencyRef } from '../utils/idempotency';
import {
  FileText,
  Boxes,
  Users,
  Truck,
  CreditCard,
  Printer,
  Download,
  TrendingUp,
  TrendingDown,
  AlertCircle,
  RefreshCw,
  MessageCircle,
  Calendar,
  Building2,
} from 'lucide-react';
import { apiRequest } from '../services/api';
import { Customer, Supplier, DailyBranchReport } from '../types';
import { useAuth } from '../context/AuthContext';
import { useSettings } from '../context/SettingsContext';
import { downloadCsv } from '../utils/csv';
import { formatMoney, formatRs as fmtRs, karachiToday, normalizeWhatsAppNumber } from '../utils/format';

// R-11: daily report date defaults to Asia/Karachi today (the
// backend's dating), not the device timezone.
const todayKarachi = karachiToday;


export const BusinessReportsView: React.FC = () => {
  const { user } = useAuth();
  const { settings } = useSettings();
  const isAdmin = (user as any)?.role === 'ADMIN' || (user as any)?.role_name === 'ADMIN';
  const [activeTab, setActiveTab] = useState<'summary' | 'inventory' | 'receivables' | 'payables' | 'price_alerts'>('summary');
  const [isLoading, setIsLoading] = useState(true);
  const [summaryData, setSummaryData] = useState<any>(null);
  const [customersWithDues, setCustomersWithDues] = useState<Customer[]>([]);
  const [suppliersWithDues, setSuppliersWithDues] = useState<Supplier[]>([]);
  const [priceAlerts, setPriceAlerts] = useState<any[]>([]);
  // F-06: backend caps price alerts at 500 and reports the full
  // `total`; keep it so a capped list is never read as complete.
  const [priceAlertsTotal, setPriceAlertsTotal] = useState<number | null>(null);
  // F-06: long report lists render the first 100 rows with an
  // explicit Show-all toggle (data + CSV already hold every row).
  const [showAllLists, setShowAllLists] = useState<Record<string, boolean>>({});
  const listFooter = (key: string, total: number) =>
    total > 100 ? (
      <div className="flex items-center justify-between gap-3 px-4 py-2.5 border-t border-stone-200">
        <span className="text-[11px] text-stone-500">
          Showing <strong className="text-stone-800">{showAllLists[key] ? total : 100}</strong> of{' '}
          <strong className="text-stone-800">{total}</strong> rows
        </span>
        <button
          type="button"
          onClick={() => setShowAllLists((prev) => ({ ...prev, [key]: !prev[key] }))}
          className="px-3 py-1.5 border border-stone-300 hover:bg-stone-50 rounded-lg text-[11px] font-bold"
        >
          {showAllLists[key] ? 'Show fewer' : `Show all ${total}`}
        </button>
      </div>
    ) : null;
  const [alertThreshold, setAlertThreshold] = useState<number>(5.0);
  const [isLoadingAlerts, setIsLoadingAlerts] = useState(false);
  const [errorMessage, setErrorMessage] = useState<string | null>(null);

  // Daily Branch Report (GET /api/reports/daily?date=YYYY-MM-DD).
  // ADMIN receives every branch plus a total row; a cashier receives only
  // their own branch row and total=null.
  const [dailyDate, setDailyDate] = useState<string>(todayKarachi());
  const [dailyReport, setDailyReport] = useState<DailyBranchReport | null>(null);
  const [dailyError, setDailyError] = useState<string | null>(null);
  const [isLoadingDaily, setIsLoadingDaily] = useState(false);

  // `key` is a plain string (not keyof DailyBranchReportTotal) so the
  // refund fields below can be read defensively with ?? 0 even if an
  // older backend omits them. Net Cash Movement reconciles as:
  // checkout_cash_received - void_cash_refund - sales_return_cash_refund
  // + khata_cash_received - supplier_cash_paid
  // - (cash_expenses - bypass_cash_expenses)
  // - paint_card_cash_out + paint_card_claim_cash_received
  // - hawala_cash_out + hawala_client_cash_received
  // (ReportsController::daily), so every cash term must be shown.
  // Bank columns are separate and never enter Net Cash Movement.
  const dailyColumns: { label: string; key: string; money: boolean }[] = [
    { label: 'Sales (Count)', key: 'sales_count', money: false },
    { label: 'Sales Total', key: 'sales_total', money: true },
    { label: 'Checkout Cash Received', key: 'checkout_cash_received', money: true },
    { label: 'Void Cash Refund (−)', key: 'void_cash_refund', money: true },
    { label: 'Sales Return Cash Refund (−)', key: 'sales_return_cash_refund', money: true },
    { label: 'Khata Received', key: 'khata_received', money: true },
    { label: 'Khata Cash Received', key: 'khata_cash_received', money: true },
    { label: 'Supplier Payments Paid', key: 'supplier_payments_paid', money: true },
    { label: 'Supplier Cash Paid', key: 'supplier_cash_paid', money: true },
    { label: 'Expenses Total', key: 'expenses_total', money: true },
    { label: 'Cash Expenses', key: 'cash_expenses', money: true },
    { label: 'Bypass Cash Expenses (not in net)', key: 'bypass_cash_expenses', money: true },
    { label: 'Paint Card Cash Paid (−)', key: 'paint_card_cash_out', money: true },
    { label: 'Paint Claim Cash Received', key: 'paint_card_claim_cash_received', money: true },
    { label: 'Paint Claim Bank Received', key: 'paint_card_claim_bank_received', money: true },
    { label: 'Wadi-AL-Maidan Group Cash Paid (−)', key: 'hawala_cash_out', money: true },
    { label: 'Wadi-AL-Maidan Group Client Cash Received', key: 'hawala_client_cash_received', money: true },
    { label: 'Wadi-AL-Maidan Group Client Bank Received', key: 'hawala_client_bank_received', money: true },
    { label: 'Mazdoor Loading Fee Paid (−)', key: 'loading_fee_cash_out', money: true },
    { label: 'General Udhaar Given (−)', key: 'general_udhaar_cash_out', money: true },
    { label: 'General Udhaar Repaid', key: 'general_udhaar_cash_in', money: true },
    { label: 'Opening Cash', key: 'opening_cash', money: true },
    { label: 'Opening Bank', key: 'opening_bank', money: true },
    { label: 'Net Cash Movement', key: 'net_cash_movement', money: true },
  ];

  const [openingForm, setOpeningForm] = useState({ branch_id: '', account_type: 'CASH', amount: '', notes: '' });
  const openingIdempotencyRef = useRef<IdempotencyRef>(null);
  const [openingMsg, setOpeningMsg] = useState<string | null>(null);
  const saveOpeningBalance = async () => {
    setOpeningMsg(null);
    const openingPayload = {
      branch_id: Number(openingForm.branch_id),
      account_type: openingForm.account_type,
      amount: Number(openingForm.amount),
      balance_date: dailyDate,
      notes: openingForm.notes || undefined,
    };
    const res = await apiRequest('/api/opening-balances', {
      method: 'POST',
      headers: {
        'Idempotency-Key': idempotencyKeyFor(openingIdempotencyRef, openingPayload, 'opening-balance'),
      },
      body: JSON.stringify(openingPayload),
    });
    if (res.success) {
      openingIdempotencyRef.current = null;
      setOpeningMsg('Opening balance saved.');
      fetchDailyReport(dailyDate);
    } else {
      setOpeningMsg(res.message || 'Opening balance could not be saved.');
    }
  };

  const dailySeqRef = useRef(0);
  const fetchDailyReport = async (date: string) => {
    const seq = ++dailySeqRef.current;
    setIsLoadingDaily(true);
    try {
      const res = await apiRequest<DailyBranchReport>(`/api/reports/daily?date=${date}`);
      if (seq !== dailySeqRef.current) return;
      if (res.success && res.data) {
        setDailyReport(res.data);
        setDailyError(null);
      } else {
        setDailyReport(null);
        setDailyError(res.message || 'Failed to load the daily branch report.');
      }
    } catch (err) {
      console.error('Error fetching daily branch report:', err);
      setDailyReport(null);
      setDailyError('Failed to load the daily branch report.');
    } finally {
      if (seq === dailySeqRef.current) setIsLoadingDaily(false);
    }
  };

  useEffect(() => {
    fetchDailyReport(dailyDate);
  }, [dailyDate]);

  const fetchReports = async () => {
    setIsLoading(true);
    try {
      // Backend shapes:
      //  GET /api/reports/summary -> { today, this_month,
      //    financials: { total_receivables, total_payables },
      //    inventory: { out_of_stock, low_stock, total_items } }
      //  GET /api/inventory/summary -> { total_products, total_units,
      //    total_cost_value, total_retail_value, potential_profit, ... }
      //  Customers with dues: /api/customers?balance_filter=due
      const [sumRes, invRes, custRes, supRes, alertRes] = await Promise.all([
        apiRequest<any>('/api/reports/summary'),
        apiRequest<any>('/api/inventory/summary'),
        apiRequest<Customer[]>('/api/customers?balance_filter=due'),
        apiRequest<Supplier[]>('/api/suppliers?has_payable=true'),
        apiRequest<any[]>(`/api/reports/price-change-alerts?threshold=${alertThreshold}`),
      ]);

      const errors: string[] = [];
      if (sumRes.success && sumRes.data) {
        setSummaryData({
          ...sumRes.data,
          valuation: invRes.success && invRes.data ? invRes.data : null,
        });
      } else {
        errors.push(sumRes.message || 'Failed to load report summary.');
      }
      if (!invRes.success) errors.push(invRes.message || 'Failed to load inventory valuation.');
      if (custRes.success && Array.isArray(custRes.data)) {
        setCustomersWithDues(custRes.data);
      } else if (!custRes.success) {
        errors.push(custRes.message || 'Failed to load receivables.');
      }
      if (supRes.success && Array.isArray(supRes.data)) {
        setSuppliersWithDues(supRes.data);
      } else if (!supRes.success) {
        errors.push(supRes.message || 'Failed to load payables.');
      }
      if (alertRes.success && Array.isArray(alertRes.data)) {
        setPriceAlerts(alertRes.data);
        setPriceAlertsTotal(
          alertRes.total !== undefined && alertRes.total !== null ? Number(alertRes.total) : null
        );
      } else if (!alertRes.success) {
        errors.push(alertRes.message || 'Failed to load price change alerts.');
      }
      setErrorMessage(errors.length ? errors.join(' ') : null);
    } catch (err) {
      console.error('Error fetching business reports:', err);
      setErrorMessage('Failed to load business reports.');
    } finally {
      setIsLoading(false);
    }
  };

  const alertsSeqRef = useRef(0);
  const fetchPriceAlerts = async (thresh: number) => {
    const seq = ++alertsSeqRef.current;
    setIsLoadingAlerts(true);
    try {
      const res = await apiRequest<any[]>(`/api/reports/price-change-alerts?threshold=${thresh}`);
      if (seq !== alertsSeqRef.current) return;
      if (res.success && Array.isArray(res.data)) {
        setPriceAlerts(res.data);
        setPriceAlertsTotal(
          res.total !== undefined && res.total !== null ? Number(res.total) : null
        );
      } else {
        setErrorMessage(res.message || 'Failed to load price change alerts.');
      }
    } catch (err) {
      console.error('Error fetching price alerts:', err);
      setErrorMessage('Failed to load price change alerts.');
    } finally {
      if (seq === alertsSeqRef.current) setIsLoadingAlerts(false);
    }
  };

  useEffect(() => {
    fetchReports();
  }, []);

  // Shared CSV helper: RFC-4180 quoting + formula-injection defence.
  const exportCSV = (filename: string, rows: (string | number)[][], headers: string[]) =>
    downloadCsv(filename, headers, rows);

  const handleExportReceivables = () => {
    const headers = ['Customer Name', 'Phone', 'Address', 'Credit Limit', 'Outstanding Due (Rs.)'];
    const rows = customersWithDues.map((c) => [
      c.name,
      c.phone || '',
      c.address || '',
      c.credit_limit || 0,
      c.outstanding_balance || 0,
    ]);
    exportCSV('Customer_Receivables_Udhaar_Ledger', rows, headers);
  };

  const handleExportPayables = () => {
    const headers = ['Supplier Name', 'Company', 'Phone', 'Payable Balance (Rs.)'];
    const rows = suppliersWithDues.map((s) => [
      s.name,
      s.company,
      s.phone,
      s.payable_balance || 0,
    ]);
    exportCSV('Supplier_Payables_Factory_Dues', rows, headers);
  };

  const handleExportPriceAlerts = () => {
    const headers = [
      'Product Name',
      'SKU',
      'Previous Cost (Rs.)',
      'Current Cost (Rs.)',
      'Cost Change (%)',
      'Selling Price (Rs.)',
      'Gross Margin (%)',
      'Pricing Mode',
      'Auto Update',
      'Last Cost Update',
    ];
    const rows = priceAlerts.map((p) => [
      p.name,
      p.sku,
      p.previous_cost || p.current_cost,
      p.current_cost,
      (Number(p.cost_change_percent) || 0).toFixed(2),
      p.selling_price,
      (Number(p.current_margin_percent) || 0).toFixed(2),
      p.pricing_mode || 'FIXED',
      p.auto_price_update ? 'YES' : 'NO',
      p.last_cost_update || 'N/A',
    ]);
    exportCSV(`Price_Cost_Change_Alerts_Threshold_${alertThreshold}pct`, rows, headers);
  };

  return (
    <div data-print-area="business-report" className="flex-1 p-3 sm:p-6 lg:p-8 bg-stone-50 overflow-y-auto space-y-6 print:p-0 print:bg-white print:overflow-visible">
      {/* Header */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
          <h1 className="text-xl lg:text-2xl font-black text-stone-900 tracking-tight flex items-center space-x-2">
            <span>Business Reports & Financial Statements</span>
          </h1>
          <p className="text-xs text-stone-600 mt-0.5">
            Inventory capital valuation, market credit recovery and supplier payables — all branches, current balances unless a date is shown. Long lists show the first 100 rows with a Show-all option; CSV export includes every loaded row.
          </p>
        </div>

        <div className="flex items-center space-x-2 print:hidden">
          <button
            type="button"
            onClick={() => window.print()}
            className="inline-flex items-center space-x-1.5 px-3 py-2 bg-stone-100 hover:bg-stone-200 text-stone-700 rounded-lg text-xs font-bold transition-colors"
          >
            <Printer className="w-4 h-4" />
            <span>Print Report</span>
          </button>
        </div>
      </div>

      {/* Tabs */}
      <div className="flex border-b border-stone-200 bg-white rounded-t-xl px-4 pt-3 space-x-4 text-xs font-bold print:hidden">
        <button
          type="button"
          onClick={() => setActiveTab('summary')}
          className={`pb-3 border-b-2 flex items-center space-x-1.5 transition-colors ${
            activeTab === 'summary'
              ? 'border-amber-600 text-amber-700'
              : 'border-transparent text-stone-500 hover:text-stone-800'
          }`}
        >
          <FileText className="w-4 h-4" />
          <span>Executive Overview</span>
        </button>

        <button
          type="button"
          onClick={() => setActiveTab('inventory')}
          className={`pb-3 border-b-2 flex items-center space-x-1.5 transition-colors ${
            activeTab === 'inventory'
              ? 'border-amber-600 text-amber-700'
              : 'border-transparent text-stone-500 hover:text-stone-800'
          }`}
        >
          <Boxes className="w-4 h-4" />
          <span>Stock Valuation</span>
        </button>

        <button
          type="button"
          onClick={() => setActiveTab('receivables')}
          className={`pb-3 border-b-2 flex items-center space-x-1.5 transition-colors ${
            activeTab === 'receivables'
              ? 'border-amber-600 text-amber-700'
              : 'border-transparent text-stone-500 hover:text-stone-800'
          }`}
        >
          <Users className="w-4 h-4" />
          <span>Market Receivables (Udhaar)</span>
        </button>

        <button
          type="button"
          onClick={() => setActiveTab('payables')}
          className={`pb-3 border-b-2 flex items-center space-x-1.5 transition-colors ${
            activeTab === 'payables'
              ? 'border-amber-600 text-amber-700'
              : 'border-transparent text-stone-500 hover:text-stone-800'
          }`}
        >
          <Truck className="w-4 h-4" />
          <span>Supplier Payables</span>
        </button>

        <button
          type="button"
          onClick={() => {
            setActiveTab('price_alerts');
            fetchPriceAlerts(alertThreshold);
          }}
          className={`pb-3 border-b-2 flex items-center space-x-1.5 transition-colors ${
            activeTab === 'price_alerts'
              ? 'border-amber-600 text-amber-700'
              : 'border-transparent text-stone-500 hover:text-stone-800'
          }`}
        >
          <TrendingUp className="w-4 h-4" />
          <span>Cost Shift & Margin Alerts</span>
          {priceAlerts.length > 0 && (
            <span className="ml-1 px-1.5 py-0.2 bg-amber-100 text-amber-800 rounded-full text-[11px] font-bold">
              {priceAlertsTotal ?? priceAlerts.length}
            </span>
          )}
        </button>
      </div>

      {errorMessage && (
        <div className="p-3.5 rounded-lg bg-red-50 border border-red-200 text-red-800 text-xs font-semibold flex items-center space-x-2">
          <AlertCircle className="w-4 h-4 shrink-0" />
          <span>{errorMessage}</span>
        </div>
      )}

      {isLoading ? (
        <div className="p-12 text-center text-stone-400 bg-white rounded-b-xl border border-t-0 border-stone-200">
          <RefreshCw className="w-6 h-6 animate-spin mx-auto mb-2 text-amber-600" />
          Generating reports...
        </div>
      ) : summaryData ? (
        <div className="space-y-6">
          {/* TAB 1: EXECUTIVE OVERVIEW */}
          {activeTab === 'summary' && (
            <div className="space-y-6">
              {/* Top 4 Stat Panels */}
              <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                <div className="p-4 bg-white rounded-xl border border-stone-200 shadow-xs">
                  <span className="text-xs font-bold text-stone-500 uppercase tracking-wider">
                    Total Inventory Cost Capital
                  </span>
                  <div className="mt-2 text-2xl font-black text-stone-900">
                    Rs. {formatMoney(summaryData.valuation?.total_cost_value)}
                  </div>
                  <span className="text-[11px] text-stone-500">
                    {Number(summaryData.valuation?.total_products) || 0} Active SKUs in Warehouse
                  </span>
                </div>

                <div className="p-4 bg-white rounded-xl border border-stone-200 shadow-xs">
                  <span className="text-xs font-bold text-stone-500 uppercase tracking-wider">
                    Total Retail Valuation
                  </span>
                  <div className="mt-2 text-2xl font-black text-amber-700">
                    Rs. {formatMoney(summaryData.valuation?.total_retail_value)}
                  </div>
                  <span
                    className={`text-[11px] font-bold ${
                      (Number(summaryData.valuation?.potential_profit) || 0) < 0
                        ? 'text-rose-700'
                        : 'text-emerald-600'
                    }`}
                  >
                    {(Number(summaryData.valuation?.potential_profit) || 0) > 0 ? '+' : ''}Rs.{' '}
                    {formatMoney(summaryData.valuation?.potential_profit)} Gross Potential
                  </span>
                </div>

                <div className="p-4 bg-white rounded-xl border border-stone-200 shadow-xs">
                  <span className="text-xs font-bold text-stone-500 uppercase tracking-wider">
                    Contractor Receivables
                  </span>
                  <div className="mt-2 text-2xl font-black text-amber-700">
                    Rs. {formatMoney(summaryData.financials?.total_receivables)}
                  </div>
                  <span className="text-[11px] text-stone-500">
                    {customersWithDues.length} contractors with outstanding khata · current derived balance (bill dues + opening remainders, all branches)
                  </span>
                </div>

                <div className="p-4 bg-white rounded-xl border border-stone-200 shadow-xs">
                  <span className="text-xs font-bold text-stone-500 uppercase tracking-wider">
                    Supplier Factory Payables
                  </span>
                  <div className="mt-2 text-2xl font-black text-rose-700">
                    Rs. {formatMoney(summaryData.financials?.total_payables)}
                  </div>
                  <span className="text-[11px] text-stone-500">
                    {suppliersWithDues.length} factories to be paid · current derived balance (purchase dues + opening remainders, all branches)
                  </span>
                </div>
              </div>

              {/* Today / This Month (from /api/reports/summary) */}
              <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                {[
                  { title: "Today's Sales", d: summaryData.today },
                  { title: "This Month's Sales", d: summaryData.this_month },
                ].map((panel) => (
                  <div key={panel.title} className="bg-white p-5 rounded-xl border border-stone-200 shadow-xs">
                    <h3 className="text-xs font-bold text-stone-700 uppercase tracking-wider mb-1 flex items-center space-x-2">
                      <CreditCard className="w-4 h-4 text-stone-500" />
                      <span>{panel.title}</span>
                    </h3>
                    <p className="text-[11px] text-stone-500 mb-4">
                      Event-period basis: bills in their sale period (loading fee excluded), returns/voids in the period recorded. Collected is the current paid amount on those bills.
                    </p>
                    <div className="space-y-3">
                      {[
                        ['Invoices', `${Number(panel.d?.invoices_count) || 0}`],
                        ['Revenue', `Rs. ${formatMoney(panel.d?.revenue)}`],
                        ['Collected (Paid)', `Rs. ${formatMoney(panel.d?.paid)}`],
                        ['Gross Profit', `Rs. ${formatMoney(panel.d?.gross_profit)}`],
                      ].map(([label, value]) => (
                        <div
                          key={label}
                          className="flex justify-between items-center p-3 bg-stone-50 rounded-lg text-xs"
                        >
                          <div className="font-bold text-stone-800">{label}</div>
                          <span className="font-black text-stone-900">{value}</span>
                        </div>
                      ))}
                    </div>
                  </div>
                ))}
              </div>

              {/* Daily Branch Report */}
              <div className="bg-white rounded-xl border border-stone-200 shadow-xs overflow-hidden">
                <div className="p-4 bg-stone-50 border-b border-stone-200 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                  <div>
                    <h3 className="font-bold text-xs text-stone-800 flex items-center space-x-1.5">
                      <Building2 className="w-4 h-4 text-stone-500" />
                      <span>Daily Branch Report</span>
                    </h3>
                    <span className="text-[11px] text-stone-500">
                      Event-dated cash movement per branch for the selected date: sales on sale
                      date, returns/voids/payments/expenses on the date recorded. Net cash is
                      actual cash in minus cash out that date (including paint, Wadi-AL-Maidan,
                      loading and udhaar cash legs); non-cash amounts never enter net cash.
                      Cashier accounts see only their own branch.
                    </span>
                  </div>
                  <div className="flex items-center space-x-2 text-xs">
                    <Calendar className="w-4 h-4 text-stone-400" />
                    <input
                      type="date"
                      value={dailyDate} aria-label="Report date"
                      onChange={(e) => setDailyDate(e.target.value)}
                      className="px-2 py-1.5 bg-white border border-stone-300 rounded text-xs font-semibold focus:outline-none focus:ring-1 focus:ring-amber-500"
                    />
                    <button
                      type="button"
                      onClick={() => fetchDailyReport(dailyDate)}
                      className="p-1.5 bg-stone-200 hover:bg-stone-300 text-stone-700 rounded transition-colors"
                      title="Refresh daily branch report"
                    >
                      <RefreshCw className={`w-3.5 h-3.5 ${isLoadingDaily ? 'animate-spin' : ''}`} />
                    </button>
                  </div>
                </div>

                {isAdmin && (
                  <div className="m-4 p-3 rounded-lg bg-amber-50 border border-amber-200 text-xs flex flex-wrap items-end gap-2">
                    <span className="font-bold text-stone-700 w-full">Opening Cash/Bank Balance (fresh start, register se)</span>
                    <select value={openingForm.branch_id} onChange={(e) => setOpeningForm({ ...openingForm, branch_id: e.target.value })} className="px-2 py-1.5 bg-white border border-stone-300 rounded">
                      <option value="">Select branch</option>
                      {(dailyReport?.branches || []).filter((b) => b.branch_id).map((b) => (
                        <option key={b.branch_id} value={b.branch_id as number}>{b.branch_name}</option>
                      ))}
                    </select>
                    <select value={openingForm.account_type} onChange={(e) => setOpeningForm({ ...openingForm, account_type: e.target.value })} className="px-2 py-1.5 bg-white border border-stone-300 rounded">
                      <option value="CASH">Cash</option>
                      <option value="BANK">Bank</option>
                    </select>
                    <input type="number" min="0" step="any" placeholder="Amount" value={openingForm.amount} onChange={(e) => setOpeningForm({ ...openingForm, amount: e.target.value })} className="px-2 py-1.5 bg-white border border-stone-300 rounded w-32" />
                    <input type="text" placeholder="Notes (optional)" value={openingForm.notes} onChange={(e) => setOpeningForm({ ...openingForm, notes: e.target.value })} className="px-2 py-1.5 bg-white border border-stone-300 rounded" />
                    <button type="button" onClick={saveOpeningBalance} className="px-3 py-1.5 bg-amber-600 hover:bg-amber-700 text-white font-bold rounded">Save Opening Balance</button>
                    {openingMsg && <span className="font-semibold text-stone-700">{openingMsg}</span>}
                  </div>
                )}

                {dailyError && (
                  <div className="m-4 p-3.5 rounded-lg bg-red-50 border border-red-200 text-red-800 text-xs font-semibold flex items-center space-x-2">
                    <AlertCircle className="w-4 h-4 shrink-0" />
                    <span>{dailyError}</span>
                  </div>
                )}

                <div className="overflow-x-auto">
                  <table className="w-full text-left border-collapse text-xs">
                    <thead>
                      <tr className="bg-stone-100 text-stone-600 font-bold uppercase border-b border-stone-200 text-[11px] tracking-wider">
                        <th className="py-2.5 px-4 whitespace-nowrap">Branch</th>
                        {dailyColumns.map((col) => (
                          <th key={col.key} className="py-2.5 px-4 text-right whitespace-nowrap">
                            {col.label}
                          </th>
                        ))}
                      </tr>
                    </thead>
                    <tbody className="divide-y divide-stone-200">
                      {isLoadingDaily ? (
                        <tr>
                          <td colSpan={dailyColumns.length + 1} className="py-10 text-center text-stone-400">
                            <RefreshCw className="w-5 h-5 animate-spin mx-auto mb-1 text-amber-600" />
                            Loading daily branch report...
                          </td>
                        </tr>
                      ) : !dailyReport || dailyReport.branches.length === 0 ? (
                        <tr>
                          <td colSpan={dailyColumns.length + 1} className="py-10 text-center text-stone-400">
                            {dailyError
                              ? 'Daily branch report could not be loaded for this date.'
                              : 'No daily branch data returned for this date.'}
                          </td>
                        </tr>
                      ) : (
                        dailyReport.branches.map((row, idx) => (
                          <tr key={row.branch_id ?? `unknown-${idx}`} className="hover:bg-stone-50">
                            <td className="py-2.5 px-4 font-bold text-stone-900 whitespace-nowrap">
                              {row.branch_name || 'Branch unknown'}
                              {row.branch_code && (
                                <span className="text-stone-400 font-normal"> ({row.branch_code})</span>
                              )}
                            </td>
                            {dailyColumns.map((col) => (
                              <td
                                key={col.key}
                                className={`py-2.5 px-4 text-right whitespace-nowrap font-mono ${
                                  col.key === 'net_cash_movement'
                                    ? (Number((row as any)[col.key] ?? 0) || 0) < 0
                                      ? 'font-black text-rose-700'
                                      : 'font-black text-emerald-700'
                                    : col.key === 'void_cash_refund' ||
                                        col.key === 'sales_return_cash_refund'
                                      ? 'text-rose-700'
                                      : 'text-stone-700'
                                }`}
                              >
                                {col.money
                                  ? fmtRs((row as any)[col.key] ?? 0)
                                  : Number((row as any)[col.key] ?? 0) || 0}
                              </td>
                            ))}
                          </tr>
                        ))
                      )}
                    </tbody>
                    {dailyReport?.total && (
                      <tfoot>
                        <tr className="bg-amber-50 border-t-2 border-amber-200 font-black text-stone-900">
                          <td className="py-2.5 px-4 whitespace-nowrap">All Branches Total</td>
                          {dailyColumns.map((col) => (
                            <td
                              key={col.key}
                              className={`py-2.5 px-4 text-right whitespace-nowrap font-mono ${
                                col.key === 'net_cash_movement'
                                  ? (Number((dailyReport.total as any)?.[col.key] ?? 0) || 0) < 0
                                    ? 'text-rose-700'
                                    : 'text-emerald-700'
                                  : col.key === 'void_cash_refund' ||
                                      col.key === 'sales_return_cash_refund'
                                    ? 'text-rose-700'
                                    : ''
                              }`}
                            >
                              {col.money
                                ? fmtRs((dailyReport.total as any)?.[col.key] ?? 0)
                                : Number((dailyReport.total as any)?.[col.key] ?? 0) || 0}
                            </td>
                          ))}
                        </tr>
                      </tfoot>
                    )}
                  </table>
                </div>
              </div>
            </div>
          )}

          {/* TAB 2: INVENTORY VALUATION */}
          {activeTab === 'inventory' && (
            <div className="bg-white p-6 rounded-xl border border-stone-200 shadow-xs space-y-4">
              <div className="flex justify-between items-center">
                <div>
                  <h3 className="text-sm font-black text-stone-900">Inventory Capital & Potential Margin</h3>
                  <p className="text-xs text-stone-500">
                    Valuation based on actual factory purchase cost vs retail counter prices.
                  </p>
                </div>
              </div>

              <div className="grid grid-cols-1 sm:grid-cols-3 gap-4 pt-2">
                <div className="p-4 bg-stone-50 border border-stone-200 rounded-lg">
                  <span className="text-[11px] uppercase font-bold text-stone-500">Tied-Up Cost Capital</span>
                  <div className="text-xl font-black text-stone-900 mt-1">
                    Rs. {formatMoney(summaryData.valuation?.total_cost_value)}
                  </div>
                  <span className="text-[11px] text-stone-400">Actual money invested in stock</span>
                </div>

                <div className="p-4 bg-stone-50 border border-stone-200 rounded-lg">
                  <span className="text-[11px] uppercase font-bold text-stone-500">Total Retail Value</span>
                  <div className="text-xl font-black text-amber-700 mt-1">
                    Rs. {formatMoney(summaryData.valuation?.total_retail_value)}
                  </div>
                  <span className="text-[11px] text-stone-400">Expected counter sales realization</span>
                </div>

                <div
                  className={`p-4 border rounded-lg ${
                    (Number(summaryData.valuation?.potential_profit) || 0) < 0
                      ? 'bg-rose-50 border-rose-200'
                      : 'bg-emerald-50 border-emerald-200'
                  }`}
                >
                  <span
                    className={`text-[11px] uppercase font-bold ${
                      (Number(summaryData.valuation?.potential_profit) || 0) < 0
                        ? 'text-rose-700'
                        : 'text-emerald-700'
                    }`}
                  >
                    Projected Margin
                  </span>
                  <div
                    className={`text-xl font-black mt-1 ${
                      (Number(summaryData.valuation?.potential_profit) || 0) < 0
                        ? 'text-rose-800'
                        : 'text-emerald-800'
                    }`}
                  >
                    Rs. {formatMoney(summaryData.valuation?.potential_profit)}
                  </div>
                  <span
                    className={`text-[11px] ${
                      (Number(summaryData.valuation?.potential_profit) || 0) < 0
                        ? 'text-rose-700 font-semibold'
                        : 'text-emerald-600'
                    }`}
                  >
                    {(Number(summaryData.valuation?.potential_profit) || 0) < 0
                      ? 'Retail value below cost at current prices'
                      : 'Unrealized retail gross profit'}
                  </span>
                </div>
              </div>

              <div className="grid grid-cols-1 sm:grid-cols-3 gap-4">
                <div className="p-4 bg-stone-50 border border-stone-200 rounded-lg">
                  <span className="text-[11px] uppercase font-bold text-stone-500">Total Active Items</span>
                  <div className="text-xl font-black text-stone-900 mt-1">
                    {Number(summaryData.inventory?.total_items) || 0}
                  </div>
                </div>
                <div className="p-4 bg-amber-50 border border-amber-200 rounded-lg">
                  <span className="text-[11px] uppercase font-bold text-amber-700">Low Stock Items</span>
                  <div className="text-xl font-black text-amber-800 mt-1">
                    {Number(summaryData.inventory?.low_stock) || 0}
                  </div>
                </div>
                <div className="p-4 bg-rose-50 border border-rose-200 rounded-lg">
                  <span className="text-[11px] uppercase font-bold text-rose-700">Out of Stock Items</span>
                  <div className="text-xl font-black text-rose-800 mt-1">
                    {Number(summaryData.inventory?.out_of_stock) || 0}
                  </div>
                </div>
              </div>
            </div>
          )}

          {/* TAB 3: RECEIVABLES (UDHAAR) */}
          {activeTab === 'receivables' && (
            <div className="bg-white rounded-xl border border-stone-200 shadow-xs overflow-hidden">
              <div className="p-4 bg-stone-50 border-b border-stone-200 flex justify-between items-center">
                <div>
                  <h3 className="font-bold text-xs text-stone-800">
                    Contractors with Outstanding Udhaar ({customersWithDues.length})
                  </h3>
                  <span className="text-[11px] text-stone-500">
                    Total Market Dues: Rs. {formatMoney(summaryData.financials?.total_receivables)}
                  </span>
                </div>

                <button
                  type="button"
                  onClick={handleExportReceivables}
                  className="inline-flex items-center space-x-1 px-3 py-1.5 bg-stone-200 hover:bg-stone-300 text-stone-800 rounded text-xs font-bold transition-colors"
                >
                  <Download className="w-3.5 h-3.5" />
                  <span>Export CSV</span>
                </button>
              </div>

              <div className="overflow-x-auto">
                <table className="w-full text-left border-collapse text-xs">
                  <thead>
                    <tr className="bg-stone-100 text-stone-600 font-bold uppercase border-b border-stone-200 text-[11px]">
                      <th className="py-2.5 px-4">Contractor / Customer</th>
                      <th className="py-2.5 px-4">Phone</th>
                      <th className="py-2.5 px-4">Site Address</th>
                      <th className="py-2.5 px-4 text-right">Credit Limit</th>
                      <th className="py-2.5 px-4 text-right">Outstanding Due</th>
                      <th className="py-2.5 px-4 text-center">Quick Action</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-stone-200">
                    {customersWithDues.length === 0 ? (
                      <tr>
                        <td colSpan={6} className="py-8 text-center text-stone-400">
                          All customer accounts are clear. No pending market dues.
                        </td>
                      </tr>
                    ) : (
                      (showAllLists.receivables ? customersWithDues : customersWithDues.slice(0, 100)).map((c) => (
                        <tr key={c.id} className="hover:bg-stone-50">
                          <td className="py-2.5 px-4 font-bold text-stone-900">{c.name}</td>
                          <td className="py-2.5 px-4 text-stone-600 font-mono">{c.phone || '-'}</td>
                          <td className="py-2.5 px-4 text-stone-600 truncate max-w-xs">{c.address || '-'}</td>
                          <td className="py-2.5 px-4 text-right font-medium text-stone-600">
                            Rs. {formatMoney(c.credit_limit)}
                          </td>
                          <td className="py-2.5 px-4 text-right font-black text-rose-700">
                            Rs. {formatMoney(c.outstanding_balance)}
                          </td>
                          <td className="py-2.5 px-4 text-center">
                            {c.phone && (
                              <a
                                href={`https://wa.me/${normalizeWhatsAppNumber(c.phone)}?text=${encodeURIComponent(
                                  `Assalam-o-Alaikum ${c.name}, this is a gentle reminder from ${settings.store_name || 'our store'} regarding your outstanding balance of ${settings.currency || 'Rs.'} ${formatMoney(
                                    c.outstanding_balance
                                  )}. Kindly arrange payment at your earliest convenience.`
                                )}`}
                                target="_blank"
                                rel="noreferrer"
                                className="inline-flex items-center space-x-1 px-2 py-1 bg-emerald-100 hover:bg-emerald-200 text-emerald-800 rounded font-semibold text-[11px]"
                              >
                                <MessageCircle className="w-3 h-3" />
                                <span>WhatsApp Reminder</span>
                              </a>
                            )}
                          </td>
                        </tr>
                      ))
                    )}
                  </tbody>
                </table>
              </div>
              {listFooter('receivables', customersWithDues.length)}
            </div>
          )}

          {/* TAB 4: PAYABLES */}
          {activeTab === 'payables' && (
            <div className="bg-white rounded-xl border border-stone-200 shadow-xs overflow-hidden">
              <div className="p-4 bg-stone-50 border-b border-stone-200 flex justify-between items-center">
                <div>
                  <h3 className="font-bold text-xs text-stone-800">
                    Factories & Suppliers with Payable Balances ({suppliersWithDues.length})
                  </h3>
                  <span className="text-[11px] text-stone-500">
                    Total Payable: Rs. {formatMoney(summaryData.financials?.total_payables)}
                  </span>
                </div>

                <button
                  type="button"
                  onClick={handleExportPayables}
                  className="inline-flex items-center space-x-1 px-3 py-1.5 bg-stone-200 hover:bg-stone-300 text-stone-800 rounded text-xs font-bold transition-colors"
                >
                  <Download className="w-3.5 h-3.5" />
                  <span>Export CSV</span>
                </button>
              </div>

              <div className="overflow-x-auto">
                <table className="w-full text-left border-collapse text-xs">
                  <thead>
                    <tr className="bg-stone-100 text-stone-600 font-bold uppercase border-b border-stone-200 text-[11px]">
                      <th className="py-2.5 px-4">Company / Factory</th>
                      <th className="py-2.5 px-4">Contact Representative</th>
                      <th className="py-2.5 px-4">Phone</th>
                      <th className="py-2.5 px-4 text-right">Total Purchases</th>
                      <th className="py-2.5 px-4 text-right">Amount Paid</th>
                      <th className="py-2.5 px-4 text-right">Balance Due</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-stone-200">
                    {suppliersWithDues.length === 0 ? (
                      <tr>
                        <td colSpan={6} className="py-8 text-center text-stone-400">
                          All factory bills are paid in full.
                        </td>
                      </tr>
                    ) : (
                      (showAllLists.payables ? suppliersWithDues : suppliersWithDues.slice(0, 100)).map((s) => (
                        <tr key={s.id} className="hover:bg-stone-50">
                          <td className="py-2.5 px-4 font-bold text-stone-900">{s.company}</td>
                          <td className="py-2.5 px-4 text-stone-700">{s.name}</td>
                          <td className="py-2.5 px-4 text-stone-600 font-mono">{s.phone}</td>
                          <td className="py-2.5 px-4 text-right text-stone-600">
                            Rs. {formatMoney(s.total_purchases)}
                          </td>
                          <td className="py-2.5 px-4 text-right text-emerald-700 font-medium">
                            Rs. {formatMoney(s.paid_amount)}
                          </td>
                          <td className="py-2.5 px-4 text-right font-black text-rose-700">
                            Rs. {formatMoney(s.payable_balance)}
                          </td>
                        </tr>
                      ))
                    )}
                  </tbody>
                </table>
              </div>
              {listFooter('payables', suppliersWithDues.length)}
            </div>
          )}

          {/* TAB 5: COST SHIFTS & MARGIN ALERTS */}
          {activeTab === 'price_alerts' && (
            <div className="bg-white rounded-xl border border-stone-200 shadow-xs overflow-hidden space-y-4">
              <div className="p-4 bg-stone-50 border-b border-stone-200 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                <div>
                  <h3 className="font-bold text-xs text-stone-800 flex items-center space-x-1.5">
                    <span>Products with Significant Cost Shift (≥ {alertThreshold}%)</span>
                    <span className="px-2 py-0.5 bg-amber-100 text-amber-900 rounded text-[11px] font-bold">
                      {priceAlertsTotal ?? priceAlerts.length} Flagged
                    </span>
                  </h3>
                  <span className="text-[11px] text-stone-500">
                    Highlights products whose inward purchase cost shifted significantly vs previous batch, affecting gross margin.
                    {priceAlertsTotal !== null && priceAlertsTotal > priceAlerts.length && (
                      <span className="block text-amber-800 font-semibold">
                        Showing the {priceAlerts.length} largest shifts of {priceAlertsTotal} flagged
                        products (server cap). CSV export includes these {priceAlerts.length} rows;
                        raise the threshold to narrow the list.
                      </span>
                    )}
                  </span>
                </div>

                <div className="flex items-center space-x-3">
                  <div className="flex items-center space-x-1 text-xs">
                    <label className="text-stone-600 font-medium text-[11px]">Threshold:</label>
                    <select aria-label="Cost increase alert threshold"
                      value={alertThreshold}
                      onChange={(e) => {
                        const val = Number(e.target.value);
                        setAlertThreshold(val);
                        fetchPriceAlerts(val);
                      }}
                      className="p-1.5 border border-stone-300 rounded text-xs bg-white font-medium"
                    >
                      <option value="2.0">≥ 2% Shift</option>
                      <option value="5.0">≥ 5% Shift</option>
                      <option value="10.0">≥ 10% Shift</option>
                      <option value="15.0">≥ 15% Shift</option>
                    </select>
                  </div>

                  <button
                    type="button"
                    onClick={handleExportPriceAlerts}
                    disabled={priceAlerts.length === 0}
                    className="inline-flex items-center space-x-1 px-3 py-1.5 bg-stone-200 hover:bg-stone-300 disabled:opacity-50 text-stone-800 rounded text-xs font-bold transition-colors"
                  >
                    <Download className="w-3.5 h-3.5" />
                    <span>Export CSV</span>
                  </button>
                </div>
              </div>

              {isLoadingAlerts ? (
                <div className="py-12 text-center text-stone-400">
                  <RefreshCw className="w-5 h-5 animate-spin mx-auto mb-1 text-amber-600" />
                  Checking cost shift delta...
                </div>
              ) : (
                <div className="overflow-x-auto">
                  <table className="w-full text-left border-collapse text-xs">
                    <thead>
                      <tr className="bg-stone-100 text-stone-600 font-bold uppercase border-b border-stone-200 text-[11px]">
                        <th className="py-2.5 px-4">Product / SKU</th>
                        <th className="py-2.5 px-4">Category</th>
                        <th className="py-2.5 px-4 text-right">Previous Cost</th>
                        <th className="py-2.5 px-4 text-right">Current Cost</th>
                        <th className="py-2.5 px-4 text-center">Cost Shift</th>
                        <th className="py-2.5 px-4 text-right">Selling Price</th>
                        <th className="py-2.5 px-4 text-center">Gross Margin</th>
                        <th className="py-2.5 px-4 text-center">Pricing Strategy</th>
                        <th className="py-2.5 px-4">Last Cost Updated</th>
                      </tr>
                    </thead>
                    <tbody className="divide-y divide-stone-200">
                      {priceAlerts.length === 0 ? (
                        <tr>
                          <td colSpan={9} className="py-8 text-center text-stone-400">
                            No products currently exceed the ±{alertThreshold}% cost shift threshold.
                          </td>
                        </tr>
                      ) : (
                        (showAllLists.priceAlerts ? priceAlerts : priceAlerts.slice(0, 100)).map((p) => {
                          const isUp = (Number(p.cost_change_percent) || 0) > 0;
                          const margin = Number(p.current_margin_percent) || 0;
                          const isMarginTight = margin < 10;

                          return (
                            <tr key={p.id} className="hover:bg-stone-50">
                              <td className="py-2.5 px-4">
                                <span className="font-bold text-stone-900 block">{p.name}</span>
                                <span className="font-mono text-[11px] text-stone-500">SKU: {p.sku}</span>
                              </td>
                              <td className="py-2.5 px-4 text-stone-600">{p.category_name}</td>
                              <td className="py-2.5 px-4 text-right font-mono text-stone-600">
                                Rs. {formatMoney(Number(p.previous_cost) || Number(p.current_cost) || 0)}
                              </td>
                              <td className="py-2.5 px-4 text-right font-mono font-bold text-stone-900">
                                Rs. {formatMoney(p.current_cost)}
                              </td>
                              <td className="py-2.5 px-4 text-center">
                                <span
                                  className={`inline-flex items-center space-x-1 px-2 py-0.5 rounded text-[11px] font-mono font-bold ${
                                    isUp
                                      ? 'bg-rose-100 text-rose-800'
                                      : 'bg-emerald-100 text-emerald-800'
                                  }`}
                                >
                                  {isUp ? (
                                    <TrendingUp className="w-3 h-3" />
                                  ) : (
                                    <TrendingDown className="w-3 h-3" />
                                  )}
                                  <span>
                                    {isUp ? '+' : ''}
                                    {(Number(p.cost_change_percent) || 0).toFixed(1)}%
                                  </span>
                                </span>
                              </td>
                              <td className="py-2.5 px-4 text-right font-mono font-bold text-amber-950">
                                Rs. {formatMoney(p.selling_price)}
                              </td>
                              <td className="py-2.5 px-4 text-center">
                                <span
                                  className={`px-2 py-0.5 rounded text-[11px] font-mono font-bold ${
                                    isMarginTight
                                      ? 'bg-red-100 text-red-800'
                                      : 'bg-stone-100 text-stone-800'
                                  }`}
                                >
                                  {margin.toFixed(1)}%
                                </span>
                              </td>
                              <td className="py-2.5 px-4 text-center">
                                <div className="inline-flex items-center space-x-1">
                                  <span className="px-1.5 py-0.5 bg-stone-100 text-stone-700 rounded text-[11px] font-semibold">
                                    {p.pricing_mode || 'FIXED'}
                                  </span>
                                  {p.auto_price_update ? (
                                    <span
                                      title="Auto-Price enabled"
                                      className="px-1 py-0.5 bg-amber-100 text-amber-800 rounded text-[11px] font-bold"
                                    >
                                      ⚡ Auto
                                    </span>
                                  ) : null}
                                </div>
                              </td>
                              <td className="py-2.5 px-4 text-stone-500 font-mono text-[11px]">
                                {p.last_cost_update
                                  ? new Date(p.last_cost_update).toLocaleDateString()
                                  : 'N/A'}
                              </td>
                            </tr>
                          );
                        })
                      )}
                    </tbody>
                  </table>
                </div>
              )}
              {!isLoadingAlerts && listFooter('priceAlerts', priceAlerts.length)}
            </div>
          )}
        </div>
      ) : (
        <div className="p-12 text-center text-stone-400 bg-white rounded-b-xl border border-t-0 border-stone-200 text-xs">
          Report summary could not be loaded. {errorMessage || 'Please try refreshing.'}
        </div>
      )}
    </div>
  );
};
