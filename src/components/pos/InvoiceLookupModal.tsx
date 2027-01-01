import React, { useRef, useState } from 'react';
import { useEscapeKey } from '../../hooks/useEscapeKey';
import {
  X,
  Search,
  CheckCircle2,
  AlertTriangle,
  RotateCcw,
  CreditCard,
  Printer,
  History,
  Package,
  User,
  Calendar,
  DollarSign,
  ShieldCheck,
  Building,
  AlertCircle,
  Truck,
  Ban
} from 'lucide-react';
import { Sale } from '../../types';
import { apiRequest } from '../../services/api';
import { useAuth } from '../../context/AuthContext';
import { BarcodeSvg } from '../common/BarcodeSvg';
import { ReceiptModal } from './ReceiptModal';
import { idempotencyKeyFor, IdempotencyRef } from '../../utils/idempotency';
import { VoidSaleModal } from './VoidSaleModal';

// SalesController::show()/lookup() return the raw sales row, so DECIMAL
// columns may arrive as strings; coerce the money fields the UI formats.
const normalizeSale = (sale: Sale): Sale => ({
  ...sale,
  id: Number(sale.id),
  subtotal: Number(sale.subtotal || 0),
  tax_amount: Number(sale.tax_amount || 0),
  discount_amount: Number(sale.discount_amount || 0),
  grand_total: Number(sale.grand_total || 0),
  original_grand_total:
    sale.original_grand_total === undefined ? undefined : Number(sale.original_grand_total),
  net_total: sale.net_total === undefined ? undefined : Number(sale.net_total),
  paid_amount: Number(sale.paid_amount || 0),
  due_amount: Number(sale.due_amount || 0),
  // Walk-in flag may arrive as 1/0; coerce so checks are reliable.
  is_walk_in: Boolean(Number(sale.is_walk_in || 0)),
  returned_amount: Number(sale.returned_amount || 0),
  loading_fee: Number(sale.loading_fee || 0),
  // Lifecycle status; absent on older payloads means COMPLETED.
  status:
    typeof sale.status === 'string' && sale.status.toUpperCase() === 'VOID'
      ? 'VOID'
      : sale.status
        ? 'COMPLETED'
        : undefined,
});

// L-02: quantities are 2dp (e.g. 2.5 kg). Display them trimmed
// (2.50 -> "2.5", 3.00 -> "3") instead of integer-rounding them.
const roundQty = (value: number): number => Math.round(value * 100) / 100;
const formatQty = (value: number): string => String(roundQty(Number(value) || 0));

interface InvoiceLookupModalProps {
  initialSale?: Sale | null;
  initialTab?: 'details' | 'payment' | 'delivery' | 'returns' | 'history';
  onClose: () => void;
  onInvoiceUpdated?: (updatedSale: Sale) => void;
}

