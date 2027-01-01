import React, { useState, useEffect, useRef, Suspense, lazy } from 'react';
import { useAuth } from '../context/AuthContext';
import { useSettings } from '../context/SettingsContext';
import { apiRequest } from '../services/api';
import { Branch, DashboardMetrics } from '../types';
import { StatCard } from '../components/dashboard/StatCard';
// P-08: SalesChart is the only recharts consumer; lazy-load it so the
// chart library is a separate chunk fetched with the dashboard chart,
// not part of the dashboard screen's own bundle.
const SalesChart = lazy(() =>
  import('../components/dashboard/SalesChart').then((m) => ({ default: m.SalesChart }))
);
import { LowStockAlert } from '../components/dashboard/LowStockAlert';
import {
  DollarSign,
  TrendingUp,
  CreditCard,
  Package,
  Boxes,
  AlertTriangle,
  Users,
  Truck,
  ArrowUpRight,
  RefreshCw,
  Receipt,
  ShoppingCart,
  Building2,
} from 'lucide-react';

interface DashboardProps {
  onNavigate: (view: string) => void;
}

export const Dashboard: React.FC<DashboardProps> = ({ onNavigate }) => {
  const { user } = useAuth();
  const { formatCurrency, settings } = useSettings();
  const isAdmin = user?.role === 'ADMIN';

  const [metrics, setMetrics] = useState<DashboardMetrics | null>(null);
  const [isLoading, setIsLoading] = useState<boolean>(true);
  const [range, setRange] = useState<string>('7days');
  const [error, setError] = useState<string | null>(null);
  const [branches, setBranches] = useState<Branch[]>([]);
  const [selectedBranch, setSelectedBranch] = useState<string>('all');
  const [branchError, setBranchError] = useState<string | null>(null);

  const metricsSeqRef = useRef(0);
  const fetchMetrics = async (selectedRange = range, branchId = selectedBranch) => {
    const seq = ++metricsSeqRef.current;
    setIsLoading(true);
    setError(null);
    // ADMIN may filter by branch_id; cashiers are scoped to their own
    // branch server-side, so no branch_id is sent for them.
    let url = `/api/dashboard/metrics?range=${selectedRange}`;
    if (isAdmin && branchId !== 'all') url += `&branch_id=${encodeURIComponent(branchId)}`;
    const res = await apiRequest<DashboardMetrics>(url);
    if (seq !== metricsSeqRef.current) return; // superseded by newer range/branch
    if (res.success && res.data) {
      setMetrics(res.data);
    } else {
      setError(res.message || 'Failed to load dynamic database metrics.');
    }
    if (seq === metricsSeqRef.current) setIsLoading(false);
  };

  useEffect(() => {
    if (!isAdmin) return;
    (async () => {
      const res = await apiRequest<Branch[]>('/api/branches');
      if (res.success && Array.isArray(res.data)) {
        setBranches(res.data);
        setBranchError(null);
      } else {
        setBranchError(res.message || 'Failed to load branches for the branch filter.');
      }
    })();
  }, [isAdmin]);

  useEffect(() => {
    fetchMetrics(range, selectedBranch);
  }, [range, selectedBranch, user?.role]);

  const handleRangeChange = (newRange: string) => {
    setRange(newRange);
  };

  // General Udhaar cut (ADMIN only, server-side): when udhaar was
  // given or repaid today, Today's Sales shows the adjusted figure
  // and the subtitle spells out the breakdown so the number is
  // explainable. Cashiers receive 0s and keep the plain subtitle.
  const udhaarGivenToday = metrics?.generalUdhaarGivenToday || 0;
  const udhaarRepaidToday = metrics?.generalUdhaarRepaidToday || 0;
  const hawalaPaidToday = metrics?.hawalaPaidToday || 0;
  const hawalaClientFundsToday = metrics?.hawalaClientFundsToday || 0;
  // Signed terms: a reversal dated today can make a term negative,
  // which flips its sign in the breakdown (cash back).
  const cutTerm = (label: string, value: number) => value === 0 ? []
    : [value > 0 ? `− ${label} ${formatCurrency(value)}`
                 : `+ ${label} reversal ${formatCurrency(Math.abs(value))}`];
  const addTerm = (label: string, value: number) => value === 0 ? []
    : [value > 0 ? `+ ${label} ${formatCurrency(value)}`
                 : `− ${label} reversal ${formatCurrency(Math.abs(value))}`];
  const todaySalesSubtitle = (udhaarGivenToday !== 0 || udhaarRepaidToday !== 0
      || hawalaPaidToday !== 0 || hawalaClientFundsToday !== 0)
    ? [
        `Sales ${formatCurrency(metrics?.todaySalesActual || 0)}`,
        ...cutTerm('General Udhaar', udhaarGivenToday),
        ...addTerm('Repaid', udhaarRepaidToday),
        ...cutTerm('Wadi-AL-Maidan paid', hawalaPaidToday),
        ...addTerm('Client funds', hawalaClientFundsToday),
        `${metrics?.todayOrdersCount || 0} invoices`,
      ].join(' · ')
    : `${metrics?.todayOrdersCount || 0} invoices issued today`;

  if (isLoading && !metrics) {
    return (
      <div className="flex-1 flex items-center justify-center p-12">
        <div className="flex flex-col items-center space-y-3">
          <RefreshCw className="w-6 h-6 animate-spin text-amber-700" />
          <span className="text-sm font-medium text-stone-600">Calculating real-time database metrics...</span>
        </div>
      </div>
    );
  }

  return (
    <div className="flex-1 p-3 sm:p-6 lg:p-8 space-y-6 overflow-y-auto bg-stone-50">
      {/* Top Welcome & Quick Actions Bar */}
      <div className="flex flex-col md:flex-row md:items-center justify-between gap-4">
        <div>
          <h1 className="text-xl font-bold text-stone-900 tracking-tight flex items-center space-x-2">
            <span>{isAdmin ? 'Executive Business Dashboard' : 'Cashier Terminal Dashboard'}</span>
          </h1>
          <p className="text-xs text-stone-500 mt-0.5">
            Ledger summary for{' '}
            <span className="font-semibold text-stone-700">{settings.store_name}</span>
            {' — '}
            {isAdmin
              ? selectedBranch === 'all'
                ? 'all branches'
                : branches.find((b) => String(b.id) === selectedBranch)?.name || 'selected branch'
              : 'your branch'}
            . Cards show today / current balances; the chart range applies to the chart only.
          </p>
        </div>

        <div className="flex flex-wrap items-center gap-2 sm:gap-3">
          {isAdmin && (
            <select aria-label="Select branch"
              value={selectedBranch}
              onChange={(e) => setSelectedBranch(e.target.value)}
              className="flex-1 min-w-[140px] px-3 py-2 bg-white border border-stone-200 rounded-lg text-xs font-semibold text-stone-700 shadow-xs focus:outline-none focus:ring-1 focus:ring-amber-500"
              title="Filter dashboard by branch"
            >
              <option value="all">All Branches</option>
              {branches.map((b) => (
                <option key={b.id} value={String(b.id)}>
                  {b.name}{b.code ? ` (${b.code})` : ''}
                </option>
              ))}
            </select>
          )}

          <button
            type="button"
            onClick={() => fetchMetrics(range, selectedBranch)}
            title="Refresh database records"
            className="shrink-0 p-2 bg-white border border-stone-200 text-stone-600 hover:text-stone-900 rounded-lg hover:bg-stone-100 transition-colors shadow-xs"
          >
            <RefreshCw className={`w-4 h-4 ${isLoading ? 'animate-spin text-amber-700' : ''}`} />
          </button>

          {isAdmin && (
            <button
              type="button"
              onClick={() => onNavigate('branches')}
              className="shrink-0 whitespace-nowrap flex items-center space-x-1.5 px-3 py-2 bg-stone-900 hover:bg-stone-800 text-white rounded-lg text-xs font-semibold shadow-xs transition-colors"
            >
              <Building2 className="w-4 h-4 text-amber-400" />
              <span>Multi-Branch Hub</span>
            </button>
          )}

          <button
            type="button"
            onClick={() => onNavigate('pos')}
            className="shrink-0 whitespace-nowrap flex items-center space-x-2 px-4 py-2 bg-amber-800 hover:bg-amber-900 text-white rounded-lg text-xs font-semibold shadow-xs transition-colors"
          >
            <ShoppingCart className="w-4 h-4" />
            <span>Open POS Terminal</span>
          </button>
        </div>
      </div>

      {error && (
        <div className="p-3 bg-red-50 border border-red-200 rounded-lg text-xs text-red-700">
          {error}
        </div>
      )}

      {branchError && (
        <div className="p-3 bg-red-50 border border-red-200 rounded-lg text-xs text-red-700">
          {branchError}
        </div>
      )}

      {/* BIZ-14: basis label — dashboard is sale-date/current-net,
          Profit & Loss is event-period; totals can differ. */}
      <div className="p-3 bg-amber-50 border border-amber-200 rounded-lg text-xs text-amber-900">
        <strong>Sale-date basis:</strong> dashboard sales and profit use the sale date at current net values, so a later return or void restates the original day. Profit &amp; Loss uses event-period basis (returns/voids in the period recorded), so totals can differ for the same dates.
      </div>

      {/* Row 1: Today's Primary Operational KPIs */}
      <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
        <StatCard
          title="Today's Sales"
          value={formatCurrency(metrics?.todaySales || 0)}
          subtitle={todaySalesSubtitle}
          icon={DollarSign}
          variant="success"
        />

        {isAdmin ? (
          <StatCard
            title="Today's Gross Profit"
            value={formatCurrency(metrics?.todayProfit || 0)}
            subtitle={
              (metrics?.todayProfit || 0) < 0
                ? 'Loss today — COGS is above sales revenue'
                : 'Based on actual COGS purchase costs'
            }
            icon={TrendingUp}
            variant={(metrics?.todayProfit || 0) < 0 ? 'danger' : 'default'}
          />
        ) : (
          <StatCard
            title="Shift Orders"
            value={`${metrics?.todayOrdersCount || 0}`}
            subtitle="Completed sales today"
            icon={Receipt}
            variant="default"
          />
        )}

        {isAdmin ? (
          <StatCard
            title="Today's Expenses"
            value={formatCurrency(metrics?.todayExpenses || 0)}
            subtitle="Recorded store operational costs"
            icon={CreditCard}
            variant="danger"
          />
        ) : (
          <StatCard
            title="Active Products"
            value={`${metrics?.totalProducts || 0}`}
            subtitle="Available in catalog"
            icon={Package}
            variant="info"
          />
        )}

        <StatCard
          title="Stock Alerts"
          value={`${(metrics?.lowStockCount || 0) + (metrics?.outOfStockCount || 0)} Items`}
          subtitle={`${metrics?.outOfStockCount || 0} out of stock, ${metrics?.lowStockCount || 0} low`}
          icon={AlertTriangle}
          variant={(metrics?.outOfStockCount || 0) > 0 ? 'danger' : 'warning'}
          badge="Attention"
        />
      </div>

      {/* Row 2: Secondary Store Capital & Balance Ledgers (Admin Only) */}
      {isAdmin && (
        <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
          <StatCard
            title="Total Inventory (Cost)"
            value={formatCurrency(metrics?.totalInventoryCostValue || 0)}
            subtitle={`${isAdmin && selectedBranch === 'all' ? 'All branches' : 'Selected branch'} · batch FIFO cost capped at branch stock · Retail value: ${formatCurrency(metrics?.totalInventoryRetailValue || 0)}${
              (metrics as any)?.nonActiveInventoryCostValue > 0
                ? ` · incl. inactive/discontinued ${formatCurrency((metrics as any).nonActiveInventoryCostValue)}`
                : ''
            }${
              (metrics as any)?.hasInventoryBatchDesync
                ? ` · batch desync ${(metrics as any).inventoryBatchDesyncQuantity} units excluded`
                : ''
            }`}
            icon={Boxes}
            variant="info"
          />

          <StatCard
            title="Catalog Items"
            value={`${metrics?.totalProducts || 0} SKUs`}
            subtitle="Active catalog items (all branches)"
            icon={Package}
            variant="default"
          />

          <StatCard
            title="Customer Credit Due"
            value={formatCurrency(metrics?.customerOutstandingBalance || 0)}
            subtitle={`${metrics?.totalCustomers || 0} customers${isAdmin && selectedBranch === 'all' ? ' (all branches)' : ' (selected branch)'}`}
            icon={Users}
            variant="warning"
          />

          <StatCard
            title="Supplier Payables"
            value={formatCurrency(metrics?.supplierPayableBalance || 0)}
            subtitle={`${metrics?.totalSuppliers || 0} suppliers${isAdmin && selectedBranch === 'all' ? ' (all branches)' : ' (selected branch)'}`}
            icon={Truck}
            variant="danger"
          />
        </div>
      )}

      {/* Branch Breakdown: today/month sales & expenses per branch
          (cashiers receive only their own branch row) */}
      <div className="bg-white rounded-xl border border-stone-200 p-5 shadow-xs">
        <div className="mb-4">
          <h3 className="font-bold text-stone-900 text-sm flex items-center space-x-2">
            <Building2 className="w-4 h-4 text-amber-700" />
            <span>Branch Breakdown</span>
          </h3>
          <p className="text-xs text-stone-500">
            {isAdmin
              ? selectedBranch === 'all'
                ? 'Sales and expenses for every branch, today and this month.'
                : 'Sales and expenses for the selected branch, today and this month.'
              : 'Sales and expenses for your branch, today and this month.'}
          </p>
        </div>

        {(!metrics?.branch_breakdown || metrics.branch_breakdown.length === 0) ? (
          <p className="text-xs text-stone-500 text-center py-6">
            No branch breakdown returned yet.
          </p>
        ) : (
          <div className="overflow-x-auto">
            <table className="w-full text-left text-xs border-collapse">
              <thead>
                <tr className="border-b border-stone-200 text-stone-500 uppercase tracking-wider text-[11px]">
                  <th className="py-2.5 px-2 font-semibold">Branch</th>
                  <th className="py-2.5 px-2 font-semibold text-right">Today Sales</th>
                  <th className="py-2.5 px-2 font-semibold text-right">Today Expenses</th>
                  <th className="py-2.5 px-2 font-semibold text-right">This Month Sales</th>
                  <th className="py-2.5 px-2 font-semibold text-right">This Month Expenses</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-stone-100">
                {metrics.branch_breakdown.map((row, idx) => (
                  <tr key={row.branch_id ?? `unknown-${idx}`} className="hover:bg-stone-50/70 transition-colors">
                    <td className="py-3 px-2 font-medium text-stone-900 whitespace-nowrap">
                      {row.branch_name || 'Branch unknown'}
                      {row.branch_code && (
                        <span className="text-stone-400 font-normal"> ({row.branch_code})</span>
                      )}
                    </td>
                    <td className="py-3 px-2 text-right font-mono font-bold text-stone-900">
                      {formatCurrency(Number(row.today_sales) || 0)}
                    </td>
                    <td className="py-3 px-2 text-right font-mono font-bold text-rose-700">
                      {formatCurrency(Number(row.today_expenses) || 0)}
                    </td>
                    <td className="py-3 px-2 text-right font-mono font-bold text-stone-900">
                      {formatCurrency(Number(row.month_sales) || 0)}
                    </td>
                    <td className="py-3 px-2 text-right font-mono font-bold text-rose-700">
                      {formatCurrency(Number(row.month_expenses) || 0)}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </div>

      {/* Row 3: Interactive Recharts Sales Trend & Low Stock Alerts */}
      <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <div className="lg:col-span-2">
          <Suspense
            fallback={
              <div className="bg-white rounded-xl border border-stone-200 p-5 shadow-xs h-full min-h-64 flex items-center justify-center text-xs text-stone-500">
                Loading chart…
              </div>
            }
          >
            <SalesChart
              data={metrics?.chartData || []}
              range={range}
              onRangeChange={handleRangeChange}
              isAdmin={isAdmin}
            />
          </Suspense>
        </div>

        <div className="lg:col-span-1">
          <LowStockAlert
            products={metrics?.lowStockProducts || []}
            onNavigateToProducts={() => onNavigate('products')}
          />
        </div>
      </div>

      {/* Row 4: Recent Real-Time Transactions Feed */}
      <div className="bg-white rounded-xl border border-stone-200 p-5 shadow-xs">
        <div className="flex items-center justify-between mb-4">
          <div>
            <h3 className="font-bold text-stone-900 text-sm">Recent Store Invoices</h3>
            <p className="text-xs text-stone-500">Live sales recorded in database</p>
          </div>
          <button
            type="button"
            onClick={() => onNavigate('sales')}
            className="text-xs font-semibold text-amber-700 hover:text-amber-900 flex items-center space-x-1"
          >
            <span>View All Invoices</span>
            <ArrowUpRight className="w-3.5 h-3.5" />
          </button>
        </div>

        {(!metrics?.recentSales || metrics.recentSales.length === 0) ? (
          <p className="text-xs text-stone-500 text-center py-6">No sales recorded yet.</p>
        ) : (
          <div className="overflow-x-auto">
            <table className="w-full text-left text-xs border-collapse">
              <thead>
                <tr className="border-b border-stone-200 text-stone-500 uppercase tracking-wider text-[11px]">
                  <th className="py-2.5 px-2 font-semibold">Invoice #</th>
                  <th className="py-2.5 px-2 font-semibold">Customer</th>
                  <th className="py-2.5 px-2 font-semibold">Cashier</th>
                  <th className="py-2.5 px-2 font-semibold">Date & Time</th>
                  <th className="py-2.5 px-2 font-semibold">Payment</th>
                  <th className="py-2.5 px-2 font-semibold text-right">Total</th>
                  <th className="py-2.5 px-2 font-semibold text-center">Status</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-stone-100">
                {metrics.recentSales.map((sale) => (
                  <tr key={sale.id} className="hover:bg-stone-50/70 transition-colors">
                    <td className="py-3 px-2 font-mono font-bold text-amber-800">
                      {sale.invoice_number}
                    </td>
                    <td className="py-3 px-2 font-medium text-stone-900">{sale.customer_name}</td>
                    <td className="py-3 px-2 text-stone-600">{sale.cashier_name}</td>
                    <td className="py-3 px-2 text-stone-500">
                      {new Date(sale.created_at).toLocaleString()}
                    </td>
                    <td className="py-3 px-2 text-stone-700 font-medium">{sale.payment_method}</td>
                    <td className="py-3 px-2 text-right font-mono font-bold text-stone-900">
                      {formatCurrency(sale.grand_total)}
                    </td>
                    <td className="py-3 px-2 text-center">
                      <span
                        className={`inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-bold ${
                          sale.payment_status === 'PAID'
                            ? 'bg-emerald-100 text-emerald-800'
                            : sale.payment_status === 'PARTIAL'
                            ? 'bg-amber-100 text-amber-900'
                            : 'bg-rose-100 text-rose-800'
                        }`}
                      >
                        {sale.payment_status}
                      </span>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </div>
    </div>
  );
};
