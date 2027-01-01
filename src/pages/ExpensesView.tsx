import React, { useState, useEffect, useRef } from 'react';
import {
  Wallet,
  Plus,
  Search,
  Trash2,
  Calendar,
  TrendingDown,
  PieChart,
  RefreshCw,
  X,
  AlertCircle,
  CreditCard,
} from 'lucide-react';
import { apiRequest } from '../services/api';
import { useAuth } from '../context/AuthContext';
import { Branch, Expense } from '../types';
import { idempotencyKeyFor, IdempotencyRef } from '../utils/idempotency';
import { karachiToday } from '../utils/format';
import { CASHIER_CASH_EXPENSE_MAX, CASHIER_CASH_EXPENSE_DAILY_MAX, cashierCashExpenseCapMessage } from '../utils/policy';


export const ExpensesView: React.FC = () => {
  const { user } = useAuth();
  const isAdmin = user?.role === 'ADMIN';

  const [expenses, setExpenses] = useState<Expense[]>([]);
  // GET /api/expenses summary is { total_expenses, count }, scoped to the
  // selected branch for ADMIN or the cashier's own branch and reflecting
  // the payment_method filter (M-10). Each row carries branch_id
  // (nullable for legacy rows) + branch_name. Category figures are not
  // provided by the backend, so the category breakdown and the loaded
  // total below are derived from the loaded rows only and labelled so.
  const [summary, setSummary] = useState<any>({ total_expenses: 0, count: 0 });
  const [pageError, setPageError] = useState<string | null>(null);
  const [categories, setCategories] = useState<string[]>([]);
  const [isLoading, setIsLoading] = useState(true);
  // Item 16 pagination (tolerant): backend may send `total`; until then
  // hasMore = a full page came back, and appends dedupe by id so a
  // backend ignoring offset cannot duplicate rows.
  const PAGE_SIZE = 100;
  const [totalCount, setTotalCount] = useState<number | null>(null);
  const [hasMore, setHasMore] = useState(false);
  const [isLoadingMore, setIsLoadingMore] = useState(false);


  // Filters
  const [search, setSearch] = useState('');
  const [branches, setBranches] = useState<Branch[]>([]);
  const [selectedBranch, setSelectedBranch] = useState('all');
  const [selectedCategory, setSelectedCategory] = useState('all');
  const [selectedMethod, setSelectedMethod] = useState('all');
  const [dateFrom, setDateFrom] = useState('');
  const [dateTo, setDateTo] = useState('');

  // Add Expense Modal
  const [showAddModal, setShowAddModal] = useState(false);
  const [formData, setFormData] = useState({
    title: '',
    category: '',
    custom_category: '',
    amount: '',
    payment_method: 'Cash',
    expense_date: karachiToday(),
    description: '',
    drawer_bypass_reason: '',
  });
  const [isSubmitting, setIsSubmitting] = useState(false);
  const [errorMessage, setErrorMessage] = useState<string | null>(null);
  const expenseIdempotencyRef = useRef<IdempotencyRef>(null);

  const expensesSeqRef = useRef(0);
  const fetchExpenses = async (append = false, keepLoaded = false) => {
    const seq = ++expensesSeqRef.current;
    if (append) setIsLoadingMore(true); else setIsLoading(true);
    try {
      // Backend supports search/category/date_from/date_to/payment_method
      // plus branch_id (ADMIN filter; cashiers are forced to their own
      // branch server-side). Changing any filter refetches page 1 (the
      // effect below), and total + summary reflect the filters.
    // F-19: a refresh (not a filter change) keeps the rows already
    // loaded via Load More instead of snapping back to page 1.
      const limit = append ? PAGE_SIZE : keepLoaded ? Math.min(500, Math.max(PAGE_SIZE, expenses.length)) : PAGE_SIZE;
      let url = `/api/expenses?search=${encodeURIComponent(search)}&limit=${limit}&offset=${append ? expenses.length : 0}`;
      if (isAdmin && selectedBranch !== 'all') url += `&branch_id=${encodeURIComponent(selectedBranch)}`;
      if (selectedCategory !== 'all') url += `&category=${encodeURIComponent(selectedCategory)}`;
      if (selectedMethod !== 'all') url += `&payment_method=${encodeURIComponent(selectedMethod)}`;
      if (dateFrom) url += `&date_from=${dateFrom}`;
      if (dateTo) url += `&date_to=${dateTo}`;

      const res = await apiRequest<Expense[]>(url);
      if (seq !== expensesSeqRef.current) return;
      if (res.success && Array.isArray(res.data)) {
        const merged = append
          ? [...expenses, ...res.data.filter((r) => !expenses.some((x) => x.id === r.id))]
          : res.data;
        setExpenses(merged);
        const total = res.total !== undefined && res.total !== null ? Number(res.total) : null;
        setTotalCount(total);
        setHasMore(total !== null ? merged.length < total : res.data.length >= limit && merged.length > (append ? expenses.length : 0));
        if (res.summary) {
          setSummary(res.summary);
        }
        setPageError(null);
      } else {
        setPageError(res.message || 'Failed to load expenses.');
      }
    } catch (err) {
      console.error('Error fetching expenses:', err);
      setPageError(append ? 'Could not load more expenses. Loaded rows are unchanged.' : 'Failed to load expenses.');
    } finally {
      if (seq === expensesSeqRef.current) {
        setIsLoading(false);
        setIsLoadingMore(false);
      }
    }
  };

  const fetchCategories = async () => {
    try {
      const res = await apiRequest<string[]>('/api/expenses/categories');
      if (res.success && Array.isArray(res.data)) {
        setCategories(res.data);
        if (res.data.length > 0 && !formData.category) {
          setFormData((prev) => ({ ...prev, category: res.data[0] }));
        }
      } else {
        // Item 22: empty category dropdown must not look like "no categories".
        setPageError(res.message || 'Expense categories could not be loaded.');
      }
    } catch (err) {
      console.error('Error fetching categories:', err);
      setPageError('Expense categories could not be loaded. Please refresh.');
    }
  };

  const fetchBranches = async () => {
    if (!isAdmin) return;
    try {
      const res = await apiRequest<Branch[]>('/api/branches');
      if (res.success && Array.isArray(res.data)) {
        setBranches(res.data);
      } else {
        setPageError(res.message || 'Failed to load branches for the branch filter.');
      }
    } catch (err) {
      console.error('Error fetching branches:', err);
      setPageError('Failed to load branches for the branch filter.');
    }
  };

  useEffect(() => {
    fetchBranches();
  }, [isAdmin]);

  useEffect(() => {
    fetchExpenses();
    fetchCategories();
  }, [selectedBranch, selectedCategory, selectedMethod, dateFrom, dateTo]);

  const handleSearchSubmit = (e: React.FormEvent) => {
    e.preventDefault();
    fetchExpenses();
  };

  const handleAddSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (isSubmitting) return;
    setErrorMessage(null);

    const chosenCat =
      formData.category === 'CUSTOM'
        ? formData.custom_category.trim()
        : formData.category;

    if (!formData.title.trim()) {
      setErrorMessage('Please enter expense title.');
      return;
    }

    if (!chosenCat) {
      setErrorMessage('Please choose or enter a category.');
      return;
    }

    if (!formData.amount || Number(formData.amount) <= 0) {
      setErrorMessage('Please enter a valid amount.');
      return;
    }
    if (!isAdmin && formData.payment_method === 'Cash' && Number(formData.amount) > CASHIER_CASH_EXPENSE_MAX) {
      setErrorMessage(cashierCashExpenseCapMessage());
      return;
    }

    setIsSubmitting(true);
    try {
      const expensePayload = {
        title: formData.title.trim(),
        category: chosenCat,
        amount: Number(formData.amount),
        payment_method: formData.payment_method,
        expense_date: formData.expense_date,
        description: formData.description.trim(),
        // BIZ-20: ADMIN cash with no open shift (or backdated) needs
        // this recorded reason; with an open shift it is ignored.
        ...(isAdmin && formData.payment_method === 'Cash' && formData.drawer_bypass_reason.trim()
          ? { drawer_bypass_reason: formData.drawer_bypass_reason.trim() }
          : {}),
      };
      const res = await apiRequest('/api/expenses', {
        method: 'POST',
        headers: {
          'Idempotency-Key': idempotencyKeyFor(expenseIdempotencyRef, expensePayload, 'expense'),
        },
        body: JSON.stringify(expensePayload),
      });

      if (res.success) {
        expenseIdempotencyRef.current = null;
        setShowAddModal(false);
        setFormData({
          title: '',
          category: categories[0] || '',
          custom_category: '',
          amount: '',
          payment_method: 'Cash',
          expense_date: karachiToday(),
          description: '',
          drawer_bypass_reason: '',
        });
        fetchExpenses(false, true);
        fetchCategories();
      } else {
        setErrorMessage(res.message || 'Failed to record expense.');
      }
    } catch (err: any) {
      setErrorMessage(err.message || 'Network error occurred.');
    } finally {
      setIsSubmitting(false);
    }
  };

  const handleDelete = async (id: number) => {
    if (!window.confirm('Void this expense? It stays in history and reverses on today in reports.')) return;
    try {
      const res = await apiRequest(`/api/expenses/${id}`, { method: 'DELETE' });
      if (res.success) {
        setPageError(null);
        fetchExpenses(false, true);
      } else {
        setPageError(res.message || 'Failed to void expense.');
      }
    } catch (err) {
      console.error('Error voiding expense:', err);
      setPageError('Failed to void expense.');
    }
  };

  // Rows are server-filtered (including payment_method); render as
  // returned. Totals derived from them cover loaded rows only.
  const displayedExpenses = expenses;
  const listedTotal = displayedExpenses.reduce((sum, e) => sum + (Number(e.amount) || 0), 0);
  const categoryBreakdown = Object.values(
    displayedExpenses.reduce((acc: Record<string, any>, e) => {
      const cat = e.category || 'Miscellaneous';
      if (!acc[cat]) acc[cat] = { category: cat, total_amount: 0, count: 0 };
      acc[cat].total_amount += Number(e.amount) || 0;
      acc[cat].count += 1;
      return acc;
    }, {})
  ).sort((a: any, b: any) => b.total_amount - a.total_amount);

  return (
    <div className="flex-1 p-3 sm:p-6 lg:p-8 bg-stone-50 overflow-y-auto space-y-6">
      {/* Header */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
          <h1 className="text-xl lg:text-2xl font-black text-stone-900 tracking-tight">
            Store Expenses (Dukaan Ke Akhrajat)
          </h1>
          <p className="text-xs text-stone-600 mt-0.5">
            Log shop electricity bills, monthly rent, staff wages, freight transport, and refreshments.
          </p>
        </div>

        <button
          type="button"
          onClick={() => {
            expenseIdempotencyRef.current = null; // fresh form, fresh key on submit
            setShowAddModal(true);
          }}
          className="inline-flex items-center space-x-1.5 px-4 py-2 bg-amber-700 hover:bg-amber-800 text-white rounded-lg text-xs font-bold shadow-xs transition-colors"
        >
          <Plus className="w-4 h-4" />
          <span>Record Expense Voucher</span>
        </button>
      </div>

      {pageError && (
        <div className="p-3.5 rounded-lg bg-red-50 border border-red-200 text-red-800 text-xs font-semibold flex items-center space-x-2">
          <AlertCircle className="w-4 h-4 shrink-0" />
          <span>{pageError}</span>
        </div>
      )}

      {/* KPI Cards */}
      <div className="grid grid-cols-1 sm:grid-cols-3 gap-4">
        <div className="p-4 bg-white rounded-xl border border-stone-200 shadow-xs">
          <div className="flex items-center justify-between">
            <span className="text-xs font-bold text-stone-500 uppercase tracking-wider">Net Recorded (Branch Scope)</span>
            <Wallet className="w-4 h-4 text-amber-600" />
          </div>
          <div className="mt-2 text-2xl font-black text-stone-900">
            Rs. {(Number(summary.total_expenses) || 0).toLocaleString()}
          </div>
          <span className="text-[11px] text-stone-500">
            {isAdmin
              ? selectedBranch === 'all'
                ? 'All branches, cumulative expense log'
                : `Cumulative for ${branches.find((b) => String(b.id) === selectedBranch)?.name || 'the selected branch'}`
              : 'Cumulative for your branch'}
            {selectedMethod !== 'all' ? ` · ${selectedMethod} payments only` : ''}
            {' · VOID expenses reverse on the void date, so this can differ from the listed rows sum'}
          </span>
        </div>

        <div className="p-4 bg-white rounded-xl border border-stone-200 shadow-xs">
          <div className="flex items-center justify-between">
            <span className="text-xs font-bold text-stone-500 uppercase tracking-wider">Total Vouchers</span>
            <Calendar className="w-4 h-4 text-rose-600" />
          </div>
          <div className="mt-2 text-2xl font-black text-rose-700">
            {Number(summary.count) || 0}
          </div>
          <span className="text-[11px] text-stone-500">
            Expense records in the same scope
            {selectedMethod !== 'all' ? ` (${selectedMethod} payments only)` : ''}
          </span>
        </div>

        <div className="p-4 bg-white rounded-xl border border-stone-200 shadow-xs">
          <div className="flex items-center justify-between">
            <span className="text-xs font-bold text-stone-500 uppercase tracking-wider">Loaded Rows Total</span>
            <TrendingDown className="w-4 h-4 text-stone-600" />
          </div>
          <div className="mt-2 text-2xl font-black text-stone-900">
            Rs. {listedTotal.toLocaleString()}
          </div>
          <span className="text-[11px] text-stone-500">
            Sum of the {displayedExpenses.length} loaded row(s) below only
            {totalCount !== null && totalCount > displayedExpenses.length
              ? ` — ${totalCount} match the filters in total`
              : ''}
          </span>
        </div>
      </div>

      {/* Category Breakdown Chips */}
      {categoryBreakdown.length > 0 && (
        <div className="bg-white p-4 rounded-xl border border-stone-200 shadow-xs">
          <div className="flex items-center space-x-2 mb-3">
            <PieChart className="w-4 h-4 text-stone-500" />
            <h3 className="text-xs font-bold text-stone-700 uppercase tracking-wider">
              Expense Distribution by Category (loaded rows only)
            </h3>
          </div>
          <div className="flex flex-wrap gap-2">
            {categoryBreakdown.map((c: any, i: number) => (
              <div
                key={i}
                className="px-3 py-1.5 bg-stone-50 border border-stone-200 rounded-lg text-xs flex items-center space-x-2"
              >
                <span className="font-semibold text-stone-700">{c.category}:</span>
                <span className="font-black text-stone-900">Rs. {(Number(c.total_amount) || 0).toLocaleString()}</span>
                <span className="text-[11px] text-stone-400">({c.count})</span>
              </div>
            ))}
          </div>
        </div>
      )}

      {/* Filter and Search Bar */}
      <div className="bg-white p-4 rounded-xl border border-stone-200 shadow-xs space-y-3">
        <div className="flex flex-col lg:flex-row gap-3">
          <form onSubmit={handleSearchSubmit} className="relative flex-1">
            <Search className="w-4 h-4 absolute left-3 top-1/2 -translate-y-1/2 text-stone-400" />
            <input
              type="text"
              placeholder="Search expenses by title or details..."
              aria-label="Search expenses by title or details"
              value={search}
              onChange={(e) => setSearch(e.target.value)}
              className="w-full pl-9 pr-4 py-2 bg-stone-50 border border-stone-200 rounded-lg text-xs focus:outline-none focus:ring-1 focus:ring-amber-500 focus:bg-white"
            />
          </form>

          <div className="flex flex-wrap items-center gap-2">
            {isAdmin && (
              <select aria-label="Filter by branch"
                value={selectedBranch}
                onChange={(e) => setSelectedBranch(e.target.value)}
                className="px-3 py-2 bg-stone-50 border border-stone-200 rounded-lg text-xs font-semibold focus:outline-none focus:ring-1 focus:ring-amber-500"
                title="Filter by branch"
              >
                <option value="all">All Branches</option>
                {branches.map((b) => (
                  <option key={b.id} value={String(b.id)}>
                    {b.name}{b.code ? ` (${b.code})` : ''}
                  </option>
                ))}
              </select>
            )}

            <select aria-label="Filter by category"
              value={selectedCategory}
              onChange={(e) => setSelectedCategory(e.target.value)}
              className="px-3 py-2 bg-stone-50 border border-stone-200 rounded-lg text-xs font-semibold focus:outline-none focus:ring-1 focus:ring-amber-500"
            >
              <option value="all">All Categories</option>
              {categories.map((cat, idx) => (
                <option key={idx} value={cat}>
                  {cat}
                </option>
              ))}
            </select>

            <select aria-label="Filter by payment method"
              value={selectedMethod}
              onChange={(e) => setSelectedMethod(e.target.value)}
              className="px-3 py-2 bg-stone-50 border border-stone-200 rounded-lg text-xs font-semibold focus:outline-none focus:ring-1 focus:ring-amber-500"
            >
              <option value="all">All Payment Methods (loaded rows)</option>
              <option value="Cash">Cash Drawer</option>
              <option value="Bank Transfer">Bank Account</option>
              <option value="EasyPaisa/JazzCash">EasyPaisa / JazzCash</option>
              <option value="Cheque">Cheque</option>
            </select>

            <div className="flex items-center space-x-1 text-xs">
              <input
                type="date"
                value={dateFrom} aria-label="From date"
                onChange={(e) => setDateFrom(e.target.value)}
                className="px-2 py-1.5 bg-stone-50 border border-stone-200 rounded text-xs"
              />
              <span className="text-stone-400">to</span>
              <input
                type="date"
                value={dateTo} aria-label="To date"
                onChange={(e) => setDateTo(e.target.value)}
                className="px-2 py-1.5 bg-stone-50 border border-stone-200 rounded text-xs"
              />
            </div>

            {(search || selectedBranch !== 'all' || selectedCategory !== 'all' || selectedMethod !== 'all' || dateFrom || dateTo) && (
              <button
                type="button"
                onClick={() => {
                  setSearch('');
                  setSelectedBranch('all');
                  setSelectedCategory('all');
                  setSelectedMethod('all');
                  setDateFrom('');
                  setDateTo('');
                }}
                className="p-2 text-stone-500 hover:text-stone-800 text-xs font-semibold"
                title="Reset Filters"
              >
                Reset
              </button>
            )}
          </div>
        </div>
      </div>

      {/* Expenses Table */}
      <div className="bg-white rounded-xl border border-stone-200 shadow-xs overflow-hidden">
        <div className="overflow-x-auto">
          <table className="w-full text-left border-collapse text-xs">
            <thead>
              <tr className="bg-stone-50 text-stone-600 font-bold uppercase border-b border-stone-200 text-[11px] tracking-wider">
                <th className="py-3 px-4">Date</th>
                <th className="py-3 px-4">Expense Title & Details</th>
                <th className="py-3 px-4">Category</th>
                <th className="py-3 px-4">Branch</th>
                <th className="py-3 px-4">Payment Method</th>
                <th className="py-3 px-4">Recorded By</th>
                <th className="py-3 px-4 text-right">Amount (Rs.)</th>
                {isAdmin && <th className="py-3 px-4 text-center">Action</th>}
              </tr>
            </thead>
            <tbody className="divide-y divide-stone-200">
              {isLoading ? (
                <tr>
                  <td colSpan={isAdmin ? 8 : 7} className="py-12 text-center text-stone-400">
                    <RefreshCw className="w-6 h-6 animate-spin mx-auto mb-2 text-amber-600" />
                    Loading expenses...
                  </td>
                </tr>
              ) : displayedExpenses.length === 0 ? (
                <tr>
                  <td colSpan={isAdmin ? 8 : 7} className="py-12 text-center text-stone-400">
                    <Wallet className="w-8 h-8 mx-auto mb-2 text-stone-300" />
                    No expenses found matching the criteria.
                  </td>
                </tr>
              ) : (
                displayedExpenses.map((exp) => (
                  <tr key={exp.id} className="hover:bg-stone-50/70 transition-colors">
                    <td className="py-3 px-4 text-stone-600 whitespace-nowrap">
                      {new Date(exp.expense_date).toLocaleDateString('en-PK', {
                        day: '2-digit',
                        month: 'short',
                        year: 'numeric',
                      })}
                    </td>

                    <td className="py-3 px-4">
                      <div className="font-bold text-stone-900">
                        {exp.title}
                        {exp.status === 'VOID' && (
                          <span className="ml-2 px-2 py-0.5 rounded text-[11px] font-bold bg-stone-200 text-stone-600">VOID</span>
                        )}
                      </div>
                      {exp.description && (
                        <div className="text-[11px] text-stone-500 mt-0.5">{exp.description}</div>
                      )}
                    </td>

                    <td className="py-3 px-4">
                      <span className="inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-bold bg-amber-50 text-amber-800 border border-amber-200">
                        {exp.category}
                      </span>
                    </td>

                    <td className="py-3 px-4 text-stone-700 font-medium whitespace-nowrap">
                      {exp.branch_name || 'Branch unknown'}
                    </td>

                    <td className="py-3 px-4">
                      <span className="inline-flex items-center space-x-1 text-stone-700">
                        <CreditCard className="w-3 h-3 text-stone-400" />
                        <span>{exp.payment_method}</span>
                      </span>
                    </td>

                    <td className="py-3 px-4 text-stone-600 font-medium">
                      {exp.recorded_by_name || 'Admin'}
                    </td>

                    <td className="py-3 px-4 text-right font-black text-rose-700 text-sm">
                      Rs. {(Number(exp.amount) || 0).toLocaleString()}
                    </td>

                    {isAdmin && (
                      <td className="py-3 px-4 text-center">
                        {exp.status !== 'VOID' && (
                        <button
                          type="button"
                          onClick={() => handleDelete(exp.id)}
                          className="p-2 text-stone-400 hover:text-rose-600 hover:bg-rose-50 rounded transition-colors"
                          title="Void Expense"
                        >
                          <Trash2 className="w-4 h-4" />
                        </button>
                        )}
                      </td>
                    )}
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
          Showing <strong className="text-stone-800">{expenses.length}</strong> of{' '}
          <strong className="text-stone-800">
            {totalCount !== null ? totalCount : hasMore ? `${expenses.length}+` : expenses.length}
          </strong> expenses loaded
        </span>
        {hasMore && (
          <button type="button" onClick={() => fetchExpenses(true)} disabled={isLoadingMore} className="inline-flex items-center space-x-1.5 px-4 py-2 bg-amber-700 hover:bg-amber-800 disabled:opacity-50 text-white rounded-lg text-xs font-bold shadow-xs transition-colors">
            <RefreshCw className={`w-3.5 h-3.5 ${isLoadingMore ? 'animate-spin' : ''}`} />
            <span>{isLoadingMore ? 'Loading...' : 'Load More'}</span>
          </button>
        )}
      </div>

      {/* ================= MODAL: RECORD EXPENSE ================= */}
      {showAddModal && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-stone-900/60 backdrop-blur-xs p-4">
          <div className="bg-white rounded-xl shadow-2xl max-w-lg w-full overflow-hidden">
            <div className="p-4 bg-stone-900 text-white flex justify-between items-center">
              <div className="flex items-center space-x-2">
                <Wallet className="w-5 h-5 text-amber-500" />
                <h3 className="font-bold text-sm">Record Store Operating Expense</h3>
              </div>
              <button
                type="button"
                onClick={() => setShowAddModal(false)}
                className="text-stone-400 hover:text-white"
              >
                <X className="w-5 h-5" />
              </button>
            </div>

            {errorMessage && (
              <div className="p-3 bg-rose-50 border-b border-rose-200 text-rose-800 text-xs flex items-center space-x-2">
                <AlertCircle className="w-4 h-4 shrink-0 text-rose-600" />
                <span>{errorMessage}</span>
              </div>
            )}

            <form onSubmit={handleAddSubmit} className="p-6 space-y-4">
              <div>
                <label className="block text-xs font-bold text-stone-700 mb-1">
                  Expense Title / Payee *
                </label>
                <input
                  type="text"
                  required
                  placeholder="e.g. LESCO Electricity Bill, Suzuki Rickshaw Freight to Bahria Town"
                  value={formData.title}
                  onChange={(e) => setFormData({ ...formData, title: e.target.value })}
                  className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs font-medium focus:ring-1 focus:ring-amber-500 focus:outline-none"
                />
              </div>

              <div className="grid grid-cols-2 gap-3">
                <div>
                  <label className="block text-xs font-bold text-stone-700 mb-1">
                    Category *
                  </label>
                  <select
                    value={formData.category}
                    onChange={(e) => setFormData({ ...formData, category: e.target.value })}
                    className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs font-medium focus:ring-1 focus:ring-amber-500"
                  >
                    {categories.map((c, i) => (
                      <option key={i} value={c}>
                        {c}
                      </option>
                    ))}
                    <option value="CUSTOM">+ Custom Category</option>
                  </select>
                </div>

                <div>
                  <label className="block text-xs font-bold text-stone-700 mb-1">
                    Amount (Rs.) *
                  </label>
                  <input
                    type="number"
                    min="1"
                    required
                    placeholder="0"
                    value={formData.amount}
                    onChange={(e) => setFormData({ ...formData, amount: e.target.value })}
                    className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs font-bold text-rose-700 focus:ring-1 focus:ring-amber-500"
                  />
                  {!isAdmin && (
                    <p className="text-[11px] text-stone-500 mt-1">Cashier cash limit: Rs. {CASHIER_CASH_EXPENSE_MAX.toLocaleString()} per entry, Rs. {CASHIER_CASH_EXPENSE_DAILY_MAX.toLocaleString()} per day.</p>
                  )}
                </div>
              </div>

              {formData.category === 'CUSTOM' && (
                <div>
                  <label className="block text-xs font-bold text-stone-700 mb-1">
                    Enter Custom Category Name
                  </label>
                  <input
                    type="text"
                    required
                    placeholder="e.g. Generator Engine Oil, Trade License Fee"
                    value={formData.custom_category}
                    onChange={(e) => setFormData({ ...formData, custom_category: e.target.value })}
                    className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs"
                  />
                </div>
              )}

              <div className="grid grid-cols-2 gap-3">
                <div>
                  <label className="block text-xs font-bold text-stone-700 mb-1">
                    Payment Channel
                  </label>
                  <select
                    value={formData.payment_method}
                    onChange={(e) => setFormData({ ...formData, payment_method: e.target.value })}
                    className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs font-medium focus:ring-1 focus:ring-amber-500"
                  >
                    <option value="Cash">Cash Drawer</option>
                    <option value="Bank Transfer">Bank Transfer (HBL/Meezan)</option>
                    <option value="EasyPaisa/JazzCash">EasyPaisa / JazzCash</option>
                    <option value="Cheque">Bank Cheque</option>
                  </select>
                </div>

                <div>
                  <label className="block text-xs font-bold text-stone-700 mb-1">
                    Expense Date
                  </label>
                  <input
                    type="date"
                    value={formData.expense_date}
                    onChange={(e) => setFormData({ ...formData, expense_date: e.target.value })}
                    className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs font-medium"
                  />
                </div>
              </div>

              {isAdmin && formData.payment_method === 'Cash' && (
                <div>
                  <label className="block text-xs font-bold text-stone-700 mb-1">
                    Drawer Bypass Reason (only if no drawer shift is open, or the date is not today)
                  </label>
                  <input
                    type="text"
                    maxLength={255}
                    placeholder="e.g. Paid from owner pocket, no shift open"
                    value={formData.drawer_bypass_reason}
                    onChange={(e) => setFormData({ ...formData, drawer_bypass_reason: e.target.value })}
                    className="w-full px-3 py-2 border border-amber-300 bg-amber-50 rounded-lg text-xs"
                  />
                  <p className="text-[11px] text-stone-500 mt-1">
                    With your open shift, a cash expense today comes out of the drawer and this is not needed. Without a shift (or backdated), this reason is required and recorded.
                  </p>
                </div>
              )}

              <div>
                <label className="block text-xs font-bold text-stone-700 mb-1">
                  Additional Notes / Voucher Ref #
                </label>
                <textarea
                  rows={2}
                  placeholder="e.g. Paid to driver Aslam for 30 bags cement unloading, Bill Reference #98234"
                  value={formData.description}
                  onChange={(e) => setFormData({ ...formData, description: e.target.value })}
                  className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs"
                />
              </div>

              <div className="flex justify-end space-x-2 pt-3 border-t border-stone-200">
                <button
                  type="button"
                  onClick={() => setShowAddModal(false)}
                  className="px-4 py-2 border border-stone-300 text-stone-700 rounded-lg text-xs font-semibold hover:bg-stone-50"
                >
                  Cancel
                </button>
                <button
                  type="submit"
                  disabled={isSubmitting}
                  className="px-5 py-2 bg-amber-700 hover:bg-amber-800 text-white rounded-lg text-xs font-bold transition-colors"
                >
                  {isSubmitting ? 'Recording...' : 'Save Expense Voucher'}
                </button>
              </div>
            </form>
          </div>
        </div>
      )}
    </div>
  );
};
