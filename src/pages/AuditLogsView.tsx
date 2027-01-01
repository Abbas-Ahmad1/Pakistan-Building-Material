import React, { useState, useEffect, useRef } from 'react';
import {
  ShieldAlert,
  Search,
  RefreshCw,
  Activity,
} from 'lucide-react';
import { apiRequest } from '../services/api';

// M-09b: module filter options come from GET /api/audit-logs
// meta.modules (canonical + actually-present DB modules) so new
// modules are filterable without a frontend change. Values stay the
// exact `module` strings the backend writes (the API filters with
// al.module = :module); only the labels are humanized. This fallback
// list is used until/unless the API sends meta.modules.
const FALLBACK_MODULES = [
  'Sales',
  'Customers',
  'Purchases',
  'Suppliers',
  'Products',
  'Inventory',
  'Categories',
  'Expenses',
  'CashDrawer',
  'Branches',
  'Quotations',
  'OpeningBalances',
  'Zakat',
  'Users',
  'Auth',
  'Settings',
  'System',
];

const MODULE_LABELS: Record<string, string> = {
  Sales: 'Sales & Invoicing',
  Customers: 'Customer Khata',
  Inventory: 'Inventory / Stock Adjustment',
  CashDrawer: 'Cash Drawer / Shifts',
  Branches: 'Branches & Transfers',
  OpeningBalances: 'Opening Balances',
  Zakat: 'Zakat Assessments',
  Auth: 'Login & Security',
  System: 'System & Migrations',
  Hawala: 'Wadi-AL-Maidan Group',
  'Wadi-AL-Maidan Group': 'Wadi-AL-Maidan Group',
  hawala_form_link: 'Wadi-AL-Maidan Group Form Link',
};

// hawala_form_link -> "Hawala Form Link", CashDrawer -> "Cash Drawer".
const humanizeModule = (value: string): string =>
  MODULE_LABELS[value] ||
  value
    .replace(/[_-]+/g, ' ')
    .replace(/([a-z0-9])([A-Z])/g, '$1 $2')
    .replace(/([A-Z]+)([A-Z][a-z])/g, '$1 $2')
    .split(/\s+/)
    .filter(Boolean)
    .map((word) =>
      word.length > 1 && word === word.toUpperCase()
        ? word
        : word.charAt(0).toUpperCase() + word.slice(1)
    )
    .join(' ');

