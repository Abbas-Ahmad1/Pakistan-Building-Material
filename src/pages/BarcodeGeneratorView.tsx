import React, { useState, useEffect, useRef } from 'react';
import {
  Barcode,
  Printer,
  Plus,
  Trash2,
  Settings,
  RefreshCw,
  Tag,
} from 'lucide-react';
import { apiRequest } from '../services/api';
import { useSettings } from '../context/SettingsContext';
import { BarcodeSvg } from '../components/common/BarcodeSvg';
import { Product, Category } from '../types';

// Real Code 128-B encoding lives in components/common/BarcodeSvg (shared with
// receipts/POS): Start-B (104), ASCII 32-126 mapped to code values 0-94,
// weighted mod-103 checksum, standard 11-module bar/space patterns, stop
// pattern 2331112, and a 10-module quiet zone on each side.
// Self-check: "ABC123" -> values 33,34,35,17,18,19;
// checksum = (104 + 33*1 + 34*2 + 35*3 + 17*4 + 18*5 + 19*6) mod 103
//          = 582 mod 103 = 67 (pattern 141122).
//
// Code 128-B can only encode printable ASCII (32-126). The shared component
// clamps anything outside that range, which would print a barcode that scans
// as a DIFFERENT value than the text under it, so labels refuse to render a
// barcode for such values instead of silently printing a wrong one.
const isCode128BEncodable = (value: string): boolean =>
  value.length > 0 && [...value].every((ch) => ch.charCodeAt(0) >= 32 && ch.charCodeAt(0) <= 126);

const LabelBarcode: React.FC<{ value: string; width?: number; height?: number }> = ({
  value,
  width = 140,
  height = 40,
}) => {
  if (!isCode128BEncodable(value)) {
    return (
      <div
        className="mx-auto flex items-center justify-center border border-dashed border-red-300 bg-red-50 px-1 text-center text-[9px] font-bold leading-tight text-red-700"
        style={{ width, height }}
      >
        Barcode value has characters Code 128 cannot encode — fix the SKU/barcode
      </div>
    );
  }
  return <BarcodeSvg value={value} width={width} height={height} showText={false} />;
};

