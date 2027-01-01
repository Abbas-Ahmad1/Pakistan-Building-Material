import React, { useState, useEffect, useRef } from 'react';
import { idempotencyKeyFor, IdempotencyRef } from '../utils/idempotency';
import {
  Truck,
  Search,
  Plus,
  FileText,
  DollarSign,
  AlertCircle,
  Phone,
  CheckCircle2,
  X,
  RefreshCw,
  Pencil,
  Trash2,
} from 'lucide-react';
import { apiRequest } from '../services/api';
import {
  Branch,
  OpeningPayableResult,
  Supplier,
  SupplierLedgerEntry,
  SupplierLedgerResponse,
  SupplierLedgerSummary,
  SupplierPaymentResult,
  SupplierPaymentReversalResult,
} from '../types';
import { useAuth } from '../context/AuthContext';
import { formatMoney } from '../utils/format';

export const SuppliersView: React.FC = () => {
  const { user, currentBranch } = useAuth();
  const isAdmin = user?.role === 'ADMIN';
  const [branchOptions, setBranchOptions] = useState<Branch[]>([]);
  const [suppliers, setSuppliers] = useState<Supplier[]>([]);
  const [isLoading, setIsLoading] = useState(true);
  const [search, setSearch] = useState('');
  const [hasPayableOnly, setHasPayableOnly] = useState(false);

  // New Supplier Modal
  const [showAddModal, setShowAddModal] = useState(false);
  const [newSupplier, setNewSupplier] = useState({
    name: '',
    company: '',
    phone: '',
    email: '',
    address: '',
  });
  const [createError, setCreateError] = useState('');
  // L-11: double-submit guard (ref, so two rapid submits cannot both
  // pass before the busy state renders) + per-field required errors.
  const [isCreatingSupplier, setIsCreatingSupplier] = useState(false);
  const creatingSupplierRef = useRef(false);
  const [createFieldErrors, setCreateFieldErrors] = useState<Record<string, string>>({});

  // Edit / Delete Supplier (ADMIN only; backend PUT/DELETE /api/suppliers/{id}).
  // Delete is refused by the backend (409) when the supplier has any
  // financial history — that message is shown, and INACTIVE is the
  // suggested alternative there.
  const [editingSupplier, setEditingSupplier] = useState<Supplier | null>(null);
  const [editForm, setEditForm] = useState({ name: '', company: '', phone: '', email: '', address: '', status: 'ACTIVE' });
  const [editError, setEditError] = useState('');
  const [isSavingEdit, setIsSavingEdit] = useState(false);
  const [deletingSupplier, setDeletingSupplier] = useState<Supplier | null>(null);
  const [deleteError, setDeleteError] = useState('');
  const [isDeleting, setIsDeleting] = useState(false);

  // Pay Supplier Modal
  const [paySupplier, setPaySupplier] = useState<Supplier | null>(null);
  const [paymentAmount, setPaymentAmount] = useState('');
  const [paymentMethod, setPaymentMethod] = useState('Cash');
  const [paymentNotes, setPaymentNotes] = useState('');
  const [paymentRef, setPaymentRef] = useState('');
  const [isProcessingPayment, setIsProcessingPayment] = useState(false);
  const [paymentError, setPaymentError] = useState<string | null>(null);
  const [actionMessage, setActionMessage] = useState<{ type: 'success' | 'error'; text: string } | null>(null);

  // Opening Payable (ADMIN) Modal
  const [openingSupplier, setOpeningSupplier] = useState<Supplier | null>(null);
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

  // Ledger Modal
  const [ledgerSupplier, setLedgerSupplier] = useState<Supplier | null>(null);
  const [ledgerData, setLedgerData] = useState<SupplierLedgerEntry[]>([]);
  const [ledgerSummary, setLedgerSummary] = useState<SupplierLedgerSummary | null>(null);
  const [ledgerError, setLedgerError] = useState('');
  const [isLoadingLedger, setIsLoadingLedger] = useState(false);

  // Payment Reversal (ADMIN) Modal
  const [reversalEntry, setReversalEntry] = useState<SupplierLedgerEntry | null>(null);
  const [reversalReason, setReversalReason] = useState('');
  const [reversalError, setReversalError] = useState('');
  const [reversalResult, setReversalResult] = useState('');
  const [isReversing, setIsReversing] = useState(false);

  // Void Opening Payable (ADMIN) Modal
  const [voidOpeningEntry, setVoidOpeningEntry] = useState<SupplierLedgerEntry | null>(null);
  const [voidOpeningReason, setVoidOpeningReason] = useState('');
  const [voidOpeningError, setVoidOpeningError] = useState('');
  const [voidOpeningResult, setVoidOpeningResult] = useState('');
  const [isVoidingOpening, setIsVoidingOpening] = useState(false);

  const fmt = (v: number | string | null | undefined) => formatMoney(v);

  // Payload-bound idempotency keys for every money POST below: a retry
  // with the same payload reuses the key (no duplicate payment), an
  // edited payload mints a new one. Cleared after each success.
  const createIdempotencyRef = useRef<IdempotencyRef>(null);
  const payIdempotencyRef = useRef<IdempotencyRef>(null);
  const openingIdempotencyRef = useRef<IdempotencyRef>(null);
  const reversalIdempotencyRef = useRef<IdempotencyRef>(null);
  const voidOpeningIdempotencyRef = useRef<IdempotencyRef>(null);

  const suppliersSeqRef = useRef(0);
  const ledgerSeqRef = useRef(0);
  const [visibleCount, setVisibleCount] = useState(100);
  const [ledgerVisibleCount, setLedgerVisibleCount] = useState(100);
  const fetchSuppliers = async () => {
    const seq = ++suppliersSeqRef.current;
    setIsLoading(true);
    try {
      // Payable-only is filtered client-side (see displayedSuppliers) so the
      // KPI totals always cover all suppliers, not just the filtered rows.
      const url = `/api/suppliers?search=${encodeURIComponent(search)}`;
      const res = await apiRequest<Supplier[]>(url);
      if (seq !== suppliersSeqRef.current) return;
      if (res.success && res.data) {
        setSuppliers(
          res.data.map((sup) => ({
            ...sup,
            payable_balance: Number(sup.payable_balance || 0),
            total_purchases: Number(sup.total_purchases || 0),
            paid_amount: Number(sup.paid_amount || 0),
          }))
        );
      } else if (!res.success) {
        setActionMessage({ type: 'error', text: res.message || 'Failed to load suppliers.' });
      }
    } catch (err) {
      console.error('Error fetching suppliers:', err);
      setActionMessage({ type: 'error', text: 'Failed to load suppliers. Please try again.' });
    } finally {
      if (seq === suppliersSeqRef.current) setIsLoading(false);
    }
  };

  useEffect(() => {
    fetchSuppliers();
  }, []);

  const handleSearchSubmit = (e: React.FormEvent) => {
    e.preventDefault();
    fetchSuppliers();
  };

  const handleCreateSupplier = async (e: React.FormEvent) => {
    e.preventDefault();
    if (creatingSupplierRef.current) return; // double-submit guard
    // Backend rule (same as edit): contact person OR company name.
    if (!newSupplier.name.trim() && !newSupplier.company.trim()) {
      const msg = 'Company name or contact person name is required.';
      setCreateFieldErrors({ 'supplier-company': msg });
      setCreateError(msg);
      requestAnimationFrame(() => document.getElementById('supplier-company')?.focus());
      return;
    }
    creatingSupplierRef.current = true;
    setIsCreatingSupplier(true);
    setCreateFieldErrors({});
    setCreateError('');
    try {
      // B-10: backend requires an Idempotency-Key for supplier
      // create; payload-bound like the money POSTs below so a
      // retry replays instead of duplicating the supplier.
      const createPayload = {
        name: newSupplier.name.trim(),
        company: newSupplier.company.trim(),
        phone: newSupplier.phone.trim(),
        email: newSupplier.email.trim(),
        address: newSupplier.address.trim(),
      };
      const res = await apiRequest<{ success: boolean; data: Supplier }>('/api/suppliers', {
        method: 'POST',
        headers: {
          'Idempotency-Key': idempotencyKeyFor(createIdempotencyRef, createPayload, 'supplier-create'),
        },
        body: JSON.stringify(createPayload),
      });

      if (res.success) {
        createIdempotencyRef.current = null;
        setActionMessage({ type: 'success', text: res.message || 'Supplier created successfully.' });
        setShowAddModal(false);
        setNewSupplier({
          name: '',
          company: '',
          phone: '',
          email: '',
          address: '',
        });
        fetchSuppliers();
      } else {
        setCreateError(res.message || 'Failed to add supplier. Please try again.');
      }
    } catch (err) {
      console.error('Error adding supplier:', err);
      setCreateError('Failed to add supplier. Please try again.');
    } finally {
      creatingSupplierRef.current = false;
      setIsCreatingSupplier(false);
    }
  };

  const openEditSupplier = (supplier: Supplier) => {
    setEditError('');
    setEditForm({
      name: supplier.name || '',
      company: supplier.company || '',
      phone: supplier.phone || '',
      email: supplier.email || '',
      address: supplier.address || '',
      status: supplier.status || 'ACTIVE',
    });
    setEditingSupplier(supplier);
  };

  const handleEditSupplier = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!editingSupplier || isSavingEdit) return;
    if (!editForm.name.trim() && !editForm.company.trim()) {
      setEditError('Supplier contact person or company name is required.');
      return;
    }
    setIsSavingEdit(true);
    setEditError('');
    try {
      const res = await apiRequest(`/api/suppliers/${editingSupplier.id}`, {
        method: 'PUT',
        body: JSON.stringify({
          name: editForm.name.trim(),
          company: editForm.company.trim(),
          phone: editForm.phone.trim(),
          email: editForm.email.trim(),
          address: editForm.address.trim(),
          status: editForm.status,
        }),
      });
      if (res.success) {
        setActionMessage({ type: 'success', text: res.message || 'Supplier updated successfully.' });
        setEditingSupplier(null);
        fetchSuppliers();
      } else {
        setEditError(res.message || 'Failed to update supplier. Please try again.');
      }
    } catch (err) {
      console.error('Error updating supplier:', err);
      setEditError('Failed to update supplier. Please try again.');
    } finally {
      setIsSavingEdit(false);
    }
  };

  const handleDeleteSupplier = async () => {
    if (!deletingSupplier || isDeleting) return;
    setIsDeleting(true);
    setDeleteError('');
    try {
      const res = await apiRequest(`/api/suppliers/${deletingSupplier.id}`, { method: 'DELETE' });
      if (res.success) {
        setActionMessage({ type: 'success', text: res.message || 'Supplier deleted successfully.' });
        setDeletingSupplier(null);
        fetchSuppliers();
      } else {
        // e.g. 409: supplier has purchases/payments history.
        setDeleteError(res.message || 'Failed to delete supplier. Please try again.');
      }
    } catch (err) {
      console.error('Error deleting supplier:', err);
      setDeleteError('Failed to delete supplier. Please try again.');
    } finally {
      setIsDeleting(false);
    }
  };

  const handlePaymentSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!paySupplier || !paymentAmount) return;

    setIsProcessingPayment(true);
    setPaymentError(null);
    try {
      // Backend: POST /api/suppliers/{id}/payments (plural, ADMIN only),
      // body { amount, payment_method, reference_no, notes }.
      const payPayload = {
        amount: Number(paymentAmount),
        payment_method: paymentMethod,
        reference_no: paymentRef,
        notes: paymentNotes,
      };
      const res = await apiRequest<SupplierPaymentResult>(
        `/api/suppliers/${paySupplier.id}/payments`,
        {
          method: 'POST',
          headers: {
            'Idempotency-Key': idempotencyKeyFor(
              payIdempotencyRef,
              { supplier_id: paySupplier.id, ...payPayload },
              'supplier-pay'
            ),
          },
          body: JSON.stringify(payPayload),
        }
      );

      if (res.success && res.data) {
        payIdempotencyRef.current = null;
        const allocated = Number(res.data.allocated_amount || 0);
        const advance = Number(res.data.advance_amount || 0);
        setActionMessage({
          type: 'success',
          text:
            `Supplier payment recorded. Allocated to payable: Rs. ${fmt(allocated)}` +
            (advance > 0 ? `, advance: Rs. ${fmt(advance)}` : '') +
            `. New payable balance: Rs. ${fmt(res.data.new_balance)}.`,
        });
        setPaySupplier(null);
        setPaymentAmount('');
        setPaymentNotes('');
        setPaymentRef('');
        fetchSuppliers();
      } else {
        // Keep the modal open and show the API error (e.g. ADMIN-only).
        setPaymentError(res.message || 'Failed to record supplier payment.');
      }
    } catch (err: any) {
      setPaymentError(err?.message || 'Failed to record supplier payment.');
    } finally {
      setIsProcessingPayment(false);
    }
  };

  // View Ledger
  const openLedger = async (supplier: Supplier) => {
    setLedgerSupplier(supplier);
    setLedgerData([]);
    setLedgerSummary(null);
    setLedgerError('');
    setLedgerVisibleCount(100);
    setIsLoadingLedger(true);
    const seq = ++ledgerSeqRef.current;
    try {
      const res = await apiRequest<SupplierLedgerResponse>(
        `/api/suppliers/${supplier.id}/ledger`
      );
      if (seq !== ledgerSeqRef.current) return;
      if (res.success && res.data) {
        setLedgerData(
          (res.data.ledger || []).map((e) => ({
            ...e,
            debit: Number(e.debit || 0),
            credit: Number(e.credit || 0),
            running_balance: Number(e.running_balance || 0),
            allocations: (e.allocations || []).map((a) => ({
              ...a,
              amount: Number(a.amount || 0),
            })),
          }))
        );
        setLedgerSummary(res.data.summary || null);
        if (res.data.supplier) {
          setLedgerSupplier({
            ...supplier,
            total_purchases: Number(res.data.supplier.total_purchases || 0),
            paid_amount: Number(res.data.supplier.paid_amount || 0),
            payable_balance: Number(res.data.supplier.payable_balance || 0),
          });
        }
      } else {
        setLedgerError(res.message || 'Supplier ledger could not be loaded. Please try again.');
      }
    } catch (err) {
      console.error('Error fetching supplier ledger:', err);
      setLedgerError('Supplier ledger could not be loaded. Please try again.');
    } finally {
      if (seq === ledgerSeqRef.current) setIsLoadingLedger(false);
    }
  };

  // Opening Payable (ADMIN only)
  const openOpeningModal = async (supplier: Supplier) => {
    setOpeningSupplier(supplier);
    setOpeningError('');
    setOpeningResult('');
    setOpeningForm({
      amount: '',
      branch_id: currentBranch?.id ? String(currentBranch.id) : '',
      original_debt_date: '',
      source_reference: '',
      notes: '',
    });
    if (branchOptions.length === 0) {
      const res = await apiRequest<Branch[]>('/api/branches');
      if (res.success && res.data) {
        setBranchOptions(res.data);
      } else {
        setOpeningError(res.message || 'Branches could not be loaded. Please try again.');
      }
    }
  };

  const handleOpeningSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!openingSupplier || !openingForm.amount || !openingForm.branch_id) return;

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
      const res = await apiRequest<OpeningPayableResult>(
        `/api/suppliers/${openingSupplier.id}/opening-payables`,
        {
          method: 'POST',
          headers: {
            'Idempotency-Key': idempotencyKeyFor(
              openingIdempotencyRef,
              { supplier_id: openingSupplier.id, ...openingPayload },
              'supplier-opening'
            ),
          },
          body: JSON.stringify(openingPayload),
        }
      );

      if (res.success && res.data) {
        openingIdempotencyRef.current = null;
        const applied = Number(res.data.advance_applied || 0);
        setOpeningResult(
          'Opening payable added.' +
            (applied > 0
              ? ` Existing advance Rs. ${fmt(applied)} applied immediately` +
                (Number(res.data.advance_remaining || 0) > 0
                  ? ` (advance remaining: Rs. ${fmt(res.data.advance_remaining)})`
                  : '') +
                '.'
              : '') +
            ` New payable balance: Rs. ${fmt(res.data.new_balance)}.`
        );
        setOpeningForm({ ...openingForm, amount: '', source_reference: '', notes: '' });
        fetchSuppliers();
        if (ledgerSupplier?.id === openingSupplier.id) {
          openLedger(openingSupplier);
        }
      } else {
        setOpeningError(res.message || 'Opening payable could not be added. Please try again.');
      }
    } catch (err) {
      console.error('Error adding opening payable:', err);
      setOpeningError('Opening payable could not be added. Please try again.');
    } finally {
      setIsSavingOpening(false);
    }
  };

  // Reverse Payment (ADMIN only)
  const openReversalModal = (entry: SupplierLedgerEntry) => {
    setReversalEntry(entry);
    setReversalReason('');
    setReversalError('');
    setReversalResult('');
  };

  const handleReversalSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!ledgerSupplier || !reversalEntry?.payment_id || !reversalReason.trim()) return;

    setIsReversing(true);
    setReversalError('');
    setReversalResult('');
    try {
      const res = await apiRequest<SupplierPaymentReversalResult>(
        `/api/suppliers/${ledgerSupplier.id}/payments/${reversalEntry.payment_id}/reverse`,
        {
          method: 'POST',
          headers: {
            'Idempotency-Key': idempotencyKeyFor(
              reversalIdempotencyRef,
              {
                supplier_id: ledgerSupplier.id,
                payment_id: reversalEntry.payment_id,
                reason: reversalReason.trim(),
              },
              'supplier-reversal'
            ),
          },
          body: JSON.stringify({ reason: reversalReason.trim() }),
        }
      );

      if (res.success && res.data) {
        reversalIdempotencyRef.current = null;
        setReversalResult(
          `Payment reversed. Payable reopened: Rs. ${fmt(res.data.allocated_reopened)}` +
            (Number(res.data.advance_removed || 0) > 0
              ? `, advance removed: Rs. ${fmt(res.data.advance_removed)}`
              : '') +
            `. New payable balance: Rs. ${fmt(res.data.new_balance)}.`
        );
        setReversalReason('');
        fetchSuppliers();
        openLedger(ledgerSupplier);
      } else {
        setReversalError(res.message || 'Payment could not be reversed. Please try again.');
      }
    } catch (err) {
      console.error('Error reversing supplier payment:', err);
      setReversalError('Payment could not be reversed. Please try again.');
    } finally {
      setIsReversing(false);
    }
  };

  // Void Opening Payable (ADMIN only, reason required). Backend only
  // allows it while the entry is OPEN and unsettled; the ledger button
  // mirrors that, and any 409 (e.g. payment allocations exist) is
  // shown in the modal.
  const openVoidOpeningModal = (entry: SupplierLedgerEntry) => {
    setVoidOpeningEntry(entry);
    setVoidOpeningReason('');
    setVoidOpeningError('');
    setVoidOpeningResult('');
  };

  const handleVoidOpeningSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!ledgerSupplier || !voidOpeningEntry || !voidOpeningReason.trim() || isVoidingOpening) return;

    setIsVoidingOpening(true);
    setVoidOpeningError('');
    setVoidOpeningResult('');
    try {
      const res = await apiRequest<any>(
        `/api/suppliers/${ledgerSupplier.id}/opening-payables/${voidOpeningEntry.id}/void`,
        {
          method: 'POST',
          headers: {
            'Idempotency-Key': idempotencyKeyFor(
              voidOpeningIdempotencyRef,
              {
                supplier_id: ledgerSupplier.id,
                opening_id: voidOpeningEntry.id,
                reason: voidOpeningReason.trim(),
              },
              'supplier-void-opening'
            ),
          },
          body: JSON.stringify({ reason: voidOpeningReason.trim() }),
        }
      );

      if (res.success && res.data) {
        voidOpeningIdempotencyRef.current = null;
        setVoidOpeningResult(
          `Opening payable voided. New payable balance: Rs. ${fmt(res.data.new_balance)}.`
        );
        setVoidOpeningReason('');
        fetchSuppliers();
        openLedger(ledgerSupplier);
      } else {
        setVoidOpeningError(res.message || 'Opening payable could not be voided. Please try again.');
      }
    } catch (err) {
      console.error('Error voiding opening payable:', err);
      setVoidOpeningError('Opening payable could not be voided. Please try again.');
    } finally {
      setIsVoidingOpening(false);
    }
  };

  const totalPayable = suppliers.reduce((sum, s) => sum + (s.payable_balance || 0), 0);
  const suppliersWithPayableCount = suppliers.filter((s) => s.payable_balance > 0).length;
  const displayedSuppliers = hasPayableOnly
    ? suppliers.filter((s) => s.payable_balance > 0)
    : suppliers;

  return (
    <div className="flex-1 p-3 sm:p-6 lg:p-8 bg-stone-50 overflow-y-auto space-y-6">
      {/* Header */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
          <h1 className="text-xl lg:text-2xl font-black text-stone-900 tracking-tight">
            Suppliers & Vendor Accounts
          </h1>
          <p className="text-xs text-stone-600 mt-0.5">
            Manage factories, mills, distributors, payable balances, and supplier ledgers.
          </p>
        </div>

        <button
          type="button"
          onClick={() => { setCreateError(''); setCreateFieldErrors({}); setShowAddModal(true); }}
          className="inline-flex items-center space-x-1.5 px-3.5 py-2 bg-amber-700 hover:bg-amber-800 text-white rounded-lg text-xs font-bold shadow-xs transition-colors"
        >
          <Plus className="w-4 h-4" />
          <span>Register New Supplier</span>
        </button>
      </div>

      {actionMessage && (
        <div
          className={`p-3 rounded-xl border text-xs font-semibold flex items-center space-x-2 ${
            actionMessage.type === 'success'
              ? 'bg-emerald-50 border-emerald-200 text-emerald-800'
              : 'bg-rose-50 border-rose-200 text-rose-800'
          }`}
        >
          {actionMessage.type === 'success' ? (
            <CheckCircle2 className="w-4 h-4 shrink-0" />
          ) : (
            <AlertCircle className="w-4 h-4 shrink-0" />
          )}
          <span className="flex-1">{actionMessage.text}</span>
          <button type="button" onClick={() => setActionMessage(null)} className="opacity-60 hover:opacity-100">
            <X className="w-3.5 h-3.5" />
          </button>
        </div>
      )}

      {/* KPI Cards */}
      <div className="grid grid-cols-1 sm:grid-cols-3 gap-4">
        <div className="p-4 bg-white rounded-xl border border-stone-200 shadow-xs">
          <div className="flex items-center justify-between">
            <span className="text-xs font-bold text-stone-500 uppercase tracking-wider">Total Vendors</span>
            <Truck className="w-4 h-4 text-amber-600" />
          </div>
          <div className="mt-2 text-2xl font-black text-stone-900">{suppliers.length}</div>
          <span className="text-[11px] text-stone-500">Paints, cement, sanitary & pipes distributors</span>
        </div>

        <div className="p-4 bg-white rounded-xl border border-stone-200 shadow-xs">
          <div className="flex items-center justify-between">
            <span className="text-xs font-bold text-stone-500 uppercase tracking-wider">Vendors to Pay</span>
            <AlertCircle className="w-4 h-4 text-rose-600" />
          </div>
          <div className="mt-2 text-2xl font-black text-rose-700">{suppliersWithPayableCount}</div>
          <span className="text-[11px] text-stone-500">With outstanding payable balance</span>
        </div>

        <div className="p-4 bg-white rounded-xl border border-stone-200 shadow-xs">
          <div className="flex items-center justify-between">
            <span className="text-xs font-bold text-stone-500 uppercase tracking-wider">Total Accounts Payable</span>
            <DollarSign className="w-4 h-4 text-rose-600" />
          </div>
          <div className="mt-2 text-2xl font-black text-rose-700">
            Rs. {totalPayable.toLocaleString()}
          </div>
          <span className="text-[11px] text-stone-500">Total liability owed to suppliers</span>
        </div>
      </div>

      {/* Search & Filter */}
      <div className="bg-white p-4 rounded-xl border border-stone-200 shadow-xs flex flex-col sm:flex-row items-center gap-3">
        <form onSubmit={handleSearchSubmit} className="relative flex-1 w-full">
          <Search className="w-4 h-4 absolute left-3 top-1/2 -translate-y-1/2 text-stone-400" />
          <input
            type="text"
            placeholder="Search vendor by name, factory, or company..."
            aria-label="Search vendor by name, factory, or company"
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            className="w-full pl-9 pr-4 py-2 bg-stone-50 border border-stone-200 rounded-lg text-xs focus:outline-none focus:ring-1 focus:ring-amber-500 focus:bg-white"
          />
        </form>

        <label className="flex items-center space-x-2 text-xs font-semibold text-stone-700 cursor-pointer whitespace-nowrap">
          <input
            type="checkbox"
            checked={hasPayableOnly}
            onChange={(e) => setHasPayableOnly(e.target.checked)}
            className="rounded border-stone-300 text-amber-600 focus:ring-amber-500"
          />
          <span>Show Payables Only ({suppliersWithPayableCount})</span>
        </label>
      </div>

      {/* Table */}
      <div className="bg-white rounded-xl border border-stone-200 shadow-xs overflow-hidden">
        <div className="overflow-x-auto">
          <table className="w-full text-left border-collapse text-xs">
            <thead>
              <tr className="bg-stone-50 text-stone-600 font-bold uppercase border-b border-stone-200 text-[11px] tracking-wider">
                <th className="py-3 px-4">Vendor / Company</th>
                <th className="py-3 px-4">Contact Person</th>
                <th className="py-3 px-4">Phone & Email</th>
                <th className="py-3 px-4">Address</th>
                <th className="py-3 px-4 text-right">Payable Balance</th>
                <th className="py-3 px-4 text-center">Actions</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-stone-200">
              {isLoading ? (
                <tr>
                  <td colSpan={6} className="py-12 text-center text-stone-400">
                    <RefreshCw className="w-6 h-6 animate-spin mx-auto mb-2 text-amber-600" />
                    Loading suppliers...
                  </td>
                </tr>
              ) : displayedSuppliers.length === 0 ? (
                <tr>
                  <td colSpan={6} className="py-12 text-center text-stone-400">
                    <Truck className="w-8 h-8 mx-auto mb-2 text-stone-300" />
                    No suppliers found matching your criteria.
                  </td>
                </tr>
              ) : (
                displayedSuppliers.slice(0, visibleCount).map((s) => (
                  <tr key={s.id} className="hover:bg-stone-50/70 transition-colors">
                    <td className="py-3 px-4">
                      <div className="font-bold text-stone-900">{s.company || s.name}</div>
                      <span className="text-[11px] text-stone-500">ID #{s.id}</span>
                      {s.status && s.status !== 'ACTIVE' && (
                        <span className="ml-1.5 inline-flex items-center px-1.5 py-0.5 rounded-full text-[11px] font-bold bg-stone-200 text-stone-700">
                          {s.status}
                        </span>
                      )}
                    </td>

                    <td className="py-3 px-4 font-medium text-stone-800">{s.name}</td>

                    <td className="py-3 px-4 text-stone-600">
                      {s.phone ? (
                        <div className="flex items-center space-x-1 font-mono">
                          <Phone className="w-3 h-3 text-stone-400" />
                          <span>{s.phone}</span>
                        </div>
                      ) : (
                        <span className="text-stone-400">-</span>
                      )}
                    </td>

                    <td className="py-3 px-4 text-stone-600 max-w-[200px] truncate">
                      {s.address || '-'}
                    </td>

                    <td className="py-3 px-4 text-right font-black">
                      {s.payable_balance > 0 ? (
                        <span className="text-rose-700 bg-rose-50 px-2 py-0.5 rounded border border-rose-200">
                          Rs. {s.payable_balance.toLocaleString()}
                        </span>
                      ) : (
                        <span className="text-emerald-700">Rs. 0 (All Clear)</span>
                      )}
                    </td>

                    <td className="py-3 px-4 text-center">
                      <div className="flex items-center justify-center space-x-1.5">
                        <button
                          type="button"
                          onClick={() => {
                            setPaymentError(null);
                            setPaySupplier(s);
                            setPaymentAmount(s.payable_balance > 0 ? s.payable_balance.toString() : '');
                          }}
                          className="px-2.5 py-1 bg-amber-700 hover:bg-amber-800 text-white font-bold rounded-lg text-[11px] transition-colors shadow-xs"
                        >
                          Pay Vendor
                        </button>

                        {isAdmin && (
                          <button
                            type="button"
                            onClick={() => openOpeningModal(s)}
                            className="px-2.5 py-1 bg-amber-700 hover:bg-amber-800 text-white font-bold rounded-lg text-[11px] transition-colors shadow-xs"
                            title="Add Opening Payable (Admin)"
                          >
                            Opening Payable
                          </button>
                        )}

                        <button
                          type="button"
                          onClick={() => openLedger(s)}
                          className="px-2 py-1 bg-stone-100 hover:bg-stone-200 text-stone-700 font-semibold rounded-lg text-[11px] transition-colors"
                        >
                          Ledger
                        </button>

                        {isAdmin && (
                          <>
                            <button
                              type="button"
                              onClick={() => openEditSupplier(s)}
                              className="p-2 bg-stone-100 hover:bg-stone-200 text-stone-700 rounded-lg transition-colors"
                              title="Edit Supplier (Admin)"
                            >
                              <Pencil className="w-3.5 h-3.5" />
                            </button>
                            <button
                              type="button"
                              onClick={() => { setDeleteError(''); setDeletingSupplier(s); }}
                              className="p-2 bg-rose-50 hover:bg-rose-100 text-rose-700 rounded-lg transition-colors"
                              title="Delete Supplier (Admin)"
                            >
                              <Trash2 className="w-3.5 h-3.5" />
                            </button>
                          </>
                        )}
                      </div>
                    </td>
                  </tr>
                ))
              )}
            </tbody>
          </table>
        </div>
        {displayedSuppliers.length > visibleCount && (
          <button type="button" onClick={() => setVisibleCount((v) => v + 100)} className="w-full py-2.5 text-xs font-bold text-amber-800 hover:bg-amber-50 border-t border-stone-200">
            Show more suppliers (showing {visibleCount} of {displayedSuppliers.length})
          </button>
        )}
      </div>

      {/* ================= MODAL: PAY VENDOR ================= */}
      {paySupplier && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-stone-900/60 backdrop-blur-xs p-4">
          <div className="bg-white rounded-xl shadow-2xl max-w-md w-full p-6 space-y-4">
            <div className="flex justify-between items-start border-b border-stone-100 pb-3">
              <div>
                <h3 className="text-base font-bold text-stone-900">Record Payment to Vendor</h3>
                <p className="text-xs text-stone-500 mt-0.5">{paySupplier.company || paySupplier.name}</p>
              </div>
              <button
                type="button"
                onClick={() => setPaySupplier(null)}
                className="text-stone-400 hover:text-stone-700"
              >
                <X className="w-5 h-5" />
              </button>
            </div>

            <div className="p-3 bg-rose-50 rounded-lg border border-rose-200 text-xs text-rose-900 flex justify-between">
              <span>Total Payable to Vendor:</span>
              <span className="font-black text-rose-700">
                Rs. {paySupplier.payable_balance?.toLocaleString()}
              </span>
            </div>

            {paymentError && (
              <div className="p-3 bg-rose-50 border border-rose-200 rounded-lg text-xs font-semibold text-rose-800 flex items-center space-x-2">
                <AlertCircle className="w-4 h-4 shrink-0" />
                <span>{paymentError}</span>
              </div>
            )}

            <form onSubmit={handlePaymentSubmit} className="space-y-3">
              <div>
                <label className="block text-xs font-semibold text-stone-700 mb-1">
                  Payment Amount (Rs.) *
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
                  <option value="Cash">Cash Handover</option>
                  <option value="Bank Transfer">Bank Transfer (HBL / Meezan / MCB)</option>
                  <option value="Cheque">Bank Cheque</option>
                </select>
              </div>

              <div>
                <label className="block text-xs font-semibold text-stone-700 mb-1">Cheque / Transfer Ref No.</label>
                <input
                  type="text"
                  placeholder="e.g. CHQ-99081 or Trx ID"
                  value={paymentRef}
                  onChange={(e) => setPaymentRef(e.target.value)}
                  className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs"
                />
              </div>

              <div>
                <label className="block text-xs font-semibold text-stone-700 mb-1">Notes / Description</label>
                <input
                  type="text"
                  placeholder="e.g. Payment for Paint Supply Bill"
                  value={paymentNotes}
                  onChange={(e) => setPaymentNotes(e.target.value)}
                  className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs"
                />
              </div>

              <div className="flex justify-end space-x-2 pt-3 border-t border-stone-100">
                <button
                  type="button"
                  onClick={() => setPaySupplier(null)}
                  className="px-4 py-2 border border-stone-300 text-stone-700 rounded-lg text-xs font-semibold hover:bg-stone-50"
                >
                  Cancel
                </button>
                <button
                  type="submit"
                  disabled={isProcessingPayment}
                  className="px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg text-xs font-bold transition-colors"
                >
                  {isProcessingPayment ? 'Saving...' : 'Confirm Payment'}
                </button>
              </div>
            </form>
          </div>
        </div>
      )}

      {/* ================= MODAL: ADD SUPPLIER ================= */}
      {showAddModal && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-stone-900/60 backdrop-blur-xs p-4">
          <div className="bg-white rounded-xl shadow-2xl max-w-md w-full p-6 space-y-4">
            <div className="flex justify-between items-start border-b border-stone-100 pb-3">
              <h3 className="text-base font-bold text-stone-900">Register New Supplier / Vendor</h3>
              <button
                type="button"
                onClick={() => setShowAddModal(false)}
                className="text-stone-400 hover:text-stone-700"
              >
                <X className="w-5 h-5" />
              </button>
            </div>

            <form onSubmit={handleCreateSupplier} noValidate className="space-y-3">
              <p className="text-[11px] font-semibold text-stone-500">
                Company name or contact person name is required <span className="text-rose-600 font-black">*</span> — fill at least one.
              </p>
              <div>
                <label htmlFor="supplier-company" className="block text-xs font-semibold text-stone-700 mb-1">Company / Factory Name <span className="text-rose-600 font-black">*</span></label>
                <input
                  id="supplier-company"
                  type="text"
                  aria-invalid={!!createFieldErrors['supplier-company']}
                  placeholder="e.g. Berger Paints Pakistan Ltd"
                  value={newSupplier.company}
                  onChange={(e) => { setCreateFieldErrors({}); setNewSupplier({ ...newSupplier, company: e.target.value }); }}
                  className={`w-full px-3 py-2 border rounded-lg text-xs ${createFieldErrors['supplier-company'] ? 'border-rose-500 ring-2 ring-rose-200' : 'border-stone-300'}`}
                />
                {createFieldErrors['supplier-company'] && (
                  <p role="alert" className="mt-1 text-xs font-bold text-rose-700">{createFieldErrors['supplier-company']}</p>
                )}
              </div>

              <div>
                <label htmlFor="supplier-contact-name" className="block text-xs font-semibold text-stone-700 mb-1">Contact Person Name <span className="text-rose-600 font-black">*</span></label>
                <input
                  id="supplier-contact-name"
                  type="text"
                  placeholder="e.g. Tariq Mehmood (Area Manager)"
                  value={newSupplier.name}
                  onChange={(e) => { setCreateFieldErrors({}); setNewSupplier({ ...newSupplier, name: e.target.value }); }}
                  className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs"
                />
              </div>

              <div className="grid grid-cols-2 gap-2">
                <div>
                  <label className="block text-xs font-semibold text-stone-700 mb-1">Phone Number</label>
                  <input
                    type="text"
                    placeholder="042-3589012"
                    aria-label="042-3589012"
                    value={newSupplier.phone}
                    onChange={(e) => setNewSupplier({ ...newSupplier, phone: e.target.value })}
                    className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs"
                  />
                </div>
                <div>
                  <label className="block text-xs font-semibold text-stone-700 mb-1">Email</label>
                  <input
                    type="email"
                    placeholder="vendor@example.com"
                    aria-label="vendor@example.com"
                    value={newSupplier.email}
                    onChange={(e) => setNewSupplier({ ...newSupplier, email: e.target.value })}
                    className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs"
                  />
                </div>
              </div>

              <div>
                <label className="block text-xs font-semibold text-stone-700 mb-1">Factory / Warehouse Address</label>
                <input
                  type="text"
                  placeholder="Industrial Area, Multan Road, Lahore"
                  aria-label="Industrial Area, Multan Road, Lahore"
                  value={newSupplier.address}
                  onChange={(e) => setNewSupplier({ ...newSupplier, address: e.target.value })}
                  className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs"
                />
              </div>

              <p className="text-[11px] text-stone-500">
                Purana register payable supplier banne ke baad ADMIN &quot;Opening Payable&quot; button
                se branch ke saath add karega.
              </p>
              {createError && (
                <div role="alert" className="p-3 bg-rose-50 rounded-lg border border-rose-200 text-xs font-semibold text-rose-800">
                  {createError}
                </div>
              )}

              <div className="flex justify-end space-x-2 pt-3 border-t border-stone-100">
                <button
                  type="button"
                  disabled={isCreatingSupplier}
                  onClick={() => setShowAddModal(false)}
                  className="px-4 py-2 border border-stone-300 text-stone-700 rounded-lg text-xs font-semibold hover:bg-stone-50 disabled:opacity-40"
                >
                  Cancel
                </button>
                <button
                  type="submit"
                  disabled={isCreatingSupplier}
                  className="px-4 py-2 bg-amber-700 hover:bg-amber-800 disabled:opacity-50 text-white rounded-lg text-xs font-bold"
                >
                  {isCreatingSupplier ? 'Saving...' : 'Save Supplier'}
                </button>
              </div>
            </form>
          </div>
        </div>
      )}

      {/* ================= MODAL: EDIT SUPPLIER (ADMIN) ================= */}
      {editingSupplier && isAdmin && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-stone-900/60 backdrop-blur-xs p-4">
          <div className="bg-white rounded-xl shadow-2xl max-w-md w-full p-6 space-y-4">
            <div className="flex justify-between items-start border-b border-stone-100 pb-3">
              <h3 className="text-base font-bold text-stone-900">Edit Supplier / Vendor</h3>
              <button type="button" onClick={() => setEditingSupplier(null)} className="text-stone-400 hover:text-stone-700">
                <X className="w-5 h-5" />
              </button>
            </div>
            <form onSubmit={handleEditSupplier} className="space-y-3">
              <div>
                <label className="block text-xs font-semibold text-stone-700 mb-1">Company / Factory Name</label>
                <input type="text" value={editForm.company} onChange={(e) => setEditForm({ ...editForm, company: e.target.value })} className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs" />
              </div>
              <div>
                <label className="block text-xs font-semibold text-stone-700 mb-1">Contact Person Name</label>
                <input type="text" value={editForm.name} onChange={(e) => setEditForm({ ...editForm, name: e.target.value })} className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs" />
              </div>
              <div className="grid grid-cols-2 gap-2">
                <div>
                  <label className="block text-xs font-semibold text-stone-700 mb-1">Phone Number</label>
                  <input type="text" value={editForm.phone} onChange={(e) => setEditForm({ ...editForm, phone: e.target.value })} className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs" />
                </div>
                <div>
                  <label className="block text-xs font-semibold text-stone-700 mb-1">Email</label>
                  <input type="email" value={editForm.email} onChange={(e) => setEditForm({ ...editForm, email: e.target.value })} className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs" />
                </div>
              </div>
              <div>
                <label className="block text-xs font-semibold text-stone-700 mb-1">Factory / Warehouse Address</label>
                <input type="text" value={editForm.address} onChange={(e) => setEditForm({ ...editForm, address: e.target.value })} className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs" />
              </div>
              <div>
                <label className="block text-xs font-semibold text-stone-700 mb-1">Status</label>
                <select value={editForm.status} onChange={(e) => setEditForm({ ...editForm, status: e.target.value })} className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs bg-white">
                  <option value="ACTIVE">ACTIVE</option>
                  <option value="INACTIVE">INACTIVE</option>
                </select>
              </div>
              {editError && (
                <div className="p-3 bg-rose-50 rounded-lg border border-rose-200 text-xs text-rose-800">{editError}</div>
              )}
              <div className="flex justify-end space-x-2 pt-3 border-t border-stone-100">
                <button type="button" onClick={() => setEditingSupplier(null)} className="px-4 py-2 border border-stone-300 text-stone-700 rounded-lg text-xs font-semibold hover:bg-stone-50">Cancel</button>
                <button type="submit" disabled={isSavingEdit} className="px-4 py-2 bg-amber-700 hover:bg-amber-800 disabled:opacity-50 text-white rounded-lg text-xs font-bold">
                  {isSavingEdit ? 'Saving...' : 'Update Supplier'}
                </button>
              </div>
            </form>
          </div>
        </div>
      )}

      {/* ================= MODAL: DELETE SUPPLIER (ADMIN) ================= */}
      {deletingSupplier && isAdmin && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-stone-900/60 backdrop-blur-xs p-4">
          <div className="bg-white rounded-xl shadow-2xl max-w-md w-full p-6 space-y-4">
            <div className="flex justify-between items-start border-b border-stone-100 pb-3">
              <h3 className="text-base font-bold text-stone-900">Delete Supplier?</h3>
              <button type="button" onClick={() => setDeletingSupplier(null)} className="text-stone-400 hover:text-stone-700">
                <X className="w-5 h-5" />
              </button>
            </div>
            <p className="text-xs text-stone-600">
              <span className="font-bold text-stone-900">{deletingSupplier.company || deletingSupplier.name}</span>{' '}
              will be permanently deleted. A supplier with purchases, payments or opening
              payables cannot be deleted — mark them INACTIVE from Edit instead.
            </p>
            {deleteError && (
              <div className="p-3 bg-rose-50 rounded-lg border border-rose-200 text-xs text-rose-800">{deleteError}</div>
            )}
            <div className="flex justify-end space-x-2 pt-3 border-t border-stone-100">
              <button type="button" onClick={() => setDeletingSupplier(null)} className="px-4 py-2 border border-stone-300 text-stone-700 rounded-lg text-xs font-semibold hover:bg-stone-50">Cancel</button>
              <button type="button" onClick={handleDeleteSupplier} disabled={isDeleting} className="px-4 py-2 bg-rose-600 hover:bg-rose-700 disabled:opacity-50 text-white rounded-lg text-xs font-bold">
                {isDeleting ? 'Deleting...' : 'Delete Supplier'}
              </button>
            </div>
          </div>
        </div>
      )}

      {/* ================= MODAL: OPENING PAYABLE (ADMIN) ================= */}
      {openingSupplier && isAdmin && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-stone-900/60 backdrop-blur-xs p-4">
          <div className="bg-white rounded-xl shadow-2xl max-w-md w-full p-6 space-y-4">
            <div className="flex justify-between items-start border-b border-stone-100 pb-3">
              <div>
                <h3 className="text-base font-bold text-stone-900">Add Opening Payable</h3>
                <p className="text-xs text-stone-500 mt-0.5">
                  {openingSupplier.company || openingSupplier.name}
                </p>
              </div>
              <button
                type="button"
                onClick={() => setOpeningSupplier(null)}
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
                  Opening Payable Amount (Rs.) *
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
                  onClick={() => setOpeningSupplier(null)}
                  className="px-4 py-2 border border-stone-300 text-stone-700 rounded-lg text-xs font-semibold hover:bg-stone-50"
                >
                  Close
                </button>
                <button
                  type="submit"
                  disabled={isSavingOpening}
                  className="px-4 py-2 bg-amber-700 hover:bg-amber-800 text-white rounded-lg text-xs font-bold transition-colors"
                >
                  {isSavingOpening ? 'Saving...' : 'Add Opening Payable'}
                </button>
              </div>
            </form>
          </div>
        </div>
      )}

      {/* ================= MODAL: REVERSE PAYMENT (ADMIN) ================= */}
      {reversalEntry && isAdmin && ledgerSupplier && (
        <div className="fixed inset-0 z-[60] flex items-center justify-center bg-stone-900/60 backdrop-blur-xs p-4">
          <div className="bg-white rounded-xl shadow-2xl max-w-md w-full p-6 space-y-4">
            <div className="flex justify-between items-start border-b border-stone-100 pb-3">
              <div>
                <h3 className="text-base font-bold text-stone-900">Reverse Payment</h3>
                <p className="text-xs text-stone-500 mt-0.5">
                  {ledgerSupplier.company || ledgerSupplier.name} - {reversalEntry.reference} - Rs.{' '}
                  {fmt(reversalEntry.credit)} ({reversalEntry.payment_method || 'Cash'})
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
              The full payment will be reversed. The purchase bills / opening payables it
              was applied to will become due again, any advance will be removed, and the
              original record will show as reversed in the ledger.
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
                <label className="block text-xs font-semibold text-stone-700 mb-1">Reason *</label>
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

      {/* ================= MODAL: VOID OPENING PAYABLE (ADMIN) ================= */}
      {voidOpeningEntry && isAdmin && ledgerSupplier && (
        <div className="fixed inset-0 z-[60] flex items-center justify-center bg-stone-900/60 backdrop-blur-xs p-4">
          <div className="bg-white rounded-xl shadow-2xl max-w-md w-full p-6 space-y-4">
            <div className="flex justify-between items-start border-b border-stone-100 pb-3">
              <div>
                <h3 className="text-base font-bold text-stone-900">Void Opening Payable</h3>
                <p className="text-xs text-stone-500 mt-0.5">
                  {ledgerSupplier.company || ledgerSupplier.name} - {voidOpeningEntry.reference} -
                  Rs. {fmt(voidOpeningEntry.credit)}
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
              This opening payable will be removed from the supplier khata and the payable
              balance will decrease. The record will show as Void in the ledger. Only an
              opening payable with no payment applied yet can be voided.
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
                  placeholder="e.g. Wrong amount / applied to the wrong supplier"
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
                  {isVoidingOpening ? 'Voiding...' : 'Void Opening Payable'}
                </button>
              </div>
            </form>
          </div>
        </div>
      )}

      {/* ================= MODAL: SUPPLIER LEDGER ================= */}
      {ledgerSupplier && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-stone-900/60 backdrop-blur-xs p-4">
          <div className="bg-white rounded-xl shadow-2xl max-w-3xl w-full max-h-[85vh] flex flex-col overflow-hidden">
            <div className="p-4 bg-stone-900 text-white flex justify-between items-center shrink-0">
              <div>
                <h3 className="font-bold text-sm">Supplier Ledger & Stock Bill History</h3>
                <p className="text-xs text-stone-300">
                  {ledgerSupplier.company || ledgerSupplier.name} (ID #{ledgerSupplier.id})
                </p>
              </div>
              <button
                type="button"
                onClick={() => setLedgerSupplier(null)}
                className="text-stone-400 hover:text-white"
              >
                <X className="w-5 h-5" />
              </button>
            </div>

            <div className="p-4 bg-stone-50 border-b border-stone-200 flex flex-wrap gap-4 justify-between items-center text-xs shrink-0">
              <div>
                <span className="text-stone-500 block">Total Purchases:</span>
                <span className="font-bold text-stone-900">
                  Rs. {fmt(ledgerSupplier.total_purchases)}
                </span>
              </div>
              <div>
                <span className="text-stone-500 block">Total Paid:</span>
                <span className="font-bold text-emerald-700">
                  Rs. {fmt(ledgerSupplier.paid_amount)}
                </span>
              </div>
              <div>
                <span className="text-stone-500 block">Current Payable Liability:</span>
                <span className="font-black text-rose-700 text-sm">
                  Rs. {fmt(ledgerSummary?.payable_balance ?? ledgerSupplier.payable_balance)}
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
                  Rs. {fmt(ledgerSummary?.advance_amount ?? 0)}
                </span>
              </div>
            </div>

            <div className="flex-1 overflow-y-auto p-4">
              {isLoadingLedger ? (
                <div className="py-12 text-center text-stone-400">
                  <RefreshCw className="w-6 h-6 animate-spin mx-auto mb-2 text-amber-600" />
                  Loading supplier ledger...
                </div>
              ) : ledgerError ? (
                <div className="py-12 text-center text-rose-700 text-xs">{ledgerError}</div>
              ) : ledgerData.length === 0 ? (
                <div className="py-12 text-center text-stone-400 text-xs">
                  <FileText className="w-8 h-8 mx-auto mb-2 text-stone-300" />
                  No purchase, payment or opening payable entries on record yet.
                </div>
              ) : (
                <div className="overflow-x-auto">
                <table className="w-full text-left text-xs border-collapse">
                  <thead>
                    <tr className="border-b border-stone-300 text-[11px] font-bold uppercase text-stone-600">
                      <th className="pb-2 pr-2">Date</th>
                      <th className="pb-2 pr-2">Reference</th>
                      <th className="pb-2 pr-2">Type</th>
                      <th className="pb-2 pr-2">Branch</th>
                      <th className="pb-2 pr-2 text-right">Debit (Bill)</th>
                      <th className="pb-2 pr-2 text-right">Credit (Paid)</th>
                      <th className="pb-2 text-right">Running Balance</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-stone-200">
                    {ledgerData.slice(0, ledgerVisibleCount).map((entry, idx) => {
                      const isVoid =
                        entry.payment_status === 'REVERSED' || entry.payment_status === 'VOID';
                      return (
                        <tr
                          key={idx}
                          className={isVoid ? 'bg-rose-50/60 opacity-70' : 'hover:bg-stone-50'}
                        >
                          <td className="py-2 pr-2 text-stone-600 whitespace-nowrap">
                            {entry.original_date_unknown
                              ? 'Date unknown'
                              : new Date(entry.date).toLocaleDateString('en-PK')}
                          </td>
                          <td className="py-2 pr-2">
                            <span
                              className={`font-mono font-semibold text-stone-800 ${isVoid ? 'line-through' : ''}`}
                            >
                              {entry.reference}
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
                                      `${a.entry_type === 'REVERSAL' ? 'Reversal: ' : ''}${
                                        a.target_type === 'purchase'
                                          ? a.purchase_number || `Purchase #${a.purchase_id}`
                                          : `Opening Payable #${a.opening_payable_id}`
                                      } Rs. ${fmt(a.amount)}`
                                  )
                                  .join(', ')}
                              </span>
                            )}
                            {isVoid && entry.reversal_reason && (
                              <span className="block text-[11px] text-rose-700">
                                Reversal reason: {entry.reversal_reason}
                              </span>
                            )}
                            {isAdmin &&
                              entry.type === 'PAYMENT' &&
                              entry.can_reverse &&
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
                              entry.type === 'OPENING_PAYABLE' &&
                              entry.payment_status === 'OPEN' && (
                                <button
                                  type="button"
                                  onClick={() => openVoidOpeningModal(entry)}
                                  className="mt-1 px-2 py-0.5 bg-rose-50 hover:bg-rose-100 border border-rose-200 text-rose-700 rounded text-[11px] font-bold"
                                  title="Void this opening payable (Admin, only while unsettled)"
                                >
                                  Void Opening Payable
                                </button>
                              )}
                          </td>
                          <td className="py-2 pr-2 text-stone-600">
                            {entry.type === 'PURCHASE'
                              ? 'Purchase Bill'
                              : entry.type === 'OPENING_PAYABLE'
                                ? `Opening Payable${entry.payment_status === 'VOID' ? ' (Void)' : ''}`
                                : entry.type === 'PURCHASE_RETURN'
                                  ? 'Purchase Return'
                                  : `Payment (${entry.payment_method || 'Cash'})${entry.payment_status === 'REVERSED' ? ' (Reversed)' : ''}`}
                          </td>
                          <td className="py-2 pr-2 text-stone-600">{entry.branch_name || '-'}</td>
                          <td className="py-2 pr-2 text-right font-medium text-stone-900">
                            {entry.debit > 0 ? `Rs. ${fmt(entry.debit)}` : '-'}
                          </td>
                          <td className="py-2 pr-2 text-right font-semibold text-emerald-700">
                            {entry.credit > 0 ? `Rs. ${fmt(entry.credit)}` : '-'}
                          </td>
                          <td className="py-2 text-right font-black text-stone-900">
                            Rs. {fmt(entry.running_balance)}
                          </td>
                        </tr>
                      );
                    })}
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
    </div>
  );
};