export const AuditLogsView: React.FC = () => {
  const [logs, setLogs] = useState<any[]>([]);
  // Item 16 pagination (tolerant total/hasMore, dedupe on append).
  const PAGE_SIZE = 100;
  const [totalCount, setTotalCount] = useState<number | null>(null);
  const [hasMore, setHasMore] = useState(false);
  const [isLoadingMore, setIsLoadingMore] = useState(false);
  const [isLoading, setIsLoading] = useState(true);
  const [loadError, setLoadError] = useState<string | null>(null);
  const [search, setSearch] = useState('');
  const [selectedModule, setSelectedModule] = useState('all');
  const [apiModules, setApiModules] = useState<string[] | null>(null);

  const logsSeqRef = useRef(0);
  const fetchLogs = async (append = false, keepLoaded = false) => {
    const seq = ++logsSeqRef.current;
    if (append) setIsLoadingMore(true); else setIsLoading(true);
    try {
    // F-19: a refresh (not a filter change) keeps the rows already
    // loaded via Load More instead of snapping back to page 1.
      const limit = append ? PAGE_SIZE : keepLoaded ? Math.min(500, Math.max(PAGE_SIZE, logs.length)) : PAGE_SIZE;
      let url = `/api/audit-logs?search=${encodeURIComponent(search)}&limit=${limit}&offset=${append ? logs.length : 0}`;
      if (selectedModule !== 'all') url += `&module=${encodeURIComponent(selectedModule)}`;
      const res = await apiRequest<any[]>(url);
      if (seq !== logsSeqRef.current) return;
      // Backend sends modules top-level (Response extra fields are
      // flattened); accept meta.modules too for tolerance.
      const metaModules = (res as any).modules ?? (res as any).meta?.modules;
      if (Array.isArray(metaModules)) {
        const cleaned = metaModules.filter(
          (m: any): m is string => typeof m === 'string' && m.trim() !== ''
        );
        if (cleaned.length > 0) setApiModules([...new Set(cleaned)]);
      }
      if (res.success && res.data) {
        const merged = append
          ? [...logs, ...res.data.filter((r: any) => !logs.some((x: any) => x.id === r.id))]
          : res.data;
        setLogs(merged);
        const total = res.total !== undefined && res.total !== null ? Number(res.total) : null;
        setTotalCount(total);
        setHasMore(total !== null ? merged.length < total : res.data.length >= limit && merged.length > (append ? logs.length : 0));
        setLoadError(null);
      } else {
        setLoadError(res.message || 'Failed to load audit logs.');
      }
    } catch (err) {
      console.error('Error fetching audit logs:', err);
      setLoadError(append ? 'Could not load more audit logs. Loaded rows are unchanged.' : 'Failed to load audit logs. Please try again.');
    } finally {
      if (seq === logsSeqRef.current) {
        setIsLoading(false);
        setIsLoadingMore(false);
      }
    }
  };

  useEffect(() => {
    fetchLogs();
  }, [selectedModule]);

  const handleSearchSubmit = (e: React.FormEvent) => {
    e.preventDefault();
    fetchLogs();
  };

  const moduleOptions = (() => {
    const base = apiModules && apiModules.length > 0 ? apiModules : FALLBACK_MODULES;
    // Keep the current selection renderable even if a later meta list
    // no longer contains it.
    return selectedModule !== 'all' && !base.includes(selectedModule)
      ? [...base, selectedModule]
      : base;
  })();

  return (
    <div className="flex-1 p-3 sm:p-6 lg:p-8 bg-stone-50 overflow-y-auto space-y-6">
      {/* Header */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
          <h1 className="text-xl lg:text-2xl font-black text-stone-900 tracking-tight flex items-center space-x-2">
            <ShieldAlert className="w-6 h-6 text-stone-700" />
            <span>Security & Operational Audit Trail</span>
          </h1>
          <p className="text-xs text-stone-600 mt-0.5">
            Tamper-evident logs of all system events: Sales checkout, credit transactions, expenses, stock adjustments & security.
          </p>
        </div>

        <button
          type="button"
          onClick={() => fetchLogs(false, true)}
          className="inline-flex items-center space-x-1.5 px-3.5 py-2 bg-stone-200 hover:bg-stone-300 text-stone-800 rounded-lg text-xs font-bold transition-colors"
        >
          <RefreshCw className="w-3.5 h-3.5" />
          <span>Refresh Logs</span>
        </button>
      </div>

      {/* Filter Bar */}
      <div className="bg-white p-4 rounded-xl border border-stone-200 shadow-xs flex flex-col sm:flex-row gap-3">
        <form onSubmit={handleSearchSubmit} className="relative flex-1">
          <Search className="w-4 h-4 absolute left-3 top-1/2 -translate-y-1/2 text-stone-400" />
          <input
            type="text"
            placeholder="Search audit trail by keyword, staff user, action or details..."
            aria-label="Search audit trail by keyword, staff user, action or details"
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            className="w-full pl-9 pr-4 py-2 bg-stone-50 border border-stone-200 rounded-lg text-xs focus:outline-none focus:ring-1 focus:ring-amber-500 focus:bg-white"
          />
        </form>

        <div className="flex items-center space-x-2 min-w-0">
          <select aria-label="Filter by module"
            value={selectedModule}
            onChange={(e) => setSelectedModule(e.target.value)}
            className="px-3 py-2 bg-stone-50 border border-stone-200 rounded-lg text-xs font-semibold focus:outline-none focus:ring-1 focus:ring-amber-500 min-w-0 max-w-full"
          >
            <option value="all">All Modules</option>
            {moduleOptions.map((value) => (
              <option key={value} value={value}>
                {humanizeModule(value)}
              </option>
            ))}
          </select>
        </div>
      </div>

      {loadError && (
        <div
          role="alert"
          className="p-3 rounded-lg text-xs flex items-center justify-between gap-3 bg-red-50 text-red-800 border border-red-200"
        >
          <span>
            <strong>Could not load audit logs:</strong> {loadError} The table below may be empty or
            out of date — this does not mean there are no audit records.
          </span>
          <button
            type="button"
            onClick={() => fetchLogs(false, true)}
            disabled={isLoading}
            className="inline-flex items-center space-x-1 px-3 py-1.5 bg-red-700 hover:bg-red-800 disabled:opacity-50 text-white rounded-lg font-bold shrink-0"
          >
            <RefreshCw className={`w-3.5 h-3.5 ${isLoading ? 'animate-spin' : ''}`} />
            <span>Retry</span>
          </button>
        </div>
      )}

      {/* Table */}
      <div className="bg-white rounded-xl border border-stone-200 shadow-xs overflow-hidden">
        <div className="overflow-x-auto">
          <table className="w-full text-left border-collapse text-xs">
            <thead>
              <tr className="bg-stone-50 text-stone-600 font-bold uppercase border-b border-stone-200 text-[11px] tracking-wider">
                <th className="py-3 px-4">Timestamp</th>
                <th className="py-3 px-4">Staff User</th>
                <th className="py-3 px-4">Module</th>
                <th className="py-3 px-4">Action Event</th>
                <th className="py-3 px-4">Operational Details</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-stone-200">
              {isLoading ? (
                <tr>
                  <td colSpan={5} className="py-12 text-center text-stone-400">
                    <RefreshCw className="w-6 h-6 animate-spin mx-auto mb-2 text-stone-500" />
                    Loading audit trail...
                  </td>
                </tr>
              ) : logs.length === 0 ? (
                <tr>
                  <td colSpan={5} className="py-12 text-center text-stone-400">
                    <Activity className="w-8 h-8 mx-auto mb-2 text-stone-300" />
                    {loadError
                      ? 'Audit logs failed to load — use Retry above.'
                      : 'No audit records matching your criteria.'}
                  </td>
                </tr>
              ) : (
                logs.map((log) => (
                  <tr key={log.id} className="hover:bg-stone-50/70 transition-colors">
                    <td className="py-3 px-4 text-stone-500 whitespace-nowrap font-mono text-[11px]">
                      {new Date(log.created_at).toLocaleString('en-PK', {
                        day: '2-digit',
                        month: 'short',
                        year: 'numeric',
                        hour: '2-digit',
                        minute: '2-digit',
                        second: '2-digit',
                      })}
                    </td>

                    <td className="py-3 px-4">
                      <div className="font-bold text-stone-900">
                        {log.user_name || log.username || '—'}
                      </div>
                      {log.username && (
                        <span className="text-[11px] text-stone-400">@{log.username}</span>
                      )}
                    </td>

                    <td className="py-3 px-4">
                      <span className="inline-flex items-center px-2 py-0.5 rounded text-[11px] font-bold bg-stone-100 text-stone-700">
                        {log.module}
                      </span>
                    </td>

                    <td className="py-3 px-4">
                      <span className="font-mono text-[11px] font-bold text-stone-800">
                        {String(log.action || '').replace(/HAWALA/g, 'WADI-AL-MAIDAN')}
                      </span>
                    </td>

                    <td className="py-3 px-4 text-stone-700">
                      <div>{log.details}</div>
                      {log.record_id && (
                        <span className="text-[11px] text-stone-400 font-mono">
                          Record ID: #{log.record_id}
                        </span>
                      )}
                    </td>
                  </tr>
                ))
              )}
            </tbody>
          </table>
        </div>
      </div>

      {/* Item 16 pagination: X of Y (Y = backend total when sent, else
          loaded count, '+' while a full page suggests more) + Load More. */}
      <div className="flex items-center justify-between gap-3 px-1">
        <span className="text-xs text-stone-500">
          Showing <strong className="text-stone-800">{logs.length}</strong> of{' '}
          <strong className="text-stone-800">
            {totalCount !== null ? totalCount : hasMore ? `${logs.length}+` : logs.length}
          </strong> audit records loaded
        </span>
        {hasMore && (
          <button type="button" onClick={() => fetchLogs(true)} disabled={isLoadingMore} className="inline-flex items-center space-x-1.5 px-4 py-2 bg-amber-700 hover:bg-amber-800 disabled:opacity-50 text-white rounded-lg text-xs font-bold shadow-xs transition-colors">
            <RefreshCw className={`w-3.5 h-3.5 ${isLoadingMore ? 'animate-spin' : ''}`} />
            <span>{isLoadingMore ? 'Loading...' : 'Load More'}</span>
          </button>
        )}
      </div>
    </div>
  );
};
