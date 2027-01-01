import React, { useMemo, useState } from 'react';
import { X } from 'lucide-react';
import { Product } from '../../types';

export interface VariantGroup {
  key: string;
  title: string;
  brand: string;
  variants: Product[];
}

/** A product is a variant when any variant attribute is set. */
export function isVariantProduct(p: Product): boolean {
  return Boolean(
    (p.variant_group && p.variant_group.trim()) ||
    (p.color_name && p.color_name.trim()) ||
    (p.color_code && String(p.color_code).trim()) ||
    (p.packing && p.packing.trim())
  );
}

export function variantGroupKey(p: Product): string {
  const group = (p.variant_group && p.variant_group.trim()) || p.name.trim();
  return `${group.toLowerCase()}|${(p.brand || '').trim().toLowerCase()}|${p.category_id}`;
}

export function variantGroupTitle(p: Product): string {
  return (p.variant_group && p.variant_group.trim()) || p.name.trim();
}

const PACKING_ORDER = ['bucket', 'gallon', 'quarter', 'tinlet'];
export function packingRank(packing?: string | null): number {
  const i = PACKING_ORDER.indexOf((packing || '').trim().toLowerCase());
  return i === -1 ? PACKING_ORDER.length : i;
}

interface Props {
  group: VariantGroup;
  allowNegativeStock: boolean;
  onClose: () => void;
  onPick: (product: Product) => boolean;
}

/**
 * Colour -> packing picker for grouped variants (paint shade card
 * flow). Selecting a packing adds that exact product variant to the
 * cart; out-of-stock packings are disabled unless negative stock is
 * allowed. Errors from add-to-cart stay visible inside the modal.
 */
