import React, { useState, useEffect, useRef } from 'react';
import {
  TrendingUp,
  TrendingDown,
  ShoppingBag,
  Wallet,
  Receipt,
  Printer,
  Percent,
} from 'lucide-react';
import { apiRequest } from '../services/api';
import { karachiDatePlus, karachiToday } from '../utils/format';

export const ProfitLossView: React.FC = () => {
  const [range, setRange] = useState('this_month');
  const [dateFrom, setDateFrom] = useState('');
  const [dateTo, setDateTo] = useState('');
  const [isLoading, setIsLoading] = useState(true);

  // GET /api/reports/profit-loss returns a FLAT object:
  // { date_from, date_to, total_sales_count, total_revenue, gross_sales,
  //   total_discounts, loading_fees_billed, loading_fees_paid_mazdoor,
  //   loading_balance_payable (amanat memo, outside revenue),
  //   total_sales_returns, total_voids, void_count,
  //   inventory_adjustment, total_cogs, gross_profit,
  //   total_expenses, net_profit, net_profit_margin,
  //   expenses_breakdown: [{ category, category_total }] }
  // It only accepts date_from/date_to (no range param), so preset ranges are
  // converted to explicit dates here.
  const [pnlData, setPnlData] = useState<any>(null);
  const [errorMessage, setErrorMessage] = useState<string | null>(null);

  const rangeToDates = (): { from: string; to: string } | null => {
    // R-11: preset ranges anchor on Asia/Karachi today (backend
    // dating), not the device timezone.
    const to = karachiToday();
    const [y, m] = to.split('-').map(Number);
    const pad = (n: number) => String(n).padStart(2, '0');
    switch (range) {
      case 'today':
        return { from: to, to };
      case 'yesterday': {
        const yest = karachiDatePlus(-1);
        return { from: yest, to: yest };
      }
      case 'this_week':
        return { from: karachiDatePlus(-6), to };
      case 'this_month':
        return { from: `${y}-${pad(m)}-01`, to };
      case 'last_month': {
        const prev = new Date(Date.UTC(y, m - 2, 1));
        const lastDay = new Date(Date.UTC(y, m - 1, 0)).getUTCDate();
        return {
          from: `${prev.getUTCFullYear()}-${pad(prev.getUTCMonth() + 1)}-01`,
          to: `${prev.getUTCFullYear()}-${pad(prev.getUTCMonth() + 1)}-${pad(lastDay)}`,
        };
      }
      case 'this_year':
        return { from: `${y}-01-01`, to };
      case 'all':
        return { from: '2000-01-01', to };
      case 'custom':
        return dateFrom && dateTo ? { from: dateFrom, to: dateTo } : null;
      default:
        return { from: `${y}-${pad(m)}-01`, to };
    }
  };

  const pnlSeqRef = useRef(0);
  const fetchPnL = async () => {
    const seq = ++pnlSeqRef.current;
    const dates = rangeToDates();
    if (!dates) {
      setErrorMessage('Select both From and To dates for a custom range.');
      return;
    }
    setIsLoading(true);
    try {
      const res = await apiRequest<any>(
        `/api/reports/profit-loss?date_from=${dates.from}&date_to=${dates.to}`
      );
      if (seq !== pnlSeqRef.current) return;
      if (res.success && res.data) {
        setPnlData(res.data);
        setErrorMessage(null);
      } else {
        setErrorMessage(res.message || 'Failed to load profit & loss report.');
      }
    } catch (err) {
      console.error('Error loading PnL report:', err);
      setErrorMessage('Failed to load profit & loss report.');
    } finally {
      if (seq === pnlSeqRef.current) setIsLoading(false);
    }
  };

  useEffect(() => {
    fetchPnL();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [range, dateFrom, dateTo]);

  const num = (v: any) => Number(v) || 0;
  const summary = {
    total_orders: num(pnlData?.total_sales_count),
    gross_sales: num(pnlData?.gross_sales),
    total_revenue: num(pnlData?.total_revenue),
    total_discounts: num(pnlData?.total_discounts),
    loading_fees_billed: num(pnlData?.loading_fees_billed ?? pnlData?.total_loading_fees),
    loading_fees_paid_mazdoor: num(pnlData?.loading_fees_paid_mazdoor),
    loading_balance_payable: num(pnlData?.loading_balance_payable),
    total_voids: num(pnlData?.total_voids),
    void_count: num(pnlData?.void_count),
    inventory_adjustment: num(pnlData?.inventory_adjustment),
    total_sales_returns: num(pnlData?.total_sales_returns),
    total_cogs: num(pnlData?.total_cogs),
    gross_profit: num(pnlData?.gross_profit),
    total_expenses: num(pnlData?.total_expenses),
    net_profit: num(pnlData?.net_profit),
    net_margin_pct: num(pnlData?.net_profit_margin),
    gross_margin_pct:
      num(pnlData?.total_revenue) > 0
        ? Math.round((num(pnlData?.gross_profit) / num(pnlData?.total_revenue)) * 10000) / 100
        : 0,
  };
  const expenseBreakdown: any[] = Array.isArray(pnlData?.expenses_breakdown)
    ? pnlData.expenses_breakdown
    : [];
  const isNetPositive = summary.net_profit >= 0;

  const rangeButtons = [
    { id: 'today', label: 'Today' },
    { id: 'yesterday', label: 'Yesterday' },
    { id: 'this_week', label: 'This Week (7 Days)' },
    { id: 'this_month', label: 'This Month' },
    { id: 'last_month', label: 'Last Month' },
    { id: 'this_year', label: 'This Year' },
    { id: 'all', label: 'All Time' },
    { id: 'custom', label: 'Custom Dates' },
  ];

  return (
    <div data-print-area="profit-loss" className="flex-1 p-3 sm:p-6 lg:p-8 bg-stone-50 overflow-y-auto space-y-6 print:p-0 print:bg-white print:overflow-visible">
      {/* Header */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
          <h1 className="text-xl lg:text-2xl font-black text-stone-900 tracking-tight flex items-center space-x-2">
            <span>Profit & Loss Statement (Nafaa o Nuqsan)</span>
          </h1>
          <p className="text-xs text-stone-600 mt-0.5">
            Full retail trade accounting: Revenue, Cost of Goods Sold (COGS), Gross Profit, Operating Expenses & Net Income.
            <strong>Event-period basis:</strong> sales count in their sale period at original values; returns and voids count in the period they are recorded in, so a later return never changes an earlier month. Dashboard and branch analytics use sale-date basis at current net values, so totals can differ for the same dates.
          </p>
        </div>

        <button
          type="button"
          onClick={() => window.print()}
          className="inline-flex items-center space-x-1.5 px-3.5 py-2 bg-stone-900 hover:bg-stone-800 text-white rounded-lg text-xs font-bold shadow-xs transition-colors print:hidden"
        >
          <Printer className="w-4 h-4" />
          <span>Print Income Statement</span>
        </button>
      </div>

      {/* Date Range Selector */}
      <div className="bg-white p-3 rounded-xl border border-stone-200 shadow-xs flex flex-wrap items-center justify-between gap-3 print:hidden">
        <div className="flex flex-wrap gap-1.5">
          {rangeButtons.map((b) => (
            <button
              key={b.id}
              type="button"
              onClick={() => setRange(b.id)}
              className={`px-3 py-1.5 text-xs font-bold rounded-lg transition-colors ${
                range === b.id
                  ? 'bg-amber-700 text-white shadow-xs'
                  : 'bg-stone-100 hover:bg-stone-200 text-stone-700'
              }`}
            >
              {b.label}
            </button>
          ))}
        </div>

        {range === 'custom' && (
          <div className="flex items-center space-x-2 text-xs">
            <span className="font-semibold text-stone-600">From:</span>
            <input
              type="date"
              value={dateFrom} aria-label="From date"
              onChange={(e) => setDateFrom(e.target.value)}
              className="px-2 py-1 bg-stone-50 border border-stone-300 rounded text-xs"
            />
            <span className="font-semibold text-stone-600">To:</span>
            <input
              type="date"
              value={dateTo} aria-label="To date"
              onChange={(e) => setDateTo(e.target.value)}
              className="px-2 py-1 bg-stone-50 border border-stone-300 rounded text-xs"
            />
          </div>
        )}
      </div>

      {errorMessage && (
        <div className="p-3.5 rounded-lg bg-red-50 border border-red-200 text-red-800 text-xs font-semibold">
          {errorMessage}
        </div>
      )}

      {/* Primary KPI Cards */}
      <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-4">
        {/* Gross Revenue */}
        <div className="p-4 bg-white rounded-xl border border-stone-200 shadow-xs">
          <div className="flex items-center justify-between text-xs font-bold text-stone-500 uppercase tracking-wider">
            <span>Net Sales Revenue</span>
            <Receipt className="w-4 h-4 text-stone-600" />
          </div>
          <div className="mt-2 text-2xl font-black text-stone-900">
            Rs. {Number(summary.total_revenue).toLocaleString()}
          </div>
          <div className="text-[11px] text-stone-500 mt-0.5">
            {summary.total_orders} invoices generated
          </div>
        </div>

        {/* Cost of Goods Sold */}
        <div className="p-4 bg-white rounded-xl border border-stone-200 shadow-xs">
          <div className="flex items-center justify-between text-xs font-bold text-stone-500 uppercase tracking-wider">
            <span>Cost of Goods (COGS)</span>
            <ShoppingBag className="w-4 h-4 text-amber-600" />
          </div>
          <div className="mt-2 text-2xl font-black text-stone-800">
            Rs. {Number(summary.total_cogs).toLocaleString()}
          </div>
          <div className="text-[11px] text-stone-500 mt-0.5">
            Factory cost of stock sold
          </div>
        </div>

        {/* Gross Profit */}
        <div className="p-4 bg-white rounded-xl border border-stone-200 shadow-xs">
          <div className="flex items-center justify-between text-xs font-bold text-stone-500 uppercase tracking-wider">
            <span>Gross Profit</span>
            <TrendingUp className="w-4 h-4 text-emerald-600" />
          </div>
          <div
            className={`mt-2 text-2xl font-black ${
              summary.gross_profit < 0 ? 'text-rose-700' : 'text-emerald-700'
            }`}
          >
            Rs. {Number(summary.gross_profit).toLocaleString()}
          </div>
          <div
            className={`text-[11px] font-semibold mt-0.5 flex items-center space-x-1 ${
              summary.gross_profit < 0 ? 'text-rose-700' : 'text-emerald-600'
            }`}
          >
            <Percent className="w-3 h-3" />
            <span>{summary.gross_margin_pct}% Gross Margin</span>
          </div>
        </div>

        {/* Operating Expenses */}
        <div className="p-4 bg-white rounded-xl border border-stone-200 shadow-xs">
          <div className="flex items-center justify-between text-xs font-bold text-stone-500 uppercase tracking-wider">
            <span>Store Expenses</span>
            <Wallet className="w-4 h-4 text-rose-600" />
          </div>
          <div className="mt-2 text-2xl font-black text-rose-700">
            Rs. {Number(summary.total_expenses).toLocaleString()}
          </div>
          <div className="text-[11px] text-stone-500 mt-0.5">
            Rent, bills, staff & freight
          </div>
        </div>

        {/* Net Operating Profit */}
        <div
          className={`p-4 rounded-xl border shadow-xs ${
            isNetPositive
              ? 'bg-emerald-900 text-white border-emerald-950'
              : 'bg-rose-900 text-white border-rose-950'
          }`}
        >
          <div className="flex items-center justify-between text-xs font-bold uppercase tracking-wider text-stone-300">
            <span>Net Operating Profit</span>
            {isNetPositive ? (
              <TrendingUp className="w-4 h-4 text-emerald-400" />
            ) : (
              <TrendingDown className="w-4 h-4 text-rose-400" />
            )}
          </div>
          <div className="mt-2 text-2xl font-black">
            Rs. {Number(summary.net_profit).toLocaleString()}
          </div>
          <div className="text-[11px] text-stone-300 font-medium mt-0.5 flex items-center space-x-1">
            <Percent className="w-3 h-3" />
            <span>{summary.net_margin_pct}% Net Profit Margin</span>
          </div>
        </div>
      </div>

      {/* Income Statement Detailed Waterfall Breakdown */}
      <div className="bg-white rounded-xl border border-stone-200 shadow-xs overflow-hidden">
        <div className="p-4 bg-stone-900 text-white flex justify-between items-center">
          <div className="flex items-center space-x-2">
            <Receipt className="w-4 h-4 text-amber-500" />
            <h3 className="font-bold text-sm">Income Statement Breakdown (Formal Accounting Ledger)</h3>
          </div>
          <span className="text-xs font-mono text-stone-400">
            Period: {rangeButtons.find((b) => b.id === range)?.label}{isLoading ? ' (loading...)' : ''}
          </span>
        </div>

        <div className="p-6 space-y-4 text-xs font-medium">
          {/* Revenue Section */}
          <div className="space-y-2 pb-4 border-b border-stone-200">
            <div className="flex justify-between items-center text-sm font-bold text-stone-900">
              <span>1. Total Sales (Turnover, before discounts)</span>
              <span>Rs. {Number(summary.gross_sales).toLocaleString()}</span>
            </div>
            <div className="flex justify-between items-center text-stone-500 pl-4">
              <span>Less: Customer Discounts Allowed</span>
              <span className="text-rose-600 font-semibold">
                - Rs. {Number(summary.total_discounts).toLocaleString()}
              </span>
            </div>
            <div className="flex justify-between items-center text-stone-500 pl-4">
              <span>Less: Sales Returns Recorded in Period</span>
              <span className="text-rose-600 font-semibold">
                - Rs. {Number(summary.total_sales_returns).toLocaleString()}
              </span>
            </div>
            {summary.total_voids !== 0 && (
              <div className="flex justify-between items-center text-stone-500 pl-4">
                <span>Less: Voided Bills Recorded in Period ({summary.void_count})</span>
                <span className="text-rose-600 font-semibold">
                  - Rs. {Number(summary.total_voids).toLocaleString()}
                </span>
              </div>
            )}
            <div className="flex justify-between items-center font-black text-stone-900 pl-4 pt-1 bg-stone-50 p-2 rounded">
              <span>Net Sales Revenue</span>
              <span className="text-amber-800">Rs. {Number(summary.total_revenue).toLocaleString()}</span>
            </div>
            {/* H-03: loading fees are mazdoor amanat, never revenue.
                Memo only, outside the waterfall above. */}
            <div className="pl-4 pt-2 mt-1 border-t border-dashed border-stone-200 space-y-1 text-stone-500">
              <div className="text-[11px] font-bold uppercase tracking-wider text-stone-400">
                Memo: Loading / Unloading (Mazdoor Amanat, not shop income)
              </div>
              <div className="flex justify-between items-center">
                <span>Loading Fees Billed in Period</span>
                <span className="font-semibold">Rs. {Number(summary.loading_fees_billed).toLocaleString()}</span>
              </div>
              <div className="flex justify-between items-center">
                <span>Paid to Mazdoor in Period</span>
                <span className="font-semibold">Rs. {Number(summary.loading_fees_paid_mazdoor).toLocaleString()}</span>
              </div>
              <div className="flex justify-between items-center">
                <span>Balance Payable to Mazdoor (today)</span>
                <span className="font-semibold">Rs. {Number(summary.loading_balance_payable).toLocaleString()}</span>
              </div>
            </div>
          </div>

          {/* Cost of Goods Section */}
          <div className="space-y-2 pb-4 border-b border-stone-200">
            <div className="flex justify-between items-center text-stone-700">
              <span>2. Less: Cost of Goods Sold (Purchase Value of Sold Items)</span>
              <span className="font-bold text-stone-900">
                - Rs. {Number(summary.total_cogs).toLocaleString()}
              </span>
            </div>
            <div
              className={`flex justify-between items-center font-black text-sm text-stone-900 pl-4 pt-1 p-2 rounded border ${
                summary.gross_profit < 0
                  ? 'bg-rose-50 border-rose-200'
                  : 'bg-emerald-50 border-emerald-200'
              }`}
            >
              <span className={summary.gross_profit < 0 ? 'text-rose-900' : 'text-emerald-900'}>
                {summary.gross_profit < 0 ? 'GROSS LOSS' : 'GROSS PROFIT'}
              </span>
              <span className={summary.gross_profit < 0 ? 'text-rose-700' : 'text-emerald-700'}>
                Rs. {Number(summary.gross_profit).toLocaleString()} ({summary.gross_margin_pct}%)
              </span>
            </div>
          </div>

          {/* Operating Expenses Breakdown */}
          <div className="space-y-2 pb-4 border-b border-stone-200">
            <div className="flex justify-between items-center text-sm font-bold text-stone-900">
              <span>3. Less: Store Operating Expenses</span>
              <span className="text-rose-700 font-bold">
                - Rs. {Number(summary.total_expenses).toLocaleString()}
              </span>
            </div>

            {expenseBreakdown.length > 0 ? (
              <div className="pl-4 space-y-1.5 text-stone-600">
                {expenseBreakdown.map((exp: any, i: number) => {
                  const catTotal = Number(exp.category_total) || 0;
                  const pctOfSales =
                    summary.total_revenue > 0 ? ((catTotal / summary.total_revenue) * 100).toFixed(1) : '0';
                  return (
                    <div key={i} className="flex justify-between items-center py-0.5">
                      <span>• {exp.category}</span>
                      <div className="space-x-3 text-right">
                        <span className="text-stone-400 text-[11px]">{pctOfSales}% of sales</span>
                        <span className="font-semibold text-stone-800">
                          Rs. {catTotal.toLocaleString()}
                        </span>
                      </div>
                    </div>
                  );
                })}
              </div>
            ) : (
              <div className="pl-4 text-stone-400 italic">No operating expenses recorded in this period.</div>
            )}
          </div>

          {summary.inventory_adjustment !== 0 && (
            <div className="flex justify-between items-center text-stone-600 px-1">
              <span>
                Stock Adjustment {summary.inventory_adjustment >= 0 ? 'Gain (found stock)' : 'Loss (shrinkage)'} in Period
              </span>
              <span className={summary.inventory_adjustment >= 0 ? 'text-emerald-700 font-semibold' : 'text-rose-600 font-semibold'}>
                {summary.inventory_adjustment >= 0 ? '+ ' : '- '}Rs. {Math.abs(Number(summary.inventory_adjustment)).toLocaleString()}
              </span>
            </div>
          )}

          {/* Final Net Operating Income */}
          <div
            className={`p-4 rounded-xl flex justify-between items-center font-black text-base ${
              isNetPositive
                ? 'bg-emerald-100 text-emerald-900 border border-emerald-300'
                : 'bg-rose-100 text-rose-900 border border-rose-300'
            }`}
          >
            <div>
              <div>NET OPERATING PROFIT / (LOSS)</div>
              <div className="text-xs font-normal opacity-80">
                Net Margin: {summary.net_margin_pct}%
              </div>
            </div>
            <div className="text-xl">
              Rs. {Number(summary.net_profit).toLocaleString()}
            </div>
          </div>

          <div className="grid grid-cols-2 gap-4 pt-2 text-xs">
            <div className="p-3 bg-stone-100 rounded-lg">
              <span className="block text-stone-500 text-[11px] uppercase font-bold">
                Sales Returns in Period
              </span>
              <span className="text-sm font-black text-rose-700">
                Rs. {Number(summary.total_sales_returns).toLocaleString()}
              </span>
            </div>

            <div className="p-3 bg-stone-100 rounded-lg">
              <span className="block text-stone-500 text-[11px] uppercase font-bold">
                Discounts Allowed in Period
              </span>
              <span className="text-sm font-black text-amber-700">
                Rs. {Number(summary.total_discounts).toLocaleString()}
              </span>
            </div>
          </div>
        </div>
      </div>

    </div>
  );
};
