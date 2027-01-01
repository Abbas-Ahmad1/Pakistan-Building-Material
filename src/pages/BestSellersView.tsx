import React, { useState, useEffect, useRef } from 'react';
import {
  Flame,
  AlertTriangle,
  Clock,
  RefreshCw,
} from 'lucide-react';
import { apiRequest } from '../services/api';
import { Branch } from '../types';

export const BestSellersView: React.FC = () => {
  const [data, setData] = useState<{
    bestsellers: any[];
    low_stock: any[];
    dead_stock: any[];
  }>({
    bestsellers: [],
    low_stock: [],
    dead_stock: [],
  });
  const [isLoading, setIsLoading] = useState(true);
  const [errorMessage, setErrorMessage] = useState<string | null>(null);
  // F-10: backend bestsellers accepts branch_id (absent/all = every
  // branch); this screen is ADMIN-only, so the filter always shows.
  const [branches, setBranches] = useState<Branch[]>([]);
  const [selectedBranch, setSelectedBranch] = useState('all');
  // F-07: dead-stock is global-only on the backend (branch_id is
  // rejected) and capped at 100 items with full-set totals; surface
  // both instead of implying the branch filter covers it.
  const [deadTotal, setDeadTotal] = useState<number | null>(null);
  const [lowTruncated, setLowTruncated] = useState(false);

  const dataSeqRef = useRef(0);
  const [showAllLow, setShowAllLow] = useState(false);
  const [showAllDead, setShowAllDead] = useState(false);
  const fetchData = async () => {
    const seq = ++dataSeqRef.current;
    setIsLoading(true);
    try {
      // Backend shapes:
      //  GET /api/reports/bestsellers?limit=15 -> data: [{ id, name, sku, unit,
      //    category_name, units_sold, total_revenue, total_profit }] (month to date)
      //  GET /api/reports/dead-stock?days=60   -> data: { items: [{ ..., tied_capital,
      //    last_sold_date }], total_tied_capital, ... }
      //  Low/out-of-stock lists come from /api/products?stock_status=...
      // F-07: the branch filter must cover low/out stock too, not
      // only best sellers. /api/products scopes stock to one
      // branch_id (default: the ADMIN's own branch), so "All
      // Branches" fans out per branch and tags each alert with its
      // branch. Dead stock stays global (backend rejects branch_id).
      const branchQs = selectedBranch !== 'all'
        ? `&branch_id=${encodeURIComponent(selectedBranch)}`
        : '';
      let branchList = branches;
      if (selectedBranch === 'all' && branchList.length === 0) {
        const bRes = await apiRequest<Branch[]>('/api/branches');
        if (bRes.success && Array.isArray(bRes.data)) {
          branchList = bRes.data;
          setBranches(bRes.data);
        }
      }
      const stockBranches =
        selectedBranch !== 'all'
          ? [{ id: Number(selectedBranch), name: branches.find((b) => String(b.id) === selectedBranch)?.name || '' }]
          : branchList.map((b) => ({ id: b.id, name: b.name }));
      const stockCalls = stockBranches.flatMap((b) => [
        apiRequest<any[]>(`/api/products?stock_status=out_of_stock&branch_id=${b.id}&limit=1000`),
        apiRequest<any[]>(`/api/products?stock_status=low_stock&branch_id=${b.id}&limit=1000`),
      ]);
      const [bestRes, deadRes, ...stockRes] = await Promise.all([
        apiRequest<any[]>(`/api/reports/bestsellers?limit=15${branchQs}`),
        apiRequest<any>('/api/reports/dead-stock?days=60'),
        ...stockCalls,
      ]);
      if (seq !== dataSeqRef.current) return;
      const errors: string[] = [];
      if (!bestRes.success) errors.push(bestRes.message || 'Failed to load best sellers.');
      if (!deadRes.success) errors.push(deadRes.message || 'Failed to load dead stock.');
      const lowStock: any[] = [];
      let truncated = false;
      stockRes.forEach((res, i) => {
        const branch = stockBranches[Math.floor(i / 2)];
        if (!res.success) {
          errors.push(res.message || 'Failed to load stock alerts.');
          return;
        }
        const rows = Array.isArray(res.data) ? res.data : [];
        if (res.total !== undefined && res.total !== null && Number(res.total) > rows.length) {
          truncated = true;
        }
        for (const row of rows) {
          lowStock.push({ ...row, _branch_id: branch?.id, _branch_name: branch?.name || '' });
        }
      });
      setLowTruncated(truncated);
      setErrorMessage(errors.length ? errors.join(' ') : null);
      setDeadTotal(
        deadRes.success && deadRes.data?.total_items_count !== undefined
          ? Number(deadRes.data.total_items_count)
          : null
      );
      setData({
        bestsellers: bestRes.success && Array.isArray(bestRes.data) ? bestRes.data : [],
        low_stock: lowStock,
        dead_stock:
          deadRes.success && Array.isArray(deadRes.data?.items) ? deadRes.data.items : [],
      });
    } catch (err) {
      console.error('Error fetching bestsellers:', err);
      setErrorMessage('Failed to load best sellers report.');
    } finally {
      if (seq === dataSeqRef.current) setIsLoading(false);
    }
  };

  useEffect(() => {
    fetchData();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [selectedBranch]);

  useEffect(() => {
    (async () => {
      try {
        const res = await apiRequest<Branch[]>('/api/branches');
        if (res.success && Array.isArray(res.data)) setBranches(res.data);
      } catch (err) {
        console.error('Error fetching branches:', err);
      }
    })();
  }, []);

  return (
    <div className="flex-1 p-3 sm:p-6 lg:p-8 bg-stone-50 overflow-y-auto space-y-6">
      {/* Header */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
          <h1 className="text-xl lg:text-2xl font-black text-stone-900 tracking-tight flex items-center space-x-2">
            <Flame className="w-6 h-6 text-amber-600" />
            <span>Best Sellers & Inventory Velocity</span>
          </h1>
          <p className="text-xs text-stone-600 mt-0.5">
            Identify your highest-grossing products, fast-moving items, low-stock restock alerts, and dormant capital.
          </p>
        </div>

        <div className="flex flex-wrap items-center gap-2">
          <select
            aria-label="Filter best sellers by branch"
            value={selectedBranch}
            onChange={(e) => setSelectedBranch(e.target.value)}
            className="flex-1 min-w-0 w-full sm:w-auto px-3 py-2 bg-white border border-stone-200 rounded-lg text-xs font-semibold focus:outline-none focus:ring-1 focus:ring-amber-500"
            title="Filter by branch"
          >
            <option value="all">All Branches</option>
            {branches.map((b) => (
              <option key={b.id} value={String(b.id)}>
                {b.name}{b.code ? ` (${b.code})` : ''}
              </option>
            ))}
          </select>
        <button
          type="button"
          onClick={fetchData}
          className="shrink-0 whitespace-nowrap inline-flex items-center space-x-1.5 px-3 py-2 bg-stone-200 hover:bg-stone-300 text-stone-800 rounded-lg text-xs font-bold transition-colors"
        >
          <RefreshCw className="w-3.5 h-3.5" />
          <span>Refresh Analysis</span>
        </button>
        </div>
      </div>

      {errorMessage && (
        <div className="p-3.5 rounded-lg bg-red-50 border border-red-200 text-red-800 text-xs font-semibold">
          {errorMessage}
        </div>
      )}

      {isLoading ? (
        <div className="py-16 text-center text-stone-400 bg-white rounded-xl border border-stone-200">
          <RefreshCw className="w-6 h-6 animate-spin mx-auto mb-2 text-amber-600" />
          Calculating product velocity & sales ranks...
        </div>
      ) : (
        <div className="space-y-6">
          {/* SECTION 1: TOP BEST SELLERS */}
          <div className="bg-white rounded-xl border border-stone-200 shadow-xs overflow-hidden">
            <div className="p-4 bg-stone-900 text-white flex flex-col gap-2 sm:flex-row sm:justify-between sm:items-center">
              <div className="flex items-center space-x-2">
                <Flame className="w-5 h-5 text-amber-500" />
                <h2 className="font-bold text-sm">Top 15 Fast-Moving & Highest Revenue Products</h2>
              </div>
              <span className="text-xs text-stone-400">This month by sale date, ranked by units sold, net of returns recorded up to now. Revenue and profit are after bill discounts and returns; a later return restates this list (Profit &amp; Loss is event-period, so totals can differ).</span>
            </div>

            <div className="overflow-x-auto">
              <table className="w-full min-w-[640px] text-left border-collapse text-xs">
                <thead>
                  <tr className="bg-stone-50 text-stone-600 font-bold uppercase border-b border-stone-200 text-[11px] tracking-wider">
                    <th className="py-3 px-4 text-center">Rank</th>
                    <th className="py-3 px-4">Product Name & SKU</th>
                    <th className="py-3 px-4">Category</th>
                    <th className="py-3 px-4 text-center">Units Sold</th>
                    <th className="py-3 px-4 text-right">Total Revenue</th>
                    <th className="py-3 px-4 text-right">Profit Generated</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-stone-200">
                  {data.bestsellers.length === 0 ? (
                    <tr>
                      <td colSpan={5} className="py-8 text-center text-stone-400">
                        No sales data available yet this month to rank products.
                      </td>
                    </tr>
                  ) : (
                    data.bestsellers.map((item, idx) => (
                      <tr key={item.id} className="hover:bg-stone-50/80 transition-colors">
                        <td className="py-3 px-4 text-center">
                          <span
                            className={`inline-flex items-center justify-center w-6 h-6 rounded-full text-xs font-black ${
                              idx === 0
                                ? 'bg-amber-400 text-stone-900'
                                : idx === 1
                                ? 'bg-stone-300 text-stone-900'
                                : idx === 2
                                ? 'bg-amber-700 text-white'
                                : 'bg-stone-100 text-stone-600'
                            }`}
                          >
                            {idx + 1}
                          </span>
                        </td>

                        <td className="py-3 px-4">
                          <div className="font-bold text-stone-900">{item.name}</div>
                          <span className="font-mono text-[11px] text-stone-400">{item.sku}</span>
                        </td>

                        <td className="py-3 px-4">
                          <span className="text-[11px] text-stone-600">{item.category_name || '-'}</span>
                        </td>

                        <td className="py-3 px-4 text-center font-black text-amber-800 text-sm">
                          {Number(item.units_sold) || 0}{' '}
                          <span className="text-[11px] font-normal text-stone-500">{item.unit}</span>
                        </td>

                        <td className="py-3 px-4 text-right font-black text-stone-900">
                          Rs. {(Number(item.total_revenue) || 0).toLocaleString()}
                        </td>

                        <td className={`py-3 px-4 text-right font-bold ${(Number(item.total_profit) || 0) < 0 ? 'text-rose-700' : 'text-emerald-700'}`}>
                          Rs. {(Number(item.total_profit) || 0).toLocaleString()}
                        </td>
                      </tr>
                    ))
                  )}
                </tbody>
              </table>
            </div>
          </div>

          {/* SECTION 2 & 3: LOW STOCK ALERTS & DEAD STOCK */}
          <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
            {/* Low Stock Alerts */}
            <div className="bg-white rounded-xl border border-stone-200 shadow-xs overflow-hidden">
              <div className="p-4 bg-rose-50 border-b border-rose-200 flex justify-between items-center text-rose-900">
                <div className="flex items-center space-x-2">
                  <AlertTriangle className="w-5 h-5 text-rose-600" />
                  <h3 className="font-bold text-xs uppercase tracking-wider">
                    Critical Low Stock Alerts ({data.low_stock.length})
                  </h3>
                </div>
                <span className="text-[11px] font-semibold">Immediate re-order needed</span>
              </div>

              <div className="p-4 space-y-3">
                {data.low_stock.length === 0 ? (
                  <div className="py-8 text-center text-stone-400 text-xs">
                    All inventory stocks are above minimum safety thresholds.
                  </div>
                ) : (
                  (showAllLow ? data.low_stock : data.low_stock.slice(0, 50)).map((item) => (
                    <div
                      key={`${item._branch_id ?? ''}-${item.id}`}
                      className="p-3 bg-stone-50 border border-stone-200 rounded-lg flex justify-between items-center text-xs"
                    >
                      <div>
                        <div className="font-bold text-stone-900">{item.name}</div>
                        <div className="text-[11px] text-stone-500">
                          {[item.brand, item.category_name].filter(Boolean).join(' • ')}
                          {item.brand || item.category_name ? ' • ' : ''}SKU: {item.sku}
                          {selectedBranch === 'all' && item._branch_name ? ` • ${item._branch_name}` : ''}
                        </div>
                      </div>
                      <div className="text-right">
                        <span
                          className={`font-black text-sm block ${
                            Number(item.current_stock) <= 0 ? 'text-rose-700' : 'text-amber-700'
                          }`}
                        >
                          {Number(item.current_stock) || 0} {item.unit} left
                        </span>
                        <span className="text-[11px] text-stone-400">
                          Min Alert: {Number(item.minimum_stock) || 0} {item.unit}
                        </span>
                      </div>
                    </div>
                  ))
                )}
                {lowTruncated && (
                  <p className="text-[11px] font-semibold text-amber-800">
                    Stock alerts hit the 1,000-row page cap for a branch, so this list may be short.
                  </p>
                )}
                {data.low_stock.length > 50 && (
                  <button type="button" onClick={() => setShowAllLow((v) => !v)} className="w-full py-2 text-xs font-bold text-amber-800 hover:underline">
                    {showAllLow ? 'Show fewer' : `Show all ${data.low_stock.length} alerts (showing 50)`}
                  </button>
                )}
              </div>
            </div>

            {/* Dead Stock / Dormant Capital */}
            <div className="bg-white rounded-xl border border-stone-200 shadow-xs overflow-hidden">
              <div className="p-4 bg-amber-50 border-b border-amber-200 flex justify-between items-center text-amber-900">
                <div className="flex items-center space-x-2">
                  <Clock className="w-5 h-5 text-amber-600" />
                  <h3 className="font-bold text-xs uppercase tracking-wider">
                    Dormant / Slow-Moving Stock — not sold in 60+ days ({deadTotal ?? data.dead_stock.length}, all branches)
                  </h3>
                </div>
                <span className="text-[11px] font-semibold">Tied-up working capital</span>
              </div>

              <div className="p-4 space-y-3">
                <p className="text-[11px] text-stone-500">
                  Dead stock uses global stock across all branches; the branch filter above applies to
                  Best Sellers and Low Stock Alerts.
                  {deadTotal !== null && deadTotal > data.dead_stock.length
                    ? ` Showing the ${data.dead_stock.length} items with the most tied-up capital of ${deadTotal}.`
                    : ''}
                </p>
                {data.dead_stock.length === 0 ? (
                  <div className="py-8 text-center text-stone-400 text-xs">
                    No stagnant inventory detected. Product turnover is healthy.
                  </div>
                ) : (
                  (showAllDead ? data.dead_stock : data.dead_stock.slice(0, 50)).map((item) => (
                    <div
                      key={item.id}
                      className="p-3 bg-stone-50 border border-stone-200 rounded-lg flex justify-between items-center text-xs"
                    >
                      <div>
                        <div className="font-bold text-stone-900">{item.name}</div>
                        <div className="text-[11px] text-stone-500">
                          {Number(item.current_stock) || 0} {item.unit} in warehouse • {item.category_name || '-'}
                          {item.last_sold_date
                            ? ` • Last sold ${new Date(item.last_sold_date).toLocaleDateString('en-PK')}`
                            : ' • Never sold'}
                        </div>
                      </div>
                      <div className="text-right">
                        <span className="font-black text-sm text-stone-900 block">
                          Rs. {(Number(item.tied_capital) || 0).toLocaleString()}
                        </span>
                        <span className="text-[11px] text-stone-400">Tied-up purchase cost</span>
                      </div>
                    </div>
                  ))
                )}
                {data.dead_stock.length > 50 && (
                  <button type="button" onClick={() => setShowAllDead((v) => !v)} className="w-full py-2 text-xs font-bold text-amber-800 hover:underline">
                    {showAllDead ? 'Show fewer' : `Show all ${data.dead_stock.length} items (showing 50)`}
                  </button>
                )}
              </div>
            </div>
          </div>
        </div>
      )}
    </div>
  );
};
