import React, { useState, useEffect, useRef } from 'react';
import {
  Receipt,
  Search,
  Printer,
  CheckCircle2,
  AlertCircle,
  TrendingUp,
  Banknote,
  RefreshCw,
  RotateCcw,
  ScanLine,
  Truck,
  Ban,
} from 'lucide-react';
import { apiRequest } from '../services/api';
import { Sale } from '../types';
import { ReceiptModal } from '../components/pos/ReceiptModal';
import { InvoiceLookupModal } from '../components/pos/InvoiceLookupModal';
import { useAuth } from '../context/AuthContext';

export const SalesRegister: React.FC = () => {
  const { user } = useAuth();
  const isAdmin = user?.role === 'ADMIN';

  const [sales, setSales] = useState<Sale[]>([]);
  const [summary, setSummary] = useState<{
    total_invoices: number;
    total_revenue: number;
    total_collected: number;
    total_due: number;
  }>({
    total_invoices: 0,
    total_revenue: 0,
    total_collected: 0,
    total_due: 0,
  });

  const [isLoading, setIsLoading] = useState(true);
  const [pageError, setPageError] = useState<string | null>(null);
  // Item 16 pagination (tolerant): backend may send `total`; until then
  // hasMore = a full page came back, and appends dedupe by id so a
  // backend ignoring offset cannot duplicate rows.
  const PAGE_SIZE = 100;
  const [totalCount, setTotalCount] = useState<number | null>(null);
  const [hasMore, setHasMore] = useState(false);
  const [isLoadingMore, setIsLoadingMore] = useState(false);

  const [search, setSearch] = useState('');
  const [paymentStatus, setPaymentStatus] = useState<string>('ALL');
  const [paymentMethod, setPaymentMethod] = useState<string>('ALL');
  const [saleStatus, setSaleStatus] = useState<string>('ALL');

  // Selected sale for receipt preview
  const [selectedSaleForModal, setSelectedSaleForModal] = useState<Sale | null>(null);
  const [isLoadingInvoiceDetails, setIsLoadingInvoiceDetails] = useState(false);

  // Invoice Lookup & Return Modal
  const [selectedSaleForLookup, setSelectedSaleForLookup] = useState<Sale | null>(null);
  const [showLookupModal, setShowLookupModal] = useState(false);
  const [lookupInitialTab, setLookupInitialTab] = useState<'details' | 'payment' | 'delivery' | 'returns' | 'history'>('details');

  const salesSeqRef = useRef(0);
  const fetchSales = async (append = false, keepLoaded = false) => {
    const seq = ++salesSeqRef.current;
    if (append) setIsLoadingMore(true); else setIsLoading(true);
    try {
    // F-19: a refresh (not a filter change) keeps the rows already
    // loaded via Load More instead of snapping back to page 1.
      const limit = append ? PAGE_SIZE : keepLoaded ? Math.min(500, Math.max(PAGE_SIZE, sales.length)) : PAGE_SIZE;
      let url = `/api/sales?search=${encodeURIComponent(search)}&limit=${limit}&offset=${append ? sales.length : 0}`;
      if (paymentStatus !== 'ALL') url += `&payment_status=${paymentStatus}`;
      if (paymentMethod !== 'ALL') url += `&payment_method=${encodeURIComponent(paymentMethod)}`;
      if (saleStatus !== 'ALL') url += `&status=${saleStatus}`;

      const res = await apiRequest<Sale[]>(url);
      if (seq !== salesSeqRef.current) return;

      if (res.success && Array.isArray(res.data)) {
        const merged = append
          ? [...sales, ...res.data.filter((r) => !sales.some((s) => s.id === r.id))]
          : res.data;
        setSales(merged);
        // Only an explicit pagination total counts as Y: summary
        // total_invoices is unfiltered and would misstate search results.
        const total = res.total !== undefined && res.total !== null ? Number(res.total) : null;
        setTotalCount(total);
        setHasMore(total !== null ? merged.length < total : res.data.length >= limit && merged.length > (append ? sales.length : 0));
        // GET /api/sales summary: { total_invoices, total_sales, total_paid,
        // total_due, total_returned, total_profit } (may be numeric strings).
        if (res.summary) {
          setSummary({
            total_invoices: Number(res.summary.total_invoices) || 0,
            total_revenue: Number(res.summary.total_sales) || 0,
            total_collected: Number(res.summary.total_paid) || 0,
            total_due: Number(res.summary.total_due) || 0,
          });
        }
        setPageError(null);
      } else {
        setPageError(res.message || 'Failed to load sales register.');
      }
    } catch (err) {
      console.error('Error fetching sales register:', err);
      setPageError(append ? 'Could not load more invoices. Loaded rows are unchanged.' : 'Failed to load sales register.');
    } finally {
      if (seq === salesSeqRef.current) {
        setIsLoading(false);
        setIsLoadingMore(false);
      }
    }
  };

  useEffect(() => {
    fetchSales();
  }, [paymentStatus, paymentMethod, saleStatus]);

  const displayedSales =
    saleStatus === 'ALL'
      ? sales
      : sales.filter((sale) => (sale.status || 'COMPLETED') === saleStatus);

  const handleSearchSubmit = (e: React.FormEvent) => {
    e.preventDefault();
    fetchSales();
  };

  // Delivery/Manage need the FULL sale (items with delivered/returned
  // quantities); the register list row has no items, so opening the
  // lookup modal with it showed an empty delivery/returns screen.
  // Fetch GET /api/sales/{id} first, exactly like Print does.
  const [openingLookupId, setOpeningLookupId] = useState<number | null>(null);
  const openInvoiceLookup = async (
    sale: Sale,
    tab: 'details' | 'delivery'
  ) => {
    if (openingLookupId !== null) return;
    setOpeningLookupId(sale.id);
    try {
      const res = await apiRequest<Sale>(`/api/sales/${sale.id}`);
      if (res.success && res.data) {
        setSelectedSaleForLookup(res.data);
        setLookupInitialTab(tab);
        setShowLookupModal(true);
        setPageError(null);
      } else {
        setPageError(res.message || 'Failed to load invoice details.');
      }
    } catch (err) {
      console.error('Error loading full invoice for lookup:', err);
      setPageError('Failed to load invoice details.');
    } finally {
      setOpeningLookupId(null);
    }
  };

  const openInvoiceReceipt = async (saleId: number) => {
    setIsLoadingInvoiceDetails(true);
    try {
      const res = await apiRequest<Sale>(`/api/sales/${saleId}`);
      if (res.success && res.data) {
        setSelectedSaleForModal(res.data);
        setPageError(null);
      } else {
        setPageError(res.message || 'Failed to load invoice details.');
      }
    } catch (err) {
      console.error('Error loading full invoice details:', err);
      setPageError('Failed to load invoice details.');
    } finally {
      setIsLoadingInvoiceDetails(false);
    }
  };

  return (
    <div className="flex-1 p-3 sm:p-6 lg:p-8 bg-stone-50 overflow-y-auto space-y-6">
      {/* Header */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
          <h1 className="text-xl lg:text-2xl font-black text-stone-900 tracking-tight">
            Sales & Invoices Register
          </h1>
          <p className="text-xs text-stone-600 mt-0.5">
            Complete transaction history, bill reprints, and customer settlement ledger.
          </p>
        </div>

        <div className="flex items-center space-x-2 self-start sm:self-auto">
          <button
            type="button"
            onClick={() => {
              setSelectedSaleForLookup(null);
              setShowLookupModal(true);
            }}
            className="inline-flex items-center space-x-1.5 px-3 py-2 bg-amber-700 hover:bg-amber-800 rounded-lg text-xs font-bold text-white shadow-xs transition-colors"
          >
            <ScanLine className="w-3.5 h-3.5" />
            <span>Scan Invoice / Returns</span>
          </button>

          <button
            type="button"
            onClick={() => fetchSales(false, true)}
            className="inline-flex items-center space-x-1.5 px-3 py-2 bg-white border border-stone-200 rounded-lg text-xs font-semibold text-stone-700 hover:bg-stone-100 shadow-xs transition-colors"
          >
            <RefreshCw className={`w-3.5 h-3.5 ${isLoading ? 'animate-spin' : ''}`} />
            <span>Refresh</span>
          </button>
        </div>
      </div>

      {pageError && (
        <div className="p-3.5 rounded-lg bg-red-50 border border-red-200 text-red-800 text-xs font-semibold flex items-center space-x-2">
          <AlertCircle className="w-4 h-4 shrink-0" />
          <span>{pageError}</span>
        </div>
      )}

      {isLoadingInvoiceDetails && (
        <div className="p-3 rounded-lg bg-amber-50 border border-amber-200 text-amber-900 text-xs font-semibold" role="status" aria-live="polite">
          Loading invoice details...
        </div>
      )}

      {/* Summary KPI Cards */}
      <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
        <div className="p-4 bg-white rounded-xl border border-stone-200 shadow-xs">
          <div className="flex items-center justify-between">
            <span className="text-xs font-bold text-stone-500 uppercase tracking-wider">Total Invoices</span>
            <Receipt className="w-4 h-4 text-amber-600" />
          </div>
          <div className="mt-2 text-2xl font-black text-stone-900">
            {summary.total_invoices}
          </div>
          <span className="text-[11px] text-stone-500">Matching the filters below</span>
        </div>

        <div className="p-4 bg-white rounded-xl border border-stone-200 shadow-xs">
          <div className="flex items-center justify-between">
            <span className="text-xs font-bold text-stone-500 uppercase tracking-wider">Total Sales Revenue</span>
            <TrendingUp className="w-4 h-4 text-stone-600" />
          </div>
          <div className="mt-2 text-2xl font-black text-stone-900">
            Rs. {(Number(summary.total_revenue) || 0).toLocaleString()}
          </div>
          <span className="text-[11px] text-stone-500">Gross billings, matching filters</span>
        </div>

        <div className="p-4 bg-white rounded-xl border border-stone-200 shadow-xs">
          <div className="flex items-center justify-between">
            <span className="text-xs font-bold text-stone-500 uppercase tracking-wider">Total Cash Collected</span>
            <Banknote className="w-4 h-4 text-emerald-600" />
          </div>
          <div className="mt-2 text-2xl font-black text-emerald-700">
            Rs. {(Number(summary.total_collected) || 0).toLocaleString()}
          </div>
          <span className="text-[11px] text-stone-500">Paid on matching invoices</span>
        </div>

        <div className="p-4 bg-white rounded-xl border border-stone-200 shadow-xs">
          <div className="flex items-center justify-between">
            <span className="text-xs font-bold text-stone-500 uppercase tracking-wider">Total Outstanding Due</span>
            <AlertCircle className="w-4 h-4 text-rose-600" />
          </div>
          <div className="mt-2 text-2xl font-black text-rose-700">
            Rs. {(Number(summary.total_due) || 0).toLocaleString()}
          </div>
          <span className="text-[11px] text-stone-500">Pending khata on matching invoices</span>
        </div>
      </div>

      {/* Filter & Search Bar */}
      <div className="bg-white p-4 rounded-xl border border-stone-200 shadow-xs flex flex-col md:flex-row items-center gap-3">
        <form onSubmit={handleSearchSubmit} className="relative flex-1 w-full">
          <Search className="w-4 h-4 absolute left-3 top-1/2 -translate-y-1/2 text-stone-400" />
          <input
            type="text"
            placeholder="Search invoice number, customer name, or phone..."
            aria-label="Search invoice number, customer name, or phone"
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            className="w-full pl-9 pr-4 py-2 bg-stone-50 border border-stone-200 rounded-lg text-xs focus:outline-none focus:ring-1 focus:ring-amber-500 focus:bg-white"
          />
        </form>

        <div className="grid grid-cols-2 gap-2 w-full md:flex md:items-center md:w-auto">
          {/* Status Filter */}
          <select aria-label="Filter by payment status"
            value={paymentStatus}
            onChange={(e) => setPaymentStatus(e.target.value)}
            className="w-full min-w-0 px-3 py-2 bg-stone-50 border border-stone-200 rounded-lg text-xs font-semibold text-stone-700 focus:outline-none"
          >
            <option value="ALL">All Statuses</option>
            <option value="PAID">Fully Paid</option>
            <option value="PARTIAL">Partially Paid</option>
            <option value="DUE">Unpaid / Due</option>
          </select>

          {/* Payment Method Filter */}
          <select aria-label="Filter by payment method"
            value={paymentMethod}
            onChange={(e) => setPaymentMethod(e.target.value)}
            className="w-full min-w-0 px-3 py-2 bg-stone-50 border border-stone-200 rounded-lg text-xs font-semibold text-stone-700 focus:outline-none"
          >
            <option value="ALL">All Payment Types</option>
            <option value="Cash">Cash</option>
            <option value="Credit">Khata / Credit</option>
            <option value="Bank Transfer">Bank / JazzCash</option>
            <option value="Card">Card</option>
          </select>

          {/* Sale Status Filter (Completed / Void) */}
          <select aria-label="Filter by sale status"
            value={saleStatus}
            onChange={(e) => setSaleStatus(e.target.value)}
            className="col-span-2 md:col-span-1 w-full min-w-0 px-3 py-2 bg-stone-50 border border-stone-200 rounded-lg text-xs font-semibold text-stone-700 focus:outline-none"
            title="Filter by sale status"
          >
            <option value="ALL">All Sales</option>
            <option value="COMPLETED">Completed</option>
            <option value="VOID">Void</option>
          </select>
        </div>
      </div>

      {/* Invoices Table */}
      <div className="bg-white rounded-xl border border-stone-200 shadow-xs overflow-hidden">
        <div className="overflow-x-auto">
          <table className="w-full min-w-[760px] text-left border-collapse text-xs">
            <thead>
              <tr className="bg-stone-50 text-stone-600 font-bold uppercase border-b border-stone-200 text-[11px] tracking-wider">
                <th className="py-3 px-4">Invoice #</th>
                <th className="py-3 px-4">Date & Time</th>
                <th className="py-3 px-4">Customer</th>
                <th className="py-3 px-4 text-center">Items</th>
                <th className="py-3 px-4 text-right">Bill Total</th>
                <th className="py-3 px-4 text-right">Paid</th>
                <th className="py-3 px-4 text-right">Balance Due</th>
                {isAdmin && <th className="py-3 px-4 text-right">Profit</th>}
                <th className="py-3 px-4 text-center">Payment Status</th>
                <th className="py-3 px-4 text-center">Delivery Status</th>
                <th className="py-3 px-4 text-center">Actions</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-stone-200">
              {isLoading ? (
                <tr>
                  <td colSpan={isAdmin ? 11 : 10} className="py-12 text-center text-stone-400">
                    <RefreshCw className="w-6 h-6 animate-spin mx-auto mb-2 text-amber-600" />
                    Loading invoices...
                  </td>
                </tr>
              ) : displayedSales.length === 0 ? (
                <tr>
                  <td colSpan={isAdmin ? 11 : 10} className="py-12 text-center text-stone-400">
                    <Receipt className="w-8 h-8 mx-auto mb-2 text-stone-300" />
                    No sales invoices found matching your criteria.
                  </td>
                </tr>
              ) : (
                displayedSales.map((sale) => (
                  <tr
                    key={sale.id}
                    className={`hover:bg-stone-50/70 transition-colors ${
                      sale.status === 'VOID' ? 'bg-rose-50/60' : ''
                    }`}
                  >
                    <td className="py-3 px-4 font-mono font-bold text-stone-900">
                      <div className="flex items-center space-x-1.5">
                        <span className={sale.status === 'VOID' ? 'line-through text-stone-500' : ''}>
                          {sale.invoice_number}
                        </span>
                        {sale.status === 'VOID' && (
                          <span className="inline-flex items-center px-1.5 py-0.5 rounded-full text-[11px] font-black bg-rose-700 text-white">
                            <Ban className="w-2.5 h-2.5 mr-0.5" />
                            VOID
                          </span>
                        )}
                      </div>
                      {sale.status === 'VOID' && sale.void_reason && (
                        <div className="text-[11px] font-sans font-medium text-rose-700 mt-0.5 max-w-[180px] truncate" title={sale.void_reason}>
                          {sale.void_reason}
                        </div>
                      )}
                    </td>

                    <td className="py-3 px-4 text-stone-600 whitespace-nowrap">
                      {new Date(sale.sale_date).toLocaleDateString('en-PK', {
                        day: '2-digit',
                        month: 'short',
                        year: 'numeric',
                        hour: '2-digit',
                        minute: '2-digit',
                      })}
                    </td>

                    <td className="py-3 px-4">
                      <div className="font-semibold text-stone-900">{sale.customer_name}</div>
                      {sale.customer_phone && (
                        <div className="text-[11px] text-stone-500">{sale.customer_phone}</div>
                      )}
                    </td>

                    <td className="py-3 px-4 text-center font-medium text-stone-600">
                      {sale.items_count || 1}
                    </td>

                    <td className="py-3 px-4 text-right font-black text-stone-900">
                      <div>
                        Rs. {(Number(sale.net_total ?? sale.grand_total) || 0).toLocaleString()}
                      </div>
                      {(Number(sale.returned_amount) || 0) > 0 && (
                        <div className="text-[11px] text-rose-600 font-medium">
                          (Ret: -Rs. {(Number(sale.returned_amount) || 0).toLocaleString()})
                        </div>
                      )}
                    </td>

                    <td className="py-3 px-4 text-right font-semibold text-emerald-700">
                      Rs. {(Number(sale.paid_amount) || 0).toLocaleString()}
                    </td>

                    <td className="py-3 px-4 text-right font-semibold">
                      {Number(sale.due_amount) > 0 ? (
                        <span className="text-rose-700 font-bold">
                          Rs. {(Number(sale.due_amount) || 0).toLocaleString()}
                        </span>
                      ) : (
                        <span className="text-stone-400">-</span>
                      )}
                    </td>

                    {isAdmin && (
                      <td
                        className={`py-3 px-4 text-right font-bold ${
                          (Number(sale.gross_profit) || 0) < 0 ? 'text-rose-700' : 'text-amber-700'
                        }`}
                      >
                        Rs. {(Number(sale.gross_profit) || 0).toLocaleString()}
                      </td>
                    )}

                    <td className="py-3 px-4 text-center">
                      {sale.status === 'VOID' ? (
                        <span className="inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-black bg-rose-700 text-white">
                          <Ban className="w-2.5 h-2.5 mr-1" />
                          VOID
                        </span>
                      ) : (
                      <span
                        className={`inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-bold ${
                          sale.payment_status === 'PAID'
                            ? 'bg-emerald-100 text-emerald-800'
                            : sale.payment_status === 'PARTIAL'
                            ? 'bg-amber-100 text-amber-800'
                            : 'bg-rose-100 text-rose-800'
                        }`}
                      >
                        {sale.payment_status === 'PAID' && <CheckCircle2 className="w-2.5 h-2.5 mr-1" />}
                        {sale.payment_status}
                      </span>
                      )}
                    </td>

                    <td className="py-3 px-4 text-center">
                      <span
                        className={`inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-bold ${
                          sale.delivery_status === 'DELIVERED' || !sale.delivery_status
                            ? 'bg-emerald-100 text-emerald-800'
                            : sale.delivery_status === 'PARTIAL_DELIVERY' || sale.delivery_status === 'PARTIAL'
                            ? 'bg-amber-100 text-amber-900 border border-amber-300'
                            : 'bg-rose-100 text-rose-800'
                        }`}
                      >
                        <Truck className="w-2.5 h-2.5 mr-1" />
                        {sale.delivery_status === 'PARTIAL_DELIVERY' || sale.delivery_status === 'PARTIAL'
                          ? 'Partial Delivery'
                          : sale.delivery_status === 'PENDING_DELIVERY' || sale.delivery_status === 'PENDING'
                          ? 'Pending Delivery'
                          : sale.delivery_status === 'DELIVERED' || !sale.delivery_status
                          ? 'Delivered'
                          : sale.delivery_status}
                      </span>
                    </td>

                    <td className="py-3 px-4 text-center">
                      <div className="flex items-center justify-center space-x-1.5">
                        <button
                          type="button"
                          disabled={sale.status === 'VOID' || openingLookupId !== null}
                          onClick={() => openInvoiceLookup(sale, 'delivery')}
                          className="p-2 bg-amber-50 hover:bg-amber-100 disabled:opacity-40 disabled:cursor-not-allowed text-amber-900 border border-amber-300 rounded-lg transition-colors inline-flex items-center space-x-1"
                          title={sale.status === 'VOID' ? 'Disabled: this sale is VOID' : 'Record partial pickup / delivery'}
                        >
                          <Truck className="w-3.5 h-3.5 text-amber-700" />
                          <span className="text-[11px] font-bold">{openingLookupId === sale.id ? 'Loading…' : 'Delivery'}</span>
                        </button>

                        <button
                          type="button"
                          disabled={openingLookupId !== null}
                          onClick={() => openInvoiceLookup(sale, 'details')}
                          className="p-2 bg-stone-100 hover:bg-stone-200 text-stone-700 rounded-lg transition-colors inline-flex items-center space-x-1"
                          title={
                            sale.status === 'VOID'
                              ? 'View void invoice details'
                              : 'Scan Barcode / Settle Payment / Return Items'
                          }
                        >
                          <RotateCcw className="w-3.5 h-3.5" />
                          <span className="text-[11px] font-bold">{openingLookupId === sale.id ? 'Loading…' : 'Manage'}</span>
                        </button>

                        <button
                          type="button"
                          onClick={() => openInvoiceReceipt(sale.id)}
                          className="p-2 bg-stone-100 hover:bg-stone-200 text-stone-700 hover:text-stone-900 rounded-lg transition-colors inline-flex items-center space-x-1"
                          title="View & Print Bill"
                        >
                          <Printer className="w-3.5 h-3.5" />
                          <span className="text-[11px] font-bold">Print</span>
                        </button>
                      </div>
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
          Showing <strong className="text-stone-800">{sales.length}</strong> of{' '}
          <strong className="text-stone-800">
            {totalCount !== null ? totalCount : hasMore ? `${sales.length}+` : sales.length}
          </strong> invoices loaded
        </span>
        {hasMore && (
          <button type="button" onClick={() => fetchSales(true)} disabled={isLoadingMore} className="inline-flex items-center space-x-1.5 px-4 py-2 bg-amber-700 hover:bg-amber-800 disabled:opacity-50 text-white rounded-lg text-xs font-bold shadow-xs transition-colors">
            <RefreshCw className={`w-3.5 h-3.5 ${isLoadingMore ? 'animate-spin' : ''}`} />
            <span>{isLoadingMore ? 'Loading...' : 'Load More'}</span>
          </button>
        )}
      </div>

      {/* Invoice Print & Preview Modal */}
      {selectedSaleForModal && (
        <ReceiptModal
          sale={selectedSaleForModal}
          onClose={() => setSelectedSaleForModal(null)}
        />
      )}

      {/* Invoice Barcode Lookup, Quick Settle & Returns Center Modal */}
      {showLookupModal && (
        <InvoiceLookupModal
          initialSale={selectedSaleForLookup}
          initialTab={lookupInitialTab}
          onClose={() => {
            setShowLookupModal(false);
            setSelectedSaleForLookup(null);
          }}
          onInvoiceUpdated={() => {
            fetchSales(false, true);
          }}
        />
      )}
    </div>
  );
};
