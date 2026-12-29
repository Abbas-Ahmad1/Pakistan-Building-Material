import React, { useEffect, useRef, useState } from 'react';
import { useEscapeKey } from '../../hooks/useEscapeKey';
import { idempotencyKeyFor, IdempotencyRef } from '../../utils/idempotency';
import { X, Ban, AlertCircle, AlertTriangle, RefreshCw } from 'lucide-react';
import { Sale, SaleVoidPreview } from '../../types';
import { apiRequest } from '../../services/api';

interface VoidSaleModalProps {
  sale: Sale;
  onClose: () => void;
  // Called after a successful void. `result` is whatever the backend
  // returned in `data` (updated sale or a flat summary); the parent
  // refreshes the invoice either way.
  onVoided: (result: any, message?: string) => void;
}

// Preview payloads are handled defensively: the breakdown may be the data
// object itself or nested under `breakdown`/`preview`, money fields may be
// numeric strings, and blockers may be strings or {code,message} objects.
const pickAmount = (obj: any, keys: string[]): number | null => {
  for (const key of keys) {
    if (obj && obj[key] !== undefined && obj[key] !== null && obj[key] !== '') {
      const value = Number(obj[key]);
      if (!Number.isNaN(value)) return value;
    }
  }
  return null;
};

const normalizeBlockers = (raw: any): string[] => {
  const list = Array.isArray(raw) ? raw : raw ? [raw] : [];
  return list
    .map((entry: any) => {
      if (typeof entry === 'string') return entry;
      if (entry && typeof entry === 'object') {
        return entry.message || entry.reason || entry.code || '';
      }
      return '';
    })
    .filter((text: string) => text.trim().length > 0);
};

const normalizePreview = (data: any): SaleVoidPreview => {
  const root = data && typeof data === 'object' ? data : {};
  const nested = root.breakdown || root.preview || root;
  return { ...root, ...nested };
};

// Render a backend error with its HTTP status (403/409/422 ...) and any
// field-level validation errors, instead of a generic failure line.
const formatApiError = (res: any, fallback: string): string => {
  const parts: string[] = [];
  const status = Number(res?.http_status) || 0;
  const message = typeof res?.message === 'string' && res.message.trim() ? res.message.trim() : fallback;
  parts.push(status >= 400 ? `(${status}) ${message}` : message);

  const errors = res?.errors;
  if (errors && typeof errors === 'object') {
    for (const value of Object.values(errors)) {
      if (Array.isArray(value)) {
        value.forEach((item) => {
          if (typeof item === 'string' && item.trim() && !parts.includes(item.trim())) {
            parts.push(item.trim());
          }
        });
      } else if (typeof value === 'string' && value.trim() && !parts.includes(value.trim())) {
        parts.push(value.trim());
      }
    }
  }

  const blockers = normalizeBlockers(res?.data?.blockers ?? res?.blockers);
  blockers.forEach((blocker) => {
    if (!parts.includes(blocker)) parts.push(blocker);
  });

  return parts.join(' ');
};

