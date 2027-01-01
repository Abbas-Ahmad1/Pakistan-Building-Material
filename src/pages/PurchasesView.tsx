import React, { useState, useEffect, useRef } from 'react';
import {
  ShoppingBag,
  Search,
  Plus,
  Trash2,
  CheckCircle2,
  AlertCircle,
  TrendingDown,
  RefreshCw,
  X,
  FileText,
  DollarSign,
  RotateCcw,
} from 'lucide-react';
import { apiRequest } from '../services/api';
import { Purchase, PurchaseItem, PurchaseReturnResult, ReturnableBatches, Supplier, Product } from '../types';
import { useAuth } from '../context/AuthContext';
import { idempotencyKeyFor, IdempotencyRef } from '../utils/idempotency';
import { formatMoneyTrim as fmt } from '../utils/format';


export const PurchasesView: React.FC = () => {
  const { user } = useAuth();
  const isAdmin = user?.role === 'ADMIN';
  const [purchases, setPurchases] = useState<any[]>([]);
  // GET /api/purchases summary: { total_orders, total_inward_value,
  // total_paid, total_due } (values may arrive as numeric strings).
  const [summary, setSummary] = useState<any>({
    total_orders: 0,
    total_inward_value: 0,
    total_paid: 0,
    total_due: 0,
  });
  const [pageError, setPageError] = useState<string | null>(null);
  const [successMessage, setSuccessMessage] = useState<string | null>(null);
  const [suppliers, setSuppliers] = useState<Supplier[]>([]);
  const [products, setProducts] = useState<Product[]>([]);
  const [isLoading, setIsLoading] = useState(true);
  const [search, setSearch] = useState('');
  // Item 16 pagination (tolerant): backend may send `total`; until then
  // hasMore = a full page came back, and appends dedupe by id so a
  // backend ignoring offset cannot duplicate rows.
  const PAGE_SIZE = 100;
  const [totalCount, setTotalCount] = useState<number | null>(null);
  const [hasMore, setHasMore] = useState(false);
  const [isLoadingMore, setIsLoadingMore] = useState(false);


  // New Purchase Inward Modal State
  const [showInwardModal, setShowInwardModal] = useState(false);
  const [selectedSupplierId, setSelectedSupplierId] = useState<number | ''>('');
  const [inwardItems, setInwardItems] = useState<
    {
      product_id: number;
      quantity: number;
      unit_cost: number;
      new_selling_price?: number;
      wholesale_selling_price?: number;
    }[]
  >([]);
  const [discountAmount, setDiscountAmount] = useState<number>(0);
  const [paidAmount, setPaidAmount] = useState<string>('');
  // Audit item 18: auto-fill paid amount from the bill total only until
  // the user types it by hand; item/discount changes after that must not
  // overwrite the amount actually paid to the supplier.
  const [paidAmountTouched, setPaidAmountTouched] = useState(false);
  // Upfront payment method, sent as payment_method. Default matches the
  // backend's previous silent default ('Bank Transfer'); choosing Cash
  // requires an open cash shift (backend enforces and reports it).
  const [upfrontPaymentMethod, setUpfrontPaymentMethod] = useState('Bank Transfer');
  // Pay an existing bill: POST /api/purchases/{id}/payments (ADMIN).
  const [payBill, setPayBill] = useState<any | null>(null);
  const [payBillAmount, setPayBillAmount] = useState('');
  const [payBillMethod, setPayBillMethod] = useState('Bank Transfer');
  const [payBillRef, setPayBillRef] = useState('');
  const [payBillNotes, setPayBillNotes] = useState('');
  const [payBillError, setPayBillError] = useState<string | null>(null);
  const [isPayingBill, setIsPayingBill] = useState(false);
  const payBillIdempotencyRef = useRef<IdempotencyRef>(null);
  const [notes, setNotes] = useState('');
  const [isSubmitting, setIsSubmitting] = useState(false);
  const [errorMessage, setErrorMessage] = useState<string | null>(null);

  // Single Bill Details Modal
  const [selectedPurchase, setSelectedPurchase] = useState<any | null>(null);
  const [isLoadingDetails, setIsLoadingDetails] = useState(false);

  // Purchase Return Modal State (ADMIN: POST /api/purchases/{id}/returns)
  const [returnPurchase, setReturnPurchase] = useState<Purchase | null>(null);
  const [returnQty, setReturnQty] = useState<Record<number, string>>({});
  // Stage 3: eligible batches for this bill + qty per batch row.
  const [returnBatches, setReturnBatches] = useState<ReturnableBatches | null>(null);
  const [batchReturnQty, setBatchReturnQty] = useState<Record<number, string>>({});
  const [isLoadingBatches, setIsLoadingBatches] = useState(false);
  const [returnReason, setReturnReason] = useState('');
  const [returnError, setReturnError] = useState<string | null>(null);
  const [returnResult, setReturnResult] = useState<string | null>(null);
  const [isSubmittingReturn, setIsSubmittingReturn] = useState(false);
  const purchaseIdempotencyRef = useRef<IdempotencyRef>(null);
  const returnIdempotencyRef = useRef<IdempotencyRef>(null);

  // Already-returned qty per purchase item: prefer an explicit
  // returned_quantity on the item, else sum the returns history.
  const alreadyReturnedFor = (purchase: Purchase, item: PurchaseItem): number => {
    if (item.returned_quantity != null) return Number(item.returned_quantity) || 0;
    let total = 0;
    for (const ret of purchase.returns || []) {
      for (const ri of ret.items || []) {
        const matches =
          ri.purchase_item_id != null
            ? Number(ri.purchase_item_id) === Number(item.id)
            : ri.product_id != null && item.product_id != null &&
              Number(ri.product_id) === Number(item.product_id);
        if (matches) {
          total += Number(ri.quantity ?? ri.returned_quantity ?? 0) || 0;
        }
      }
    }
    return total;
  };

  const purchasesSeqRef = useRef(0);
  const fetchData = async (append = false, keepLoaded = false) => {
    const seq = ++purchasesSeqRef.current;
    if (append) setIsLoadingMore(true); else setIsLoading(true);
    try {
      const [purchRes, supRes, prodRes] = await Promise.all([
        apiRequest<any[]>(
          // F-19: refresh keeps Load-More rows; filter/search resets.
          `/api/purchases?search=${encodeURIComponent(search)}&limit=${append ? PAGE_SIZE : keepLoaded ? Math.min(500, Math.max(PAGE_SIZE, purchases.length)) : PAGE_SIZE}&offset=${append ? purchases.length : 0}`
        ),
        // F-18: bounded supplier picker load (backend max 1000) with
        // a visible warning below if the directory is larger.
        apiRequest<Supplier[]>('/api/suppliers?limit=1000'),
        // L-11 bounded load: backend caps limit at 1000; the warning
        // below fires if the catalog is larger, so truncation is
        // never silent in the inward form.
        apiRequest<Product[]>('/api/products?limit=1000'),
      ]);
      if (seq !== purchasesSeqRef.current) return;

      const failures: string[] = [];
      if (purchRes.success && Array.isArray(purchRes.data)) {
        const merged = append
          ? [...purchases, ...purchRes.data.filter((r: any) => !purchases.some((x: any) => x.id === r.id))]
          : purchRes.data;
        setPurchases(merged);
        if (purchRes.summary) setSummary(purchRes.summary);
        const total = purchRes.total !== undefined && purchRes.total !== null ? Number(purchRes.total) : null;
        setTotalCount(total);
        setHasMore(total !== null ? merged.length < total : purchRes.data.length >= PAGE_SIZE && merged.length > (append ? purchases.length : 0));
      } else {
        failures.push(purchRes.message || 'Failed to load purchases.');
      }
      // Item 22: suppliers/products feed the inward form — a silent
      // failure there looks like "no suppliers/products exist".
      if (supRes.success && Array.isArray(supRes.data)) {
        setSuppliers(supRes.data);
        const supTotal = supRes.total !== undefined && supRes.total !== null ? Number(supRes.total) : null;
        if (supTotal !== null && supTotal > supRes.data.length) {
          failures.push(
            `Supplier list for the purchase form shows the first ${supRes.data.length} of ${supTotal} suppliers — a supplier beyond that will not appear in the dropdown.`
          );
        }
      } else failures.push(supRes.message || 'Suppliers could not be loaded for the purchase form.');
      if (prodRes.success && Array.isArray(prodRes.data)) {
        setProducts(prodRes.data);
        const prodTotal = prodRes.total !== undefined && prodRes.total !== null ? Number(prodRes.total) : null;
        if (prodTotal !== null && prodTotal > prodRes.data.length) {
          failures.push(
            `Product list for the purchase form shows the first ${prodRes.data.length} of ${prodTotal} products — a product beyond that will not appear in the dropdown.`
          );
        }
      } else failures.push(prodRes.message || 'Products could not be loaded for the purchase form.');
      setPageError(failures.length ? failures.join(' ') : null);
    } catch (err) {
      console.error('Error fetching purchases data:', err);
      setPageError(append ? 'Could not load more purchases. Loaded rows are unchanged.' : 'Failed to load purchases.');
    } finally {
      if (seq === purchasesSeqRef.current) {
        setIsLoading(false);
        setIsLoadingMore(false);
      }
    }
  };

  useEffect(() => {
    fetchData();
  }, []);

  const handleSearchSubmit = (e: React.FormEvent) => {
    e.preventDefault();
    fetchData();
  };

  // Add line item to inward modal
  const addLineItem = () => {
    if (products.length === 0) return;
    const firstProd = products[0];
    setInwardItems((prev) => [
      ...prev,
      {
        product_id: firstProd.id,
        quantity: 1,
        unit_cost: firstProd.purchase_price,
        new_selling_price: firstProd.selling_price,
        wholesale_selling_price: firstProd.wholesale_price || undefined,
      },
    ]);
  };

  const updateLineItem = (index: number, field: string, value: any) => {
    setInwardItems((prev) =>
      prev.map((item, i) => {
        if (i === index) {
          const updated = { ...item, [field]: value };
          // If changing product_id, autofill default unit_cost and selling price
          if (field === 'product_id') {
            const p = products.find((prod) => prod.id === Number(value));
            if (p) {
              updated.unit_cost = p.purchase_price;
              updated.new_selling_price = p.selling_price;
              updated.wholesale_selling_price = p.wholesale_price || undefined;
            }
          }
          // If changing unit_cost, recalculate suggested selling price
          if (field === 'unit_cost') {
            const p = products.find((prod) => prod.id === updated.product_id);
            const cost = Number(value) || 0;
            if (p && (p.auto_price_update || p.pricing_mode !== 'FIXED')) {
              if (p.pricing_mode === 'MARKUP' && p.markup_percentage) {
                updated.new_selling_price = Math.round(cost * (1 + p.markup_percentage / 100));
              } else if (p.pricing_mode === 'MARGIN' && p.margin_percentage && p.margin_percentage < 100) {
                updated.new_selling_price = Math.round(cost / (1 - p.margin_percentage / 100));
              }
            }
          }
          return updated;
        }
        return item;
      })
    );
  };

  const removeLineItem = (index: number) => {
    setInwardItems((prev) => prev.filter((_, i) => i !== index));
  };

  // S-24: one merge + one total, shared by the modal figures and
  // the submitted payload, in the backend's exact arithmetic
  // (PurchasesController::store): duplicate lines merge only at
  // the SAME product and SAME unit cost to 4dp (the old key rounded
  // cost to 2dp, so Rs. 10.001 and Rs. 10.004 merged at the first
  // cost and the sent total differed from the shown total), each
  // merged line rounds to cents once, subtotal is the sum of line
  // cents, grand = subtotal - discount (no tax in this form).
  const mergedInwardItems = (() => {
    const byKey = new Map<string, (typeof inwardItems)[number]>();
    for (const item of inwardItems) {
      const key = `${item.product_id}:${Math.round((Number(item.unit_cost) || 0) * 10000)}`;
      const existing = byKey.get(key);
      if (!existing) {
        byKey.set(key, { ...item, quantity: Math.round((Number(item.quantity) || 0) * 100) / 100 });
      } else {
        existing.quantity =
          Math.round((existing.quantity + (Number(item.quantity) || 0)) * 100) / 100;
        if (item.new_selling_price !== undefined) existing.new_selling_price = item.new_selling_price;
        if (item.wholesale_selling_price !== undefined) existing.wholesale_selling_price = item.wholesale_selling_price;
      }
    }
    return Array.from(byKey.values());
  })();
  const lineCents = (item: (typeof inwardItems)[number]) =>
    Math.round((Number(item.quantity) || 0) * (Number(item.unit_cost) || 0) * 100);
  const modalSubtotalCents = mergedInwardItems.reduce((sum, item) => sum + lineCents(item), 0);
  const modalSubtotal = modalSubtotalCents / 100;
  const discountCents = Math.round((Number(discountAmount) || 0) * 100);
  const modalGrandTotal = Math.max(0, modalSubtotalCents - discountCents) / 100;

  // Auto-sync paid amount default until manually edited (item 18).
  useEffect(() => {
    if (showInwardModal && !paidAmountTouched) {
      setPaidAmount(modalGrandTotal.toString());
    }
  }, [modalGrandTotal, showInwardModal, paidAmountTouched]);

  // Submit Inward Bill
  const handleSubmitInward = async (e: React.FormEvent) => {
    e.preventDefault();
    if (isSubmitting) return;
    setErrorMessage(null);

    if (!selectedSupplierId) {
      setErrorMessage('Please select a supplier.');
      return;
    }

    if (inwardItems.length === 0) {
      setErrorMessage('Please add at least one stock item.');
      return;
    }

    // S-24 validation mirroring the backend, so the shown total is
    // the sent total: qty 2dp > 0, unit cost 4dp >= 0, discount and
    // paid 2dp, discount/paid never above the grand total.
    const isDp = (v: number, dp: number) =>
      Number.isFinite(v) && Math.abs(v * 10 ** dp - Math.round(v * 10 ** dp)) < 1e-6;
    for (const item of inwardItems) {
      if (!(Number(item.quantity) > 0) || !isDp(Number(item.quantity), 2)) {
        setErrorMessage('Each quantity must be greater than zero with at most 2 decimal places.');
        return;
      }
      if (!(Number(item.unit_cost) >= 0) || !isDp(Number(item.unit_cost), 4)) {
        setErrorMessage('Each cost rate must be zero or more with at most 4 decimal places.');
        return;
      }
    }
    if (!(Number(discountAmount) >= 0) || !isDp(Number(discountAmount) || 0, 2)) {
      setErrorMessage('Supplier discount must be an amount of zero or more with at most 2 decimal places.');
      return;
    }
    if (discountCents > modalSubtotalCents) {
      setErrorMessage('Discount cannot exceed the purchase total.');
      return;
    }
    if (!(Number(paidAmount) >= 0) || !isDp(Number(paidAmount) || 0, 2)) {
      setErrorMessage('Amount paid must be an amount of zero or more with at most 2 decimal places.');
      return;
    }
    if (Math.round((Number(paidAmount) || 0) * 100) > Math.round(modalGrandTotal * 100)) {
      setErrorMessage('Paid amount cannot exceed the purchase total.');
      return;
    }
    const mergedItems = mergedInwardItems;

    setIsSubmitting(true);
    try {
      const purchasePayload = {
        supplier_id: Number(selectedSupplierId),
        items: mergedItems,
        discount_amount: Number(discountAmount) || 0,
        paid_amount: Number(paidAmount) || 0,
        payment_method: upfrontPaymentMethod,
        notes,
      };
      const res = await apiRequest<{ success: boolean; message: string }>('/api/purchases', {
        method: 'POST',
        headers: {
          'Idempotency-Key': idempotencyKeyFor(purchaseIdempotencyRef, purchasePayload, 'purchase'),
        },
        body: JSON.stringify(purchasePayload),
      });

      if (res.success) {
        purchaseIdempotencyRef.current = null;
        setShowInwardModal(false);
        setPaidAmount('');
        setPaidAmountTouched(false);
        setUpfrontPaymentMethod('Bank Transfer');
        setDiscountAmount(0);
        setInwardItems([]);
        setSelectedSupplierId('');
        setNotes('');
        fetchData(false, true);
      } else {
        setErrorMessage(res.message || 'Failed to record purchase.');
      }
    } catch (err: any) {
      setErrorMessage(err.message || 'Failed to record purchase.');
    } finally {
      setIsSubmitting(false);
    }
  };

  const openPayBill = (po: any) => {
    payBillIdempotencyRef.current = null; // fresh form, fresh key on submit
    setPayBillError(null);
    setPayBillAmount(Number(po.due_amount) > 0 ? String(Number(po.due_amount)) : '');
    setPayBillMethod('Bank Transfer');
    setPayBillRef('');
    setPayBillNotes('');
    setPayBill(po);
  };

  const handlePayBillSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!payBill || isPayingBill) return;
    const amount = Number(payBillAmount);
    if (!(amount > 0)) {
      setPayBillError('Payment amount must be greater than zero.');
      return;
    }
    setIsPayingBill(true);
    setPayBillError(null);
    try {
      const payPayload = {
        amount,
        payment_method: payBillMethod,
        reference_no: payBillRef.trim() || undefined,
        notes: payBillNotes.trim() || undefined,
      };
      const res = await apiRequest(`/api/purchases/${payBill.id}/payments`, {
        method: 'POST',
        headers: {
          'Idempotency-Key': idempotencyKeyFor(
            payBillIdempotencyRef,
            { purchase_id: payBill.id, ...payPayload },
            'purchase-payment'
          ),
        },
        body: JSON.stringify(payPayload),
      });
      if (res.success) {
        payBillIdempotencyRef.current = null;
        setSuccessMessage(res.message || 'Purchase bill payment recorded successfully!');
        setPayBill(null);
        fetchData(false, true);
      } else {
        setPayBillError(res.message || 'Failed to record purchase payment.');
      }
    } catch (err: any) {
      setPayBillError(err.message || 'Failed to record purchase payment.');
    } finally {
      setIsPayingBill(false);
    }
  };

  // View Bill Details
  const openPurchaseDetails = async (id: number) => {
    setIsLoadingDetails(true);
    try {
      const res = await apiRequest<any>(`/api/purchases/${id}`);
      if (res.success && res.data) {
        setSelectedPurchase(res.data);
        setPageError(null);
      } else {
        setPageError(res.message || 'Failed to load purchase details.');
      }
    } catch (err) {
      console.error('Error fetching purchase details:', err);
      setPageError('Failed to load purchase details.');
    } finally {
      setIsLoadingDetails(false);
    }
  };

  const openReturnModal = async (id: number) => {
    returnIdempotencyRef.current = null; // fresh attempt, fresh key on submit
    setIsLoadingDetails(true);
    setReturnError(null);
    setReturnResult(null);
    setReturnReason('');
    setReturnQty({});
    setReturnBatches(null);
    setBatchReturnQty({});
    try {
      const res = await apiRequest<Purchase>(`/api/purchases/${id}`);
      if (res.success && res.data) {
        setReturnPurchase(res.data);
        setPageError(null);
        setIsLoadingBatches(true);
        const batchRes = await apiRequest<ReturnableBatches>(
          `/api/purchases/${id}/returnable-batches`
        );
        setIsLoadingBatches(false);
        if (batchRes.success && batchRes.data) {
          setReturnBatches(batchRes.data);
        } else {
          setReturnError(
            batchRes.message || 'Eligible batches could not be loaded for this bill.'
          );
        }
      } else {
        setPageError(res.message || 'Failed to load purchase details.');
      }
    } catch (err: any) {
      console.error('Error loading purchase for return:', err);
      setPageError('Failed to load purchase details.');
    } finally {
      setIsLoadingDetails(false);
    }
  };

  const handleReturnSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!returnPurchase || isSubmittingReturn) return;
    setReturnError(null);
    setReturnResult(null);

    if (!returnReason.trim()) {
      setReturnError('Return reason is required.');
      return;
    }
    const items: { purchase_item_id: number; batch_id?: number; quantity: number }[] = [];
    // Stage 3: when eligible batches are loaded, return per selected
    // batch row; the backend reduces only that batch.
    if (returnBatches) {
      for (const item of returnBatches.items || []) {
        let itemTotal = 0;
        for (const batch of item.batches || []) {
          const qty = Number(batchReturnQty[batch.batch_id] || 0);
          if (!qty || qty <= 0) continue;
          if (qty > Number(batch.remaining_quantity || 0)) {
            setReturnError(
              `Return quantity for batch ${batch.batch_number} cannot exceed its remaining quantity ${batch.remaining_quantity}.`
            );
            return;
          }
          itemTotal += qty;
          items.push({
            purchase_item_id: item.purchase_item_id,
            batch_id: batch.batch_id,
            quantity: qty,
          });
        }
        if (itemTotal > Number(item.returnable_quantity || 0)) {
          setReturnError(
            `Total return quantity for "${item.product_name || `Item #${item.purchase_item_id}`}" cannot exceed ${item.returnable_quantity} (purchased minus already returned).`
          );
          return;
        }
      }
      if (items.length === 0) {
        setReturnError('Enter a return quantity greater than 0 for at least one batch.');
        return;
      }
    }
    for (const item of returnBatches ? [] : returnPurchase.items || []) {
      const qty = Number(returnQty[item.id] || 0);
      if (!qty || qty <= 0) continue;
      const maxReturnable = Math.max(
        0,
        Number(item.quantity || 0) - alreadyReturnedFor(returnPurchase, item)
      );
      if (qty > maxReturnable) {
        setReturnError(
          `Return quantity for "${item.product_name || `Item #${item.id}`}" cannot exceed ${maxReturnable} (purchased minus already returned).`
        );
        return;
      }
      items.push({ purchase_item_id: item.id, quantity: qty });
    }
    if (items.length === 0) {
      setReturnError('Enter a return quantity greater than 0 for at least one item.');
      return;
    }

    setIsSubmittingReturn(true);
    try {
      const returnPayload = { reason: returnReason.trim(), items };
      const res = await apiRequest<PurchaseReturnResult>(
        `/api/purchases/${returnPurchase.id}/returns`,
        {
          method: 'POST',
          headers: {
            'Idempotency-Key': idempotencyKeyFor(
              returnIdempotencyRef,
              { purchase_id: returnPurchase.id, ...returnPayload },
              'purchase-return'
            ),
          },
          body: JSON.stringify(returnPayload),
        }
      );
      if (res.success && res.data) {
        const msg =
          `Return ${res.data.return_number} recorded. Total: Rs. ${fmt(res.data.total_amount)}, ` +
          `credit applied to payable: Rs. ${fmt(res.data.credit_applied)}` +
          (Number(res.data.advance_amount || 0) > 0
            ? `, advance: Rs. ${fmt(res.data.advance_amount)}`
            : '') +
          `. New payable balance: Rs. ${fmt(res.data.new_payable_balance)}.`;
        // Success: a further return in this modal is a new attempt.
        returnIdempotencyRef.current = null; // fresh attempt, fresh key on submit
        setReturnResult(msg);
        setSuccessMessage(msg);
        setReturnQty({});
        setBatchReturnQty({});
        setReturnReason('');
        fetchData(false, true);
        // Refresh the detail in the modal (and the details modal if open).
        const batchRefresh = await apiRequest<ReturnableBatches>(
          `/api/purchases/${returnPurchase.id}/returnable-batches`
        );
        if (batchRefresh.success && batchRefresh.data) {
          setReturnBatches(batchRefresh.data);
        }
        const detail = await apiRequest<Purchase>(`/api/purchases/${returnPurchase.id}`);
        if (detail.success && detail.data) {
          setReturnPurchase(detail.data);
          if (selectedPurchase?.id === returnPurchase.id) {
            setSelectedPurchase(detail.data);
          }
        } else {
          setReturnError(
            detail.message || 'Return recorded, but purchase details could not be refreshed.'
          );
        }
      } else {
        setReturnError(res.message || 'Purchase return could not be recorded. Please try again.');
      }
    } catch (err: any) {
      console.error('Error recording purchase return:', err);
      setReturnError(err?.message || 'Purchase return could not be recorded. Please try again.');
    } finally {
      setIsSubmittingReturn(false);
    }
  };

  return (
    <div className="flex-1 p-3 sm:p-6 lg:p-8 bg-stone-50 overflow-y-auto space-y-6">
      {/* Header */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
          <h1 className="text-xl lg:text-2xl font-black text-stone-900 tracking-tight">
            Purchases & Stock Inward (Maal Aamad)
          </h1>
          <p className="text-xs text-stone-600 mt-0.5">
            Log supplier deliveries, inventory restock, factory purchase prices, and vendor billing.
          </p>
        </div>

        <button
          type="button"
          onClick={() => {
            purchaseIdempotencyRef.current = null; // fresh form, fresh key on submit
            // New bill: paid amount auto-fills again until typed by hand.
            setPaidAmountTouched(false);
            if (inwardItems.length === 0) {
              // Fresh bill (previous one completed/cleared): the last
              // bill's discount and paid amount must not carry over.
              setDiscountAmount(0);
              setPaidAmount('');
              setErrorMessage(null);
            }
            setShowInwardModal(true);
            if (inwardItems.length === 0 && products.length > 0) {
              setInwardItems([
                {
                  product_id: products[0].id,
                  quantity: 10,
                  unit_cost: products[0].purchase_price,
                  new_selling_price: products[0].selling_price,
                  wholesale_selling_price: products[0].wholesale_price || undefined,
                },
              ]);
            }
          }}
          className="inline-flex items-center space-x-1.5 px-3.5 py-2 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg text-xs font-bold shadow-xs transition-colors"
        >
          <Plus className="w-4 h-4" />
          <span>Record Stock Inward Bill</span>
        </button>
      </div>

      {successMessage && (
        <div className="p-3.5 rounded-lg bg-emerald-50 border border-emerald-200 text-emerald-800 text-xs font-semibold flex items-center space-x-2">
          <CheckCircle2 className="w-4 h-4 shrink-0" />
          <span className="flex-1">{successMessage}</span>
          <button type="button" onClick={() => setSuccessMessage(null)} className="opacity-60 hover:opacity-100">
            <X className="w-3.5 h-3.5" />
          </button>
        </div>
      )}

      {pageError && (
        <div className="p-3.5 rounded-lg bg-red-50 border border-red-200 text-red-800 text-xs font-semibold flex items-center space-x-2">
          <AlertCircle className="w-4 h-4 shrink-0" />
          <span>{pageError}</span>
        </div>
      )}

      {isLoadingDetails && (
        <div className="p-3 rounded-lg bg-amber-50 border border-amber-200 text-amber-900 text-xs font-semibold" role="status" aria-live="polite">
          Loading purchase bill details...
        </div>
      )}

      {/* KPI Cards */}
      <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
        <div className="p-4 bg-white rounded-xl border border-stone-200 shadow-xs">
          <div className="flex items-center justify-between">
            <span className="text-xs font-bold text-stone-500 uppercase tracking-wider">Total Purchase Bills</span>
            <ShoppingBag className="w-4 h-4 text-amber-600" />
          </div>
          <div className="mt-2 text-2xl font-black text-stone-900">{Number(summary.total_orders) || 0}</div>
          <span className="text-[11px] text-stone-500">Inward deliveries recorded</span>
        </div>

        <div className="p-4 bg-white rounded-xl border border-stone-200 shadow-xs">
          <div className="flex items-center justify-between">
            <span className="text-xs font-bold text-stone-500 uppercase tracking-wider">Total Stock Value Purchased</span>
            <TrendingDown className="w-4 h-4 text-stone-600" />
          </div>
          <div className="mt-2 text-2xl font-black text-stone-900">
            Rs. {(Number(summary.total_inward_value) || 0).toLocaleString()}
          </div>
          <span className="text-[11px] text-stone-500">Total factory billing cost</span>
        </div>

        <div className="p-4 bg-white rounded-xl border border-stone-200 shadow-xs">
          <div className="flex items-center justify-between">
            <span className="text-xs font-bold text-stone-500 uppercase tracking-wider">Total Paid to Vendors</span>
            <CheckCircle2 className="w-4 h-4 text-emerald-600" />
          </div>
          <div className="mt-2 text-2xl font-black text-emerald-700">
            Rs. {(Number(summary.total_paid) || 0).toLocaleString()}
          </div>
          <span className="text-[11px] text-stone-500">Settled via cash/bank</span>
        </div>

        <div className="p-4 bg-white rounded-xl border border-stone-200 shadow-xs">
          <div className="flex items-center justify-between">
            <span className="text-xs font-bold text-stone-500 uppercase tracking-wider">Remaining Vendor Payable</span>
            <AlertCircle className="w-4 h-4 text-rose-600" />
          </div>
          <div className="mt-2 text-2xl font-black text-rose-700">
            Rs. {(Number(summary.total_due) || 0).toLocaleString()}
          </div>
          <span className="text-[11px] text-stone-500">Unsettled purchase dues</span>
        </div>
      </div>

      {/* Search Bar */}
      <div className="bg-white p-4 rounded-xl border border-stone-200 shadow-xs flex items-center">
        <form onSubmit={handleSearchSubmit} className="relative flex-1">
          <Search className="w-4 h-4 absolute left-3 top-1/2 -translate-y-1/2 text-stone-400" />
          <input
            type="text"
            placeholder="Search by purchase bill number (e.g. PO-2026-1001) or supplier name..."
            aria-label="Search by purchase bill number (e.g. PO-2026-1001) or supplier name"
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            className="w-full pl-9 pr-4 py-2 bg-stone-50 border border-stone-200 rounded-lg text-xs focus:outline-none focus:ring-1 focus:ring-amber-500 focus:bg-white"
          />
        </form>
      </div>

      {/* Purchases Table */}
      <div className="bg-white rounded-xl border border-stone-200 shadow-xs overflow-hidden">
        <div className="overflow-x-auto">
          <table className="w-full text-left border-collapse text-xs">
            <thead>
              <tr className="bg-stone-50 text-stone-600 font-bold uppercase border-b border-stone-200 text-[11px] tracking-wider">
                <th className="py-3 px-4">PO / Bill #</th>
                <th className="py-3 px-4">Date & Time</th>
                <th className="py-3 px-4">Supplier / Factory</th>
                <th className="py-3 px-4 text-center">Items Inward</th>
                <th className="py-3 px-4 text-right">Bill Total</th>
                <th className="py-3 px-4 text-right">Paid Amount</th>
                <th className="py-3 px-4 text-right">Balance Due</th>
                <th className="py-3 px-4 text-center">Status</th>
                <th className="py-3 px-4 text-center">Actions</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-stone-200">
              {isLoading ? (
                <tr>
                  <td colSpan={9} className="py-12 text-center text-stone-400">
                    <RefreshCw className="w-6 h-6 animate-spin mx-auto mb-2 text-amber-600" />
                    Loading purchases...
                  </td>
                </tr>
              ) : purchases.length === 0 ? (
                <tr>
                  <td colSpan={9} className="py-12 text-center text-stone-400">
                    <ShoppingBag className="w-8 h-8 mx-auto mb-2 text-stone-300" />
                    No purchase inward bills found.
                  </td>
                </tr>
              ) : (
                purchases.map((po) => (
                  <tr key={po.id} className="hover:bg-stone-50/70 transition-colors">
                    <td className="py-3 px-4 font-mono font-bold text-stone-900">
                      {po.purchase_number}
                    </td>

                    <td className="py-3 px-4 text-stone-600 whitespace-nowrap">
                      {new Date(po.purchase_date).toLocaleDateString('en-PK', {
                        day: '2-digit',
                        month: 'short',
                        year: 'numeric',
                      })}
                    </td>

                    <td className="py-3 px-4">
                      <div className="font-bold text-stone-900">{po.supplier_company || po.supplier_contact || '-'}</div>
                      <span className="text-[11px] text-stone-500">Contact: {po.supplier_contact || '-'}</span>
                    </td>

                    <td className="py-3 px-4 text-center font-medium text-stone-600">
                      {po.items_count || 1}
                    </td>

                    <td className="py-3 px-4 text-right font-black text-stone-900">
                      Rs. {(Number(po.grand_total) || 0).toLocaleString()}
                    </td>

                    <td className="py-3 px-4 text-right font-semibold text-emerald-700">
                      Rs. {(Number(po.paid_amount) || 0).toLocaleString()}
                    </td>

                    <td className="py-3 px-4 text-right font-bold text-rose-700">
                      {Number(po.due_amount) > 0 ? `Rs. ${(Number(po.due_amount) || 0).toLocaleString()}` : '-'}
                    </td>

                    <td className="py-3 px-4 text-center">
                      <span
                        className={`inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-bold ${
                          po.payment_status === 'PAID'
                            ? 'bg-emerald-100 text-emerald-800'
                            : po.payment_status === 'PARTIAL'
                            ? 'bg-amber-100 text-amber-800'
                            : 'bg-rose-100 text-rose-800'
                        }`}
                      >
                        {po.payment_status}
                      </span>
                    </td>

                    <td className="py-3 px-4 text-center">
                      <div className="flex items-center justify-center space-x-1">
                        <button
                          type="button"
                          onClick={() => openPurchaseDetails(po.id)}
                          className="p-2 bg-stone-100 hover:bg-stone-200 text-stone-700 rounded-lg transition-colors inline-flex items-center space-x-1"
                          title="View Bill Details"
                        >
                          <FileText className="w-3.5 h-3.5" />
                          <span className="text-[11px] font-semibold">Details</span>
                        </button>
                        {isAdmin && Number(po.due_amount) > 0 && (
                        <button
                          type="button"
                          onClick={() => openPayBill(po)}
                          className="p-2 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg transition-colors inline-flex items-center space-x-1"
                          title="Record payment against this bill"
                        >
                          <DollarSign className="w-3.5 h-3.5" />
                          <span className="text-[11px] font-semibold">Pay</span>
                        </button>
                        )}
                        {isAdmin && (
                        <button
                          type="button"
                          onClick={() => openReturnModal(po.id)}
                          className="p-2 bg-rose-50 hover:bg-rose-100 text-rose-700 border border-rose-200/60 rounded-lg transition-colors inline-flex items-center space-x-1"
                          title="Return Stock to Supplier"
                        >
                          <RotateCcw className="w-3.5 h-3.5" />
                          <span className="text-[11px] font-semibold">Return</span>
                        </button>
                        )}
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
          Showing <strong className="text-stone-800">{purchases.length}</strong> of{' '}
          <strong className="text-stone-800">
            {totalCount !== null ? totalCount : hasMore ? `${purchases.length}+` : purchases.length}
          </strong> purchase bills loaded
        </span>
        {hasMore && (
          <button type="button" onClick={() => fetchData(true)} disabled={isLoadingMore} className="inline-flex items-center space-x-1.5 px-4 py-2 bg-amber-700 hover:bg-amber-800 disabled:opacity-50 text-white rounded-lg text-xs font-bold shadow-xs transition-colors">
            <RefreshCw className={`w-3.5 h-3.5 ${isLoadingMore ? 'animate-spin' : ''}`} />
            <span>{isLoadingMore ? 'Loading...' : 'Load More'}</span>
          </button>
        )}
      </div>

      {/* ================= MODAL: RECORD STOCK INWARD BILL ================= */}
      {showInwardModal && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-stone-900/60 backdrop-blur-xs p-4">
          <div className="bg-white rounded-xl shadow-2xl max-w-3xl w-full max-h-[90vh] flex flex-col overflow-hidden">
            <div className="p-4 bg-stone-900 text-white flex justify-between items-center shrink-0">
              <div className="flex items-center space-x-2">
                <ShoppingBag className="w-5 h-5 text-amber-500" />
                <h3 className="font-bold text-sm">Record Stock Inward (Stock Restock Bill)</h3>
              </div>
              <button
                type="button"
                onClick={() => setShowInwardModal(false)}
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

            <form onSubmit={handleSubmitInward} className="flex-1 overflow-y-auto p-6 space-y-4">
              {/* Supplier Dropdown */}
              <div>
                <label className="block text-xs font-bold text-stone-700 mb-1">
                  Select Supplier / Distributor *
                </label>
                <select
                  required
                  value={selectedSupplierId}
                  onChange={(e) => setSelectedSupplierId(Number(e.target.value))}
                  className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs font-semibold focus:ring-1 focus:ring-amber-500"
                >
                  <option value="">-- Choose Vendor --</option>
                  {suppliers.map((s) => (
                    <option key={s.id} value={s.id}>
                      {s.company || s.name} {s.payable_balance > 0 ? `(Payable: Rs. ${s.payable_balance.toLocaleString()})` : ''}
                    </option>
                  ))}
                </select>
              </div>

              {/* Items List */}
              <div className="space-y-2">
                <div className="flex justify-between items-center">
                  <label className="block text-xs font-bold text-stone-700">
                    Received Products & Purchase Rates
                  </label>
                  <button
                    type="button"
                    onClick={addLineItem}
                    className="px-2.5 py-1 bg-amber-700 hover:bg-amber-800 text-white rounded text-xs font-bold flex items-center space-x-1"
                  >
                    <Plus className="w-3.5 h-3.5" />
                    <span>Add Item</span>
                  </button>
                </div>

                <div className="space-y-3">
                  {inwardItems.map((item, idx) => {
                    const currentProd = products.find((p) => p.id === item.product_id);
                    const prevCost = currentProd?.purchase_price ?? 0;
                    const costShift = prevCost > 0 ? ((item.unit_cost - prevCost) / prevCost) * 100 : 0;
                    const hasCostShift = prevCost > 0 && Math.abs(costShift) > 0.01;

                    return (
                      <div
                        key={idx}
                        className="p-3 bg-stone-50 border border-stone-200 rounded-lg space-y-2 text-xs"
                      >
                        <div className="grid grid-cols-12 gap-2 items-center">
                          <div className="col-span-12 sm:col-span-5">
                            <label className="block text-[11px] text-stone-500 mb-0.5">Product</label>
                            <select
                              value={item.product_id}
                              onChange={(e) => updateLineItem(idx, 'product_id', Number(e.target.value))}
                              className="w-full p-1.5 border border-stone-300 rounded text-xs font-medium bg-white"
                            >
                              {products.map((p) => (
                                <option key={p.id} value={p.id}>
                                  {p.name} (Stock: {p.current_stock} {p.unit} | Cost: Rs. {p.purchase_price})
                                </option>
                              ))}
                            </select>
                          </div>

                          <div className="col-span-4 sm:col-span-2">
                            <label className="block text-[11px] text-stone-500 mb-0.5">
                              Qty ({currentProd?.unit || 'Unit'})
                            </label>
                            <input
                              type="number"
                              inputMode="decimal"
                              step="any"
                              min="0"
                              value={item.quantity}
                              onChange={(e) => updateLineItem(idx, 'quantity', Number(e.target.value))}
                              className="w-full p-1.5 border border-stone-300 rounded font-bold bg-white"
                            />
                          </div>

                          <div className="col-span-4 sm:col-span-2">
                            <label className="block text-[11px] text-stone-500 mb-0.5">Cost Rate (Rs.)</label>
                            <input
                              type="number"
                              inputMode="decimal"
                              step="any"
                              min="0"
                              value={item.unit_cost}
                              onChange={(e) => updateLineItem(idx, 'unit_cost', Number(e.target.value))}
                              className="w-full p-1.5 border border-stone-300 rounded font-bold bg-white"
                            />
                          </div>

                          <div className="col-span-3 sm:col-span-2 text-right">
                            <span className="block text-[11px] text-stone-500 mb-0.5">Line Total</span>
                            <span className="font-bold text-stone-900">
                              Rs. {(Math.round(item.quantity * item.unit_cost * 100) / 100).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}
                            </span>
                          </div>

                          <div className="col-span-1 text-center">
                            <button
                              type="button"
                              onClick={() => removeLineItem(idx)}
                              className="p-2 text-stone-400 hover:text-rose-600"
                            >
                              <Trash2 className="w-4 h-4" />
                            </button>
                          </div>
                        </div>

                        {/* Pricing Context & Dynamic Auto-Update Row */}
                        <div className="pt-2 border-t border-stone-200/80 flex flex-wrap items-center justify-between gap-2 text-[11px]">
                          <div className="flex items-center space-x-2">
                            <span className="text-stone-500">
                              Previous Cost: <strong className="font-mono text-stone-700">Rs. {prevCost.toLocaleString()}</strong>
                            </span>
                            {hasCostShift && (
                              <span
                                className={`px-1.5 py-0.5 rounded font-mono font-bold text-[11px] ${
                                  costShift > 0
                                    ? 'bg-rose-100 text-rose-800'
                                    : 'bg-emerald-100 text-emerald-800'
                                }`}
                              >
                                {costShift > 0 ? `+${costShift.toFixed(1)}% Increase` : `${costShift.toFixed(1)}% Decrease`}
                              </span>
                            )}
                            {currentProd?.auto_price_update ? (
                              <span className="bg-amber-100 text-amber-900 font-bold px-1.5 py-0.5 rounded text-[11px]">
                                ⚡ Auto-Price ({currentProd.pricing_mode || 'MARKUP'})
                              </span>
                            ) : null}
                          </div>

                          <div className="flex items-center space-x-1.5">
                            <label className="text-stone-500 text-[11px]">Batch Retail Price (Rs.):</label>
                            <input
                              type="number"
                              min="0"
                              value={item.new_selling_price || ''}
                              onChange={(e) => updateLineItem(idx, 'new_selling_price', Number(e.target.value))}
                              placeholder={currentProd ? String(currentProd.selling_price) : '0'}
                              className="w-24 p-1 border border-stone-300 rounded font-bold font-mono text-amber-950 bg-white text-right text-xs"
                            />
                          </div>
                          <div className="flex items-center space-x-1.5">
                            <label className="text-stone-500 text-[11px]">Batch Wholesale Price (Rs.):</label>
                            <input
                              type="number"
                              min="0"
                              value={item.wholesale_selling_price || ''}
                              onChange={(e) => updateLineItem(idx, 'wholesale_selling_price', Number(e.target.value))}
                              placeholder={currentProd ? String(currentProd.wholesale_price || currentProd.selling_price) : '0'}
                              className="w-24 p-1 border border-stone-300 rounded font-bold font-mono text-amber-950 bg-white text-right text-xs"
                            />
                          </div>
                        </div>
                        <p className="text-[11px] text-stone-500">
                          These prices apply only to this purchase batch. Older stock keeps selling at its own batch price.
                        </p>
                      </div>
                    );
                  })}
                </div>
              </div>

              {/* Bottom Calculations */}
              <div className="p-4 bg-stone-100 rounded-lg space-y-2 text-xs">
                <div className="flex justify-between">
                  <span>Subtotal:</span>
                  <span className="font-bold text-stone-900">Rs. {modalSubtotal.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}</span>
                </div>

                <div className="flex items-center justify-between">
                  <span>Supplier Discount (Rs.):</span>
                  <input
                    type="number"
                    min="0"
                    placeholder="0"
                    value={discountAmount || ''}
                    onChange={(e) => setDiscountAmount(Number(e.target.value))}
                    className="w-28 text-right p-1 border border-stone-300 rounded"
                  />
                </div>

                <div className="flex justify-between text-sm font-black text-stone-900 pt-1 border-t border-stone-300">
                  <span>Grand Total:</span>
                  <span className="text-emerald-700">Rs. {modalGrandTotal.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}</span>
                </div>

                <div className="grid grid-cols-1 sm:grid-cols-3 gap-4 pt-2">
                  <div>
                    <label className="block text-[11px] uppercase font-bold text-stone-600 mb-0.5">
                      Amount Paid Upfront (Rs.)
                    </label>
                    <input
                      type="number"
                      min="0"
                      value={paidAmount}
                      onChange={(e) => {
                        setPaidAmountTouched(true);
                        setPaidAmount(e.target.value);
                      }}
                      className="w-full p-1.5 border border-stone-300 rounded font-bold"
                    />
                  </div>

                  <div>
                    <label className="block text-[11px] uppercase font-bold text-stone-600 mb-0.5">
                      Upfront Payment Method
                    </label>
                    <select
                      value={upfrontPaymentMethod}
                      onChange={(e) => setUpfrontPaymentMethod(e.target.value)}
                      disabled={!(Number(paidAmount) > 0)}
                      className="w-full p-1.5 border border-stone-300 rounded font-bold bg-white disabled:opacity-50"
                    >
                      <option value="Cash">Cash</option>
                      <option value="Bank Transfer">Bank Transfer</option>
                      <option value="Card">Card</option>
                      <option value="EasyPaisa/JazzCash">EasyPaisa / JazzCash</option>
                      <option value="Cheque">Cheque</option>
                    </select>
                    {upfrontPaymentMethod === 'Cash' && Number(paidAmount) > 0 && (
                      <span className="block text-[11px] text-stone-500 mt-0.5">
                        Cash payment needs an open cash shift.
                      </span>
                    )}
                  </div>

                  <div>
                    <span className="block text-[11px] uppercase font-bold text-stone-600 mb-0.5">
                      Remaining Payable Due
                    </span>
                    <div className="p-2 bg-rose-50 border border-rose-200 rounded font-black text-rose-700">
                      Rs. {Math.max(0, modalGrandTotal - (Number(paidAmount) || 0)).toLocaleString()}
                    </div>
                  </div>
                </div>
              </div>

              <div>
                <label className="block text-xs font-semibold text-stone-700 mb-1">
                  Delivery Notes / Gate Pass Ref
                </label>
                <input
                  type="text"
                  placeholder="e.g. Received via Bilty #4012 on Shahdara depot"
                  value={notes}
                  onChange={(e) => setNotes(e.target.value)}
                  className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs"
                />
              </div>

              <div className="flex justify-end space-x-2 pt-3 border-t border-stone-200">
                <button
                  type="button"
                  onClick={() => setShowInwardModal(false)}
                  className="px-4 py-2 border border-stone-300 text-stone-700 rounded-lg text-xs font-semibold hover:bg-stone-50"
                >
                  Cancel
                </button>
                <button
                  type="submit"
                  disabled={isSubmitting}
                  className="px-5 py-2 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg text-xs font-bold transition-colors"
                >
                  {isSubmitting ? 'Updating Inventory...' : 'Confirm Stock Inward'}
                </button>
              </div>
            </form>
          </div>
        </div>
      )}

      {/* ================= MODAL: PAY PURCHASE BILL (ADMIN) ================= */}
      {payBill && isAdmin && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-stone-900/60 backdrop-blur-xs p-4">
          <div className="bg-white rounded-xl shadow-2xl max-w-md w-full p-6 space-y-4">
            <div className="flex justify-between items-start border-b border-stone-100 pb-3">
              <div>
                <h3 className="text-base font-bold text-stone-900">Record Bill Payment</h3>
                <p className="text-xs text-stone-500 mt-0.5">
                  {payBill.purchase_number} — {payBill.supplier_company || payBill.supplier_contact || ''}
                </p>
              </div>
              <button type="button" onClick={() => setPayBill(null)} className="text-stone-400 hover:text-stone-700">
                <X className="w-5 h-5" />
              </button>
            </div>
            <div className="p-3 bg-rose-50 rounded-lg border border-rose-200 text-xs text-rose-900 flex justify-between">
              <span>Balance Due on this Bill:</span>
              <span className="font-black text-rose-700">Rs. {fmt(payBill.due_amount)}</span>
            </div>
            {payBillError && (
              <div className="p-3 bg-rose-50 border border-rose-200 rounded-lg text-xs font-semibold text-rose-800 flex items-center space-x-2">
                <AlertCircle className="w-4 h-4 shrink-0" />
                <span>{payBillError}</span>
              </div>
            )}
            <form onSubmit={handlePayBillSubmit} className="space-y-3">
              <div>
                <label className="block text-xs font-semibold text-stone-700 mb-1">Payment Amount (Rs.) *</label>
                <input type="number" min="0" step="any" required value={payBillAmount} onChange={(e) => setPayBillAmount(e.target.value)} className="w-full px-3 py-2 border border-stone-300 rounded-lg text-sm font-bold text-stone-900 focus:ring-1 focus:ring-amber-500" />
              </div>
              <div>
                <label className="block text-xs font-semibold text-stone-700 mb-1">Payment Method</label>
                <select value={payBillMethod} onChange={(e) => setPayBillMethod(e.target.value)} className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs bg-white">
                  <option value="Cash">Cash</option>
                  <option value="Bank Transfer">Bank Transfer</option>
                  <option value="Card">Card</option>
                  <option value="EasyPaisa/JazzCash">EasyPaisa / JazzCash</option>
                  <option value="Cheque">Cheque</option>
                </select>
                {payBillMethod === 'Cash' && (
                  <span className="block text-[11px] text-stone-500 mt-0.5">Cash payment needs an open cash shift.</span>
                )}
              </div>
              <div>
                <label className="block text-xs font-semibold text-stone-700 mb-1">Cheque / Transfer Ref No.</label>
                <input type="text" value={payBillRef} onChange={(e) => setPayBillRef(e.target.value)} placeholder="e.g. CHQ-99081 or Trx ID" className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs" />
              </div>
              <div>
                <label className="block text-xs font-semibold text-stone-700 mb-1">Notes</label>
                <input type="text" value={payBillNotes} onChange={(e) => setPayBillNotes(e.target.value)} className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs" />
              </div>
              <div className="flex justify-end space-x-2 pt-3 border-t border-stone-100">
                <button type="button" onClick={() => setPayBill(null)} className="px-4 py-2 border border-stone-300 text-stone-700 rounded-lg text-xs font-semibold hover:bg-stone-50">Cancel</button>
                <button type="submit" disabled={isPayingBill} className="px-4 py-2 bg-emerald-600 hover:bg-emerald-700 disabled:opacity-50 text-white rounded-lg text-xs font-bold">
                  {isPayingBill ? 'Saving...' : 'Confirm Payment'}
                </button>
              </div>
            </form>
          </div>
        </div>
      )}

      {/* ================= MODAL: PURCHASE BILL DETAILS ================= */}
      {selectedPurchase && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-stone-900/60 backdrop-blur-xs p-4">
          <div className="bg-white rounded-xl shadow-2xl max-w-xl w-full p-6 space-y-4">
            <div className="flex justify-between items-start border-b border-stone-100 pb-3">
              <div>
                <h3 className="text-base font-black text-stone-900">{selectedPurchase.purchase_number}</h3>
                <p className="text-xs text-stone-500">Supplier: {selectedPurchase.supplier_company || selectedPurchase.supplier_contact || '-'}</p>
              </div>
              <button
                type="button"
                onClick={() => setSelectedPurchase(null)}
                className="text-stone-400 hover:text-stone-700"
              >
                <X className="w-5 h-5" />
              </button>
            </div>

            <div className="text-xs space-y-1">
              <div>Date: {new Date(selectedPurchase.purchase_date).toLocaleDateString('en-PK')}</div>
              {selectedPurchase.branch_name && <div>Branch: {selectedPurchase.branch_name}</div>}
              <div>Notes: {selectedPurchase.notes || 'N/A'}</div>
              {selectedPurchase.returns && selectedPurchase.returns.length > 0 && (
                <div className="pt-1">
                  <span className="font-bold text-stone-700">Returns:</span>
                  {selectedPurchase.returns.map((ret: any) => (
                    <div key={ret.id} className="text-amber-700">
                      {ret.return_number} - Rs. {fmt(ret.total_amount)}
                      {ret.reason ? ` (${ret.reason})` : ''}
                    </div>
                  ))}
                </div>
              )}
            </div>

            <div className="overflow-x-auto">
            <table className="w-full text-left text-xs border border-stone-200">
              <thead className="bg-stone-100 text-stone-700 font-bold uppercase text-[11px]">
                <tr>
                  <th className="p-2">Item</th>
                  <th className="p-2 text-center">Qty</th>
                  <th className="p-2 text-right">Cost Rate</th>
                  <th className="p-2 text-right">Total</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-stone-200">
                {(selectedPurchase.items || []).map((item: any, idx: number) => (
                  <tr key={idx}>
                    <td className="p-2 font-medium">{item.product_name}</td>
                    <td className="p-2 text-center">{item.quantity} {item.unit}</td>
                    <td className="p-2 text-right">Rs. {item.unit_cost?.toLocaleString()}</td>
                    <td className="p-2 text-right font-bold">Rs. {item.line_total?.toLocaleString()}</td>
                  </tr>
                ))}
              </tbody>
            </table>
            </div>

            <div className="space-y-1 text-xs border-t border-stone-200 pt-2">
              <div className="flex justify-between font-black text-sm">
                <span>Grand Total:</span>
                <span>Rs. {selectedPurchase.grand_total?.toLocaleString()}</span>
              </div>
              {selectedPurchase.returned_amount > 0 && (
                <div className="flex justify-between text-amber-700 font-bold">
                  <span>Returned to Supplier:</span>
                  <span>- Rs. {selectedPurchase.returned_amount?.toLocaleString()}</span>
                </div>
              )}
              <div className="flex justify-between text-emerald-700 font-bold">
                <span>Paid:</span>
                <span>Rs. {selectedPurchase.paid_amount?.toLocaleString()}</span>
              </div>
              <div className="flex justify-between text-rose-700 font-bold">
                <span>Due Balance:</span>
                <span>Rs. {selectedPurchase.due_amount?.toLocaleString()}</span>
              </div>
            </div>

            <div className="flex justify-between items-center pt-3 border-t border-stone-100">
              {isAdmin ? (
              <button
                type="button"
                onClick={() => {
                  const pId = selectedPurchase.id;
                  setSelectedPurchase(null);
                  openReturnModal(pId);
                }}
                className="px-3 py-1.5 bg-rose-50 hover:bg-rose-100 text-rose-700 border border-rose-200 rounded-lg text-xs font-bold inline-flex items-center space-x-1"
              >
                <RotateCcw className="w-3.5 h-3.5" />
                <span>Return Items to Supplier</span>
              </button>
              ) : (
                <span />
              )}

              <button
                type="button"
                onClick={() => setSelectedPurchase(null)}
                className="px-4 py-1.5 bg-stone-100 hover:bg-stone-200 text-stone-700 rounded-lg text-xs font-semibold"
              >
                Close
              </button>
            </div>
          </div>
        </div>
      )}

      {/* ================= MODAL: RETURN ITEMS TO SUPPLIER ================= */}
      {returnPurchase && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-stone-900/60 backdrop-blur-xs p-4">
          <div className="bg-white rounded-xl shadow-2xl max-w-2xl w-full max-h-[90vh] flex flex-col overflow-hidden">
            <div className="p-6 pb-3 flex justify-between items-start border-b border-stone-100 shrink-0">
              <div>
                <div className="flex items-center space-x-2">
                  <RotateCcw className="w-5 h-5 text-rose-600" />
                  <h3 className="text-base font-black text-stone-900">Return Stock to Supplier</h3>
                </div>
                <p className="text-xs text-stone-500 mt-0.5">
                  Purchase: <strong className="text-stone-700">{returnPurchase.purchase_number}</strong> | Supplier:{' '}
                  {returnPurchase.supplier_company || returnPurchase.supplier_contact || '-'}
                  {returnPurchase.branch_name ? ` | Branch: ${returnPurchase.branch_name}` : ''}
                </p>
                {Number(returnPurchase.returned_amount || 0) > 0 && (
                  <p className="text-xs text-amber-700 font-bold mt-0.5">
                    Already returned: Rs. {fmt(returnPurchase.returned_amount)}
                  </p>
                )}
              </div>
              <button
                type="button"
                onClick={() => setReturnPurchase(null)}
                className="text-stone-400 hover:text-stone-700"
              >
                <X className="w-5 h-5" />
              </button>
            </div>

            <form onSubmit={handleReturnSubmit} className="flex-1 overflow-y-auto p-6 pt-4 space-y-4">
              {returnError && (
                <div className="p-3 bg-rose-50 border border-rose-200 rounded-lg text-xs font-semibold text-rose-800 flex items-center space-x-2">
                  <AlertCircle className="w-4 h-4 shrink-0" />
                  <span>{returnError}</span>
                </div>
              )}
              {returnResult && (
                <div className="p-3 bg-emerald-50 border border-emerald-200 rounded-lg text-xs font-semibold text-emerald-800 flex items-center space-x-2">
                  <CheckCircle2 className="w-4 h-4 shrink-0" />
                  <span>{returnResult}</span>
                </div>
              )}

              {isLoadingBatches && (
                <p className="text-xs text-stone-500 font-semibold">Loading eligible batches...</p>
              )}
              {returnBatches && (
                <div className="space-y-3">
                  <p className="text-[11px] text-stone-500">
                    Select each batch separately — only the selected batch is deducted.
                    Goods already sold cannot be returned; only the remaining quantity goes back.
                  </p>
                  {(returnBatches.items || []).map((item) => (
                    <div key={item.purchase_item_id} className="border border-stone-200 rounded-lg overflow-hidden">
                      <div className="px-3 py-2 bg-stone-100 text-xs font-bold text-stone-700 flex justify-between">
                        <span>
                          {item.product_name || `Item #${item.purchase_item_id}`}
                          {item.unit ? <span className="text-stone-400"> ({item.unit})</span> : null}
                        </span>
                        <span className="text-stone-500">
                          Purchased {item.purchased_quantity} | Returned {item.already_returned} |
                          Returnable {item.returnable_quantity}
                        </span>
                      </div>
                      {(item.batches || []).length === 0 ? (
                        <p className="px-3 py-2 text-[11px] text-stone-400 italic">
                          No batch of this bill has remaining quantity.
                        </p>
                      ) : (
                        <div className="overflow-x-auto">
                        <table className="w-full text-left text-xs">
                          <thead className="text-stone-500 font-bold uppercase text-[11px]">
                            <tr>
                              <th className="p-2">Batch</th>
                              <th className="p-2">Date</th>
                              <th className="p-2 text-center">Original</th>
                              <th className="p-2 text-center">Remaining</th>
                              <th className="p-2 text-center w-28">Return Qty</th>
                              <th className="p-2 text-right">Unit Cost</th>
                              <th className="p-2 text-right">Credit</th>
                            </tr>
                          </thead>
                          <tbody className="divide-y divide-stone-100">
                            {item.batches.map((batch) => {
                              const qty = Number(batchReturnQty[batch.batch_id] || 0);
                              const over = qty > Number(batch.remaining_quantity || 0);
                              return (
                                <tr key={batch.batch_id} className={qty > 0 ? 'bg-amber-50/60' : ''}>
                                  <td className="p-2 font-medium">{batch.batch_number}</td>
                                  <td className="p-2">{String(batch.received_date || '').slice(0, 10)}</td>
                                  <td className="p-2 text-center">{batch.original_quantity}</td>
                                  <td className="p-2 text-center font-bold">{batch.remaining_quantity}</td>
                                  <td className="p-2 text-center">
                                    <input
                                      type="number"
                                      min="0"
                                      max={batch.remaining_quantity}
                                      step="any"
                                      placeholder="0"
                                      value={batchReturnQty[batch.batch_id] ?? ''}
                                      onChange={(e) =>
                                        setBatchReturnQty((prev) => ({
                                          ...prev,
                                          [batch.batch_id]: e.target.value,
                                        }))
                                      }
                                      className={`w-20 px-2 py-1 border rounded text-xs font-bold text-center ${
                                        over ? 'border-rose-500 bg-rose-50' : 'border-stone-300'
                                      }`}
                                    />
                                  </td>
                                  <td className="p-2 text-right">Rs. {fmt(batch.unit_cost)}</td>
                                  <td className="p-2 text-right font-bold">
                                    {qty > 0 ? `Rs. ${fmt(qty * Number(batch.unit_cost || 0))}` : '-'}
                                  </td>
                                </tr>
                              );
                            })}
                          </tbody>
                        </table>
                        </div>
                      )}
                    </div>
                  ))}
                  <div className="flex justify-end text-xs font-black text-stone-800">
                    Total credit preview: Rs.{' '}
                    {fmt(
                      (returnBatches.items || []).reduce(
                        (sum, item) =>
                          sum +
                          (item.batches || []).reduce(
                            (batchSum, batch) =>
                              batchSum +
                              Number(batchReturnQty[batch.batch_id] || 0) *
                                Number(batch.unit_cost || 0),
                            0
                          ),
                        0
                      )
                    )}
                  </div>
                </div>
              )}

              {!returnBatches && !isLoadingBatches && (
              <div className="overflow-x-auto">
              <table className="w-full text-left text-xs border border-stone-200">
                <thead className="bg-stone-100 text-stone-700 font-bold uppercase text-[11px]">
                  <tr>
                    <th className="p-2">Item</th>
                    <th className="p-2 text-center">Purchased</th>
                    <th className="p-2 text-center">Already Returned</th>
                    <th className="p-2 text-center w-28">Return Qty</th>
                    <th className="p-2 text-right">Unit Cost</th>
                    <th className="p-2 text-right">Credit</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-stone-200">
                  {(returnPurchase.items || []).map((item) => {
                    const purchased = Number(item.quantity || 0);
                    const already = alreadyReturnedFor(returnPurchase, item);
                    const maxReturnable = Math.max(0, purchased - already);
                    const qty = Number(returnQty[item.id] || 0);
                    return (
                      <tr key={item.id} className={qty > 0 ? 'bg-amber-50/60' : ''}>
                        <td className="p-2 font-medium">
                          {item.product_name || `Item #${item.id}`}
                          {item.unit ? <span className="text-stone-400"> ({item.unit})</span> : null}
                        </td>
                        <td className="p-2 text-center">{purchased}</td>
                        <td className="p-2 text-center">
                          {already > 0 ? (
                            <span className="text-rose-700 font-bold">{already}</span>
                          ) : (
                            '0'
                          )}
                        </td>
                        <td className="p-2 text-center">
                          {maxReturnable <= 0 ? (
                            <span className="text-[11px] text-stone-400 italic">Fully Returned</span>
                          ) : (
                            <input
                              type="number"
                              min="0"
                              max={maxReturnable}
                              step="any"
                              placeholder="0"
                              value={returnQty[item.id] ?? ''}
                              onChange={(e) =>
                                setReturnQty((prev) => ({ ...prev, [item.id]: e.target.value }))
                              }
                              className="w-20 px-2 py-1 border border-stone-300 rounded text-xs font-bold text-center"
                            />
                          )}
                        </td>
                        <td className="p-2 text-right">Rs. {fmt(item.unit_cost)}</td>
                        <td className="p-2 text-right font-bold">
                          {qty > 0 ? `Rs. ${fmt(qty * Number(item.unit_cost || 0))}` : '-'}
                        </td>
                      </tr>
                    );
                  })}
                  {(returnPurchase.items || []).length === 0 && (
                    <tr>
                      <td colSpan={6} className="p-4 text-center text-stone-400">
                        No items on this purchase bill.
                      </td>
                    </tr>
                  )}
                </tbody>
              </table>
              </div>
              )}

              <div>
                <label className="block text-xs font-semibold text-stone-700 mb-1">
                  Return Reason *
                </label>
                <input
                  type="text"
                  required
                  maxLength={255}
                  placeholder="e.g. Damaged bags / wrong size delivered"
                  value={returnReason}
                  onChange={(e) => setReturnReason(e.target.value)}
                  className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs"
                />
                <span className="text-[11px] text-stone-500">
                  Stock will be deducted from the branch and credited to the supplier
                  payable; any excess credit becomes an advance.
                </span>
              </div>

              <div className="flex justify-end space-x-2 pt-3 border-t border-stone-100">
                <button
                  type="button"
                  onClick={() => setReturnPurchase(null)}
                  className="px-4 py-2 border border-stone-300 text-stone-700 rounded-lg text-xs font-semibold hover:bg-stone-50"
                >
                  Close
                </button>
                <button
                  type="submit"
                  disabled={isSubmittingReturn}
                  className="px-4 py-2 bg-rose-600 hover:bg-rose-700 text-white rounded-lg text-xs font-bold transition-colors"
                >
                  {isSubmittingReturn ? 'Recording...' : 'Confirm Return'}
                </button>
              </div>
            </form>
          </div>
        </div>
      )}
    </div>
  );
};