export const BarcodeGeneratorView: React.FC = () => {
  const { settings } = useSettings();

  const [products, setProducts] = useState<Product[]>([]);
  const [categories, setCategories] = useState<Category[]>([]);
  const [isLoading, setIsLoading] = useState(true);
  const [loadError, setLoadError] = useState<string | null>(null);
  // FE-03/OPS-01: server search/category + paging with total, instead
  // of the first 500 catalog rows filtered in the browser.
  const PAGE_SIZE = 50;
  const [totalCount, setTotalCount] = useState<number | null>(null);
  const [isLoadingMore, setIsLoadingMore] = useState(false);

  // Filters
  const [search, setSearch] = useState('');
  const [selectedCategory, setSelectedCategory] = useState('all');

  // Print Queue
  const [printQueue, setPrintQueue] = useState<{ product: Product; count: number }[]>([]);

  // Label Design Config
  const [labelType, setLabelType] = useState<'shelf' | 'compact' | 'sheet'>('shelf');
  const [showStoreName, setShowStoreName] = useState(true);
  const [showBrand, setShowBrand] = useState(true);
  const [showSku, setShowSku] = useState(true);

  const catalogSeqRef = useRef(0);
  const fetchProducts = async (append = false) => {
    const seq = ++catalogSeqRef.current;
    if (append) setIsLoadingMore(true); else setIsLoading(true);
    try {
      const params = new URLSearchParams({
        limit: String(PAGE_SIZE),
        offset: String(append ? products.length : 0),
      });
      if (search.trim()) params.set('search', search.trim());
      if (selectedCategory !== 'all') params.set('category_id', selectedCategory);
      const prodRes = await apiRequest<Product[]>(`/api/products?${params.toString()}`);
      if (seq !== catalogSeqRef.current) return;
      if (prodRes.success && prodRes.data) {
        // Print queue starts EMPTY and is never touched here: staff
        // add exactly the labels they want to print.
        setProducts((prev) =>
          append
            ? [...prev, ...prodRes.data!.filter((r) => !prev.some((x) => x.id === r.id))]
            : prodRes.data!
        );
        setTotalCount(prodRes.total !== undefined && prodRes.total !== null ? Number(prodRes.total) : null);
        setLoadError(null);
      } else {
        setLoadError(
          append
            ? prodRes.message || 'Could not load more products. Loaded rows are unchanged.'
            : prodRes.message || 'Failed to load products.'
        );
      }
    } catch (err) {
      console.error('Error fetching catalog:', err);
      if (seq === catalogSeqRef.current) {
        setLoadError('Failed to load the product catalog. Please try again.');
      }
    } finally {
      if (seq === catalogSeqRef.current) {
        setIsLoading(false);
        setIsLoadingMore(false);
      }
    }
  };

  const fetchCatalog = async () => {
    const catRes = await apiRequest<Category[]>('/api/categories');
    if (catRes.success && catRes.data) setCategories(catRes.data);
    else setLoadError(catRes.message || 'Failed to load categories.');
    fetchProducts();
  };

  useEffect(() => {
    fetchCatalog();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  // Server search/category: refetch page 1 (debounced for typing).
  const firstFilterRunRef = useRef(true);
  useEffect(() => {
    if (firstFilterRunRef.current) {
      firstFilterRunRef.current = false;
      return;
    }
    const timer = setTimeout(() => fetchProducts(), 250);
    return () => clearTimeout(timer);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [search, selectedCategory]);

  const handleAddToQueue = (prod: Product) => {
    const existingIndex = printQueue.findIndex((item) => item.product.id === prod.id);
    if (existingIndex >= 0) {
      const copy = [...printQueue];
      copy[existingIndex].count += 1;
      setPrintQueue(copy);
    } else {
      setPrintQueue([...printQueue, { product: prod, count: 1 }]);
    }
  };

  const handleAddAllFiltered = () => {
    const newItems = filteredProducts.map((p) => ({ product: p, count: 1 }));
    setPrintQueue((prev) => {
      const ids = new Set(prev.map((i) => i.product.id));
      const filtered = newItems.filter((i) => !ids.has(i.product.id));
      return [...prev, ...filtered];
    });
  };

  const handleUpdateCount = (id: number, delta: number) => {
    setPrintQueue((prev) =>
      prev
        .map((item) => {
          if (item.product.id === id) {
            const next = item.count + delta;
            return next > 0 ? { ...item, count: next } : null;
          }
          return item;
        })
        .filter(Boolean) as { product: Product; count: number }[]
    );
  };

  const handleRemoveFromQueue = (id: number) => {
    setPrintQueue((prev) => prev.filter((i) => i.product.id !== id));
  };

  const handleClearQueue = () => {
    setPrintQueue([]);
  };

  // Already filtered on the server (search + category).
  const filteredProducts = products;

  // Expand queue by count for print layout
  const expandedPrintList: Product[] = [];
  printQueue.forEach((item) => {
    for (let i = 0; i < item.count; i++) {
      expandedPrintList.push(item.product);
    }
  });

  return (
    <div className="flex-1 p-3 sm:p-6 lg:p-8 bg-stone-50 overflow-y-auto space-y-6 print:p-0 print:bg-white print:overflow-visible print:space-y-0">
      {/* Header */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4 print:hidden">
        <div>
          <h1 className="text-xl lg:text-2xl font-black text-stone-900 tracking-tight flex items-center space-x-2">
            <Barcode className="w-6 h-6 text-amber-600" />
            <span>Barcode & Shelf Price Tag Generator</span>
          </h1>
          <p className="text-xs text-stone-600 mt-0.5">
            Design and print custom barcode stickers and retail shelf price tags with scannable barcodes.
          </p>
        </div>

        <div className="flex items-center space-x-2">
          <button
            type="button"
            disabled={expandedPrintList.length === 0}
            onClick={() => window.print()}
            className="inline-flex items-center space-x-1.5 px-4 py-2 bg-stone-900 hover:bg-stone-800 disabled:opacity-50 text-white rounded-lg text-xs font-bold shadow-xs transition-colors"
          >
            <Printer className="w-4 h-4" />
            <span>Print {expandedPrintList.length} Label Tags</span>
          </button>
        </div>
      </div>

      {loadError && (
        <div
          role="alert"
          className="p-3 rounded-lg text-xs flex items-center justify-between gap-3 bg-red-50 text-red-800 border border-red-200"
        >
          <span>
            <strong>Could not load data:</strong> {loadError} The list below may be empty or out of
            date — this does not mean there are no products.
          </span>
          <button
            type="button"
            onClick={fetchCatalog}
            disabled={isLoading}
            className="inline-flex items-center space-x-1 px-3 py-1.5 bg-red-700 hover:bg-red-800 disabled:opacity-50 text-white rounded-lg font-bold shrink-0"
          >
            <RefreshCw className={`w-3.5 h-3.5 ${isLoading ? 'animate-spin' : ''}`} />
            <span>Retry</span>
          </button>
        </div>
      )}

      <div className="grid grid-cols-1 lg:grid-cols-3 gap-6 print:block">
        {/* Left Column: Product Selector & Queue (1 Col) */}
        <div className="space-y-4 print:hidden">
          {/* Tag Configuration */}
          <div className="bg-white p-4 rounded-xl border border-stone-200 shadow-xs space-y-3">
            <h3 className="text-xs font-bold text-stone-700 uppercase tracking-wider flex items-center space-x-2">
              <Settings className="w-4 h-4 text-stone-500" />
              <span>Label Format & Sizing</span>
            </h3>

            <div className="grid grid-cols-3 gap-1.5 text-xs font-bold">
              <button
                type="button"
                onClick={() => setLabelType('shelf')}
                className={`py-2 px-2 text-center rounded-lg border transition-colors ${
                  labelType === 'shelf'
                    ? 'bg-amber-700 text-white border-amber-600'
                    : 'bg-stone-50 text-stone-700 border-stone-200 hover:bg-stone-100'
                }`}
              >
                Shelf Edge
                <span className="block text-[11px] font-normal opacity-80">60x35 mm</span>
              </button>

              <button
                type="button"
                onClick={() => setLabelType('compact')}
                className={`py-2 px-2 text-center rounded-lg border transition-colors ${
                  labelType === 'compact'
                    ? 'bg-amber-700 text-white border-amber-600'
                    : 'bg-stone-50 text-stone-700 border-stone-200 hover:bg-stone-100'
                }`}
              >
                Item Sticker
                <span className="block text-[11px] font-normal opacity-80">38x25 mm</span>
              </button>

              <button
                type="button"
                onClick={() => setLabelType('sheet')}
                className={`py-2 px-2 text-center rounded-lg border transition-colors ${
                  labelType === 'sheet'
                    ? 'bg-amber-700 text-white border-amber-600'
                    : 'bg-stone-50 text-stone-700 border-stone-200 hover:bg-stone-100'
                }`}
              >
                A4 Sheet
                <span className="block text-[11px] font-normal opacity-80">63.5x33.9 mm · 24/sheet</span>
              </button>
            </div>

            {/* Label Options */}
            <div className="pt-2 border-t border-stone-200 space-y-1.5 text-xs">
              <label className="flex items-center space-x-2 text-stone-700 cursor-pointer">
                <input
                  type="checkbox"
                  checked={showStoreName}
                  onChange={(e) => setShowStoreName(e.target.checked)}
                  className="rounded text-amber-600"
                />
                <span>Show Store Header Name</span>
              </label>

              <label className="flex items-center space-x-2 text-stone-700 cursor-pointer">
                <input
                  type="checkbox"
                  checked={showBrand}
                  onChange={(e) => setShowBrand(e.target.checked)}
                  className="rounded text-amber-600"
                />
                <span>Show Manufacturer Brand</span>
              </label>

              <label className="flex items-center space-x-2 text-stone-700 cursor-pointer">
                <input
                  type="checkbox"
                  checked={showSku}
                  onChange={(e) => setShowSku(e.target.checked)}
                  className="rounded text-amber-600"
                />
                <span>Show SKU Code</span>
              </label>
            </div>
          </div>

          {/* Product Catalog Browser */}
          <div className="bg-white p-4 rounded-xl border border-stone-200 shadow-xs space-y-3">
            <div className="flex justify-between items-center">
              <h3 className="text-xs font-bold text-stone-700 uppercase tracking-wider">
                Select Products to Tag
              </h3>
              <button
                type="button"
                onClick={handleAddAllFiltered}
                className="text-[11px] font-bold text-amber-700 hover:underline"
              >
                + Add Loaded ({products.length})
              </button>
            </div>

            <div className="space-y-2">
              <input
                type="text"
                aria-label="Search products by name, SKU or barcode"
                placeholder="Search by name, SKU or barcode..."
                value={search}
                onChange={(e) => setSearch(e.target.value)}
                className="w-full px-3 py-1.5 bg-stone-50 border border-stone-300 rounded-lg text-xs"
              />

              <select
                aria-label="Filter products by category"
                value={selectedCategory}
                onChange={(e) => setSelectedCategory(e.target.value)}
                className="w-full px-3 py-1.5 bg-stone-50 border border-stone-300 rounded-lg text-xs font-semibold"
              >
                <option value="all">All Categories</option>
                {categories.map((c) => (
                  <option key={c.id} value={c.id}>
                    {c.name}
                  </option>
                ))}
              </select>
            </div>

            {totalCount !== null && (
              <p className="text-[11px] text-stone-500">
                Showing {products.length} of {totalCount} matching products
                {totalCount > products.length
                  ? ' — Load More below, or search by name/SKU/barcode. "+ Add Loaded" queues only the loaded rows.'
                  : '.'}
              </p>
            )}
            {/* Product list */}
            <div className="max-h-60 overflow-y-auto divide-y divide-stone-100 border border-stone-200 rounded-lg">
              {isLoading ? (
                <div className="p-4 text-center text-xs text-stone-400">Loading products…</div>
              ) : filteredProducts.length === 0 ? (
                <div className="p-4 text-center text-xs text-stone-400">
                  {loadError
                    ? 'Products failed to load — use Retry above.'
                    : products.length === 0
                    ? 'No products yet. Add products first, then print their labels here.'
                    : 'No products match your search/filter.'}
                </div>
              ) : null}
              {filteredProducts.map((prod) => (
                <div
                  key={prod.id}
                  className="p-2 hover:bg-stone-50 flex justify-between items-center text-xs"
                >
                  <div className="truncate pr-2">
                    <div className="font-bold text-stone-900 truncate">{prod.name}</div>
                    <div className="text-[11px] text-stone-500 font-mono">
                      {prod.sku} • Rs. {Number(prod.selling_price).toLocaleString()}
                    </div>
                  </div>
                  <button
                    type="button"
                    onClick={() => handleAddToQueue(prod)}
                    className="p-2 text-amber-700 hover:bg-amber-100 rounded"
                    title="Add to Print Queue"
                    aria-label={`Add ${prod.name} to print queue`}
                  >
                    <Plus className="w-4 h-4" />
                  </button>
                </div>
              ))}
            </div>
            {totalCount !== null && products.length < totalCount && (
              <button
                type="button"
                onClick={() => fetchProducts(true)}
                disabled={isLoadingMore}
                className="w-full py-2 bg-white border border-stone-200 rounded-lg text-xs font-bold text-amber-800 hover:bg-amber-50 disabled:opacity-50"
              >
                {isLoadingMore ? 'Loading...' : `Load More Products (showing ${products.length} of ${totalCount})`}
              </button>
            )}
          </div>

          {/* Queue List */}
          <div className="bg-white p-4 rounded-xl border border-stone-200 shadow-xs space-y-3">
            <div className="flex justify-between items-center">
              <h3 className="text-xs font-bold text-stone-700 uppercase tracking-wider">
                Print Queue ({printQueue.length} Products, {expandedPrintList.length} Labels)
              </h3>
              {printQueue.length > 0 && (
                <button
                  type="button"
                  onClick={handleClearQueue}
                  className="text-[11px] text-rose-600 hover:underline"
                >
                  Clear All
                </button>
              )}
            </div>

            <div className="space-y-1.5 max-h-48 overflow-y-auto">
              {printQueue.length === 0 ? (
                <div className="py-6 px-3 text-center text-stone-500 text-xs space-y-1">
                  <p className="font-bold text-stone-700">Print queue is empty</p>
                  <p>
                    Search the catalog above and tap + on each product you want a label
                    for, or use "+ Add Loaded" to queue the loaded list. Then
                    set how many copies of each label to print.
                  </p>
                </div>
              ) : (
                printQueue.map((item) => (
                  <div
                    key={item.product.id}
                    className="p-2 bg-stone-50 rounded-lg flex justify-between items-center text-xs"
                  >
                    <div className="truncate pr-2">
                      <span className="font-bold text-stone-900 block truncate">
                        {item.product.name}
                      </span>
                      <span className="text-[11px] text-stone-500 font-mono">
                        {item.product.sku}
                      </span>
                    </div>

                    <div className="flex items-center space-x-1 shrink-0">
                      <button
                        type="button"
                        onClick={() => handleUpdateCount(item.product.id, -1)}
                        className="min-w-9 min-h-9 px-2 border border-stone-300 rounded bg-white text-stone-700 font-bold"
                        aria-label={`Print one fewer label for ${item.product.name}`}
                      >
                        -
                      </button>
                      <span className="w-6 text-center font-bold">{item.count}</span>
                      <button
                        type="button"
                        onClick={() => handleUpdateCount(item.product.id, 1)}
                        className="min-w-9 min-h-9 px-2 border border-stone-300 rounded bg-white text-stone-700 font-bold"
                        aria-label={`Print one more label for ${item.product.name}`}
                      >
                        +
                      </button>
                      <button
                        type="button"
                        onClick={() => handleRemoveFromQueue(item.product.id)}
                        className="text-stone-400 hover:text-rose-600 p-2"
                        aria-label={`Remove ${item.product.name} from print queue`}
                        title="Remove from queue"
                      >
                        <Trash2 className="w-3.5 h-3.5" />
                      </button>
                    </div>
                  </div>
                ))
              )}
            </div>
          </div>
        </div>

        {/* Right Column: Live Printable Sheet Preview (2 Cols) */}
        <div className="lg:col-span-2 bg-stone-200/70 p-6 rounded-xl border border-stone-300 flex flex-col items-center print:bg-white print:p-0 print:border-none print:rounded-none">
          <div className="mb-4 text-xs font-bold text-stone-600 uppercase tracking-wider flex items-center space-x-2 print:hidden">
            <Tag className="w-4 h-4 text-amber-600" />
            <span>Interactive Label Sheet Preview (Print-Ready)</span>
          </div>

          {/* Printable Container */}
          <style>{`@media print { @page { size: A4; margin: 8mm; } }`}</style>
          <div
            id="barcode-print-sheet"
            data-print-area="barcode-labels"
            className="bg-white shadow-xl p-6 rounded border border-stone-300 w-full min-h-[600px] overflow-y-auto print:shadow-none print:p-0 print:rounded-none print:border-none print:min-h-0 print:overflow-visible flex flex-wrap content-start gap-3 print:gap-[2mm]"
          >
            {expandedPrintList.length === 0 ? (
              <div className="col-span-full py-24 px-6 text-center text-stone-500 text-sm">
                <Barcode className="w-12 h-12 mx-auto mb-2 text-stone-300" />
                <p className="font-bold text-stone-700">No labels queued yet</p>
                <p className="text-xs mt-1">
                  Add products from the catalog on the left — their barcode labels will
                  preview here exactly as they will print.
                </p>
              </div>
            ) : (
              expandedPrintList.map((prod, idx) => {
                const codeValue = prod.barcode || prod.sku;

                if (labelType === 'compact') {
                  return (
                    <div
                      key={idx}
                      style={{ width: '38mm', height: '25mm' }}
                      className="border border-stone-400 p-1.5 rounded bg-white flex flex-col justify-between text-center text-stone-900 overflow-hidden print:break-inside-avoid shrink-0"
                    >
                      {showStoreName && (
                        <div className="text-[9px] font-black uppercase tracking-wider text-stone-500 truncate">
                          {settings.store_name}
                        </div>
                      )}
                      <div className="font-black text-xs leading-tight truncate">{prod.name}</div>

                      <div className="my-0.5">
                        <LabelBarcode value={codeValue} width={110} height={22} />
                      </div>

                      <div className="flex justify-between items-center text-[10px] font-bold px-1 border-t border-stone-200 pt-0.5">
                        <span className="font-mono text-[9px] text-stone-600">{codeValue}</span>
                        <span className="font-black text-xs text-stone-900">
                          Rs. {Number(prod.selling_price).toLocaleString()}
                        </span>
                      </div>
                    </div>
                  );
                }

                // Shelf Edge 60x35mm, or A4 sheet label 63.5x33.9mm
                // (3 x 8 = 24 per A4 sheet) — exact physical sizes so
                // printed labels match the chosen format.
                return (
                  <div
                    key={idx}
                    style={
                      labelType === 'sheet'
                        ? { width: '63.5mm', height: '33.9mm' }
                        : { width: '60mm', height: '35mm' }
                    }
                    className="border-2 border-stone-800 p-2 rounded bg-white flex flex-col justify-between text-stone-900 shadow-xs overflow-hidden print:shadow-none print:break-inside-avoid shrink-0"
                  >
                    <div className="flex justify-between items-start border-b border-stone-200 pb-1">
                      <div>
                        {showStoreName && (
                          <div className="text-[9px] font-black uppercase tracking-wider text-amber-800">
                            {settings.store_name}
                          </div>
                        )}
                        <div className="font-black text-xs text-stone-900 line-clamp-1">
                          {prod.name}
                        </div>
                      </div>
                      {showBrand && prod.brand && (
                        <span className="text-[9px] font-bold uppercase bg-stone-100 px-1.5 py-0.5 rounded text-stone-700">
                          {prod.brand}
                        </span>
                      )}
                    </div>

                    <div className="flex justify-between items-center my-1">
                      <div className="text-left">
                        <span className="text-[10px] font-bold text-stone-500 uppercase block">
                          Retail Price
                        </span>
                        <div className="text-base font-black text-stone-900 tracking-tight">
                          Rs. {Number(prod.selling_price).toLocaleString()}
                        </div>
                        <span className="text-[10px] text-stone-500 font-semibold">
                          per {prod.unit}
                        </span>
                      </div>

                      <div className="text-center">
                        <LabelBarcode value={codeValue} width={115} height={26} />
                        <span className="font-mono text-[10px] font-bold tracking-widest text-stone-700 block mt-0.5">
                          {codeValue}
                        </span>
                      </div>
                    </div>

                    <div className="flex justify-between items-center text-[9px] text-stone-500 border-t border-stone-200 pt-0.5">
                      {showSku && <span>SKU: {prod.sku}</span>}
                      <span>{prod.unit}</span>
                    </div>
                  </div>
                );
              })
            )}
          </div>
        </div>
      </div>
    </div>
  );
};
