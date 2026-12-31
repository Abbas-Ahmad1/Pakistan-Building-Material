import React, { useState, useEffect } from 'react';
import {
  Building2,
  Boxes,
  ArrowLeftRight,
  TrendingUp,
  Plus,
  Search,
  RefreshCw,
  Edit2,
  AlertTriangle,
  RotateCcw,
} from 'lucide-react';
import { useAuth } from '../context/AuthContext';
import { useSettings } from '../context/SettingsContext';
import { apiRequest } from '../services/api';
import { Branch, ProductBranchStockMatrix, StockTransfer } from '../types';
import { isTruthyFlag } from '../utils/format';

// GET /api/branches/analytics/comparison (ADMIN only) returns a flat array
// of per-branch aggregates for the period (default: month to date).
interface BranchComparisonRow {
  id: number;
  name: string;
  code: string;
  total_invoices: number;
  total_revenue: number;
  total_gross_profit: number;
  total_cash_collected: number;
  total_credit_due: number;
  total_returns: number;
}
import { StockTransferModal } from '../components/branches/StockTransferModal';
import { BranchFormModal } from '../components/branches/BranchFormModal';

export const MultiBranchView: React.FC = () => {
  const { user, branches, refreshBranches, currentBranch, switchBranch } = useAuth();
  const { formatCurrency } = useSettings();

  const [activeTab, setActiveTab] = useState<'matrix' | 'transfers' | 'analytics' | 'branches'>('matrix');

  // Data States
  const [stockMatrix, setStockMatrix] = useState<ProductBranchStockMatrix[]>([]);
  const [matrixBranches, setMatrixBranches] = useState<{ id: number; name: string; code: string }[]>([]);
  const [transfers, setTransfers] = useState<StockTransfer[]>([]);
  const [analytics, setAnalytics] = useState<BranchComparisonRow[]>([]);
  const [analyticsError, setAnalyticsError] = useState<string | null>(null);
  // Item 22: per-source load errors — a failed matrix/transfers/branch
  // request must show a banner + Retry, never an empty table that looks
  // like "no stock / no transfers".
  const [loadErrors, setLoadErrors] = useState<Record<string, string>>({});
  const setSourceError = (source: string, message: string | null) =>
    setLoadErrors((prev) => {
      const next = { ...prev };
      if (message) next[source] = message;
      else delete next[source];
      return next;
    });
  const loadError = Object.values(loadErrors).join(' ') || null;
  const [isLoading, setIsLoading] = useState(true);

  // Search & Filters for Matrix (the stock matrix has no brand field, so
  // there is no brand filter; search covers name/SKU/category)
  const [matrixSearch, setMatrixSearch] = useState('');
  const [cementOnly, setCementOnly] = useState(false);
  const [matrixVisibleCount, setMatrixVisibleCount] = useState(100);
  const [transfersVisibleCount, setTransfersVisibleCount] = useState(50);

  // Modals
  // M-20 transfer reversal (ADMIN only; backend also enforces 403).
  const isAdmin = user?.role === 'ADMIN';
  const [reversingTransfer, setReversingTransfer] = useState<StockTransfer | null>(null);
  const [reversalReason, setReversalReason] = useState('');
  const [isReversing, setIsReversing] = useState(false);
  const [reversalError, setReversalError] = useState<string | null>(null);
  const [reversalFeedback, setReversalFeedback] = useState<{ type: 'success' | 'error'; message: string } | null>(null);

  const [showTransferModal, setShowTransferModal] = useState(false);
  const [showBranchModal, setShowBranchModal] = useState(false);
  const [editingBranch, setEditingBranch] = useState<Branch | null>(null);

  // Fetch Matrix: GET /api/branches/matrix/stock ->
  // { branches: [{id,name,code}], products: [{id,sku,name,unit,selling_price,
  //   global_stock,category_name, branch_stocks: { [branch_id]: stock } }] }
  const fetchStockMatrix = async () => {
    try {
      // OPS-04: matrix endpoint is paginated (max 1000/page); page
      // through until `total` so no product silently disappears.
      type MatrixPage = {
        branches: { id: number; name: string; code: string }[];
        products: {
          id: number;
          sku: string;
          name: string;
          unit: string;
          selling_price: number | string;
          global_stock: number | string;
          category_name?: string | null;
          branch_stocks: Record<string, number>;
        }[];
        total?: number;
      };
      const PAGE = 1000;
      let offset = 0;
      let allProducts: MatrixPage['products'] = [];
      let matrixBranchList: MatrixPage['branches'] = [];
      for (;;) {
        const page = await apiRequest<MatrixPage>(
          `/api/branches/matrix/stock?limit=${PAGE}&offset=${offset}`
        );
        if (!page.success || !page.data) {
          setSourceError('matrix', page.message || 'Failed to load branch stock matrix.');
          return;
        }
        matrixBranchList = page.data.branches || matrixBranchList;
        const rows = page.data.products || [];
        allProducts = [...allProducts, ...rows];
        offset += rows.length;
        const total = Number(page.data.total ?? allProducts.length);
        if (rows.length === 0 || offset >= total) break;
      }
      {
        setSourceError('matrix', null);
        setMatrixBranches(matrixBranchList);
        setStockMatrix(
          allProducts.map((prod) => {
            const breakdown = matrixBranchList.map((b) => ({
              branch_id: Number(b.id),
              branch_name: b.name,
              branch_code: b.code,
              current_stock: Number(prod.branch_stocks?.[String(b.id)] ?? 0),
              // Per-branch minimum stock is not exposed by the matrix.
              minimum_stock: 0,
            }));
            return {
              id: Number(prod.id),
              sku: prod.sku,
              barcode: '',
              name: prod.name,
              brand: '',
              unit: prod.unit,
              category_name: prod.category_name || undefined,
              purchase_price: 0,
              selling_price: Number(prod.selling_price || 0),
              // Total across branches shown in the matrix columns.
              total_stock: breakdown.reduce((sum, b) => sum + b.current_stock, 0),
              minimum_stock: 0,
              branches: breakdown,
            };
          })
        );
      }
    } catch (e) {
      console.error('Error fetching stock matrix:', e);
      setSourceError('matrix', 'Failed to load branch stock matrix. Please try again.');
    }
  };

  // Fetch Transfers: page through limit/offset until the server total
  // (meta.total) so older transfers never silently fall off a page cap,
  // same pattern as the stock matrix fetch above.
  const fetchTransfers = async () => {
    try {
      const PAGE = 100;
      let offset = 0;
      let allTransfers: StockTransfer[] = [];
      for (;;) {
        const res = await apiRequest<StockTransfer[]>(
          `/api/branches/transfers?limit=${PAGE}&offset=${offset}`
        );
        if (!res.success || !Array.isArray(res.data)) {
          setSourceError('transfers', res.message || 'Failed to load stock transfers.');
          return;
        }
        const rows = res.data;
        const fresh = rows.filter((r) => !allTransfers.some((x) => x.id === r.id));
        allTransfers = [...allTransfers, ...fresh];
        offset += rows.length;
        const rawTotal = (res as any).meta?.total ?? res.total;
        const total =
          rawTotal !== undefined && rawTotal !== null && Number.isFinite(Number(rawTotal))
            ? Number(rawTotal)
            : null;
        if (rows.length === 0 || fresh.length === 0) break;
        if (total !== null ? offset >= total : rows.length < PAGE) break;
      }
      setTransfers(allTransfers);
      setSourceError('transfers', null);
    } catch (e) {
      console.error('Error fetching transfers:', e);
      setSourceError('transfers', 'Failed to load stock transfers. Please try again.');
    }
  };

  // Fetch Analytics: flat comparison array, ADMIN only (403 for cashiers).
  const fetchAnalytics = async () => {
    try {
      const res = await apiRequest<BranchComparisonRow[]>('/api/branches/analytics/comparison');
      if (res.success && res.data) {
        setAnalyticsError(null);
        setAnalytics(
          res.data.map((row) => ({
            id: Number(row.id),
            name: row.name,
            code: row.code,
            total_invoices: Number(row.total_invoices || 0),
            total_revenue: Number(row.total_revenue || 0),
            total_gross_profit: Number(row.total_gross_profit || 0),
            total_cash_collected: Number(row.total_cash_collected || 0),
            total_credit_due: Number(row.total_credit_due || 0),
            total_returns: Number(row.total_returns || 0),
          }))
        );
      } else {
        setAnalytics([]);
        setAnalyticsError(res.message || 'Branch analytics could not be loaded.');
      }
    } catch (e) {
      console.error('Error fetching analytics:', e);
      setAnalytics([]);
      setAnalyticsError('Branch analytics could not be loaded. Please try again.');
    }
  };

  // M-20: reverse a completed transfer. The backend restores the
  // exact batch layers to the source branch, or blocks with a 409
  // (already reversed / destination stock already sold or moved)
  // and changes nothing — that message is shown in the dialog.
  const confirmReverseTransfer = async () => {
    if (!reversingTransfer || isReversing) return;
    setIsReversing(true);
    setReversalError(null);
    try {
      const res = await apiRequest(`/api/branches/transfers/${reversingTransfer.id}/reverse`, {
        method: 'POST',
        body: JSON.stringify({ reason: reversalReason.trim() }),
      });
      if (res.success) {
        setReversalFeedback({
          type: 'success',
          message: res.message || `Transfer ${reversingTransfer.transfer_number} reversed successfully.`,
        });
        setReversingTransfer(null);
        setReversalReason('');
        await Promise.all([fetchTransfers(), fetchStockMatrix()]);
      } else {
        const message = res.message || 'Could not reverse this transfer. Nothing was changed.';
        setReversalError(message);
        setReversalFeedback({ type: 'error', message });
        // Refresh so an already-reversed row shows its real state.
        fetchTransfers();
      }
    } catch (e) {
      console.error('Error reversing transfer:', e);
      const message = 'Could not reverse this transfer. Please check the transfer list before retrying.';
      setReversalError(message);
      setReversalFeedback({ type: 'error', message });
    } finally {
      setIsReversing(false);
    }
  };

  const loadAll = async () => {
    setIsLoading(true);
    await Promise.all([
      refreshBranches(),
      fetchStockMatrix(),
      fetchTransfers(),
      fetchAnalytics(),
    ]);
    setIsLoading(false);
  };

  useEffect(() => {
    loadAll();
  }, []);

  // Filtered Stock Matrix
  const filteredMatrix = stockMatrix.filter((item) => {
    const q = matrixSearch.toLowerCase();
    const matchesSearch =
      item.name.toLowerCase().includes(q) ||
      item.sku.toLowerCase().includes(q) ||
      (item.category_name || '').toLowerCase().includes(q);

    const matchesCement = !cementOnly || item.category_name?.toLowerCase().includes('cement');

    return matchesSearch && matchesCement;
  });

  // Columns come from the matrix response when available.
  const matrixColumns =
    matrixBranches.length > 0
      ? matrixBranches.map((b) => ({ id: Number(b.id), name: b.name, code: b.code, is_main: branches.find((x) => x.id === Number(b.id))?.is_main }))
      : branches;

  return (
    <div className="flex-1 flex flex-col h-full bg-stone-100 overflow-hidden">
      {/* Top Banner / Navigation */}
      <div className="bg-white border-b border-stone-200 px-4 sm:px-6 py-4 shrink-0 shadow-xs">
        <div className="flex flex-col md:flex-row md:items-center md:justify-between gap-4">
          <div>
            <div className="flex items-center space-x-2.5">
              <div className="w-9 h-9 rounded-xl bg-amber-800 text-amber-100 flex items-center justify-center font-bold shadow-xs">
                <Building2 className="w-5 h-5" />
              </div>
              <div>
                <h1 className="text-lg font-black text-stone-900 tracking-tight flex flex-wrap items-center gap-2">
                  <span>Multi-Branch & Cashier Shift Tracking</span>
                  <span className="px-2 py-0.5 bg-amber-100 text-amber-800 text-[11px] font-bold rounded uppercase tracking-wider">
                    {branches.length} Stores Online
                  </span>
                </h1>
                <p className="text-xs text-stone-500 font-medium">
                  Branch-wise live inventory matrix, stock transfers, and cashier audit trail
                </p>
              </div>
            </div>
          </div>

          {/* Quick Actions & Active Terminal Switcher */}
          <div className="flex flex-wrap items-center gap-2.5">
            {/* Active Switcher */}
            <div className="flex items-center w-full sm:w-auto min-w-0 bg-stone-50 border border-stone-300 rounded-lg px-2.5 py-1.5 text-xs">
              <span className="shrink-0 whitespace-nowrap text-[11px] font-bold text-stone-500 mr-2">Operating Branch:</span>
              <select
                value={user?.branch_id || currentBranch?.id || branches[0]?.id || ''}
                onChange={async (e) => {
                  const bId = Number(e.target.value);
                  const ok = await switchBranch(bId);
                  if (!ok) {
                    setSourceError('switch', 'Could not switch branch. You are still on the previous branch — please try again.');
                    return;
                  }
                  setSourceError('switch', null);
                  loadAll();
                }}
                className="flex-1 min-w-0 truncate bg-transparent font-bold text-stone-900 focus:outline-none cursor-pointer"
              >
                {branches.map((b) => (
                  <option key={b.id} value={b.id}>
                    {b.name} ({b.code}){isTruthyFlag(b.is_main) ? ' ★ Main' : ''}
                  </option>
                ))}
              </select>
            </div>

            <button
              type="button"
              onClick={() => setShowTransferModal(true)}
              className="shrink-0 whitespace-nowrap px-3.5 py-2 bg-amber-700 hover:bg-amber-800 text-white rounded-lg text-xs font-bold flex items-center space-x-1.5 shadow-xs transition-colors"
            >
              <ArrowLeftRight className="w-4 h-4" />
              <span>Transfer Stock</span>
            </button>

            <button
              type="button"
              onClick={() => {
                setEditingBranch(null);
                setShowBranchModal(true);
              }}
              className="shrink-0 whitespace-nowrap px-3.5 py-2 bg-stone-900 hover:bg-stone-800 text-white rounded-lg text-xs font-bold flex items-center space-x-1.5 shadow-xs transition-colors"
            >
              <Plus className="w-4 h-4" />
              <span>Add Branch</span>
            </button>

            <button
              type="button"
              onClick={loadAll}
              title="Refresh All Data"
              className="p-2 border border-stone-300 rounded-lg text-stone-600 hover:text-stone-900 hover:bg-stone-100 transition-colors"
             aria-label="Refresh All Data">
              <RefreshCw className={`w-4 h-4 ${isLoading ? 'animate-spin' : ''}`} />
            </button>
          </div>
        </div>

        {/* Navigation Tabs */}
        <div className="flex items-center gap-2 mt-4 pt-3 border-t border-stone-200 overflow-x-auto pb-1">
          <button
            type="button"
            onClick={() => setActiveTab('matrix')}
            className={`shrink-0 whitespace-nowrap px-4 py-1.5 rounded-lg text-xs font-bold flex items-center space-x-2 transition-colors ${
              activeTab === 'matrix'
                ? 'bg-amber-800 text-white shadow-xs'
                : 'text-stone-600 hover:text-stone-900 hover:bg-stone-100'
            }`}
          >
            <Boxes className="w-4 h-4" />
            <span>Branch-Wise Stock Matrix</span>
          </button>

          <button
            type="button"
            onClick={() => setActiveTab('transfers')}
            className={`shrink-0 whitespace-nowrap px-4 py-1.5 rounded-lg text-xs font-bold flex items-center space-x-2 transition-colors ${
              activeTab === 'transfers'
                ? 'bg-amber-800 text-white shadow-xs'
                : 'text-stone-600 hover:text-stone-900 hover:bg-stone-100'
            }`}
          >
            <ArrowLeftRight className="w-4 h-4" />
            <span>Inter-Branch Transfers ({transfers.length})</span>
          </button>

          <button
            type="button"
            onClick={() => setActiveTab('analytics')}
            className={`shrink-0 whitespace-nowrap px-4 py-1.5 rounded-lg text-xs font-bold flex items-center space-x-2 transition-colors ${
              activeTab === 'analytics'
                ? 'bg-amber-800 text-white shadow-xs'
                : 'text-stone-600 hover:text-stone-900 hover:bg-stone-100'
            }`}
          >
            <TrendingUp className="w-4 h-4" />
            <span>Admin Multi-Branch Analytics & Cashiers</span>
          </button>

          <button
            type="button"
            onClick={() => setActiveTab('branches')}
            className={`shrink-0 whitespace-nowrap px-4 py-1.5 rounded-lg text-xs font-bold flex items-center space-x-2 transition-colors ${
              activeTab === 'branches'
                ? 'bg-amber-800 text-white shadow-xs'
                : 'text-stone-600 hover:text-stone-900 hover:bg-stone-100'
            }`}
          >
            <Building2 className="w-4 h-4" />
            <span>Store Locations Directory ({branches.length})</span>
          </button>
        </div>
      </div>

      {/* Main Content Area */}
      <div className="flex-1 overflow-y-auto p-4 sm:p-6">
        {loadError && (
          <div role="alert" className="mb-4 p-3 bg-rose-50 border border-rose-200 rounded-xl text-xs font-semibold text-rose-800 flex items-center justify-between gap-3">
            <span className="flex items-center space-x-2">
              <AlertTriangle className="w-4 h-4 shrink-0" />
              <span>{loadError} Data below may be missing or out of date.</span>
            </span>
            <button type="button" onClick={loadAll} disabled={isLoading} className="inline-flex items-center space-x-1 px-3 py-1.5 bg-rose-700 hover:bg-rose-800 disabled:opacity-50 text-white rounded-lg font-bold shrink-0">
              <RefreshCw className={`w-3.5 h-3.5 ${isLoading ? 'animate-spin' : ''}`} />
              <span>Retry</span>
            </button>
          </div>
        )}
        {/* ================= TAB 1: STOCK MATRIX ================= */}
        {activeTab === 'matrix' && (
          <div className="space-y-4">
            {/* Example Banner matching user prompt */}
            <div className="bg-gradient-to-r from-amber-900 to-stone-900 text-white p-4 rounded-xl shadow-xs flex flex-col md:flex-row md:items-center justify-between gap-3">
              <div className="space-y-1">
                <span className="px-2 py-0.5 bg-amber-500/30 text-amber-300 text-[11px] font-bold rounded uppercase tracking-wide">
                  Live Multi-Store Inventory Matrix
                </span>
                <h3 className="text-sm font-bold">Per-Branch Stock Breakdown</h3>
                <p className="text-xs text-stone-300">
                  Each row shows live stock per branch and the total across all branches.
                </p>
              </div>

              <div className="flex items-center space-x-2">
                <button
                  type="button"
                  onClick={() => setShowTransferModal(true)}
                  className="px-3.5 py-1.5 bg-amber-700 hover:bg-amber-800 text-white rounded-lg text-xs font-bold shadow-xs transition-colors"
                >
                  Move Stock Between Stores →
                </button>
              </div>
            </div>

            {/* Matrix Filters */}
            <div className="bg-white p-4 rounded-xl border border-stone-200 shadow-xs flex flex-wrap items-center justify-between gap-3">
              <div className="flex items-center space-x-2 flex-1 min-w-[280px]">
                <div className="relative flex-1">
                  <Search className="w-4 h-4 absolute left-3 top-1/2 -translate-y-1/2 text-stone-400" />
                  <input
                    type="text"
                    placeholder="Search by product name, SKU or category (e.g. Falcon, Cement, PVC)..."
                    aria-label="Search by product name, SKU or category (e.g. Falcon, Cement, PVC)"
                    value={matrixSearch}
                    onChange={(e) => setMatrixSearch(e.target.value)}
                    className="w-full pl-9 pr-3 py-1.5 bg-stone-50 border border-stone-300 rounded-lg text-xs focus:ring-2 focus:ring-amber-500 focus:bg-white focus:outline-none"
                  />
                </div>

                {matrixSearch && (
                  <button
                    type="button"
                    onClick={() => setMatrixSearch('')}
                    className="text-xs text-stone-500 hover:text-stone-800 font-bold"
                  >
                    Clear
                  </button>
                )}
              </div>

              {/* Cement Quick Toggle */}
              <div className="flex items-center space-x-2">
                <button
                  type="button"
                  onClick={() => setCementOnly(!cementOnly)}
                  className={`px-3 py-1.5 rounded-lg text-xs font-bold border transition-colors ${
                    cementOnly
                      ? 'bg-amber-800 text-white border-amber-900'
                      : 'bg-stone-50 text-stone-700 border-stone-300 hover:bg-stone-100'
                  }`}
                >
                  {cementOnly ? '✓ Cement & Aggregates Only' : 'Filter Cement Category'}
                </button>

              </div>
            </div>

            {/* Matrix Table */}
            <div className="bg-white rounded-xl border border-stone-200 shadow-xs overflow-x-auto">
              <div className="overflow-x-auto">
                <table className="w-full text-left text-xs">
                  <thead className="bg-stone-900 text-white uppercase text-[11px] font-bold">
                    <tr>
                      <th className="py-3 px-4">Item Details</th>
                      <th className="py-3 px-3">Category & Price</th>
                      <th className="py-3 px-3 text-center bg-stone-800">Total System Stock</th>
                      {matrixColumns.map((branch) => (
                        <th key={branch.id} className="py-3 px-3 text-center border-l border-stone-800">
                          <div className="flex flex-col items-center">
                            <span>{branch.name}</span>
                            <span className="text-[11px] font-normal text-amber-400 font-mono">
                              ({branch.code}){isTruthyFlag(branch.is_main) ? ' ★' : ''}
                            </span>
                          </div>
                        </th>
                      ))}
                      <th className="py-3 px-4 text-center">Transfer Action</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-stone-200">
                    {filteredMatrix.length === 0 ? (
                      <tr>
                        <td colSpan={4 + matrixColumns.length} className="py-8 text-center text-stone-400">
                          No products found matching your search or filters.
                        </td>
                      </tr>
                    ) : (
                      filteredMatrix.slice(0, matrixVisibleCount).map((item) => (
                        <tr key={item.id} className="hover:bg-amber-50/30 transition-colors">
                          <td className="py-3 px-4">
                            <div className="font-bold text-stone-900">{item.name}</div>
                            <div className="text-[11px] text-stone-500 font-mono">
                              SKU: {item.sku} | Unit: {item.unit}
                            </div>
                          </td>
                          <td className="py-3 px-3">
                            <span className="font-semibold text-stone-800">{item.category_name || 'General'}</span>
                            <div className="text-[11px] text-stone-500">{formatCurrency(Number(item.selling_price || 0))} / {item.unit}</div>
                          </td>
                          <td className="py-3 px-3 text-center bg-stone-50/60 font-mono font-black text-sm text-stone-900">
                            {item.total_stock} <span className="text-[11px] font-normal text-stone-500">{item.unit}</span>
                          </td>
                          {matrixColumns.map((branch) => {
                            const bStock = item.branches?.find((b) => b.branch_id === branch.id);
                            const stockCount = bStock ? bStock.current_stock : 0;
                            const isOut = stockCount <= 0;
                            // Matrix does not expose per-branch minimum stock.
                            const isLow = false;

                            return (
                              <td key={branch.id} className="py-3 px-3 text-center border-l border-stone-100">
                                <span
                                  className={`inline-block font-mono font-bold px-2.5 py-1 rounded text-xs ${
                                    isOut
                                      ? 'bg-rose-100 text-rose-800'
                                      : isLow
                                      ? 'bg-amber-100 text-amber-800'
                                      : 'bg-emerald-100 text-emerald-800'
                                  }`}
                                >
                                  {stockCount} {item.unit}
                                </span>
                              </td>
                            );
                          })}
                          <td className="py-3 px-4 text-center">
                            <button
                              type="button"
                              onClick={() => setShowTransferModal(true)}
                              className="px-2.5 py-1 bg-stone-100 hover:bg-amber-800 hover:text-white text-stone-700 rounded font-bold text-xs transition-colors border border-stone-300 shadow-2xs"
                              title={`Transfer ${item.name} between stores`}
                            >
                              Transfer
                            </button>
                          </td>
                        </tr>
                      ))
                    )}
                  </tbody>
                </table>
              </div>
              {filteredMatrix.length > matrixVisibleCount && (
                <button type="button" onClick={() => setMatrixVisibleCount((v) => v + 100)} className="w-full py-2.5 text-xs font-bold text-amber-800 hover:bg-amber-50 border-t border-stone-200">
                  Show more products (showing {matrixVisibleCount} of {filteredMatrix.length})
                </button>
              )}
            </div>
          </div>
        )}

        {/* ================= TAB 2: INTER-BRANCH TRANSFERS ================= */}
        {activeTab === 'transfers' && (
          <div className="space-y-4">
            <div className="flex items-center justify-between">
              <div>
                <h3 className="text-sm font-bold text-stone-900">Stock Transfer Audit Logs</h3>
                <p className="text-xs text-stone-500">
                  History of inventory dispatched and received across branches
                </p>
              </div>

              <button
                type="button"
                onClick={() => setShowTransferModal(true)}
                className="px-3.5 py-2 bg-amber-700 hover:bg-amber-800 text-white rounded-lg text-xs font-bold flex items-center space-x-1.5 shadow-xs transition-colors"
              >
                <Plus className="w-4 h-4" />
                <span>New Stock Transfer</span>
              </button>
            </div>

            {reversalFeedback && (
              <div
                role="alert"
                className={`p-3 rounded-xl text-xs font-semibold border flex items-center justify-between gap-3 ${
                  reversalFeedback.type === 'success'
                    ? 'bg-emerald-50 border-emerald-200 text-emerald-800'
                    : 'bg-rose-50 border-rose-200 text-rose-800'
                }`}
              >
                <span>{reversalFeedback.message}</span>
                <button
                  type="button"
                  onClick={() => setReversalFeedback(null)}
                  className="shrink-0 font-bold hover:underline"
                >
                  Dismiss
                </button>
              </div>
            )}

            <div className="bg-white rounded-xl border border-stone-200 shadow-xs overflow-x-auto">
              <table className="w-full text-left text-xs">
                <thead className="bg-stone-100 text-stone-700 uppercase font-bold text-[11px] border-b border-stone-200">
                  <tr>
                    <th className="py-3 px-4">Transfer #</th>
                    <th className="py-3 px-3">Date</th>
                    <th className="py-3 px-3">Source Store (From)</th>
                    <th className="py-3 px-3">Destination Store (To)</th>
                    <th className="py-3 px-3 text-center">Items Transferred</th>
                    <th className="py-3 px-3 text-center">Total Units</th>
                    <th className="py-3 px-3 text-center">Status</th>
                    <th className="py-3 px-4">Created By</th>
                    {isAdmin && <th className="py-3 px-4 text-center">Action</th>}
                  </tr>
                </thead>
                <tbody className="divide-y divide-stone-200">
                  {transfers.length === 0 ? (
                    <tr>
                      <td colSpan={isAdmin ? 9 : 8} className="py-8 text-center text-stone-400">
                        No stock transfers recorded yet. Click "New Stock Transfer" to move goods.
                      </td>
                    </tr>
                  ) : (
                    transfers.slice(0, transfersVisibleCount).map((t) => (
                      <tr key={t.id} className="hover:bg-stone-50">
                        <td className="py-3 px-4 font-mono font-bold text-stone-900">
                          {t.transfer_number}
                          {t.reversal_of_id && (
                            <div className="font-sans text-[11px] font-semibold text-rose-700">
                              Reversal of {t.original_transfer_number || `#${t.reversal_of_id}`}
                            </div>
                          )}
                          {t.status === 'REVERSED' && t.reversal_number && (
                            <div className="font-sans text-[11px] font-semibold text-rose-700">
                              Reversed by {t.reversal_number}
                              {t.reversed_by_name ? ` (${t.reversed_by_name})` : ''}
                            </div>
                          )}
                        </td>
                        <td className="py-3 px-3 text-stone-600">
                          {new Date(t.transfer_date).toLocaleDateString('en-PK')}
                        </td>
                        <td className="py-3 px-3">
                          <span className="font-semibold text-stone-900">{t.from_branch_name}</span>
                          <span className="text-[11px] text-stone-500 ml-1">({branches.find((b) => b.id === t.from_branch_id)?.code || `#${t.from_branch_id}`})</span>
                        </td>
                        <td className="py-3 px-3">
                          <span className="font-semibold text-stone-900">{t.to_branch_name}</span>
                          <span className="text-[11px] text-stone-500 ml-1">({branches.find((b) => b.id === t.to_branch_id)?.code || `#${t.to_branch_id}`})</span>
                        </td>
                        <td className="py-3 px-3 text-center font-bold text-stone-800">
                          {t.items_count || 1} item(s)
                        </td>
                        <td className="py-3 px-3 text-center font-mono font-bold text-amber-800">
                          {Number((t as any).total_units ?? t.total_quantity ?? 0)} units
                        </td>
                        <td className="py-3 px-3 text-center">
                          <span
                            className={`px-2 py-0.5 rounded text-[11px] font-bold uppercase ${
                              t.status === 'REVERSED'
                                ? 'bg-rose-100 text-rose-800'
                                : t.reversal_of_id
                                ? 'bg-amber-100 text-amber-800'
                                : 'bg-emerald-100 text-emerald-800'
                            }`}
                          >
                            {t.reversal_of_id && t.status !== 'REVERSED' ? 'REVERSAL' : t.status}
                          </span>
                        </td>
                        <td className="py-3 px-4 text-stone-700">
                          {t.created_by_name || '—'}
                        </td>
                        {isAdmin && (
                          <td className="py-3 px-4 text-center">
                            {t.status === 'COMPLETED' && !t.reversal_of_id && !t.reversed_at ? (
                              <button
                                type="button"
                                disabled={isReversing}
                                onClick={() => {
                                  setReversingTransfer(t);
                                  setReversalReason('');
                                  setReversalError(null);
                                }}
                                className="inline-flex items-center space-x-1 px-2.5 py-1 bg-white hover:bg-rose-700 hover:text-white disabled:opacity-50 text-rose-700 rounded font-bold text-xs transition-colors border border-rose-300 shadow-2xs"
                                title={`Reverse transfer ${t.transfer_number}`}
                              >
                                <RotateCcw className="w-3.5 h-3.5" />
                                <span>Reverse</span>
                              </button>
                            ) : (
                              <span className="text-stone-400">—</span>
                            )}
                          </td>
                        )}
                      </tr>
                    ))
                  )}
                </tbody>
              </table>
              {transfers.length > transfersVisibleCount && (
                <button type="button" onClick={() => setTransfersVisibleCount((v) => v + 50)} className="w-full py-2.5 text-xs font-bold text-amber-800 hover:bg-amber-50 border-t border-stone-200">
                  Show more transfers (showing {transfersVisibleCount} of {transfers.length})
                </button>
              )}
            </div>
          </div>
        )}

        {/* ================= TAB 3: ADMIN MULTI-BRANCH ANALYTICS ================= */}
        {activeTab === 'analytics' && (
          <div className="space-y-6">
            <div>
              <div className="flex items-center justify-between mb-3">
                <h3 className="text-sm font-bold text-stone-900">Comparative Store Performance</h3>
                <span className="text-xs text-stone-500">Month to date, per branch</span>
              </div>
              {/* BIZ-14 basis label */}
              <div className="p-3 mb-3 bg-amber-50 border border-amber-200 rounded-lg text-xs text-amber-900">
                <strong>Sale-date basis:</strong> branch figures use the sale date at current net values, so a later return or void restates the original period. Profit &amp; Loss uses event-period basis, so totals can differ for the same dates.
              </div>

              {analyticsError ? (
                <div className="p-4 bg-amber-50 border border-amber-200 rounded-xl text-xs font-semibold text-amber-900 flex items-center space-x-2">
                  <AlertTriangle className="w-4 h-4 shrink-0" />
                  <span>
                    {analyticsError} Branch comparison analytics are available to ADMIN accounts only.
                  </span>
                </div>
              ) : analytics.length === 0 ? (
                <div className="p-8 text-center text-xs text-stone-400 bg-white border border-stone-200 rounded-xl">
                  No branch sales recorded this month yet.
                </div>
              ) : (
                <>
                  <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
                    {analytics.map((bp) => {
                      const isMain = isTruthyFlag(branches.find((b) => b.id === bp.id)?.is_main);
                      return (
                        <div
                          key={bp.id}
                          className="bg-white rounded-xl border border-stone-200 p-5 shadow-xs space-y-3"
                        >
                          <div className="flex items-center justify-between border-b border-stone-100 pb-3">
                            <div>
                              <h4 className="font-black text-sm text-stone-900">{bp.name}</h4>
                              <span className="text-[11px] font-mono text-stone-500 uppercase font-bold">
                                Code: {bp.code} {isMain ? '• Central Store' : ''}
                              </span>
                            </div>
                            <span
                              className={`w-2.5 h-2.5 rounded-full ${isMain ? 'bg-amber-700' : 'bg-emerald-500'}`}
                            />
                          </div>

                          <div className="grid grid-cols-2 gap-2 text-xs">
                            <div className="bg-stone-50 p-2 rounded-lg">
                              <span className="text-[11px] text-stone-500 font-bold uppercase">Revenue (MTD)</span>
                              <div className="font-black text-stone-900 text-sm">
                                {formatCurrency(bp.total_revenue)}
                              </div>
                              <span className="text-[11px] text-stone-500">{bp.total_invoices} invoices</span>
                            </div>

                            <div className="bg-emerald-50 p-2 rounded-lg">
                              <span className="text-[11px] text-emerald-700 font-bold uppercase">Cash Collected</span>
                              <div className="font-black text-emerald-900 text-sm">
                                {formatCurrency(bp.total_cash_collected)}
                              </div>
                              <span className="text-[11px] text-emerald-600">Paid amount (MTD)</span>
                            </div>
                          </div>

                          <div className="pt-2 border-t border-stone-100 flex items-center justify-between text-xs text-stone-600">
                            <span>Gross Profit:</span>
                            <strong className={bp.total_gross_profit < 0 ? 'text-rose-700' : 'text-stone-900'}>{formatCurrency(bp.total_gross_profit)}</strong>
                          </div>

                          <div className="flex items-center justify-between text-xs text-stone-600">
                            <span>Credit Due (Khata):</span>
                            <strong className="text-rose-700">{formatCurrency(bp.total_credit_due)}</strong>
                          </div>

                          <div className="flex items-center justify-between text-xs text-stone-600">
                            <span>Returns:</span>
                            <strong className="text-stone-900">{formatCurrency(bp.total_returns)}</strong>
                          </div>
                        </div>
                      );
                    })}
                  </div>

                  <div className="bg-white rounded-xl border border-stone-200 shadow-xs overflow-x-auto mt-6">
                    <table className="w-full text-left text-xs">
                      <thead className="bg-stone-900 text-white uppercase font-bold text-[11px]">
                        <tr>
                          <th className="py-3 px-4">Branch</th>
                          <th className="py-3 px-3 text-center">Invoices</th>
                          <th className="py-3 px-3 text-right">Revenue</th>
                          <th className="py-3 px-3 text-right">Gross Profit</th>
                          <th className="py-3 px-3 text-right">Collected</th>
                          <th className="py-3 px-3 text-right">Credit Due</th>
                          <th className="py-3 px-4 text-right">Returns</th>
                        </tr>
                      </thead>
                      <tbody className="divide-y divide-stone-200">
                        {analytics.map((bp) => (
                          <tr key={bp.id} className="hover:bg-stone-50">
                            <td className="py-3 px-4 font-bold text-stone-900">
                              {bp.name}{' '}
                              <span className="text-[11px] text-stone-500 font-mono">({bp.code})</span>
                            </td>
                            <td className="py-3 px-3 text-center font-bold font-mono">{bp.total_invoices}</td>
                            <td className="py-3 px-3 text-right font-mono font-bold text-stone-800">
                              {formatCurrency(bp.total_revenue)}
                            </td>
                            <td className={`py-3 px-3 text-right font-mono font-bold ${bp.total_gross_profit < 0 ? 'text-rose-700' : 'text-emerald-700'}`}>
                              {formatCurrency(bp.total_gross_profit)}
                            </td>
                            <td className="py-3 px-3 text-right font-mono text-stone-600">
                              {formatCurrency(bp.total_cash_collected)}
                            </td>
                            <td className="py-3 px-3 text-right font-mono text-rose-700">
                              {formatCurrency(bp.total_credit_due)}
                            </td>
                            <td className="py-3 px-4 text-right font-mono text-stone-600">
                              {formatCurrency(bp.total_returns)}
                            </td>
                          </tr>
                        ))}
                      </tbody>
                    </table>
                  </div>
                </>
              )}
            </div>
          </div>
        )}

        {/* ================= TAB 4: STORE DIRECTORY ================= */}
        {activeTab === 'branches' && (
          <div className="space-y-4">
            <div className="flex items-center justify-between">
              <div>
                <h3 className="text-sm font-bold text-stone-900">Branch Locations Directory</h3>
                <p className="text-xs text-stone-500">
                  Manage physical store locations, warehouses, manager contacts, and addresses
                </p>
              </div>

              <button
                type="button"
                onClick={() => {
                  setEditingBranch(null);
                  setShowBranchModal(true);
                }}
                className="px-3.5 py-2 bg-amber-700 hover:bg-amber-800 text-white rounded-lg text-xs font-bold flex items-center space-x-1.5 shadow-xs transition-colors"
              >
                <Plus className="w-4 h-4" />
                <span>Add Store Location</span>
              </button>
            </div>

            <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
              {branches.map((b) => (
                <div
                  key={b.id}
                  className="bg-white rounded-xl border border-stone-200 p-5 shadow-xs flex flex-col justify-between space-y-4"
                >
                  <div className="space-y-2">
                    <div className="flex items-start justify-between">
                      <div className="flex items-center space-x-2">
                        <div className="w-8 h-8 rounded-lg bg-stone-100 flex items-center justify-center text-stone-800 font-bold">
                          <Building2 className="w-4 h-4" />
                        </div>
                        <div>
                          <h4 className="font-bold text-sm text-stone-900">{b.name}</h4>
                          <span className="font-mono text-[11px] font-bold text-stone-500">
                            Code: {b.code}
                          </span>
                        </div>
                      </div>
                      {isTruthyFlag(b.is_main) && (
                        <span className="px-2 py-0.5 bg-amber-100 text-amber-900 text-[11px] font-black rounded uppercase">
                          Central Hub
                        </span>
                      )}
                    </div>

                    <div className="text-xs text-stone-600 space-y-1 pt-2 border-t border-stone-100">
                      <div>
                        <strong className="text-stone-700">Address:</strong> {b.address || 'Not specified'}
                      </div>
                      <div>
                        <strong className="text-stone-700">Phone:</strong> {b.phone || 'Not specified'}
                      </div>
                      <div>
                        <strong className="text-stone-700">Manager:</strong> {b.manager_name || 'Not assigned'}
                      </div>
                      <div>
                        <strong className="text-stone-700">Status:</strong>{' '}
                        <span
                          className={`font-bold ${
                            b.status === 'ACTIVE' ? 'text-emerald-700' : 'text-rose-700'
                          }`}
                        >
                          {b.status}
                        </span>
                      </div>
                    </div>
                  </div>

                  <div className="pt-3 border-t border-stone-100 flex items-center justify-between">
                    <button
                      type="button"
                      onClick={async () => {
                        const ok = await switchBranch(b.id);
                        if (!ok) {
                          setSourceError('switch', 'Could not switch branch. You are still on the previous branch — please try again.');
                          return;
                        }
                        setSourceError('switch', null);
                        loadAll();
                      }}
                      className={`px-3 py-1.5 rounded text-xs font-bold transition-colors ${
                        (user?.branch_id || currentBranch?.id) === b.id
                          ? 'bg-emerald-100 text-emerald-800'
                          : 'bg-stone-100 hover:bg-stone-200 text-stone-700'
                      }`}
                    >
                      {(user?.branch_id || currentBranch?.id) === b.id ? '✓ Current Terminal' : 'Set as Current'}
                    </button>

                    <button
                      type="button"
                      onClick={() => {
                        setEditingBranch(b);
                        setShowBranchModal(true);
                      }}
                      className="p-2 text-stone-400 hover:text-stone-800 rounded transition-colors"
                      title="Edit Branch Information"
                    >
                      <Edit2 className="w-4 h-4" />
                    </button>
                  </div>
                </div>
              ))}
            </div>
          </div>
        )}
      </div>

      {/* M-20: Reverse Transfer Confirm Modal (ADMIN only) */}
      {isAdmin && reversingTransfer && (
        <div className="fixed inset-0 z-[100] bg-stone-950/60 flex items-center justify-center p-4" role="alertdialog" aria-modal="true" aria-label="Reverse stock transfer">
          <div className="bg-white rounded-2xl shadow-xl w-full max-w-md p-5 space-y-4">
            <div className="flex items-start space-x-3">
              <div className="w-9 h-9 rounded-xl bg-rose-100 text-rose-700 flex items-center justify-center shrink-0">
                <RotateCcw className="w-5 h-5" />
              </div>
              <div>
                <h3 className="text-sm font-black text-stone-900">
                  Reverse transfer {reversingTransfer.transfer_number}?
                </h3>
                <p className="text-xs text-stone-500 mt-1">
                  {Number((reversingTransfer as any).total_units ?? reversingTransfer.total_quantity ?? 0)} units
                  ({reversingTransfer.items_count || 1} item(s)) will move back from{' '}
                  <strong>{reversingTransfer.to_branch_name}</strong> to{' '}
                  <strong>{reversingTransfer.from_branch_name}</strong>, restoring the exact batch
                  layers and costs. The original transfer will be marked REVERSED and a linked
                  reversal record will be created. This cannot be undone.
                </p>
                <p className="text-xs text-amber-800 bg-amber-50 border border-amber-200 rounded-lg p-2 mt-2">
                  If any of this stock has already been sold or moved from{' '}
                  {reversingTransfer.to_branch_name}, the reversal will be blocked and nothing
                  will change.
                </p>
              </div>
            </div>

            <div>
              <label htmlFor="reversal-reason" className="block text-xs font-bold text-stone-700 mb-1">
                Reason (optional)
              </label>
              <input
                id="reversal-reason"
                type="text"
                value={reversalReason}
                onChange={(e) => setReversalReason(e.target.value)}
                maxLength={500}
                placeholder="e.g. Sent to the wrong branch"
                className="w-full px-3 py-2 bg-stone-50 border border-stone-300 rounded-lg text-xs focus:ring-2 focus:ring-rose-500 focus:bg-white focus:outline-none"
              />
            </div>

            {reversalError && (
              <div role="alert" className="p-3 bg-rose-50 border border-rose-200 rounded-xl text-xs font-semibold text-rose-800 flex items-start space-x-2">
                <AlertTriangle className="w-4 h-4 shrink-0 mt-0.5" />
                <span>{reversalError}</span>
              </div>
            )}

            <div className="flex items-center justify-end gap-2 pt-1">
              <button
                type="button"
                disabled={isReversing}
                onClick={() => {
                  setReversingTransfer(null);
                  setReversalReason('');
                  setReversalError(null);
                }}
                className="px-3.5 py-2 bg-stone-100 hover:bg-stone-200 disabled:opacity-50 text-stone-700 rounded-lg text-xs font-bold transition-colors"
              >
                Cancel
              </button>
              <button
                type="button"
                disabled={isReversing}
                onClick={confirmReverseTransfer}
                className="inline-flex items-center space-x-1.5 px-3.5 py-2 bg-rose-700 hover:bg-rose-800 disabled:opacity-50 text-white rounded-lg text-xs font-bold shadow-xs transition-colors"
              >
                <RotateCcw className={`w-3.5 h-3.5 ${isReversing ? 'animate-spin' : ''}`} />
                <span>{isReversing ? 'Reversing…' : 'Reverse Transfer'}</span>
              </button>
            </div>
          </div>
        </div>
      )}

      {/* Stock Transfer Modal */}
      {showTransferModal && (
        <StockTransferModal
          branches={branches}
          stockMatrix={stockMatrix}
          onClose={() => setShowTransferModal(false)}
          onTransferSuccess={() => {
            loadAll();
          }}
        />
      )}

      {/* Branch Form Modal */}
      {showBranchModal && (
        <BranchFormModal
          branch={editingBranch}
          onClose={() => {
            setShowBranchModal(false);
            setEditingBranch(null);
          }}
          onSuccess={() => {
            loadAll();
          }}
        />
      )}
    </div>
  );
};