export const VariantPickerModal: React.FC<Props> = ({ group, allowNegativeStock, onClose, onPick }) => {
  const colors = useMemo(() => {
    const map = new Map<string, { name: string; code: string; variants: Product[]; stock: number }>();
    group.variants.forEach((v) => {
      const name = (v.color_name || '').trim();
      const code = String(v.color_code || '').trim();
      const key = `${name.toLowerCase()}|${code.toLowerCase()}`;
      const entry = map.get(key) || { name, code, variants: [], stock: 0 };
      entry.variants.push(v);
      entry.stock += Number(v.current_stock) || 0;
      map.set(key, entry);
    });
    return Array.from(map.values()).sort((a, b) =>
      (a.code || a.name).localeCompare(b.code || b.name, undefined, { numeric: true })
    );
  }, [group]);

  const hasColors = colors.some((c) => c.name || c.code);
  const [selectedColorKey, setSelectedColorKey] = useState<string | null>(
    hasColors && colors.length === 1 ? `${colors[0].name.toLowerCase()}|${colors[0].code.toLowerCase()}` : null
  );
  const [error, setError] = useState<string | null>(null);

  const selectedColor = colors.find(
    (c) => `${c.name.toLowerCase()}|${c.code.toLowerCase()}` === selectedColorKey
  );
  const packings = useMemo(() => {
    const rows = hasColors ? selectedColor?.variants || [] : group.variants;
    return [...rows].sort(
      (a, b) => packingRank(a.packing) - packingRank(b.packing) || (a.packing || '').localeCompare(b.packing || '')
    );
  }, [hasColors, selectedColor, group]);

  const pick = (product: Product) => {
    setError(null);
    if (onPick(product)) {
      onClose();
    } else {
      setError(
        `'${product.name}' could not be added. Check stock and try again.`
      );
    }
  };

  return (
    <div className="fixed inset-0 z-[70] bg-black/50 flex items-end sm:items-center justify-center p-0 sm:p-4" role="dialog" aria-modal="true" aria-label={`Choose variant for ${group.title}`}>
      <div className="bg-white w-full sm:max-w-lg max-h-[92dvh] overflow-y-auto rounded-t-2xl sm:rounded-2xl shadow-xl box-border">
        <div className="sticky top-0 bg-[#ead9bd] px-4 py-3 flex items-start justify-between gap-3 border-b border-stone-200">
          <div className="min-w-0">
            <h3 className="text-sm font-black text-stone-900 break-words">{group.title}</h3>
            <p className="text-[11px] text-stone-600">
              {group.brand ? `${group.brand} · ` : ''}{group.variants.length} variants — choose {hasColors ? 'colour, then packing' : 'packing'}
            </p>
          </div>
          <button type="button" onClick={onClose} aria-label="Close variant picker" className="shrink-0 p-1.5 rounded-lg hover:bg-white/60">
            <X className="w-4 h-4" />
          </button>
        </div>

        <div className="p-4 space-y-4 min-w-0">
          {error && (
            <div role="alert" className="bg-rose-50 border border-rose-300 text-rose-800 text-xs font-semibold rounded-lg px-3 py-2">
              {error}
            </div>
          )}

          {hasColors && (
            <div>
              <p className="text-xs font-bold text-stone-800 mb-2">1. Colour</p>
              <div className="flex flex-wrap gap-1.5">
                {colors.map((c) => {
                  const key = `${c.name.toLowerCase()}|${c.code.toLowerCase()}`;
                  const active = key === selectedColorKey;
                  const out = c.stock <= 0 && !allowNegativeStock;
                  return (
                    <button
                      key={key}
                      type="button"
                      disabled={out}
                      onClick={() => { setSelectedColorKey(key); setError(null); }}
                      className={`px-2.5 py-1.5 rounded-lg border text-xs font-semibold text-left ${
                        out
                          ? 'bg-stone-100 border-stone-200 text-stone-400 cursor-not-allowed'
                          : active
                          ? 'bg-amber-700 border-amber-700 text-white'
                          : 'bg-white border-stone-300 text-stone-800 hover:border-amber-500'
                      }`}
                    >
                      {c.name || 'Colour'}{c.code ? ` ${c.code}` : ''}
                      <span className={`block text-[10px] font-medium ${active ? 'text-amber-100' : 'text-stone-500'}`}>
                        {c.stock > 0 ? `${c.stock} in stock` : 'Out of stock'}
                      </span>
                    </button>
                  );
                })}
              </div>
            </div>
          )}

          <div>
            <p className="text-xs font-bold text-stone-800 mb-2">{hasColors ? '2. Packing' : 'Packing'}</p>
            {hasColors && !selectedColor ? (
              <p className="text-xs text-stone-500 bg-stone-50 border border-stone-200 rounded-lg px-3 py-2">
                Select a colour above to see Bucket / Gallon / Quarter / Tinlet prices and stock.
              </p>
            ) : packings.length === 0 ? (
              <p role="alert" className="text-xs text-rose-700 bg-rose-50 border border-rose-200 rounded-lg px-3 py-2">
                No packing is available for this selection.
              </p>
            ) : (
              <div className="grid grid-cols-2 gap-2">
                {packings.map((v) => {
                  const out = v.current_stock <= 0;
                  const blocked = out && !allowNegativeStock;
                  return (
                    <button
                      key={v.id}
                      type="button"
                      disabled={blocked}
                      onClick={() => pick(v)}
                      className={`min-w-0 p-3 rounded-xl border text-left ${
                        blocked
                          ? 'bg-stone-100 border-stone-200 opacity-60 cursor-not-allowed'
                          : 'bg-white border-stone-300 hover:border-amber-500 hover:bg-amber-50/50 active:scale-[0.99]'
                      }`}
                    >
                      <span className="block text-xs font-black text-stone-900 break-words">
                        {v.packing || v.unit}
                      </span>
                      <span className="block text-xs font-bold text-amber-800 mt-0.5">
                        Rs. {Number(v.selling_price || 0).toLocaleString()}
                      </span>
                      <span className={`inline-block mt-1 px-1.5 py-0.5 rounded text-[10px] font-bold ${out ? 'bg-rose-100 text-rose-800' : 'bg-emerald-50 text-emerald-700'}`}>
                        {out ? (allowNegativeStock ? '0 Left — bill anyway' : 'Out of stock') : `${v.current_stock} ${v.unit} available`}
                      </span>
                    </button>
                  );
                })}
              </div>
            )}
          </div>
        </div>
      </div>
    </div>
  );
};