export const VoidSaleModal: React.FC<VoidSaleModalProps> = ({ sale, onClose, onVoided }) => {
  useEscapeKey(onClose);
  const voidIdempotencyRef = useRef<IdempotencyRef>(null);
  const [preview, setPreview] = useState<SaleVoidPreview | null>(null);
  const [isLoadingPreview, setIsLoadingPreview] = useState(true);
  const [previewError, setPreviewError] = useState<string | null>(null);
  const [submitError, setSubmitError] = useState<string | null>(null);
  const [isSubmitting, setIsSubmitting] = useState(false);

  const [reason, setReason] = useState('');
  const [goodsReceived, setGoodsReceived] = useState(false);
  const [refundReference, setRefundReference] = useState('');

  const fetchPreview = async () => {
    setIsLoadingPreview(true);
    setPreviewError(null);
    try {
      // GET /api/sales/{id}/void-preview (ADMIN only)
      const res = await apiRequest<SaleVoidPreview>(`/api/sales/${sale.id}/void-preview`);
      if (res.success) {
        setPreview(normalizePreview(res.data ?? res));
      } else {
        setPreview(null);
        setPreviewError(formatApiError(res, 'Failed to load the void preview.'));
      }
    } catch (err: any) {
      setPreview(null);
      setPreviewError(err?.message || 'Failed to load the void preview.');
    } finally {
      setIsLoadingPreview(false);
    }
  };

  useEffect(() => {
    fetchPreview();
    // Preview is per-sale; the modal is mounted fresh for each void attempt.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [sale.id]);

  const checkoutRefund = pickAmount(preview, ['checkout_refund', 'checkout_refund_amount']);
  const cashRefund = pickAmount(preview, ['cash_refund', 'cash_refund_amount']);
  const externalRefund = pickAmount(preview, ['external_refund', 'external_refund_amount']);
  const advanceRestored = pickAmount(preview, [
    'advance_restored',
    'advance_restored_amount',
    'advance_to_restore',
  ]);
  const dueCancelled = pickAmount(preview, [
    'due_cancelled',
    'due_canceled',
    'due_cancelled_amount',
    'khata_cancelled',
  ]);
  const blockers = normalizeBlockers(preview?.blockers ?? preview?.blocker);
  const previewSaysCannotVoid = preview?.can_void === false || preview?.voidable === false;
  const isBlocked = blockers.length > 0 || previewSaysCannotVoid;

  // BIZ-01: the goods-received confirmation is required when goods
  // were handed over (delivered quantity > 0) — voiding restores the
  // full sold quantity to stock, so delivered goods must be back
  // first. A purely pending sale needs no confirmation. The preview
  // flag/quantities win; the sale's status/items are the fallback,
  // and an unknown delivery state shows the checkbox rather than
  // silently assuming nothing was handed over.
  const previewDeliveryStatus =
    typeof preview?.delivery_status === 'string' ? preview.delivery_status.toUpperCase() : null;
  const saleDeliveryStatus =
    typeof sale.delivery_status === 'string' ? sale.delivery_status.toUpperCase() : null;
  const deliveryStatus = previewDeliveryStatus || saleDeliveryStatus;
  const itemDeliveredQty = (sale.items || []).reduce(
    (sum, item) => sum + Math.max(0, Number(item.delivered_quantity || 0)),
    0
  );
  const itemTotalQty = (sale.items || []).reduce(
    (sum, item) => sum + Math.max(0, Number(item.quantity || 0)),
    0
  );
  const deliveredQty = pickAmount(preview, ['delivered_quantity']) ?? itemDeliveredQty;
  const totalQty = pickAmount(preview, ['total_quantity']) ?? itemTotalQty;
  const isPartialDelivery = deliveredQty > 0 && totalQty > 0 && deliveredQty < totalQty;
  const showGoodsReceived =
    preview?.goods_received_required === true ||
    preview?.requires_goods_received === true ||
    deliveredQty > 0 ||
    deliveryStatus === 'DELIVERED' ||
    deliveryStatus === 'PARTIAL_DELIVERY' ||
    deliveryStatus === 'PARTIAL' ||
    deliveryStatus === null;
  // Whenever the checkbox is shown the backend requires it, so it
  // gates the Confirm button instead of failing after submit.
  const goodsReceivedMandatory = showGoodsReceived;

  // Refund reference is optional in general, but the backend requires it
  // when part of the checkout refund is non-cash (bank/card/wallet).
  const refundReferenceMandatory = preview?.requires_refund_reference === true;
  const refundReferenceMissing = refundReferenceMandatory && refundReference.trim().length === 0;

  const reasonMissing = reason.trim().length === 0;
  const canSubmit =
    !isLoadingPreview &&
    !previewError &&
    preview !== null &&
    !isBlocked &&
    !reasonMissing &&
    !refundReferenceMissing &&
    (!goodsReceivedMandatory || goodsReceived) &&
    !isSubmitting;

  const handleConfirmVoid = async () => {
    if (!canSubmit) return;
    setIsSubmitting(true);
    setSubmitError(null);
    try {
      // POST /api/sales/{id}/void (ADMIN only)
      const voidPayload = {
        reason: reason.trim(),
        // When nothing was delivered the checkbox is not shown and
        // the confirmation is not required by the contract.
        goods_received: showGoodsReceived ? goodsReceived : true,
        refund_reference: refundReference.trim() || null,
      };
      const res = await apiRequest<any>(`/api/sales/${sale.id}/void`, {
        method: 'POST',
        headers: {
          'Idempotency-Key': idempotencyKeyFor(
            voidIdempotencyRef,
            { sale_id: sale.id, ...voidPayload },
            'sale-void'
          ),
        },
        body: JSON.stringify(voidPayload),
      });
      if (res.success) {
        voidIdempotencyRef.current = null;
        onVoided(res.data ?? null, res.message);
      } else {
        setSubmitError(formatApiError(res, 'Failed to void this sale.'));
        // A 409 usually means the state changed under us (already void,
        // new return/payment): refresh the preview so blockers update.
        if (Number(res.http_status) === 409) {
          fetchPreview();
        }
      }
    } catch (err: any) {
      setSubmitError(err?.message || 'Failed to void this sale.');
    } finally {
      setIsSubmitting(false);
    }
  };

  const breakdownRows: Array<{ label: string; amount: number | null; hint: string }> = [
    {
      label: 'Checkout refund',
      amount: checkoutRefund,
      hint: 'Amount collected at checkout to give back',
    },
    {
      label: 'Cash refund (from current open shift)',
      amount: cashRefund,
      hint: 'Cash to hand back to the customer',
    },
    {
      label: 'External (non-cash) refund',
      amount: externalRefund,
      hint: 'Bank / card / wallet part of the checkout refund',
    },
    {
      label: 'Advance restored',
      amount: advanceRestored,
      hint: 'Khata advance returned to the customer balance',
    },
    {
      label: 'Due cancelled',
      amount: dueCancelled,
      hint: 'Outstanding khata due removed by this void',
    },
  ];

  return (
    <div className="fixed inset-0 z-[60] flex items-center justify-center bg-stone-900/70 backdrop-blur-xs p-3 md:p-6 overflow-y-auto" role="dialog" aria-modal="true" aria-label="Void sale">
      <div className="bg-white rounded-xl shadow-2xl max-w-lg w-full overflow-hidden flex flex-col max-h-[95vh] border border-stone-200">
        {/* Header */}
        <div className="bg-rose-800 text-white px-5 py-3.5 flex items-center justify-between shrink-0">
          <div className="flex items-center space-x-2.5">
            <Ban className="w-5 h-5" />
            <div>
              <h3 className="font-bold text-sm tracking-wide">Void Sale {sale.invoice_number}</h3>
              <p className="text-[11px] text-rose-200">
                Admin only. This reverses the sale, stock and khata entries.
              </p>
            </div>
          </div>
          <button
            type="button"
            onClick={onClose}
            disabled={isSubmitting}
            className="p-2 rounded-lg text-rose-200 hover:text-white hover:bg-rose-700 disabled:opacity-50 transition-colors"
           aria-label="Close">
            <X className="w-5 h-5" />
          </button>
        </div>

        <div className="p-5 space-y-4 overflow-y-auto">
          {/* Preview breakdown */}
          {isLoadingPreview ? (
            <div className="py-8 text-center text-stone-500 text-xs">
              <RefreshCw className="w-6 h-6 animate-spin mx-auto mb-2 text-rose-700" />
              Loading void preview...
            </div>
          ) : previewError ? (
            <div className="p-3 bg-rose-50 border border-rose-200 rounded-lg text-rose-800 text-xs space-y-2">
              <div className="flex items-start space-x-2">
                <AlertCircle className="w-4 h-4 shrink-0 mt-0.5" />
                <span className="font-semibold">{previewError}</span>
              </div>
              <button
                type="button"
                onClick={fetchPreview}
                className="px-3 py-1.5 bg-white border border-rose-300 hover:bg-rose-100 rounded-lg text-xs font-bold text-rose-800 transition-colors"
              >
                Retry preview
              </button>
            </div>
          ) : (
            <div className="border border-stone-200 rounded-lg overflow-hidden">
              <div className="px-3.5 py-2 bg-stone-50 border-b border-stone-200 text-[11px] font-bold uppercase tracking-wider text-stone-600">
                Void breakdown
              </div>
              <div className="divide-y divide-stone-100">
                {breakdownRows
                  .filter((row) => row.label !== 'External (non-cash) refund' || row.amount !== null)
                  .map((row) => (
                  <div key={row.label} className="px-3.5 py-2.5 flex items-center justify-between gap-3">
                    <div>
                      <div className="text-xs font-bold text-stone-800">{row.label}</div>
                      <div className="text-[11px] text-stone-500">{row.hint}</div>
                    </div>
                    <div className="text-sm font-black text-stone-900 whitespace-nowrap">
                      {row.amount === null ? (
                        <span className="text-stone-400 font-semibold text-xs">Not provided</span>
                      ) : (
                        `Rs. ${row.amount.toLocaleString()}`
                      )}
                    </div>
                  </div>
                  ))}
              </div>
              {preview?.requires_open_shift === true && (
                <div className="px-3.5 py-2 bg-amber-50 border-t border-amber-200 text-[11px] text-amber-900">
                  The cash refund is paid from your current open shift in the sale branch.
                  {preview?.session_branch_matches === false
                    ? ' You are currently in a different branch — switch branch first.'
                    : ''}
                </div>
              )}
            </div>
          )}

          {/* Blockers */}
          {!isLoadingPreview && !previewError && isBlocked && (
            <div className="p-3 bg-amber-50 border border-amber-300 rounded-lg text-amber-900 text-xs space-y-1.5">
              <div className="flex items-center space-x-2 font-bold">
                <AlertTriangle className="w-4 h-4 shrink-0" />
                <span>This sale cannot be voided right now:</span>
              </div>
              {blockers.length > 0 ? (
                <ul className="list-disc pl-5 space-y-0.5">
                  {blockers.map((blocker, idx) => (
                    <li key={idx}>{blocker}</li>
                  ))}
                </ul>
              ) : (
                <p>The server reports this sale is not voidable.</p>
              )}
            </div>
          )}

          {/* Mandatory reason */}
          <div>
            <label className="block text-xs font-bold text-stone-700 mb-1">
              Void reason <span className="text-rose-700">*</span>
            </label>
            <textarea
              value={reason}
              maxLength={500}
              onChange={(e) => setReason(e.target.value)}
              rows={3}
              placeholder="e.g. Wrong items billed, customer cancelled the order"
              className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs focus:outline-none focus:ring-2 focus:ring-rose-500"
            />
            {reasonMissing && (
              <p className="text-[11px] text-stone-500 mt-1">A reason is required to void a sale.</p>
            )}
          </div>

          {/* Goods received back (required when any quantity was delivered) */}
          {showGoodsReceived && (
            <label className="flex items-start space-x-2.5 p-3 bg-stone-50 border border-stone-200 rounded-lg cursor-pointer">
              <input
                type="checkbox"
                checked={goodsReceived}
                onChange={(e) => setGoodsReceived(e.target.checked)}
                className="mt-0.5 w-4 h-4 accent-rose-700"
              />
              <span className="text-xs text-stone-800">
                <span className="font-bold">Goods received back</span>
                {goodsReceivedMandatory && <span className="text-rose-700 font-bold"> *</span>}
                <span className="block text-[11px] text-stone-500 mt-0.5">
                  {isPartialDelivery
                    ? `Part of this sale was delivered (${deliveredQty} of ${totalQty}). Confirm the delivered goods have been received back before voiding — voiding restores the full quantity to stock.`
                    : 'This sale was delivered. Confirm the goods have been received back before voiding — voiding restores the full quantity to stock.'}
                </span>
                {goodsReceivedMandatory && !goodsReceived && (
                  <span className="block text-[11px] font-semibold text-rose-700 mt-0.5">
                    Tick this confirmation to enable Confirm Void.
                  </span>
                )}
              </span>
            </label>
          )}

          {/* Refund reference: optional, required for non-cash refunds */}
          <div>
            <label className="block text-xs font-bold text-stone-700 mb-1">
              Refund reference{' '}
              {refundReferenceMandatory ? (
                <span className="text-rose-700">*</span>
              ) : (
                <span className="text-stone-400 font-semibold">(optional)</span>
              )}
            </label>
            <input
              type="text"
              value={refundReference}
              maxLength={100}
              onChange={(e) => setRefundReference(e.target.value)}
              placeholder="e.g. JazzCash / bank transfer reference"
              className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs focus:outline-none focus:ring-2 focus:ring-rose-500"
            />
            {refundReferenceMandatory && (
              <p className="text-[11px] text-stone-500 mt-1">
                Required because part of this refund is non-cash
                {externalRefund !== null ? ` (Rs. ${externalRefund.toLocaleString()})` : ''}.
              </p>
            )}
          </div>

          {/* Submit error (403 / 409 / 422 ...) */}
          {submitError && (
            <div className="p-3 bg-rose-50 border border-rose-200 rounded-lg text-rose-800 text-xs flex items-start space-x-2">
              <AlertCircle className="w-4 h-4 shrink-0 mt-0.5" />
              <span className="font-semibold">{submitError}</span>
            </div>
          )}
        </div>

        {/* Footer actions */}
        <div className="px-5 py-3.5 bg-stone-50 border-t border-stone-200 flex items-center justify-end space-x-2 shrink-0">
          <button
            type="button"
            onClick={onClose}
            disabled={isSubmitting}
            className="px-4 py-2 bg-white border border-stone-300 hover:bg-stone-100 disabled:opacity-50 rounded-lg text-xs font-bold text-stone-700 transition-colors"
          >
            Cancel
          </button>
          <button
            type="button"
            onClick={handleConfirmVoid}
            disabled={!canSubmit}
            className="px-5 py-2 bg-rose-700 hover:bg-rose-800 disabled:opacity-50 text-white rounded-lg text-xs font-bold shadow-md flex items-center space-x-1.5 transition-colors"
          >
            <Ban className="w-3.5 h-3.5" />
            <span>{isSubmitting ? 'Voiding...' : 'Confirm Void'}</span>
          </button>
        </div>
      </div>
    </div>
  );
};
