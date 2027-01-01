import React, { useEffect, useMemo, useRef, useState } from 'react';
import { useEscapeKey } from '../../hooks/useEscapeKey';
import { idempotencyKeyFor, IdempotencyRef } from '../../utils/idempotency';
import { Category, Product, Supplier } from '../../types';
import { apiRequest } from '../../services/api';
import { useSettings } from '../../context/SettingsContext';
import {
  X,
  SlidersHorizontal,
  TrendingUp,
  TrendingDown,
  Calculator,
  AlertCircle,
  RefreshCw,
  DollarSign,
} from 'lucide-react';

interface BulkPriceModalProps {
  isOpen: boolean;
  onClose: () => void;
  onSuccess: (count: number) => void;
  categories?: Category[];
  suppliers?: Supplier[];
}

export const BulkPriceModal: React.FC<BulkPriceModalProps> = ({
  isOpen,
  onClose,
  onSuccess,
  categories = [],
  suppliers = [],
}) => {
  useEscapeKey(onClose, isOpen);
  const { settings } = useSettings();
  const bulkIdempotencyRef = useRef<IdempotencyRef>(null);

  const [targetScope, setTargetScope] = useState<'all' | 'category' | 'supplier'>('all');
  const [selectedCategoryId, setSelectedCategoryId] = useState<string>('');
  const [selectedSupplierId, setSelectedSupplierId] = useState<string>('');

  const [actionType, setActionType] = useState<
    'RECALCULATE_FROM_COST' | 'PERCENTAGE_INCREASE' | 'PERCENTAGE_DECREASE' | 'FIXED_AMOUNT_ADD'
  >('PERCENTAGE_INCREASE');

  const [adjustmentValue, setAdjustmentValue] = useState<string>('5');
  const [roundTo, setRoundTo] = useState<number>(1);
  const [reason, setReason] = useState<string>('Market cost adjustment');

  const [isSubmitting, setIsSubmitting] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [previewProducts, setPreviewProducts] = useState<Product[] | null>(null);
  // F-05: set when the catalog could not be loaded in full, so the
  // preview counts are never silently short of the server scope.
  const [previewTruncated, setPreviewTruncated] = useState<string | null>(null);
  const [previewError, setPreviewError] = useState<string | null>(null);
  const [confirmedPreview, setConfirmedPreview] = useState(false);

  // Preview loads the full active catalog so the scope count and
  // sample old -> new prices match what the server will change.
  // F-05: /api/products caps a page at 1000, so page through with
  // limit/offset until the backend `total` is reached (safety cap
  // 20 pages); if still short, warn instead of previewing silently
  // on the first 1000 only.
  useEffect(() => {
    if (!isOpen) return;
    setConfirmedPreview(false);
    setPreviewError(null);
    setPreviewTruncated(null);
    setPreviewProducts(null);
    let cancelled = false;
    (async () => {
      const PAGE = 1000;
      const all: Product[] = [];
      let total: number | null = null;
      for (let page = 0; page < 20; page++) {
        const res = await apiRequest<Product[]>(
          `/api/products?status=active&limit=${PAGE}&offset=${all.length}`
        );
        if (cancelled) return;
        if (!res.success || !Array.isArray(res.data)) {
          setPreviewError(res.message || 'Preview could not be loaded.');
          return;
        }
        if (res.total !== undefined && res.total !== null) total = Number(res.total);
        const fresh = res.data.filter((prod) => !all.some((x) => x.id === prod.id));
        all.push(...fresh);
        if (total !== null ? all.length >= total : res.data.length < PAGE) break;
        if (fresh.length === 0) break;
      }
      if (cancelled) return;
      setPreviewProducts(all);
      if (total !== null && all.length < total) {
        setPreviewTruncated(
          `Preview loaded ${all.length} of ${total} active products, so the counts below may be short. The adjustment itself still applies to the full selected scope on the server.`
        );
      }
    })();
    return () => {
      cancelled = true;
    };
  }, [isOpen]);

  const preview = useMemo(() => {
    if (!previewProducts) return null;
    const scoped = previewProducts.filter((p) =>
      targetScope === 'category'
        ? String(p.category_id) === selectedCategoryId
        : targetScope === 'supplier'
        ? String(p.supplier_id ?? '') === selectedSupplierId
        : true
    );
    const raw = Math.abs(Number(adjustmentValue) || 0);
    const rows = scoped.map((p) => {
      const oldPrice = Number(p.selling_price) || 0;
      const cost = Number(p.purchase_price) || 0;
      let newPrice = oldPrice;
      if (actionType === 'PERCENTAGE_INCREASE') newPrice = oldPrice * (1 + raw / 100);
      else if (actionType === 'PERCENTAGE_DECREASE') newPrice = oldPrice * (1 - raw / 100);
      else if (actionType === 'FIXED_AMOUNT_ADD') newPrice = oldPrice + raw;
      else if (p.pricing_mode === 'MARKUP' && Number(p.markup_percentage) > 0)
        newPrice = cost * (1 + Number(p.markup_percentage) / 100);
      else if (p.pricing_mode === 'MARGIN' && Number(p.margin_percentage) > 0 && Number(p.margin_percentage) < 100)
        newPrice = cost / (1 - Number(p.margin_percentage) / 100);
      newPrice = Math.round(Math.max(0, newPrice) * 100) / 100;
      if (roundTo > 0 && newPrice > 0) {
        const rounded = Math.round(newPrice / roundTo) * roundTo;
        newPrice = Math.round((rounded > 0 ? rounded : newPrice) * 100) / 100;
      }
      return { product: p, oldPrice, newPrice, cost };
    });
    return {
      rows,
      changed: rows.filter((r) => Math.abs(r.newPrice - r.oldPrice) > 0.001 && r.newPrice > 0),
      belowCost: rows.filter((r) => r.newPrice > 0 && r.cost > 0 && r.newPrice < r.cost),
    };
  }, [previewProducts, targetScope, selectedCategoryId, selectedSupplierId, actionType, adjustmentValue, roundTo]);

  if (!isOpen) return null;

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (isSubmitting) return;
    setError(null);

    if (targetScope === 'category' && !selectedCategoryId) {
      setError('Please select a category.');
      return;
    }
    if (targetScope === 'supplier' && !selectedSupplierId) {
      setError('Please select a supplier.');
      return;
    }
    const rawValue = Math.abs(Number(adjustmentValue) || 0);
    if (actionType !== 'RECALCULATE_FROM_COST' && rawValue <= 0) {
      setError('Please enter an adjustment value greater than 0.');
      return;
    }
    if (actionType === 'PERCENTAGE_DECREASE' && rawValue >= 100) {
      setError('Percentage decrease must be less than 100%.');
      return;
    }
    if (!confirmedPreview) {
      setError('Please review the preview below and tick the confirmation box first.');
      return;
    }

    // Clear contract with the backend: scope by product_ids (empty = not
    // product-scoped) and/or category_id/supplier_id, adjustment_type
    // percent/fixed/recalculate_from_cost with a signed value (decrease is
    // negative), apply_to for the price field(s) this UI offers (selling).
    // action_type/adjustment_value are sent as legacy aliases of the same
    // instruction so older/newer backend builds read the same intent.
    const adjustmentType =
      actionType === 'RECALCULATE_FROM_COST'
        ? 'recalculate_from_cost'
        : actionType === 'FIXED_AMOUNT_ADD'
        ? 'fixed'
        : 'percent';
    const signedValue =
      actionType === 'RECALCULATE_FROM_COST'
        ? 0
        : actionType === 'PERCENTAGE_DECREASE'
        ? -rawValue
        : rawValue;

    const payload: any = {
      product_ids: [],
      category_id: targetScope === 'category' ? Number(selectedCategoryId) : null,
      supplier_id: targetScope === 'supplier' ? Number(selectedSupplierId) : null,
      adjustment_type: adjustmentType,
      value: signedValue,
      apply_to: 'selling',
      round_to: Number(roundTo) || 0,
      reason: reason.trim() || 'Bulk catalog price revision',
      action_type: actionType,
      adjustment_value: signedValue,
    };

    setIsSubmitting(true);
    try {
      const res = await apiRequest('/api/products/bulk-price-update', {
        method: 'POST',
        // A percent/fixed adjustment applied twice on retry would
        // compound prices; same payload reuses the key.
        headers: {
          'Idempotency-Key': idempotencyKeyFor(bulkIdempotencyRef, payload, 'bulk-price'),
        },
        body: JSON.stringify(payload),
      });

      if (res.success) {
        const updatedCount = Number(
          res.data?.updated_count ?? (res as any).updated_count ?? 0
        );
        if (updatedCount > 0) {
          bulkIdempotencyRef.current = null;
          onSuccess(updatedCount);
          onClose();
        } else {
          // A 200 that changed nothing is not a success to report.
          setError(
            'No product prices were updated. Check the selected scope and adjustment, then try again.'
          );
        }
      } else {
        setError(res.message || 'Failed to update prices.');
      }
    } catch (err: any) {
      setError(err.message || 'An error occurred during bulk update.');
    } finally {
      setIsSubmitting(false);
    }
  };

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center bg-stone-900/50 backdrop-blur-xs p-4" role="dialog" aria-modal="true" aria-label="Bulk price adjustment">
      <div className="bg-white rounded-2xl border border-stone-200 shadow-2xl w-full max-w-lg max-h-[92dvh] flex flex-col overflow-hidden animate-in fade-in zoom-in-95 duration-150">
        {/* Header */}
        <div className="px-6 py-4 border-b border-stone-200 flex items-center justify-between bg-stone-50/70">
          <div className="flex items-center space-x-2.5">
            <div className="w-9 h-9 rounded-xl bg-amber-100 text-amber-900 flex items-center justify-center font-bold">
              <SlidersHorizontal className="w-4 h-4" />
            </div>
            <div>
              <h2 className="text-base font-bold text-stone-900">Bulk Price Adjustment</h2>
              <p className="text-xs text-stone-500">
                Update multiple retail selling prices across your hardware catalog
              </p>
            </div>
          </div>
          <button
            type="button"
            onClick={onClose}
            className="text-stone-400 hover:text-stone-600 p-1.5 rounded-lg hover:bg-stone-100 transition-colors"
           aria-label="Close">
            <X className="w-5 h-5" />
          </button>
        </div>

        {/* Form */}
        <form onSubmit={handleSubmit} className="p-6 space-y-4 overflow-y-auto">
          {error && (
            <div className="p-3 bg-red-50 border border-red-200 rounded-lg text-xs text-red-700 flex items-center space-x-2">
              <AlertCircle className="w-4 h-4 text-red-600 shrink-0" />
              <span>{error}</span>
            </div>
          )}

          {/* Scope Selector */}
          <div>
            <label className="block text-xs font-semibold text-stone-700 mb-1.5">
              1. Target Scope
            </label>
            <div className="grid grid-cols-3 gap-2">
              <button
                type="button"
                onClick={() => setTargetScope('all')}
                className={`py-2 px-3 rounded-lg text-xs font-semibold border text-center transition-colors ${
                  targetScope === 'all'
                    ? 'bg-amber-800 text-white border-amber-800'
                    : 'bg-stone-50 border-stone-200 text-stone-700 hover:bg-stone-100'
                }`}
              >
                All Products
              </button>
              <button
                type="button"
                onClick={() => setTargetScope('category')}
                className={`py-2 px-3 rounded-lg text-xs font-semibold border text-center transition-colors ${
                  targetScope === 'category'
                    ? 'bg-amber-800 text-white border-amber-800'
                    : 'bg-stone-50 border-stone-200 text-stone-700 hover:bg-stone-100'
                }`}
              >
                By Category
              </button>
              <button
                type="button"
                onClick={() => setTargetScope('supplier')}
                className={`py-2 px-3 rounded-lg text-xs font-semibold border text-center transition-colors ${
                  targetScope === 'supplier'
                    ? 'bg-amber-800 text-white border-amber-800'
                    : 'bg-stone-50 border-stone-200 text-stone-700 hover:bg-stone-100'
                }`}
              >
                By Supplier
              </button>
            </div>

            {targetScope === 'category' && (
              <div className="mt-2.5">
                <select
                  required
                  value={selectedCategoryId}
                  onChange={(e) => setSelectedCategoryId(e.target.value)}
                  className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs focus:ring-2 focus:ring-amber-600 focus:outline-none bg-white"
                >
                  <option value="">-- Choose Category --</option>
                  {categories.map((c) => (
                    <option key={c.id} value={c.id}>
                      {c.name}
                    </option>
                  ))}
                </select>
              </div>
            )}

            {targetScope === 'supplier' && (
              <div className="mt-2.5">
                <select
                  required
                  value={selectedSupplierId}
                  onChange={(e) => setSelectedSupplierId(e.target.value)}
                  className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs focus:ring-2 focus:ring-amber-600 focus:outline-none bg-white"
                >
                  <option value="">-- Choose Supplier --</option>
                  {suppliers.map((s) => (
                    <option key={s.id} value={s.id}>
                      {s.name} ({s.company})
                    </option>
                  ))}
                </select>
              </div>
            )}
          </div>

          {/* Action Type */}
          <div>
            <label className="block text-xs font-semibold text-stone-700 mb-1.5">
              2. Price Adjustment Strategy
            </label>
            <div className="space-y-2">
              <label
                className={`flex items-start p-2.5 rounded-lg border cursor-pointer transition-colors ${
                  actionType === 'RECALCULATE_FROM_COST'
                    ? 'bg-amber-50/70 border-amber-600'
                    : 'border-stone-200 hover:bg-stone-50'
                }`}
              >
                <input
                  type="radio"
                  name="action_type"
                  checked={actionType === 'RECALCULATE_FROM_COST'}
                  onChange={() => setActionType('RECALCULATE_FROM_COST')}
                  className="mt-0.5 text-amber-700 focus:ring-amber-600"
                />
                <div className="ml-2.5">
                  <div className="text-xs font-bold text-stone-900 flex items-center space-x-1.5">
                    <Calculator className="w-3.5 h-3.5 text-amber-700" />
                    <span>Recalculate from Cost (Markup / Margin Formula)</span>
                  </div>
                  <p className="text-[11px] text-stone-500 mt-0.5">
                    Applies each product&apos;s configured pricing mode (e.g. +20% markup over cost).
                  </p>
                </div>
              </label>

              <label
                className={`flex items-start p-2.5 rounded-lg border cursor-pointer transition-colors ${
                  actionType === 'PERCENTAGE_INCREASE'
                    ? 'bg-amber-50/70 border-amber-600'
                    : 'border-stone-200 hover:bg-stone-50'
                }`}
              >
                <input
                  type="radio"
                  name="action_type"
                  checked={actionType === 'PERCENTAGE_INCREASE'}
                  onChange={() => setActionType('PERCENTAGE_INCREASE')}
                  className="mt-0.5 text-amber-700 focus:ring-amber-600"
                />
                <div className="ml-2.5">
                  <div className="text-xs font-bold text-stone-900 flex items-center space-x-1.5">
                    <TrendingUp className="w-3.5 h-3.5 text-emerald-700" />
                    <span>Percentage Increase (+X%)</span>
                  </div>
                  <p className="text-[11px] text-stone-500 mt-0.5">
                    Bump all existing retail prices by a uniform percentage (e.g., inflation adjustment).
                  </p>
                </div>
              </label>

              <label
                className={`flex items-start p-2.5 rounded-lg border cursor-pointer transition-colors ${
                  actionType === 'PERCENTAGE_DECREASE'
                    ? 'bg-amber-50/70 border-amber-600'
                    : 'border-stone-200 hover:bg-stone-50'
                }`}
              >
                <input
                  type="radio"
                  name="action_type"
                  checked={actionType === 'PERCENTAGE_DECREASE'}
                  onChange={() => setActionType('PERCENTAGE_DECREASE')}
                  className="mt-0.5 text-amber-700 focus:ring-amber-600"
                />
                <div className="ml-2.5">
                  <div className="text-xs font-bold text-stone-900 flex items-center space-x-1.5">
                    <TrendingDown className="w-3.5 h-3.5 text-rose-700" />
                    <span>Percentage Decrease (-X%)</span>
                  </div>
                  <p className="text-[11px] text-stone-500 mt-0.5">
                    Apply seasonal discount or price drop across targeted items.
                  </p>
                </div>
              </label>

              <label
                className={`flex items-start p-2.5 rounded-lg border cursor-pointer transition-colors ${
                  actionType === 'FIXED_AMOUNT_ADD'
                    ? 'bg-amber-50/70 border-amber-600'
                    : 'border-stone-200 hover:bg-stone-50'
                }`}
              >
                <input
                  type="radio"
                  name="action_type"
                  checked={actionType === 'FIXED_AMOUNT_ADD'}
                  onChange={() => setActionType('FIXED_AMOUNT_ADD')}
                  className="mt-0.5 text-amber-700 focus:ring-amber-600"
                />
                <div className="ml-2.5">
                  <div className="text-xs font-bold text-stone-900 flex items-center space-x-1.5">
                    <DollarSign className="w-3.5 h-3.5 text-amber-700" />
                    <span>Add Fixed Amount (+Rs. X)</span>
                  </div>
                  <p className="text-[11px] text-stone-500 mt-0.5">
                    Add a flat freight or handling surcharge to every item in scope.
                  </p>
                </div>
              </label>
            </div>
          </div>

          {/* Adjustment value if percentage or fixed amount */}
          {actionType !== 'RECALCULATE_FROM_COST' && (
            <div>
              <label className="block text-xs font-semibold text-stone-700 mb-1">
                {actionType === 'FIXED_AMOUNT_ADD'
                  ? `Amount to Add (${settings.currency})`
                  : 'Adjustment Percentage (%)'}
              </label>
              <div className="relative">
                <input
                  type="number"
                  step="any"
                  required
                  min="0.1"
                  value={adjustmentValue}
                  onChange={(e) => setAdjustmentValue(e.target.value)}
                  className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs font-mono font-bold focus:ring-2 focus:ring-amber-600 focus:outline-none"
                />
                <span className="absolute right-3 top-2 text-xs font-bold text-stone-400">
                  {actionType === 'FIXED_AMOUNT_ADD' ? settings.currency : '%'}
                </span>
              </div>
            </div>
          )}

          {/* Rounding & Reason */}
          <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <div>
              <label className="block text-xs font-semibold text-stone-700 mb-1">
                Round Prices To
              </label>
              <select
                value={roundTo}
                onChange={(e) => setRoundTo(Number(e.target.value))}
                className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs focus:ring-2 focus:ring-amber-600 focus:outline-none bg-white"
              >
                <option value={0}>Exact (No rounding)</option>
                <option value={1}>Nearest 1 {settings.currency}</option>
                <option value={5}>Nearest 5 {settings.currency}</option>
                <option value={10}>Nearest 10 {settings.currency}</option>
                <option value={50}>Nearest 50 {settings.currency}</option>
              </select>
            </div>

            <div>
              <label className="block text-xs font-semibold text-stone-700 mb-1">
                Audit Reason
              </label>
              <input
                type="text"
                required
                value={reason}
                onChange={(e) => setReason(e.target.value)}
                placeholder="e.g. Factory price revision"
                className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs focus:ring-2 focus:ring-amber-600 focus:outline-none"
              />
            </div>
          </div>

          {/* Preview: scope count + sample old -> new before applying */}
          <div className="p-3 bg-stone-50 rounded-xl border border-stone-200 text-xs space-y-2">
            <p className="font-bold text-stone-800">Preview</p>
            {previewTruncated && (
              <p className="text-amber-800 font-semibold">{previewTruncated}</p>
            )}
            {previewError ? (
              <p className="text-rose-700 font-semibold">
                Preview could not be loaded ({previewError}). Close and reopen to retry before applying.
              </p>
            ) : !preview ? (
              <p className="text-stone-500">Loading catalog for preview…</p>
            ) : (
              <>
                <p className="text-stone-600">
                  <strong className="text-stone-900">{preview.rows.length}</strong> product(s) in scope,{' '}
                  <strong className="text-stone-900">{preview.changed.length}</strong> price(s) will change.
                  {preview.belowCost.length > 0 && (
                    <span className="text-rose-700 font-bold">
                      {' '}{preview.belowCost.length} would sell below purchase cost.
                    </span>
                  )}
                </p>
                {preview.changed.slice(0, 8).map((r) => (
                  <div key={r.product.id} className="flex justify-between gap-3 text-stone-600">
                    <span className="truncate">{r.product.name}</span>
                    <span className="font-mono shrink-0">
                      Rs. {r.oldPrice.toLocaleString()} → <strong className="text-stone-900">Rs. {r.newPrice.toLocaleString()}</strong>
                    </span>
                  </div>
                ))}
                {preview.changed.length > 8 && (
                  <p className="text-stone-400">…and {preview.changed.length - 8} more.</p>
                )}
                {preview.changed.length === 0 && (
                  <p className="text-stone-500">No prices would change with these settings.</p>
                )}
              </>
            )}
            <label className="flex items-start gap-2 pt-1 cursor-pointer">
              <input
                type="checkbox"
                checked={confirmedPreview}
                onChange={(e) => setConfirmedPreview(e.target.checked)}
                className="mt-0.5 rounded text-amber-700"
              />
              <span className="text-stone-700 font-semibold">
                I reviewed this preview and want to apply it to the products in scope.
              </span>
            </label>
          </div>

          <div className="p-3 bg-amber-50 rounded-xl border border-amber-200 text-xs text-amber-900 leading-relaxed">
            <strong>Note:</strong> Every changed product price will be automatically logged to the{' '}
            <em>Price & Cost History Audit Trail</em> with the specified reason and your user name.
          </div>

          {/* Actions */}
          <div className="pt-2 flex items-center justify-end space-x-2">
            <button
              type="button"
              onClick={onClose}
              className="px-4 py-2 border border-stone-300 rounded-lg text-xs font-semibold text-stone-700 hover:bg-stone-50 transition-colors"
            >
              Cancel
            </button>
            <button
              type="submit"
              disabled={isSubmitting}
              className="px-4 py-2 bg-amber-800 hover:bg-amber-900 text-white rounded-lg text-xs font-semibold shadow-xs transition-colors flex items-center space-x-1.5"
            >
              {isSubmitting && <RefreshCw className="w-3.5 h-3.5 animate-spin" />}
              <span>Execute Price Adjustment</span>
            </button>
          </div>
        </form>
      </div>
    </div>
  );
};
