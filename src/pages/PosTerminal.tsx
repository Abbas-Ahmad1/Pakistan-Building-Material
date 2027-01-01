import React, { useState, useEffect, useMemo, useRef } from 'react';
import {
  Search,
  ShoppingCart,
  Trash2,
  Plus,
  Minus,
  User,
  UserPlus,
  Printer,
  CreditCard,
  Banknote,
  Building2,
  Clock,
  Check,
  AlertCircle,
  Package,
  RefreshCw,
  RotateCcw,
  QrCode,
  ScanLine,
  Wallet,
  ChevronDown,
  ChevronUp,
  X,
  ArrowRight,
  CheckCircle2,
  ShieldAlert,
  UserCheck,
  FileText,
  Pencil,
} from 'lucide-react';
import { apiRequest } from '../services/api';
import { Product, Customer, CartItem, Sale, Category, CashDrawerShift } from '../types';
import { ReceiptModal } from '../components/pos/ReceiptModal';
import { InvoiceLookupModal } from '../components/pos/InvoiceLookupModal';
import { CashDrawerModal } from '../components/pos/CashDrawerModal';
import { VariantPickerModal, VariantGroup, isVariantProduct, variantGroupKey, variantGroupTitle } from '../components/pos/VariantPickerModal';
import { useAuth } from '../context/AuthContext';
import { useSettings } from '../context/SettingsContext';
import { CASHIER_DISCOUNT_CAP_PERCENT, cashierDiscountCapRs } from '../utils/policy';
import { formatMoney } from '../utils/format';

// Cashier discount cap comes from utils/policy (FE-09, mirrors backend
// Policy.php); re-exported for any existing importers.
export { CASHIER_DISCOUNT_CAP_PERCENT };

// Customer mobile is the unique khata identity (Abbas, 2026-12-20).
// Canonical form 03xxxxxxxxx; +92 / 0092 / spaces / dashes of the same
// number must match the same customer, never create a duplicate.
export function normalizePkMobile(raw: string): string | null {
  let digits = (raw || '').replace(/\D+/g, '');
  if (digits.startsWith('0092')) digits = '0' + digits.slice(4);
  else if (digits.startsWith('92') && digits.length === 12) digits = '0' + digits.slice(2);
  else if (digits.length === 10 && digits.startsWith('3')) digits = '0' + digits;
  return /^03\d{9}$/.test(digits) ? digits : null;
}