export const InvoiceLookupModal: React.FC<InvoiceLookupModalProps> = ({
  initialSale,
  initialTab,
  onClose,
  onInvoiceUpdated,
}) => {
  useEscapeKey(onClose);
  const { user } = useAuth();
  const isAdmin = user?.role === 'ADMIN';

  const [searchInput, setSearchInput] = useState('');
  const [isLoading, setIsLoading] = useState(false);
  const [errorMessage, setErrorMessage] = useState<string | null>(null);
  const [successMessage, setSuccessMessage] = useState<string | null>(null);
  const [currentSale, setCurrentSale] = useState<Sale | null>(initialSale ? normalizeSale(initialSale) : null);
  const isVoidSale = currentSale?.status === 'VOID';
  // Walk-in has no khata: never offer ledger credit on its returns
  // (backend also rejects it with 422).
  const isWalkInSale = Boolean(currentSale?.is_walk_in);
  const [showVoidModal, setShowVoidModal] = useState(false);

  // Active sub-tab
  const [activeTab, setActiveTab] = useState<'details' | 'payment' | 'delivery' | 'returns' | 'history'>(
    initialTab || (initialSale?.delivery_status === 'PARTIAL' || (initialSale?.delivery_status as string) === 'PARTIAL_DELIVERY' || initialSale?.delivery_status === 'PENDING' ? 'delivery' : 'details')
  );

  // Quick Pay State
  const [payAmount, setPayAmount] = useState<string>('');
  const [paymentMethod, setPaymentMethod] = useState<'Cash' | 'Bank Transfer' | 'Card'>('Cash');
  const [payNotes, setPayNotes] = useState('');
  const [isProcessingPayment, setIsProcessingPayment] = useState(false);

  // Delivery / Pickup State: Map of sale_item_id -> new delivered_quantity
  const [deliveryMap, setDeliveryMap] = useState<Record<number, number>>({});
  const [deliveryNotes, setDeliveryNotes] = useState('');
  const [isProcessingDelivery, setIsProcessingDelivery] = useState(false);
  // Stable Idempotency-Key for one sales-return attempt (retry-safe).
  const returnIdempotencyRef = useRef<{ signature: string; key: string } | null>(null);
  // Same, for one sale-delivery attempt: a retry after a network
  // failure reuses the key (backend replays), an edited payload is a
  // new attempt with a new key.
  const deliveryIdempotencyRef = useRef<{ signature: string; key: string } | null>(null);
  // Same payload-bound key for invoice payment (was missing: a retry
  // after a network failure could collect the same payment twice).
  const payIdempotencyRef = useRef<IdempotencyRef>(null);

  // Delivery metrics
  const totalPurchasedQty = (currentSale?.items || []).reduce((acc, it) => acc + Number(it.quantity || 0), 0);
  const totalDeliveredQty = (currentSale?.items || []).reduce(
    (acc, it) => acc + (it.delivered_quantity !== undefined ? Number(it.delivered_quantity) : Number(it.quantity || 0)),
    0
  );
  // D-12: returned units are not pending pickup (per item:
  // quantity - returned - delivered, floored at 0).
  const totalRemainingDelivery = (currentSale?.items || []).reduce((acc, it) => {
    const delivered = it.delivered_quantity !== undefined ? Number(it.delivered_quantity) : Number(it.quantity || 0);
    return acc + Math.max(0, Number(it.quantity || 0) - Number(it.returned_quantity || 0) - delivered);
  }, 0);

  // A list-row sale (Sales Register Delivery/Manage) carries no items:
  // fetch the full invoice on open so delivery/returns/payment tabs
  // never render against an item-less shell. Callers that already
  // fetched the full sale (POS scan) skip this.
  React.useEffect(() => {
    if (!initialSale || initialSale.items) return;
    let cancelled = false;
    setIsLoading(true);
    apiRequest<Sale>(`/api/sales/${initialSale.id}`)
      .then((res) => {
        if (cancelled) return;
        if (res.success && res.data) {
          setCurrentSale(normalizeSale(res.data));
          setErrorMessage(null);
        } else {
          setErrorMessage(res.message || 'Invoice details could not be loaded. Close and try again.');
        }
      })
      .catch(() => {
        if (!cancelled) setErrorMessage('Invoice details could not be loaded. Close and try again.');
      })
      .finally(() => {
        if (!cancelled) setIsLoading(false);
      });
    return () => {
      cancelled = true;
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  // Sync deliveryMap whenever currentSale changes
  React.useEffect(() => {
    if (currentSale?.items) {
      const map: Record<number, number> = {};
      for (const it of currentSale.items) {
        if (it.id) {
          map[it.id] = it.delivered_quantity !== undefined ? it.delivered_quantity : it.quantity;
        }
      }
      setDeliveryMap(map);
    }
  }, [currentSale]);

  // Return Items State: Map of sale_item_id -> { returnQty: number, reason: string }
  const [returnMap, setReturnMap] = useState<Record<number, { returnQty: number; reason: string }>>({});
  // L-02: raw text of each return-qty input, kept separate from the
  // validated number so typing "2." on the way to "2.5" is not erased
  // by a controlled numeric value, and an invalid entry stays visible
  // (with an error) instead of being silently rounded/clamped.
  const [returnQtyInputs, setReturnQtyInputs] = useState<Record<number, string>>({});
  const [returnNotes, setReturnNotes] = useState('');
  const [refundAction, setRefundAction] = useState<'AUTO' | 'CASH_REFUND' | 'LEDGER_ADJUSTMENT'>('AUTO');
  // Bank/card/wallet refund reference: backend requires
  // external_refund_reference whenever part of the excess refund
  // leaves outside the drawer (bill was paid externally).
  const [externalRefundReference, setExternalRefundReference] = useState('');
  // Return-specific error shown next to the Confirm button (the
  // modal-top banner is out of view on the returns tab).
  const [returnError, setReturnError] = useState<string | null>(null);
  const [isProcessingReturn, setIsProcessingReturn] = useState(false);
  const [latestReturnSlip, setLatestReturnSlip] = useState<{
    returnNumber: string;
    totalRefund: number;
    cashRefund: number;
    ledgerCredit: number;
    refundType: string;
  } | null>(null);

  // Printable receipt toggle
  const [showReceiptModal, setShowReceiptModal] = useState(false);

  // Perform search / lookup by barcode or invoice ID
  const handleLookup = async (queryToSearch?: string): Promise<Sale | null> => {
    const query = (queryToSearch || searchInput).trim();
    if (!query) return null;

    setIsLoading(true);
    setErrorMessage(null);
    setSuccessMessage(null);
    setLatestReturnSlip(null);

    try {
      // GET /api/sales/lookup/{code} returns the same shape as show():
      // sale row + items + returns + delivery_logs.
      const res = await apiRequest<Sale>(`/api/sales/lookup/${encodeURIComponent(query)}`);
      if (res.success && res.data) {
        const sale = normalizeSale(res.data);
        setCurrentSale(sale);
        // Reset pay amount to pending due
        setPayAmount(sale.due_amount > 0 ? String(sale.due_amount) : '');
        // Reset return selections
        setReturnMap({});
        setReturnQtyInputs({});
        setRefundAction('AUTO');
        setExternalRefundReference('');
        setReturnError(null);
        setShowVoidModal(false);
        // Default to payment tab if invoice is unpaid; a VOID sale has no
        // payment/return actions, so it always opens on details.
        if (sale.status === 'VOID') {
          setActiveTab('details');
        } else if (sale.due_amount > 0) {
          setActiveTab('payment');
        } else {
          setActiveTab('details');
        }
        return sale;
      }
      setErrorMessage(res.message || `No invoice found matching "${query}".`);
      return null;
    } catch (err: any) {
      setErrorMessage(err.message || 'Error communicating with server.');
      return null;
    } finally {
      setIsLoading(false);
    }
  };

  // Quick Pay Handler
  const handleSettlePayment = async () => {
    if (!currentSale) return;
    if (currentSale.status === 'VOID') {
      setErrorMessage('This sale is VOID. Payments cannot be collected against it.');
      return;
    }
    setIsProcessingPayment(true);
    setErrorMessage(null);
    setSuccessMessage(null);

    const amountToSettle = Number(payAmount) || currentSale.due_amount;
    if (!(amountToSettle > 0)) {
      setErrorMessage('Please enter a payment amount greater than zero.');
      setIsProcessingPayment(false);
      return;
    }
    if (amountToSettle > currentSale.due_amount) {
      // Backend rejects excess over the invoice due (422); it is not capped
      // and does not become an advance through this endpoint.
      setErrorMessage(
        `Payment amount Rs. ${amountToSettle.toLocaleString()} is greater than the invoice due Rs. ${currentSale.due_amount.toLocaleString()}.`
      );
      setIsProcessingPayment(false);
      return;
    }

    try {
      // POST /api/sales/{id}/payments (canonical route; the old /pay
      // alias is no longer used by the frontend) accepts
      // { amount, payment_method, reference_no?, notes? } and returns the
      // flat payment result, not a full Sale.
      const res = await apiRequest<{
        payment_id: number;
        invoice_number: string;
        amount: number;
        payment_method: string;
        paid_amount: number;
        due_amount: number;
        payment_status: string;
        new_balance: number;
      }>(`/api/sales/${currentSale.id}/payments`, {
        method: 'POST',
        headers: {
          'Idempotency-Key': idempotencyKeyFor(
            payIdempotencyRef,
            {
              sale_id: currentSale.id,
              amount: amountToSettle,
              payment_method: paymentMethod,
              notes: payNotes,
            },
            'sale-pay'
          ),
        },
        body: JSON.stringify({
          amount: amountToSettle,
          payment_method: paymentMethod,
          notes: payNotes || `Payment of Rs. ${amountToSettle.toLocaleString()} collected at POS`,
        }),
      });

      if (res.success && res.data) {
        payIdempotencyRef.current = null; // next payment is a new operation
        // Refresh lookup to get full items & state
        const refreshed = await handleLookup(res.data.invoice_number || currentSale.invoice_number);
        setSuccessMessage(res.message || 'Payment recorded successfully!');
        if (onInvoiceUpdated && refreshed) onInvoiceUpdated(refreshed);
      } else {
        setErrorMessage(res.message || 'Failed to record payment.');
      }
    } catch (err: any) {
      setErrorMessage(err.message || 'Error processing payment.');
    } finally {
      setIsProcessingPayment(false);
    }
  };

  // Delivery Update Handler
  const handleUpdateDelivery = async () => {
    if (!currentSale || !currentSale.items) return;
    if (currentSale.status === 'VOID') {
      setErrorMessage('This sale is VOID. Deliveries cannot be recorded against it.');
      return;
    }
    setIsProcessingDelivery(true);
    setErrorMessage(null);
    setSuccessMessage(null);

    try {
      // Backend delivery() expects { items: [{ sale_item_id,
      // delivered_quantity }] } where delivered_quantity is the increment
      // being handed over now, not the new absolute total shown in the UI.
      const items = currentSale.items
        .map((item) => {
          const alreadyDelivered =
            item.delivered_quantity !== undefined ? Number(item.delivered_quantity) : Number(item.quantity || 0);
          const targetTotal =
            deliveryMap[item.id!] !== undefined ? Number(deliveryMap[item.id!]) || 0 : alreadyDelivered;
          // D-12: never deliver returned units; cap is quantity - returned.
          const deliverableCap = Math.max(0, Number(item.quantity || 0) - Number(item.returned_quantity || 0));
          const increment = Math.max(
            0,
            Math.min(deliverableCap, targetTotal) - alreadyDelivered
          );
          return { sale_item_id: item.id!, delivered_quantity: increment };
        })
        .filter((it) => it.delivered_quantity > 0);

      if (items.length === 0) {
        setErrorMessage('No additional delivery quantity to record. Increase a delivered quantity first.');
        setIsProcessingDelivery(false);
        return;
      }

      const deliveryPayload = {
        items,
        notes: deliveryNotes || 'Stock balance delivered / handed over to customer',
      };
      const deliverySignature = JSON.stringify({ sale: currentSale.id, ...deliveryPayload });
      if (!deliveryIdempotencyRef.current || deliveryIdempotencyRef.current.signature !== deliverySignature) {
        deliveryIdempotencyRef.current = {
          signature: deliverySignature,
          key: `sale-delivery-${Date.now()}-${Math.random().toString(36).slice(2, 10)}`,
        };
      }
      const res = await apiRequest<{
        sale_id: number;
        delivery_status: string;
        remaining_total: number;
      }>(`/api/sales/${currentSale.id}/delivery`, {
        method: 'POST',
        headers: { 'Idempotency-Key': deliveryIdempotencyRef.current.key },
        body: JSON.stringify(deliveryPayload),
      });

      if (res.success && res.data) {
        deliveryIdempotencyRef.current = null;
        // Response is a flat summary; reload the full invoice.
        const refreshed = await handleLookup(currentSale.invoice_number);
        setSuccessMessage(res.message || 'Delivery quantities updated successfully! Remaining count refreshed.');
        setActiveTab('delivery');
        if (onInvoiceUpdated && refreshed) onInvoiceUpdated(refreshed);
      } else {
        setErrorMessage(res.message || 'Failed to update deliveries.');
      }
    } catch (err: any) {
      setErrorMessage(err.message || 'Error processing delivery update.');
    } finally {
      setIsProcessingDelivery(false);
    }
  };

  // Update item return qty from the +/- and All buttons. L-02:
  // fractional quantities (2.5 kg) are allowed at 2dp, matching the
  // backend Quantity validator; only the buttons clamp to the
  // returnable maximum, typed entries are validated visibly below.
  const handleItemReturnChange = (itemId: number, maxReturnable: number, val: number) => {
    const validQty = roundQty(Math.max(0, Math.min(roundQty(maxReturnable), val)));
    setReturnQtyInputs((prev) => ({ ...prev, [itemId]: String(validQty) }));
    setReturnError(null);
    setReturnMap((prev) => ({
      ...prev,
      [itemId]: {
        returnQty: validQty,
        reason: prev[itemId]?.reason || 'Customer return',
      },
    }));
  };

  // Typed return qty: keep exactly what was typed, accept at most
  // 2 decimal places up to the returnable maximum, and show a
  // visible error (leaving the last valid quantity in place and
  // blocking Confirm in handleProcessReturn) instead of silently
  // integer-rounding 2.5 to 3 or clamping an over-maximum entry.
  const handleItemReturnInputChange = (
    itemId: number,
    maxReturnable: number,
    raw: string,
    unit: string
  ) => {
    setReturnQtyInputs((prev) => ({ ...prev, [itemId]: raw }));
    const trimmed = raw.trim();
    const max = roundQty(maxReturnable);
    if (trimmed === '') {
      setReturnError(null);
      setReturnMap((prev) => ({
        ...prev,
        [itemId]: { returnQty: 0, reason: prev[itemId]?.reason || 'Customer return' },
      }));
      return;
    }
    if (!/^\d*(\.\d{0,2})?$/.test(trimmed) || trimmed === '.') {
      setReturnError(
        `Return quantity "${raw}" is not valid. Enter a quantity of zero or more with at most 2 decimal places, for example 2.5 ${unit}.`
      );
      return;
    }
    const parsed = Number(trimmed);
    if (parsed > max) {
      setReturnError(
        `Return quantity ${formatQty(parsed)} ${unit} is more than the maximum returnable ${formatQty(max)} ${unit}. Please enter ${formatQty(max)} or less.`
      );
      return;
    }
    setReturnError(null);
    setReturnMap((prev) => ({
      ...prev,
      [itemId]: {
        returnQty: roundQty(parsed),
        reason: prev[itemId]?.reason || 'Customer return',
      },
    }));
  };

  // Calculate total return summary. S-13: mirror the backend
  // refund math (SalesController::returns) so the modal never
  // overstates what will actually be refunded: each line refunds
  // at line_total/qty scaled by the order-discount factor
  // (sum(line_total) - discount_amount) / sum(line_total), and
  // returning the last goods trues up to the goods value still on
  // the bill (net_total - loading_fee), capped the same way.
  const returnSummary = React.useMemo(() => {
    if (!currentSale || !currentSale.items) {
      return { totalQty: 0, totalRefund: 0, itemsToReturn: [], refundByItemId: {} as Record<number, number>, discountAmount: 0 };
    }
    const round2 = (n: number) => Math.round(n * 100) / 100;
    const sumLineTotal = round2(
      currentSale.items.reduce((sum, it) => sum + (Number(it.line_total) || 0), 0)
    );
    const orderDiscount = round2(Number(currentSale.discount_amount) || 0);
    const discountFactor = sumLineTotal > 0.005
      ? Math.max(0, Math.min(1, (sumLineTotal - orderDiscount) / sumLineTotal))
      : 0;

    let totalQty = 0;
    const itemsToReturn: {
      sale_item_id: number;
      product_id: number;
      product_name: string;
      return_quantity: number;
      unit_price: number;
      refund_line_total: number;
      reason: string;
    }[] = [];

    for (const item of currentSale.items) {
      const entry = returnMap[item.id!];
      if (entry && entry.returnQty > 0) {
        totalQty += entry.returnQty;
        const effectiveUnit = item.quantity > 0
          ? (Number(item.line_total) / item.quantity) * discountFactor
          : 0;
        const lineRefund = round2(entry.returnQty * effectiveUnit);
        itemsToReturn.push({
          sale_item_id: item.id!,
          product_id: item.product_id,
          product_name: item.product_name || 'Product',
          return_quantity: entry.returnQty,
          unit_price: item.unit_price,
          refund_line_total: lineRefund,
          reason: entry.reason || returnNotes,
        });
      }
    }

    let totalRefund = round2(itemsToReturn.reduce((sum, it) => sum + it.refund_line_total, 0));
    if (itemsToReturn.length > 0) {
      const netBefore = round2(
        currentSale.net_total !== undefined && currentSale.net_total !== null
          ? Number(currentSale.net_total)
          : Number(currentSale.grand_total || 0) - Number(currentSale.returned_amount || 0)
      );
      const goodsNetRemaining = Math.max(0, round2(netBefore - (Number(currentSale.loading_fee) || 0)));
      const allReturnedAfter = currentSale.items.every((it) => {
        const after = Number(it.returned_quantity || 0) + (returnMap[it.id!]?.returnQty || 0);
        return after >= Number(it.quantity || 0) - 0.001;
      });
      const targetRefund = allReturnedAfter
        ? goodsNetRemaining
        : Math.min(totalRefund, goodsNetRemaining);
      if (Math.abs(targetRefund - totalRefund) > 0.004) {
        // Same true-up as the backend: absorb on the last lines.
        let adjustment = round2(targetRefund - totalRefund);
        for (let i = itemsToReturn.length - 1; i >= 0 && Math.abs(adjustment) > 0.004; i--) {
          const newLine = round2(itemsToReturn[i].refund_line_total + adjustment);
          if (newLine < 0) {
            adjustment = round2(adjustment + itemsToReturn[i].refund_line_total);
            itemsToReturn[i].refund_line_total = 0;
          } else {
            itemsToReturn[i].refund_line_total = newLine;
            adjustment = 0;
          }
        }
        totalRefund = round2(itemsToReturn.reduce((sum, it) => sum + it.refund_line_total, 0));
      }
    }

    const refundByItemId: Record<number, number> = {};
    for (const it of itemsToReturn) refundByItemId[it.sale_item_id] = it.refund_line_total;
    return {
      totalQty: roundQty(totalQty),
      totalRefund,
      itemsToReturn,
      refundByItemId,
      discountAmount: orderDiscount,
    };
  }, [currentSale, returnMap, returnNotes]);

  // Process Item Returns & Inventory Restock
  const handleProcessReturn = async () => {
    // FE-07: returns are ADMIN-only on the backend
    // (SalesController::returns requireAdmin -> 403). Never let a
    // cashier fill the whole form only to be rejected at submit.
    if (!isAdmin) {
      setReturnError('Returns are ADMIN only. Please ask an ADMIN to process this return.');
      setErrorMessage('Returns are ADMIN only. Please ask an ADMIN to process this return.');
      return;
    }
    if (currentSale?.status === 'VOID') {
      setErrorMessage('This sale is VOID. Returns cannot be processed against it.');
      return;
    }
    // L-02: a typed quantity that is invalid (>2dp or over the
    // returnable maximum) blocks Confirm with a visible error and
    // focus on that field; it is never silently rounded or clamped.
    if (currentSale?.items) {
      for (const item of currentSale.items) {
        if (!item.id) continue;
        const maxReturnable = roundQty(
          Math.max(0, Number(item.quantity || 0) - Number(item.returned_quantity || 0))
        );
        const raw = returnQtyInputs[item.id];
        const trimmed = raw === undefined ? '' : raw.trim();
        const typedQty = trimmed === '' ? 0 : Number(trimmed);
        const invalidTyped =
          trimmed !== '' &&
          (!/^\d*(\.\d{0,2})?$/.test(trimmed) || trimmed === '.' || typedQty > maxReturnable);
        const invalidSelected = (returnMap[item.id]?.returnQty || 0) > maxReturnable;
        if (invalidTyped || invalidSelected) {
          const unit = item.unit || 'pcs';
          const message =
            trimmed !== '' && !/^\d*(\.\d{0,2})?$/.test(trimmed)
              ? `Return quantity "${raw}" for ${item.product_name || 'this item'} is not valid. Enter a quantity of zero or more with at most 2 decimal places, for example 2.5 ${unit}.`
              : `Return quantity for ${item.product_name || 'this item'} is more than the maximum returnable ${formatQty(maxReturnable)} ${unit}. Please enter ${formatQty(maxReturnable)} or less.`;
          setReturnError(message);
          setErrorMessage(message);
          document.getElementById(`return-qty-${item.id}`)?.focus();
          return;
        }
      }
    }
    if (!currentSale || returnSummary.itemsToReturn.length === 0) {
      setReturnError('Please specify at least one item and quantity to return.');
      setErrorMessage('Please specify at least one item and quantity to return.');
      return;
    }

    // External refund gate (mirrors backend major 8): if this bill
    // was paid by bank/card/wallet and money beyond the due balance
    // is being refunded (not credited to khata), the reference is
    // mandatory — ask before submitting instead of failing with 422.
    const excessRefund = Math.max(
      0,
      Math.round((returnSummary.totalRefund - currentSale.due_amount) * 100) / 100
    );
    const saleMethod = String(currentSale.payment_method || '').trim();
    const paidExternally =
      saleMethod !== '' &&
      !['cash', 'credit', 'store credit'].includes(saleMethod.toLowerCase());
    const externalRef = externalRefundReference.trim();
    if (paidExternally && excessRefund > 0 && refundAction !== 'LEDGER_ADJUSTMENT' && !externalRef) {
      setReturnError(
        `This bill was paid by ${currentSale.payment_method}, so Rs. ${excessRefund.toLocaleString()} will be refunded externally (bank/card). Enter the external refund reference (transaction id) below — it is required.`
      );
      return;
    }
    if (externalRef.length > 100) {
      setReturnError('External refund reference must be 100 characters or less.');
      return;
    }

    setIsProcessingReturn(true);
    setErrorMessage(null);
    setSuccessMessage(null);
    setReturnError(null);

    try {
      // Backend returns() expects items[].quantity, refund_type
      // (CASH_REFUND | LEDGER_ADJUSTMENT | MIXED + cash_refund_amount) and
      // reason. AUTO = offset the invoice due first, cash for the rest.
      const refundType =
        isWalkInSale
          ? 'CASH_REFUND'
          : refundAction === 'AUTO'
          ? returnSummary.totalRefund <= currentSale.due_amount
            ? 'LEDGER_ADJUSTMENT'
            : currentSale.due_amount > 0
              ? 'MIXED'
              : 'CASH_REFUND'
          : refundAction;
      const cashRefundAmount =
        refundType === 'MIXED'
          ? Math.max(0, Math.round((returnSummary.totalRefund - currentSale.due_amount) * 100) / 100)
          : 0;

      const returnSignature = JSON.stringify({ sale: currentSale.id, items: returnSummary.itemsToReturn, refundType, cashRefundAmount, reason: returnNotes, externalRefundReference: externalRef });
      if (!returnIdempotencyRef.current || returnIdempotencyRef.current.signature !== returnSignature) {
        returnIdempotencyRef.current = { signature: returnSignature, key: `sales-return-${Date.now()}-${Math.random().toString(36).slice(2, 10)}` };
      }
      const res = await apiRequest<{
        return_id: number;
        return_number: string;
        total_refund_amount: number;
        cash_refund_amount: number;
        ledger_credit: number;
      }>(`/api/sales/${currentSale.id}/returns`, {
        method: 'POST',
        headers: { 'Idempotency-Key': returnIdempotencyRef.current.key },
        body: JSON.stringify({
          items: returnSummary.itemsToReturn.map((it) => ({
            sale_item_id: it.sale_item_id,
            product_id: it.product_id,
            quantity: it.return_quantity,
          })),
          refund_type: refundType,
          cash_refund_amount: cashRefundAmount,
          ...(externalRef ? { external_refund_reference: externalRef } : {}),
          reason: returnNotes || 'Item return processed at POS terminal',
        }),
      });

      if (res.success && res.data) {
        returnIdempotencyRef.current = null;
        setExternalRefundReference('');
        setReturnError(null);
        const slip = {
          returnNumber: res.data.return_number,
          totalRefund: Number(res.data.total_refund_amount || 0),
          cashRefund: Number(res.data.cash_refund_amount || 0),
          ledgerCredit: Number(res.data.ledger_credit || 0),
          refundType,
        };
        // Reload full invoice details (response has no nested invoice).
        // handleLookup clears the slip, so set it after the reload.
        const refreshed = await handleLookup(currentSale.invoice_number);
        setLatestReturnSlip(slip);
        setSuccessMessage(
          `Return ${res.data.return_number} processed! Stock replenished in database. Total adjusted: Rs. ${Number(res.data.total_refund_amount || 0).toLocaleString()}`
        );
        setActiveTab('returns');
        if (onInvoiceUpdated && refreshed) {
          onInvoiceUpdated(refreshed);
        }
      } else {
        // Backend 422 (e.g. external refund reference required for a
        // bank/card bill, possibly a mixed-payment bill this screen
        // cannot see) must be unmissable and actionable: show it
        // beside the Confirm button, not only at the modal top.
        const message =
          res.http_status === 422
            ? `Server rejected this return (422): ${res.message || 'Please check the return details and try again.'}`
            : res.message || 'Failed to process item return.';
        setReturnError(message);
        setErrorMessage(message);
      }
    } catch (err: any) {
      const message = err.message || 'Error communicating with database.';
      setReturnError(message);
      setErrorMessage(message);
    } finally {
      setIsProcessingReturn(false);
    }
  };

  // After a successful ADMIN void: close the confirmation, reload the
  // invoice so the VOID banner/status come from the server, and let the
  // parent (sales register / POS) refresh its list.
  const handleSaleVoided = async (result: any, message?: string) => {
    setShowVoidModal(false);
    if (!currentSale) return;
    const invoiceNumber = currentSale.invoice_number;
    const refreshed = await handleLookup(invoiceNumber);
    if (refreshed) {
      setSuccessMessage(message || `Sale ${invoiceNumber} has been voided.`);
      setActiveTab('details');
      if (onInvoiceUpdated) onInvoiceUpdated(refreshed);
    } else {
      // Void succeeded but the reload failed: reflect VOID locally so no
      // payment/return action stays enabled on this screen.
      const locallyVoided: Sale = {
        ...currentSale,
        status: 'VOID',
        voided_at: result?.voided_at || new Date().toISOString(),
        void_reason: result?.void_reason || currentSale.void_reason || null,
      };
      setCurrentSale(locallyVoided);
      setActiveTab('details');
      setSuccessMessage(message || `Sale ${invoiceNumber} has been voided.`);
      if (onInvoiceUpdated) onInvoiceUpdated(locallyVoided);
    }
  };

  return (
    <>
      <div className="fixed inset-0 z-50 flex items-center justify-center bg-stone-900/70 backdrop-blur-xs p-3 md:p-6 overflow-y-auto" role="dialog" aria-modal="true" aria-label="Invoice lookup and returns">
        <div className="bg-white rounded-xl shadow-2xl max-w-4xl w-full overflow-hidden flex flex-col max-h-[95vh] border border-stone-200 animate-in fade-in zoom-in-95 duration-150">
          {/* Header */}
          <div className="bg-stone-900 text-white px-5 py-3.5 flex items-center justify-between shrink-0">
            <div className="flex items-center space-x-3">
              <div className="p-2 bg-amber-600/20 text-amber-400 rounded-lg border border-amber-500/30">
                <BarcodeSvg value={currentSale ? currentSale.invoice_number : 'SCAN-POS'} width={60} height={20} showText={false} />
              </div>
              <div>
                <h3 className="font-bold text-sm tracking-wide flex items-center space-x-2">
                  <span>Verify Invoice & Item Return Center</span>
                </h3>
                <p className="text-[11px] text-stone-400">
                  Scan receipt barcode with scanner gun, check payment status & process item restocks
                </p>
              </div>
            </div>

            <button
              type="button"
              onClick={onClose}
              className="p-2 rounded-lg text-stone-400 hover:text-white hover:bg-stone-800 transition-colors"
             aria-label="Close">
              <X className="w-5 h-5" />
            </button>
          </div>

          {/* Scannable Search Bar */}
          <div className="p-4 bg-stone-50 border-b border-stone-200">
            <form
              onSubmit={(e) => {
                e.preventDefault();
                handleLookup();
              }}
              className="flex items-center space-x-2"
            >
              <div className="relative flex-1">
                <Search className="w-4 h-4 absolute left-3 top-1/2 -translate-y-1/2 text-stone-400" />
                <input
                  type="text"
                  autoFocus
                  placeholder="Scan receipt barcode with scanner gun OR type invoice # (e.g. INV-2026-1001)..."
                  aria-label="Scan receipt barcode with scanner gun OR type invoice # (e.g. INV-2026-1001)"
                  value={searchInput}
                  onChange={(e) => setSearchInput(e.target.value)}
                  className="w-full pl-9 pr-4 py-2.5 bg-white border-2 border-amber-500/40 rounded-lg text-xs md:text-sm font-medium focus:outline-none focus:ring-2 focus:ring-amber-500 focus:border-amber-600 shadow-xs"
                />
              </div>
              <button
                type="submit"
                disabled={isLoading || !searchInput.trim()}
                className="px-4 py-2.5 bg-amber-700 hover:bg-amber-800 disabled:opacity-50 text-white rounded-lg text-xs md:text-sm font-bold flex items-center space-x-1.5 shadow-xs transition-colors shrink-0"
              >
                {isLoading ? (
                  <span>Searching...</span>
                ) : (
                  <>
                    <Search className="w-4 h-4" />
                    <span>Pull Up Bill</span>
                  </>
                )}
              </button>
            </form>

            {/* Error Message */}
            {errorMessage && (
              <div className="mt-3 p-3 bg-rose-50 border border-rose-200 rounded-lg text-rose-700 text-xs flex items-center space-x-2">
                <AlertCircle className="w-4 h-4 shrink-0" />
                <span>{errorMessage}</span>
              </div>
            )}

            {/* Success Message */}
            {successMessage && (
              <div className="mt-3 p-3 bg-emerald-50 border border-emerald-200 rounded-lg text-emerald-800 text-xs flex items-center space-x-2" role="status">
                <CheckCircle2 className="w-4 h-4 shrink-0 text-emerald-600" />
                <span>{successMessage}</span>
              </div>
            )}

            {/* Return slip summary (cash handed back vs khata credit) */}
            {latestReturnSlip && (
              <div className="mt-3 p-3 bg-white border border-emerald-300 rounded-lg text-xs text-stone-800" role="status">
                <div className="font-bold text-emerald-900">
                  Return {latestReturnSlip.returnNumber} — total Rs.{' '}
                  {latestReturnSlip.totalRefund.toLocaleString()}
                </div>
                <div className="mt-1 flex flex-wrap gap-x-4 gap-y-1 text-stone-600">
                  <span>
                    Cash refund: <strong className="text-stone-900">Rs. {latestReturnSlip.cashRefund.toLocaleString()}</strong>
                  </span>
                  <span>
                    Khata credit: <strong className="text-stone-900">Rs. {latestReturnSlip.ledgerCredit.toLocaleString()}</strong>
                  </span>
                  <span>Refund type: {latestReturnSlip.refundType.replace(/_/g, ' ')}</span>
                </div>
              </div>
            )}
          </div>

          {/* Main Body */}
          {currentSale ? (
            <div className="flex-1 overflow-y-auto flex flex-col">
              {/* Invoice Status Banner */}
              <div className="p-4 bg-white border-b border-stone-200">
                <div className="flex flex-col md:flex-row md:items-center justify-between gap-3">
                  <div className="flex flex-col sm:flex-row sm:items-start gap-3 min-w-0">
                    {/* Barcode & QR Box */}
                    <div className="bg-stone-50 p-2 rounded-lg border border-stone-200 flex flex-col items-center">
                      <BarcodeSvg value={currentSale.invoice_number} width={130} height={36} showText={false} />
                      <span className="text-[11px] font-mono font-bold text-stone-800 mt-0.5">
                        {currentSale.invoice_number}
                      </span>
                    </div>

                    <div>
                      <div className="flex items-center space-x-2">
                        <span className="text-base font-black text-stone-900">
                          {currentSale.invoice_number}
                        </span>
                        {/* Status Badge */}
                        {isVoidSale ? (
                          <span className="px-2.5 py-0.5 rounded-full text-xs font-black bg-rose-700 text-white border border-rose-800 flex items-center space-x-1">
                            <Ban className="w-3.5 h-3.5" />
                            <span>VOID</span>
                          </span>
                        ) : currentSale.payment_status === 'PAID' ? (
                          <span className="px-2.5 py-0.5 rounded-full text-xs font-black bg-emerald-100 text-emerald-800 border border-emerald-300 flex items-center space-x-1">
                            <CheckCircle2 className="w-3.5 h-3.5" />
                            <span>FULLY PAID</span>
                          </span>
                        ) : currentSale.payment_status === 'PARTIAL' ? (
                          <span className="px-2.5 py-0.5 rounded-full text-xs font-black bg-amber-100 text-amber-800 border border-amber-300 flex items-center space-x-1">
                            <AlertTriangle className="w-3.5 h-3.5" />
                            <span>PARTIAL PAYMENT (Due: Rs. {currentSale.due_amount?.toLocaleString()})</span>
                          </span>
                        ) : (
                          <span className="px-2.5 py-0.5 rounded-full text-xs font-black bg-rose-100 text-rose-800 border border-rose-300 flex items-center space-x-1">
                            <AlertCircle className="w-3.5 h-3.5" />
                            <span>UNPAID / KHATA DUE: Rs. {currentSale.due_amount?.toLocaleString()}</span>
                          </span>
                        )}
                      </div>

                      <div className="text-xs text-stone-600 mt-1 flex flex-wrap items-center gap-x-4 gap-y-1">
                        <span className="flex items-center space-x-1">
                          <User className="w-3.5 h-3.5 text-stone-400" />
                          <strong className="text-stone-800">{currentSale.customer_name}</strong>
                          {currentSale.customer_phone && <span className="text-stone-500">({currentSale.customer_phone})</span>}
                        </span>
                        <span className="flex items-center space-x-1">
                          <Calendar className="w-3.5 h-3.5 text-stone-400" />
                          <span>{new Date(currentSale.sale_date).toLocaleString('en-PK')}</span>
                        </span>
                      </div>

                      {/* Prominent Cashier & Branch Audit Verification Box */}
                      <div className="mt-2 py-1.5 px-2.5 bg-amber-50/80 rounded-lg border border-amber-200 flex flex-wrap items-center gap-x-4 gap-y-1 text-xs">
                        <div className="flex items-center space-x-1.5 text-amber-900">
                          <Building className="w-3.5 h-3.5 text-amber-700" />
                          <span>Branch:</span>
                          <span className="font-bold text-stone-900 bg-white px-1.5 py-0.5 rounded border border-amber-200">
                            {currentSale.branch_name || 'Branch not recorded'} {currentSale.branch_code ? `(${currentSale.branch_code})` : ''}
                          </span>
                        </div>
                        <div className="flex items-center space-x-1.5 text-amber-900">
                          <ShieldCheck className="w-3.5 h-3.5 text-emerald-600" />
                          <span>Billed By:</span>
                          <span className="font-bold text-stone-900 bg-white px-1.5 py-0.5 rounded border border-amber-200">
                            {currentSale.cashier_name || 'Terminal Cashier'}
                          </span>
                        </div>
                      </div>
                    </div>
                  </div>

                  {/* Financial Stats Cards */}
                  <div className="grid grid-cols-2 sm:flex sm:items-center gap-2 bg-stone-50 p-2 rounded-lg border border-stone-200">
                    <div className="px-3 py-1 text-center">
                      <div className="text-[11px] uppercase font-bold text-stone-500">
                        {(currentSale.returned_amount || 0) > 0 ? 'Net Total' : 'Total Bill'}
                      </div>
                      <div className="text-sm font-black text-stone-900">
                        Rs. {(currentSale.net_total || currentSale.grand_total)?.toLocaleString()}
                      </div>
                      {(currentSale.returned_amount || 0) > 0 && (
                        <div className="text-[11px] text-rose-600 font-semibold">
                          Ret: -Rs. {currentSale.returned_amount?.toLocaleString()}
                        </div>
                      )}
                    </div>
                    <div className="hidden sm:block w-px h-8 bg-stone-300" />
                    <div className="px-3 py-1 text-center">
                      <div className="text-[11px] uppercase font-bold text-stone-500">Paid</div>
                      <div className="text-sm font-black text-emerald-700">
                        Rs. {currentSale.paid_amount?.toLocaleString()}
                      </div>
                    </div>
                    <div className="hidden sm:block w-px h-8 bg-stone-300" />
                    <div className="px-3 py-1 text-center">
                      <div className="text-[11px] uppercase font-bold text-stone-500">Pending Due</div>
                      <div className={`text-sm font-black ${currentSale.due_amount > 0 ? 'text-rose-700' : 'text-stone-400'}`}>
                        Rs. {currentSale.due_amount?.toLocaleString()}
                      </div>
                    </div>
                    <div className="hidden sm:block w-px h-8 bg-stone-300" />
                    <div className="px-3 py-1 text-center">
                      <div className="text-[11px] uppercase font-bold text-stone-500">Delivery Status</div>
                      <div className={`text-xs font-black ${totalRemainingDelivery > 0 ? 'text-amber-700' : 'text-emerald-700'}`}>
                        {totalRemainingDelivery > 0 ? `Pending (${totalRemainingDelivery} units)` : 'Fully Delivered'}
                      </div>
                    </div>
                  </div>
                </div>

                {/* VOID banner */}
                {isVoidSale && (
                  <div className="mt-4 p-3 bg-rose-700 text-white rounded-lg flex items-start space-x-2.5">
                    <Ban className="w-5 h-5 shrink-0 mt-0.5" />
                    <div className="text-xs">
                      <p className="font-black text-sm tracking-wide">THIS SALE IS VOID</p>
                      <p className="text-rose-100 mt-0.5">
                        {currentSale.voided_at
                          ? `Voided on ${new Date(currentSale.voided_at).toLocaleString('en-PK')}`
                          : 'Voided'}
                        {currentSale.voided_by_name ? ` by ${currentSale.voided_by_name}` : ''}
                        {currentSale.void_reason ? ` — Reason: ${currentSale.void_reason}` : ''}
                      </p>
                      <p className="text-rose-100 mt-0.5">
                        Payments, returns and deliveries are disabled for this invoice.
                      </p>
                    </div>
                  </div>
                )}

                {/* Sub Tabs */}
                <div className="flex items-center gap-2 mt-4 pt-3 border-t border-stone-200 overflow-x-auto pb-1 no-scrollbar touch-pan-x">
                  <button
                    type="button"
                    onClick={() => setActiveTab('details')}
                    className={`shrink-0 whitespace-nowrap px-3.5 py-1.5 rounded-lg text-xs font-bold flex items-center space-x-1.5 transition-colors disabled:opacity-40 disabled:cursor-not-allowed ${
                      activeTab === 'details'
                        ? 'bg-amber-700 text-white shadow-xs'
                        : 'bg-stone-100 text-stone-700 hover:bg-stone-200'
                    }`}
                  >
                    <Package className="w-3.5 h-3.5" />
                    <span>Bill Items ({currentSale.items?.length || 0})</span>
                  </button>

                  <button
                    type="button"
                    disabled={isVoidSale}
                    title={isVoidSale ? 'Disabled: this sale is VOID' : undefined}
                    onClick={() => setActiveTab('delivery')}
                    className={`shrink-0 whitespace-nowrap px-3.5 py-1.5 rounded-lg text-xs font-bold flex items-center space-x-1.5 transition-colors disabled:opacity-40 disabled:cursor-not-allowed ${
                      activeTab === 'delivery'
                        ? 'bg-amber-700 text-white shadow-xs'
                        : 'bg-stone-100 text-stone-700 hover:bg-stone-200'
                    }`}
                  >
                    <Truck className="w-3.5 h-3.5" />
                    <span>
                      Delivery / Pickup
                      {totalRemainingDelivery > 0 ? (
                        <span className="ml-1 px-1.5 py-0.2 bg-amber-700 text-white rounded-full text-[11px]">
                          {totalRemainingDelivery} Pending
                        </span>
                      ) : (
                        <span className="ml-1 px-1.5 py-0.2 bg-emerald-600 text-white rounded-full text-[11px]">
                          Complete
                        </span>
                      )}
                    </span>
                  </button>

                  <button
                    type="button"
                    disabled={isVoidSale}
                    title={isVoidSale ? 'Disabled: this sale is VOID' : undefined}
                    onClick={() => setActiveTab('payment')}
                    className={`shrink-0 whitespace-nowrap px-3.5 py-1.5 rounded-lg text-xs font-bold flex items-center space-x-1.5 transition-colors disabled:opacity-40 disabled:cursor-not-allowed ${
                      activeTab === 'payment'
                        ? 'bg-amber-700 text-white shadow-xs'
                        : 'bg-stone-100 text-stone-700 hover:bg-stone-200'
                    }`}
                  >
                    <DollarSign className="w-3.5 h-3.5" />
                    <span>
                      Quick Payment{' '}
                      {currentSale.due_amount > 0 && (
                        <span className="ml-1 px-1.5 py-0.2 bg-rose-600 text-white rounded-full text-[11px]">
                          Pending
                        </span>
                      )}
                    </span>
                  </button>

                  <button
                    type="button"
                    disabled={isVoidSale || !isAdmin}
                    title={
                      isVoidSale
                        ? 'Disabled: this sale is VOID'
                        : !isAdmin
                          ? 'Returns are ADMIN only. Please ask an ADMIN to process a return.'
                          : undefined
                    }
                    onClick={() => setActiveTab('returns')}
                    className={`shrink-0 whitespace-nowrap px-3.5 py-1.5 rounded-lg text-xs font-bold flex items-center space-x-1.5 transition-colors disabled:opacity-40 disabled:cursor-not-allowed ${
                      activeTab === 'returns'
                        ? 'bg-amber-700 text-white shadow-xs'
                        : 'bg-stone-100 text-stone-700 hover:bg-stone-200'
                    }`}
                  >
                    <RotateCcw className="w-3.5 h-3.5" />
                    <span>Return / Edit Items{!isAdmin ? ' (Admin only)' : ''}</span>
                  </button>

                  {currentSale.returns && currentSale.returns.length > 0 && (
                    <button
                      type="button"
                      onClick={() => setActiveTab('history')}
                      className={`shrink-0 whitespace-nowrap px-3.5 py-1.5 rounded-lg text-xs font-bold flex items-center space-x-1.5 transition-colors disabled:opacity-40 disabled:cursor-not-allowed ${
                        activeTab === 'history'
                          ? 'bg-amber-700 text-white shadow-xs'
                          : 'bg-stone-100 text-stone-700 hover:bg-stone-200'
                      }`}
                    >
                      <History className="w-3.5 h-3.5" />
                      <span>Return Slips ({currentSale.returns.length})</span>
                    </button>
                  )}

                  <div className="flex-1 min-w-2" />

                  {/* ADMIN-only sale void; hidden entirely for cashiers */}
                  {isAdmin && !isVoidSale && (
                    <button
                      type="button"
                      onClick={() => setShowVoidModal(true)}
                      className="shrink-0 whitespace-nowrap px-3 py-1.5 bg-white hover:bg-rose-50 text-rose-700 border border-rose-300 rounded-lg text-xs font-bold flex items-center space-x-1.5 transition-colors"
                      title="Void this sale (Admin only)"
                    >
                      <Ban className="w-3.5 h-3.5" />
                      <span>Void Sale</span>
                    </button>
                  )}

                  <button
                    type="button"
                    onClick={() => setShowReceiptModal(true)}
                    className="shrink-0 whitespace-nowrap px-3 py-1.5 bg-stone-800 hover:bg-stone-900 text-white rounded-lg text-xs font-semibold flex items-center space-x-1.5 transition-colors"
                  >
                    <Printer className="w-3.5 h-3.5" />
                    <span>Print Receipt</span>
                  </button>
                </div>
              </div>

              {!isAdmin && !isVoidSale && (
                <div className="px-4 pt-3">
                  <p className="rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-xs font-semibold text-amber-900">
                    Returns are ADMIN only. You can view this bill, take payment and manage
                    delivery; please ask an ADMIN to process a return.
                  </p>
                </div>
              )}

              {/* VOID sale opened directly on an action tab (e.g. Delivery) */}
              {isVoidSale && (activeTab === 'payment' || activeTab === 'delivery' || activeTab === 'returns') && (
                <div className="p-8 text-center text-stone-500 space-y-2">
                  <Ban className="w-8 h-8 mx-auto text-rose-600" />
                  <p className="font-bold text-stone-800 text-sm">This sale is VOID</p>
                  <p className="text-xs">
                    Payments, returns and deliveries cannot be recorded against a void invoice.
                  </p>
                  <button
                    type="button"
                    onClick={() => setActiveTab('details')}
                    className="px-4 py-2 bg-stone-800 hover:bg-stone-900 text-white rounded-lg text-xs font-bold transition-colors"
                  >
                    View Bill Items
                  </button>
                </div>
              )}

              {/* Tab 1: Line Items Details */}
              {activeTab === 'details' && (
                <div className="p-4 flex-1">
                  <h4 className="text-xs font-bold uppercase tracking-wider text-stone-600 mb-2">
                    Purchased Items & Delivery Breakdown
                  </h4>
                  <div className="border border-stone-200 rounded-lg overflow-x-auto">
                    <table className="w-full min-w-[560px] text-left text-xs">
                      <thead className="bg-stone-100 text-stone-700 font-bold border-b border-stone-200">
                        <tr>
                          <th className="py-2.5 px-3">Item / SKU</th>
                          <th className="py-2.5 px-2 text-center">Unit Price</th>
                          <th className="py-2.5 px-2 text-center">Purchased (Paid)</th>
                          <th className="py-2.5 px-2 text-center">Delivered</th>
                          <th className="py-2.5 px-2 text-center">Remaining</th>
                          <th className="py-2.5 px-2 text-center">Returned</th>
                          <th className="py-2.5 px-3 text-right">Line Total</th>
                        </tr>
                      </thead>
                      <tbody className="divide-y divide-stone-200">
                        {currentSale.items?.map((item, idx) => {
                          const returned = item.returned_quantity || 0;
                          const delivered = item.delivered_quantity !== undefined ? item.delivered_quantity : item.quantity;
                          const remaining = Math.max(0, item.quantity - returned - delivered);

                          return (
                            <tr key={idx} className="hover:bg-stone-50">
                              <td className="py-2.5 px-3">
                                <div className="font-bold text-stone-900">{item.product_name}</div>
                                <div className="text-[11px] text-stone-500">SKU: {item.sku || 'N/A'}</div>
                              </td>
                              <td className="py-2.5 px-2 text-center text-stone-800">
                                Rs. {item.unit_price?.toLocaleString()}
                              </td>
                              <td className="py-2.5 px-2 text-center font-bold text-stone-900">
                                {item.quantity} {item.unit || 'pcs'}
                              </td>
                              <td className="py-2.5 px-2 text-center font-bold text-emerald-700">
                                {delivered} {item.unit || 'pcs'}
                              </td>
                              <td className="py-2.5 px-2 text-center font-bold">
                                {remaining > 0 ? (
                                  <span className="px-2 py-0.5 bg-amber-100 text-amber-900 font-black rounded text-[11px]">
                                    {remaining} pending
                                  </span>
                                ) : (
                                  <span className="text-emerald-700 text-[11px] font-semibold">✓ Completed</span>
                                )}
                              </td>
                              <td className="py-2.5 px-2 text-center">
                                {returned > 0 ? (
                                  <span className="px-2 py-0.5 bg-rose-100 text-rose-800 font-bold rounded-full text-[11px]">
                                    -{returned} returned
                                  </span>
                                ) : (
                                  <span className="text-stone-400">0</span>
                                )}
                              </td>
                              <td className="py-2.5 px-3 text-right font-black text-stone-900">
                                Rs. {item.line_total?.toLocaleString()}
                              </td>
                            </tr>
                          );
                        })}
                      </tbody>
                    </table>
                  </div>

                  <div className="mt-4 flex justify-between items-center">
                    <div className="text-xs text-stone-500">
                      Payment is finalized for full purchase. Manage customer stock pickups anytime in the Delivery tab.
                    </div>
                    <div className="flex items-center space-x-2">
                      <button
                        type="button"
                        disabled={isVoidSale}
                        title={isVoidSale ? 'Disabled: this sale is VOID' : undefined}
                        onClick={() => setActiveTab('delivery')}
                        className="px-4 py-2 bg-amber-700 hover:bg-amber-800 disabled:opacity-40 disabled:cursor-not-allowed text-white rounded-lg text-xs font-bold flex items-center space-x-1.5 shadow-xs transition-colors"
                      >
                        <Truck className="w-4 h-4" />
                        <span>Manage Stock Pickups / Handover</span>
                      </button>
                      <button
                        type="button"
                        disabled={isVoidSale || !isAdmin}
                        title={
                          isVoidSale
                            ? 'Disabled: this sale is VOID'
                            : !isAdmin
                              ? 'Returns are ADMIN only. Please ask an ADMIN to process a return.'
                              : undefined
                        }
                        onClick={() => setActiveTab('returns')}
                        className="px-3.5 py-2 bg-stone-100 hover:bg-stone-200 disabled:opacity-40 disabled:cursor-not-allowed text-stone-700 rounded-lg text-xs font-bold flex items-center space-x-1.5 transition-colors"
                      >
                        <RotateCcw className="w-4 h-4" />
                        <span>Return Items{!isAdmin ? ' (Admin only)' : ''}</span>
                      </button>
                    </div>
                  </div>
                </div>
              )}

              {/* Tab 2: Quick Payment / Settlement */}
              {activeTab === 'payment' && !isVoidSale && (
                <div className="p-5 flex-1 max-w-2xl mx-auto w-full">
                  <div className="bg-stone-50 border border-stone-200 rounded-xl p-5 shadow-xs">
                    <div className="flex items-center space-x-2 text-stone-800 font-black text-sm mb-3">
                      <CreditCard className="w-5 h-5 text-amber-600" />
                      <span>Collect Payment for Invoice {currentSale.invoice_number}</span>
                    </div>

                    {currentSale.due_amount <= 0 ? (
                      <div className="p-4 bg-emerald-50 border border-emerald-200 rounded-lg text-emerald-800 text-xs flex items-center space-x-3">
                        <CheckCircle2 className="w-5 h-5 text-emerald-600 shrink-0" />
                        <div>
                          <p className="font-bold">This invoice is already FULLY PAID!</p>
                          <p className="text-stone-600 mt-0.5">
                            Total bill of Rs. {currentSale.grand_total?.toLocaleString()} has been settled in full.
                          </p>
                        </div>
                      </div>
                    ) : (
                      <div className="space-y-4">
                        {/* Pending Total Callout */}
                        <div className="p-4 bg-rose-50 border border-rose-200 rounded-lg flex items-center justify-between">
                          <div>
                            <span className="text-xs uppercase font-bold text-rose-700 block">Pending Amount Due</span>
                            <span className="text-2xl font-black text-rose-900">
                              Rs. {currentSale.due_amount?.toLocaleString()}
                            </span>
                          </div>
                          <button
                            type="button"
                            onClick={() => setPayAmount(String(currentSale.due_amount))}
                            className="px-3 py-1.5 bg-rose-700 hover:bg-rose-800 text-white rounded-lg text-xs font-bold shadow-xs transition-colors"
                          >
                            Pay Full Due (Rs. {currentSale.due_amount?.toLocaleString()})
                          </button>
                        </div>

                        {/* Payment Amount Input */}
                        <div>
                          <label className="block text-xs font-bold text-stone-700 mb-1">
                            Amount to Collect (Rs.)
                          </label>
                          <div className="relative">
                            <span className="absolute left-3 top-1/2 -translate-y-1/2 text-stone-400 font-bold text-xs">
                              Rs.
                            </span>
                            <input
                              type="number"
                              min="1"
                              max={currentSale.due_amount}
                              value={payAmount}
                              onChange={(e) => setPayAmount(e.target.value)}
                              className="w-full pl-9 pr-4 py-2 border border-stone-300 rounded-lg text-sm font-bold text-stone-900 focus:outline-none focus:ring-2 focus:ring-amber-500"
                            />
                          </div>
                        </div>

                        {/* Payment Method Selector */}
                        <div>
                          <label className="block text-xs font-bold text-stone-700 mb-1">
                            Payment Method
                          </label>
                          <div className="grid grid-cols-3 gap-2">
                            {(['Cash', 'Bank Transfer', 'Card'] as const).map((method) => (
                              <button
                                key={method}
                                type="button"
                                onClick={() => setPaymentMethod(method)}
                                className={`py-2 px-3 rounded-lg border text-xs font-bold transition-all ${
                                  paymentMethod === method
                                    ? 'bg-amber-700 border-amber-600 text-white shadow-xs'
                                    : 'bg-white border-stone-200 text-stone-700 hover:bg-stone-50'
                                }`}
                              >
                                {method}
                              </button>
                            ))}
                          </div>
                        </div>

                        {/* Optional Notes */}
                        <div>
                          <label className="block text-xs font-bold text-stone-700 mb-1">
                            Payment Reference / Receipt Notes (Optional)
                          </label>
                          <input
                            type="text"
                            placeholder="e.g. Paid in cash by contractor Majid"
                            value={payNotes}
                            onChange={(e) => setPayNotes(e.target.value)}
                            className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs focus:outline-none focus:ring-2 focus:ring-amber-500"
                          />
                        </div>

                        {/* Customer Khata impact note */}
                        <div className="p-3 bg-stone-100 rounded-lg text-[11px] text-stone-600 space-y-0.5">
                          <p className="font-bold text-stone-800">Database & Khata Ledger Synchronization:</p>
                          <p>
                            Collecting payment will immediately record a customer receipt in the customer ledger and reduce{' '}
                            <strong>{currentSale.customer_name}</strong>'s pending balance.
                          </p>
                        </div>

                        {/* Submit Button */}
                        <button
                          type="button"
                          disabled={isProcessingPayment || !payAmount || Number(payAmount) <= 0}
                          onClick={handleSettlePayment}
                          className="w-full py-3 bg-emerald-600 hover:bg-emerald-700 disabled:opacity-50 text-white rounded-lg font-bold text-sm shadow-md transition-colors flex items-center justify-center space-x-2"
                        >
                          {isProcessingPayment ? (
                            <span>Recording Payment...</span>
                          ) : (
                            <>
                              <CheckCircle2 className="w-5 h-5" />
                              <span>
                                Collect Rs. {Number(payAmount || 0).toLocaleString()} & Mark as Paid
                              </span>
                            </>
                          )}
                        </button>
                      </div>
                    )}
                  </div>
                </div>
              )}

              {/* Tab: Item Delivery & Pickup Management */}
              {activeTab === 'delivery' && !isVoidSale && (
                <div className="p-4 flex-1 flex flex-col space-y-4">
                  {/* Delivery Info Banner */}
                  <div className="p-3 bg-amber-50 border border-amber-300 rounded-lg text-xs text-amber-950 flex items-start space-x-3">
                    <Truck className="w-5 h-5 text-amber-700 shrink-0 mt-0.5" />
                    <div className="flex-1">
                      <p className="font-bold text-sm text-amber-950">Partial Item Delivery & Stock Balance Tracking</p>
                      <p className="text-[11px] text-amber-800 mt-0.5 leading-relaxed">
                        Total payment for invoice <strong>#{currentSale.invoice_number}</strong> was calculated on the full purchased quantity.
                        When the customer arrives to pick up items, enter the newly delivered quantities below. The remaining balance will automatically refresh and print on the customer's delivery slip.
                      </p>
                    </div>
                  </div>

                  {/* Summary Metric Strip */}
                  <div className="grid grid-cols-3 gap-3">
                    <div className="p-3 bg-stone-50 border border-stone-200 rounded-lg text-center">
                      <span className="text-[11px] uppercase font-bold text-stone-500 block">Total Purchased (Paid)</span>
                      <span className="text-xl font-black text-stone-900">{totalPurchasedQty} units</span>
                    </div>
                    <div className="p-3 bg-emerald-50 border border-emerald-200 rounded-lg text-center">
                      <span className="text-[11px] uppercase font-bold text-emerald-700 block">Total Picked Up</span>
                      <span className="text-xl font-black text-emerald-800">{totalDeliveredQty} units</span>
                    </div>
                    <div className={`p-3 rounded-lg text-center border ${
                      totalRemainingDelivery > 0 ? 'bg-amber-50 border-amber-300 text-amber-950' : 'bg-stone-50 border-stone-200 text-stone-600'
                    }`}>
                      <span className="text-[11px] uppercase font-bold text-amber-800 block">Remaining Stock Balance</span>
                      <span className="text-xl font-black text-amber-900">{totalRemainingDelivery} units</span>
                    </div>
                  </div>

                  {/* Item Delivery Table */}
                  <div className="border border-stone-200 rounded-lg overflow-x-auto bg-white shadow-xs">
                    <table className="w-full min-w-[560px] text-left text-xs">
                      <thead className="bg-stone-100 text-stone-700 font-bold border-b border-stone-200 uppercase text-[11px]">
                        <tr>
                          <th className="py-2.5 px-3">Item Description</th>
                          <th className="py-2.5 px-3 text-center">Total Purchased (Paid)</th>
                          <th className="py-2.5 px-3 text-center w-56">Delivered / Picked Up</th>
                          <th className="py-2.5 px-3 text-center">Remaining Balance</th>
                          <th className="py-2.5 px-3 text-center">Status</th>
                        </tr>
                      </thead>
                      <tbody className="divide-y divide-stone-200">
                        {currentSale.items?.map((item) => {
                          const purchased = Number(item.quantity);
                          const returnedQty = Number(item.returned_quantity || 0);
                          // D-12: deliverable = purchased - returned; the
                          // input may still show an already-delivered
                          // quantity above that (delivered, then returned).
                          const deliverable = Math.max(0, purchased - returnedQty);
                          const currentDeliveredVal = deliveryMap[item.id!] !== undefined 
                            ? Number(deliveryMap[item.id!]) 
                            : (item.delivered_quantity !== undefined ? Number(item.delivered_quantity) : purchased);
                          const currentRemaining = Math.max(0, deliverable - currentDeliveredVal);

                          return (
                            <tr key={item.id} className="hover:bg-stone-50/80">
                              <td className="py-3 px-3">
                                <div className="font-bold text-stone-900 text-sm">{item.product_name}</div>
                                <div className="text-[11px] text-stone-500 flex items-center space-x-2 mt-0.5">
                                  <span>SKU: {item.sku || 'N/A'}</span>
                                  <span>•</span>
                                  <span>Unit: {item.unit || 'Piece'}</span>
                                  <span>•</span>
                                  <span>Unit Price: Rs. {item.unit_price?.toLocaleString()}</span>
                                </div>
                              </td>

                              <td className="py-3 px-3 text-center font-bold text-stone-900 text-sm">
                                {purchased} {item.unit || 'pcs'}
                              </td>

                              <td className="py-3 px-3">
                                <div className="flex items-center space-x-2">
                                  <input
                                    type="number"
                                    min={0}
                                    max={Math.max(deliverable, currentDeliveredVal)}
                                    aria-label={`Delivered quantity for ${item.product_name || 'item'}`}
                                    value={currentDeliveredVal}
                                    onChange={(e) => {
                                      const num = Math.max(0, Math.min(Math.max(deliverable, currentDeliveredVal), Number(e.target.value) || 0));
                                      setDeliveryMap((prev) => ({
                                        ...prev,
                                        [item.id!]: num,
                                      }));
                                    }}
                                    className="w-24 px-2 py-1.5 border border-stone-300 rounded font-bold text-center text-stone-900 focus:outline-none focus:ring-2 focus:ring-amber-500 text-sm"
                                  />
                                  <span className="text-xs text-stone-500 font-medium">{item.unit || 'pcs'}</span>
                                  <button
                                    type="button"
                                    onClick={() => {
                                      setDeliveryMap((prev) => ({
                                        ...prev,
                                        [item.id!]: Math.max(deliverable, currentDeliveredVal),
                                      }));
                                    }}
                                    className="px-2 py-1 bg-stone-100 hover:bg-stone-200 text-[11px] font-bold text-stone-700 rounded border border-stone-200 whitespace-nowrap"
                                  >
                                    All ({deliverable})
                                  </button>
                                </div>
                              </td>

                              <td className="py-3 px-3 text-center">
                                <span className={`inline-block px-2.5 py-1 rounded text-xs font-black ${
                                  currentRemaining > 0 
                                    ? 'bg-amber-100 text-amber-900 border border-amber-300' 
                                    : 'bg-emerald-100 text-emerald-800'
                                }`}>
                                  {currentRemaining} {item.unit || 'pcs'}
                                </span>
                              </td>

                              <td className="py-3 px-3 text-center">
                                {currentRemaining === 0 ? (
                                  <span className="inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-bold bg-emerald-100 text-emerald-800">
                                    <CheckCircle2 className="w-3 h-3 mr-1" />
                                    Fully Delivered
                                  </span>
                                ) : (
                                  <span className="inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-bold bg-amber-100 text-amber-900">
                                    <Truck className="w-3 h-3 mr-1" />
                                    Partial ({currentRemaining} Left)
                                  </span>
                                )}
                              </td>
                            </tr>
                          );
                        })}
                      </tbody>
                    </table>
                  </div>

                  {/* Dispatch Notes Input & Action Button */}
                  <div className="bg-stone-50 border border-stone-200 rounded-lg p-4 space-y-3">
                    <div>
                      <label className="block text-xs font-bold text-stone-700 mb-1">
                        Delivery Notes / Gate Pass Reference (Optional)
                      </label>
                      <input
                        type="text"
                        placeholder="e.g. Loaded 100 bags on Shahzad Suzuki Pickup # LEJ-882, handed to customer driver"
                        value={deliveryNotes}
                        onChange={(e) => setDeliveryNotes(e.target.value)}
                        className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs focus:outline-none focus:ring-2 focus:ring-amber-500 bg-white"
                      />
                    </div>

                    <div className="flex items-center justify-between pt-1">
                      <button
                        type="button"
                        onClick={() => setShowReceiptModal(true)}
                        className="px-4 py-2 bg-stone-200 hover:bg-stone-300 text-stone-800 rounded-lg text-xs font-bold flex items-center space-x-1.5 transition-colors"
                      >
                        <Printer className="w-3.5 h-3.5" />
                        <span>Print Bill with Delivery Status</span>
                      </button>

                      <button
                        type="button"
                        disabled={isProcessingDelivery}
                        onClick={handleUpdateDelivery}
                        className="px-6 py-2.5 bg-amber-700 hover:bg-amber-800 disabled:opacity-50 text-white rounded-lg text-xs font-bold shadow-md flex items-center space-x-2 transition-colors"
                      >
                        {isProcessingDelivery ? (
                          <span>Updating Delivery...</span>
                        ) : (
                          <>
                            <CheckCircle2 className="w-4 h-4" />
                            <span>Save Delivery & Refresh Remaining Balance</span>
                          </>
                        )}
                      </button>
                    </div>
                  </div>

                  {/* Delivery History Logs (if any past pickups recorded) */}
                  {currentSale.delivery_logs && currentSale.delivery_logs.length > 0 && (
                    <div className="border border-stone-200 rounded-lg p-3 bg-white space-y-2">
                      <h5 className="text-xs font-bold uppercase text-stone-700 flex items-center space-x-1.5">
                        <History className="w-3.5 h-3.5 text-amber-600" />
                        <span>Previous Pickup & Delivery Log History</span>
                      </h5>
                      <div className="divide-y divide-stone-100 text-xs">
                        {currentSale.delivery_logs.map((log) => (
                          <div key={log.id} className="py-2 flex items-center justify-between">
                            <div>
                              <div className="font-semibold text-stone-900">
                                {log.product_name}: <span className="text-emerald-700 font-bold">+{log.delivered_quantity} units delivered</span>
                              </div>
                              <div className="text-[11px] text-stone-500 mt-0.5">
                                {log.notes && <span className="italic mr-2">"{log.notes}"</span>}
                                <span>Remaining balance after pickup: <strong>{log.remaining_after} units</strong></span>
                              </div>
                            </div>
                            <div className="text-right text-[11px] text-stone-500">
                              <div>{new Date(log.created_at).toLocaleString('en-PK')}</div>
                              {log.delivered_by_name && <div>By: {log.delivered_by_name}</div>}
                            </div>
                          </div>
                        ))}
                      </div>
                    </div>
                  )}
                </div>
              )}

              {/* Cashier opened directly on the returns tab */}
              {activeTab === 'returns' && !isVoidSale && !isAdmin && (
                <div className="p-8 text-center text-stone-500 space-y-2">
                  <ShieldCheck className="w-8 h-8 mx-auto text-amber-700" />
                  <p className="font-bold text-stone-800 text-sm">Returns are ADMIN only</p>
                  <p className="text-xs">
                    Please ask an ADMIN to process this return. You can still view the bill,
                    take payment and manage delivery from the other tabs.
                  </p>
                  <button
                    type="button"
                    onClick={() => setActiveTab('details')}
                    className="px-4 py-2 bg-stone-800 hover:bg-stone-900 text-white rounded-lg text-xs font-bold transition-colors"
                  >
                    View Bill Items
                  </button>
                </div>
              )}

              {/* Tab 3: Sales Return & Refund Management */}
              {activeTab === 'returns' && !isVoidSale && isAdmin && (
                <div className="p-4 flex-1 flex flex-col space-y-4">
                  {/* Explanation Banner */}
                  <div className="p-3 bg-amber-50/80 border border-amber-200 rounded-lg text-xs text-amber-900 flex items-start space-x-2">
                    <RotateCcw className="w-4 h-4 text-amber-700 shrink-0 mt-0.5" />
                    <div>
                      <p className="font-bold">Item Return & Automatic Inventory Restock</p>
                      <p className="text-[11px] text-amber-800 mt-0.5 leading-relaxed">
                        Select the quantity to return for each line item. Fractional quantities are allowed
                        (for example 2.5 kg, at most 2 decimal places, up to the maximum returnable). Returned
                        stock will be automatically added back to the products catalog and inventory audit trail.
                        Financial totals will be recalculated immediately.
                      </p>
                    </div>
                  </div>

                  {/* Return Table */}
                  <div className="border border-stone-200 rounded-lg overflow-x-auto bg-white">
                    <table className="w-full min-w-[560px] text-left text-xs">
                      <thead className="bg-stone-100 text-stone-700 font-bold border-b border-stone-200">
                        <tr>
                          <th className="py-2.5 px-3">Product Name & SKU</th>
                          <th className="py-2.5 px-3 text-center">Unit Price</th>
                          <th className="py-2.5 px-3 text-center">Purchased</th>
                          <th className="py-2.5 px-3 text-center">Already Returned</th>
                          <th className="py-2.5 px-3 text-center">Max Returnable</th>
                          <th className="py-2.5 px-3 text-center w-36">Return Qty</th>
                          <th className="py-2.5 px-3 text-right">Refund Line Total</th>
                        </tr>
                      </thead>
                      <tbody className="divide-y divide-stone-200">
                        {currentSale.items?.map((item) => {
                          const alreadyReturned = item.returned_quantity || 0;
                          const maxReturnable = roundQty(Math.max(0, item.quantity - alreadyReturned));
                          const currentReturnQty = returnMap[item.id!]?.returnQty || 0;
                          // S-13: net of the bill discount, as the
                          // backend will actually refund it.
                          const refundLine = returnSummary.refundByItemId[item.id!] || 0;

                          return (
                            <tr
                              key={item.id}
                              className={currentReturnQty > 0 ? 'bg-amber-50/60' : 'hover:bg-stone-50'}
                            >
                              <td className="py-2.5 px-3">
                                <div className="font-bold text-stone-900">{item.product_name}</div>
                                <div className="text-[11px] text-stone-500">SKU: {item.sku || 'N/A'}</div>
                              </td>
                              <td className="py-2.5 px-3 text-center text-stone-800">
                                Rs. {item.unit_price?.toLocaleString()}
                              </td>
                              <td className="py-2.5 px-3 text-center font-bold text-stone-800">
                                {formatQty(item.quantity)} {item.unit || 'pcs'}
                              </td>
                              <td className="py-2.5 px-3 text-center">
                                {alreadyReturned > 0 ? (
                                  <span className="text-rose-700 font-bold">{formatQty(alreadyReturned)}</span>
                                ) : (
                                  <span className="text-stone-400">0</span>
                                )}
                              </td>
                              <td className="py-2.5 px-3 text-center font-bold text-emerald-700">
                                {formatQty(maxReturnable)} {item.unit || 'pcs'}
                              </td>
                              <td className="py-2.5 px-3 text-center">
                                {maxReturnable <= 0 ? (
                                  <span className="text-[11px] text-stone-400 italic">Fully Returned</span>
                                ) : (
                                  <div className="flex items-center justify-center space-x-1">
                                    <button
                                      type="button"
                                      disabled={currentReturnQty <= 0}
                                      onClick={() =>
                                        handleItemReturnChange(item.id!, maxReturnable, currentReturnQty - 1)
                                      }
                                      className="w-6 h-6 rounded bg-stone-200 hover:bg-stone-300 disabled:opacity-30 text-xs font-bold flex items-center justify-center"
                                    >
                                      -
                                    </button>
                                    <input
                                      id={`return-qty-${item.id}`}
                                      type="number"
                                      inputMode="decimal"
                                      min="0"
                                      max={maxReturnable}
                                      step="0.01"
                                      aria-label={`Return quantity for ${item.product_name || 'item'} in ${item.unit || 'pcs'}, maximum ${formatQty(maxReturnable)}, fractional quantities like 2.5 are allowed`}
                                      value={returnQtyInputs[item.id!] ?? String(currentReturnQty)}
                                      onChange={(e) =>
                                        handleItemReturnInputChange(
                                          item.id!,
                                          maxReturnable,
                                          e.target.value,
                                          item.unit || 'pcs'
                                        )
                                      }
                                      className="w-16 text-center py-1 border border-stone-300 rounded font-bold text-xs focus:ring-1 focus:ring-amber-500"
                                    />
                                    <button
                                      type="button"
                                      disabled={currentReturnQty >= maxReturnable}
                                      onClick={() =>
                                        handleItemReturnChange(item.id!, maxReturnable, currentReturnQty + 1)
                                      }
                                      className="w-6 h-6 rounded bg-stone-200 hover:bg-stone-300 disabled:opacity-30 text-xs font-bold flex items-center justify-center"
                                    >
                                      +
                                    </button>
                                    <button
                                      type="button"
                                      onClick={() =>
                                        handleItemReturnChange(item.id!, maxReturnable, maxReturnable)
                                      }
                                      title="Return All Available"
                                      className="px-1.5 py-1 text-[11px] bg-stone-100 hover:bg-stone-200 text-stone-700 rounded border border-stone-300 font-semibold"
                                    >
                                      All
                                    </button>
                                  </div>
                                )}
                              </td>
                              <td className="py-2.5 px-3 text-right font-black text-stone-900">
                                {refundLine > 0 ? (
                                  <span className="text-rose-700">Rs. {refundLine.toLocaleString()}</span>
                                ) : (
                                  <span className="text-stone-400">Rs. 0</span>
                                )}
                              </td>
                            </tr>
                          );
                        })}
                      </tbody>
                    </table>
                  </div>

                  {/* Return Summary & Financial Action Box */}
                  <div className="p-4 bg-stone-50 border border-stone-200 rounded-xl space-y-3">
                    <div className="flex flex-col md:flex-row md:items-center justify-between gap-3 border-b border-stone-200 pb-3">
                      <div>
                        <span className="text-xs uppercase font-bold text-stone-500">Items to Return</span>
                        <div className="text-sm font-bold text-stone-900">
                          {returnSummary.totalQty} units across {returnSummary.itemsToReturn.length} products
                        </div>
                      </div>
                      <div className="text-right">
                        <span className="text-xs uppercase font-bold text-stone-500">Total Refund Value</span>
                        <div className="text-xl font-black text-rose-700">
                          Rs. {returnSummary.totalRefund.toLocaleString()}
                        </div>
                        {returnSummary.discountAmount > 0 && (
                          <div className="text-[11px] text-stone-500">
                            Net of this bill's Rs. {returnSummary.discountAmount.toLocaleString()} discount,
                            shared across its lines.
                          </div>
                        )}
                      </div>
                    </div>

                    {/* Financial Mechanism Explanation */}
                    <div className="p-3 bg-white border border-stone-200 rounded-lg text-xs space-y-1.5">
                      <span className="font-bold text-stone-800 block">Financial Adjustment Rule:</span>
                      {currentSale.due_amount > 0 ? (
                        <div className="text-stone-700 leading-relaxed">
                          ⚠️ This bill has a pending due balance of{' '}
                          <strong className="text-rose-700">Rs. {currentSale.due_amount?.toLocaleString()}</strong>.{' '}
                          Returning these items will automatically deduct up to{' '}
                          <strong>
                            Rs.{' '}
                            {Math.min(currentSale.due_amount, returnSummary.totalRefund).toLocaleString()}
                          </strong>{' '}
                          from the customer's pending Khata balance.
                          {returnSummary.totalRefund > currentSale.due_amount && (
                            <span className="block mt-1 text-emerald-700 font-bold">
                              The excess refund of Rs.{' '}
                              {(returnSummary.totalRefund - currentSale.due_amount).toLocaleString()} will be refunded{' '}
                              {['cash', 'credit', 'store credit'].includes(
                                String(currentSale.payment_method || '').trim().toLowerCase()
                              )
                                ? 'in Cash to the customer.'
                                : `externally, because this bill was paid by ${currentSale.payment_method} — an external refund reference is required below.`}
                            </span>
                          )}
                        </div>
                      ) : (
                        <div className="text-stone-700 leading-relaxed">
                          ✓ This bill was previously <strong className="text-emerald-700">FULLY PAID</strong>. The
                          cashier should return{' '}
                          <strong className="text-rose-700 font-black">
                            Rs. {returnSummary.totalRefund.toLocaleString()}
                          </strong>{' '}
                          {['cash', 'credit', 'store credit'].includes(
                            String(currentSale.payment_method || '').trim().toLowerCase()
                          )
                            ? isWalkInSale
                              ? 'in CASH to the customer. Walk-in customer has no khata account.'
                              : 'in CASH to the customer (or credit to Khata ledger if registered contractor).'
                            : isWalkInSale
                              ? `by external refund (${currentSale.payment_method}) — enter the transaction reference below. Walk-in customer has no khata account.`
                              : `by external refund (${currentSale.payment_method}) — enter the transaction reference below (or credit to Khata ledger instead).`}
                        </div>
                      )}
                    </div>

                    {/* Refund Action Selector */}
                    <div className="grid grid-cols-1 md:grid-cols-2 gap-3 pt-1">
                      <div>
                        <label className="block text-[11px] font-bold text-stone-700 mb-1">
                          Adjustment Preference
                        </label>
                        <select
                          value={refundAction}
                          onChange={(e: any) => setRefundAction(e.target.value)}
                          className="w-full px-3 py-2 bg-white border border-stone-300 rounded-lg text-xs font-semibold focus:ring-2 focus:ring-amber-500"
                        >
                          <option value="AUTO">Auto-Determine (Offset Udhaar / Cash Refund)</option>
                          <option value="CASH_REFUND">Return Cash to Customer</option>
                          {!isWalkInSale && (
                            <option value="LEDGER_ADJUSTMENT">Credit Customer Khata Account</option>
                          )}
                        </select>
                      </div>

                      <div>
                        <label className="block text-[11px] font-bold text-stone-700 mb-1">
                          Return Reason / Inspection Notes
                        </label>
                        <input
                          type="text"
                          placeholder="e.g. Leftover paint cans from painting contractor"
                          value={returnNotes}
                          onChange={(e) => setReturnNotes(e.target.value)}
                          className="w-full px-3 py-2 bg-white border border-stone-300 rounded-lg text-xs focus:ring-2 focus:ring-amber-500"
                        />
                      </div>
                    </div>

                    {/* External (bank/card/wallet) refund reference:
                        required by the backend when the excess refund
                        leaves outside the drawer. Shown whenever an
                        excess refund is possible (mixed-payment bills
                        can need it even if the bill method says Cash);
                        marked required when the bill was paid
                        externally. */}
                    {returnSummary.totalRefund > currentSale.due_amount &&
                      refundAction !== 'LEDGER_ADJUSTMENT' && (
                        <div>
                          <label className="block text-[11px] font-bold text-stone-700 mb-1">
                            External Refund Reference (bank/card transaction id)
                            {!['cash', 'credit', 'store credit'].includes(
                              String(currentSale.payment_method || '').trim().toLowerCase()
                            ) && <span className="text-rose-700"> * required — bill paid by {currentSale.payment_method}</span>}
                          </label>
                          <input
                            type="text"
                            maxLength={100}
                            placeholder="e.g. bank transfer / card refund transaction id"
                            value={externalRefundReference}
                            onChange={(e) => {
                              setExternalRefundReference(e.target.value);
                              setReturnError(null);
                            }}
                            className="w-full px-3 py-2 bg-white border border-stone-300 rounded-lg text-xs focus:ring-2 focus:ring-amber-500"
                          />
                          <span className="text-[11px] text-stone-400">
                            Refund the customer through the bank/card first, then enter that transaction reference here.
                          </span>
                        </div>
                      )}

                    {returnError && (
                      <div
                        className="p-3 bg-rose-50 border border-rose-300 rounded-lg text-rose-800 text-xs font-semibold flex items-start space-x-2"
                        role="alert"
                      >
                        <AlertCircle className="w-4 h-4 shrink-0 mt-0.5" />
                        <span>{returnError}</span>
                      </div>
                    )}

                    {/* Submit Return Button */}
                    <div className="pt-2 flex justify-end">
                      <button
                        type="button"
                        disabled={isProcessingReturn || returnSummary.totalQty <= 0}
                        onClick={handleProcessReturn}
                        className="px-6 py-2.5 bg-rose-700 hover:bg-rose-800 disabled:opacity-50 text-white rounded-lg font-bold text-xs md:text-sm shadow-md transition-colors flex items-center space-x-2"
                      >
                        {isProcessingReturn ? (
                          <span>Processing Return & Restock...</span>
                        ) : (
                          <>
                            <RotateCcw className="w-4 h-4" />
                            <span>
                              Confirm Return & Restock ({returnSummary.totalQty} Units - Rs.{' '}
                              {returnSummary.totalRefund.toLocaleString()})
                            </span>
                          </>
                        )}
                      </button>
                    </div>
                  </div>
                </div>
              )}

              {/* Tab 4: Return History Slips */}
              {activeTab === 'history' && (
                <div className="p-4 flex-1">
                  <h4 className="text-xs font-bold uppercase tracking-wider text-stone-600 mb-3">
                    Past Return Records for Invoice {currentSale.invoice_number}
                  </h4>

                  <div className="space-y-3">
                    {currentSale.returns?.map((ret) => (
                      <div
                        key={ret.id}
                        className="p-4 bg-stone-50 border border-stone-200 rounded-lg flex flex-col md:flex-row md:items-center justify-between gap-3"
                      >
                        <div>
                          <div className="flex items-center space-x-2">
                            <span className="font-mono font-black text-sm text-stone-900">
                              {ret.return_number}
                            </span>
                            <span className="px-2 py-0.5 bg-stone-200 text-stone-700 text-[11px] font-bold rounded">
                              {ret.refund_type}
                            </span>
                          </div>
                          <div className="text-xs text-stone-500 mt-0.5">
                            Processed on {new Date(ret.created_at).toLocaleString('en-PK')} by{' '}
                            {ret.processed_by_name || 'Cashier'}
                          </div>
                          {ret.reason && (
                            <div className="text-xs text-stone-700 mt-1 italic">"{ret.reason}"</div>
                          )}
                        </div>

                        <div className="text-right">
                          <div className="text-xs uppercase font-bold text-stone-500">Refund Amount</div>
                          <div className="text-base font-black text-rose-700">
                            Rs. {ret.total_refund_amount?.toLocaleString()}
                          </div>
                          <div className="text-[11px] text-stone-500">
                            Cash: Rs. {ret.cash_refund_amount?.toLocaleString()} | Ledger:{' '}
                            Rs. {ret.ledger_credit_amount?.toLocaleString()}
                          </div>
                        </div>
                      </div>
                    ))}
                  </div>
                </div>
              )}
            </div>
          ) : (
            /* Empty State */
            <div className="p-12 text-center text-stone-500 space-y-3">
              <div className="w-16 h-16 bg-stone-100 rounded-full flex items-center justify-center mx-auto text-stone-400">
                <BarcodeSvg value="SCAN-HERE" width={80} height={24} showText={false} />
              </div>
              <h4 className="font-bold text-stone-800 text-sm">No Invoice Selected</h4>
              <p className="text-xs max-w-md mx-auto text-stone-500">
                Scan any paper or digital receipt using your barcode scanner gun, or enter the invoice number above to
                verify payment status, collect pending balance, or process returns with automatic inventory restocking.
              </p>
            </div>
          )}
        </div>
      </div>

      {/* Printable Receipt Modal */}
      {showReceiptModal && currentSale && (
        <ReceiptModal sale={currentSale} onClose={() => setShowReceiptModal(false)} />
      )}

      {/* ADMIN sale void confirmation (preview + reason) */}
      {showVoidModal && currentSale && isAdmin && !isVoidSale && (
        <VoidSaleModal
          sale={currentSale}
          onClose={() => setShowVoidModal(false)}
          onVoided={handleSaleVoided}
        />
      )}
    </>
  );
};
