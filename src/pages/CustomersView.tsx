import React, { useState, useEffect, useRef } from 'react';
import {
  Users,
  Search,
  UserPlus,
  DollarSign,
  AlertCircle,
  Phone,
  MapPin,
  CheckCircle2,
  Pencil,
  Trash2,
  X,
  RefreshCw,
} from 'lucide-react';
import { apiRequest } from '../services/api';
import {
  Branch,
  Customer,
  CustomerInvoice,
  CustomerInvoicesResponse,
  CustomerInvoicesSummary,
  CustomerLedgerEntry,
  CustomerLedgerSummary,
  Sale,
} from '../types';
import { ReceiptModal } from '../components/pos/ReceiptModal';
import { idempotencyKeyFor, IdempotencyRef } from '../utils/idempotency';

import { useAuth } from '../context/AuthContext';
import { formatMoney } from '../utils/format';

export const CustomersView: React.FC = () => {
  const { user, currentBranch } = useAuth();
  const [branchOptions, setBranchOptions] = useState<Branch[]>([]);
  const isAdmin = user?.role === 'ADMIN';
  const [customers, setCustomers] = useState<Customer[]>([]);
  // Audit item 39: KPI totals come from the UNFILTERED directory (and the
  // backend summary), never from search/dues-filtered rows. Null until
  // the first unfiltered load succeeds.
  const [kpiTotals, setKpiTotals] = useState<{
    totalAccounts: number;
    accountsWithDue: number;
    totalMarketDue: number;
  } | null>(null);
  const [isLoading, setIsLoading] = useState(true);
  const [search, setSearch] = useState('');
  const [hasDuesOnly, setHasDuesOnly] = useState(false);

  // New Customer Modal
  const [showAddModal, setShowAddModal] = useState(false);
  const [newCustomer, setNewCustomer] = useState({
    name: '',
    phone: '',
    email: '',
    address: '',
    credit_limit: '',
  });

  // Payment (Vasooli) Modal
  const [paymentCustomer, setPaymentCustomer] = useState<Customer | null>(null);
  const [paymentAmount, setPaymentAmount] = useState('');
  const [paymentMethod, setPaymentMethod] = useState('Cash');
  const [paymentNotes, setPaymentNotes] = useState('');
  const [paymentRef, setPaymentRef] = useState('');
  const [isProcessingPayment, setIsProcessingPayment] = useState(false);
  const [paymentError, setPaymentError] = useState('');
  // Payload-bound keys (utils/idempotency): same payload retry reuses
  // the key, an edited amount mints a new one — the old form-open key
  // collided (409/replay) when the amount was corrected after a failure.
  const paymentIdempotencyRef = useRef<IdempotencyRef>(null);
  const openingIdempotencyRef = useRef<IdempotencyRef>(null);
  const reversalIdempotencyRef = useRef<IdempotencyRef>(null);
  const voidOpeningIdempotencyRef = useRef<IdempotencyRef>(null);
  const [paymentResult, setPaymentResult] = useState('');
  const [createError, setCreateError] = useState('');
  // L-11: double-submit guard + per-field required errors.
  const [isCreatingCustomer, setIsCreatingCustomer] = useState(false);
  const creatingCustomerRef = useRef(false);
  const [createFieldErrors, setCreateFieldErrors] = useState<Record<string, string>>({});
  const [listError, setListError] = useState('');

  // Opening Udhaar (ADMIN) Modal
  const [openingCustomer, setOpeningCustomer] = useState<Customer | null>(null);
  const [openingForm, setOpeningForm] = useState({
    amount: '',
    branch_id: '',
    original_debt_date: '',
    source_reference: '',
    notes: '',
  });
  const [openingError, setOpeningError] = useState('');
  const [openingResult, setOpeningResult] = useState('');
  const [isSavingOpening, setIsSavingOpening] = useState(false);

  // Khata Ledger Modal
  const [ledgerCustomer, setLedgerCustomer] = useState<Customer | null>(null);
  const [ledgerData, setLedgerData] = useState<CustomerLedgerEntry[]>([]);
  const [ledgerSummary, setLedgerSummary] = useState<CustomerLedgerSummary | null>(null);
  const [ledgerError, setLedgerError] = useState('');
  const [isLoadingLedger, setIsLoadingLedger] = useState(false);
  const [ledgerVisibleCount, setLedgerVisibleCount] = useState(100);
  const [visibleCount, setVisibleCount] = useState(100);

  // Customer Invoices tab (all bills of one customer, by mobile number)
  const [statementTab, setStatementTab] = useState<'ledger' | 'invoices'>('ledger');
  const [customerInvoices, setCustomerInvoices] = useState<CustomerInvoice[]>([]);
  const [invoicesSummary, setInvoicesSummary] = useState<CustomerInvoicesSummary | null>(null);
  const [invoicesError, setInvoicesError] = useState('');
  const [isLoadingInvoices, setIsLoadingInvoices] = useState(false);
  const [invoiceSearch, setInvoiceSearch] = useState('');
  const [invoiceStatusFilter, setInvoiceStatusFilter] = useState('ALL');
  const [invoicesHasMore, setInvoicesHasMore] = useState(false);
  const [invoicesFilteredCount, setInvoicesFilteredCount] = useState(0);
  const [selectedInvoiceSale, setSelectedInvoiceSale] = useState<Sale | null>(null);
  const [isLoadingInvoiceSale, setIsLoadingInvoiceSale] = useState(false);

  // Payment Reversal (ADMIN) Modal
  const [reversalEntry, setReversalEntry] = useState<CustomerLedgerEntry | null>(null);
  const [reversalReason, setReversalReason] = useState('');
  const [reversalError, setReversalError] = useState('');
  const [reversalResult, setReversalResult] = useState('');
  const [isReversing, setIsReversing] = useState(false);

  // Edit / Delete Customer (delete is ADMIN only; cashiers may edit
  // directory fields but not the mobile number or credit limit)
  const [editCustomer, setEditCustomer] = useState<Customer | null>(null);
  const [editForm, setEditForm] = useState({
    name: '',
    phone: '',
    email: '',
    address: '',
    credit_limit: '',
  });
  const [editError, setEditError] = useState('');
  const [isSavingEdit, setIsSavingEdit] = useState(false);
  const [deleteCustomer, setDeleteCustomer] = useState<Customer | null>(null);
  const [deleteError, setDeleteError] = useState('');
  const [isDeleting, setIsDeleting] = useState(false);
  const [actionMessage, setActionMessage] = useState('');

  // Void Opening Udhaar (ADMIN) Modal
  const [voidOpeningEntry, setVoidOpeningEntry] = useState<CustomerLedgerEntry | null>(null);
  const [voidOpeningReason, setVoidOpeningReason] = useState('');
  const [voidOpeningError, setVoidOpeningError] = useState('');
  const [voidOpeningResult, setVoidOpeningResult] = useState('');
  const [isVoidingOpening, setIsVoidingOpening] = useState(false);

  const customersSeqRef = useRef(0);
  const ledgerSeqRef = useRef(0);
  const invoicesSeqRef = useRef(0);
  const fetchCustomers = async () => {
    const seq = ++customersSeqRef.current;
    setIsLoading(true);
    try {
      let url = `/api/customers?search=${encodeURIComponent(search)}`;
      if (hasDuesOnly) url += `&balance_filter=due`;
      const isFiltered = search.trim() !== '' || hasDuesOnly;
      // Filtered rows for the table + unfiltered directory for KPIs.
      // When nothing is filtered one request serves both.
      const [res, kpiRes] = await Promise.all([
        apiRequest<Customer[]>(url),
        isFiltered ? apiRequest<Customer[]>('/api/customers') : Promise.resolve(null),
      ]);
      if (seq !== customersSeqRef.current) return;
      if (res.success && res.data) {
        setCustomers(res.data);
        setListError('');
      } else {
        setListError(res.message || 'Customers could not be loaded. Please try again.');
      }
      const unfiltered = isFiltered ? kpiRes : res;
      if (unfiltered && unfiltered.success && Array.isArray(unfiltered.data)) {
        const rows = unfiltered.data;
        const summary = (unfiltered as any).summary || {};
        const summaryAccounts = Number(summary.total_customers);
        const summaryDue = Number(summary.total_receivables);
        setKpiTotals({
          totalAccounts: Number.isFinite(summaryAccounts) ? summaryAccounts : rows.length,
          accountsWithDue: rows.filter((c) => Number(c.outstanding_balance || 0) > 0).length,
          totalMarketDue: Number.isFinite(summaryDue)
            ? summaryDue
            : rows.reduce((sum, c) => sum + (Number(c.outstanding_balance) || 0), 0),
        });
      }
      // If the unfiltered load fails, keep the previous KPI totals
      // rather than replacing them with search-result numbers.
    } catch (err) {
      console.error('Error fetching customers:', err);
      setListError('Customers could not be loaded. Please try again.');
    } finally {
      if (seq === customersSeqRef.current) setIsLoading(false);
    }
  };

  useEffect(() => {
    fetchCustomers();
  }, [hasDuesOnly]);

  const handleSearchSubmit = (e: React.FormEvent) => {
    e.preventDefault();
    fetchCustomers();
  };

  // Create Customer
  const handleCreateCustomer = async (e: React.FormEvent) => {
    e.preventDefault();
    if (creatingCustomerRef.current) return; // double-submit guard
    const failField = (id: string, msg: string) => {
      setCreateFieldErrors({ [id]: msg });
      setCreateError(msg);
      requestAnimationFrame(() => document.getElementById(id)?.focus());
    };
    if (!newCustomer.name.trim()) { failField('customer-name', 'Customer name is required.'); return; }
    // BIZ-12: mobile is the khata identity — required, canonical PK.
    if (!/^(\+92|0)3\d{9}$/.test(newCustomer.phone.replace(/[\s-]/g, ''))) {
      failField('customer-phone', 'A valid mobile number is required (e.g. 03001234567). It is the customer khata identity.');
      return;
    }
    if (isAdmin && newCustomer.credit_limit.trim() !== '') {
      const limit = Number(newCustomer.credit_limit);
      if (!Number.isFinite(limit) || limit < 0) {
        failField('customer-credit-limit', 'Credit limit must be a valid amount of Rs. 0 or more.');
        return;
      }
    }
    creatingCustomerRef.current = true;
    setIsCreatingCustomer(true);
    setCreateFieldErrors({});
    setCreateError('');
    try {
      const res = await apiRequest<{ success: boolean; data: Customer }>('/api/customers', {
        method: 'POST',
        body: JSON.stringify({
          name: newCustomer.name.trim(),
          phone: newCustomer.phone.trim(),
          email: newCustomer.email.trim(),
          address: newCustomer.address.trim(),
          // Credit limit is ADMIN-only: cashiers do not send the field at all.
          ...(isAdmin ? { credit_limit: Number(newCustomer.credit_limit) || 0 } : {}),
        }),
      });

      if (res.success) {
        setShowAddModal(false);
        setNewCustomer({
          name: '',
          phone: '',
          email: '',
          address: '',
          credit_limit: '',
        });
        fetchCustomers();
      } else {
        setCreateError(res.message || 'Customer could not be created. Please try again.');
      }
    } catch (err) {
      console.error('Error creating customer:', err);
      setCreateError('Customer could not be created. Please try again.');
    } finally {
      creatingCustomerRef.current = false;
      setIsCreatingCustomer(false);
    }
  };

  // Submit Payment / Vasooli
  const handlePaymentSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!paymentCustomer || !paymentAmount || isProcessingPayment) return;

    setIsProcessingPayment(true);
    setPaymentError('');
    setPaymentResult('');
    try {
      const payPayload = {
        amount: Number(paymentAmount),
        payment_method: paymentMethod,
        reference_no: paymentRef,
        notes: paymentNotes,
      };
      const res = await apiRequest<any>(
        `/api/customers/${paymentCustomer.id}/payments`,
        {
          method: 'POST',
          headers: {
            'Idempotency-Key': idempotencyKeyFor(
              paymentIdempotencyRef,
              { customer_id: paymentCustomer.id, ...payPayload },
              'khata'
            ),
          },
          body: JSON.stringify(payPayload),
        }
      );

      if (res.success && res.data) {
        const allocated = Number(res.data.allocated_amount || 0);
        const advance = Number(res.data.advance_amount || 0);
        const newBalance = Number(res.data.new_balance || 0);
        setPaymentResult(
          `Payment recorded. Allocated to udhaar: Rs. ${formatMoney(allocated)}` +
            (advance > 0 ? `, advance: Rs. ${formatMoney(advance)}` : '') +
            `. New balance: Rs. ${formatMoney(newBalance)}.`
        );
        // Success: next payment in this modal is a new attempt.
        paymentIdempotencyRef.current = null;
        setPaymentAmount('');
        setPaymentNotes('');
        setPaymentRef('');
        fetchCustomers();
      } else {
        setPaymentError(res.message || 'Payment could not be recorded. Please try again.');
      }
    } catch (err) {
      console.error('Error recording payment:', err);
      setPaymentError('Payment could not be recorded. Please try again.');
    } finally {
      setIsProcessingPayment(false);
    }
  };

  // View Ledger / Invoices statement
  const openLedger = async (customer: Customer, tab: 'ledger' | 'invoices' = 'ledger') => {
    setStatementTab(tab);
    setCustomerInvoices([]);
    setInvoicesSummary(null);
    setInvoicesError('');
    setInvoiceSearch('');
    setInvoiceStatusFilter('ALL');
    setInvoicesHasMore(false);
    setInvoicesFilteredCount(0);
    setLedgerCustomer(customer);
    if (tab === 'invoices') {
      fetchCustomerInvoices(customer.id, 0, '', 'ALL');
    }
    setLedgerData([]);
    setLedgerSummary(null);
    setLedgerError('');
    setLedgerVisibleCount(100);
    setIsLoadingLedger(true);
    const seq = ++ledgerSeqRef.current;
    try {
      const res = await apiRequest<{
        ledger: CustomerLedgerEntry[];
        summary: CustomerLedgerSummary;
      }>(`/api/customers/${customer.id}/ledger`);
      if (seq !== ledgerSeqRef.current) return;
      if (res.success && res.data) {
        setLedgerData(res.data.ledger || []);
        setLedgerSummary(res.data.summary || null);
      } else {
        setLedgerError(res.message || 'Ledger could not be loaded. Please try again.');
      }
    } catch (err) {
      console.error('Error fetching ledger:', err);
      setLedgerError('Ledger could not be loaded. Please try again.');
    } finally {
      if (seq === ledgerSeqRef.current) setIsLoadingLedger(false);
    }
  };

  // All invoices of one customer (newest first, paginated 50 at a time)
  const fetchCustomerInvoices = async (
    customerId: number,
    offset: number,
    searchText: string,
    statusFilter: string
  ) => {
    const seq = ++invoicesSeqRef.current;
    setIsLoadingInvoices(true);
    setInvoicesError('');
    try {
      const params = new URLSearchParams({ limit: '50', offset: String(offset) });
      if (searchText.trim()) params.set('search', searchText.trim());
      if (statusFilter !== 'ALL') params.set('status', statusFilter);
      const res = await apiRequest<CustomerInvoicesResponse>(
        `/api/customers/${customerId}/invoices?${params.toString()}`
      );
      if (seq !== invoicesSeqRef.current) return;
      if (res.success && res.data) {
        setCustomerInvoices((prev) =>
          offset === 0 ? res.data!.invoices || [] : [...prev, ...(res.data!.invoices || [])]
        );
        setInvoicesSummary(res.data.summary || null);
        setInvoicesHasMore(Boolean(res.data.pagination?.has_more));
        setInvoicesFilteredCount(res.data.pagination?.filtered_count ?? 0);
      } else {
        setInvoicesError(res.message || 'Invoices could not be loaded. Please try again.');
      }
    } catch (err) {
      console.error('Error fetching customer invoices:', err);
      setInvoicesError('Invoices could not be loaded. Please try again.');
    } finally {
      if (seq === invoicesSeqRef.current) setIsLoadingInvoices(false);
    }
  };

  const switchStatementTab = (tab: 'ledger' | 'invoices') => {
    setStatementTab(tab);
    if (tab === 'invoices' && ledgerCustomer && customerInvoices.length === 0 && !invoicesSummary) {
      fetchCustomerInvoices(ledgerCustomer.id, 0, invoiceSearch, invoiceStatusFilter);
    }
  };

  // Open the full bill (existing ReceiptModal: print / share / void)
  const openInvoiceReceipt = async (saleId: number) => {
    setIsLoadingInvoiceSale(true);
    try {
      const res = await apiRequest<Sale>(`/api/sales/${saleId}`);
      if (res.success && res.data) {
        setSelectedInvoiceSale(res.data);
      } else {
        setInvoicesError(res.message || 'Bill could not be loaded. Please try again.');
      }
    } catch (err) {
      console.error('Error loading invoice bill:', err);
      setInvoicesError('Bill could not be loaded. Please try again.');
    } finally {
      setIsLoadingInvoiceSale(false);
    }
  };

  // Opening Udhaar (ADMIN only)
  const openOpeningModal = async (customer: Customer) => {
    // AuthContext branches come from a route the PHP backend does not
    // expose, so load the real branch list for the ADMIN form here.
    if (branchOptions.length === 0) {
      const res = await apiRequest<Branch[]>('/api/branches');
      if (res.success && res.data) {
        setBranchOptions(res.data);
      } else {
        setOpeningError(res.message || 'Branches could not be loaded. Please try again.');
      }
    }
    setOpeningCustomer(customer);
    setOpeningError('');
    setOpeningResult('');
    setOpeningForm({
      amount: '',
      branch_id: currentBranch?.id ? String(currentBranch.id) : '',
      original_debt_date: '',
      source_reference: '',
      notes: '',
    });
  };

  const handleOpeningSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!openingCustomer || !openingForm.amount || !openingForm.branch_id) return;

    setIsSavingOpening(true);
    setOpeningError('');
    setOpeningResult('');
    try {
      const openingPayload = {
        amount: Number(openingForm.amount),
        branch_id: Number(openingForm.branch_id),
        original_debt_date: openingForm.original_debt_date || undefined,
        source_reference: openingForm.source_reference.trim() || undefined,
        notes: openingForm.notes.trim() || undefined,
      };
      const res = await apiRequest<any>(
        `/api/customers/${openingCustomer.id}/opening-receivables`,
        {
          method: 'POST',
          headers: {
            'Idempotency-Key': idempotencyKeyFor(
              openingIdempotencyRef,
              { customer_id: openingCustomer.id, ...openingPayload },
              'customer-opening'
            ),
          },
          body: JSON.stringify(openingPayload),
        }
      );

      if (res.success && res.data) {
        openingIdempotencyRef.current = null;
        const applied = Number(res.data.advance_applied || 0);
        setOpeningResult(
          'Opening udhaar added.' +
            (applied > 0
              ? ` Existing advance Rs. ${formatMoney(applied)} applied immediately.`
              : '') +
            ` New balance: Rs. ${formatMoney(res.data.new_balance || 0)}.`
        );
        setOpeningForm({ ...openingForm, amount: '', source_reference: '', notes: '' });
        fetchCustomers();
        if (ledgerCustomer?.id === openingCustomer.id) {
          openLedger(openingCustomer);
        }
      } else {
        setOpeningError(res.message || 'Opening udhaar could not be added. Please try again.');
      }
    } catch (err) {
      console.error('Error adding opening receivable:', err);
      setOpeningError('Opening udhaar could not be added. Please try again.');
    } finally {
      setIsSavingOpening(false);
    }
  };


  // Reverse Payment (ADMIN only, Stage 2E)
  const openReversalModal = (entry: CustomerLedgerEntry) => {
    setReversalEntry(entry);
    setReversalReason('');
    setReversalError('');
    setReversalResult('');
  };

  const handleReversalSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!ledgerCustomer || !reversalEntry?.payment_id || !reversalReason.trim()) return;

    setIsReversing(true);
    setReversalError('');
    setReversalResult('');
    try {
      const res = await apiRequest<any>(
        `/api/customers/${ledgerCustomer.id}/payments/${reversalEntry.payment_id}/reverse`,
        {
          method: 'POST',
          headers: {
            'Idempotency-Key': idempotencyKeyFor(
              reversalIdempotencyRef,
              {
                customer_id: ledgerCustomer.id,
                payment_id: reversalEntry.payment_id,
                reason: reversalReason.trim(),
              },
              'customer-reversal'
            ),
          },
          body: JSON.stringify({ reason: reversalReason.trim() }),
        }
      );

      if (res.success && res.data) {
        reversalIdempotencyRef.current = null;
        setReversalResult(
          `Payment reversed. Udhaar reopened: Rs. ${formatMoney(res.data.allocated_reopened || 0)}` +
            (Number(res.data.advance_removed || 0) > 0
              ? `, advance removed: Rs. ${formatMoney(res.data.advance_removed)}`
              : '') +
            `. New balance: Rs. ${formatMoney(res.data.new_balance || 0)}.`
        );
        setReversalReason('');
        setLedgerCustomer({
          ...ledgerCustomer,
          outstanding_balance: Number(res.data.new_balance || 0),
          total_paid: Number(res.data.total_paid ?? ledgerCustomer.total_paid),
        });
        fetchCustomers();
        openLedger(ledgerCustomer);
      } else {
        setReversalError(res.message || 'Payment could not be reversed. Please try again.');
      }
    } catch (err) {
      console.error('Error reversing payment:', err);
      setReversalError('Payment could not be reversed. Please try again.');
    } finally {
      setIsReversing(false);
    }
  };

  // Edit Customer (PUT /api/customers/{id}). Cashiers may edit name,
  // email and address only: the mobile number (khata identity) and the
  // credit limit are ADMIN-only on the backend, so a cashier does not
  // send those fields at all and the stored values stay untouched.
  const openEditModal = (customer: Customer) => {
    setEditCustomer(customer);
    setEditError('');
    setEditForm({
      name: customer.name || '',
      phone: customer.phone || '',
      email: customer.email || '',
      address: customer.address || '',
      credit_limit: String(Number(customer.credit_limit) || 0),
    });
  };

  const handleEditSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!editCustomer || !editForm.name.trim() || isSavingEdit) return;
    if (isAdmin && Number(editForm.credit_limit) < 0) {
      setEditError('Credit limit cannot be negative.');
      return;
    }

    setIsSavingEdit(true);
    setEditError('');
    try {
      const res = await apiRequest(`/api/customers/${editCustomer.id}`, {
        method: 'PUT',
        body: JSON.stringify({
          name: editForm.name.trim(),
          email: editForm.email.trim(),
          address: editForm.address.trim(),
          ...(isAdmin
            ? {
                phone: editForm.phone.trim(),
                credit_limit: Number(editForm.credit_limit) || 0,
              }
            : {}),
        }),
      });

      if (res.success) {
        setActionMessage(res.message || 'Customer updated successfully.');
        if (ledgerCustomer?.id === editCustomer.id) {
          setLedgerCustomer({
            ...ledgerCustomer,
            name: editForm.name.trim(),
            ...(isAdmin ? { phone: editForm.phone.trim() } : {}),
          });
        }
        setEditCustomer(null);
        fetchCustomers();
      } else {
        setEditError(res.message || 'Customer could not be updated. Please try again.');
      }
    } catch (err) {
      console.error('Error updating customer:', err);
      setEditError('Customer could not be updated. Please try again.');
    } finally {
      setIsSavingEdit(false);
    }
  };

  // Delete Customer (ADMIN only). The backend refuses (409) when any
  // financial history exists or for the walk-in customer; that message
  // is shown in the confirm modal instead of deleting anything.
  const handleDeleteSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!deleteCustomer || isDeleting) return;

    setIsDeleting(true);
    setDeleteError('');
    try {
      const res = await apiRequest(`/api/customers/${deleteCustomer.id}`, {
        method: 'DELETE',
      });

      if (res.success) {
        setActionMessage(res.message || 'Customer deleted successfully.');
        if (ledgerCustomer?.id === deleteCustomer.id) {
          setLedgerCustomer(null);
        }
        setDeleteCustomer(null);
        fetchCustomers();
      } else {
        setDeleteError(res.message || 'Customer could not be deleted. Please try again.');
      }
    } catch (err) {
      console.error('Error deleting customer:', err);
      setDeleteError('Customer could not be deleted. Please try again.');
    } finally {
      setIsDeleting(false);
    }
  };

  // Void Opening Udhaar (ADMIN only, reason required). Backend only
  // allows it while the entry is OPEN and unsettled; the ledger button
  // mirrors that, and any 409 (e.g. payment allocations exist) is
  // shown in the modal.
  const openVoidOpeningModal = (entry: CustomerLedgerEntry) => {
    setVoidOpeningEntry(entry);
    setVoidOpeningReason('');
    setVoidOpeningError('');
    setVoidOpeningResult('');
  };

  const handleVoidOpeningSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!ledgerCustomer || !voidOpeningEntry || !voidOpeningReason.trim() || isVoidingOpening) return;

    setIsVoidingOpening(true);
    setVoidOpeningError('');
    setVoidOpeningResult('');
    try {
      const res = await apiRequest<any>(
        `/api/customers/${ledgerCustomer.id}/opening-receivables/${voidOpeningEntry.id}/void`,
        {
          method: 'POST',
          headers: {
            'Idempotency-Key': idempotencyKeyFor(
              voidOpeningIdempotencyRef,
              {
                customer_id: ledgerCustomer.id,
                opening_id: voidOpeningEntry.id,
                reason: voidOpeningReason.trim(),
              },
              'customer-void-opening'
            ),
          },
          body: JSON.stringify({ reason: voidOpeningReason.trim() }),
        }
      );

      if (res.success && res.data) {
        voidOpeningIdempotencyRef.current = null;
        setVoidOpeningResult(
          `Opening udhaar voided. New balance: Rs. ${formatMoney(res.data.new_balance || 0)}.`
        );
        setVoidOpeningReason('');
        fetchCustomers();
        openLedger(ledgerCustomer);
      } else {
        setVoidOpeningError(res.message || 'Opening udhaar could not be voided. Please try again.');
      }
    } catch (err) {
      console.error('Error voiding opening receivable:', err);
      setVoidOpeningError('Opening udhaar could not be voided. Please try again.');
    } finally {
      setIsVoidingOpening(false);
    }
  };

  // Stats: unfiltered KPI totals only (item 39); '—' until first load.
  const totalMarketDue = kpiTotals?.totalMarketDue;
  const customersWithDueCount = kpiTotals?.accountsWithDue;
  const totalAccounts = kpiTotals?.totalAccounts;

  return (
    <div className="flex-1 p-3 sm:p-6 lg:p-8 bg-stone-50 overflow-y-auto space-y-6">
      {/* Top Header */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
          <h1 className="text-xl lg:text-2xl font-black text-stone-900 tracking-tight">
            Customer Directory & Khata (Udhaar) Ledgers
          </h1>
          <p className="text-xs text-stone-600 mt-0.5">
            Contractor accounts, credit limits, outstanding balances, and cash recovery (Vasooli).
          </p>
        </div>

        <div className="flex items-center space-x-2">
          <button
            type="button"
            onClick={() => { setCreateError(''); setCreateFieldErrors({}); setShowAddModal(true); }}
            className="inline-flex items-center space-x-1.5 px-3.5 py-2 bg-amber-700 hover:bg-amber-800 text-white rounded-lg text-xs font-bold shadow-xs transition-colors"
          >
            <UserPlus className="w-4 h-4" />
            <span>Add New Contractor</span>
          </button>
        </div>
      </div>

      {listError && (
        <div className="p-3.5 rounded-lg bg-red-50 border border-red-200 text-red-800 text-xs font-semibold flex items-center space-x-2">
          <AlertCircle className="w-4 h-4 shrink-0" />
          <span>{listError}</span>
        </div>
      )}

      {actionMessage && (
        <div className="p-3.5 rounded-lg bg-emerald-50 border border-emerald-200 text-emerald-800 text-xs font-semibold flex items-center space-x-2">
          <CheckCircle2 className="w-4 h-4 shrink-0" />
          <span>{actionMessage}</span>
        </div>
      )}

      {/* KPI Cards */}
      <div className="grid grid-cols-1 sm:grid-cols-3 gap-4">
        <div className="p-4 bg-white rounded-xl border border-stone-200 shadow-xs">
          <div className="flex items-center justify-between">
            <span className="text-xs font-bold text-stone-500 uppercase tracking-wider">Total Accounts</span>
            <Users className="w-4 h-4 text-amber-600" />
          </div>
          <div className="mt-2 text-2xl font-black text-stone-900">{totalAccounts ?? '—'}</div>
          <span className="text-[11px] text-stone-500">Contractors, builders & walk-ins</span>
        </div>

        <div className="p-4 bg-white rounded-xl border border-stone-200 shadow-xs">
          <div className="flex items-center justify-between">
            <span className="text-xs font-bold text-stone-500 uppercase tracking-wider">Accounts With Dues</span>
            <AlertCircle className="w-4 h-4 text-rose-600" />
          </div>
          <div className="mt-2 text-2xl font-black text-rose-700">{customersWithDueCount ?? '—'}</div>
          <span className="text-[11px] text-stone-500">Contractors with active credit</span>
        </div>

        <div className="p-4 bg-white rounded-xl border border-stone-200 shadow-xs">
          <div className="flex items-center justify-between">
            <span className="text-xs font-bold text-stone-500 uppercase tracking-wider">Total Market Receivables (Khata)</span>
            <DollarSign className="w-4 h-4 text-emerald-600" />
          </div>
          <div className="mt-2 text-2xl font-black text-amber-600">
            {totalMarketDue === undefined ? '—' : `Rs. ${formatMoney(totalMarketDue)}`}
          </div>
          <span className="text-[11px] text-stone-500">Uncollected market credit</span>
        </div>
      </div>

      {/* Filter & Search */}
      <div className="bg-white p-4 rounded-xl border border-stone-200 shadow-xs flex flex-col sm:flex-row items-center gap-3">
        <form onSubmit={handleSearchSubmit} className="relative flex-1 w-full">
          <Search className="w-4 h-4 absolute left-3 top-1/2 -translate-y-1/2 text-stone-400" />
          <input
            type="text"
            placeholder="Search customer by name, phone number, or project address..."
            aria-label="Search customer by name, phone number, or project address"
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            className="w-full pl-9 pr-4 py-2 bg-stone-50 border border-stone-200 rounded-lg text-xs focus:outline-none focus:ring-1 focus:ring-amber-500 focus:bg-white"
          />
        </form>

        <label className="flex items-center space-x-2 text-xs font-semibold text-stone-700 cursor-pointer whitespace-nowrap">
          <input
            type="checkbox"
            checked={hasDuesOnly}
            onChange={(e) => setHasDuesOnly(e.target.checked)}
            className="rounded border-stone-300 text-amber-600 focus:ring-amber-500"
          />
          <span>Show Dues Only ({customersWithDueCount ?? '—'})</span>
        </label>
      </div>

      {/* Customer List Table */}
      <div className="bg-white rounded-xl border border-stone-200 shadow-xs overflow-hidden">
        <div className="overflow-x-auto">
          <table className="w-full text-left border-collapse text-xs">
            <thead>
              <tr className="bg-stone-50 text-stone-600 font-bold uppercase border-b border-stone-200 text-[11px] tracking-wider">
                <th className="py-3 px-4">Customer Name</th>
                <th className="py-3 px-4">Contact Info</th>
                <th className="py-3 px-4">Project / Site Address</th>
                <th className="py-3 px-4 text-right">Credit Limit</th>
                <th className="py-3 px-4 text-right">Total Purchases</th>
                <th className="py-3 px-4 text-right">Total Paid</th>
                <th className="py-3 px-4 text-right">Khata Due Balance</th>
                <th className="py-3 px-4 text-center">Actions</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-stone-200">
              {isLoading ? (
                <tr>
                  <td colSpan={8} className="py-12 text-center text-stone-400">
                    <RefreshCw className="w-6 h-6 animate-spin mx-auto mb-2 text-amber-600" />
                    Loading customers...
                  </td>
                </tr>
              ) : customers.length === 0 ? (
                <tr>
                  <td colSpan={8} className="py-12 text-center text-stone-400">
                    <Users className="w-8 h-8 mx-auto mb-2 text-stone-300" />
                    No customers found matching your criteria.
                  </td>
                </tr>
              ) : (
                customers.slice(0, visibleCount).map((c) => (
                  <tr key={c.id} className="hover:bg-stone-50/70 transition-colors">
                    <td className="py-3 px-4">
                      <div className="font-bold text-stone-900">{c.name}</div>
                      {c.is_walk_in ? (
                        <span className="inline-block px-1.5 py-0.2 bg-stone-100 text-stone-600 rounded text-[11px] font-semibold uppercase">
                          General Counter
                        </span>
                      ) : (
                        <span className="text-[11px] text-stone-500">ID #{c.id}</span>
                      )}
                    </td>

                    <td className="py-3 px-4 text-stone-600">
                      {c.phone ? (
                        <div className="flex items-center space-x-1 font-mono">
                          <Phone className="w-3 h-3 text-stone-400" />
                          <span>{c.phone}</span>
                        </div>
                      ) : (
                        <span className="text-stone-400">-</span>
                      )}
                    </td>

                    <td className="py-3 px-4 text-stone-600 max-w-[200px] truncate">
                      {c.address ? (
                        <div className="flex items-center space-x-1">
                          <MapPin className="w-3 h-3 text-stone-400 shrink-0" />
                          <span className="truncate">{c.address}</span>
                        </div>
                      ) : (
                        <span className="text-stone-400">-</span>
                      )}
                    </td>

                    <td className="py-3 px-4 text-right font-medium text-stone-600">
                      {Number(c.credit_limit) > 0 ? `Rs. ${formatMoney(c.credit_limit)}` : 'No Limit'}
                    </td>

                    <td className="py-3 px-4 text-right font-semibold text-stone-900">
                      Rs. {formatMoney(c.total_purchases)}
                    </td>

                    <td className="py-3 px-4 text-right font-semibold text-emerald-700">
                      Rs. {formatMoney(c.total_paid)}
                    </td>

                    <td className="py-3 px-4 text-right font-black">
                      {c.outstanding_balance > 0 ? (
                        <span className="text-rose-700 bg-rose-50 px-2 py-0.5 rounded border border-rose-200">
                          Rs. {formatMoney(c.outstanding_balance)}
                        </span>
                      ) : (
                        <span className="text-emerald-700">Rs. 0 (Clear)</span>
                      )}
                    </td>

                    <td className="py-3 px-4 text-center">
                      <div className="flex flex-wrap items-center justify-center gap-1.5">
                        {!c.is_walk_in && (
                          <button
                            type="button"
                            onClick={() => {
                              paymentIdempotencyRef.current = null; // fresh form, fresh key on submit
                              setPaymentError('');
                              setPaymentResult('');
                              setPaymentCustomer(c);
                              setPaymentAmount(c.outstanding_balance > 0 ? c.outstanding_balance.toString() : '');
                            }}
                            className="px-2.5 py-1 bg-emerald-600 hover:bg-emerald-700 text-white font-bold rounded-lg text-[11px] transition-colors shadow-xs"
                            title="Collect Vasooli"
                          >
                            Receive Cash
                          </button>
                        )}

                        {isAdmin && !c.is_walk_in && (
                          <button
                            type="button"
                            onClick={() => openOpeningModal(c)}
                            className="px-2.5 py-1 bg-amber-700 hover:bg-amber-800 text-white font-bold rounded-lg text-[11px] transition-colors shadow-xs"
                            title="Add Opening Udhaar (Admin)"
                          >
                            Opening Udhaar
                          </button>
                        )}

                        <button
                          type="button"
                          onClick={() => openLedger(c)}
                          className="px-2 py-1 bg-stone-100 hover:bg-stone-200 text-stone-700 font-semibold rounded-lg text-[11px] transition-colors"
                          title="View Statement / Khata"
                        >
                          Statement
                        </button>

                        <button
                          type="button"
                          onClick={() => openLedger(c, 'invoices')}
                          className="px-2 py-1 bg-amber-100 hover:bg-amber-200 text-amber-800 font-semibold rounded-lg text-[11px] transition-colors"
                          title="View all invoices of this customer"
                        >
                          Invoices
                        </button>

                        {!c.is_walk_in && (
                          <button
                            type="button"
                            onClick={() => openEditModal(c)}
                            className="inline-flex items-center space-x-1 px-2 py-1 bg-stone-100 hover:bg-stone-200 text-stone-700 font-semibold rounded-lg text-[11px] transition-colors"
                            title="Edit customer details"
                          >
                            <Pencil className="w-3 h-3" />
                            <span>Edit</span>
                          </button>
                        )}

                        {isAdmin && !c.is_walk_in && (
                          <button
                            type="button"
                            onClick={() => {
                              setDeleteError('');
                              setDeleteCustomer(c);
                            }}
                            className="inline-flex items-center space-x-1 px-2 py-1 bg-rose-50 hover:bg-rose-100 border border-rose-200 text-rose-700 font-semibold rounded-lg text-[11px] transition-colors"
                            title="Delete customer (Admin, only if no financial history)"
                          >
                            <Trash2 className="w-3 h-3" />
                            <span>Delete</span>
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
        {customers.length > visibleCount && (
          <button type="button" onClick={() => setVisibleCount((v) => v + 100)} className="w-full py-2.5 text-xs font-bold text-amber-800 hover:bg-amber-50 border-t border-stone-200">
            Show more customers (showing {visibleCount} of {customers.length})
          </button>
        )}
      </div>

      {/* ================= MODAL: RECEIVE PAYMENT (VASOOLI) ================= */}
      {paymentCustomer && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-stone-900/60 backdrop-blur-xs p-4">
          <div className="bg-white rounded-xl shadow-2xl max-w-md w-full p-6 space-y-4">
            <div className="flex justify-between items-start border-b border-stone-100 pb-3">
              <div>
                <h3 className="text-base font-bold text-stone-900">Record Khata Recovery (Vasooli)</h3>
                <p className="text-xs text-stone-500 mt-0.5">{paymentCustomer.name}</p>
              </div>
              <button
                type="button"
                onClick={() => setPaymentCustomer(null)}
                className="text-stone-400 hover:text-stone-700"
              >
                <X className="w-5 h-5" />
              </button>
            </div>

            <div className="p-3 bg-amber-50 rounded-lg border border-amber-200 text-xs text-amber-900 flex justify-between">
              <span>Current Outstanding Due:</span>
              <span className="font-black text-rose-700">
                Rs. {formatMoney(paymentCustomer.outstanding_balance)}
              </span>
            </div>

            {paymentError && (
              <div className="p-3 bg-rose-50 rounded-lg border border-rose-200 text-xs text-rose-800">
                {paymentError}
              </div>
            )}
            {paymentResult && (
              <div className="p-3 bg-emerald-50 rounded-lg border border-emerald-200 text-xs text-emerald-800">
                {paymentResult}
              </div>
            )}

            <form onSubmit={handlePaymentSubmit} className="space-y-3">
              <div>
                <label className="block text-xs font-semibold text-stone-700 mb-1">
                  Amount Received (Rs.) *
                </label>
                <input
                  type="number"
                  min="1"
                  required
                  placeholder="Enter amount"
                  aria-label="Enter amount"
                  value={paymentAmount}
                  onChange={(e) => setPaymentAmount(e.target.value)}
                  className="w-full px-3 py-2 border border-stone-300 rounded-lg text-sm font-bold text-stone-900 focus:ring-1 focus:ring-amber-500"
                />
              </div>

              <div>
                <label className="block text-xs font-semibold text-stone-700 mb-1">Payment Method</label>
                <select
                  value={paymentMethod}
                  onChange={(e) => setPaymentMethod(e.target.value)}
                  className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs"
                >
                  <option value="Cash">Cash Counter</option>
                  <option value="Bank Transfer">Bank Transfer (HBL / Meezan)</option>
                  <option value="EasyPaisa/JazzCash">EasyPaisa / JazzCash</option>
                  <option value="Cheque">Bank Cheque</option>
                </select>
              </div>

              <div>
                <label className="block text-xs font-semibold text-stone-700 mb-1">Receipt / Slip Ref No.</label>
                <input
                  type="text"
                  placeholder="e.g. REC-1029 or Bank Ref"
                  value={paymentRef}
                  onChange={(e) => setPaymentRef(e.target.value)}
                  className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs"
                />
              </div>

              <div>
                <label className="block text-xs font-semibold text-stone-700 mb-1">Notes / Description</label>
                <input
                  type="text"
                  placeholder="e.g. Partial settlement for DHA Phase 6 project"
                  value={paymentNotes}
                  onChange={(e) => setPaymentNotes(e.target.value)}
                  className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs"
                />
              </div>

              <div className="flex justify-end space-x-2 pt-3 border-t border-stone-100">
                <button
                  type="button"
                  onClick={() => setPaymentCustomer(null)}
                  className="px-4 py-2 border border-stone-300 text-stone-700 rounded-lg text-xs font-semibold hover:bg-stone-50"
                >
                  Cancel
                </button>
                <button
                  type="submit"
                  disabled={isProcessingPayment}
                  className="px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg text-xs font-bold transition-colors"
                >
                  {isProcessingPayment ? 'Saving...' : 'Confirm Receipt'}
                </button>
              </div>
            </form>
          </div>
        </div>
      )}

      {/* ================= MODAL: ADD CUSTOMER ================= */}
      {showAddModal && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-stone-900/60 backdrop-blur-xs p-4">
          <div className="bg-white rounded-xl shadow-2xl max-w-md w-full p-6 space-y-4">
            <div className="flex justify-between items-start border-b border-stone-100 pb-3">
              <h3 className="text-base font-bold text-stone-900">Add New Contractor / Account</h3>
              <button
                type="button"
                onClick={() => setShowAddModal(false)}
                className="text-stone-400 hover:text-stone-700"
              >
                <X className="w-5 h-5" />
              </button>
            </div>

            <form onSubmit={handleCreateCustomer} noValidate className="space-y-3">
              <div>
                <label htmlFor="customer-name" className="block text-xs font-semibold text-stone-700 mb-1">Full Name / Firm Name <span className="text-rose-600 font-black">*</span></label>
                <input
                  id="customer-name"
                  type="text"
                  required
                  aria-invalid={!!createFieldErrors['customer-name']}
                  placeholder="e.g. Master Builders & Plumbers"
                  value={newCustomer.name}
                  onChange={(e) => { setCreateFieldErrors({}); setNewCustomer({ ...newCustomer, name: e.target.value }); }}
                  className={`w-full px-3 py-2 border rounded-lg text-xs ${createFieldErrors['customer-name'] ? 'border-rose-500 ring-2 ring-rose-200' : 'border-stone-300'}`}
                />
                {createFieldErrors['customer-name'] && (
                  <p role="alert" className="mt-1 text-xs font-bold text-rose-700">{createFieldErrors['customer-name']}</p>
                )}
              </div>

              <div className="grid grid-cols-2 gap-2">
                <div>
                  <label htmlFor="customer-phone" className="block text-xs font-semibold text-stone-700 mb-1">Mobile Number <span className="text-rose-600 font-black">*</span></label>
                  <input
                    id="customer-phone"
                    type="tel"
                    required
                    aria-invalid={!!createFieldErrors['customer-phone']}
                    placeholder="0300-1234567"
                    value={newCustomer.phone}
                    onChange={(e) => { setCreateFieldErrors({}); setNewCustomer({ ...newCustomer, phone: e.target.value }); }}
                    className={`w-full px-3 py-2 border rounded-lg text-xs ${createFieldErrors['customer-phone'] ? 'border-rose-500 ring-2 ring-rose-200' : 'border-stone-300'}`}
                  />
                  {createFieldErrors['customer-phone'] && (
                    <p role="alert" className="mt-1 text-xs font-bold text-rose-700">{createFieldErrors['customer-phone']}</p>
                  )}
                </div>
                {isAdmin && (
                  <div>
                    <label htmlFor="customer-credit-limit" className="block text-xs font-semibold text-stone-700 mb-1">Credit Limit (Rs.)</label>
                    <input
                      id="customer-credit-limit"
                      type="number"
                      min="0"
                      step="0.01"
                      inputMode="decimal"
                      aria-invalid={!!createFieldErrors['customer-credit-limit']}
                      placeholder="e.g. 200000"
                      value={newCustomer.credit_limit}
                      onChange={(e) => { setCreateFieldErrors({}); setNewCustomer({ ...newCustomer, credit_limit: e.target.value }); }}
                      className={`w-full px-3 py-2 border rounded-lg text-xs ${createFieldErrors['customer-credit-limit'] ? 'border-rose-500 ring-2 ring-rose-200' : 'border-stone-300'}`}
                    />
                    {createFieldErrors['customer-credit-limit'] && (
                      <p role="alert" className="mt-1 text-xs font-bold text-rose-700">{createFieldErrors['customer-credit-limit']}</p>
                    )}
                  </div>
                )}
              </div>

              <div>
                <label className="block text-xs font-semibold text-stone-700 mb-1">Site / Workshop Address</label>
                <input
                  type="text"
                  placeholder="Project site or office address"
                  aria-label="Project site or office address"
                  value={newCustomer.address}
                  onChange={(e) => setNewCustomer({ ...newCustomer, address: e.target.value })}
                  className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs"
                />
              </div>

              <p className="text-[11px] text-stone-500">
                After creating the customer, an ADMIN adds old register udhaar with its
                branch using the &quot;Opening Udhaar&quot; button.
              </p>
              {createError && (
                <div role="alert" className="p-3 bg-rose-50 rounded-lg border border-rose-200 text-xs font-semibold text-rose-800">
                  {createError}
                </div>
              )}

              <div className="flex justify-end space-x-2 pt-3 border-t border-stone-100">
                <button
                  type="button"
                  disabled={isCreatingCustomer}
                  onClick={() => setShowAddModal(false)}
                  className="px-4 py-2 border border-stone-300 text-stone-700 rounded-lg text-xs font-semibold hover:bg-stone-50 disabled:opacity-40"
                >
                  Cancel
                </button>
                <button
                  type="submit"
                  disabled={isCreatingCustomer}
                  className="px-4 py-2 bg-amber-700 hover:bg-amber-800 disabled:opacity-50 text-white rounded-lg text-xs font-bold"
                >
                  {isCreatingCustomer ? 'Saving...' : 'Save Contractor'}
                </button>
              </div>
            </form>
          </div>
        </div>
      )}


      {/* ================= MODAL: OPENING UDHAAR (ADMIN) ================= */}
      {openingCustomer && isAdmin && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-stone-900/60 backdrop-blur-xs p-4">
          <div className="bg-white rounded-xl shadow-2xl max-w-md w-full p-6 space-y-4">
            <div className="flex justify-between items-start border-b border-stone-100 pb-3">
              <div>
                <h3 className="text-base font-bold text-stone-900">Add Opening Udhaar</h3>
                <p className="text-xs text-stone-500 mt-0.5">{openingCustomer.name}</p>
              </div>
              <button
                type="button"
                onClick={() => setOpeningCustomer(null)}
                className="text-stone-400 hover:text-stone-700"
              >
                <X className="w-5 h-5" />
              </button>
            </div>

            {openingError && (
              <div className="p-3 bg-rose-50 rounded-lg border border-rose-200 text-xs text-rose-800">
                {openingError}
              </div>
            )}
            {openingResult && (
              <div className="p-3 bg-emerald-50 rounded-lg border border-emerald-200 text-xs text-emerald-800">
                {openingResult}
              </div>
            )}

            <form onSubmit={handleOpeningSubmit} className="space-y-3">
              <div>
                <label className="block text-xs font-semibold text-stone-700 mb-1">
                  Opening Udhaar Amount (Rs.) *
                </label>
                <input
                  type="number"
                  min="1"
                  step="0.01"
                  required
                  placeholder="Enter amount"
                  aria-label="Enter amount"
                  value={openingForm.amount}
                  onChange={(e) => setOpeningForm({ ...openingForm, amount: e.target.value })}
                  className="w-full px-3 py-2 border border-stone-300 rounded-lg text-sm font-bold text-stone-900 focus:ring-1 focus:ring-amber-500"
                />
              </div>

              <div>
                <label className="block text-xs font-semibold text-stone-700 mb-1">Branch *</label>
                <select
                  required
                  value={openingForm.branch_id}
                  onChange={(e) => setOpeningForm({ ...openingForm, branch_id: e.target.value })}
                  className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs"
                >
                  <option value="">Select branch</option>
                  {branchOptions
                    .filter((b) => b.status === 'ACTIVE')
                    .map((b) => (
                      <option key={b.id} value={b.id}>
                        {b.name} ({b.code})
                      </option>
                    ))}
                </select>
              </div>

              <div>
                <label className="block text-xs font-semibold text-stone-700 mb-1">
                  Original Debt Date (optional)
                </label>
                <input
                  type="date"
                  value={openingForm.original_debt_date}
                  onChange={(e) =>
                    setOpeningForm({ ...openingForm, original_debt_date: e.target.value })
                  }
                  className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs"
                />
                <span className="text-[11px] text-stone-500">
                  If the original date is not known, leave this blank — no date will be invented.
                </span>
              </div>

              <div>
                <label className="block text-xs font-semibold text-stone-700 mb-1">
                  Source Reference (optional)
                </label>
                <input
                  type="text"
                  placeholder="e.g. Old register page 42"
                  value={openingForm.source_reference}
                  onChange={(e) =>
                    setOpeningForm({ ...openingForm, source_reference: e.target.value })
                  }
                  className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs"
                />
              </div>

              <div>
                <label className="block text-xs font-semibold text-stone-700 mb-1">Notes</label>
                <input
                  type="text"
                  placeholder="Optional note"
                  aria-label="Optional note"
                  value={openingForm.notes}
                  onChange={(e) => setOpeningForm({ ...openingForm, notes: e.target.value })}
                  className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs"
                />
              </div>

              <div className="flex justify-end space-x-2 pt-3 border-t border-stone-100">
                <button
                  type="button"
                  onClick={() => setOpeningCustomer(null)}
                  className="px-4 py-2 border border-stone-300 text-stone-700 rounded-lg text-xs font-semibold hover:bg-stone-50"
                >
                  Close
                </button>
                <button
                  type="submit"
                  disabled={isSavingOpening}
                  className="px-4 py-2 bg-amber-700 hover:bg-amber-800 text-white rounded-lg text-xs font-bold transition-colors"
                >
                  {isSavingOpening ? 'Saving...' : 'Add Opening Udhaar'}
                </button>
              </div>
            </form>
          </div>
        </div>
      )}


      {/* ================= MODAL: REVERSE PAYMENT (ADMIN) ================= */}
      {reversalEntry && isAdmin && ledgerCustomer && (
        <div className="fixed inset-0 z-[60] flex items-center justify-center bg-stone-900/60 backdrop-blur-xs p-4">
          <div className="bg-white rounded-xl shadow-2xl max-w-md w-full p-6 space-y-4">
            <div className="flex justify-between items-start border-b border-stone-100 pb-3">
              <div>
                <h3 className="text-base font-bold text-stone-900">Reverse Payment</h3>
                <p className="text-xs text-stone-500 mt-0.5">
                  {ledgerCustomer.name} - {reversalEntry.reference} - Rs.{' '}
                  {formatMoney(reversalEntry.credit)} ({reversalEntry.payment_method || 'Cash'})
                </p>
              </div>
              <button
                type="button"
                onClick={() => setReversalEntry(null)}
                className="text-stone-400 hover:text-stone-700"
              >
                <X className="w-5 h-5" />
              </button>
            </div>

            <p className="text-xs text-stone-600">
              The full payment will be reversed. The udhaar/invoices it was applied to will
              become due again, any advance will be removed, and the original record will
              show as reversed in the ledger. A cash payment requires your OPEN drawer shift.
            </p>

            {reversalError && (
              <div className="p-3 bg-rose-50 rounded-lg border border-rose-200 text-xs text-rose-800">
                {reversalError}
              </div>
            )}
            {reversalResult && (
              <div className="p-3 bg-emerald-50 rounded-lg border border-emerald-200 text-xs text-emerald-800">
                {reversalResult}
              </div>
            )}

            <form onSubmit={handleReversalSubmit} className="space-y-3">
              <div>
                <label className="block text-xs font-semibold text-stone-700 mb-1">
                  Reason *
                </label>
                <input
                  type="text"
                  required
                  maxLength={255}
                  placeholder="e.g. Wrong amount was entered"
                  value={reversalReason}
                  onChange={(e) => setReversalReason(e.target.value)}
                  className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs"
                />
              </div>

              <div className="flex justify-end space-x-2 pt-3 border-t border-stone-100">
                <button
                  type="button"
                  onClick={() => setReversalEntry(null)}
                  className="px-4 py-2 border border-stone-300 text-stone-700 rounded-lg text-xs font-semibold hover:bg-stone-50"
                >
                  Close
                </button>
                <button
                  type="submit"
                  disabled={isReversing || !reversalReason.trim()}
                  className="px-4 py-2 bg-rose-600 hover:bg-rose-700 text-white rounded-lg text-xs font-bold transition-colors"
                >
                  {isReversing ? 'Reversing...' : 'Reverse Payment'}
                </button>
              </div>
            </form>
          </div>
        </div>
      )}

      {/* ================= MODAL: EDIT CUSTOMER ================= */}
      {editCustomer && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-stone-900/60 backdrop-blur-xs p-4">
          <div className="bg-white rounded-xl shadow-2xl max-w-md w-full p-6 space-y-4">
            <div className="flex justify-between items-start border-b border-stone-100 pb-3">
              <div>
                <h3 className="text-base font-bold text-stone-900">Edit Customer</h3>
                <p className="text-xs text-stone-500 mt-0.5">
                  {editCustomer.name} (ID #{editCustomer.id})
                </p>
              </div>
              <button
                type="button"
                onClick={() => setEditCustomer(null)}
                className="text-stone-400 hover:text-stone-700"
              >
                <X className="w-5 h-5" />
              </button>
            </div>

            {editError && (
              <div className="p-3 bg-rose-50 rounded-lg border border-rose-200 text-xs text-rose-800">
                {editError}
              </div>
            )}

            <form onSubmit={handleEditSubmit} className="space-y-3">
              <div>
                <label className="block text-xs font-semibold text-stone-700 mb-1">
                  Full Name / Firm Name *
                </label>
                <input
                  type="text"
                  required
                  value={editForm.name}
                  onChange={(e) => setEditForm({ ...editForm, name: e.target.value })}
                  className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs"
                />
              </div>

              <div className="grid grid-cols-2 gap-2">
                <div>
                  <label className="block text-xs font-semibold text-stone-700 mb-1">
                    Mobile Number{isAdmin ? '' : ' (Admin only)'}
                  </label>
                  <input
                    type="text"
                    placeholder="0300-1234567"
                    aria-label="0300-1234567"
                    disabled={!isAdmin}
                    value={editForm.phone}
                    onChange={(e) => setEditForm({ ...editForm, phone: e.target.value })}
                    className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs disabled:bg-stone-100 disabled:text-stone-500"
                  />
                </div>
                {isAdmin && (
                  <div>
                    <label className="block text-xs font-semibold text-stone-700 mb-1">
                      Credit Limit (Rs.)
                    </label>
                    <input
                      type="number"
                      min="0"
                      value={editForm.credit_limit}
                      onChange={(e) => setEditForm({ ...editForm, credit_limit: e.target.value })}
                      className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs"
                    />
                  </div>
                )}
              </div>
              {!isAdmin && (
                <p className="text-[11px] text-stone-500">
                  Only an ADMIN can change the mobile number and credit limit.
                </p>
              )}

              <div>
                <label className="block text-xs font-semibold text-stone-700 mb-1">Email</label>
                <input
                  type="email"
                  placeholder="customer@example.com"
                  aria-label="customer@example.com"
                  value={editForm.email}
                  onChange={(e) => setEditForm({ ...editForm, email: e.target.value })}
                  className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs"
                />
              </div>

              <div>
                <label className="block text-xs font-semibold text-stone-700 mb-1">
                  Site / Workshop Address
                </label>
                <input
                  type="text"
                  placeholder="Project site or office address"
                  aria-label="Project site or office address"
                  value={editForm.address}
                  onChange={(e) => setEditForm({ ...editForm, address: e.target.value })}
                  className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs"
                />
              </div>

              <div className="flex justify-end space-x-2 pt-3 border-t border-stone-100">
                <button
                  type="button"
                  onClick={() => setEditCustomer(null)}
                  className="px-4 py-2 border border-stone-300 text-stone-700 rounded-lg text-xs font-semibold hover:bg-stone-50"
                >
                  Cancel
                </button>
                <button
                  type="submit"
                  disabled={isSavingEdit || !editForm.name.trim()}
                  className="px-4 py-2 bg-amber-700 hover:bg-amber-800 text-white rounded-lg text-xs font-bold transition-colors"
                >
                  {isSavingEdit ? 'Saving...' : 'Save Changes'}
                </button>
              </div>
            </form>
          </div>
        </div>
      )}

      {/* ================= MODAL: DELETE CUSTOMER (ADMIN) ================= */}
      {deleteCustomer && isAdmin && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-stone-900/60 backdrop-blur-xs p-4">
          <div className="bg-white rounded-xl shadow-2xl max-w-md w-full p-6 space-y-4">
            <div className="flex justify-between items-start border-b border-stone-100 pb-3">
              <div>
                <h3 className="text-base font-bold text-stone-900">Delete Customer?</h3>
                <p className="text-xs text-stone-500 mt-0.5">
                  {deleteCustomer.name} (ID #{deleteCustomer.id})
                  {deleteCustomer.phone ? ` - ${deleteCustomer.phone}` : ''}
                </p>
              </div>
              <button
                type="button"
                onClick={() => setDeleteCustomer(null)}
                className="text-stone-400 hover:text-stone-700"
              >
                <X className="w-5 h-5" />
              </button>
            </div>

            <p className="text-xs text-stone-600">
              This customer will be deleted permanently and cannot be restored. Only a
              customer with no bill, payment or opening udhaar history can be deleted —
              the system will refuse if any history exists.
            </p>

            {deleteError && (
              <div className="p-3 bg-rose-50 rounded-lg border border-rose-200 text-xs text-rose-800">
                {deleteError}
              </div>
            )}

            <form onSubmit={handleDeleteSubmit} className="flex justify-end space-x-2 pt-3 border-t border-stone-100">
              <button
                type="button"
                onClick={() => setDeleteCustomer(null)}
                className="px-4 py-2 border border-stone-300 text-stone-700 rounded-lg text-xs font-semibold hover:bg-stone-50"
              >
                Cancel
              </button>
              <button
                type="submit"
                disabled={isDeleting}
                className="px-4 py-2 bg-rose-600 hover:bg-rose-700 text-white rounded-lg text-xs font-bold transition-colors"
              >
                {isDeleting ? 'Deleting...' : 'Delete Customer'}
              </button>
            </form>
          </div>
        </div>
      )}

      {/* ================= MODAL: VOID OPENING UDHAAR (ADMIN) ================= */}
      {voidOpeningEntry && isAdmin && ledgerCustomer && (
        <div className="fixed inset-0 z-[60] flex items-center justify-center bg-stone-900/60 backdrop-blur-xs p-4">
          <div className="bg-white rounded-xl shadow-2xl max-w-md w-full p-6 space-y-4">
            <div className="flex justify-between items-start border-b border-stone-100 pb-3">
              <div>
                <h3 className="text-base font-bold text-stone-900">Void Opening Udhaar</h3>
                <p className="text-xs text-stone-500 mt-0.5">
                  {ledgerCustomer.name} - {voidOpeningEntry.reference} - Rs.{' '}
                  {formatMoney(voidOpeningEntry.debit)}
                  {voidOpeningEntry.branch_name ? ` (${voidOpeningEntry.branch_name})` : ''}
                </p>
              </div>
              <button
                type="button"
                onClick={() => setVoidOpeningEntry(null)}
                className="text-stone-400 hover:text-stone-700"
              >
                <X className="w-5 h-5" />
              </button>
            </div>

            <p className="text-xs text-stone-600">
              This opening udhaar will be removed from the khata and the balance will
              decrease. The record will show as Void in the ledger. Only an opening
              udhaar with no payment applied yet can be voided.
            </p>

            {voidOpeningError && (
              <div className="p-3 bg-rose-50 rounded-lg border border-rose-200 text-xs text-rose-800">
                {voidOpeningError}
              </div>
            )}
            {voidOpeningResult && (
              <div className="p-3 bg-emerald-50 rounded-lg border border-emerald-200 text-xs text-emerald-800">
                {voidOpeningResult}
              </div>
            )}

            <form onSubmit={handleVoidOpeningSubmit} className="space-y-3">
              <div>
                <label className="block text-xs font-semibold text-stone-700 mb-1">Reason *</label>
                <input
                  type="text"
                  required
                  maxLength={1000}
                  placeholder="e.g. Wrong amount / applied to the wrong customer"
                  value={voidOpeningReason}
                  onChange={(e) => setVoidOpeningReason(e.target.value)}
                  className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs"
                />
              </div>

              <div className="flex justify-end space-x-2 pt-3 border-t border-stone-100">
                <button
                  type="button"
                  onClick={() => setVoidOpeningEntry(null)}
                  className="px-4 py-2 border border-stone-300 text-stone-700 rounded-lg text-xs font-semibold hover:bg-stone-50"
                >
                  Close
                </button>
                <button
                  type="submit"
                  disabled={isVoidingOpening || !voidOpeningReason.trim() || Boolean(voidOpeningResult)}
                  className="px-4 py-2 bg-rose-600 hover:bg-rose-700 text-white rounded-lg text-xs font-bold transition-colors"
                >
                  {isVoidingOpening ? 'Voiding...' : 'Void Opening Udhaar'}
                </button>
              </div>
            </form>
          </div>
        </div>
      )}

      {/* ================= MODAL: CUSTOMER STATEMENT / KHATA LEDGER ================= */}
      {ledgerCustomer && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-stone-900/60 backdrop-blur-xs p-4">
          <div className="bg-white rounded-xl shadow-2xl max-w-3xl w-full max-h-[85vh] flex flex-col overflow-hidden">
            <div className="p-4 bg-stone-900 text-white flex justify-between items-center shrink-0">
              <div>
                <h3 className="font-bold text-sm">Customer Statement / Khata Ledger</h3>
                <p className="text-xs text-stone-300">
                  {ledgerCustomer.name}
                  {ledgerCustomer.phone ? (
                    <span className="ml-2 font-mono font-bold text-amber-300">
                      📱 {ledgerCustomer.phone}
                    </span>
                  ) : (
                    <span className="ml-2 text-stone-400">No mobile number recorded</span>
                  )}
                </p>
              </div>
              <button
                type="button"
                onClick={() => setLedgerCustomer(null)}
                className="text-stone-400 hover:text-white"
              >
                <X className="w-5 h-5" />
              </button>
            </div>

            <div className="p-4 bg-stone-50 border-b border-stone-200 grid grid-cols-2 gap-3 sm:flex sm:justify-between sm:items-center text-xs shrink-0">
              <div>
                <span className="text-stone-500 block">Total Purchases:</span>
                <span className="font-bold text-stone-900">Rs. {formatMoney(ledgerCustomer.total_purchases)}</span>
              </div>
              <div>
                <span className="text-stone-500 block">Total Received:</span>
                <span className="font-bold text-emerald-700">Rs. {formatMoney(ledgerCustomer.total_paid)}</span>
              </div>
              <div>
                <span className="text-stone-500 block">Current Outstanding Balance:</span>
                <span className="font-black text-rose-700 text-sm">
                  Rs.{' '}
                  {formatMoney(ledgerSummary?.outstanding_balance ??
                    ledgerCustomer.outstanding_balance)}
                </span>
                {ledgerSummary && (
                  <span className="block text-[11px] text-stone-500">
                    {ledgerSummary.branch_scope === 'ALL_BRANCHES'
                      ? 'All branches'
                      : 'Your branch only'}
                  </span>
                )}
              </div>
              <div>
                <span className="text-stone-500 block">Advance:</span>
                <span className="font-bold text-emerald-700">
                  Rs. {formatMoney(ledgerSummary?.advance_amount ?? 0)}
                </span>
              </div>
            </div>

            {/* Statement tabs: Khata Ledger | All Invoices */}
            <div className="flex gap-2 px-4 pt-3 shrink-0">
              <button
                type="button"
                onClick={() => switchStatementTab('ledger')}
                className={`px-3 py-1.5 rounded-lg text-xs font-bold transition-colors ${
                  statementTab === 'ledger'
                    ? 'bg-stone-900 text-white'
                    : 'bg-stone-100 hover:bg-stone-200 text-stone-700'
                }`}
              >
                Khata Ledger
              </button>
              <button
                type="button"
                onClick={() => switchStatementTab('invoices')}
                className={`px-3 py-1.5 rounded-lg text-xs font-bold transition-colors ${
                  statementTab === 'invoices'
                    ? 'bg-stone-900 text-white'
                    : 'bg-stone-100 hover:bg-stone-200 text-stone-700'
                }`}
              >
                All Invoices
                {invoicesSummary ? ` (${invoicesSummary.total_bills})` : ''}
              </button>
            </div>

            <div className="flex-1 overflow-y-auto p-4">
              {statementTab === 'invoices' ? (
                <div>
                  {/* Invoices summary cards */}
                  <div className="grid grid-cols-2 sm:grid-cols-4 gap-2 mb-3 text-center">
                    <div className="bg-stone-50 border border-stone-200 rounded-lg p-2">
                      <span className="block text-[11px] uppercase font-bold text-stone-500">Total Bills</span>
                      <span className="font-black text-stone-900">
                        {invoicesSummary?.total_bills ?? '-'}
                        {invoicesSummary && invoicesSummary.void_bills > 0
                          ? ` (+${invoicesSummary.void_bills} void)`
                          : ''}
                      </span>
                    </div>
                    <div className="bg-stone-50 border border-stone-200 rounded-lg p-2">
                      <span className="block text-[11px] uppercase font-bold text-stone-500">Total Amount</span>
                      <span className="font-black text-stone-900">
                        Rs. {formatMoney(invoicesSummary?.total_amount ?? 0)}
                      </span>
                    </div>
                    <div className="bg-stone-50 border border-stone-200 rounded-lg p-2">
                      <span className="block text-[11px] uppercase font-bold text-stone-500">Paid on Bills</span>
                      <span className="font-black text-emerald-700">
                        Rs. {formatMoney(invoicesSummary?.total_paid_invoices ?? 0)}
                      </span>
                    </div>
                    <div className="bg-stone-50 border border-stone-200 rounded-lg p-2">
                      <span className="block text-[11px] uppercase font-bold text-stone-500">Due on Bills</span>
                      <span className="font-black text-rose-700">
                        Rs. {formatMoney(invoicesSummary?.total_due ?? 0)}
                      </span>
                    </div>
                  </div>
                  {invoicesSummary && (
                    <p className="text-[11px] text-stone-500 mb-3">
                      {invoicesSummary.branch_scope === 'ALL_BRANCHES'
                        ? 'All branches'
                        : 'Your branch only'}
                      {invoicesSummary.advance_amount > 0
                        ? ` • Advance: Rs. ${formatMoney(invoicesSummary.advance_amount)}`
                        : ''}
                      {' • Click a bill to open the full invoice.'}
                    </p>
                  )}

                  {/* Invoice search / filter */}
                  <form
                    className="flex flex-wrap gap-2 mb-3"
                    onSubmit={(e) => {
                      e.preventDefault();
                      fetchCustomerInvoices(ledgerCustomer.id, 0, invoiceSearch, invoiceStatusFilter);
                    }}
                  >
                    <input
                      type="text"
                      value={invoiceSearch}
                      onChange={(e) => setInvoiceSearch(e.target.value)}
                      placeholder="Search invoice number..."
                      aria-label="Search invoice number"
                      className="flex-1 min-w-[160px] border border-stone-300 rounded-lg px-3 py-1.5 text-xs focus:outline-none focus:ring-2 focus:ring-amber-600"
                    />
                    <select aria-label="Filter invoices by status"
                      value={invoiceStatusFilter}
                      onChange={(e) => {
                        setInvoiceStatusFilter(e.target.value);
                        fetchCustomerInvoices(ledgerCustomer.id, 0, invoiceSearch, e.target.value);
                      }}
                      className="shrink-0 border border-stone-300 rounded-lg px-2 py-1.5 text-xs bg-white"
                    >
                      <option value="ALL">All Bills</option>
                      <option value="COMPLETED">Completed</option>
                      <option value="VOID">Void</option>
                    </select>
                    <button
                      type="submit"
                      className="shrink-0 px-3 py-1.5 bg-stone-900 hover:bg-stone-800 text-white rounded-lg text-xs font-bold"
                    >
                      Search
                    </button>
                  </form>

                  {invoicesError ? (
                    <div className="py-12 text-center text-rose-700 text-xs">{invoicesError}</div>
                  ) : isLoadingInvoices && customerInvoices.length === 0 ? (
                    <div className="py-12 text-center text-stone-400">
                      <RefreshCw className="w-6 h-6 animate-spin mx-auto mb-2 text-amber-600" />
                      Loading invoices...
                    </div>
                  ) : customerInvoices.length === 0 ? (
                    <div className="py-12 text-center text-stone-400 text-xs">
                      No bills found for this customer
                      {invoiceSearch || invoiceStatusFilter !== 'ALL'
                        ? ' (this may be due to the search/filter).'
                        : '.'}
                    </div>
                  ) : (
                    <>
                      <div className="overflow-x-auto">
                      <table className="w-full min-w-[520px] text-left text-xs border-collapse">
                        <thead>
                          <tr className="border-b border-stone-300 text-[11px] font-bold uppercase text-stone-600">
                            <th className="pb-2">Bill Date</th>
                            <th className="pb-2">Invoice</th>
                            <th className="pb-2 text-right">Total</th>
                            <th className="pb-2 text-right">Paid</th>
                            <th className="pb-2 text-right">Due</th>
                            <th className="pb-2 text-right">Status</th>
                          </tr>
                        </thead>
                        <tbody className="divide-y divide-stone-200">
                          {customerInvoices.map((inv) => (
                            <tr
                              key={inv.id}
                              onClick={() => openInvoiceReceipt(inv.id)}
                              className="hover:bg-amber-50 cursor-pointer"
                              title="Poora bill kholein"
                            >
                              <td className="py-2 text-stone-600 whitespace-nowrap">
                                {new Date(inv.sale_date).toLocaleDateString('en-PK')}
                              </td>
                              <td className="py-2">
                                <button
                                  type="button"
                                  onClick={(e) => {
                                    e.stopPropagation();
                                    openInvoiceReceipt(inv.id);
                                  }}
                                  className="font-mono font-semibold text-stone-800 hover:text-amber-800 hover:underline"
                                  aria-label={`Open bill ${inv.invoice_number}`}
                                >
                                  {inv.invoice_number}
                                </button>
                                <span className="block text-[11px] text-stone-500">
                                  {inv.items_count} item{inv.items_count === 1 ? '' : 's'}
                                  {inv.branch_name ? ` • ${inv.branch_name}` : ''}
                                  {inv.cashier_name ? ` • ${inv.cashier_name}` : ''}
                                </span>
                              </td>
                              <td className="py-2 text-right font-medium text-stone-900">
                                Rs. {formatMoney(inv.grand_total)}
                              </td>
                              <td className="py-2 text-right font-semibold text-emerald-700">
                                Rs. {formatMoney(inv.paid_amount)}
                              </td>
                              <td className="py-2 text-right font-semibold text-rose-700">
                                {Number(inv.due_amount) > 0
                                  ? `Rs. ${formatMoney(inv.due_amount)}`
                                  : '-'}
                              </td>
                              <td className="py-2 text-right">
                                {inv.status === 'VOID' ? (
                                  <span className="px-1.5 py-0.5 bg-rose-700 text-white rounded text-[11px] font-black">
                                    VOID
                                  </span>
                                ) : (
                                  <span
                                    className={`px-1.5 py-0.5 rounded text-[11px] font-bold ${
                                      inv.payment_status === 'PAID'
                                        ? 'bg-emerald-100 text-emerald-800'
                                        : inv.payment_status === 'PARTIAL'
                                          ? 'bg-amber-100 text-amber-800'
                                          : 'bg-rose-100 text-rose-800'
                                    }`}
                                  >
                                    {inv.payment_status}
                                  </span>
                                )}
                              </td>
                            </tr>
                          ))}
                        </tbody>
                      </table>
                      </div>
                      <div className="flex items-center justify-between mt-3 text-[11px] text-stone-500">
                        <span>
                          Showing {customerInvoices.length} of {invoicesFilteredCount} bills
                          {isLoadingInvoiceSale ? ' • Loading bill...' : ''}
                        </span>
                        {invoicesHasMore && (
                          <button
                            type="button"
                            disabled={isLoadingInvoices}
                            onClick={() =>
                              fetchCustomerInvoices(
                                ledgerCustomer.id,
                                customerInvoices.length,
                                invoiceSearch,
                                invoiceStatusFilter
                              )
                            }
                            className="px-3 py-1.5 bg-stone-100 hover:bg-stone-200 text-stone-800 rounded-lg font-bold disabled:opacity-50"
                          >
                            {isLoadingInvoices ? 'Loading...' : 'Load More Bills'}
                          </button>
                        )}
                      </div>
                    </>
                  )}
                </div>
              ) : isLoadingLedger ? (
                <div className="py-12 text-center text-stone-400">
                  <RefreshCw className="w-6 h-6 animate-spin mx-auto mb-2 text-amber-600" />
                  Loading customer statement...
                </div>
              ) : ledgerError ? (
                <div className="py-12 text-center text-rose-700 text-xs">{ledgerError}</div>
              ) : ledgerData.length === 0 ? (
                <div className="py-12 text-center text-stone-400 text-xs">
                  No billing or payment entries on record yet.
                </div>
              ) : (
                <div className="overflow-x-auto">
                <table className="w-full min-w-[520px] text-left text-xs border-collapse">
                  <thead>
                    <tr className="border-b border-stone-300 text-[11px] font-bold uppercase text-stone-600">
                      <th className="pb-2">Date</th>
                      <th className="pb-2">Reference</th>
                      <th className="pb-2 text-right">Debit (Bill)</th>
                      <th className="pb-2 text-right">Credit (Paid)</th>
                      <th className="pb-2 text-right">Running Balance</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-stone-200">
                    {ledgerData.slice(0, ledgerVisibleCount).map((entry, idx) => (
                      <tr key={idx} className="hover:bg-stone-50">
                        <td className="py-2 text-stone-600 whitespace-nowrap">
                          {entry.original_date_unknown
                            ? 'Date unknown'
                            : new Date(entry.date).toLocaleDateString('en-PK')}
                        </td>
                        <td className="py-2">
                          <span className="font-mono font-semibold text-stone-800">{entry.reference}</span>
                          <span className="block text-[11px] text-stone-500">
                            {entry.type === 'INVOICE'
                              ? 'Sales Invoice'
                              : entry.type === 'OPENING_RECEIVABLE'
                                ? `Opening Udhaar${entry.payment_status === 'VOID' ? ' (Void)' : ''}`
                                : `Payment (${entry.payment_method || 'Cash'})${entry.payment_status === 'REVERSED' ? ' (Reversed)' : ''}`}
                            {entry.branch_name ? ` - ${entry.branch_name}` : ''}
                          </span>
                          {entry.notes && (
                            <span className="block text-[11px] text-stone-400">{entry.notes}</span>
                          )}
                          {entry.allocations && entry.allocations.length > 0 && (
                            <span className="block text-[11px] text-emerald-700">
                              Allocated:{' '}
                              {entry.allocations
                                .map(
                                  (a) =>
                                    `${a.entry_type === 'REVERSAL' ? 'Reversal: ' : ''}${a.target_type === 'sale' ? a.invoice_number || `Invoice #${a.sale_id}` : `Opening Udhaar #${a.opening_receivable_id}`} Rs. ${formatMoney(a.amount)}`
                                )
                                .join(', ')}
                            </span>
                          )}
                          {/* BIZ-02: Store Credit is khata credit, not money
                              received — never offer payment reversal for it,
                              even if a stale payload says can_reverse. */}
                          {isAdmin &&
                            entry.type === 'PAYMENT' &&
                            entry.can_reverse &&
                            (entry.payment_method || '').trim().toLowerCase() !== 'store credit' &&
                            entry.payment_id && (
                              <button
                                type="button"
                                onClick={() => openReversalModal(entry)}
                                className="mt-1 px-2 py-0.5 bg-rose-50 hover:bg-rose-100 border border-rose-200 text-rose-700 rounded text-[11px] font-bold"
                                title="Reverse this payment (Admin)"
                              >
                                Reverse Payment
                              </button>
                            )}
                          {isAdmin &&
                            entry.type === 'PAYMENT' &&
                            (entry.payment_method || '').trim().toLowerCase() === 'store credit' &&
                            entry.payment_status !== 'REVERSED' && (
                              <span className="block mt-1 text-[11px] text-stone-400">
                                Store Credit cannot be reversed as a payment.
                              </span>
                            )}
                          {isAdmin &&
                            entry.type === 'OPENING_RECEIVABLE' &&
                            entry.payment_status === 'OPEN' && (
                              <button
                                type="button"
                                onClick={() => openVoidOpeningModal(entry)}
                                className="mt-1 px-2 py-0.5 bg-rose-50 hover:bg-rose-100 border border-rose-200 text-rose-700 rounded text-[11px] font-bold"
                                title="Void this opening udhaar (Admin, only while unsettled)"
                              >
                                Void Opening Udhaar
                              </button>
                            )}
                        </td>
                        <td className="py-2 text-right font-medium text-stone-900">
                          {entry.debit > 0 ? `Rs. ${formatMoney(entry.debit)}` : '-'}
                        </td>
                        <td className="py-2 text-right font-semibold text-emerald-700">
                          {entry.credit > 0 ? `Rs. ${formatMoney(entry.credit)}` : '-'}
                        </td>
                        <td className="py-2 text-right font-black text-stone-900">
                          Rs. {formatMoney(entry.running_balance)}
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
                </div>
              )}
              {ledgerData.length > ledgerVisibleCount && (
                <button type="button" onClick={() => setLedgerVisibleCount((v) => v + 100)} className="w-full py-2.5 mt-2 text-xs font-bold text-amber-800 hover:underline">
                  Show more ledger entries (showing {ledgerVisibleCount} of {ledgerData.length}; running balance is for the full ledger)
                </button>
              )}
            </div>
          </div>
        </div>
      )}

      {/* Full bill opened from customer invoices (print/share/void) */}
      {selectedInvoiceSale && (
        <ReceiptModal
          sale={selectedInvoiceSale}
          onClose={() => {
            setSelectedInvoiceSale(null);
            if (ledgerCustomer) {
              // Refresh totals/list after print/share/void actions.
              openLedger(ledgerCustomer, 'invoices');
            }
          }}
        />
      )}
    </div>
  );
};