// Escape every value interpolated into the estimate print HTML so a
// product/customer/store name containing markup cannot inject HTML/JS
// into the print window (audit item 9).
export function escapeHtml(value: unknown): string {
  return String(value ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#39;');
}

function newIdempotencyKey(): string {
  const c: any = typeof crypto !== 'undefined' ? crypto : null;
  if (c && typeof c.randomUUID === 'function') return c.randomUUID();
  return `pos-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 12)}-${Math.random().toString(36).slice(2, 12)}`;
}

// Fractional-quantity input (e.g. 0.5 trolley of sand, 1.250 kg).
// Keeps the raw text while typing so "0", "0." and "" are not forced
// back to 1 the way Math.max(1, Number(...)) did; only a valid number
// (committed rounded to 3 decimal places, L-17) reaches the cart, and
// an invalid/empty entry shows a message and reverts on blur instead
// of deleting the line or silently doing nothing.
const QuantityInput: React.FC<{
  value: number;
  onCommit: (qty: number) => void;
  className?: string;
  ariaLabel: string;
  allowZero?: boolean;
}> = ({ value, onCommit, className, ariaLabel, allowZero = false }) => {
  const [text, setText] = useState(String(value));
  const [focused, setFocused] = useState(false);
  const [qtyError, setQtyError] = useState('');
  useEffect(() => {
    if (!focused) setText(String(value));
  }, [value, focused]);
  return (
    <span className="inline-flex flex-col items-stretch flex-1 min-w-0">
      <input
        type="number"
        inputMode="decimal"
        step="0.001"
        min="0"
        aria-label={ariaLabel}
        aria-invalid={!!qtyError}
        value={text}
        onFocus={(e) => {
          setFocused(true);
          e.target.select();
        }}
        onChange={(e) => {
          const raw = e.target.value;
          setText(raw);
          const n = Number(raw);
          if (raw.trim() !== '' && Number.isFinite(n) && (allowZero ? n >= 0 : n > 0)) {
            setQtyError('');
            onCommit(Math.round(n * 1000) / 1000);
          } else if (raw.trim() !== '') {
            setQtyError(allowZero ? 'Enter 0 or more (up to 3 decimals).' : 'Enter a quantity above 0 (up to 3 decimals).');
          } else {
            setQtyError('');
          }
        }}
        onBlur={() => {
          setFocused(false);
          const n = Number(text);
          if (text.trim() === '' || !Number.isFinite(n) || (allowZero ? n < 0 : n <= 0)) {
            setText(String(value));
            setQtyError('');
          } else {
            // Show exactly what was committed (3dp), e.g. 1.2345 -> 1.235.
            setText(String(Math.round(n * 1000) / 1000));
          }
        }}
        className={qtyError ? `${className || ''} border-rose-500 ring-1 ring-rose-300` : className}
      />
      {qtyError && (
        <span role="alert" className="mt-0.5 text-[10px] font-bold text-rose-700">{qtyError}</span>
      )}
    </span>
  );
};

// +/- step: half units for fractional/small quantities (0.5 trolley),
// whole units for normal bag/piece counts.
const qtyStep = (qty: number): number => (qty <= 1 || qty % 1 !== 0 ? 0.5 : 1);

export const PosTerminal: React.FC = () => {
  const { user, branches, currentBranch, switchBranch } = useAuth();
  const { settings } = useSettings();
  const isAdmin = user?.role === 'ADMIN';
  // L-17: one reading of the negative-stock setting for add-to-cart,
  // the product cards and the over-stock warning.
  const allowNegativeStock = (() => {
    const v = (settings as any)?.allow_negative_stock;
    return v === true || v === 'true' || v === 1 || v === '1';
  })();

  // Products & Categories
  const [products, setProducts] = useState<Product[]>([]);
  const [categories, setCategories] = useState<Category[]>([]);
  const [selectedCategory, setSelectedCategory] = useState<number | 'ALL'>('ALL');
  const [searchQuery, setSearchQuery] = useState('');
  const [isLoadingProducts, setIsLoadingProducts] = useState(true);
  // OPS-02: paged catalog + server search. The cart holds its own
  // product copies and prices are re-quoted by product id, so paging
  // or searching never disturbs a bill in progress.
  const POS_PAGE_SIZE = 60;
  const [productsTotal, setProductsTotal] = useState<number | null>(null);
  const [allItemsTotal, setAllItemsTotal] = useState<number | null>(null);
  const [isLoadingMoreProducts, setIsLoadingMoreProducts] = useState(false);
  const [variantPickerGroup, setVariantPickerGroup] = useState<VariantGroup | null>(null);

  // Cart State
  const [cart, setCart] = useState<CartItem[]>([]);
  // Cart price edit: which line is being edited + its input/error.
  const [editingPriceId, setEditingPriceId] = useState<number | null>(null);
  const [priceEditInput, setPriceEditInput] = useState('');
  const [priceEditError, setPriceEditError] = useState<string | null>(null);
  const [orderDiscount, setOrderDiscount] = useState<number>(0);
  const [loadingFee, setLoadingFee] = useState<number>(0);

  // Customers & Contractor Khata State
  const [customers, setCustomers] = useState<Customer[]>([]);
  // OPS-02: first page of the directory only; a khata mobile or
  // contractor search that misses locally is looked up on the server
  // and merged in, so no customer becomes unreachable.
  const [customersTotal, setCustomersTotal] = useState<number | null>(null);
  const [customerLookupPending, setCustomerLookupPending] = useState(false);
  const [customerSearchError, setCustomerSearchError] = useState<string | null>(null);
  // No customer selected until a mobile matches / one is picked:
  // defaulting to id 1 (or customers[0]) showed a real customer's
  // khata due before anyone was selected.
  const [selectedCustomerId, setSelectedCustomerId] = useState<number | null>(null);
  const [showAddCustomerModal, setShowAddCustomerModal] = useState(false);
  const [addCustomerError, setAddCustomerError] = useState<string | null>(null);
  const [isContractorDropdownOpen, setIsContractorDropdownOpen] = useState(false);
  const [contractorSearchQuery, setContractorSearchQuery] = useState('');
  const [isMobileCartOpen, setIsMobileCartOpen] = useState(false);
  const [customerMobile, setCustomerMobile] = useState('');
  const [customerNameInput, setCustomerNameInput] = useState('');
  // The typed new-customer name belongs to ONE mobile number. If the
  // number is changed to a different (also new) number, the old name
  // must not carry over and create that account under the wrong name.
  const [customerNameForMobile, setCustomerNameForMobile] = useState<string | null>(null);
  const [newCustomerForm, setNewCustomerForm] = useState({
    name: '',
    phone: '',
    address: '',
    credit_limit: '',
  });

  // Payment State
  const [paymentMethod, setPaymentMethod] = useState<'Cash' | 'Credit' | 'Bank Transfer' | 'Card'>('Cash');
  const [paidAmount, setPaidAmount] = useState<string>('');
  // Audit item 18: once the cashier types the tendered amount by hand it
  // is never auto-reset by cart/total changes. Auto-fill runs only until
  // the first manual edit (reset on new bill / clear / branch switch /
  // explicit payment-method change).
  const [paidAmountTouched, setPaidAmountTouched] = useState(false);
  // L-17: invalid checkout amounts (negative / not a number / huge)
  // show inline instead of silently clamping to 0 or showing NaN/∞.
  const [checkoutInputError, setCheckoutInputError] = useState('');
  // Audit item 19: batch quote-price refresh state. A failed refresh
  // means on-screen prices may be stale: warn visibly and block
  // checkout/estimate until a refresh succeeds.
  const [quotePriceError, setQuotePriceError] = useState<string | null>(null);
  const [isQuotePricePending, setIsQuotePricePending] = useState(false);
  const [quoteRetryNonce, setQuoteRetryNonce] = useState(0);
  const [creditOverrideReason, setCreditOverrideReason] = useState<string>('');
  const [isSubmitting, setIsSubmitting] = useState(false);
  const [isCreatingEstimate, setIsCreatingEstimate] = useState(false);
  const [estimateSuccess, setEstimateSuccess] = useState<{
    id: number;
    quotation_number: string;
    grand_total: number;
    subtotal: number;
    discount_amount: number;
    loading_fee: number;
    customer_name: string;
    customer_phone: string;
    items: { name: string; unit: string; quantity: number; unit_price: number; line_total: number }[];
  } | null>(null);
  const [errorMsg, setErrorMsg] = useState<string | null>(null);
  // Idempotency (audit item 4): one stable key per checkout/estimate
  // attempt. The key is bound to the exact payload signature, so a
  // retry/double-click with the same cart reuses it, any cart/payment
  // change mints a new one, and success clears it for the next bill.
  const saleIdempotencyRef = useRef<{ key: string; signature: string } | null>(null);
  const estimateIdempotencyRef = useRef<{ key: string; signature: string } | null>(null);
  const checkoutInFlightRef = useRef(false);
  const estimateInFlightRef = useRef(false);
  const idempotencyKeyFor = (
    ref: { current: { key: string; signature: string } | null },
    payload: unknown
  ): string => {
    const signature = JSON.stringify(payload);
    if (!ref.current || ref.current.signature !== signature) {
      ref.current = { key: newIdempotencyKey(), signature };
    }
    return ref.current.key;
  };

  // Completed Invoice Modal
  const [completedSale, setCompletedSale] = useState<Sale | null>(null);

  // Invoice Barcode Scanning & Verification Center State
  const [showInvoiceLookupModal, setShowInvoiceLookupModal] = useState(false);
  const [activeInvoiceForLookup, setActiveInvoiceForLookup] = useState<Sale | null>(null);
  const [barcodeScanInput, setBarcodeScanInput] = useState('');
  const [scanNotice, setScanNotice] = useState<string | null>(null);
  const [isScanningInvoice, setIsScanningInvoice] = useState(false);
  const [recentInvoices, setRecentInvoices] = useState<{ id: number; invoice_number: string; payment_status: string }[]>([]);
  const barcodeInputRef = useRef<HTMLInputElement>(null);

  // Cash Drawer Shift State
  const [activeShift, setActiveShift] = useState<CashDrawerShift | null>(null);
  const [showCashDrawerModal, setShowCashDrawerModal] = useState(false);
  const [isLoadingShift, setIsLoadingShift] = useState(false);

  // Fetch active cash drawer shift
  const fetchShiftData = async (branchIdOverride?: number) => {
    const branchId = branchIdOverride || user?.branch_id || currentBranch?.id || 1;
    setIsLoadingShift(true);
    try {
      // Backend: GET /api/cash-drawer/status -> { is_open, shift | null }
      // with live metrics + expenses_list on the open shift.
      const res = await apiRequest<{
        is_open: boolean;
        shift: (CashDrawerShift & { expenses_list?: any[] }) | null;
      }>(`/api/cash-drawer/status?branch_id=${branchId}`);

      if (res.success && res.data?.is_open && res.data?.shift) {
        const s = res.data.shift;
        setActiveShift({
          ...s,
          branch_id: branchId,
          status: 'OPEN',
          opening_balance: Number(s.opening_balance || 0),
          cash_sales_amount: Number(s.cash_sales_amount || 0),
          other_sales_amount: Number(s.other_sales_amount || 0),
          total_sales_amount: Number(s.total_sales_amount || 0),
          cash_refunds_amount: Number(s.cash_refunds_amount || 0),
          drawer_expenses_amount: Number(s.drawer_expenses_amount || 0),
          expected_closing_cash: Number(s.expected_closing_cash || 0),
          expenses: s.expenses_list || [],
        });
      } else {
        setActiveShift(null);
        if (!res.success) {
          setErrorMsg(res.message || 'Cash drawer shift status could not be loaded. Cash sales are paused until it loads.');
        }
      }
    } catch (_) {
      setActiveShift(null);
      setErrorMsg('Cash drawer shift status could not be loaded. Cash sales are paused until it loads.');
    } finally {
      setIsLoadingShift(false);
    }
  };

  // One page of the catalog for the current search/category.
  // append = Load More; keepLoaded = refresh (after a sale / branch
  // switch / refresh button) without snapping back to page 1.
  const productsSeqRef = useRef(0);
  const fetchProductsPage = async (append = false, keepLoaded = false) => {
    const seq = ++productsSeqRef.current;
    if (append) setIsLoadingMoreProducts(true); else setIsLoadingProducts(true);
    const params = new URLSearchParams({
      status: 'active',
      limit: String(keepLoaded ? Math.min(1000, Math.max(POS_PAGE_SIZE, products.length)) : POS_PAGE_SIZE),
      offset: String(append ? products.length : 0),
    });
    if (searchQuery.trim()) params.set('search', searchQuery.trim());
    if (selectedCategory !== 'ALL') params.set('category_id', String(selectedCategory));
    try {
      const res = await apiRequest<Product[]>(`/api/products?${params.toString()}`);
      if (seq !== productsSeqRef.current) return;
      if (res.success && res.data) {
        setProducts((prev) =>
          append
            ? [...prev, ...res.data!.filter((r) => !prev.some((x) => x.id === r.id))]
            : res.data!
        );
        const total = res.total !== undefined && res.total !== null ? Number(res.total) : null;
        setProductsTotal(total);
        if (!searchQuery.trim() && selectedCategory === 'ALL') setAllItemsTotal(total);
      } else {
        setErrorMsg(
          append
            ? res.message || 'Could not load more products. Loaded products and the cart are unchanged.'
            : res.message || 'Products could not be loaded.'
        );
      }
    } catch (_) {
      if (seq === productsSeqRef.current) {
        setErrorMsg('Products could not be loaded. Please check the connection and refresh.');
      }
    } finally {
      if (seq === productsSeqRef.current) {
        setIsLoadingProducts(false);
        setIsLoadingMoreProducts(false);
      }
    }
  };

  // Server search/category: refetch page 1 (debounced for typing).
  // The first run is skipped: the mount fetchData below loads page 1.
  const firstProductFilterRunRef = useRef(true);
  useEffect(() => {
    if (firstProductFilterRunRef.current) {
      firstProductFilterRunRef.current = false;
      return;
    }
    const timer = setTimeout(() => fetchProductsPage(), 250);
    return () => clearTimeout(timer);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [searchQuery, selectedCategory]);

  const mergeCustomers = (rows: Customer[]) => {
    if (!rows.length) return;
    setCustomers((prev) => {
      const byId = new Map(prev.map((c) => [c.id, c]));
      rows.forEach((c) => byId.set(c.id, c));
      return Array.from(byId.values());
    });
  };

  // Fetch initial products, categories, customers
  const fetchData = async () => {
    fetchProductsPage(false, true);
    try {
      const [catRes, custRes] = await Promise.all([
        apiRequest<Category[]>('/api/categories'),
        apiRequest<Customer[]>('/api/customers?limit=200'),
      ]);

      const failures: string[] = [];
      if (catRes.success && catRes.data) setCategories(catRes.data);
      else failures.push(catRes.message || 'Categories could not be loaded.');
      if (!custRes.success) failures.push(custRes.message || 'Customers could not be loaded; khata lookup may be incomplete.');
      if (custRes.success && custRes.data) {
        setCustomers(custRes.data);
        setCustomersTotal(custRes.total !== undefined && custRes.total !== null ? Number(custRes.total) : null);
        // No walk-in default: every bill needs a customer mobile.
        // Keep an existing selection only if it is a real customer.
      }

      // Also fetch recent invoices for quick lookup chips (FE-08: a
      // failure is shown, not silently an empty chip row).
      const salesRes = await apiRequest<Sale[]>('/api/sales?limit=5');
      if (salesRes.success && salesRes.data) {
        setRecentInvoices(
          salesRes.data.map((s) => ({
            id: s.id,
            invoice_number: s.invoice_number,
            payment_status: s.payment_status,
          }))
        );
      } else {
        failures.push(salesRes.message || 'Recent bills could not be loaded.');
      }
      if (failures.length) setErrorMsg(failures.join(' '));
    } catch (err: any) {
      console.error('Error loading POS data:', err);
      setErrorMsg('POS data could not be loaded. Please check the connection and refresh.');
    }
  };

  useEffect(() => {
    fetchData();
    fetchShiftData();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  // Audit item 17: a cart/shift belongs to one branch only. Clear every
  // bill-scoped state so nothing from the old branch can be billed or
  // taken as cash in the new branch.
  const clearBillStateForBranchSwitch = () => {
    setCart([]);
    setActiveShift(null);
    setOrderDiscount(0);
    setLoadingFee(0);
    setPaidAmount('');
    setPaidAmountTouched(false);
    setCustomerMobile('');
    setCustomerNameInput('');
    setCustomerNameForMobile(null);
    setCreditOverrideReason('');
    setQuotePriceError(null);
    setIsMobileCartOpen(false);
    saleIdempotencyRef.current = null;
    estimateIdempotencyRef.current = null;
  };

  const handleBranchSwitch = async (branchId: number) => {
    const currentBranchId = user?.branch_id || currentBranch?.id || 1;
    if (branchId === currentBranchId) return;
    if (
      cart.length > 0 &&
      !window.confirm(
        'Switching branch will clear the current cart and shift. Continue?'
      )
    ) {
      return;
    }
    const switched = await switchBranch(branchId);
    if (!switched) {
      setErrorMsg('Branch could not be switched. Cart and shift are unchanged.');
      return;
    }
    clearBillStateForBranchSwitch();
    fetchData();
    // Explicit branch id: `user` state has not re-rendered yet, so the
    // closure would otherwise fetch the OLD branch's shift.
    fetchShiftData(branchId);
  };

  // Safety net: if the branch changes anywhere else while POS is open,
  // the old branch's cart/shift must not survive into the new branch.
  const prevBranchIdRef = useRef<number | null>(null);
  useEffect(() => {
    const branchId = user?.branch_id || null;
    if (branchId === null) return;
    if (prevBranchIdRef.current !== null && prevBranchIdRef.current !== branchId) {
      clearBillStateForBranchSwitch();
      fetchData();
      fetchShiftData(branchId);
    }
    prevBranchIdRef.current = branchId;
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [user?.branch_id]);

  // Quick Barcode Scanning Handler for receipts
  const handleScanInvoiceBarcode = async (inputCode?: string) => {
    const code = (inputCode || barcodeScanInput).trim();
    if (!code) {
      setActiveInvoiceForLookup(null);
      setShowInvoiceLookupModal(true);
      return;
    }

    setIsScanningInvoice(true);
    try {
      // GET /api/sales/lookup/{code} returns the show() shape; DECIMAL
      // columns may arrive as strings, so coerce money fields for the modal.
      const res = await apiRequest<Sale>(`/api/sales/lookup/${encodeURIComponent(code)}`);
      if (res.success && res.data) {
        setActiveInvoiceForLookup({
          ...res.data,
          id: Number(res.data.id),
          subtotal: Number(res.data.subtotal || 0),
          tax_amount: Number(res.data.tax_amount || 0),
          discount_amount: Number(res.data.discount_amount || 0),
          grand_total: Number(res.data.grand_total || 0),
          net_total: res.data.net_total === undefined ? undefined : Number(res.data.net_total),
          paid_amount: Number(res.data.paid_amount || 0),
          due_amount: Number(res.data.due_amount || 0),
          returned_amount: Number(res.data.returned_amount || 0),
        });
      } else {
        setActiveInvoiceForLookup(null);
      }
      setShowInvoiceLookupModal(true);
      setBarcodeScanInput('');
    } catch (err) {
      setActiveInvoiceForLookup(null);
      setShowInvoiceLookupModal(true);
    } finally {
      setIsScanningInvoice(false);
    }
  };


  // ---- Product barcode scanning (FE-07) ----
  // One scanner, two code kinds, distinguished by content:
  //  - QR payload "INVOICE:<no>|AMT:..|DUE:.." or a code starting with
  //    the invoice prefix -> invoice lookup (existing behaviour).
  //  - A product barcode/SKU (exact match, loaded catalog first, then
  //    the server search) -> add that product to the cart.
  //  - Anything else -> invoice lookup fallback (numeric sale id etc.).
  const isInvoiceCode = (code: string): boolean => {
    if (/^INVOICE:/i.test(code)) return true;
    const prefix = String(settings.invoice_prefix || '').trim();
    return prefix !== '' && code.toUpperCase().startsWith(prefix.toUpperCase());
  };

  const handleScannedCode = async (rawCode: string) => {
    const code = rawCode.trim();
    if (!code) return;
    setScanNotice(null);

    if (/^INVOICE:/i.test(code)) {
      const invoiceNo = code.slice('INVOICE:'.length).split('|')[0].trim();
      if (invoiceNo) {
        await handleScanInvoiceBarcode(invoiceNo);
        return;
      }
    }
    if (isInvoiceCode(code)) {
      await handleScanInvoiceBarcode(code);
      return;
    }

    const addScannedProduct = (product: Product): boolean => {
      if (addToCart(product)) {
        setScanNotice(`Added to cart: ${product.name}`);
        setErrorMsg(null);
        return true;
      }
      // addToCart already set the clear out-of-stock message.
      return true; // recognised product; do not fall through to invoice
    };

    const exact = await findExactProductByCode(code);
    if (exact) {
      addScannedProduct(exact);
      return;
    }

    await handleScanInvoiceBarcode(code);
  };

  // Exact barcode/SKU lookup: loaded page first, then the server (the
  // product may be on a later catalog page or added after POS opened).
  // Exact match only — a partial name match must never add the wrong
  // item to a bill.
  const findExactProductByCode = async (code: string): Promise<Product | null> => {
    const local = products.find(
      (p) => (p.barcode && p.barcode === code) || p.sku === code
    );
    if (local) return local;
    try {
      const res = await apiRequest<Product[]>(
        `/api/products/search?q=${encodeURIComponent(code)}`
      );
      const exact = (res.success && Array.isArray(res.data) ? res.data : []).find(
        (p: any) => (p.barcode && p.barcode === code) || p.sku === code
      );
      if (exact) {
        return {
          ...exact,
          selling_price: Number(exact.selling_price || 0),
          wholesale_price: Number(exact.wholesale_price || 0),
          current_stock: Number(exact.current_stock || 0),
          minimum_stock: Number(exact.minimum_stock || 0),
        } as Product;
      }
    } catch (_) {
      // caller decides the fallback (invoice lookup / keep filtering)
    }
    return null;
  };

  // Enter in the product search box: an exact barcode/SKU adds to the
  // cart (even from a later catalog page); a plain name search just
  // keeps filtering and never opens the invoice lookup.
  const handleSearchEnter = async (code: string) => {
    if (!code) return;
    if (isInvoiceCode(code)) {
      setSearchQuery('');
      handleScannedCode(code);
      return;
    }
    const exact = await findExactProductByCode(code);
    if (!exact) return;
    setSearchQuery('');
    if (addToCart(exact)) {
      setScanNotice(`Added to cart: ${exact.name}`);
      setErrorMsg(null);
    }
    // else: addToCart already set the clear out-of-stock message.
  };

  // Keyboard-wedge scanner: a gun "types" the code in a burst ending
  // with Enter. When focus is NOT in a form field, capture that burst
  // so scanning works without clicking the scanner box first. Slow
  // human typing (avg > 60ms/char) is ignored, and fields keep their
  // normal behaviour (the scanner box + product search handle Enter
  // themselves).
  const wedgeBufferRef = useRef<{ chars: string; lastAt: number; startedAt: number }>({
    chars: '',
    lastAt: 0,
    startedAt: 0,
  });
  useEffect(() => {
    const onWedgeKey = (e: KeyboardEvent) => {
      if (completedSale || showInvoiceLookupModal || showCashDrawerModal || showAddCustomerModal) return;
      const target = e.target as HTMLElement | null;
      const tag = target?.tagName;
      if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || target?.isContentEditable) return;
      const now = performance.now();
      const buf = wedgeBufferRef.current;
      if (e.key === 'Enter') {
        const code = buf.chars;
        const elapsed = now - buf.startedAt;
        wedgeBufferRef.current = { chars: '', lastAt: 0, startedAt: 0 };
        if (code.length >= 4 && elapsed <= code.length * 60) {
          e.preventDefault();
          handleScannedCode(code);
        }
        return;
      }
      if (e.key.length !== 1 || e.ctrlKey || e.metaKey || e.altKey) return;
      if (now - buf.lastAt > 100) {
        wedgeBufferRef.current = { chars: e.key, lastAt: now, startedAt: now };
      } else {
        buf.chars += e.key;
        buf.lastAt = now;
      }
    };
    window.addEventListener('keydown', onWedgeKey);
    return () => window.removeEventListener('keydown', onWedgeKey);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [products, settings.invoice_prefix, completedSale, showInvoiceLookupModal, showCashDrawerModal, showAddCustomerModal]);

  // Keyboard shortcut Ctrl+B or F2 to focus barcode scanner input, F4 for cash drawer
  useEffect(() => {
    const handleKeyDown = (e: KeyboardEvent) => {
      if ((e.ctrlKey && e.key.toLowerCase() === 'b') || e.key === 'F2') {
        e.preventDefault();
        barcodeInputRef.current?.focus();
      } else if (e.key === 'F4') {
        e.preventDefault();
        setShowCashDrawerModal((prev) => !prev);
      }
    };
    window.addEventListener('keydown', handleKeyDown);
    return () => window.removeEventListener('keydown', handleKeyDown);
  }, []);

  // Products arrive already filtered by the server (search/category).
  const filteredProducts = products;

  // Variant grouping (paint colour/packing): variants sharing
  // variant_group (fallback name) + brand + category collapse into
  // one card; clicking opens the colour -> packing picker. A lone
  // variant and plain products render exactly as before.
  const productCards = useMemo(() => {
    const groups = new Map<string, VariantGroup>();
    const order: Array<{ type: 'single'; product: Product } | { type: 'group'; group: VariantGroup }> = [];
    filteredProducts.forEach((product) => {
      if (!isVariantProduct(product)) {
        order.push({ type: 'single', product });
        return;
      }
      const key = variantGroupKey(product);
      let group = groups.get(key);
      if (!group) {
        group = { key, title: variantGroupTitle(product), brand: product.brand || '', variants: [] };
        groups.set(key, group);
        order.push({ type: 'group', group });
      }
      group.variants.push(product);
    });
    // A group with only one loaded variant behaves as a single card
    // (picker still works from search results with one match).
    return order;
  }, [filteredProducts]);

  // Mobile identity: typed number normalized, matched against the
  // directory in any stored format (last-10-digit comparison).
  const canonicalMobile = useMemo(() => normalizePkMobile(customerMobile), [customerMobile]);
  const matchedCustomer = useMemo(() => {
    if (!canonicalMobile) return null;
    const key = canonicalMobile.slice(1);
    return (
      customers.find(
        (c) => !c.is_walk_in && c.phone && c.phone.replace(/\D+/g, '').slice(-10) === key
      ) || null
    );
  }, [customers, canonicalMobile]);
  const isNewMobileCustomer = !!canonicalMobile && !matchedCustomer && !customerLookupPending;

  // Khata lookup beyond the first directory page: a complete mobile
  // with no local match is checked on the server before it is treated
  // as a new number, so an existing khata is never duplicated.
  const lookedUpMobileRef = useRef<string | null>(null);
  useEffect(() => {
    if (!canonicalMobile) {
      lookedUpMobileRef.current = null;
      setCustomerLookupPending(false);
      return;
    }
    if (matchedCustomer || lookedUpMobileRef.current === canonicalMobile) return;
    lookedUpMobileRef.current = canonicalMobile;
    setCustomerLookupPending(true);
    const mobile = canonicalMobile;
    const timer = setTimeout(async () => {
      const res = await apiRequest<Customer[]>(
        `/api/customers?search=${encodeURIComponent(mobile)}&limit=20`
      );
      if (lookedUpMobileRef.current !== mobile) return;
      setCustomerLookupPending(false);
      if (res.success && res.data) {
        mergeCustomers(res.data);
      } else {
        setErrorMsg(
          res.message ||
            'Customer lookup by mobile failed. Check the connection before creating a new khata for this number.'
        );
      }
    }, 300);
    return () => clearTimeout(timer);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [canonicalMobile, matchedCustomer?.id]);

  // Contractor dropdown search beyond the first directory page.
  useEffect(() => {
    const term = contractorSearchQuery.trim();
    if (term.length < 2) {
      setCustomerSearchError(null);
      return;
    }
    const timer = setTimeout(async () => {
      const res = await apiRequest<Customer[]>(
        `/api/customers?search=${encodeURIComponent(term)}&limit=50`
      );
      if (res.success && res.data) {
        mergeCustomers(res.data);
        setCustomerSearchError(null);
      } else {
        setCustomerSearchError(res.message || 'Customer search failed. Showing loaded customers only.');
      }
    }, 300);
    return () => clearTimeout(timer);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [contractorSearchQuery]);

  useEffect(() => {
    if (customerNameForMobile && canonicalMobile !== customerNameForMobile) {
      setCustomerNameInput('');
      setCustomerNameForMobile(null);
    }
  }, [canonicalMobile, customerNameForMobile]);

  // Name that may be sent for a new account: only the one typed for
  // exactly this mobile number.
  const effectiveNewCustomerName =
    canonicalMobile && customerNameForMobile === canonicalMobile ? customerNameInput.trim() : '';

  // Displayed customer = the mobile-matched khata only. With no
  // number entered, a new number, or walk-in chosen there is NO
  // selected customer, so no other customer's due can show. Clearing
  // the mobile (or finishing a bill, which clears it) hides the due.
  const selectedCustomer = matchedCustomer;

  // Keep the dropdown highlight in sync with the mobile match.
  useEffect(() => {
    setSelectedCustomerId(matchedCustomer ? matchedCustomer.id : null);
  }, [matchedCustomer?.id]);

  // Add product to cart. Returns false when out of stock so scan
  // handlers can tell the cashier instead of silently doing nothing.
  const addToCart = (product: Product): boolean => {
    if (product.current_stock <= 0 && !allowNegativeStock) {
      setErrorMsg(
        `'${product.name}' is out of stock (${Math.max(0, Number(product.current_stock) || 0)} ${product.unit} available) and was not added to the cart. ` +
        'To bill without stock, an ADMIN must turn on "Allow Negative Stock" in Store Settings.'
      );
      return false;
    }
    if (product.current_stock <= 0 && allowNegativeStock) {
      setScanNotice(
        `'${product.name}' has no stock — added anyway because negative stock is allowed. Stock will go below zero after this bill.`
      );
    }

    setCart((prev) => {
      // Duplicate lines are merged into the existing line for this
      // product (audit item 3), never added as a second line.
      const existing = prev.find((item) => item.product.id === product.id);
      if (existing) {
        return prev.map((item) => {
          if (item.product.id === product.id) {
            const newQty = item.quantity + 1;
            const wasFullyDelivered = (item.delivered_quantity ?? item.quantity) >= item.quantity;
            return {
              ...item,
              quantity: newQty,
              delivered_quantity: wasFullyDelivered ? newQty : (item.delivered_quantity ?? newQty),
              lineTotal: Math.max(0, Math.round((newQty * item.unitPrice - item.discount) * 100) / 100),
            };
          }
          return item;
        });
      }

      // Add new item with default retail price and 100% picked up by default
      return [
        ...prev,
        {
          product,
          quantity: 1,
          delivered_quantity: 1,
          unitPrice: product.selling_price,
          priceTier: 'retail',
          discount: 0,
          lineTotal: Math.round(product.selling_price * 100) / 100,
        },
      ];
    });
    return true;
  };

  // Update total purchased quantity
  const updateQuantity = (productId: number, qty: number) => {
    if (!Number.isFinite(qty)) return;
    qty = Math.round(qty * 1000) / 1000;
    if (qty <= 0) {
      removeFromCart(productId);
      return;
    }

    setCart((prev) =>
      prev.map((item) => {
        if (item.product.id === productId) {
          const wasFullyDelivered = (item.delivered_quantity ?? item.quantity) >= item.quantity;
          const newDelivered = wasFullyDelivered ? qty : Math.min(qty, item.delivered_quantity ?? qty);
          return {
            ...item,
            quantity: qty,
            delivered_quantity: newDelivered,
            lineTotal: Math.max(0, Math.round((qty * item.unitPrice - item.discount) * 100) / 100),
          };
        }
        return item;
      })
    );
  };

  // Update delivered / picked up quantity
  const updateDeliveredQuantity = (productId: number, deliveredQty: number) => {
    if (!Number.isFinite(deliveredQty)) return;
    deliveredQty = Math.round(deliveredQty * 1000) / 1000;
    setCart((prev) =>
      prev.map((item) => {
        if (item.product.id === productId) {
          const clamped = Math.max(0, Math.min(item.quantity, deliveredQty));
          return {
            ...item,
            delivered_quantity: clamped,
          };
        }
        return item;
      })
    );
  };

  // Toggle Price Tier (Retail vs Wholesale)
  const togglePriceTier = (productId: number) => {
    // Wholesale pricing is ADMIN-only; cashiers bill at retail.
    if (!isAdmin) return;
    setCart((prev) =>
      prev.map((item) => {
        if (item.product.id === productId) {
          const nextTier = item.priceTier === 'retail' ? 'wholesale' : 'retail';
          const nextPrice =
            nextTier === 'wholesale' && item.product.wholesale_price > 0
              ? item.product.wholesale_price
              : item.product.selling_price;
          return {
            ...item,
            priceTier: nextTier,
            editedUnitPrice: null,
            originalUnitPrice: null,
            unitPrice: nextPrice,
            lineTotal: Math.max(0, Math.round((item.quantity * nextPrice - item.discount) * 100) / 100),
          };
        }
        return item;
      })
    );
  };

  // Remove from cart
  const removeFromCart = (productId: number) => {
    setCart((prev) => prev.filter((item) => item.product.id !== productId));
    if (editingPriceId === productId) {
      setEditingPriceId(null);
      setPriceEditError(null);
    }
  };

  // Cart price edit (Abbas, 2026-12-31): change this bill's line
  // price only; catalog price untouched. ADMIN any non-negative
  // price; cashier only at/above the floor below (udhaar rate),
  // reducing stays on the discount path. Server enforces too.
  // S-07: cashier floor is max(catalog retail, batch-quoted price
  // for this line). The batch quote is the line's original price
  // (unitPrice before any edit, refreshed by quote-price).
  const cashierPriceFloor = (item: CartItem) =>
    Math.max(item.product.selling_price, item.originalUnitPrice ?? item.unitPrice);
  const startPriceEdit = (item: CartItem) => {
    setEditingPriceId(item.product.id);
    setPriceEditInput(String(item.unitPrice));
    setPriceEditError(null);
  };
  const savePriceEdit = (item: CartItem) => {
    const value = Number(priceEditInput);
    if (priceEditInput.trim() === '' || !Number.isFinite(value)) {
      setPriceEditError('Price number mein likhein. (Enter a numeric price.)');
      return;
    }
    const price = Math.round(value * 100) / 100;
    if (price < 0) {
      setPriceEditError('Price negative nahi ho sakti. (Price cannot be negative.)');
      return;
    }
    if (!isAdmin && price < cashierPriceFloor(item) - 0.005) {
      setPriceEditError(
        `Cashier price Rs. ${cashierPriceFloor(item).toLocaleString()} se kam nahi kar sakta (retail Rs. ${item.product.selling_price.toLocaleString()}, batch price Rs. ${(item.originalUnitPrice ?? item.unitPrice).toLocaleString()}); sirf zyada kar sakta hai.`
      );
      return;
    }
    setCart((prev) =>
      prev.map((it) => {
        if (it.product.id !== item.product.id) return it;
        const original = it.originalUnitPrice ?? it.unitPrice;
        const isEdited = Math.abs(price - original) > 0.005;
        return {
          ...it,
          unitPrice: price,
          editedUnitPrice: isEdited ? price : null,
          originalUnitPrice: isEdited ? original : null,
          lineTotal: Math.max(0, Math.round((it.quantity * price - it.discount) * 100) / 100),
        };
      })
    );
    setEditingPriceId(null);
    setPriceEditError(null);
  };
  const resetPriceEdit = (item: CartItem) => {
    setCart((prev) =>
      prev.map((it) => {
        if (it.product.id !== item.product.id) return it;
        const original = it.originalUnitPrice ?? it.product.selling_price;
        return {
          ...it,
          unitPrice: original,
          editedUnitPrice: null,
          originalUnitPrice: null,
          lineTotal: Math.max(0, Math.round((it.quantity * original - it.discount) * 100) / 100),
        };
      })
    );
    setEditingPriceId(null);
    setPriceEditError(null);
  };
  // Small edit button + inline editor, shared by desktop/mobile cart.
  const renderPriceEdit = (item: CartItem) => {
    const isEdited = item.editedUnitPrice !== null && item.editedUnitPrice !== undefined;
    if (editingPriceId !== item.product.id) {
      return (
        <span className="inline-flex items-center gap-1.5 flex-wrap">
          <button
            type="button"
            onClick={() => startPriceEdit(item)}
            className="inline-flex items-center gap-1 px-1.5 py-0.5 rounded text-[11px] font-bold bg-amber-50 text-amber-800 border border-amber-300 hover:bg-amber-100"
            title="Edit price for this bill only"
          >
            <Pencil className="w-3 h-3" /> Edit price
          </button>
          {isEdited && (
            <>
              <span className="px-1.5 py-0.5 rounded text-[11px] font-black bg-amber-700 text-white">Edited</span>
              <span className="text-[11px] text-stone-400 line-through">
                Rs. {(item.originalUnitPrice ?? item.product.selling_price).toLocaleString()}
              </span>
              <button
                type="button"
                onClick={() => resetPriceEdit(item)}
                className="text-[11px] font-bold text-amber-700 hover:text-amber-900 underline"
                title="Restore original price"
              >
                Reset
              </button>
            </>
          )}
        </span>
      );
    }
    return (
      <span className="inline-flex flex-col gap-1">
        <span className="inline-flex items-center gap-1">
          <span className="text-[11px] font-bold text-stone-500">Rs.</span>
          <input
            type="number"
            min="0"
            step="any"
            autoFocus
            value={priceEditInput}
            onChange={(e) => { setPriceEditInput(e.target.value); setPriceEditError(null); }}
            onKeyDown={(e) => {
              if (e.key === 'Enter') savePriceEdit(item);
              if (e.key === 'Escape') { setEditingPriceId(null); setPriceEditError(null); }
            }}
            aria-label={`Edited price for ${item.product.name}`}
            className={`w-24 px-2 py-1 text-xs font-black bg-white border rounded focus:ring-1 focus:ring-amber-500 ${priceEditError ? 'border-rose-400 bg-rose-50' : 'border-stone-300'}`}
          />
          <button
            type="button"
            onClick={() => savePriceEdit(item)}
            className="px-2 py-1 rounded text-[11px] font-black bg-stone-900 text-white hover:bg-stone-800"
          >
            Save
          </button>
          <button
            type="button"
            onClick={() => { setEditingPriceId(null); setPriceEditError(null); }}
            className="px-2 py-1 rounded text-[11px] font-bold bg-stone-100 text-stone-600 border border-stone-200 hover:bg-stone-200"
          >
            Cancel
          </button>
        </span>
        {!isAdmin && (
          <span className="text-[11px] text-stone-400">
            Cashier sirf Rs. {cashierPriceFloor(item).toLocaleString()} ya zyada kar sakta hai (retail/batch price jo zyada ho).
          </span>
        )}
        {priceEditError && (
          <span className="text-[11px] font-bold text-rose-700" role="alert">{priceEditError}</span>
        )}
      </span>
    );
  };

  // Cart Calculations
  const cartSubtotal = useMemo(() => {
    return Math.round(cart.reduce((sum, item) => sum + item.lineTotal, 0) * 100) / 100;
  }, [cart]);

  // Loading fee is ADMIN-only (audit item 8): a cashier cannot set it,
  // and the effective fee is forced to 0 for cashiers everywhere
  // (screen total, payload, receipt fallback, estimate) so the total
  // on screen always matches what the server stores/prints.
  const effectiveLoadingFee = isAdmin ? Math.max(0, Number(loadingFee) || 0) : 0;

  const grandTotal = useMemo(() => {
    return Math.max(0, Math.round((cartSubtotal - (Number(orderDiscount) || 0) + effectiveLoadingFee) * 100) / 100);
  }, [cartSubtotal, orderDiscount, effectiveLoadingFee]);

  // Cashier discount cap: 5% of subtotal (ADMIN uncapped). Shown as a
  // hint under the discount input and enforced before checkout /
  // estimate so the cashier is not surprised by a server rejection.
  const cashierDiscountCap = cashierDiscountCapRs(cartSubtotal);
  const discountOverCashierCap =
    !isAdmin && (Number(orderDiscount) || 0) > cashierDiscountCap + 0.005;
  const cashierCapError = `Cashier discount limit is ${CASHIER_DISCOUNT_CAP_PERCENT}% (max Rs. ${cashierDiscountCap.toLocaleString()} on this bill). Ask an ADMIN for a larger discount.`;
  // Discount/paid guards shared by checkout and estimate: a discount
  // larger than the goods subtotal (or negative) would silently make
  // the bill free/negative; the server cap is the backstop, not the UX.
  const discountValidationError = (): string | null => {
    const discount = Number(orderDiscount);
    if (!Number.isFinite(discount) || discount < 0) return 'Discount must be a valid amount of Rs. 0 or more.';
    const fee = Number(loadingFee);
    if (!Number.isFinite(fee) || fee < 0) return 'Loading / unloading fee must be a valid amount of Rs. 0 or more.';
    if (discount > cartSubtotal + 0.005)
      return `Discount (Rs. ${discount.toLocaleString()}) cannot exceed the goods subtotal (Rs. ${cartSubtotal.toLocaleString()}).`;
    if (cart.some((item) => !(item.quantity > 0) || !(item.unitPrice >= 0) || item.discount < 0))
      return 'A cart line has an invalid quantity, price or line discount. Please fix the cart.';
    if (!isAdmin && cart.some((item) => item.editedUnitPrice != null && item.editedUnitPrice < cashierPriceFloor(item) - 0.005))
      return 'Cashier edited price retail/batch price (jo zyada ho) se kam nahi kar sakta; sirf zyada kar sakta hai.';
    return null;
  };

  // Merge duplicate product+tier lines (audit item 3) before sending:
  // addToCart already merges on add, this is the safety net so the
  // payload can never carry two lines for the same product+tier
  // (which could oversell stock line-by-line on the server).
  const mergedCartLines = () => {
    const byKey = new Map<string, CartItem>();
    for (const item of cart) {
      const key = `${item.product.id}:${item.priceTier}`;
      const delivered = Math.max(0, Math.min(item.quantity, item.delivered_quantity ?? item.quantity));
      const existing = byKey.get(key);
      if (!existing) {
        byKey.set(key, { ...item, delivered_quantity: delivered });
      } else {
        const quantity = existing.quantity + item.quantity;
        byKey.set(key, {
          ...existing,
          quantity,
          delivered_quantity: Math.min(quantity, (existing.delivered_quantity ?? 0) + delivered),
          discount: Math.round(((existing.discount || 0) + (item.discount || 0)) * 100) / 100,
          lineTotal: Math.round((existing.lineTotal + item.lineTotal) * 100) / 100,
        });
      }
    }
    return Array.from(byKey.values());
  };

  // Aggregate stock check across all lines of a product (audit item 3).
  // Computed on every cart change so the cart line itself can warn
  // inline as soon as quantity passes stock, long before checkout
  // (checkout still blocks with the same figures via aggregateStockError).
  const overStockByProduct = useMemo(() => {
    const map = new Map<number, { name: string; qty: number; stock: number; unit: string }>();
    if (allowNegativeStock) return map;
    const qtyByProduct = new Map<number, { name: string; qty: number; stock: number; unit: string }>();
    for (const item of cart) {
      const cur = qtyByProduct.get(item.product.id) || {
        name: item.product.name, qty: 0, stock: Number(item.product.current_stock || 0), unit: item.product.unit,
      };
      cur.qty = Math.round((cur.qty + item.quantity) * 1000) / 1000;
      qtyByProduct.set(item.product.id, cur);
    }
    for (const [productId, entry] of qtyByProduct) {
      if (entry.qty > entry.stock) map.set(productId, entry);
    }
    return map;
  }, [cart, allowNegativeStock]);

  const aggregateStockError = (): string | null => {
    for (const entry of overStockByProduct.values()) {
      return `Insufficient stock for '${entry.name}': cart has ${entry.qty}, available ${Math.max(0, entry.stock)} ${entry.unit}.`;
    }
    return null;
  };

  // Inline per-line warning shown in both desktop and mobile carts.
  const renderOverStockWarning = (item: CartItem) => {
    const over = overStockByProduct.get(item.product.id);
    if (!over) return null;
    return (
      <div className="flex items-start space-x-1.5 px-2 py-1.5 rounded-lg bg-rose-50 border border-rose-300 text-rose-800 text-[11px] font-bold" role="alert">
        <AlertCircle className="w-3.5 h-3.5 shrink-0 mt-px" />
        <span>
          More than available stock: cart has {over.qty} {over.unit}, only {Math.max(0, over.stock)} {over.unit} available — reduce the quantity or checkout will fail.
        </span>
      </div>
    );
  };

  // Delivery Units Summary for Cart
  const cartDeliveryTotals = useMemo(() => {
    let purchased = 0;
    let delivered = 0;
    for (const item of cart) {
      purchased += item.quantity;
      delivered += (item.delivered_quantity !== undefined ? item.delivered_quantity : item.quantity);
    }
    const remaining = Math.max(0, purchased - delivered);
    return { purchased, delivered, remaining };
  }, [cart]);

  // Stage G: expected batch-wise price. The server prices each line
  // from the FIFO batches that will be consumed (each batch at its own
  // selling price), so the cart unit price is refreshed from the quote
  // endpoint whenever quantity/tier changes. Checkout sends the same
  // price_tier and the server recomputes the exact total.
  const cartQuoteSignature = cart
    .map((item) => `${item.product.id}:${item.quantity}:${item.priceTier}`)
    .join('|');
  useEffect(() => {
    if (cart.length === 0) {
      setQuotePriceError(null);
      setIsQuotePricePending(false);
      return;
    }
    let cancelled = false;
    setIsQuotePricePending(true);
    const timer = setTimeout(async () => {
      try {
        const res = await apiRequest<{
          items: { product_id: number; unit_price: number; line_revenue: number }[];
        }>('/api/sales/quote-price', {
          method: 'POST',
          body: JSON.stringify({
            items: cart.map((item) => ({
              product_id: item.product.id,
              quantity: item.quantity,
              price_tier: item.priceTier,
            })),
          }),
        });
        if (cancelled) return;
        if (!res.success || !res.data?.items) {
          // Prices on screen may now be stale — say so, never silently
          // bill at the old price (audit item 19).
          setQuotePriceError(
            res.message ||
              'Latest batch prices could not be loaded. Shown prices may be old — checkout is paused until prices refresh.'
          );
          setIsQuotePricePending(false);
          return;
        }
        const quoted = new Map(res.data.items.map((q) => [q.product_id, q]));
        const missingQuote = cart.some((item) => !quoted.has(item.product.id));
        if (missingQuote) {
          setQuotePriceError(
            'Latest price for one or more cart items could not be loaded. Checkout is paused until prices refresh.'
          );
          setIsQuotePricePending(false);
          return;
        }
        setQuotePriceError(null);
        setIsQuotePricePending(false);
        setCart((prev) =>
          prev.map((item) => {
            const q = quoted.get(item.product.id);
            // Edited lines keep the edited price; quote refresh
            // must never silently overwrite it.
            if (item.editedUnitPrice != null) return item;
            if (!q || Math.abs(q.unit_price - item.unitPrice) <= 0.01) return item;
            return {
              ...item,
              unitPrice: q.unit_price,
              lineTotal: Math.max(
                0,
                Math.round((q.line_revenue - item.discount) * 100) / 100
              ),
            };
          })
        );
      } catch {
        if (!cancelled) {
          setQuotePriceError(
            'Latest batch prices could not be loaded. Shown prices may be old — checkout is paused until prices refresh.'
          );
          setIsQuotePricePending(false);
        }
      }
    }, 300);
    return () => {
      cancelled = true;
      clearTimeout(timer);
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [cartQuoteSignature, quoteRetryNonce]);

  // Auto-fill tendered amount from the grand total ONLY until the
  // cashier edits it by hand (audit item 18); after that, adding or
  // removing items must not overwrite the amount the customer handed over.
  useEffect(() => {
    if (paidAmountTouched) return;
    if (paymentMethod === 'Cash' || paymentMethod === 'Card' || paymentMethod === 'Bank Transfer') {
      setPaidAmount(grandTotal > 0 ? grandTotal.toString() : '');
    } else if (paymentMethod === 'Credit') {
      setPaidAmount('0');
    }
  }, [grandTotal, paymentMethod, paidAmountTouched]);

  const handlePaidAmountChange = (value: string) => {
    setPaidAmountTouched(true);
    setPaidAmount(value);
  };

  // Discount / loading-fee inputs keep numeric state, but an invalid
  // entry is reported and never committed (no NaN/Infinity totals).
  const handleMoneyInput = (
    raw: string,
    label: string,
    commit: (n: number) => void
  ) => {
    if (raw.trim() === '') { setCheckoutInputError(''); commit(0); return; }
    const n = Number(raw);
    if (!Number.isFinite(n) || n < 0) {
      setCheckoutInputError(`${label} must be a valid amount of Rs. 0 or more.`);
      return;
    }
    setCheckoutInputError('');
    commit(Math.round(n * 100) / 100);
  };

  // Explicit payment-method change re-arms auto-fill for the new method
  // (e.g. Khata/Credit goes back to 0, Cash to the grand total).
  const handlePaymentMethodChange = (method: 'Cash' | 'Credit' | 'Bank Transfer' | 'Card') => {
    setPaidAmountTouched(false);
    setPaymentMethod(method);
  };

  const clearCartAndPayment = () => {
    setCart([]);
    setPaidAmount('');
    setPaidAmountTouched(false);
    setQuotePriceError(null);
  };

  // Visible stale-price warning (desktop cart, mobile banner + drawer).
  const renderQuotePriceWarning = () =>
    quotePriceError ? (
      <div className="p-3 bg-amber-50 border-b border-amber-300 text-amber-900 text-xs flex items-center space-x-2 shrink-0">
        <AlertCircle className="w-4 h-4 shrink-0 text-amber-700" />
        <span className="flex-1 font-semibold">{quotePriceError}</span>
        <button
          type="button"
          onClick={() => setQuoteRetryNonce((n) => n + 1)}
          className="shrink-0 px-2.5 py-1 bg-amber-700 hover:bg-amber-800 text-white rounded-lg text-[11px] font-bold"
        >
          Retry Prices
        </button>
      </div>
    ) : isQuotePricePending && cart.length > 0 ? (
      <div className="p-2 bg-stone-50 border-b border-stone-200 text-stone-500 text-[11px] font-semibold shrink-0">
        Updating latest batch prices…
      </div>
    ) : null;

  // paidAmount input is the cash tendered by the customer. The bill is
  // paid only up to the grand total; the rest is change returned and
  // never enters the drawer count.
  const paidAmountInvalid =
    paidAmount.trim() !== '' && (!Number.isFinite(Number(paidAmount)) || Number(paidAmount) < 0);
  const numPaid = paidAmountInvalid ? 0 : Number(paidAmount) || 0;
  const paidForBill = Math.min(numPaid, grandTotal);
  const changeToReturn = paymentMethod === 'Cash' ? Math.max(0, Math.round((numPaid - grandTotal) * 100) / 100) : 0;
  const remainingDue = Math.max(0, Math.round((grandTotal - paidForBill) * 100) / 100);
  // Prices are tax-included; this is only the included portion breakdown.
  const includedTax = settings.tax_rate > 0
    ? Math.round((grandTotal * settings.tax_rate / (100 + settings.tax_rate)) * 100) / 100
    : 0;
  // Credit projection follows the mobile-matched customer only; a new
  // number starts a fresh khata with no limit and no balance.
  const creditLimit = matchedCustomer ? Number(matchedCustomer.credit_limit || 0) : 0;
  const projectedBalance = matchedCustomer
    ? Math.round((Number(matchedCustomer.outstanding_balance || 0) + remainingDue) * 100) / 100
    : remainingDue;
  const creditLimitExceeded = creditLimit > 0 && remainingDue > 0 && projectedBalance > creditLimit;

  // Filtered Contractors for the Contractor & Khata section
  const filteredCustomers = useMemo(() => {
    if (!contractorSearchQuery.trim()) return customers;
    const q = contractorSearchQuery.toLowerCase();
    return customers.filter(
      (c) =>
        c.name.toLowerCase().includes(q) ||
        (c.phone && c.phone.toLowerCase().includes(q)) ||
        (c.email && c.email.toLowerCase().includes(q)) ||
        (c.address && c.address.toLowerCase().includes(q))
    );
  }, [customers, contractorSearchQuery]);

  // Quick New Customer Submit
  const handleCreateCustomer = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!newCustomerForm.name.trim()) {
      setAddCustomerError('Customer / Contractor name is required.');
      document.getElementById('new-customer-name')?.focus();
      return;
    }
    const canonical = normalizePkMobile(newCustomerForm.phone);
    if (!canonical) {
      setAddCustomerError('A valid mobile number is required, e.g. 03001234567.');
      document.getElementById('new-customer-phone')?.focus();
      return;
    }
    setAddCustomerError(null);

    try {
      const res = await apiRequest<Customer>('/api/customers', {
        method: 'POST',
        body: JSON.stringify({
          name: newCustomerForm.name.trim(),
          phone: canonical,
          address: newCustomerForm.address.trim(),
          // Credit limit is ADMIN-only: cashiers do not send the field at all.
          ...(isAdmin ? { credit_limit: Number(newCustomerForm.credit_limit) || 0 } : {}),
        }),
      });

      if (res.success && res.data) {
        setCustomers((prev) => [res.data!, ...prev]);
        setSelectedCustomerId(res.data.id);
        setCustomerMobile(canonical);
        setCustomerNameInput(newCustomerForm.name.trim());
        setCustomerNameForMobile(canonical);
        setShowAddCustomerModal(false);
        setNewCustomerForm({ name: '', phone: '', address: '', credit_limit: '' });
      } else {
        setAddCustomerError(res.message || 'Failed to create customer');
      }
    } catch (err: any) {
      setAddCustomerError(err.message || 'Failed to create customer');
    }
  };

  // Complete Sale Checkout
  const handleCheckout = async () => {
    if (checkoutInFlightRef.current) return; // double-click guard
    setErrorMsg(null);

    if (cart.length === 0) {
      setErrorMsg('Cart is empty. Please select products.');
      return;
    }

    if (quotePriceError || isQuotePricePending) {
      setErrorMsg(
        quotePriceError ||
          'Latest batch prices are still loading. Please wait a moment, then confirm payment.'
      );
      return;
    }

    if (!canonicalMobile) {
      setErrorMsg('Customer mobile number is required (e.g. 03001234567). The bill is recorded on the customer account.');
      const mobileInput = document.getElementById(
        isMobileCartOpen ? 'customer-mobile-mobile' : 'customer-mobile-desktop'
      );
      mobileInput?.scrollIntoView({ behavior: 'smooth', block: 'center' });
      mobileInput?.focus({ preventScroll: true });
      return;
    }

    if (isNewMobileCustomer && !effectiveNewCustomerName) {
      setErrorMsg('New number: customer name is required to create the account.');
      const nameInput = document.getElementById(
        isMobileCartOpen ? 'customer-name-mobile' : 'customer-name-desktop'
      );
      nameInput?.scrollIntoView({ behavior: 'smooth', block: 'center' });
      nameInput?.focus({ preventScroll: true });
      return;
    }

    const discountError = discountValidationError();
    if (discountError) {
      setErrorMsg(discountError);
      return;
    }
    if (paidAmountInvalid) {
      setErrorMsg('Cash received must be a valid amount of Rs. 0 or more. Please correct it and try again.');
      return;
    }
    if (checkoutInputError) {
      setErrorMsg(checkoutInputError);
      return;
    }
    if (discountOverCashierCap) {
      setErrorMsg(cashierCapError);
      return;
    }

    if (paymentMethod === 'Cash' && paidForBill > 0 && !activeShift) {
      setErrorMsg('Open your cash drawer shift before taking a cash sale.');
      setShowCashDrawerModal(true);
      return;
    }

    const stockError = aggregateStockError();
    if (stockError) {
      setErrorMsg(stockError);
      return;
    }

    // Credit limit is enforced by the backend after advance consumption
    // (the frontend projection cannot see advance), so checkout is not
    // hard-blocked here; the warning + ADMIN override reason above are
    // sent and the backend 422/403 message is shown if it still exceeds.

    checkoutInFlightRef.current = true;
    setIsSubmitting(true);
    try {
      const activeBranchId = user?.branch_id || currentBranch?.id || 1;
      const lines = mergedCartLines();
      // Partial delivery (audit item 11): send each line's actual
      // picked quantity and its remaining balance; never force
      // picked = purchased. delivery_status summarises the bill:
      // DELIVERED (nothing pending), PENDING_DELIVERY (nothing picked
      // yet) or PARTIAL_DELIVERY (some picked, some remaining).
      const totalPicked = lines.reduce((sum, item) => sum + (item.delivered_quantity ?? item.quantity), 0);
      const totalRemaining = lines.reduce(
        (sum, item) => sum + Math.max(0, item.quantity - (item.delivered_quantity ?? item.quantity)), 0);
      const deliveryStatus =
        totalRemaining <= 0 ? 'DELIVERED' : totalPicked <= 0 ? 'PENDING_DELIVERY' : 'PARTIAL_DELIVERY';
      const payload = {
        branch_id: activeBranchId,
        customer_id: matchedCustomer?.id,
        customer_phone: canonicalMobile,
        customer_name: matchedCustomer ? matchedCustomer.name : effectiveNewCustomerName,
        shift_id: activeShift?.id,
        delivery_status: deliveryStatus,
        items: lines.map((item) => {
          const deliveredQty = Math.max(0, Math.min(item.quantity, item.delivered_quantity ?? item.quantity));
          return {
            product_id: item.product.id,
            quantity: item.quantity,
            delivered_quantity: deliveredQty,
            remaining_quantity: Math.max(0, item.quantity - deliveredQty),
            unit_price: item.unitPrice,
            edited_unit_price: item.editedUnitPrice ?? undefined,
            price_tier: item.priceTier,
            discount: item.discount,
          };
        }),
        discount_amount: Number(orderDiscount) || 0,
        loading_fee: effectiveLoadingFee,
        paid_amount: paidForBill,
        tendered_amount: paymentMethod === 'Cash' ? numPaid : paidForBill,
        credit_limit_override_reason: creditOverrideReason.trim() || undefined,
        payment_method: paymentMethod,
      };
      const saleIdempotencyKey = idempotencyKeyFor(saleIdempotencyRef, payload);

      // Backend store() returns a flat summary { sale_id, invoice_number,
      // grand_total, paid_amount, due_amount, payment_status, ... }, not a
      // nested invoice/items/settings object.
      const res = await apiRequest<{
        sale_id: number;
        customer_id?: number;
        customer_name?: string;
        customer_phone?: string;
        customer_created?: boolean;
        branch_id?: number;
        branch_name?: string | null;
        branch_address?: string | null;
        branch_phone?: string | null;
        invoice_number: string;
        grand_total: number;
        paid_amount: number;
        tendered_amount?: number;
        change_amount?: number;
        advance_applied?: number;
        tax_amount?: number;
        due_amount: number;
        payment_status: Sale['payment_status'];
      }>('/api/sales', {
        method: 'POST',
        headers: { 'Idempotency-Key': saleIdempotencyKey },
        body: JSON.stringify({ ...payload, idempotency_key: saleIdempotencyKey }),
      });

      if (res.success && res.data) {
        // Load the full invoice (items, customer, branch) for the receipt.
        let fullSale: Sale | null = null;
        const lookupRes = await apiRequest<Sale>(
          `/api/sales/lookup/${encodeURIComponent(res.data.invoice_number)}`
        );
        if (lookupRes.success && lookupRes.data) {
          fullSale = {
            ...lookupRes.data,
            id: Number(lookupRes.data.id),
            subtotal: Number(lookupRes.data.subtotal || 0),
            tax_amount: Number(lookupRes.data.tax_amount || 0),
            discount_amount: Number(lookupRes.data.discount_amount || 0),
            grand_total: Number(lookupRes.data.grand_total || 0),
            net_total:
              lookupRes.data.net_total === undefined ? undefined : Number(lookupRes.data.net_total),
            paid_amount: Number(lookupRes.data.paid_amount || 0),
            tendered_amount: Number(lookupRes.data.tendered_amount ?? res.data.tendered_amount ?? 0),
            change_amount: Number(lookupRes.data.change_amount ?? res.data.change_amount ?? 0),
            advance_applied: Number(res.data.advance_applied || 0),
            due_amount: Number(lookupRes.data.due_amount || 0),
            returned_amount: Number(lookupRes.data.returned_amount || 0),
            cashier_name: lookupRes.data.cashier_name || user?.name || '',
          };
        } else {
          // Receipt fallback from the flat summary + cart if lookup fails.
          fullSale = {
            id: res.data.sale_id,
            invoice_number: res.data.invoice_number,
            customer_id: res.data.customer_id || matchedCustomer?.id || 0,
            customer_name: res.data.customer_name || matchedCustomer?.name || effectiveNewCustomerName,
            customer_phone: res.data.customer_phone || canonicalMobile || undefined,
            sale_date: new Date().toISOString(),
            subtotal: Math.max(
              0,
              Number(res.data.grand_total || 0) +
                (Number(orderDiscount) || 0) -
                effectiveLoadingFee
            ),
            tax_amount: Number(res.data.tax_amount || 0),
            discount_amount: Number(orderDiscount) || 0,
            loading_fee: effectiveLoadingFee,
            grand_total: Number(res.data.grand_total || 0),
            paid_amount: Number(res.data.paid_amount || 0),
            tendered_amount: Number(res.data.tendered_amount || 0),
            change_amount: Number(res.data.change_amount || 0),
            advance_applied: Number(res.data.advance_applied || 0),
            due_amount: Number(res.data.due_amount || 0),
            payment_method: paymentMethod,
            payment_status: res.data.payment_status,
            cashier_id: user?.id || 0,
            cashier_name: user?.name || '',
            branch_id: activeBranchId,
            branch_name: res.data.branch_name || currentBranch?.name,
            branch_address: res.data.branch_address || currentBranch?.address || undefined,
            branch_phone: res.data.branch_phone || currentBranch?.phone || undefined,
            items: lines.map((item) => ({
              product_id: item.product.id,
              product_name: item.product.name,
              sku: item.product.sku,
              unit: item.product.unit,
              quantity: item.quantity,
              delivered_quantity: item.delivered_quantity,
              unit_price: item.unitPrice,
              discount: item.discount,
              line_total: item.lineTotal,
            })),
          };
        }

        // Open print modal
        setCompletedSale(fullSale);

        saleIdempotencyRef.current = null; // next bill gets a fresh key
        // Reset cart and customer identity for the next bill
        setCart([]);
        setPaidAmount('');
        setPaidAmountTouched(false);
        setCustomerMobile('');
        setCustomerNameInput('');
        setCustomerNameForMobile(null);
        setCreditOverrideReason('');
        setOrderDiscount(0);
        setLoadingFee(0);
        setIsMobileCartOpen(false);

        // Refresh product stock list & customer balance
        fetchData();
        fetchShiftData();
      } else {
        setErrorMsg(res.message || 'Failed to complete transaction.');
      }
    } catch (err: any) {
      setErrorMsg(err.message || 'Failed to complete transaction.');
    } finally {
      checkoutInFlightRef.current = false;
      setIsSubmitting(false);
    }
  };


  // Estimate (kaccha bill) from the same cart: creates a quotation
  // instead of a sale. No stock deduction, no payment, no shift needed.
  // Customer mobile is optional for an estimate; a matched customer is
  // linked by id, a new name/number is stored on the quotation only
  // (no khata is created until an actual bill is made).
  const handleCreateEstimate = async () => {
    if (estimateInFlightRef.current) return; // double-click guard
    setErrorMsg(null);

    if (cart.length === 0) {
      setErrorMsg('Cart is empty. Please select products.');
      return;
    }

    if (quotePriceError || isQuotePricePending) {
      setErrorMsg(
        quotePriceError ||
          'Latest batch prices are still loading. Please wait a moment, then create the estimate.'
      );
      return;
    }

    const discountError = discountValidationError();
    if (discountError) {
      setErrorMsg(discountError);
      return;
    }
    if (checkoutInputError) {
      setErrorMsg(checkoutInputError);
      return;
    }
    if (discountOverCashierCap) {
      setErrorMsg(cashierCapError);
      return;
    }

    if (customerMobile.trim() !== '' && !canonicalMobile) {
      setErrorMsg('Enter a valid mobile number, e.g. 03001234567, or leave it blank.');
      return;
    }

    estimateInFlightRef.current = true;
    setIsCreatingEstimate(true);
    try {
      const activeBranchId = user?.branch_id || currentBranch?.id || 1;
      const customerName = matchedCustomer
        ? matchedCustomer.name
        : effectiveNewCustomerName || 'Walk-in / Project Estimate';
      const lines = mergedCartLines();
      const payload = {
        branch_id: activeBranchId,
        customer_id: matchedCustomer?.id ?? null,
        customer_name: customerName,
        customer_phone: canonicalMobile || '',
        project_title: 'POS Estimate',
        // Audit item 12: loading fee is its own field, never folded
        // into discount as a negative discount. Lines subtotal -
        // discount + loading_fee = grand total shown on screen.
        subtotal: cartSubtotal,
        discount_amount: Number(orderDiscount) || 0,
        loading_fee: effectiveLoadingFee,
        notes: effectiveLoadingFee > 0 ? `Loading fee Rs. ${effectiveLoadingFee.toLocaleString()} included in total.` : '',
        items: lines.map((item) => ({
          product_id: item.product.id,
          quantity: item.quantity,
          unit_price: item.unitPrice,
          edited_unit_price: item.editedUnitPrice ?? undefined,
          // M-23: server prices tier lines from FIFO batches, so a
          // batch-priced cart estimates at the checkout total.
          price_tier: item.priceTier,
          discount: item.discount,
        })),
      };
      const estimateIdempotencyKey = idempotencyKeyFor(estimateIdempotencyRef, payload);

      const res = await apiRequest<{
        id: number;
        quotation_number: string;
        grand_total: number;
      }>('/api/quotations', {
        method: 'POST',
        headers: { 'Idempotency-Key': estimateIdempotencyKey },
        body: JSON.stringify({ ...payload, idempotency_key: estimateIdempotencyKey }),
      });

      if (res.success && res.data) {
        estimateIdempotencyRef.current = null; // next estimate gets a fresh key
        setEstimateSuccess({
          id: res.data.id,
          quotation_number: res.data.quotation_number,
          grand_total: Number(res.data.grand_total || grandTotal),
          subtotal: cartSubtotal,
          discount_amount: Number(orderDiscount) || 0,
          loading_fee: effectiveLoadingFee,
          customer_name: customerName,
          customer_phone: canonicalMobile || '',
          items: lines.map((item) => ({
            name: item.product.name,
            unit: item.product.unit,
            quantity: item.quantity,
            unit_price: item.unitPrice,
            line_total: item.lineTotal,
          })),
        });
        // Estimate saved: clear cart for the next customer. Stock and
        // khata are untouched; convert later from Quotations page.
        setCart([]);
        setPaidAmount('');
        setPaidAmountTouched(false);
        setCustomerMobile('');
        setCustomerNameInput('');
        setCustomerNameForMobile(null);
        setCreditOverrideReason('');
        setOrderDiscount(0);
        setLoadingFee(0);
        setIsMobileCartOpen(false);
      } else {
        setErrorMsg(res.message || 'Estimate could not be created. Please try again.');
      }
    } catch (err: any) {
      setErrorMsg(err.message || 'Estimate could not be created. Please try again.');
    } finally {
      estimateInFlightRef.current = false;
      setIsCreatingEstimate(false);
    }
  };

  const handlePrintEstimate = () => {
    if (!estimateSuccess) return;
    const rows = estimateSuccess.items
      .map(
        (it, i) =>
          `<tr><td>${i + 1}</td><td>${escapeHtml(it.name)}</td><td>${escapeHtml(it.quantity)} ${escapeHtml(it.unit)}</td><td style="text-align:right">Rs. ${escapeHtml(it.unit_price.toLocaleString())}</td><td style="text-align:right">Rs. ${escapeHtml(it.line_total.toLocaleString())}</td></tr>`
      )
      .join('');
    const totalsRows = [
      `<tr><td colspan="4" style="text-align:right">Subtotal</td><td style="text-align:right">Rs. ${escapeHtml(estimateSuccess.subtotal.toLocaleString())}</td></tr>`,
      estimateSuccess.discount_amount > 0
        ? `<tr><td colspan="4" style="text-align:right">Discount</td><td style="text-align:right">- Rs. ${escapeHtml(estimateSuccess.discount_amount.toLocaleString())}</td></tr>`
        : '',
      estimateSuccess.loading_fee > 0
        ? `<tr><td colspan="4" style="text-align:right">Loading / Unloading Fee</td><td style="text-align:right">Rs. ${escapeHtml(estimateSuccess.loading_fee.toLocaleString())}</td></tr>`
        : '',
    ].join('');
    const win = window.open('', '_blank');
    if (!win) {
      setErrorMsg('Print window was blocked by the browser. Please allow popups for this site, then print the estimate again.');
      return;
    }
    win.document.write(`<!DOCTYPE html><html><head><title>Estimate ${escapeHtml(estimateSuccess.quotation_number)}</title>
      <style>body{font-family:Arial,sans-serif;padding:24px;color:#1c1917}table{width:100%;border-collapse:collapse;margin-top:16px}th,td{border:1px solid #d6d3d1;padding:8px;font-size:13px;text-align:left}th{background:#f5f5f4}</style></head><body>
      <h2>${escapeHtml(settings.store_name || 'Store')}</h2>
      <p><strong>Estimate / Quotation:</strong> ${escapeHtml(estimateSuccess.quotation_number)}<br/>
      <strong>Customer:</strong> ${escapeHtml(estimateSuccess.customer_name)}${estimateSuccess.customer_phone ? ` (${escapeHtml(estimateSuccess.customer_phone)})` : ''}<br/>
      <strong>Date:</strong> ${escapeHtml(new Date().toLocaleDateString('en-PK'))}</p>
      <table><thead><tr><th>#</th><th>Item</th><th>Qty</th><th style="text-align:right">Rate</th><th style="text-align:right">Amount</th></tr></thead>
      <tbody>${rows}${totalsRows}</tbody></table>
      <h3 style="text-align:right">Grand Total: Rs. ${escapeHtml(estimateSuccess.grand_total.toLocaleString())}</h3>
      <p style="font-size:12px;color:#57534e">This is an estimate only, not a bill. Prices and stock will be confirmed at the time of order.</p>
      </body></html>`);
    win.document.close();
    win.focus();
    win.print();
  };

  const getEstimateWhatsAppUrl = () => {
    if (!estimateSuccess) return 'https://wa.me/';
    const itemLines = estimateSuccess.items
      .map(
        (it, i) =>
          `${i + 1}. ${it.name} — ${it.quantity} ${it.unit} x Rs. ${it.unit_price.toLocaleString()} = Rs. ${it.line_total.toLocaleString()}`
      )
      .join('\n');
    const message = [
      `Assalam-o-Alaikum ${estimateSuccess.customer_name}, your estimate ${estimateSuccess.quotation_number} is ready.`,
      '',
      itemLines,
      '',
      `Subtotal: Rs. ${estimateSuccess.subtotal.toLocaleString()}`,
      ...(estimateSuccess.discount_amount > 0
        ? [`Discount: - Rs. ${estimateSuccess.discount_amount.toLocaleString()}`]
        : []),
      ...(estimateSuccess.loading_fee > 0
        ? [`Loading / Unloading Fee: Rs. ${estimateSuccess.loading_fee.toLocaleString()}`]
        : []),
      `Grand Total: Rs. ${estimateSuccess.grand_total.toLocaleString()}`,
      'This is an estimate only, not a bill. Prices and stock will be confirmed at the time of order.',
    ].join('\n');
    const digits = (estimateSuccess.customer_phone || '').replace(/\D/g, '');
    const intlNumber = digits.startsWith('92')
      ? digits
      : digits.startsWith('0')
        ? `92${digits.slice(1)}`
        : digits.startsWith('3')
          ? `92${digits}`
          : '';
    // No customer number: wa.me without a number opens WhatsApp's contact picker.
    return intlNumber
      ? `https://wa.me/${intlNumber}?text=${encodeURIComponent(message)}`
      : `https://wa.me/?text=${encodeURIComponent(message)}`;
  };

  // Mandatory customer mobile identity fields (desktop + mobile cart).
  const renderCustomerMobileFields = (idSuffix: string) => (
    <div className="p-3.5 bg-stone-50 border border-stone-200 border-l-4 border-l-amber-600 rounded-xl space-y-2.5">
      <label htmlFor={`customer-mobile-${idSuffix}`} className="block text-[11px] font-bold uppercase tracking-wide text-stone-700">
        Customer Mobile Number * (required)
      </label>
      <input
        id={`customer-mobile-${idSuffix}`}
        type="tel"
        inputMode="tel"
        autoComplete="tel"
        placeholder="03001234567"
        aria-label="03001234567"
        value={customerMobile}
        onChange={(e) => setCustomerMobile(e.target.value)}
        className="w-full px-3 py-2.5 bg-white border border-stone-300 rounded-lg text-sm font-bold tracking-wide text-stone-900 placeholder-stone-400 focus:outline-none focus:border-amber-600 focus:ring-2 focus:ring-amber-600/20"
      />
      {customerMobile.trim() !== '' && !canonicalMobile && (
        <p className="text-[11px] font-semibold text-rose-700">
          Enter a valid mobile number, e.g. 03001234567.
        </p>
      )}
      {matchedCustomer && (
        <div className="text-[11px] font-semibold text-emerald-800 bg-emerald-50 border border-emerald-200 rounded-lg px-2.5 py-2 space-y-0.5">
          <div>Customer found: <span className="font-black">{matchedCustomer.name}</span> — bill will be added to this customer's account.</div>
          <div>
            Account due: Rs. {Number(matchedCustomer.outstanding_balance || 0).toLocaleString()}
            {Number(matchedCustomer.advance_amount || 0) > 0 &&
              ` • Advance: Rs. ${Number(matchedCustomer.advance_amount).toLocaleString()}`}
          </div>
        </div>
      )}
      {canonicalMobile && !matchedCustomer && customerLookupPending && (
        <p className="text-[11px] font-semibold text-stone-600">Checking this number in the customer record...</p>
      )}
      {isNewMobileCustomer && (
        <div className="space-y-1.5">
          <p className="text-[11px] font-semibold text-amber-900">
            New number — enter the name, a new account will be created at checkout.
          </p>
          <input
            id={`customer-name-${idSuffix}`}
            type="text"
            autoComplete="name"
            placeholder="Customer ka naam *"
            aria-label="Customer ka naam *"
            value={customerNameInput}
            onChange={(e) => {
              setCustomerNameInput(e.target.value);
              setCustomerNameForMobile(canonicalMobile);
            }}
            className="w-full px-3 py-2.5 bg-white border border-stone-300 rounded-lg text-sm font-bold tracking-wide text-stone-900 placeholder-stone-400 focus:outline-none focus:border-amber-600 focus:ring-2 focus:ring-amber-600/20"
          />
        </div>
      )}
    </div>
  );

  return (
    <div className="flex-1 flex flex-col min-h-[100dvh] md:min-h-0 md:h-full overflow-y-auto md:overflow-hidden bg-stone-100 touch-scroll">
      {/* Mobile error banner (desktop shows errorMsg inside the cart column) */}
      {errorMsg && (
        <div className="md:hidden p-3 bg-rose-50 border-b border-rose-200 text-rose-800 text-xs flex items-center space-x-2 shrink-0">
          <AlertCircle className="w-4 h-4 shrink-0 text-rose-600" />
          <span className="flex-1">{errorMsg}</span>
        </div>
      )}
      <div className="md:hidden">{renderQuotePriceWarning()}</div>
      {/* ================= TOP SCANNER & BILL VERIFICATION BAR ================= */}
      <div className="bg-stone-900 text-white px-3 sm:px-4 py-2 sm:py-2.5 flex flex-wrap items-center justify-between gap-2 sm:gap-3 border-b border-stone-800 shrink-0 shadow-md">
        {/* Left: Barcode Gun / Input Field */}
        <div className="flex items-center space-x-2 sm:space-x-3 flex-1 min-w-[240px] sm:min-w-[280px] max-w-2xl">
          <div className="hidden sm:flex items-center space-x-1.5 px-2.5 py-1 bg-amber-500/10 border border-amber-500/30 rounded-lg text-[11px] font-bold text-amber-400 shrink-0">
            <ScanLine className="w-3.5 h-3.5 animate-pulse text-amber-400" />
            <span>Barcode Gun Ready</span>
          </div>

          <form
            onSubmit={(e) => {
              e.preventDefault();
              const code = barcodeScanInput;
              setBarcodeScanInput('');
              if (code.trim()) handleScannedCode(code);
              else handleScanInvoiceBarcode();
            }}
            className="flex-1 flex items-center space-x-1.5"
          >
            <div className="relative flex-1">
              <input
                ref={barcodeInputRef}
                type="text"
                placeholder="Scan product barcode (adds to cart) or receipt barcode / Invoice # (Ctrl+B)..."
                aria-label="Scan product barcode (adds to cart) or receipt barcode / Invoice # (Ctrl+B)"
                value={barcodeScanInput}
                onChange={(e) => setBarcodeScanInput(e.target.value)}
                className="w-full pl-8 pr-3 py-1.5 bg-stone-800/90 border border-stone-700 focus:border-amber-500 focus:ring-1 focus:ring-amber-500 rounded-lg text-xs text-white placeholder-stone-400 font-medium"
              />
              <QrCode className="w-4 h-4 absolute left-2.5 top-1/2 -translate-y-1/2 text-amber-400/80" />
            </div>

            <button
              type="submit"
              disabled={isScanningInvoice}
              className="px-3 py-1.5 bg-amber-700 hover:bg-amber-800 disabled:opacity-50 text-white rounded-lg text-xs font-bold shrink-0 transition-colors shadow-xs flex items-center space-x-1"
            >
              <Search className="w-3.5 h-3.5" />
              <span>{isScanningInvoice ? 'Looking up...' : 'Scan / Verify'}</span>
            </button>
          </form>
          {scanNotice && (
            <span className="text-[11px] font-bold text-emerald-300 bg-emerald-950/80 border border-emerald-700/60 px-2 py-1 rounded-lg shrink-0">
              {scanNotice}
            </span>
          )}
        </div>

        {/* Right: Quick Action Buttons, Branch/Cashier info, & Recent Invoices */}
        <div className="flex flex-wrap items-center gap-2">
          {/* Daily Cash Drawer & Shift Closing (Cash-in-Hand Register) */}
          <button
            type="button"
            onClick={() => setShowCashDrawerModal(true)}
            className={`px-3 py-1.5 rounded-lg text-xs font-bold border flex items-center space-x-2 transition-all shadow-xs shrink-0 ${
              activeShift
                ? 'bg-emerald-950/80 hover:bg-emerald-900 border-emerald-600/50 text-emerald-300'
                : 'bg-amber-950/80 hover:bg-amber-900 border-amber-500 text-amber-300 ring-2 ring-amber-500/30'
            }`}
            title="Manage Cash Drawer, Petty Cash & End-of-Shift Closing"
          >
            <Wallet className={`w-3.5 h-3.5 ${activeShift ? 'text-emerald-400' : 'text-amber-400 animate-pulse'}`} />
            <div className="flex flex-col text-left">
              <span className="text-[11px] uppercase font-bold text-stone-400 leading-tight">
                {activeShift ? 'Cash Register' : 'Shift Closed'}
              </span>
              <span className="font-bold text-white text-xs">
                {activeShift
                  ? `Rs. ${Number(activeShift.expected_closing_cash ?? 0).toLocaleString()}`
                  : 'Open Shift (F4)'}
              </span>
            </div>
          </button>

          {/* Active Branch & Cashier Shift Tag */}
          <div className="flex items-center space-x-2 bg-stone-800/90 py-1 px-2.5 rounded-lg border border-stone-700 text-xs shrink-0">
            <Building2 className="w-3.5 h-3.5 text-amber-400 shrink-0" />
            <div className="flex flex-col text-left">
              <span className="text-[11px] uppercase font-bold text-stone-400 leading-tight">Terminal Branch</span>
              {isAdmin ? (
                <select
                  value={user?.branch_id || currentBranch?.id || 1}
                  onChange={(e) => handleBranchSwitch(Number(e.target.value))}
                  className="bg-stone-800 text-amber-300 font-bold text-xs focus:outline-none cursor-pointer rounded border-none p-0 pr-1 max-w-[140px] truncate"
                >
                  {branches && branches.length > 0 ? (
                    branches.map((b) => (
                      <option key={b.id} value={b.id} className="bg-stone-900 text-white">
                        {b.name} ({b.code})
                      </option>
                    ))
                  ) : (
                    <option value={user?.branch_id || currentBranch?.id || 1}>
                      {currentBranch?.name || user?.branch_name || 'Current Branch'}
                      {currentBranch?.code || user?.branch_code
                        ? ` (${currentBranch?.code || user?.branch_code})`
                        : ''}
                    </option>
                  )}
                </select>
              ) : (
                // Cashiers are fixed to their own branch: no branch switching.
                <span className="text-amber-300 font-bold text-xs max-w-[140px] truncate">
                  {currentBranch?.name || user?.branch_name || 'Your Branch'}
                  {currentBranch?.code || user?.branch_code
                    ? ` (${currentBranch?.code || user?.branch_code})`
                    : ''}
                </span>
              )}
            </div>
            <div className="w-px h-5 bg-stone-700 mx-0.5" />
            <div className="flex flex-col text-left">
              <span className="text-[11px] uppercase font-bold text-stone-400 leading-tight">Cashier Shift</span>
              <span className="font-bold text-white text-xs truncate max-w-[100px]">{user?.name || 'Cashier'}</span>
            </div>
          </div>

          {recentInvoices.length > 0 && (
            <div className="hidden xl:flex items-center space-x-1.5 mr-2">
              <span className="text-[11px] uppercase font-bold text-stone-400">Recent Bills:</span>
              {recentInvoices.slice(0, 3).map((rec) => (
                <button
                  key={rec.id}
                  type="button"
                  onClick={() => handleScanInvoiceBarcode(rec.invoice_number)}
                  className="px-2 py-0.5 bg-stone-800 hover:bg-stone-700 border border-stone-700 rounded text-[11px] font-mono font-medium text-stone-300 hover:text-white flex items-center space-x-1 transition-colors"
                  title={`Quick verify ${rec.invoice_number}`}
                >
                  <span>{rec.invoice_number}</span>
                  <span
                    className={`w-1.5 h-1.5 rounded-full ${
                      rec.payment_status === 'PAID' ? 'bg-emerald-400' : 'bg-rose-400'
                    }`}
                  />
                </button>
              ))}
            </div>
          )}

          <button
            type="button"
            onClick={() => {
              setActiveInvoiceForLookup(null);
              setShowInvoiceLookupModal(true);
            }}
            className="shrink-0 whitespace-nowrap px-3 py-1.5 bg-stone-800 hover:bg-stone-700 text-stone-200 hover:text-white rounded-lg text-xs font-bold border border-stone-700 flex items-center space-x-1.5 transition-colors"
          >
            <RotateCcw className="w-3.5 h-3.5 text-rose-400" />
            <span>{isAdmin ? 'Return Items & Restock' : 'Invoice Lookup'}</span>
          </button>
        </div>
      </div>

      {/* Alert Banner if Cash Register Shift is Closed */}
      {!activeShift && !isLoadingShift && (
        <div className="bg-amber-50 border-b border-amber-300 px-4 py-2 text-xs flex items-center justify-between text-amber-900 shrink-0">
          <div className="flex items-center space-x-2">
            <AlertCircle className="w-4 h-4 text-amber-700 shrink-0" />
            <span>
              <strong>Shift Closed:</strong> Cash drawer is currently closed for this branch. Open register shift to log opening cash float and petty expenses.
            </span>
          </div>
          <button
            type="button"
            onClick={() => setShowCashDrawerModal(true)}
            className="px-3 py-1 bg-amber-700 hover:bg-amber-800 text-white rounded-lg text-xs font-bold shadow-2xs transition-colors"
          >
            Open Shift (F4)
          </button>
        </div>
      )}

      {/* Main POS Interface Columns */}
      <div className="flex-1 flex flex-col md:flex-row min-h-0 overflow-visible md:overflow-hidden">
        {/* ================= LEFT COLUMN: PRODUCT SELECTION ================= */}
        <div className="flex-1 flex flex-col min-w-0 border-r-0 md:border-r border-stone-200 bg-white overflow-visible md:overflow-hidden">
        {/* Top Controls: Search Bar & Refresh */}
        <div className="p-3 md:p-4 border-b border-stone-200 flex items-center space-x-2 md:space-x-3 bg-stone-50/80 sticky top-0 z-10 backdrop-blur-xs">
          <div className="relative flex-1">
            <Search className="w-4 h-4 absolute left-3 top-1/2 -translate-y-1/2 text-stone-400" />
            <input
              type="text"
              placeholder="Search name, SKU, barcode, colour code — scan + Enter adds to cart"
              aria-label="Search name, SKU, barcode, colour code — scan + Enter adds to cart"
              value={searchQuery}
              onChange={(e) => setSearchQuery(e.target.value)}
              onKeyDown={(e) => {
                if (e.key === 'Enter') {
                  e.preventDefault();
                  // Exact barcode/SKU (or invoice code) scans add/verify;
                  // a plain name search just keeps filtering.
                  handleSearchEnter(searchQuery.trim());
                }
              }}
              className="w-full pl-9 pr-4 py-2 bg-white border border-stone-300 rounded-lg text-xs md:text-sm focus:outline-none focus:ring-2 focus:ring-amber-500/20 focus:border-amber-600 transition-all shadow-xs"
            />
          </div>
          <button
            type="button"
            onClick={fetchData}
            title="Refresh Inventory"
            className="p-2 border border-stone-300 rounded-lg text-stone-600 hover:text-stone-900 hover:bg-stone-100 transition-colors shrink-0"
           aria-label="Refresh Inventory">
            <RefreshCw className={`w-4 h-4 ${isLoadingProducts ? 'animate-spin' : ''}`} />
          </button>
        </div>

        {/* Category Pills Slider */}
        <div className="px-3 md:px-4 py-2 md:py-2.5 border-b border-stone-200 overflow-x-auto flex space-x-2 bg-stone-50/40 no-scrollbar touch-pan-x">
          <button
            type="button"
            onClick={() => setSelectedCategory('ALL')}
            className={`shrink-0 px-3 py-1.5 rounded-full text-xs font-semibold whitespace-nowrap transition-colors ${
              selectedCategory === 'ALL'
                ? 'bg-amber-700 text-white shadow-xs'
                : 'bg-white border border-stone-200 text-stone-700 hover:bg-stone-100'
            }`}
          >
            All Items ({allItemsTotal ?? products.length})
          </button>
          {categories.map((cat) => (
            <button
              key={cat.id}
              type="button"
              onClick={() => setSelectedCategory(cat.id)}
              className={`shrink-0 px-3 py-1.5 rounded-full text-xs font-semibold whitespace-nowrap transition-colors ${
                selectedCategory === cat.id
                  ? 'bg-amber-700 text-white shadow-xs'
                  : 'bg-white border border-stone-200 text-stone-700 hover:bg-stone-100'
              }`}
            >
              {cat.name}
            </button>
          ))}
        </div>

        {/* Products Grid */}
        <div className="p-3 md:p-4 md:flex-1 md:overflow-y-auto overflow-visible pb-28 md:pb-4 touch-scroll">
          {isLoadingProducts && filteredProducts.length === 0 ? (
            <div className="flex flex-col items-center justify-center h-64 text-stone-400 space-y-2">
              <RefreshCw className="w-6 h-6 animate-spin text-amber-600" />
              <p className="text-xs">Loading store catalog...</p>
            </div>
          ) : filteredProducts.length === 0 ? (
            <div className="flex flex-col items-center justify-center h-64 text-stone-400 space-y-2">
              <Package className="w-10 h-10 text-stone-300" />
              <p className="text-sm font-medium text-stone-600">No matching products found</p>
              <p className="text-xs text-stone-400">
                {searchQuery.trim()
                  ? `Nothing matches "${searchQuery.trim()}" in the whole catalog. Try another name, SKU or barcode.`
                  : 'Try changing the category or search keywords'}
              </p>
            </div>
          ) : (
            <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 gap-3">
              {productCards.map((card) => {
                if (card.type === 'group' && card.group.variants.length > 1) {
                  const group = card.group;
                  const totalStock = group.variants.reduce((sum, v) => sum + (Number(v.current_stock) || 0), 0);
                  const prices = group.variants.map((v) => Number(v.selling_price) || 0).filter((n) => n > 0);
                  const minPrice = prices.length ? Math.min(...prices) : 0;
                  const colorCount = new Set(group.variants.map((v) => `${(v.color_name || '').toLowerCase()}|${String(v.color_code || '').toLowerCase()}`)).size;
                  const packingCount = new Set(group.variants.map((v) => (v.packing || '').toLowerCase()).filter(Boolean)).size;
                  const inCartQty = cart.filter((i) => group.variants.some((v) => v.id === i.product.id)).reduce((sum, i) => sum + i.quantity, 0);
                  const blocked = totalStock <= 0 && !allowNegativeStock;
                  return (
                    <button
                      key={`group-${group.key}`}
                      type="button"
                      disabled={blocked}
                      title={blocked ? 'All variants out of stock' : 'Choose colour and packing'}
                      onClick={() => setVariantPickerGroup(group)}
                      className={`relative p-3 rounded-xl border text-left flex flex-col justify-between transition-all duration-150 min-w-0 ${
                        blocked
                          ? 'bg-stone-100 border-stone-200 opacity-60 cursor-not-allowed'
                          : inCartQty > 0
                          ? 'bg-amber-50/50 border-amber-400 shadow-sm ring-1 ring-amber-400'
                          : 'bg-white border-stone-200 hover:border-amber-400 hover:shadow-xs active:scale-[0.99]'
                      }`}
                    >
                      <div className="flex items-center justify-between w-full mb-1.5 gap-2">
                        <span className="text-[11px] font-semibold text-amber-800 uppercase tracking-wider">
                          {colorCount > 1 ? `${colorCount} colours` : packingCount > 0 ? `${packingCount} packings` : `${group.variants.length} variants`}
                        </span>
                        {inCartQty > 0 && (
                          <span className="inline-flex items-center px-1.5 py-0.2 bg-amber-700 text-white rounded text-[11px] font-black shrink-0">
                            {inCartQty} in cart
                          </span>
                        )}
                      </div>
                      <div className="mb-2 min-w-0">
                        <h4 className="text-xs font-bold text-stone-900 leading-snug line-clamp-2 break-words">{group.title}</h4>
                        <p className="text-[11px] text-stone-500 font-medium truncate mt-0.5">
                          {group.brand ? `${group.brand} | ` : ''}Tap to choose colour & packing
                        </p>
                      </div>
                      <div className="pt-2 border-t border-stone-100 flex items-end justify-between w-full gap-2">
                        <div className="text-xs font-black text-stone-900">
                          {minPrice > 0 ? `From Rs. ${minPrice.toLocaleString()}` : '—'}
                        </div>
                        <span className={`inline-block px-1.5 py-0.5 rounded text-[11px] font-bold shrink-0 ${totalStock <= 0 ? 'bg-rose-100 text-rose-800' : 'bg-emerald-50 text-emerald-700'}`}>
                          {totalStock <= 0 ? '0 Left' : `${totalStock} in stock`}
                        </span>
                      </div>
                    </button>
                  );
                }
                const product = card.type === 'group' ? card.group.variants[0] : card.product;
                const inCart = cart.find((i) => i.product.id === product.id);
                const isOutOfStock = product.current_stock <= 0;
                const blockedOutOfStock = isOutOfStock && !allowNegativeStock;
                const isLowStock = !isOutOfStock && product.current_stock <= product.minimum_stock;

                return (
                  <button
                    key={product.id}
                    type="button"
                    disabled={blockedOutOfStock}
                    title={blockedOutOfStock ? 'Out of stock — negative stock is off in Store Settings' : isOutOfStock ? 'No stock — can still be billed, stock will go negative' : undefined}
                    onClick={() => (card.type === 'group' ? setVariantPickerGroup(card.group) : addToCart(product))}
                    className={`relative p-3 rounded-xl border text-left flex flex-col justify-between transition-all duration-150 ${
                      blockedOutOfStock
                        ? 'bg-stone-100 border-stone-200 opacity-60 cursor-not-allowed'
                        : inCart
                        ? 'bg-amber-50/50 border-amber-400 shadow-sm ring-1 ring-amber-400'
                        : 'bg-white border-stone-200 hover:border-amber-400 hover:shadow-xs active:scale-[0.99]'
                    }`}
                  >
                    {/* Top Tag: Unit & In-Cart Badge */}
                    <div className="flex items-center justify-between w-full mb-1.5">
                      <span className="text-[11px] font-semibold text-stone-500 uppercase tracking-wider">
                        {product.unit}
                      </span>

                      {inCart && (
                        <span className="inline-flex items-center px-1.5 py-0.2 bg-amber-700 text-white rounded text-[11px] font-black">
                          {inCart.quantity} in cart
                        </span>
                      )}
                    </div>

                    {/* Product Name & Brand */}
                    <div className="mb-2">
                      <h4 className="text-xs font-bold text-stone-900 leading-snug line-clamp-2">
                        {product.name}
                      </h4>
                      <p className="text-[11px] text-stone-500 font-medium truncate mt-0.5">
                        {product.brand} | {product.sku}
                        {product.color_name ? ` | ${product.color_name}${product.color_code ? ` ${product.color_code}` : ''}` : ''}
                        {product.packing ? ` | ${product.packing}` : ''}
                      </p>
                    </div>

                    {/* Pricing & Stock Status */}
                    <div className="pt-2 border-t border-stone-100 flex items-end justify-between w-full">
                      <div>
                        <div className="text-xs font-black text-stone-900">
                          Rs. {product.selling_price.toLocaleString()}
                        </div>
                        {/* Wholesale rate is ADMIN-only information:
                            cashiers bill at retail and never see it. */}
                        {isAdmin && product.wholesale_price > 0 && (
                          <div className="text-[11px] text-stone-500">
                            Ws: Rs. {product.wholesale_price.toLocaleString()}
                          </div>
                        )}
                      </div>

                      <div className="text-right">
                        <span
                          className={`inline-block px-1.5 py-0.5 rounded text-[11px] font-bold ${
                            isOutOfStock
                              ? 'bg-rose-100 text-rose-800'
                              : isLowStock
                              ? 'bg-amber-100 text-amber-800'
                              : 'bg-emerald-50 text-emerald-700'
                          }`}
                        >
                          {isOutOfStock ? (allowNegativeStock ? '0 Left — bill anyway' : '0 Left') : `${product.current_stock} ${product.unit}`}
                        </span>
                      </div>
                    </div>
                  </button>
                );
              })}
            </div>
          )}
          {productsTotal !== null && products.length < productsTotal && (
            <div className="pt-3 flex flex-wrap items-center justify-between gap-2">
              <span className="text-[11px] text-stone-500">
                Showing {products.length} of {productsTotal} products
                {searchQuery.trim() || selectedCategory !== 'ALL' ? ' matching this search/category' : ''}
              </span>
              <button
                type="button"
                onClick={() => fetchProductsPage(true)}
                disabled={isLoadingMoreProducts}
                className="px-4 py-2 bg-amber-700 hover:bg-amber-800 disabled:opacity-50 text-white rounded-lg text-xs font-bold"
              >
                {isLoadingMoreProducts ? 'Loading...' : 'Load More Products'}
              </button>
            </div>
          )}
        </div>
      </div>

      {/* Mobile Sticky Floating Cart Summary Bar */}
      <div className="md:hidden fixed bottom-0 left-0 right-0 p-3 bg-stone-900/95 backdrop-blur-md border-t border-stone-800 text-white z-40 shadow-[0_-4px_25px_rgba(0,0,0,0.35)] flex items-center justify-between">
        <div className="flex items-center space-x-3">
          <div className="relative">
            <div className="w-10 h-10 rounded-xl bg-amber-500/20 border border-amber-500/40 flex items-center justify-center text-amber-400">
              <ShoppingCart className="w-5 h-5" />
            </div>
            {cart.length > 0 && (
              <span className="absolute -top-1 -right-1 bg-amber-700 text-stone-950 font-black text-[11px] w-4 h-4 rounded-full flex items-center justify-center shadow-xs">
                {cart.length}
              </span>
            )}
          </div>
          <div>
            <div className="text-[11px] font-semibold text-stone-300">
              {cart.length} {cart.length === 1 ? 'item' : 'items'} in Cart
            </div>
            <div className="text-xs font-black text-amber-400">
              Rs. {grandTotal.toLocaleString()}
            </div>
          </div>
        </div>

        <button
          type="button"
          onClick={() => setIsMobileCartOpen(true)}
          className="px-4 py-2.5 bg-amber-700 hover:bg-amber-800 active:scale-[0.98] text-white rounded-lg text-xs font-bold shadow-sm flex items-center space-x-2 transition-colors focus:outline-none focus:ring-2 focus:ring-amber-500 focus:ring-offset-2 focus:ring-offset-stone-900"
        >
          <span>View Cart & Pay</span>
          <ArrowRight className="w-4 h-4" />
        </button>
      </div>

      {/* ================= RIGHT COLUMN: FAST CART & CHECKOUT (DESKTOP) ================= */}
      <div className="hidden md:flex w-full md:w-[420px] lg:w-[460px] xl:w-[480px] bg-stone-50 flex-col h-full border-t md:border-t-0 shrink-0 relative overflow-hidden">
        {/* Error Notification */}
        {errorMsg && (
          <div className="p-3 bg-rose-50 border-b border-rose-200 text-rose-800 text-xs flex items-center space-x-2 shrink-0">
            <AlertCircle className="w-4 h-4 shrink-0 text-rose-600" />
            <span className="flex-1">{errorMsg}</span>
          </div>
        )}
        {renderQuotePriceWarning()}

        {/* Scrollable Cart Body: Contractor & Khata + Cart Items + Order Breakdown */}
        <div className="flex-1 overflow-y-auto min-h-0 flex flex-col divide-y divide-stone-200/80">
          {/* ================= 1. CONTRACTOR & KHATA SECTION ================= */}
          <div className="p-4 bg-white space-y-3 shrink-0">
            {/* Cashier / Billed By Input */}
            <div className="bg-stone-50/90 p-2.5 rounded-xl border border-stone-200 space-y-1.5">
              <div className="flex items-center justify-between">
                <label htmlFor="cashier-name-desktop" className="text-[11px] font-bold text-stone-700 flex items-center space-x-1.5">
                  <UserCheck className="w-3.5 h-3.5 text-amber-600" />
                  <span>Cashier / Billed By</span>
                </label>
                <div className="flex items-center space-x-1.5 text-[11px]">

                  <span className="text-stone-400 font-medium">Prints on Bill</span>
                </div>
              </div>
              <div className="relative">
                <input
                  id="cashier-name-desktop"
                  type="text"
                  value={user?.name || ''}
                  readOnly
                  title="Cashier is the logged-in user and prints on the bill"
                  className="w-full px-3 py-1.5 bg-stone-100 border border-stone-300 rounded-lg text-xs font-bold text-stone-900 shadow-2xs"
                />
              </div>
            </div>

            {/* Section Header */}
            <div className="flex items-center justify-between">
              <div className="flex items-center space-x-2">
                <div className="w-7 h-7 rounded-lg bg-amber-100 text-amber-800 flex items-center justify-center font-bold">
                  <User className="w-4 h-4" />
                </div>
                <div>
                  <h4 className="text-xs font-black text-stone-900 uppercase tracking-wide">
                    Contractor & Khata Section
                  </h4>
                  <p className="text-[11px] text-stone-500">
                    Mobile number is required — the bill is recorded on the customer khata
                  </p>
                </div>
              </div>

              <button
                type="button"
                onClick={() => setShowAddCustomerModal(true)}
                className="px-2.5 py-1.5 bg-amber-50 hover:bg-amber-100 text-amber-800 border border-amber-300 rounded-lg text-[11px] font-bold flex items-center space-x-1 transition-colors shadow-2xs shrink-0"
                title="Add new contractor or builder account"
              >
                <UserPlus className="w-3.5 h-3.5" />
                <span>+ New Account</span>
              </button>
            </div>

            {renderCustomerMobileFields('desktop')}

            {/* Dropdown / Selection Box */}
            <div className="relative">
              <button
                type="button"
                onClick={() => setIsContractorDropdownOpen(!isContractorDropdownOpen)}
                className="w-full p-3 bg-stone-50 hover:bg-stone-100/90 border border-stone-300 rounded-xl flex items-center justify-between text-left transition-colors shadow-2xs group"
              >
                <div className="flex items-center space-x-3 min-w-0 flex-1">
                  <div className="w-8 h-8 rounded-full bg-stone-200 text-stone-700 flex items-center justify-center text-xs font-black shrink-0">
                    {selectedCustomer?.name ? selectedCustomer.name.charAt(0).toUpperCase() : 'C'}
                  </div>
                  <div className="min-w-0 flex-1">
                    <div className="flex items-center space-x-2">
                      <span className="text-xs font-bold text-stone-900 truncate">
                        {selectedCustomer?.name || 'No customer selected'}
                      </span>
                      {selectedCustomer ? (
                        <span className="px-2 py-0.5 rounded-full text-[11px] font-bold bg-amber-100 text-amber-800">
                          Khata Account
                        </span>
                      ) : (
                        <span className="px-2 py-0.5 rounded-full text-[11px] font-bold bg-stone-200 text-stone-700">
                          Enter mobile number
                        </span>
                      )}
                    </div>
                    <p className="text-[11px] text-stone-500 mt-0.5 truncate">
                      {selectedCustomer
                        ? `${selectedCustomer.phone || 'No phone recorded'}${selectedCustomer.address ? ` • ${selectedCustomer.address}` : ''}`
                        : 'The account is selected by customer mobile number'}
                    </p>
                  </div>
                </div>

                <div className="flex items-center space-x-2 shrink-0 ml-2">
                  {selectedCustomer && !selectedCustomer.is_walk_in && (
                    <div className="text-right">
                      <div className="text-[11px] uppercase font-bold text-stone-400">Khata Due</div>
                      <div className="text-xs font-black text-rose-700">
                        Rs. {Number(selectedCustomer.outstanding_balance || 0).toLocaleString()}
                      </div>
                    </div>
                  )}
                  <div className="w-6 h-6 rounded-md bg-white border border-stone-200 flex items-center justify-center text-stone-600 group-hover:text-stone-900">
                    {isContractorDropdownOpen ? (
                      <ChevronUp className="w-3.5 h-3.5" />
                    ) : (
                      <ChevronDown className="w-3.5 h-3.5" />
                    )}
                  </div>
                </div>
              </button>

              {/* Contractor & Khata Selector Dropdown Panel */}
              {isContractorDropdownOpen && (
                <div className="mt-2 p-3 bg-white border border-stone-200 rounded-xl shadow-xl space-y-2.5 z-30">
                  {/* Search Input with generous padding */}
                  <div className="relative">
                    <input
                      type="text"
                      placeholder="Search contractor name, phone number, or project site..."
                      aria-label="Search contractor name, phone number, or project site"
                      value={contractorSearchQuery}
                      onChange={(e) => setContractorSearchQuery(e.target.value)}
                      autoFocus
                      className="w-full pl-8 pr-7 py-2 bg-stone-50 border border-stone-300 rounded-lg text-xs font-medium text-stone-900 placeholder-stone-400 focus:outline-none focus:ring-2 focus:ring-amber-500"
                    />
                    <Search className="w-3.5 h-3.5 absolute left-2.5 top-1/2 -translate-y-1/2 text-stone-400" />
                    {contractorSearchQuery && (
                      <button
                        type="button"
                        onClick={() => setContractorSearchQuery('')}
                        className="absolute right-2.5 top-1/2 -translate-y-1/2 text-stone-400 hover:text-stone-600"
                      >
                        <X className="w-3.5 h-3.5" />
                      </button>
                    )}
                  </div>

                  {customerSearchError && (
                    <p role="alert" className="text-[11px] font-semibold text-red-700">{customerSearchError}</p>
                  )}
                  {!contractorSearchQuery.trim() && customersTotal !== null && customersTotal > customers.length && (
                    <p className="text-[11px] text-stone-500">
                      Showing {customers.length} of {customersTotal} customers — search by name or mobile to find the rest.
                    </p>
                  )}

                  {/* Scrollable Contractor List with INCREASED MAX-HEIGHT (max-h-72) */}
                  <div className="max-h-72 overflow-y-auto space-y-1.5 pr-1">
                    {filteredCustomers.length === 0 ? (
                      <div className="p-4 text-center text-stone-400 text-xs space-y-2">
                        <p>No contractor found matching "{contractorSearchQuery}"</p>
                        <button
                          type="button"
                          onClick={() => setShowAddCustomerModal(true)}
                          className="px-3 py-1 bg-amber-700 text-white rounded text-[11px] font-bold"
                        >
                          Add as New Contractor
                        </button>
                      </div>
                    ) : (
                      filteredCustomers.map((cust) => {
                        const isSelected = cust.id === selectedCustomerId;
                        const hasDue = cust.outstanding_balance > 0;
                        return (
                          <button
                            key={cust.id}
                            type="button"
                            onClick={() => {
                              setSelectedCustomerId(cust.id);
                              if (cust.is_walk_in) {
                                setCustomerMobile('');
                                setCustomerNameInput('');
                                setCustomerNameForMobile(null);
                              } else {
                                setCustomerMobile(cust.phone || '');
                                setCustomerNameInput(cust.name || '');
                              }
                              setIsContractorDropdownOpen(false);
                              setContractorSearchQuery('');
                            }}
                            className={`w-full p-2.5 rounded-xl text-left border flex items-center justify-between transition-all ${
                              isSelected
                                ? 'bg-amber-50 border-amber-400 ring-1 ring-amber-400'
                                : 'bg-stone-50/60 hover:bg-stone-100 border-stone-200'
                            }`}
                          >
                            <div className="min-w-0 flex-1 pr-2">
                              <div className="flex items-center space-x-2">
                                <span className="text-xs font-bold text-stone-900 truncate">
                                  {cust.name}
                                </span>
                                {cust.is_walk_in ? (
                                  <span className="text-[11px] text-stone-500 font-semibold">(Walk-in)</span>
                                ) : (
                                  <span className="text-[11px] text-amber-700 font-bold">(Contractor)</span>
                                )}
                              </div>
                              <div className="text-[11px] text-stone-500 truncate mt-0.5">
                                {cust.phone ? `Ph: ${cust.phone}` : 'No phone'} {cust.address ? `• ${cust.address}` : ''}
                              </div>
                            </div>

                            <div className="text-right shrink-0">
                              {hasDue ? (
                                <span className="inline-block px-2 py-0.5 rounded-full text-[11px] font-black bg-rose-100 text-rose-800 border border-rose-200">
                                  Due: Rs. {cust.outstanding_balance.toLocaleString()}
                                </span>
                              ) : (
                                <span className="inline-block px-2 py-0.5 rounded-full text-[11px] font-bold bg-emerald-100 text-emerald-800">
                                  Clear Khata
                                </span>
                              )}
                              {cust.credit_limit > 0 && (
                                <div className="text-[11px] text-stone-400 mt-0.5">
                                  Limit: Rs. {cust.credit_limit.toLocaleString()}
                                </div>
                              )}
                            </div>
                          </button>
                        );
                      })
                    )}
                  </div>
                </div>
              )}
            </div>

            {/* Roomy Contractor Khata Active Ledger Details Card */}
            {selectedCustomer && !selectedCustomer.is_walk_in && (
              <div className="p-3.5 bg-amber-50 border border-amber-200 rounded-xl space-y-2 text-stone-900">
                <div className="flex items-center justify-between text-xs">
                  <div className="flex items-center space-x-1.5 font-bold">
                    <ShieldAlert className="w-4 h-4 text-amber-700 shrink-0" />
                    <span>Contractor Khata Active Ledger</span>
                  </div>
                  <span className="px-2 py-0.5 rounded-full text-[11px] font-bold bg-amber-200 text-amber-900">
                    {selectedCustomer.phone || 'Verified'}
                  </span>
                </div>

                <div className="grid grid-cols-2 gap-2.5 pt-1 border-t border-amber-200/80 text-xs">
                  <div className="bg-white p-2.5 rounded-lg border border-stone-200">
                    <span className="block text-[11px] uppercase font-bold text-stone-500">Current Due (Khata)</span>
                    <span className="text-sm font-black text-rose-700">
                      Rs. {selectedCustomer.outstanding_balance?.toLocaleString()}
                    </span>
                  </div>

                  <div className="bg-white p-2.5 rounded-lg border border-stone-200">
                    <span className="block text-[11px] uppercase font-bold text-stone-500">Credit Limit</span>
                    <span className="text-xs font-bold text-stone-800">
                      {selectedCustomer.credit_limit > 0
                        ? `Rs. ${selectedCustomer.credit_limit.toLocaleString()}`
                        : 'No Cap (Open)'}
                    </span>
                  </div>
                </div>
              </div>
            )}
          </div>

          {/* ================= 2. CART ITEMS LIST ================= */}
          <div className="p-3.5 space-y-2.5">
            <div className="flex items-center justify-between px-1">
              <span className="text-xs font-bold uppercase tracking-wider text-stone-600">
                Cart Items ({cart.length})
              </span>
              {cart.length > 0 && (
                <span className="text-[11px] text-stone-500 font-medium">
                  {cartDeliveryTotals.delivered} Picked • {cartDeliveryTotals.remaining} Pending
                </span>
              )}
            </div>

            {cart.length === 0 ? (
              <div className="flex flex-col items-center justify-center text-stone-400 space-y-2 py-10 bg-white rounded-xl border border-dashed border-stone-200">
                <ShoppingCart className="w-10 h-10 text-stone-300" />
                <p className="text-xs font-semibold text-stone-600">Cart is empty</p>
                <p className="text-[11px] text-stone-400 text-center max-w-[200px]">
                  Click on any product from the catalog to add it to the bill.
                </p>
              </div>
            ) : (
              cart.map((item) => {
                const delivered = item.delivered_quantity !== undefined ? item.delivered_quantity : item.quantity;
                const remaining = Math.max(0, item.quantity - delivered);
                const isFullyDelivered = remaining === 0;
                const isPendingPickup = delivered === 0;

                return (
                  <div
                    key={item.product.id}
                    className={`p-3 bg-white border rounded-xl shadow-xs space-y-2.5 transition-all ${
                      remaining > 0 ? 'border-amber-300 bg-amber-50/15 ring-1 ring-amber-300/50' : 'border-stone-200'
                    }`}
                  >
                    {/* Item Header */}
                    <div className="flex items-start justify-between">
                      <div className="flex-1 min-w-0 pr-2">
                        <h5 className="text-xs font-bold text-stone-900 truncate">
                          {item.product.name}
                        </h5>
                        <div className="text-[11px] text-stone-500 flex items-center space-x-2 mt-0.5">
                          <span>{item.product.brand}</span>
                          <span>•</span>
                          <span className="font-semibold text-stone-600 uppercase">{item.product.unit}</span>
                          <span>•</span>
                          <span>SKU: {item.product.sku}</span>
                        </div>
                      </div>

                      <button
                        type="button"
                        onClick={() => removeFromCart(item.product.id)}
                        className="text-stone-400 hover:text-rose-600 p-1 transition-colors"
                        title="Remove item"
                      >
                        <Trash2 className="w-3.5 h-3.5" />
                      </button>
                    </div>

                    {/* Dual Columns: Total Purchased vs Delivered / Picked Up */}
                    <div className="bg-stone-50 p-2.5 rounded-lg border border-stone-200/80 space-y-2">
                      <div className="grid grid-cols-2 gap-2 text-xs">
                        {/* Column 1: Total Purchased (Paid) */}
                        <div>
                          <label className="block text-[11px] font-bold uppercase text-stone-600 tracking-wider mb-1">
                            Total Purchased:
                          </label>
                          <div className="flex items-center space-x-1">
                            <button
                              type="button"
                              onClick={() => updateQuantity(item.product.id, item.quantity - qtyStep(item.quantity))}
                              className="w-6 h-6 rounded-md bg-white hover:bg-stone-200 border border-stone-300 flex items-center justify-center font-bold text-stone-700 shadow-2xs"
                            >
                              <Minus className="w-3 h-3" />
                            </button>
                            <QuantityInput
                              value={item.quantity}
                              onCommit={(qty) => updateQuantity(item.product.id, qty)}
                              ariaLabel={`Quantity for ${item.product.name} (${item.product.unit})`}
                              className={`w-full text-center text-xs font-black bg-white border rounded py-1 text-stone-900 focus:ring-1 focus:ring-amber-500 ${overStockByProduct.has(item.product.id) ? 'border-rose-400 bg-rose-50' : 'border-stone-300'}`}
                            />
                            <button
                              type="button"
                              onClick={() => updateQuantity(item.product.id, item.quantity + qtyStep(item.quantity))}
                              className="w-6 h-6 rounded-md bg-white hover:bg-stone-200 border border-stone-300 flex items-center justify-center font-bold text-stone-700 shadow-2xs"
                            >
                              <Plus className="w-3 h-3" />
                            </button>
                          </div>
                        </div>

                        {/* Column 2: Delivered / Picked Up */}
                        <div>
                          <div className="flex items-center justify-between mb-1">
                            <label className="text-[11px] font-bold uppercase text-stone-600 tracking-wider">
                              Delivered / Picked:
                            </label>
                            <button
                              type="button"
                              onClick={() => updateDeliveredQuantity(item.product.id, item.quantity)}
                              className="text-[11px] font-bold text-amber-700 hover:text-amber-900 underline"
                              title="Set full pickup now"
                            >
                              All
                            </button>
                          </div>
                          <div className="flex items-center space-x-1">
                            <QuantityInput
                              value={delivered}
                              allowZero
                              onCommit={(qty) => updateDeliveredQuantity(item.product.id, qty)}
                              ariaLabel={`Delivered quantity for ${item.product.name} (${item.product.unit})`}
                              className={`w-full text-center text-xs font-black bg-white border rounded py-1 focus:ring-1 focus:ring-amber-500 ${
                                remaining > 0 ? 'border-amber-400 text-amber-950 bg-amber-50/50' : 'border-stone-300 text-stone-900'
                              }`}
                            />
                            <button
                              type="button"
                              onClick={() => updateDeliveredQuantity(item.product.id, 0)}
                              className="px-2 py-1 text-[11px] font-bold rounded-md bg-stone-200 hover:bg-stone-300 text-stone-700 shadow-2xs"
                              title="Set to 0 (Customer will pick up later)"
                            >
                              0
                            </button>
                          </div>
                        </div>
                      </div>

                      {/* Auto-Calculated Remaining Balance Row */}
                      <div className="pt-1.5 border-t border-stone-200/60 flex items-center justify-between text-[11px]">
                        <span className="text-[11px] font-semibold text-stone-500">Delivery Status:</span>
                        {isFullyDelivered ? (
                          <span className="inline-flex items-center space-x-1 px-2 py-0.5 rounded text-[11px] font-bold bg-emerald-100 text-emerald-800">
                            <Check className="w-3 h-3" />
                            <span>Fully Picked ({delivered} {item.product.unit})</span>
                          </span>
                        ) : isPendingPickup ? (
                          <span className="inline-flex items-center space-x-1 px-2 py-0.5 rounded text-[11px] font-black bg-rose-100 text-rose-800">
                            <span>Pending: {remaining} {item.product.unit} remaining</span>
                          </span>
                        ) : (
                          <span className="inline-flex items-center space-x-1 px-2 py-0.5 rounded text-[11px] font-black bg-amber-100 text-amber-900 border border-amber-300">
                            <span>Picked: {delivered} | Balance: {remaining} {item.product.unit}</span>
                          </span>
                        )}
                      </div>
                    </div>

                    {renderOverStockWarning(item)}

                    {/* Pricing Row: Price Tier, Unit Price & Grand Charged Line Total */}
                    <div className="flex items-center justify-between gap-2 flex-wrap text-xs pt-1 border-t border-stone-100">
                      <div className="flex items-center gap-2 flex-wrap min-w-0">
                        <button
                          type="button"
                          disabled={!isAdmin}
                          onClick={() => togglePriceTier(item.product.id)}
                          className={`px-2 py-0.5 rounded text-[11px] font-bold uppercase transition-colors disabled:opacity-60 disabled:cursor-not-allowed ${
                            item.priceTier === 'wholesale'
                              ? 'bg-amber-100 text-amber-800 border border-amber-200'
                              : 'bg-stone-100 text-stone-700 hover:bg-stone-200'
                          }`}
                          title={isAdmin ? 'Toggle Retail / Wholesale Price' : 'Only an ADMIN can apply the wholesale price'}
                        >
                          {item.priceTier === 'wholesale' ? 'Wholesale' : 'Retail'}
                        </button>

                        <span className="text-[11px] text-stone-500">
                          @ Rs. {item.unitPrice.toLocaleString()}
                        </span>
                        {renderPriceEdit(item)}
                      </div>

                      <div className="text-right">
                        <div className="font-black text-stone-900">
                          Rs. {item.lineTotal.toLocaleString()}
                        </div>
                        <div className="text-[11px] text-stone-400">
                          Billed on {item.quantity} {item.product.unit}
                        </div>
                      </div>
                    </div>
                  </div>
                );
              })
            )}
          </div>

          {/* ================= 3. CHECKOUT BREAKDOWN & PAYMENT METHOD ================= */}
          <div className="p-4 bg-white space-y-3.5">
            {/* Partial Delivery Notice Banner */}
            {cartDeliveryTotals.remaining > 0 && (
              <div className="p-2.5 bg-amber-50 border border-amber-300 rounded-xl text-amber-950 text-xs flex items-center justify-between shadow-2xs">
                <div className="flex items-center space-x-1.5">
                  <Clock className="w-3.5 h-3.5 text-amber-600 shrink-0" />
                  <span className="font-bold text-[11px]">Partial Delivery Scheduled:</span>
                </div>
                <div className="text-[11px] font-black">
                  {cartDeliveryTotals.delivered} Picked | <span className="text-amber-700">{cartDeliveryTotals.remaining} Pending</span>
                </div>
              </div>
            )}

            {/* Subtotal & Order Discount */}
            <div className="space-y-2 text-xs text-stone-600 bg-stone-50 p-3 rounded-xl border border-stone-200">
              <div className="flex justify-between">
                <span>Subtotal ({cart.length} items):</span>
                <span className="font-semibold text-stone-900">Rs. {formatMoney(cartSubtotal)}</span>
              </div>

              <div className="flex items-center justify-between">
                <span>Order Discount (Rs.):</span>
                <input
                  type="number"
                  min="0"
                  step="0.01"
                  inputMode="decimal"
                  aria-label="Order discount (Rs.)"
                  aria-invalid={!!checkoutInputError}
                  max={isAdmin ? undefined : cashierDiscountCap}
                  placeholder="0"
                  value={orderDiscount || ''}
                  onChange={(e) => handleMoneyInput(e.target.value, 'Order discount', setOrderDiscount)}
                  className={`w-28 text-right px-2.5 py-1 text-xs font-bold border rounded-lg focus:ring-1 focus:ring-amber-500 bg-white ${discountOverCashierCap ? 'border-rose-400 text-rose-700' : 'border-stone-300'}`}
                />
              </div>
              {!isAdmin && (
                <p className={`text-[11px] text-right ${discountOverCashierCap ? 'text-rose-700 font-bold' : 'text-stone-400'}`}>
                  Cashier discount limit: max {CASHIER_DISCOUNT_CAP_PERCENT}% (Rs. {cashierDiscountCap.toLocaleString()}). Ask an ADMIN for a larger discount.
                </p>
              )}

              <div className="flex items-center justify-between">
                <span className="flex items-center space-x-1">
                  <span>Loading / Unloading Fee:</span>
                  <span className="text-[11px] text-stone-400 font-normal">
                    {isAdmin ? '(Optional)' : '(ADMIN only)'}
                  </span>
                </span>
                <div className="relative">
                  <span className="absolute left-2 top-1/2 -translate-y-1/2 text-stone-400 text-[11px] font-bold">Rs.</span>
                  <input
                    type="number"
                    min="0"
                    step="0.01"
                    inputMode="decimal"
                    aria-label="Loading / unloading fee (Rs.)"
                    aria-invalid={!!checkoutInputError}
                    placeholder="0"
                    disabled={!isAdmin}
                    title={isAdmin ? undefined : 'Only an ADMIN can add a loading fee'}
                    value={effectiveLoadingFee || ''}
                    onChange={(e) => { if (isAdmin) handleMoneyInput(e.target.value, 'Loading / unloading fee', setLoadingFee); }}
                    className="w-28 text-right pl-7 pr-2.5 py-1 text-xs font-bold border border-stone-300 rounded-lg focus:ring-1 focus:ring-amber-500 bg-white disabled:bg-stone-100 disabled:text-stone-400 disabled:cursor-not-allowed"
                  />
                </div>
              </div>
              {!isAdmin && (
                <p className="text-[11px] text-stone-400 text-right">
                  Loading fee can only be added by an ADMIN.
                </p>
              )}

              <div className="flex justify-between text-sm font-black text-stone-900 pt-2 border-t border-stone-200">
                <span>Grand Total:</span>
                <span className="text-stone-900 text-lg tracking-tight">Rs. {formatMoney(grandTotal)}</span>
              </div>
              {(checkoutInputError || paidAmountInvalid) && (
                <p role="alert" className="text-[11px] font-bold text-rose-700">
                  {checkoutInputError || 'Cash received must be a valid amount of Rs. 0 or more.'}
                </p>
              )}
            </div>

            {includedTax > 0 && (
              <div className="flex justify-between text-[11px] text-stone-500 px-1">
                <span>Included Tax ({settings.tax_rate}%):</span>
                <span>Rs. {includedTax.toLocaleString()} (already in total)</span>
              </div>
            )}

            {creditLimitExceeded && (
              <div className="p-2.5 bg-rose-50 border border-rose-300 rounded-xl text-rose-900 text-xs space-y-2">
                <div className="font-bold">
                  Credit limit exceeded: limit Rs. {creditLimit.toLocaleString()}, projected balance Rs. {projectedBalance.toLocaleString()}.
                </div>
                {isAdmin ? (
                  <input
                    type="text"
                    value={creditOverrideReason}
                    onChange={(e) => setCreditOverrideReason(e.target.value)}
                    placeholder="ADMIN override reason (required, audit logged)"
                    aria-label="ADMIN override reason (required, audit logged)"
                    className="w-full px-2.5 py-1.5 bg-white border border-rose-300 rounded-lg text-xs font-semibold focus:outline-none focus:ring-1 focus:ring-rose-500"
                  />
                ) : (
                  <div>Collect payment or ask an ADMIN to override.</div>
                )}
              </div>
            )}

            {/* Payment Method Selector */}
            <div>
              <label className="block text-[11px] uppercase font-bold text-stone-500 tracking-wider mb-1.5">
                Payment Method
              </label>
              <div className="grid grid-cols-4 gap-1.5">
                {[
                  { id: 'Cash', label: 'Cash', icon: Banknote },
                  { id: 'Credit', label: 'Khata / Due', icon: User },
                  { id: 'Bank Transfer', label: 'Bank / Jazz', icon: Building2 },
                  { id: 'Card', label: 'Card', icon: CreditCard },
                ].map((m) => {
                  const Icon = m.icon;
                  const isSelected = paymentMethod === m.id;
                  return (
                    <button
                      key={m.id}
                      type="button"
                      onClick={() => handlePaymentMethodChange(m.id as any)}
                      className={`py-2 px-1 rounded-xl text-[11px] font-bold flex flex-col items-center justify-center transition-all ${
                        isSelected
                          ? 'bg-stone-900 text-white border border-stone-900 shadow-sm'
                          : 'bg-white text-stone-600 border border-stone-200 hover:border-amber-400 hover:text-stone-900'
                      }`}
                    >
                      <Icon className="w-3.5 h-3.5 mb-0.5" />
                      <span>{m.label}</span>
                    </button>
                  );
                })}
              </div>
            </div>

            {/* Amount Paid & Due / Return Calculation */}
            <div className="grid grid-cols-2 gap-2 text-xs">
              <div>
                <label className="block text-[11px] uppercase font-bold text-stone-500 mb-1">
                  Cash Received / Tendered (Rs.)
                </label>
                <input
                  type="number"
                  min="0"
                  step="0.01"
                  inputMode="decimal"
                  aria-invalid={paidAmountInvalid}
                  value={paidAmount}
                  onChange={(e) => handlePaidAmountChange(e.target.value)}
                  placeholder="0"
                  className="w-full px-2.5 py-2.5 text-sm font-bold text-stone-900 border border-stone-300 rounded-lg focus:outline-none focus:border-amber-600 focus:ring-2 focus:ring-amber-600/20"
                />
              </div>

              <div>
                <label className="block text-[11px] uppercase font-bold text-stone-500 mb-1">
                  {changeToReturn > 0 ? 'Change Return' : 'Khata / Due'}
                </label>
                {changeToReturn > 0 ? (
                  <div className="py-2.5 px-2.5 bg-emerald-50 border border-emerald-200 rounded-lg text-emerald-800 text-center">
                    <span className="text-xs font-black">Rs. {formatMoney(changeToReturn)}</span>
                  </div>
                ) : (
                  <div className="py-2.5 px-2.5 bg-amber-50 border border-amber-200 rounded-lg text-amber-900 text-center">
                    <span className="text-xs font-black">Rs. {formatMoney(remainingDue)}</span>
                  </div>
                )}
              </div>
            </div>
          </div>
        </div>

        {/* ================= 4. STICKY / FIXED BOTTOM CHECKOUT BUTTON ================= */}
        <div className="sticky bottom-0 z-20 bg-white p-3 md:p-3.5 border-t border-stone-200 shadow-[0_-2px_10px_rgba(0,0,0,0.05)] shrink-0 flex items-center gap-2 min-w-0">
          <button
            type="button"
            disabled={cart.length === 0}
            onClick={clearCartAndPayment}
            className="px-3 py-3 bg-stone-100 hover:bg-rose-50 hover:text-rose-700 hover:border-rose-200 border border-stone-200 disabled:opacity-40 disabled:hover:bg-stone-100 disabled:hover:text-stone-400 text-stone-600 font-bold rounded-xl text-xs transition-colors shrink-0 flex flex-col items-center justify-center min-w-[56px] min-h-[56px]"
            title="Clear Cart"
          >
            <Trash2 className="w-4 h-4 mb-0.5" />
            <span className="text-[11px] uppercase tracking-wider font-bold">Clear</span>
          </button>

          <button
            type="button"
            disabled={cart.length === 0 || isSubmitting || isCreatingEstimate}
            onClick={handleCreateEstimate}
            className="px-3 py-3 bg-amber-50 hover:bg-amber-100 border border-amber-300 disabled:opacity-40 text-amber-900 font-bold rounded-xl text-xs transition-colors shrink-0 flex flex-col items-center justify-center min-w-[64px] min-h-[56px]"
            title="Create an estimate instead of a sale"
          >
            {isCreatingEstimate ? (
              <RefreshCw className="w-4 h-4 mb-0.5 animate-spin" />
            ) : (
              <FileText className="w-4 h-4 mb-0.5" />
            )}
            <span className="text-[11px] uppercase tracking-wider font-bold">Estimate</span>
          </button>

          <button
            type="button"
            disabled={cart.length === 0 || isSubmitting || isCreatingEstimate}
            onClick={handleCheckout}
            className="flex-1 min-w-0 min-h-[56px] py-3 px-3 bg-stone-900 hover:bg-stone-800 active:scale-[0.99] disabled:bg-stone-200 disabled:text-stone-400 disabled:cursor-not-allowed text-white font-bold rounded-xl text-xs md:text-sm flex items-center justify-between gap-2 shadow-sm border border-stone-900 disabled:border-stone-200 transition-colors focus:outline-none focus:ring-2 focus:ring-amber-500 focus:ring-offset-2 group"
          >
            <div className="flex items-center gap-2 min-w-0 flex-1">
              <div className="w-8 h-8 rounded-lg bg-white/10 flex items-center justify-center shrink-0">
                {isSubmitting ? (
                  <RefreshCw className="w-4 h-4 animate-spin text-white" />
                ) : (
                  <Printer className="w-4 h-4 text-amber-400" />
                )}
              </div>
              <div className="text-left min-w-0 flex-1">
                <div className="text-xs sm:text-sm font-bold tracking-wide leading-tight truncate">
                  {isSubmitting ? 'Processing Bill...' : 'Payment / Confirm Order'}
                </div>
                <div className="text-[11px] text-stone-300 font-medium leading-tight mt-0.5 truncate">
                  {cart.length} {cart.length === 1 ? 'item' : 'items'} • {paymentMethod}
                </div>
              </div>
            </div>

            <div className="px-2.5 py-1.5 bg-amber-700 text-stone-950 rounded-lg font-black text-sm sm:text-base tracking-tight shrink-0 whitespace-nowrap">
              Rs. {grandTotal.toLocaleString()}
            </div>
          </button>
        </div>
      </div>

      {/* ================= MOBILE CART MODAL / DRAWER ================= */}
      {isMobileCartOpen && (
        <div className="fixed inset-0 z-50 md:hidden flex justify-end bg-black/60 backdrop-blur-xs animate-in fade-in">
          <div className="w-full max-w-lg bg-stone-50 h-[100dvh] max-h-[100dvh] shadow-2xl flex flex-col animate-in slide-in-from-right duration-200">
            {/* Drawer Header */}
            <div className="p-3.5 bg-stone-900 text-white flex items-center justify-between shrink-0 shadow-md">
              <div className="flex items-center space-x-2">
                <ShoppingCart className="w-5 h-5 text-amber-400" />
                <h3 className="font-bold text-sm">Cart & Order ({cart.length} items)</h3>
              </div>
              <button
                type="button"
                onClick={() => setIsMobileCartOpen(false)}
                className="p-2 text-stone-400 hover:text-white rounded-lg bg-stone-800 transition-colors"
              >
                <X className="w-5 h-5" />
              </button>
            </div>

            {errorMsg && (
              <div className="p-3 bg-rose-50 border-b border-rose-200 text-rose-800 text-xs flex items-center space-x-2 shrink-0" role="alert">
                <AlertCircle className="w-4 h-4 shrink-0 text-rose-600" />
                <span className="flex-1 font-semibold">{errorMsg}</span>
              </div>
            )}

            {/* Entire Modal Scrollable Body */}
            <div className="flex-1 overflow-y-auto min-h-0 flex flex-col divide-y divide-stone-200/80">
              {/* Contractor & Khata Section (Mobile) */}
              <div className="p-4 bg-white space-y-3 shrink-0">
                {/* Cashier / Billed By Input (Mobile) */}
                <div className="bg-stone-50/90 p-2.5 rounded-xl border border-stone-200 space-y-1.5">
                  <div className="flex items-center justify-between">
                    <label htmlFor="cashier-name-mobile" className="text-[11px] font-bold text-stone-700 flex items-center space-x-1.5">
                      <UserCheck className="w-3.5 h-3.5 text-amber-600" />
                      <span>Cashier / Billed By</span>
                    </label>
                    <div className="flex items-center space-x-1.5 text-[11px]">

                      <span className="text-stone-400 font-medium">Prints on Bill</span>
                    </div>
                  </div>
                  <div className="relative">
                    <input
                      id="cashier-name-mobile"
                      type="text"
                      value={user?.name || ''}
                  readOnly
                  title="Cashier is the logged-in user and prints on the bill"
                      className="w-full px-3 py-1.5 bg-stone-100 border border-stone-300 rounded-lg text-xs font-bold text-stone-900 shadow-2xs"
                    />
                  </div>
                </div>

                <div className="flex items-center justify-between">
                  <div className="flex items-center space-x-2">
                    <div className="w-7 h-7 rounded-lg bg-amber-100 text-amber-800 flex items-center justify-center font-bold">
                      <User className="w-4 h-4" />
                    </div>
                    <div>
                      <h4 className="text-xs font-black text-stone-900 uppercase tracking-wide">
                        Contractor & Khata Section
                      </h4>
                      <p className="text-[11px] text-stone-500">
                        Customer account for ledger or cash bill
                      </p>
                    </div>
                  </div>

                  <button
                    type="button"
                    onClick={() => setShowAddCustomerModal(true)}
                    className="px-2.5 py-1.5 bg-amber-50 hover:bg-amber-100 text-amber-800 border border-amber-300 rounded-lg text-[11px] font-bold flex items-center space-x-1 transition-colors shrink-0"
                  >
                    <UserPlus className="w-3.5 h-3.5" />
                    <span>+ New</span>
                  </button>
                </div>

                {renderCustomerMobileFields('mobile')}

                <div className="relative">
                  <button
                    type="button"
                    onClick={() => setIsContractorDropdownOpen(!isContractorDropdownOpen)}
                    className="w-full p-3 bg-stone-50 hover:bg-stone-100 border border-stone-300 rounded-xl flex items-center justify-between text-left transition-colors"
                  >
                    <div className="flex items-center space-x-3 min-w-0 flex-1">
                      <div className="w-8 h-8 rounded-full bg-stone-200 text-stone-700 flex items-center justify-center text-xs font-black shrink-0">
                        {selectedCustomer?.name ? selectedCustomer.name.charAt(0).toUpperCase() : 'C'}
                      </div>
                      <div className="min-w-0 flex-1">
                        <div className="flex items-center space-x-2">
                          <span className="text-xs font-bold text-stone-900 truncate">
                            {selectedCustomer?.name || 'No customer selected'}
                          </span>
                          {selectedCustomer ? (
                            <span className="px-2 py-0.5 rounded-full text-[11px] font-bold bg-amber-100 text-amber-800">
                              Khata
                            </span>
                          ) : (
                            <span className="px-2 py-0.5 rounded-full text-[11px] font-bold bg-stone-200 text-stone-700">
                              Enter mobile number
                            </span>
                          )}
                        </div>
                        <p className="text-[11px] text-stone-500 mt-0.5 truncate">
                          {selectedCustomer?.phone || 'The account is selected by customer mobile number'}
                        </p>
                      </div>
                    </div>

                    <div className="flex items-center space-x-2 shrink-0 ml-2">
                      {selectedCustomer && !selectedCustomer.is_walk_in && (
                        <span className="text-xs font-black text-rose-700">
                          Rs. {Number(selectedCustomer.outstanding_balance || 0).toLocaleString()}
                        </span>
                      )}
                      <div className="w-6 h-6 rounded-md bg-white border border-stone-200 flex items-center justify-center text-stone-600">
                        {isContractorDropdownOpen ? (
                          <ChevronUp className="w-3.5 h-3.5" />
                        ) : (
                          <ChevronDown className="w-3.5 h-3.5" />
                        )}
                      </div>
                    </div>
                  </button>

                  {isContractorDropdownOpen && (
                    <div className="mt-2 p-3 bg-white border border-stone-200 rounded-xl shadow-xl space-y-2.5 z-30">
                      <div className="relative">
                        <input
                          type="text"
                          placeholder="Search contractor..."
                          aria-label="Search contractor"
                          value={contractorSearchQuery}
                          onChange={(e) => setContractorSearchQuery(e.target.value)}
                          className="w-full pl-8 pr-7 py-2 bg-stone-50 border border-stone-300 rounded-lg text-xs font-medium text-stone-900 placeholder-stone-400 focus:outline-none focus:ring-2 focus:ring-amber-500"
                        />
                        <Search className="w-3.5 h-3.5 absolute left-2.5 top-1/2 -translate-y-1/2 text-stone-400" />
                        {contractorSearchQuery && (
                          <button
                            type="button"
                            onClick={() => setContractorSearchQuery('')}
                            className="absolute right-2.5 top-1/2 -translate-y-1/2 text-stone-400 hover:text-stone-600"
                          >
                            <X className="w-3.5 h-3.5" />
                          </button>
                        )}
                      </div>

                      <div className="max-h-64 overflow-y-auto space-y-1.5 pr-1">
                        {filteredCustomers.map((cust) => {
                          const isSelected = cust.id === selectedCustomerId;
                          return (
                            <button
                              key={cust.id}
                              type="button"
                              onClick={() => {
                                setSelectedCustomerId(cust.id);
                                if (cust.is_walk_in) {
                                  setCustomerMobile('');
                                  setCustomerNameInput('');
                                  setCustomerNameForMobile(null);
                                } else {
                                  setCustomerMobile(cust.phone || '');
                                  setCustomerNameInput(cust.name || '');
                                }
                                setIsContractorDropdownOpen(false);
                                setContractorSearchQuery('');
                              }}
                              className={`w-full p-2.5 rounded-xl text-left border flex items-center justify-between transition-all ${
                                isSelected
                                  ? 'bg-amber-50 border-amber-400'
                                  : 'bg-stone-50/60 border-stone-200'
                              }`}
                            >
                              <div className="min-w-0 flex-1 pr-2">
                                <div className="text-xs font-bold text-stone-900 truncate">
                                  {cust.name}
                                </div>
                                <div className="text-[11px] text-stone-500 truncate">
                                  {cust.phone || 'No phone'}
                                </div>
                              </div>
                              <div className="text-right shrink-0">
                                {cust.outstanding_balance > 0 ? (
                                  <span className="text-[11px] font-black text-rose-700">
                                    Rs. {cust.outstanding_balance.toLocaleString()}
                                  </span>
                                ) : (
                                  <span className="text-[11px] font-bold text-emerald-700">Clear</span>
                                )}
                              </div>
                            </button>
                          );
                        })}
                      </div>
                    </div>
                  )}
                </div>

                {selectedCustomer && !selectedCustomer.is_walk_in && (
                  <div className="p-3 bg-amber-50/90 border border-amber-300 rounded-xl space-y-1.5 text-xs">
                    <div className="flex justify-between font-bold text-amber-900">
                      <span>Contractor Khata Due:</span>
                      <span className="text-rose-700 font-black">
                        Rs. {selectedCustomer.outstanding_balance?.toLocaleString()}
                      </span>
                    </div>
                    {selectedCustomer.credit_limit > 0 && (
                      <div className="flex justify-between text-[11px] text-stone-600">
                        <span>Credit Limit:</span>
                        <span>Rs. {selectedCustomer.credit_limit.toLocaleString()}</span>
                      </div>
                    )}
                  </div>
                )}
              </div>

              {/* Cart Items List (Mobile) */}
              <div className="p-3.5 space-y-2.5">
                <span className="text-xs font-bold uppercase tracking-wider text-stone-600 px-1 block">
                  Items in Bill ({cart.length})
                </span>
                {cart.length === 0 ? (
                  <div className="py-8 text-center text-stone-400 text-xs">Cart is empty</div>
                ) : (
                  cart.map((item) => {
                    const delivered = item.delivered_quantity !== undefined ? item.delivered_quantity : item.quantity;
                    const remaining = Math.max(0, item.quantity - delivered);
                    return (
                      <div key={item.product.id} className="p-3 bg-white border border-stone-200 rounded-xl shadow-xs space-y-2">
                        <div className="flex items-start justify-between">
                          <div className="flex-1 min-w-0 pr-2">
                            <h5 className="text-xs font-bold text-stone-900 truncate">{item.product.name}</h5>
                            <p className="text-[11px] text-stone-500">{item.product.brand} • {item.product.unit}</p>
                          </div>
                          <button
                            type="button"
                            onClick={() => removeFromCart(item.product.id)}
                            className="text-stone-400 hover:text-rose-600 p-2"
                          >
                            <Trash2 className="w-3.5 h-3.5" />
                          </button>
                        </div>

                        <div className="grid grid-cols-2 gap-2 bg-stone-50 p-2 rounded-lg text-xs">
                          <div>
                            <span className="text-[11px] font-bold text-stone-600 block mb-0.5">Purchased:</span>
                            <div className="flex items-center space-x-1">
                              <button
                                type="button"
                                onClick={() => updateQuantity(item.product.id, item.quantity - qtyStep(item.quantity))}
                                className="w-6 h-6 rounded bg-white border border-stone-300 font-bold"
                              >
                                -
                              </button>
                              <QuantityInput
                                value={item.quantity}
                                onCommit={(qty) => updateQuantity(item.product.id, qty)}
                                ariaLabel={`Quantity for ${item.product.name} (${item.product.unit})`}
                                className={`w-16 text-center font-black border rounded py-0.5 bg-white text-xs ${overStockByProduct.has(item.product.id) ? 'border-rose-400 bg-rose-50' : 'border-stone-300'}`}
                              />
                              <button
                                type="button"
                                onClick={() => updateQuantity(item.product.id, item.quantity + qtyStep(item.quantity))}
                                className="w-6 h-6 rounded bg-white border border-stone-300 font-bold"
                              >
                                +
                              </button>
                            </div>
                          </div>

                          <div>
                            <span className="text-[11px] font-bold text-stone-600 block mb-0.5">Picked:</span>
                            <div className="flex items-center space-x-1">
                              <QuantityInput
                                value={delivered}
                                allowZero
                                onCommit={(qty) => updateDeliveredQuantity(item.product.id, qty)}
                                ariaLabel={`Delivered quantity for ${item.product.name} (${item.product.unit})`}
                                className="w-14 text-center font-bold border border-stone-300 rounded py-0.5 bg-white text-xs"
                              />
                              <button
                                type="button"
                                onClick={() => updateDeliveredQuantity(item.product.id, item.quantity)}
                                className="text-[11px] font-bold text-amber-700 underline"
                              >
                                All
                              </button>
                            </div>
                          </div>
                        </div>

                        {renderOverStockWarning(item)}
                        {remaining > 0 && (
                          <div className="text-[11px] font-black text-amber-800 bg-amber-50 border border-amber-200 rounded px-2 py-1">
                            Picked: {delivered} | Remaining: {remaining} {item.product.unit}
                          </div>
                        )}
                        <div className="flex items-center justify-between text-xs pt-1 border-t border-stone-100">
                          <button
                            type="button"
                            disabled={!isAdmin}
                            title={isAdmin ? 'Toggle Retail / Wholesale Price' : 'Only an ADMIN can apply the wholesale price'}
                            onClick={() => togglePriceTier(item.product.id)}
                            className="text-[11px] font-bold px-2 py-0.5 rounded bg-stone-100 text-stone-700 disabled:opacity-60 disabled:cursor-not-allowed"
                          >
                            {item.priceTier === 'wholesale' ? 'Wholesale' : 'Retail'} @ Rs. {item.unitPrice.toLocaleString()}
                          </button>
                          <span className="font-black text-stone-900">Rs. {item.lineTotal.toLocaleString()}</span>
                        </div>
                        <div className="flex items-center text-xs">
                          {renderPriceEdit(item)}
                        </div>
                      </div>
                    );
                  })
                )}
              </div>

              {/* Checkout Breakdown (Mobile) */}
              <div className="p-4 bg-white space-y-3">
                {renderQuotePriceWarning()}
                <div className="space-y-1.5 text-xs text-stone-600 bg-stone-50 p-3 rounded-xl border border-stone-200">
                  <div className="flex justify-between">
                    <span>Subtotal:</span>
                    <span className="font-bold text-stone-900">Rs. {formatMoney(cartSubtotal)}</span>
                  </div>
                  <div className="flex items-center justify-between">
                    <span>Discount:</span>
                    <input
                      type="number"
                      min="0"
                      step="0.01"
                      inputMode="decimal"
                      aria-label="Order discount (Rs.)"
                      aria-invalid={!!checkoutInputError}
                      max={isAdmin ? undefined : cashierDiscountCap}
                      value={orderDiscount || ''}
                      onChange={(e) => handleMoneyInput(e.target.value, 'Order discount', setOrderDiscount)}
                      className={`w-24 text-right px-2 py-0.5 border rounded bg-white text-xs font-bold ${discountOverCashierCap ? 'border-rose-400 text-rose-700' : ''}`}
                    />
                  </div>
                  {!isAdmin && (
                    <p className={`text-[11px] text-right ${discountOverCashierCap ? 'text-rose-700 font-bold' : 'text-stone-400'}`}>
                      Cashier discount limit: max {CASHIER_DISCOUNT_CAP_PERCENT}% (Rs. {cashierDiscountCap.toLocaleString()}). Ask an ADMIN for a larger discount.
                    </p>
                  )}
                  <div className="flex items-center justify-between">
                    <span className="flex items-center space-x-1">
                      <span>Loading / Unloading Fee:</span>
                      <span className="text-[11px] text-stone-400 font-normal">
                        {isAdmin ? '(Opt)' : '(ADMIN only)'}
                      </span>
                    </span>
                    <div className="relative">
                      <span className="absolute left-2 top-1/2 -translate-y-1/2 text-stone-400 text-[11px] font-bold">Rs.</span>
                      <input
                        type="number"
                        min="0"
                        step="0.01"
                        inputMode="decimal"
                        aria-label="Loading / unloading fee (Rs.)"
                        aria-invalid={!!checkoutInputError}
                        placeholder="0"
                        disabled={!isAdmin}
                        title={isAdmin ? undefined : 'Only an ADMIN can add a loading fee'}
                        value={effectiveLoadingFee || ''}
                        onChange={(e) => { if (isAdmin) handleMoneyInput(e.target.value, 'Loading / unloading fee', setLoadingFee); }}
                        className="w-24 text-right pl-6 pr-2 py-0.5 border rounded bg-white text-xs font-bold disabled:bg-stone-100 disabled:text-stone-400 disabled:cursor-not-allowed"
                      />
                    </div>
                  </div>
                  {!isAdmin && (
                    <p className="text-[11px] text-stone-400 text-right">
                      Loading fee can only be added by an ADMIN.
                    </p>
                  )}
                  <div className="flex justify-between text-sm font-black text-stone-900 pt-1 border-t border-stone-200">
                    <span>Grand Total:</span>
                    <span className="text-stone-900 text-base tracking-tight">Rs. {formatMoney(grandTotal)}</span>
                  </div>
                  {(checkoutInputError || paidAmountInvalid) && (
                    <p role="alert" className="text-[11px] font-bold text-rose-700">
                      {checkoutInputError || 'Cash received must be a valid amount of Rs. 0 or more.'}
                    </p>
                  )}
                </div>

                {includedTax > 0 && (
                  <div className="flex justify-between text-[11px] text-stone-500 px-1">
                    <span>Included Tax ({settings.tax_rate}%):</span>
                    <span>Rs. {includedTax.toLocaleString()} (already in total)</span>
                  </div>
                )}
                {creditLimitExceeded && (
                  <div className="p-2.5 bg-rose-50 border border-rose-300 rounded-xl text-rose-900 text-xs space-y-2">
                    <div className="font-bold">
                      Credit limit exceeded: limit Rs. {creditLimit.toLocaleString()}, projected Rs. {projectedBalance.toLocaleString()}.
                    </div>
                    {isAdmin ? (
                      <input
                        type="text"
                        value={creditOverrideReason}
                        onChange={(e) => setCreditOverrideReason(e.target.value)}
                        placeholder="ADMIN override reason (required)"
                        aria-label="ADMIN override reason (required)"
                        className="w-full px-2.5 py-1.5 bg-white border border-rose-300 rounded-lg text-xs font-semibold"
                      />
                    ) : (
                      <div>Collect payment or ask an ADMIN to override.</div>
                    )}
                  </div>
                )}
                <div>
                  <label className="block text-[11px] uppercase font-bold text-stone-500 mb-1">
                    Payment Method
                  </label>
                  <div className="grid grid-cols-4 gap-1">
                    {['Cash', 'Credit', 'Bank Transfer', 'Card'].map((pm) => (
                      <button
                        key={pm}
                        type="button"
                        onClick={() => handlePaymentMethodChange(pm as any)}
                        className={`py-2 rounded-lg text-[11px] font-bold transition-colors ${
                          paymentMethod === pm
                            ? 'bg-stone-900 text-white border border-stone-900 shadow-sm'
                            : 'bg-white text-stone-600 border border-stone-200 hover:border-amber-400 hover:text-stone-900'
                        }`}
                      >
                        {pm === 'Credit' ? 'Khata' : pm === 'Bank Transfer' ? 'Bank' : pm}
                      </button>
                    ))}
                  </div>
                </div>

                <div className="grid grid-cols-2 gap-2 text-xs">
                  <div>
                    <label className="block text-[11px] font-bold text-stone-500 mb-0.5">Cash Received (Rs.)</label>
                    <input
                      type="number"
                      min="0"
                      step="0.01"
                      inputMode="decimal"
                      aria-label="Cash received (Rs.)"
                      aria-invalid={paidAmountInvalid}
                      value={paidAmount}
                      onChange={(e) => handlePaidAmountChange(e.target.value)}
                      className={`w-full px-2 py-1.5 font-bold border rounded-lg ${paidAmountInvalid ? 'border-rose-500 ring-1 ring-rose-300' : ''}`}
                    />
                  </div>
                  <div>
                    <label className="block text-[11px] font-bold text-stone-500 mb-0.5">
                      {changeToReturn > 0 ? 'Change' : 'Khata Due'}
                    </label>
                    <div className="py-1.5 px-2 bg-stone-100 font-black rounded-lg text-center">
                      Rs. {formatMoney(changeToReturn > 0 ? changeToReturn : remainingDue)}
                    </div>
                  </div>
                </div>
              </div>
            </div>

            {/* Mobile Drawer Sticky Checkout Button */}
            <div className="sticky bottom-0 z-30 bg-white p-2.5 sm:p-4 border-t border-stone-200 shadow-[0_-2px_10px_rgba(0,0,0,0.06)] shrink-0 flex items-center gap-2">
              <button
                type="button"
                disabled={cart.length === 0}
                onClick={clearCartAndPayment}
                className="px-2 py-3 bg-stone-100 hover:bg-rose-50 hover:text-rose-700 hover:border-rose-200 border border-stone-200 disabled:opacity-40 disabled:hover:bg-stone-100 disabled:hover:text-stone-400 text-stone-600 font-bold rounded-xl text-xs transition-colors shrink-0 flex flex-col items-center justify-center min-w-[48px] min-h-[56px]"
                title="Clear Cart"
              >
                <Trash2 className="w-4 h-4 mb-0.5" />
                <span className="text-[11px] uppercase tracking-wider font-bold">Clear</span>
              </button>

              <button
                type="button"
                disabled={cart.length === 0 || isSubmitting || isCreatingEstimate}
                onClick={handleCreateEstimate}
                className="px-2 py-3 bg-amber-50 hover:bg-amber-100 border border-amber-300 disabled:opacity-40 text-amber-900 font-bold rounded-xl text-xs transition-colors shrink-0 flex flex-col items-center justify-center min-w-[56px] min-h-[56px]"
                title="Create an estimate instead of a sale"
              >
                {isCreatingEstimate ? (
                  <RefreshCw className="w-4 h-4 mb-0.5 animate-spin" />
                ) : (
                  <FileText className="w-4 h-4 mb-0.5" />
                )}
                <span className="text-[11px] uppercase tracking-wide font-bold">Estimate</span>
              </button>

              <button
                type="button"
                disabled={cart.length === 0 || isSubmitting || isCreatingEstimate}
                onClick={handleCheckout}
                className="flex-1 min-w-0 min-h-[56px] py-3 px-2.5 bg-stone-900 hover:bg-stone-800 active:scale-[0.99] disabled:bg-stone-200 disabled:text-stone-400 disabled:cursor-not-allowed text-white font-bold rounded-xl text-xs sm:text-sm flex items-center justify-between shadow-sm border border-stone-900 disabled:border-stone-200 transition-colors focus:outline-none focus:ring-2 focus:ring-amber-500 focus:ring-offset-2 group"
              >
                <div className="flex items-center gap-1.5 min-w-0 flex-1">
                  <div className="w-7 h-7 rounded-lg bg-white/10 flex items-center justify-center shrink-0">
                    {isSubmitting ? (
                      <RefreshCw className="w-4 h-4 animate-spin text-white" />
                    ) : (
                      <Printer className="w-4 h-4 text-amber-400" />
                    )}
                  </div>
                  <div className="text-left min-w-0 flex-1">
                    <div className="text-[11px] sm:text-sm font-bold tracking-wide leading-tight truncate">
                      {isSubmitting ? 'Processing Bill...' : 'Payment / Confirm Order'}
                    </div>
                    <div className="text-[11px] text-stone-300 font-medium leading-tight mt-0.5 truncate">
                      {cart.length} {cart.length === 1 ? 'item' : 'items'} • {paymentMethod}
                    </div>
                  </div>
                </div>

                <div className="px-2 py-1.5 bg-amber-700 text-stone-950 rounded-lg font-black text-xs sm:text-base tracking-tight shrink-0 ml-1 whitespace-nowrap">
                  Rs. {grandTotal.toLocaleString()}
                </div>
              </button>
            </div>
          </div>
        </div>
      )}

      {/* ================= MODAL: ESTIMATE CREATED ================= */}
      {estimateSuccess && (
        <div className="fixed inset-0 z-[60] flex items-center justify-center bg-stone-900/60 backdrop-blur-xs p-4">
          <div className="bg-white rounded-2xl shadow-2xl max-w-md w-full p-6 space-y-4">
            <div className="flex items-start space-x-3">
              <div className="w-10 h-10 rounded-xl bg-emerald-50 border border-emerald-200 flex items-center justify-center shrink-0">
                <CheckCircle2 className="w-5 h-5 text-emerald-600" />
              </div>
              <div>
                <h3 className="text-base font-bold text-stone-900">Estimate Created</h3>
                <p className="text-xs text-stone-600 mt-0.5">
                  Estimate <span className="font-black text-stone-900">{estimateSuccess.quotation_number}</span> for{' '}
                  <span className="font-bold">{estimateSuccess.customer_name}</span> — Grand Total{' '}
                  <span className="font-black text-stone-900">Rs. {estimateSuccess.grand_total.toLocaleString()}</span>
                </p>
                <p className="text-[11px] text-stone-500 mt-1">
                  Stock was not deducted and no bill was created. If the customer agrees, convert this estimate to a bill from the Quotations page.
                </p>
                {estimateSuccess.loading_fee > 0 && (
                  <p className="text-[11px] font-semibold text-amber-800 bg-amber-50 border border-amber-200 rounded-lg px-2 py-1.5 mt-2">
                    This estimate includes a loading fee, so an ADMIN must convert it to a sale. A cashier cannot convert it.
                  </p>
                )}
              </div>
            </div>
            <div className="grid grid-cols-2 gap-2">
              <button
                type="button"
                onClick={handlePrintEstimate}
                className="py-2.5 px-3 bg-stone-900 hover:bg-stone-800 text-white font-bold rounded-xl text-xs flex items-center justify-center space-x-1.5 transition-colors"
              >
                <Printer className="w-3.5 h-3.5" />
                <span>Print Estimate</span>
              </button>
              <a
                href={getEstimateWhatsAppUrl()}
                target="_blank"
                rel="noopener noreferrer"
                className="py-2.5 px-3 bg-emerald-600 hover:bg-emerald-500 text-white font-bold rounded-xl text-xs flex items-center justify-center transition-colors"
                title={
                  estimateSuccess.customer_phone
                    ? 'Send this estimate to the customer on WhatsApp'
                    : 'Choose a contact in WhatsApp to send this estimate'
                }
              >
                Send on WhatsApp
              </a>
            </div>
            <button
              type="button"
              onClick={() => setEstimateSuccess(null)}
              className="w-full py-2.5 px-3 bg-white hover:bg-stone-50 border border-stone-300 text-stone-800 font-bold rounded-xl text-xs transition-colors"
            >
              Done
            </button>
          </div>
        </div>
      )}

      {/* ================= MODAL: QUICK ADD CUSTOMER ================= */}
      {showAddCustomerModal && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-stone-900/60 backdrop-blur-xs p-4">
          <div className="bg-white rounded-xl shadow-2xl max-w-md w-full p-6 space-y-4">
            <h3 className="text-base font-bold text-stone-900">Add New Contractor / Customer</h3>

            <form onSubmit={handleCreateCustomer} className="space-y-3">
              <div>
                <label className="block text-xs font-semibold text-stone-700 mb-1">Customer / Contractor Name <span className="text-rose-600 font-black">*</span></label>
                <input
                  id="new-customer-name"
                  type="text"
                  placeholder="e.g. Haji Rashid (Contractor)"
                  value={newCustomerForm.name}
                  onChange={(e) => { setNewCustomerForm({ ...newCustomerForm, name: e.target.value }); setAddCustomerError(null); }}
                  className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs"
                />
              </div>

              <div>
                <label className="block text-xs font-semibold text-stone-700 mb-1">Phone Number <span className="text-rose-600 font-black">*</span></label>
                <input
                  id="new-customer-phone"
                  type="tel"
                  inputMode="tel"
                  placeholder="0300-1234567"
                  aria-label="0300-1234567"
                  value={newCustomerForm.phone}
                  onChange={(e) => { setNewCustomerForm({ ...newCustomerForm, phone: e.target.value }); setAddCustomerError(null); }}
                  className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs"
                />
              </div>

              <div>
                <label className="block text-xs font-semibold text-stone-700 mb-1">Address / Project Site</label>
                <input
                  type="text"
                  placeholder="e.g. Plot 42, Sector C"
                  value={newCustomerForm.address}
                  onChange={(e) => setNewCustomerForm({ ...newCustomerForm, address: e.target.value })}
                  className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs"
                />
              </div>

              {isAdmin && (
                <div>
                  <label className="block text-xs font-semibold text-stone-700 mb-1">Credit Limit (Rs.)</label>
                  <input
                    type="number"
                    placeholder="e.g. 100000"
                    value={newCustomerForm.credit_limit}
                    onChange={(e) => setNewCustomerForm({ ...newCustomerForm, credit_limit: e.target.value })}
                    className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs"
                  />
                </div>
              )}

              {addCustomerError && (
                <div role="alert" className="p-3 bg-rose-50 border border-rose-200 rounded-lg text-rose-800 text-xs font-semibold">
                  {addCustomerError}
                </div>
              )}

              <div className="flex justify-end space-x-2 pt-3">
                <button
                  type="button"
                  onClick={() => { setShowAddCustomerModal(false); setAddCustomerError(null); }}
                  className="px-4 py-2 border border-stone-300 text-stone-700 rounded-lg text-xs font-semibold hover:bg-stone-50"
                >
                  Cancel
                </button>
                <button
                  type="submit"
                  className="px-4 py-2 bg-amber-700 hover:bg-amber-800 text-white rounded-lg text-xs font-semibold"
                >
                  Save Customer
                </button>
              </div>
            </form>
          </div>
        </div>
      )}

      {variantPickerGroup && (
        <VariantPickerModal
          group={variantPickerGroup}
          allowNegativeStock={allowNegativeStock}
          onClose={() => setVariantPickerGroup(null)}
          onPick={(product) => addToCart(product)}
        />
      )}

      {/* ================= MODAL: PRINT COMPLETED RECEIPT ================= */}
      {completedSale && (
        <ReceiptModal
          sale={completedSale}
          onClose={() => setCompletedSale(null)}
        />
      )}

      {/* ================= MODAL: INVOICE BARCODE LOOKUP, QUICK PAY & SALES RETURN ================= */}
      {showInvoiceLookupModal && (
        <InvoiceLookupModal
          initialSale={activeInvoiceForLookup}
          onClose={() => {
            setShowInvoiceLookupModal(false);
            setActiveInvoiceForLookup(null);
          }}
          onInvoiceUpdated={() => {
            fetchData();
          }}
        />
      )}

      {/* ================= MODAL: DAILY CASH REGISTER & SHIFT CLOSING ================= */}
      {showCashDrawerModal && (
        <CashDrawerModal
          branchId={user?.branch_id || currentBranch?.id || 1}
          onClose={() => setShowCashDrawerModal(false)}
          onShiftStatusChange={() => {
            fetchShiftData();
          }}
        />
      )}
      </div>
    </div>
  );
};
