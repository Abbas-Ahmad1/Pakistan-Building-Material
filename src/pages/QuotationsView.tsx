import React, { useRef, useState, useEffect } from 'react';
import {
  FileCheck,
  Plus,
  Search,
  Printer,
  CheckCircle,
  Trash2,
  X,
  AlertCircle,
  RefreshCw,
  Eye,
  Pencil,
} from 'lucide-react';
import { apiRequest } from '../services/api';
import { useSettings } from '../context/SettingsContext';
import { useAuth } from '../context/AuthContext';
import { Product, Customer } from '../types';
import { idempotencyKeyFor, IdempotencyRef } from '../utils/idempotency';
import { formatMoney, karachiDatePlus, karachiToday } from '../utils/format';
import { CASHIER_DISCOUNT_CAP_PERCENT, cashierDiscountCapRs } from '../utils/policy';

// Print HTML is built as a string and written into an iframe document,
// so every interpolated field must be escaped (React does not help here).
const escapeHtml = (value: unknown): string =>
  String(value ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#39;');

// Same footer rule as the invoice bill (Abbas, 2026-12-20): no
// "Thank you for your business!" on printed documents, even if an old
// settings value still contains it; the rest of the footer stays.
const cleanInvoiceFooter = (value?: string | null): string =>
  (value || '')
    .replace(/thank you for your business!?/gi, '')
    .replace(/\s{2,}/g, ' ')
    .trim();

// Legacy quotations stored the loading fee as a "[loading_fee:123]"
// marker at the end of notes; never print/show that marker.
const cleanQuotationNotes = (value?: string | null): string =>
  (value || '').replace(/\s*\[loading_fee:[0-9]+(?:\.[0-9]{1,2})?\]\s*$/, '').trim();

export const QuotationsView: React.FC = () => {
  const { settings } = useSettings();
  const { user, branches } = useAuth();
  const isAdmin = user?.role === 'ADMIN';
  const createIdempotencyRef = useRef<IdempotencyRef>(null);
  const convertIdempotencyRef = useRef<IdempotencyRef>(null);

  const [quotations, setQuotations] = useState<any[]>([]);
  // FE-03: product picker is a server typeahead (search + total), not
  // the first 300 catalog rows filtered in the browser.
  const [pickerProducts, setPickerProducts] = useState<Product[]>([]);
  const [pickerTotal, setPickerTotal] = useState<number | null>(null);
  const [pickerLoading, setPickerLoading] = useState(false);
  const [pickerError, setPickerError] = useState<string | null>(null);
  const [customers, setCustomers] = useState<Customer[]>([]);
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
  const [selectedStatus, setSelectedStatus] = useState('all');

  // Modal: Create Quotation (also reused to edit a DRAFT/SENT quotation)
  const [showCreateModal, setShowCreateModal] = useState(false);
  // L-03: non-null while editing that DRAFT/SENT quotation in the form.
  const [editingQuotation, setEditingQuotation] = useState<any | null>(null);
  const [editingLoadingFee, setEditingLoadingFee] = useState(0);
  const [isSubmitting, setIsSubmitting] = useState(false);
  const [errorMessage, setErrorMessage] = useState<string | null>(null);
  const [pageError, setPageError] = useState<string | null>(null);
  // In-app toast for action results (e.g. conversion) instead of a
  // blocking browser alert dialog.
  const [toast, setToast] = useState<{ kind: 'success' | 'error'; message: string } | null>(null);
  useEffect(() => {
    if (!toast) return;
    const t = setTimeout(() => setToast(null), 6000);
    return () => clearTimeout(t);
  }, [toast]);

  const [selectedCustomerId, setSelectedCustomerId] = useState<string>('');
  const [customerName, setCustomerName] = useState('');
  const [customerPhone, setCustomerPhone] = useState('');
  const [projectTitle, setProjectTitle] = useState('Construction & Sanitary Package');
  const [validUntil, setValidUntil] = useState(
    karachiDatePlus(15)
  );
  const [discountAmount, setDiscountAmount] = useState(0);
  const [notes, setNotes] = useState(
    'Rates are valid for 15 days due to market fluctuations in cement and pipe prices.'
  );

  // Items in creation modal
  const [items, setItems] = useState<
    { product_id: number; product_name: string; unit: string; quantity: number; unit_price: number }[]
  >([]);
  const [productSearch, setProductSearch] = useState('');

  // View / Print Modal
  const [viewingQuotation, setViewingQuotation] = useState<any | null>(null);

  // Convert Modal
  const [convertingQuotation, setConvertingQuotation] = useState<any | null>(null);
  const [convertPaymentMethod, setConvertPaymentMethod] = useState('Cash');
  const [convertPaidAmount, setConvertPaidAmount] = useState<number>(0);
  const [isConverting, setIsConverting] = useState(false);
  // Delivery truth on conversion (backend contract): default is
  // PENDING_DELIVERY — converting an estimate does NOT mean the
  // customer picked the goods up. PARTIAL_DELIVERY sends per-line
  // delivery_items [{quotation_item_id, delivered_quantity}].
  const [convertDeliveryStatus, setConvertDeliveryStatus] = useState<
    'DELIVERED' | 'PENDING_DELIVERY' | 'PARTIAL_DELIVERY'
  >('PENDING_DELIVERY');
  // Quotation lines (with quotation_item ids) for the partial picker;
  // the list row has no items, so they are fetched on open.
  const [convertItems, setConvertItems] = useState<any[] | null>(null);
  const [convertItemsLoading, setConvertItemsLoading] = useState(false);
  const [convertItemsError, setConvertItemsError] = useState<string | null>(null);
  const [convertDeliveredQty, setConvertDeliveredQty] = useState<Record<number, number>>({});
  const [convertError, setConvertError] = useState<string | null>(null);
  const convertFetchSeqRef = useRef(0);
  // Status change in flight (per row): PUT /api/quotations/{id}/status.
  // CONVERTED is set only by convert-to-sale and can never move back.
  const [statusUpdatingId, setStatusUpdatingId] = useState<number | null>(null);

  const quotationsSeqRef = useRef(0);
  const fetchQuotations = async (append = false) => {
    const seq = ++quotationsSeqRef.current;
    if (append) setIsLoadingMore(true); else setIsLoading(true);
    try {
      let url = `/api/quotations?search=${encodeURIComponent(search)}&limit=${PAGE_SIZE}&offset=${append ? quotations.length : 0}`;
      if (selectedStatus !== 'all') url += `&status=${selectedStatus}`;
      const res = await apiRequest<any[]>(url);
      if (seq !== quotationsSeqRef.current) return;
      if (res.success && res.data) {
        const merged = append
          ? [...quotations, ...res.data.filter((r: any) => !quotations.some((x: any) => x.id === r.id))]
          : res.data;
        setQuotations(merged);
        const total = res.total !== undefined && res.total !== null ? Number(res.total) : null;
        setTotalCount(total);
        setHasMore(total !== null ? merged.length < total : res.data.length >= PAGE_SIZE && merged.length > (append ? quotations.length : 0));
        setPageError(null);
      } else {
        setPageError(res.message || 'Quotations could not be loaded. Please try again.');
      }
    } catch (err) {
      console.error('Error loading quotations:', err);
      setPageError(append ? 'Could not load more quotations. Loaded rows are unchanged.' : 'Quotations could not be loaded. Please try again.');
    } finally {
      if (seq === quotationsSeqRef.current) {
        setIsLoading(false);
        setIsLoadingMore(false);
      }
    }
  };

  const fetchCatalog = async () => {
    try {
      // L-11 bounded load (backend max 1000) with a visible warning
      // if the directory is larger, never silent truncation.
      const custRes = await apiRequest<Customer[]>('/api/customers?limit=1000');
      // Item 22: catalog failures must not look like an empty catalog
      // inside the create-quotation form.
      if (custRes.success && custRes.data) {
        setCustomers(custRes.data);
        const custTotal = custRes.total !== undefined && custRes.total !== null ? Number(custRes.total) : null;
        if (custTotal !== null && custTotal > custRes.data.length) {
          setPageError(
            `Customer list for the quotation form shows the first ${custRes.data.length} of ${custTotal} customers — type the name and mobile manually for anyone beyond that.`
          );
        }
      } else setPageError(custRes.message || 'Customers could not be loaded for the quotation form.');
    } catch (err) {
      console.error('Error loading catalog:', err);
      setPageError('Customers could not be loaded for the quotation form. Please refresh.');
    }
  };

  // Server typeahead for the create-quotation product picker.
  const pickerSeqRef = useRef(0);
  useEffect(() => {
    const term = productSearch.trim();
    if (!term) {
      setPickerProducts([]);
      setPickerTotal(null);
      setPickerError(null);
      setPickerLoading(false);
      return;
    }
    const seq = ++pickerSeqRef.current;
    setPickerLoading(true);
    const timer = setTimeout(async () => {
      const res = await apiRequest<Product[]>(
        `/api/products?limit=20&search=${encodeURIComponent(term)}`
      );
      if (seq !== pickerSeqRef.current) return;
      setPickerLoading(false);
      if (res.success && res.data) {
        setPickerProducts(res.data);
        setPickerTotal(res.total !== undefined && res.total !== null ? Number(res.total) : res.data.length);
        setPickerError(null);
      } else {
        setPickerProducts([]);
        setPickerTotal(null);
        setPickerError(res.message || 'Product search failed. Please try again.');
      }
    }, 250);
    return () => clearTimeout(timer);
  }, [productSearch]);

  useEffect(() => {
    fetchQuotations();
    fetchCatalog();
  }, [selectedStatus]);

  const handleCustomerSelect = (e: React.ChangeEvent<HTMLSelectElement>) => {
    const val = e.target.value;
    setSelectedCustomerId(val);
    if (val) {
      const found = customers.find((c) => String(c.id) === val);
      if (found) {
        setCustomerName(found.name);
        setCustomerPhone(found.phone || '');
      }
    }
  };

  const handleAddItem = (prod: Product) => {
    const existingIndex = items.findIndex((i) => i.product_id === prod.id);
    if (existingIndex >= 0) {
      const copy = [...items];
      copy[existingIndex].quantity += 1;
      setItems(copy);
    } else {
      setItems([
        ...items,
        {
          product_id: prod.id,
          product_name: prod.name,
          unit: prod.unit,
          quantity: 1,
          unit_price: prod.selling_price,
        },
      ]);
    }
    setProductSearch('');
  };

  const handleUpdateItemQty = (index: number, delta: number) => {
    const copy = [...items];
    const step = copy[index].quantity <= 1 || copy[index].quantity % 1 !== 0 ? 0.5 : 1;
    const newQty = Math.round((copy[index].quantity + delta * step) * 1000) / 1000;
    if (newQty <= 0) {
      copy.splice(index, 1);
    } else {
      copy[index].quantity = newQty;
    }
    setItems(copy);
  };

  const handleSetItemQty = (index: number, qty: number) => {
    if (!Number.isFinite(qty)) return;
    const rounded = Math.round(qty * 1000) / 1000;
    setItems((prev) =>
      prev
        .map((it, idx) => (idx === index ? (rounded > 0 ? { ...it, quantity: rounded } : null) : it))
        .filter(Boolean) as typeof prev
    );
  };

  const handleUpdateItemPrice = (index: number, price: number) => {
    const copy = [...items];
    copy[index].unit_price = Math.max(0, price);
    setItems(copy);
  };

  const handleRemoveItem = (index: number) => {
    setItems(items.filter((_, idx) => idx !== index));
  };

  const subtotal = items.reduce((acc, it) => acc + it.quantity * it.unit_price, 0);
  const grandTotal = Math.max(
    0,
    subtotal - Number(discountAmount || 0) + (editingQuotation ? editingLoadingFee : 0)
  );

  const resetQuotationForm = () => {
    setEditingQuotation(null);
    setEditingLoadingFee(0);
    setSelectedCustomerId('');
    setCustomerName('');
    setCustomerPhone('');
    setProjectTitle('Construction & Sanitary Package');
    setValidUntil(karachiDatePlus(15));
    setDiscountAmount(0);
    setNotes('Rates are valid for 15 days due to market fluctuations in cement and pipe prices.');
    setItems([]);
    setProductSearch('');
    setErrorMessage(null);
  };

  const handleOpenCreate = () => {
    resetQuotationForm();
    setShowCreateModal(true);
  };

  const handleCloseQuotationForm = () => {
    setShowCreateModal(false);
    resetQuotationForm();
  };

  // L-03: edit a DRAFT/SENT quotation in the same form. The backend
  // re-checks status/not-expired and branch permission on save, and
  // its error is shown in the modal (never a silent failure).
  const handleOpenEdit = async (q: any) => {
    try {
      const res = await apiRequest<any>(`/api/quotations/${q.id}`);
      if (!res.success || !res.data) {
        setPageError(res.message || 'Quotation could not be loaded for editing. Please try again.');
        return;
      }
      const detail = res.data;
      if (detail.status !== 'DRAFT' && detail.status !== 'SENT') {
        setPageError(`Only a DRAFT or SENT quotation can be edited. This quotation is ${detail.status}.`);
        return;
      }
      setEditingQuotation(detail);
      setEditingLoadingFee(Number(detail.loading_fee || 0));
      setSelectedCustomerId(detail.customer_id ? String(detail.customer_id) : '');
      setCustomerName(detail.customer_name || '');
      setCustomerPhone(detail.customer_phone || '');
      setProjectTitle(detail.project_title || '');
      setValidUntil(
        detail.valid_until
          ? String(detail.valid_until).slice(0, 10)
          : karachiDatePlus(15)
      );
      setDiscountAmount(Number(detail.discount_amount || 0));
      setNotes(cleanQuotationNotes(detail.notes));
      setItems(
        (Array.isArray(detail.items) ? detail.items : []).map((it: any) => ({
          product_id: Number(it.product_id),
          product_name: it.product_name || `Product #${it.product_id}`,
          unit: it.unit || '',
          quantity: Number(it.quantity || 0),
          unit_price: Number(it.unit_price || 0),
        }))
      );
      setProductSearch('');
      setErrorMessage(null);
      setPageError(null);
      setShowCreateModal(true);
    } catch (err) {
      console.error('Error loading quotation for editing:', err);
      setPageError('Quotation could not be loaded for editing. Please try again.');
    }
  };

  const handleCreateSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    setErrorMessage(null);

    if (!customerName.trim()) {
      setErrorMessage('Customer or contractor name is required.');
      return;
    }

    if (items.length === 0) {
      setErrorMessage('Please add at least one product to the quotation.');
      return;
    }
    if (items.some((it) => !(it.quantity > 0) || !(it.unit_price >= 0))) {
      setErrorMessage('Every item needs a quantity greater than 0 and a valid rate.');
      return;
    }
    const discount = Number(discountAmount) || 0;
    if (discount < 0 || discount > subtotal + 0.005) {
      setErrorMessage(`Discount cannot be negative or exceed the subtotal (Rs. ${subtotal.toLocaleString()}).`);
      return;
    }
    if (!isAdmin && discount > cashierDiscountCapRs(subtotal) + 0.005) {
      setErrorMessage(`Cashier discount limit is ${CASHIER_DISCOUNT_CAP_PERCENT}% (max Rs. ${cashierDiscountCapRs(subtotal).toLocaleString()} on this quotation). Ask an ADMIN for a larger discount.`);
      return;
    }
    if (!validUntil || validUntil < karachiToday()) {
      setErrorMessage('Valid-until date cannot be in the past.');
      return;
    }
    if (customerPhone.trim()) {
      const digits = customerPhone.replace(/\D+/g, '');
      const canonical = digits.startsWith('0092')
        ? '0' + digits.slice(4)
        : digits.startsWith('92') && digits.length === 12
        ? '0' + digits.slice(2)
        : digits.length === 10 && digits.startsWith('3')
        ? '0' + digits
        : digits;
      if (!/^03\d{9}$/.test(canonical)) {
        setErrorMessage('Enter a valid customer mobile number, e.g. 0300 1234567, or leave it blank.');
        return;
      }
    }

    setIsSubmitting(true);
    try {
      const createPayload = {
        customer_id: selectedCustomerId ? Number(selectedCustomerId) : null,
        customer_name: customerName.trim(),
        customer_phone: customerPhone.trim(),
        project_title: projectTitle.trim(),
        valid_until: validUntil,
        discount_amount: Number(discountAmount) || 0,
        notes: notes.trim(),
        items,
      };
      const res = editingQuotation
        ? await apiRequest(`/api/quotations/${editingQuotation.id}`, {
            method: 'PUT',
            body: JSON.stringify(createPayload),
          })
        : await apiRequest('/api/quotations', {
            method: 'POST',
            headers: {
              'Idempotency-Key': idempotencyKeyFor(createIdempotencyRef, createPayload, 'quotation-create'),
            },
            body: JSON.stringify(createPayload),
          });

      if (res.success) {
        createIdempotencyRef.current = null;
        if (editingQuotation) {
          setToast({ kind: 'success', message: res.message || 'Quotation updated successfully.' });
        }
        setShowCreateModal(false);
        resetQuotationForm();
        fetchQuotations();
      } else {
        setErrorMessage(
          res.message ||
            (editingQuotation ? 'Failed to update quotation.' : 'Failed to create quotation.')
        );
      }
    } catch (err: any) {
      setErrorMessage(err.message || 'Network error.');
    } finally {
      setIsSubmitting(false);
    }
  };

  const handleOpenView = async (id: number) => {
    try {
      const res = await apiRequest<any>(`/api/quotations/${id}`);
      if (res.success && res.data) {
        setViewingQuotation(res.data);
        setPageError(null);
      } else {
        setPageError(res.message || 'Quotation could not be loaded. Please try again.');
      }
    } catch (err) {
      console.error('Error fetching quotation details:', err);
      setPageError('Quotation could not be loaded. Please try again.');
    }
  };

  const handleDirectPrint = async (id: number) => {
    try {
      const res = await apiRequest<any>(`/api/quotations/${id}`);
      if (res.success && res.data) {
        handlePrintQuotation(res.data);
        setPageError(null);
      } else {
        setPageError(res.message || 'Quotation could not be loaded for printing.');
      }
    } catch (err) {
      console.error('Error fetching quotation for print:', err);
      setPageError('Quotation could not be loaded for printing.');
    }
  };

  const handlePrintQuotation = (q: any) => {
    if (!q) return;
    const quoteDateObj = new Date(q.created_at || Date.now());
    const formattedQuoteDate = quoteDateObj.toLocaleDateString('en-PK', {
      year: 'numeric',
      month: 'short',
      day: 'numeric',
    });
    const formattedQuoteTime = quoteDateObj.toLocaleTimeString('en-PK', {
      hour: '2-digit',
      minute: '2-digit',
      hour12: true,
    });
    const validUntilDate = new Date(q.valid_until).toLocaleDateString('en-PK', {
      year: 'numeric',
      month: 'short',
      day: 'numeric',
    });
    // Printed-on is when this copy is printed, not the quotation date.
    const printedOn = new Date().toLocaleString('en-PK', {
      year: 'numeric', month: 'short', day: 'numeric',
      hour: '2-digit', minute: '2-digit', hour12: true,
      timeZone: 'Asia/Karachi',
    });
    const loadingFee = Number(q.loading_fee || 0);
    // L-15: print the quotation branch's own address/phone when known
    // (payload branch_address/branch_phone if present, else the branch
    // list), falling back to the global store settings.
    const quoteBranch = branches.find((b) => b.id === Number(q.branch_id));
    const branchAddress = q.branch_address || quoteBranch?.address || '';
    const branchPhone = q.branch_phone || quoteBranch?.phone || '';
    const printAddress = branchAddress || settings.address;
    const printPhone = branchPhone || settings.phone;
    const printNotes = cleanQuotationNotes(q.notes);
    const printFooter = cleanInvoiceFooter(settings.invoice_footer) || 'Rates are subject to market fluctuations.';

    const itemsHtml = (q.items || []).map((it: any, idx: number) => `
      <tr>
        <td style="border: 1px solid #9ca3af; padding: 6px 8px; text-align: center;">${idx + 1}</td>
        <td style="border: 1px solid #9ca3af; padding: 6px 8px;"><strong>${escapeHtml(it.product_name)}</strong> ${it.sku ? `<br><span style="font-size: 10px; color: #6b7280;">SKU: ${escapeHtml(it.sku)}</span>` : ''}</td>
        <td style="border: 1px solid #9ca3af; padding: 6px 8px; text-align: center;">${Number(it.quantity) || 0} ${escapeHtml(it.unit || 'pcs')}</td>
        <td style="border: 1px solid #9ca3af; padding: 6px 8px; text-align: right;">Rs. ${formatMoney(it.unit_price || 0)}</td>
        <td style="border: 1px solid #9ca3af; padding: 6px 8px; text-align: right; font-weight: bold;">Rs. ${formatMoney(it.line_total || 0)}</td>
      </tr>
    `).join('');

    const htmlContent = `<!DOCTYPE html>
<html>
<head>
  <meta charset="utf-8">
  <title>Quotation #${escapeHtml(q.quotation_number)} - ${escapeHtml(settings.store_name)}</title>
  <style>
    @page {
      size: A4 portrait;
      margin: 10mm 10mm 15mm 10mm;
      @bottom-right {
        content: "Page " counter(page) " of " counter(pages);
        font-size: 10px;
        color: #4b5563;
      }
      @bottom-left {
        content: "Printed: ${escapeHtml(printedOn)}";
        font-size: 9px;
        color: #6b7280;
      }
    }
    * { box-sizing: border-box; }
    body {
      margin: 0;
      padding: 8mm;
      background: #ffffff !important;
      color: #000000 !important;
      font-family: Arial, Helvetica, sans-serif;
      font-size: 12px;
      line-height: 1.4;
      -webkit-print-color-adjust: exact !important;
      print-color-adjust: exact !important;
    }
    table { width: 100%; border-collapse: collapse; }
    .header-tbl {
      border-bottom: 2px solid #000000;
      padding-bottom: 8px;
      margin-bottom: 12px;
    }
    .store-title {
      font-size: 18px;
      font-weight: 900;
      text-transform: uppercase;
      margin-bottom: 2px;
    }
    .meta-box {
      border: 1px solid #d1d5db;
      background: #f9fafb !important;
      padding: 8px 12px;
      margin-bottom: 12px;
      border-radius: 4px;
    }
    .items-table th {
      border: 1px solid #9ca3af;
      background-color: #f3f4f6 !important;
      font-weight: bold;
      font-size: 11px;
      text-transform: uppercase;
      padding: 6px 8px;
    }
    .totals-tbl {
      width: 320px;
      margin-left: auto;
      margin-top: 10px;
    }
    .totals-tbl td { border: none; padding: 4px 6px; font-size: 12px; }
    .grand-row td {
      border-top: 2px solid #000 !important;
      border-bottom: 2px solid #000 !important;
      font-weight: 900;
      font-size: 14px;
    }
    .signatures { margin-top: 35px; }
    .signatures td { border: none; width: 50%; text-align: center; padding: 0 30px; }
    .sign-line { border-top: 1px solid #4b5563; padding-top: 5px; font-size: 11px; color: #374151; }
    .footer {
      margin-top: 20px;
      text-align: center;
      font-size: 10.5px;
      color: #4b5563;
      border-top: 1px dashed #d1d5db;
      padding-top: 8px;
    }
  </style>
</head>
<body>
  <table class="header-tbl">
    <tr>
      <td>
        <div class="store-title">${escapeHtml(settings.store_name)}</div>
        ${settings.owner_name ? `<div><strong>Proprietor:</strong> ${escapeHtml(settings.owner_name)}</div>` : ''}
        <div>Hardware, Sanitary, Pipes, Paints & Building Materials</div>
        ${q.branch_name ? `<div><strong>Branch:</strong> ${escapeHtml(q.branch_name)}</div>` : ''}
        <div>${escapeHtml(printAddress)}</div>
        <div>Phone: ${escapeHtml(printPhone)} ${settings.email ? `| Email: ${escapeHtml(settings.email)}` : ''}</div>
      </td>
      <td style="text-align: right;">
        <div style="display: inline-block; background: #b45309; color: #fff; padding: 4px 10px; font-weight: bold; font-size: 11px; text-transform: uppercase; margin-bottom: 4px;">
          PROJECT ESTIMATE / KACCHA BILL
        </div>
        <div style="font-size: 15px; font-weight: bold; font-family: monospace;">${escapeHtml(q.quotation_number)}</div>
        <div style="color: #4b5563; font-size: 11px;">Date: <strong>${escapeHtml(formattedQuoteDate)}</strong></div>
        <div style="color: #4b5563; font-size: 11px;">Time: <strong>${escapeHtml(formattedQuoteTime)}</strong></div>
        <div style="color: #b45309; font-size: 11px; font-weight: bold;">Valid Until: ${escapeHtml(validUntilDate)}</div>
        ${q.status ? `<div style="color: #4b5563; font-size: 11px;">Status: <strong>${escapeHtml(q.status)}</strong></div>` : ''}
      </td>
    </tr>
  </table>

  <div class="meta-box">
    <table>
      <tr>
        <td style="width: 50%;"><strong>Client / Contractor:</strong> ${escapeHtml(q.customer_name || 'Valued Client')}</td>
        <td style="width: 50%;"><strong>Project:</strong> ${escapeHtml(q.project_title || 'General Construction')}</td>
      </tr>
      <tr>
        <td><strong>Contact Phone:</strong> ${escapeHtml(q.customer_phone || 'N/A')}</td>
        <td>${q.creator_name ? `<strong>Prepared By:</strong> ${escapeHtml(q.creator_name)}` : ''}${q.branch_name ? `<br><strong>Branch:</strong> ${escapeHtml(q.branch_name)}` : ''}</td>
      </tr>
    </table>
  </div>

  <table class="items-table">
    <thead>
      <tr>
        <th style="width: 5%; text-align: center;">#</th>
        <th style="width: 45%; text-align: left;">Item Description</th>
        <th style="width: 15%; text-align: center;">Estimated Qty</th>
        <th style="width: 15%; text-align: right;">Rate (Rs.)</th>
        <th style="width: 20%; text-align: right;">Estimated Total (Rs.)</th>
      </tr>
    </thead>
    <tbody>
      ${itemsHtml}
    </tbody>
  </table>

  <table class="totals-tbl">
    <tr><td>Subtotal:</td><td style="text-align: right;">Rs. ${formatMoney(q.subtotal || 0)}</td></tr>
    ${loadingFee > 0 ? `<tr><td>Loading / Unloading Fee:</td><td style="text-align: right;">Rs. ${formatMoney(loadingFee)}</td></tr>` : ''}
    ${q.discount_amount > 0 ? `<tr><td style="color: #b91c1c;">Discount:</td><td style="text-align: right; color: #b91c1c;">-Rs. ${formatMoney(q.discount_amount)}</td></tr>` : ''}
    <tr class="grand-row"><td>ESTIMATED TOTAL:</td><td style="text-align: right;">Rs. ${formatMoney(q.grand_total || 0)}</td></tr>
  </table>

  ${printNotes ? `
    <div style="margin-top: 15px; padding: 8px 12px; background: #fffbeb; border: 1px solid #fde68a; border-radius: 4px; font-size: 11px;">
      <strong>Terms & Conditions:</strong> ${escapeHtml(printNotes)}
    </div>
  ` : ''}

  <table class="signatures">
    <tr>
      <td><div class="sign-line">Client / Contractor Acceptance</div></td>
      <td><div class="sign-line">Authorized Signatory (${escapeHtml(settings.store_name)})</div></td>
    </tr>
  </table>

  <div class="footer">
    ${escapeHtml(printFooter)}<br>
    Store Helpline: ${escapeHtml(printPhone)} • Printed on: ${escapeHtml(printedOn)}
    <div style="font-size: 9.5px; color: #6b7280; margin-top: 4px;">Official Quotation Estimate</div>
  </div>
</body>
</html>`;

    const existing = document.getElementById('quotation-hidden-frame');
    if (existing) existing.remove();

    const iframe = document.createElement('iframe');
    iframe.id = 'quotation-hidden-frame';
    iframe.style.position = 'fixed';
    iframe.style.right = '0';
    iframe.style.bottom = '0';
    iframe.style.width = '0';
    iframe.style.height = '0';
    iframe.style.border = 'none';
    iframe.style.visibility = 'hidden';
    document.body.appendChild(iframe);

    const doc = iframe.contentWindow?.document || iframe.contentDocument;
    if (doc && iframe.contentWindow) {
      doc.open();
      doc.write(htmlContent);
      doc.close();
      setTimeout(() => {
        try {
          iframe.contentWindow?.focus();
          iframe.contentWindow?.print();
        } catch (e) {
          // FE-08: never fail silently — the user is waiting for paper.
          setPageError('Printing could not start in this browser. Please allow popups/printing for this site and try again.');
        }
        setTimeout(() => {
          try { iframe.remove(); } catch (e) {}
        }, 30000);
      }, 250);
    } else {
      iframe.remove();
      setPageError('Printing could not start in this browser. Please allow popups/printing for this site and try again.');
    }
  };

  const handleStatusChange = async (q: any, status: string) => {
    if (status === q.status || statusUpdatingId !== null) return;
    setStatusUpdatingId(q.id);
    try {
      const res = await apiRequest(`/api/quotations/${q.id}/status`, {
        method: 'PUT',
        body: JSON.stringify({ status }),
      });
      if (res.success) {
        setPageError(null);
        // Reflect locally; if a status filter is active the row may no
        // longer belong, so refetch to keep the list truthful.
        if (selectedStatus !== 'all') {
          fetchQuotations();
        } else {
          setQuotations((prev) => prev.map((row) => (row.id === q.id ? { ...row, status } : row)));
        }
      } else {
        setPageError(res.message || 'Quotation status could not be updated.');
      }
    } catch (err) {
      console.error('Error updating quotation status:', err);
      setPageError('Quotation status could not be updated.');
    } finally {
      setStatusUpdatingId(null);
    }
  };

  const isExpiredByDate = (q: any): boolean =>
    q.status !== 'CONVERTED' &&
    !!q.valid_until &&
    String(q.valid_until).slice(0, 10) < karachiToday();

  const handleOpenConvert = async (q: any) => {
    // Expired estimates must be re-quoted at current rates, and a
    // converted one is already a sale: neither can convert (again).
    if (q.status === 'EXPIRED' || q.status === 'CONVERTED' || isExpiredByDate(q)) return;
    setConvertingQuotation(q);
    setConvertPaidAmount(q.grand_total);
    setConvertDeliveryStatus('PENDING_DELIVERY');
    setConvertItems(null);
    setConvertDeliveredQty({});
    setConvertItemsError(null);
    setConvertError(null);
    // Fetch lines so Partial can ask per-item delivered quantities
    // keyed by quotation_item_id. Delivered/Pending do not need them,
    // so a fetch failure only blocks the Partial choice.
    setConvertItemsLoading(true);
    const fetchSeq = ++convertFetchSeqRef.current;
    try {
      const res = await apiRequest<any>(`/api/quotations/${q.id}`);
      if (fetchSeq !== convertFetchSeqRef.current) return; // superseded
      if (res.success && res.data) {
        const lines = Array.isArray(res.data.items) ? res.data.items : [];
        setConvertItems(lines);
        setConvertDeliveredQty(
          Object.fromEntries(lines.map((it: any) => [Number(it.id), 0]))
        );
      } else {
        setConvertItemsError(
          res.message || 'Quotation items could not be loaded, so Partial delivery is unavailable. Delivered / Pending pickup still work.'
        );
      }
    } catch (err) {
      if (fetchSeq !== convertFetchSeqRef.current) return;
      console.error('Error loading quotation items for conversion:', err);
      setConvertItemsError(
        'Quotation items could not be loaded, so Partial delivery is unavailable. Delivered / Pending pickup still work.'
      );
    } finally {
      if (fetchSeq === convertFetchSeqRef.current) setConvertItemsLoading(false);
    }
  };

  const handleConfirmConvert = async () => {
    if (!convertingQuotation) return;
    setConvertError(null);

    // Partial: every line needs a delivered qty within 0..quoted,
    // with some (not all, not none) actually picked up — otherwise
    // the honest choice is Delivered now / Pending pickup.
    let deliveryItems: { quotation_item_id: number; delivered_quantity: number }[] | undefined;
    if (convertDeliveryStatus === 'PARTIAL_DELIVERY') {
      if (!convertItems || convertItems.length === 0) {
        setConvertError('Partial delivery needs the quotation items, which have not loaded. Wait for them, or choose Delivered now / Pending pickup.');
        return;
      }
      deliveryItems = convertItems.map((it: any) => ({
        quotation_item_id: Number(it.id),
        delivered_quantity: Number(convertDeliveredQty[Number(it.id)] ?? 0),
      }));
      const overLine = convertItems.find(
        (it: any) => Number(convertDeliveredQty[Number(it.id)] ?? 0) > Number(it.quantity)
      );
      if (overLine) {
        setConvertError(`Delivered quantity for "${overLine.product_name || 'an item'}" cannot exceed the quoted ${Number(overLine.quantity)} ${overLine.unit || ''}.`);
        return;
      }
      const totalDelivered = deliveryItems.reduce((sum, d) => sum + d.delivered_quantity, 0);
      const totalQuoted = convertItems.reduce((sum: number, it: any) => sum + Number(it.quantity || 0), 0);
      if (!(totalDelivered > 0)) {
        setConvertError('Partial delivery: enter how much was picked up for at least one item, or choose Pending pickup if nothing was taken.');
        return;
      }
      if (totalDelivered >= totalQuoted) {
        setConvertError('Everything is being picked up — choose "Delivered now" instead of Partial.');
        return;
      }
    }

    setIsConverting(true);
    try {
      const convertPayload = {
        payment_method: convertPaymentMethod,
        paid_amount: convertPaidAmount,
        delivery_status: convertDeliveryStatus,
        ...(deliveryItems ? { delivery_items: deliveryItems } : {}),
      };
      const res = await apiRequest(`/api/quotations/${convertingQuotation.id}/convert-to-sale`, {
        method: 'POST',
        // Converting creates a sale + payment: retry must not bill twice.
        headers: {
          'Idempotency-Key': idempotencyKeyFor(
            convertIdempotencyRef,
            { quotation_id: convertingQuotation.id, ...convertPayload },
            'quotation-convert'
          ),
        },
        body: JSON.stringify(convertPayload),
      });

      if (res.success) {
        convertIdempotencyRef.current = null;
        setToast({
          kind: 'success',
          message: res.message || 'Quotation successfully converted to Sale Invoice!',
        });
        setConvertingQuotation(null);
        fetchQuotations();
      } else {
        // Show the backend reason (incl. 422 delivery validation)
        // inside the modal, where the user can fix and retry.
        setConvertError(
          res.http_status === 422
            ? `Server rejected this conversion (422): ${res.message || 'Please check the delivery quantities and try again.'}`
            : res.message || 'Quotation could not be converted. Please try again.'
        );
      }
    } catch (err: any) {
      setConvertError(err.message || 'Quotation could not be converted. Please try again.');
    } finally {
      setIsConverting(false);
    }
  };

  const handleDelete = async (id: number) => {
    if (!window.confirm('Are you sure you want to delete this quotation?')) return;
    try {
      const res = await apiRequest(`/api/quotations/${id}`, { method: 'DELETE' });
      if (res.success) {
        setPageError(null);
        fetchQuotations();
      } else {
        setPageError(res.message || 'Quotation could not be deleted.');
      }
    } catch (err) {
      console.error('Error deleting quotation:', err);
      setPageError('Quotation could not be deleted.');
    }
  };

  const filteredProducts = productSearch.trim() ? pickerProducts : [];

  return (
    <div className="flex-1 p-3 sm:p-6 lg:p-8 bg-stone-50 overflow-y-auto space-y-6">
      {/* Header */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
          <h1 className="text-xl lg:text-2xl font-black text-stone-900 tracking-tight flex items-center space-x-2">
            <FileCheck className="w-6 h-6 text-amber-600" />
            <span>Quotations & Project Estimates (Kaccha Bill / Parchi)</span>
          </h1>
          <p className="text-xs text-stone-600 mt-0.5">
            Prepare itemized project estimates for contractors, builders & painters with one-click conversion to confirmed sales.
          </p>
        </div>

        <button
          type="button"
          onClick={handleOpenCreate}
          className="inline-flex items-center space-x-1.5 px-4 py-2 bg-amber-700 hover:bg-amber-800 text-white rounded-lg text-xs font-bold shadow-xs transition-colors"
        >
          <Plus className="w-4 h-4" />
          <span>New Quotation / Kaccha Bill</span>
        </button>
      </div>

      {pageError && (
        <div className="p-3.5 rounded-lg bg-red-50 border border-red-200 text-red-800 text-xs font-semibold flex items-center space-x-2">
          <AlertCircle className="w-4 h-4 shrink-0" />
          <span>{pageError}</span>
        </div>
      )}

      {/* Filter and Search Bar */}
      <div className="bg-white p-4 rounded-xl border border-stone-200 shadow-xs flex flex-col sm:flex-row gap-3 items-center justify-between">
        <div className="relative flex-1 w-full">
          <Search className="w-4 h-4 absolute left-3 top-1/2 -translate-y-1/2 text-stone-400" />
          <input
            type="text"
            placeholder="Search estimates by quotation #, contractor, phone, or project title..."
            aria-label="Search estimates by quotation #, contractor, phone, or project title"
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            onKeyDown={(e) => e.key === 'Enter' && fetchQuotations()}
            className="w-full pl-9 pr-4 py-2 bg-stone-50 border border-stone-200 rounded-lg text-xs focus:ring-1 focus:ring-amber-500 focus:outline-none"
          />
        </div>

        <div className="flex items-center space-x-2 w-full sm:w-auto">
          <select
            aria-label="Filter quotations by status"
            value={selectedStatus}
            onChange={(e) => setSelectedStatus(e.target.value)}
            className="px-3 py-2 bg-stone-50 border border-stone-200 rounded-lg text-xs font-bold focus:ring-1 focus:ring-amber-500"
          >
            <option value="all">All Statuses</option>
            <option value="DRAFT">Inquiry / Draft (Website)</option>
            <option value="SENT">Pending / Sent</option>
            <option value="ACCEPTED">Accepted</option>
            <option value="CONVERTED">Converted to Sale</option>
            <option value="EXPIRED">Expired</option>
          </select>

          <button
            type="button"
            onClick={() => fetchQuotations()}
            className="p-2 bg-stone-100 hover:bg-stone-200 text-stone-700 rounded-lg text-xs"
            title="Refresh"
            aria-label="Refresh quotations"
          >
            <RefreshCw className="w-4 h-4" />
          </button>
        </div>
      </div>

      {/* Quotations Table */}
      <div className="bg-white rounded-xl border border-stone-200 shadow-xs overflow-hidden">
        <div className="overflow-x-auto">
          <div className="overflow-x-auto">
          <table className="w-full text-left border-collapse text-xs">
            <thead>
              <tr className="bg-stone-50 text-stone-600 font-bold uppercase border-b border-stone-200 text-[11px] tracking-wider">
                <th className="py-3 px-4">Estimate #</th>
                <th className="py-3 px-4">Contractor / Customer</th>
                <th className="py-3 px-4">Project Title</th>
                <th className="py-3 px-4">Items</th>
                <th className="py-3 px-4">Valid Until</th>
                <th className="py-3 px-4 text-right">Total Amount</th>
                <th className="py-3 px-4 text-center">Status</th>
                <th className="py-3 px-4 text-center">Actions</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-stone-200">
              {isLoading ? (
                <tr>
                  <td colSpan={8} className="py-12 text-center text-stone-400">
                    <RefreshCw className="w-6 h-6 animate-spin mx-auto mb-2 text-amber-600" />
                    Loading quotations...
                  </td>
                </tr>
              ) : quotations.length === 0 ? (
                <tr>
                  <td colSpan={8} className="py-12 text-center text-stone-400">
                    <FileCheck className="w-8 h-8 mx-auto mb-2 text-stone-300" />
                    No quotations found. Click "New Quotation" to create an estimate for a client.
                  </td>
                </tr>
              ) : (
                quotations.map((q) => (
                  <tr key={q.id} className="hover:bg-stone-50/70 transition-colors">
                    <td className="py-3 px-4 font-mono font-bold text-amber-800 whitespace-nowrap">
                      {q.quotation_number}
                    </td>

                    <td className="py-3 px-4">
                      <div className="font-bold text-stone-900">{q.customer_name}</div>
                      {q.customer_phone && (
                        <div className="text-[11px] text-stone-500 font-mono">{q.customer_phone}</div>
                      )}
                    </td>

                    <td className="py-3 px-4 text-stone-700 max-w-xs truncate">
                      {q.project_title || 'General Estimate'}
                    </td>

                    <td className="py-3 px-4 text-stone-600">
                      {q.items_count} items
                    </td>

                    <td className="py-3 px-4 text-stone-600 whitespace-nowrap">
                      {new Date(q.valid_until).toLocaleDateString('en-PK', {
                        day: '2-digit',
                        month: 'short',
                        year: 'numeric',
                      })}
                    </td>

                    <td className="py-3 px-4 text-right font-black text-stone-900 text-sm">
                      Rs. {Number(q.grand_total).toLocaleString()}
                    </td>

                    <td className="py-3 px-4 text-center">
                      <span
                        className={`inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-bold ${
                          q.status === 'CONVERTED'
                            ? 'bg-emerald-100 text-emerald-800'
                            : q.status === 'EXPIRED'
                            ? 'bg-rose-100 text-rose-800'
                            : q.status === 'ACCEPTED'
                            ? 'bg-emerald-100 text-emerald-800'
                            : q.status === 'DRAFT'
                            ? 'bg-stone-200 text-stone-700'
                            : 'bg-amber-100 text-amber-900'
                        }`}
                      >
                        {q.status === 'CONVERTED'
                          ? 'Converted to Invoice'
                          : q.status === 'EXPIRED'
                          ? 'Expired'
                          : q.status === 'ACCEPTED'
                          ? 'Accepted'
                          : q.status === 'DRAFT'
                          ? 'Inquiry / Draft'
                          : 'Active / Sent'}
                      </span>
                      {isExpiredByDate(q) && q.status !== 'EXPIRED' && (
                        <span className="block mt-1 text-[11px] font-bold text-rose-700">
                          Validity date passed — re-quote at current rates
                        </span>
                      )}
                      {q.status !== 'CONVERTED' && q.status !== 'EXPIRED' && (
                        <select
                          aria-label="Change quotation status"
                          value={q.status}
                          disabled={statusUpdatingId === q.id}
                          onChange={(e) => handleStatusChange(q, e.target.value)}
                          className="mt-1 block mx-auto px-1.5 py-1 bg-white border border-stone-300 rounded text-[11px] font-semibold disabled:opacity-50"
                        >
                          <option value="DRAFT">Inquiry / Draft</option>
                          <option value="SENT">Sent</option>
                          <option value="ACCEPTED">Accepted</option>
                          <option value="EXPIRED">Expired</option>
                        </select>
                      )}
                    </td>

                    <td className="py-3 px-4 text-center">
                      <div className="flex items-center justify-center space-x-1.5">
                        <button
                          type="button"
                          onClick={() => handleOpenView(q.id)}
                          className="p-2 text-stone-600 hover:text-stone-900 hover:bg-stone-200 rounded transition-colors"
                          title="View Details"
                          aria-label={`View quotation ${q.quotation_number}`}
                        >
                          <Eye className="w-4 h-4" />
                        </button>

                        {(q.status === 'DRAFT' || q.status === 'SENT') && !isExpiredByDate(q) && (
                          <button
                            type="button"
                            onClick={() => handleOpenEdit(q)}
                            className="p-2 text-stone-600 hover:text-amber-800 hover:bg-amber-100 rounded transition-colors"
                            title="Edit Quotation"
                            aria-label={`Edit quotation ${q.quotation_number}`}
                          >
                            <Pencil className="w-4 h-4" />
                          </button>
                        )}

                        <button
                          type="button"
                          onClick={() => handleDirectPrint(q.id)}
                          className="p-2 text-amber-700 hover:text-amber-900 hover:bg-amber-100 rounded transition-colors"
                          title="Print Estimate Slip"
                          aria-label={`Print quotation ${q.quotation_number}`}
                        >
                          <Printer className="w-4 h-4" />
                        </button>

                        {q.status !== 'CONVERTED' && q.status !== 'EXPIRED' && !isExpiredByDate(q) && !isAdmin && (q.requires_admin_conversion || Number(q.loading_fee || 0) > 0) && (
                          <span
                            className="inline-flex items-center px-2.5 py-1 bg-amber-100 text-amber-900 rounded text-[11px] font-bold"
                            title="This estimate includes a loading fee, so an ADMIN must convert it to a sale. A cashier cannot convert it."
                          >
                            ADMIN must convert (loading fee)
                          </span>
                        )}

                        {q.status !== 'CONVERTED' && q.status !== 'EXPIRED' && !isExpiredByDate(q) && (isAdmin || !(q.requires_admin_conversion || Number(q.loading_fee || 0) > 0)) && (
                          <button
                            type="button"
                            onClick={() => handleOpenConvert(q)}
                            className="inline-flex items-center space-x-1 px-2.5 py-1 bg-emerald-700 hover:bg-emerald-800 text-white rounded text-[11px] font-bold transition-colors"
                            title="Convert to Confirmed Sale Invoice"
                          >
                            <CheckCircle className="w-3 h-3" />
                            <span>Convert to Sale</span>
                          </button>
                        )}

                        {/* F-08: quotation delete is ADMIN-only on the
                            backend; never show it to a cashier. */}
                        {isAdmin && (
                        <button
                          type="button"
                          onClick={() => handleDelete(q.id)}
                          className="p-2 text-stone-400 hover:text-rose-600 hover:bg-rose-50 rounded transition-colors"
                          title="Delete"
                          aria-label={`Delete quotation ${q.quotation_number}`}
                        >
                          <Trash2 className="w-4 h-4" />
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
      </div>

      {/* Item 16 pagination: X of Y (Y = backend total when sent, else
          loaded count, '+' while a full page suggests more) + Load More. */}
      <div className="flex items-center justify-between gap-3 px-1">
        <span className="text-xs text-stone-500">
          Showing <strong className="text-stone-800">{quotations.length}</strong> of{' '}
          <strong className="text-stone-800">
            {totalCount !== null ? totalCount : hasMore ? `${quotations.length}+` : quotations.length}
          </strong> quotations loaded
        </span>
        {hasMore && (
          <button type="button" onClick={() => fetchQuotations(true)} disabled={isLoadingMore} className="inline-flex items-center space-x-1.5 px-4 py-2 bg-amber-700 hover:bg-amber-800 disabled:opacity-50 text-white rounded-lg text-xs font-bold shadow-xs transition-colors">
            <RefreshCw className={`w-3.5 h-3.5 ${isLoadingMore ? 'animate-spin' : ''}`} />
            <span>{isLoadingMore ? 'Loading...' : 'Load More'}</span>
          </button>
        )}
      </div>

      {/* ================= MODAL: CREATE ESTIMATE ================= */}
      {showCreateModal && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-stone-900/60 backdrop-blur-xs p-4">
          <div className="bg-white rounded-xl shadow-2xl max-w-4xl w-full max-h-[92vh] flex flex-col overflow-hidden">
            {/* Modal Header */}
            <div className="p-4 bg-stone-900 text-white flex justify-between items-center shrink-0">
              <div className="flex items-center space-x-2">
                <FileCheck className="w-5 h-5 text-amber-500" />
                <h3 className="font-bold text-sm">
                  {editingQuotation
                    ? `Edit Quotation ${editingQuotation.quotation_number || ''}`
                    : 'Create New Quotation / Kaccha Bill'}
                </h3>
              </div>
              <button
                type="button"
                onClick={handleCloseQuotationForm}
                className="text-stone-400 hover:text-white p-2"
                aria-label={editingQuotation ? 'Close edit quotation' : 'Close create quotation'}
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

            <form onSubmit={handleCreateSubmit} className="flex-1 overflow-y-auto p-6 space-y-5">
              {/* Customer & Project Info */}
              <div className="grid grid-cols-1 sm:grid-cols-3 gap-3 bg-stone-50 p-4 rounded-xl border border-stone-200">
                <div>
                  <label className="block text-xs font-bold text-stone-700 mb-1">
                    Select Existing Contractor / Customer
                  </label>
                  <select
                    value={selectedCustomerId}
                    onChange={handleCustomerSelect}
                    className="w-full px-3 py-1.5 bg-white border border-stone-300 rounded-lg text-xs"
                  >
                    <option value="">-- Or type walk-in contractor below --</option>
                    {customers.map((c) => (
                      <option key={c.id} value={c.id}>
                        {c.name} ({c.phone || 'No phone'})
                      </option>
                    ))}
                  </select>
                </div>

                <div>
                  <label className="block text-xs font-bold text-stone-700 mb-1">
                    Contractor / Client Name *
                  </label>
                  <input
                    type="text"
                    required
                    placeholder="e.g. Contractor Tariq Javed"
                    value={customerName}
                    onChange={(e) => setCustomerName(e.target.value)}
                    className="w-full px-3 py-1.5 bg-white border border-stone-300 rounded-lg text-xs font-bold text-stone-900"
                  />
                </div>

                <div>
                  <label className="block text-xs font-bold text-stone-700 mb-1">
                    Contact Phone (WhatsApp)
                  </label>
                  <input
                    type="text"
                    placeholder="0300-1234567"
                    aria-label="0300-1234567"
                    value={customerPhone}
                    onChange={(e) => setCustomerPhone(e.target.value)}
                    className="w-full px-3 py-1.5 bg-white border border-stone-300 rounded-lg text-xs"
                  />
                </div>

                <div className="sm:col-span-2">
                  <label className="block text-xs font-bold text-stone-700 mb-1">
                    Project / Site Description
                  </label>
                  <input
                    type="text"
                    placeholder="e.g. 1-Kanal House Plumbing & Sanitary Package (Bahria Phase 7)"
                    value={projectTitle}
                    onChange={(e) => setProjectTitle(e.target.value)}
                    className="w-full px-3 py-1.5 bg-white border border-stone-300 rounded-lg text-xs"
                  />
                </div>

                <div>
                  <label className="block text-xs font-bold text-stone-700 mb-1">
                    Valid Until Date
                  </label>
                  <input
                    type="date"
                    value={validUntil}
                    onChange={(e) => setValidUntil(e.target.value)}
                    className="w-full px-3 py-1.5 bg-white border border-stone-300 rounded-lg text-xs"
                  />
                </div>
              </div>

              {/* Product Picker */}
              <div className="space-y-3">
                <div className="flex justify-between items-center">
                  <h4 className="font-bold text-xs text-stone-800 uppercase tracking-wider">
                    Add Items to Estimate ({items.length})
                  </h4>
                </div>

                {pickerError && (
                  <p role="alert" className="text-[11px] font-semibold text-red-700">{pickerError}</p>
                )}
                {productSearch.trim() && !pickerLoading && !pickerError && pickerTotal !== null && (
                  <p className="text-[11px] text-stone-500">
                    {pickerTotal === 0
                      ? `No products match "${productSearch.trim()}".`
                      : `Showing ${pickerProducts.length} of ${pickerTotal} matching products${pickerTotal > pickerProducts.length ? ' — type more to narrow the list' : ''}.`}
                  </p>
                )}
                {pickerLoading && (
                  <p className="text-[11px] text-stone-500">Searching products...</p>
                )}
                <div className="relative">
                  <Search className="w-4 h-4 absolute left-3 top-1/2 -translate-y-1/2 text-stone-400" />
                  <input
                    type="text"
                    placeholder="Search product by name, brand, SKU or pipe/fitting size..."
                    aria-label="Search product by name, brand, SKU or pipe/fitting size"
                    value={productSearch}
                    onChange={(e) => setProductSearch(e.target.value)}
                    className="w-full pl-9 pr-4 py-2 bg-stone-50 border border-stone-300 rounded-lg text-xs"
                  />

                  {filteredProducts.length > 0 && (
                    <div className="absolute left-0 right-0 top-full mt-1 bg-white border border-stone-300 rounded-lg shadow-lg z-20 overflow-hidden divide-y divide-stone-100">
                      {filteredProducts.map((p) => (
                        <button
                          type="button"
                          key={p.id}
                          onClick={() => handleAddItem(p)}
                          className="w-full p-2.5 hover:bg-amber-50 cursor-pointer flex justify-between items-center text-xs text-left"
                        >
                          <div>
                            <span className="font-bold text-stone-900">{p.name}</span>
                            <span className="text-[11px] text-stone-400 ml-2 font-mono">
                              SKU: {p.sku} • {p.brand}
                            </span>
                          </div>
                          <div className="text-right">
                            <span className="font-bold text-amber-800">
                              Rs. {Number(p.selling_price).toLocaleString()}
                            </span>
                            <span className="text-[11px] text-stone-500 block">
                              Stock: {p.current_stock} {p.unit}
                            </span>
                          </div>
                        </button>
                      ))}
                    </div>
                  )}
                </div>

                {/* Items Table */}
                <div className="border border-stone-200 rounded-lg overflow-x-auto">
                  <div className="overflow-x-auto">
                  <table className="w-full text-left border-collapse text-xs">
                    <thead>
                      <tr className="bg-stone-100 text-stone-600 font-bold uppercase text-[11px]">
                        <th className="py-2 px-3">Item Description</th>
                        <th className="py-2 px-3 text-center w-28">Quantity</th>
                        <th className="py-2 px-3 text-right w-32">Quotation Rate (Rs.)</th>
                        <th className="py-2 px-3 text-right w-32">Line Total</th>
                        <th className="py-2 px-3 text-center w-12"></th>
                      </tr>
                    </thead>
                    <tbody className="divide-y divide-stone-200">
                      {items.length === 0 ? (
                        <tr>
                          <td colSpan={5} className="py-8 text-center text-stone-400">
                            Search and select products above to add to this estimate.
                          </td>
                        </tr>
                      ) : (
                        items.map((item, idx) => (
                          <tr key={idx} className="hover:bg-stone-50">
                            <td className="py-2 px-3 font-semibold text-stone-900">
                              {item.product_name}
                            </td>

                            <td className="py-2 px-3 text-center">
                              <div className="inline-flex items-center space-x-1 border border-stone-300 rounded px-1.5 py-0.5 bg-white">
                                <button
                                  type="button"
                                  onClick={() => handleUpdateItemQty(idx, -1)}
                                  className="text-stone-500 hover:text-stone-900 px-1 font-bold"
                                >
                                  -
                                </button>
                                <input
                                  type="number"
                                  inputMode="decimal"
                                  step="0.5"
                                  min="0"
                                  aria-label={`Quantity for ${item.product_name}`}
                                  value={item.quantity}
                                  onChange={(e) => handleSetItemQty(idx, Number(e.target.value))}
                                  className="font-bold w-16 text-center focus:outline-none"
                                />
                                <button
                                  type="button"
                                  onClick={() => handleUpdateItemQty(idx, 1)}
                                  className="text-stone-500 hover:text-stone-900 px-1 font-bold"
                                >
                                  +
                                </button>
                              </div>
                            </td>

                            <td className="py-2 px-3 text-right">
                              <input
                                type="number"
                                min="0"
                                step="any"
                                disabled={!isAdmin}
                                title={isAdmin ? undefined : 'Custom quotation rates are ADMIN only; cashiers quote the retail rate'}
                                value={item.unit_price}
                                onChange={(e) => handleUpdateItemPrice(idx, Number(e.target.value))}
                                className="w-24 px-1.5 py-0.5 border border-stone-300 rounded text-right font-bold text-xs disabled:bg-stone-100 disabled:text-stone-500"
                              />
                            </td>

                            <td className="py-2 px-3 text-right font-bold text-stone-900">
                              Rs. {Number(item.quantity * item.unit_price).toLocaleString()}
                            </td>

                            <td className="py-2 px-3 text-center">
                              <button
                                type="button"
                                onClick={() => handleRemoveItem(idx)}
                                className="text-stone-400 hover:text-rose-600 p-2"
                                aria-label={`Remove ${item.product_name} from quotation`}
                                title="Remove item"
                              >
                                <Trash2 className="w-4 h-4" />
                              </button>
                            </td>
                          </tr>
                        ))
                      )}
                    </tbody>
                  </table>
                  </div>
                </div>
              </div>

              {/* Total Summary & Notes */}
              <div className="grid grid-cols-1 sm:grid-cols-2 gap-4 pt-2">
                <div>
                  <label className="block text-xs font-bold text-stone-700 mb-1">
                    Terms & Notes
                  </label>
                  <textarea
                    rows={3}
                    value={notes}
                    onChange={(e) => setNotes(e.target.value)}
                    className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs"
                  />
                </div>

                <div className="bg-stone-50 p-4 rounded-xl border border-stone-200 space-y-2 text-xs font-medium">
                  <div className="flex justify-between text-stone-600">
                    <span>Subtotal:</span>
                    <span className="font-bold text-stone-900">
                      Rs. {Number(subtotal).toLocaleString()}
                    </span>
                  </div>

                  <div className="flex justify-between items-center text-stone-600">
                    <span>
                      Project Discount (Rs.):
                      {!isAdmin && (
                        <span className="block text-[11px] text-stone-400">
                          Cashier limit {CASHIER_DISCOUNT_CAP_PERCENT}% (max Rs. {cashierDiscountCapRs(subtotal).toLocaleString()})
                        </span>
                      )}
                    </span>
                    <input
                      type="number"
                      min="0"
                      value={discountAmount}
                      onChange={(e) => setDiscountAmount(Number(e.target.value))}
                      className="w-24 px-2 py-0.5 border border-stone-300 rounded text-right font-bold text-xs text-rose-700"
                    />
                  </div>

                  {editingQuotation && editingLoadingFee > 0 && (
                    <div className="flex justify-between text-stone-600">
                      <span>Loading / Unloading Fee (kept as-is):</span>
                      <span className="font-bold text-stone-900">
                        Rs. {Number(editingLoadingFee).toLocaleString()}
                      </span>
                    </div>
                  )}

                  <div className="pt-2 border-t border-stone-200 flex justify-between items-center font-black text-sm">
                    <span className="text-stone-900">Grand Total Estimate:</span>
                    <span className="text-base text-amber-800">
                      Rs. {Number(grandTotal).toLocaleString()}
                    </span>
                  </div>
                </div>
              </div>

              {/* Actions */}
              <div className="flex justify-end space-x-2 pt-3 border-t border-stone-200">
                <button
                  type="button"
                  onClick={handleCloseQuotationForm}
                  className="px-4 py-2 border border-stone-300 text-stone-700 rounded-lg text-xs font-semibold hover:bg-stone-50"
                >
                  Cancel
                </button>
                <button
                  type="submit"
                  disabled={isSubmitting}
                  className="px-5 py-2 bg-amber-700 hover:bg-amber-800 text-white rounded-lg text-xs font-bold transition-colors"
                >
                  {isSubmitting
                    ? editingQuotation
                      ? 'Saving...'
                      : 'Creating...'
                    : editingQuotation
                      ? 'Save Changes'
                      : 'Save & Generate Estimate'}
                </button>
              </div>
            </form>
          </div>
        </div>
      )}

      {/* ================= MODAL: VIEW & PRINT QUOTATION ================= */}
      {viewingQuotation && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-stone-900/60 backdrop-blur-xs p-4">
          <div className="bg-white rounded-xl shadow-2xl max-w-2xl w-full max-h-[92vh] flex flex-col overflow-hidden">
            <div className="p-4 bg-stone-900 text-white flex justify-between items-center shrink-0">
              <span className="font-bold text-xs uppercase tracking-wider text-stone-300">
                Printable Estimate Document
              </span>
              <div className="flex items-center space-x-2">
                <button
                  type="button"
                  onClick={() => handlePrintQuotation(viewingQuotation)}
                  className="inline-flex items-center space-x-1 px-3 py-1 bg-amber-700 hover:bg-amber-800 text-white rounded text-xs font-bold shadow-xs cursor-pointer"
                >
                  <Printer className="w-3.5 h-3.5" />
                  <span>Print Slip</span>
                </button>
                <button
                  type="button"
                  onClick={() => setViewingQuotation(null)}
                  className="text-stone-400 hover:text-white cursor-pointer p-2"
                  aria-label="Close quotation details"
                >
                  <X className="w-5 h-5" />
                </button>
              </div>
            </div>

            <div className="p-8 overflow-y-auto space-y-6 text-stone-900 text-xs font-sans print:p-0">
              {/* Store Header */}
              <div className="text-center border-b pb-4 border-stone-300">
                <h2 className="text-xl font-black tracking-tight uppercase">
                  {settings.store_name}
                </h2>
                <p className="text-stone-600 text-xs">{settings.tagline}</p>
                <p className="text-[11px] text-stone-500 mt-1">
                  {[
                    settings.owner_name ? `Proprietor: ${settings.owner_name}` : '',
                    settings.phone ? `Phone: ${settings.phone}` : '',
                    settings.address || '',
                  ].filter(Boolean).join(' • ')}
                </p>
                <div className="mt-2 inline-block px-3 py-1 bg-stone-100 rounded text-xs font-bold uppercase tracking-widest text-stone-800">
                  PROJECT QUOTATION / ESTIMATE SLIP
                </div>
              </div>

              {/* Meta */}
              <div className="grid grid-cols-2 gap-4 pb-4 border-b border-stone-200">
                <div>
                  <span className="text-[11px] text-stone-500 uppercase font-bold block">
                    Client / Contractor
                  </span>
                  <div className="font-bold text-stone-900 text-sm">{viewingQuotation.customer_name}</div>
                  {viewingQuotation.customer_phone && (
                    <div className="text-stone-600 font-mono">{viewingQuotation.customer_phone}</div>
                  )}
                  <div className="text-stone-500 mt-1">
                    Project: <span className="font-semibold text-stone-800">{viewingQuotation.project_title}</span>
                  </div>
                </div>

                <div className="text-right">
                  <span className="text-[11px] text-stone-500 uppercase font-bold block">
                    Quotation Reference
                  </span>
                  <div className="font-bold text-amber-800 font-mono text-sm">
                    {viewingQuotation.quotation_number}
                  </div>
                  <div className="text-stone-500">
                    Date: {new Date(viewingQuotation.created_at).toLocaleDateString('en-PK')} • {new Date(viewingQuotation.created_at).toLocaleTimeString('en-PK', { hour: '2-digit', minute: '2-digit', hour12: true })}
                  </div>
                  <div className="text-stone-500">
                    Valid Until: {new Date(viewingQuotation.valid_until).toLocaleDateString('en-PK')}
                  </div>
                  {viewingQuotation.status && (
                    <div className="text-stone-500">
                      Status: <span className="font-bold text-stone-800">{viewingQuotation.status}</span>
                    </div>
                  )}
                </div>
              </div>

              {/* Items */}
              <div className="overflow-x-auto">
              <table className="w-full text-left border-collapse text-xs">
                <thead>
                  <tr className="border-b-2 border-stone-300 font-bold uppercase text-[11px]">
                    <th className="py-2">Item</th>
                    <th className="py-2 text-center">Qty</th>
                    <th className="py-2 text-right">Rate</th>
                    <th className="py-2 text-right">Amount</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-stone-200">
                  {viewingQuotation.items?.map((it: any, idx: number) => (
                    <tr key={idx}>
                      <td className="py-2">
                        <div className="font-bold text-stone-900">{it.product_name}</div>
                        <span className="text-[11px] text-stone-400">{it.sku}</span>
                      </td>
                      <td className="py-2 text-center font-bold">
                        {it.quantity} {it.unit}
                      </td>
                      <td className="py-2 text-right">Rs. {Number(it.unit_price).toLocaleString()}</td>
                      <td className="py-2 text-right font-bold text-stone-900">
                        Rs. {Number(it.line_total).toLocaleString()}
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
              </div>

              {/* Total Box */}
              <div className="border-t-2 border-stone-300 pt-3 space-y-1.5 text-right font-medium">
                <div className="flex justify-between">
                  <span className="text-stone-500">Subtotal:</span>
                  <span>Rs. {Number(viewingQuotation.subtotal).toLocaleString()}</span>
                </div>
                {Number(viewingQuotation.loading_fee || 0) > 0 && (
                  <div className="flex justify-between">
                    <span className="text-stone-500">Loading / Unloading Fee:</span>
                    <span>Rs. {formatMoney(viewingQuotation.loading_fee)}</span>
                  </div>
                )}
                {viewingQuotation.discount_amount > 0 && (
                  <div className="flex justify-between text-rose-700">
                    <span>Discount:</span>
                    <span>- Rs. {formatMoney(viewingQuotation.discount_amount)}</span>
                  </div>
                )}
                <div className="flex justify-between font-black text-sm text-stone-900 pt-1 border-t">
                  <span>Grand Total Estimate:</span>
                  <span className="text-base text-amber-800">
                    Rs. {Number(viewingQuotation.grand_total).toLocaleString()}
                  </span>
                </div>
              </div>

              {/* Terms */}
              {cleanQuotationNotes(viewingQuotation.notes) && (
                <div className="p-3 bg-stone-50 rounded border border-stone-200 text-[11px] text-stone-600">
                  <strong>Terms & Conditions:</strong> {cleanQuotationNotes(viewingQuotation.notes)}
                </div>
              )}

              {/* Signature lines */}
              <div className="grid grid-cols-2 gap-8 pt-8 text-center text-[11px] text-stone-500">
                <div className="border-t border-stone-300 pt-2">Client / Contractor Acceptance</div>
                <div className="border-t border-stone-300 pt-2">For {settings.store_name}</div>
              </div>
            </div>
          </div>
        </div>
      )}

      {/* ================= MODAL: CONVERT TO SALE ================= */}
      {convertingQuotation && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-stone-900/60 backdrop-blur-xs p-4">
          <div className="bg-white rounded-xl shadow-2xl max-w-lg w-full max-h-[92vh] overflow-y-auto">
            <div className="p-4 bg-emerald-900 text-white flex justify-between items-center">
              <div className="flex items-center space-x-2">
                <CheckCircle className="w-5 h-5 text-emerald-400" />
                <h3 className="font-bold text-sm">Convert Estimate to Confirmed Sale</h3>
              </div>
              <button
                type="button"
                onClick={() => setConvertingQuotation(null)}
                className="text-stone-400 hover:text-white p-2"
                aria-label="Close convert to sale"
              >
                <X className="w-5 h-5" />
              </button>
            </div>

            <div className="p-6 space-y-4 text-xs">
              <div className="p-3 bg-stone-50 border border-stone-200 rounded-lg space-y-1">
                <div className="text-stone-500">Estimate Reference:</div>
                <div className="font-bold text-stone-900 text-sm">
                  {convertingQuotation.quotation_number} ({convertingQuotation.customer_name})
                </div>
                <div className="text-amber-800 font-black text-base mt-1">
                  Grand Total: Rs. {Number(convertingQuotation.grand_total).toLocaleString()}
                </div>
              </div>

              <div>
                <label className="block text-xs font-bold text-stone-700 mb-1">
                  Payment Method
                </label>
                <select
                  value={convertPaymentMethod}
                  onChange={(e) => setConvertPaymentMethod(e.target.value)}
                  className="w-full px-3 py-2 border border-stone-300 rounded-lg font-bold text-stone-800"
                >
                  <option value="Cash">Cash Drawer</option>
                  <option value="Bank Transfer">Bank Transfer (Meezan/HBL)</option>
                  <option value="EasyPaisa/JazzCash">EasyPaisa / JazzCash</option>
                  <option value="Card">Credit/Debit Card</option>
                </select>
              </div>

              <div>
                <label className="block text-xs font-bold text-stone-700 mb-1">
                  Amount Received Now (Rs.)
                </label>
                <input
                  type="number"
                  min="0"
                  max={convertingQuotation.grand_total}
                  value={convertPaidAmount}
                  onChange={(e) => setConvertPaidAmount(Number(e.target.value))}
                  className="w-full px-3 py-2 border border-stone-300 rounded-lg font-bold text-emerald-700 text-sm"
                />
                <span className="text-[11px] text-stone-400">
                  Remaining Rs. {Math.max(0, convertingQuotation.grand_total - convertPaidAmount).toLocaleString()} will be charged to contractor's Khata (Credit).
                </span>
              </div>

              {/* Delivery / pickup truth: converting does not assume
                  the customer took the goods. Default: Pending. */}
              <div>
                <label className="block text-xs font-bold text-stone-700 mb-1">
                  Delivery / Pickup
                </label>
                <div className="grid grid-cols-3 gap-2" role="radiogroup" aria-label="Delivery status">
                  {([
                    { value: 'DELIVERED', label: 'Delivered now', hint: 'Customer took everything' },
                    { value: 'PENDING_DELIVERY', label: 'Pending pickup', hint: 'Nothing taken yet' },
                    { value: 'PARTIAL_DELIVERY', label: 'Partial', hint: 'Some items taken' },
                  ] as const).map((opt) => (
                    <button
                      key={opt.value}
                      type="button"
                      role="radio"
                      aria-checked={convertDeliveryStatus === opt.value}
                      onClick={() => setConvertDeliveryStatus(opt.value)}
                      className={`px-2 py-2 rounded-lg border text-left transition-colors ${
                        convertDeliveryStatus === opt.value
                          ? 'border-emerald-700 bg-emerald-50 text-emerald-900'
                          : 'border-stone-300 bg-white text-stone-700 hover:bg-stone-50'
                      }`}
                    >
                      <span className="block font-bold">{opt.label}</span>
                      <span className="block text-[11px] text-stone-500">{opt.hint}</span>
                    </button>
                  ))}
                </div>

                {convertDeliveryStatus === 'PARTIAL_DELIVERY' && (
                  <div className="mt-2 border border-stone-200 rounded-lg divide-y divide-stone-100 max-h-56 overflow-y-auto">
                    {convertItemsLoading ? (
                      <p className="p-3 text-stone-500">Loading quotation items...</p>
                    ) : convertItemsError ? (
                      <p className="p-3 text-rose-700 font-semibold" role="alert">{convertItemsError}</p>
                    ) : !convertItems || convertItems.length === 0 ? (
                      <p className="p-3 text-stone-500">No items found on this quotation.</p>
                    ) : (
                      convertItems.map((it: any) => (
                        <div key={it.id} className="flex items-center justify-between gap-3 p-2.5">
                          <div className="min-w-0">
                            <div className="font-bold text-stone-800 truncate">{it.product_name || 'Item'}</div>
                            <div className="text-[11px] text-stone-500">
                              Quoted: {Number(it.quantity)} {it.unit || ''}
                            </div>
                          </div>
                          <label className="flex items-center space-x-1.5 shrink-0">
                            <span className="text-[11px] font-bold text-stone-500">Delivered</span>
                            <input
                              type="number"
                              min="0"
                              max={Number(it.quantity)}
                              step="any"
                              aria-label={`Delivered quantity for ${it.product_name || 'item'}`}
                              value={convertDeliveredQty[Number(it.id)] ?? 0}
                              onChange={(e) =>
                                setConvertDeliveredQty((prev) => ({
                                  ...prev,
                                  [Number(it.id)]: Math.max(0, Number(e.target.value) || 0),
                                }))
                              }
                              className="w-20 px-2 py-1.5 border border-stone-300 rounded-lg font-bold text-stone-800 text-right"
                            />
                            <span className="text-[11px] text-stone-500">{it.unit || ''}</span>
                          </label>
                        </div>
                      ))
                    )}
                  </div>
                )}
                {convertDeliveryStatus !== 'PARTIAL_DELIVERY' && convertItemsError && (
                  <p className="mt-1.5 text-[11px] text-stone-400">{convertItemsError}</p>
                )}
              </div>

              {convertError && (
                <div className="p-3 rounded-lg bg-rose-50 border border-rose-200 text-rose-800 font-semibold flex items-start space-x-2" role="alert">
                  <AlertCircle className="w-4 h-4 shrink-0 mt-0.5" />
                  <span>{convertError}</span>
                </div>
              )}

              <div className="flex justify-end space-x-2 pt-3 border-t border-stone-200">
                <button
                  type="button"
                  onClick={() => setConvertingQuotation(null)}
                  className="px-4 py-2 border border-stone-300 text-stone-700 rounded-lg font-semibold"
                >
                  Cancel
                </button>
                <button
                  type="button"
                  onClick={handleConfirmConvert}
                  disabled={isConverting}
                  className="px-5 py-2 bg-emerald-700 hover:bg-emerald-800 text-white rounded-lg font-bold transition-colors"
                >
                  {isConverting ? 'Processing...' : 'Confirm & Generate Invoice'}
                </button>
              </div>
            </div>
          </div>
        </div>
      )}
      {/* In-app toast (conversion result etc.) */}
      {toast && (
        <div
          role={toast.kind === 'error' ? 'alert' : 'status'}
          className={`fixed bottom-5 right-5 z-[60] max-w-sm rounded-xl border p-3.5 shadow-xl flex items-start space-x-2.5 text-xs font-semibold ${
            toast.kind === 'success'
              ? 'bg-emerald-50 border-emerald-300 text-emerald-900'
              : 'bg-rose-50 border-rose-300 text-rose-900'
          }`}
        >
          {toast.kind === 'success' ? (
            <CheckCircle className="w-5 h-5 text-emerald-600 shrink-0" />
          ) : (
            <AlertCircle className="w-5 h-5 text-rose-600 shrink-0" />
          )}
          <span className="flex-1">{toast.message}</span>
          <button
            type="button"
            onClick={() => setToast(null)}
            className="p-2 -m-1 text-stone-500 hover:text-stone-900 rounded"
            aria-label="Dismiss notification"
          >
            <X className="w-4 h-4" />
          </button>
        </div>
      )}
    </div>
  );
};
