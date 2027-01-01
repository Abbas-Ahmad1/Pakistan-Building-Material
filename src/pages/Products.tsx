import React, { useState, useEffect, useRef } from 'react';
import { useAuth } from '../context/AuthContext';
import { useSettings } from '../context/SettingsContext';
import { apiRequest } from '../services/api';
import { Product, Category, Supplier } from '../types';
import { ProductFormModal } from '../components/products/ProductFormModal';
import { ProductDetailModal } from '../components/products/ProductDetailModal';
import { StockAdjustmentModal } from '../components/inventory/StockAdjustmentModal';
import { PriceHistoryModal } from '../components/products/PriceHistoryModal';
import { BulkPriceModal } from '../components/products/BulkPriceModal';
import {
  Package,
  Search,
  Plus,
  Eye,
  Edit2,
  Trash2,
  Boxes,
  RefreshCw,
  TrendingUp,
  TrendingDown,
  SlidersHorizontal,
  History,
  Globe,
  EyeOff,
} from 'lucide-react';

export const Products: React.FC = () => {
  const { user } = useAuth();
  const { formatCurrency } = useSettings();
  const isAdmin = user?.role === 'ADMIN';

  const [products, setProducts] = useState<Product[]>([]);
  const [categories, setCategories] = useState<Category[]>([]);
  const [suppliers, setSuppliers] = useState<Supplier[]>([]);
  const [brands, setBrands] = useState<string[]>([]);

  const [isLoading, setIsLoading] = useState(true);
  const [search, setSearch] = useState('');
  const [selectedCategory, setSelectedCategory] = useState<string>('all');
  const [selectedBrand, setSelectedBrand] = useState<string>('all');
  const [stockFilter, setStockFilter] = useState<string>('all');
  const [statusFilter, setStatusFilter] = useState<string>('all');

  // Modals state
  const [isFormOpen, setIsFormOpen] = useState(false);
  const [productToEdit, setProductToEdit] = useState<Product | null>(null);

  const [detailProductId, setDetailProductId] = useState<number | null>(null);
  const [isDetailOpen, setIsDetailOpen] = useState(false);

  const [adjustProduct, setAdjustProduct] = useState<Product | null>(null);
  const [isAdjustOpen, setIsAdjustOpen] = useState(false);

  const [priceHistoryProduct, setPriceHistoryProduct] = useState<Product | null>(null);
  const [isPriceHistoryOpen, setIsPriceHistoryOpen] = useState(false);

  const [isBulkPriceOpen, setIsBulkPriceOpen] = useState(false);

  const [alertMessage, setAlertMessage] = useState<{ type: 'success' | 'error'; text: string } | null>(null);
  const [totalCount, setTotalCount] = useState<number | null>(null);
  const [isLoadingMore, setIsLoadingMore] = useState(false);
  // FE-02: server-paged list (search/category/brand/stock/status all
  // filter on the server); Load More appends the next page.
  const PAGE_SIZE = 100;

  // Load auxiliary meta. The brand list now comes with the products
  // response (`brands`), so no full-catalog download is needed here.
  const fetchMetadata = async () => {
    // Suppliers are ADMIN-only on the backend (403 for cashiers) and only
    // feed the admin product/bulk-price modals, so cashiers never call it.
    const [catRes, supRes] = await Promise.all([
      apiRequest<Category[]>('/api/categories'),
      isAdmin
        ? apiRequest<Supplier[]>('/api/suppliers?limit=1000')
        : Promise.resolve({ success: false, data: undefined }),
    ]);

    if (catRes.success && catRes.data) setCategories(catRes.data);
    else setAlertMessage({ type: 'error', text: catRes.message || 'Categories could not be loaded.' });
    if (isAdmin) {
      if (supRes.success && supRes.data) {
        setSuppliers(supRes.data);
        // F-18: bounded picker load must never truncate silently.
        const supTotal = (supRes as any).total !== undefined && (supRes as any).total !== null
          ? Number((supRes as any).total) : null;
        if (supTotal !== null && supTotal > supRes.data.length) {
          setAlertMessage({
            type: 'error',
            text: `Supplier list shows the first ${supRes.data.length} of ${supTotal} suppliers — a supplier beyond that will not appear in the dropdown.`,
          });
        }
      } else setAlertMessage({ type: 'error', text: (supRes as any).message || 'Suppliers could not be loaded.' });
    }
  };

  // Load products list with current filters
  const productsSeqRef = useRef(0);
  const fetchProducts = async (append = false, keepLoaded = false) => {
    const seq = ++productsSeqRef.current;
    if (append) setIsLoadingMore(true); else setIsLoading(true);
    const params = new URLSearchParams({
      // F-19: refresh keeps Load-More rows; filter/search resets.
      limit: String(append ? PAGE_SIZE : keepLoaded ? Math.min(500, Math.max(PAGE_SIZE, products.length)) : PAGE_SIZE),
      offset: String(append ? products.length : 0),
    });
    if (search.trim()) params.set('search', search.trim());
    if (selectedCategory !== 'all') params.set('category_id', selectedCategory);
    if (selectedBrand !== 'all') params.set('brand', selectedBrand);
    if (stockFilter !== 'all') params.set('stock_status', stockFilter);
    if (statusFilter !== 'all') params.set('status', statusFilter);

    const res = await apiRequest<Product[]>(`/api/products?${params.toString()}`);
    if (seq !== productsSeqRef.current) return;
    if (res.success && res.data) {
      setTotalCount(res.total !== undefined && res.total !== null ? Number(res.total) : null);
      if (Array.isArray(res.brands)) setBrands(res.brands);
      setProducts((prev) =>
        append
          ? [...prev, ...res.data!.filter((r) => !prev.some((x) => x.id === r.id))]
          : res.data!
      );
    } else {
      // e.g. a 403: show the reason instead of a misleading empty catalog.
      setAlertMessage({
        type: 'error',
        text: append
          ? res.message || 'Could not load more products. Loaded rows are unchanged.'
          : res.message || 'Failed to load products.',
      });
    }
    if (seq === productsSeqRef.current) {
      setIsLoading(false);
      setIsLoadingMore(false);
    }
  };

  useEffect(() => {
    fetchMetadata();
  }, []);

  useEffect(() => {
    const timer = setTimeout(() => {
      fetchProducts();
    }, 200);
    return () => clearTimeout(timer);
  }, [search, selectedCategory, selectedBrand, stockFilter, statusFilter]);

  const handleStorefrontToggle = async (product: Product) => {
    const next = !(product.show_on_storefront === undefined ? true : Boolean(Number(product.show_on_storefront)));
    // S-04: this partial PUT goes through the same full update
    // endpoint, so it must carry the updated_at the row was read
    // with; a stale row gets a 409 instead of overwriting a newer
    // save. (Bulk price uses its own endpoint and needs no guard.)
    const res = await apiRequest(`/api/products/${product.id}`, {
      method: 'PUT',
      body: JSON.stringify({ show_on_storefront: next, expected_updated_at: product.updated_at }),
    });
    if (res.success) {
      // Track the new updated_at so toggling again straight away
      // does not fail as a stale edit.
      const newUpdatedAt = res.data?.updated_at as string | undefined;
      setProducts((prev) => prev.map((x) => x.id === product.id ? { ...x, show_on_storefront: next ? 1 : 0, ...(newUpdatedAt ? { updated_at: newUpdatedAt } : {}) } : x));
      setAlertMessage({ type: 'success', text: next ? `"${product.name}" is now shown on the public storefront.` : `"${product.name}" is now POS only (hidden from storefront).` });
    } else if (res.http_status === 409) {
      setAlertMessage({ type: 'error', text: res.message || `"${product.name}" was changed by someone else. The list has been refreshed; please try again.` });
      fetchProducts(false, true);
    } else {
      setAlertMessage({ type: 'error', text: res.message || 'Storefront visibility could not be changed.' });
    }
  };

  const handleDelete = async (product: Product) => {
    if (!window.confirm(`Are you sure you want to remove/discontinue "${product.name}"?`)) {
      return;
    }

    const res = await apiRequest(`/api/products/${product.id}`, { method: 'DELETE' });
    if (res.success) {
      setAlertMessage({ type: 'success', text: res.message || 'Product removed successfully.' });
      fetchProducts(false, true);
    } else {
      setAlertMessage({ type: 'error', text: res.message || 'Failed to remove product.' });
    }
  };

  return (
    <div className="flex-1 p-3 sm:p-6 lg:p-8 bg-stone-50 overflow-y-auto space-y-6">
      {/* Top Header */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
          <h1 className="text-xl font-bold text-stone-900 tracking-tight flex items-center space-x-2">
            <span>Hardware & Sanitary Products Catalog</span>
          </h1>
          <p className="text-xs text-stone-500 mt-0.5">
            Manage hardware inventory items, units of measure, wholesale & retail pricing
          </p>
        </div>

        <div className="flex items-center space-x-2.5">
          <button
            type="button"
            onClick={() => fetchProducts(false, true)}
            title="Refresh list"
            className="p-2 bg-white border border-stone-200 text-stone-600 hover:text-stone-900 rounded-lg hover:bg-stone-100 transition-colors shadow-xs"
           aria-label="Refresh list">
            <RefreshCw className={`w-4 h-4 ${isLoading ? 'animate-spin text-amber-700' : ''}`} />
          </button>

          {isAdmin && (
            <>
              <button
                type="button"
                onClick={() => setIsBulkPriceOpen(true)}
                className="flex items-center space-x-1.5 px-3 py-2 bg-stone-900 hover:bg-stone-800 text-white rounded-lg text-xs font-semibold shadow-xs transition-colors"
                title="Bulk adjust selling prices across catalog or categories"
              >
                <SlidersHorizontal className="w-4 h-4 text-amber-400" />
                <span>Bulk Price Adjust</span>
              </button>

              <button
                type="button"
                onClick={() => {
                  setProductToEdit(null);
                  setIsFormOpen(true);
                }}
                className="flex items-center space-x-1.5 px-4 py-2 bg-amber-800 hover:bg-amber-900 text-white rounded-lg text-xs font-semibold shadow-xs transition-colors"
              >
                <Plus className="w-4 h-4" />
                <span>Add New Product</span>
              </button>
            </>
          )}
        </div>
      </div>

      {alertMessage && (
        <div
          className={`p-3 rounded-lg text-xs flex items-center justify-between ${
            alertMessage.type === 'success'
              ? 'bg-emerald-50 text-emerald-800 border border-emerald-200'
              : 'bg-red-50 text-red-800 border border-red-200'
          }`}
        >
          <span>{alertMessage.text}</span>
          <button
            type="button"
            onClick={() => setAlertMessage(null)}
            className="text-stone-400 hover:text-stone-600 ml-2"
          >
            &times;
          </button>
        </div>
      )}

      {/* Filter and Search Bar */}
      <div className="bg-white p-4 rounded-xl border border-stone-200 shadow-xs space-y-3">
        <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-6 gap-3">
          {/* Search Box */}
          <div className="lg:col-span-2 relative">
            <Search className="w-4 h-4 text-stone-400 absolute left-3 top-2.5" />
            <input
              type="text"
              value={search}
              onChange={(e) => setSearch(e.target.value)}
              placeholder="Search by SKU, Barcode, Product Name, Brand..."
              aria-label="Search by SKU, Barcode, Product Name, Brand"
              className="w-full pl-9 pr-3 py-2 border border-stone-300 rounded-lg text-xs focus:ring-2 focus:ring-amber-600 focus:outline-none"
            />
          </div>

          {/* Category Filter */}
          <div>
            <select aria-label="Filter by category"
              value={selectedCategory}
              onChange={(e) => setSelectedCategory(e.target.value)}
              className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs focus:ring-2 focus:ring-amber-600 focus:outline-none bg-white"
            >
              <option value="all">All Categories</option>
              {categories.map((c) => (
                <option key={c.id} value={c.id}>
                  {c.name}
                </option>
              ))}
            </select>
          </div>

          {/* Brand Filter */}
          <div>
            <select aria-label="Filter by brand"
              value={selectedBrand}
              onChange={(e) => setSelectedBrand(e.target.value)}
              className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs focus:ring-2 focus:ring-amber-600 focus:outline-none bg-white"
            >
              <option value="all">All Brands</option>
              {brands.map((b) => (
                <option key={b} value={b}>
                  {b}
                </option>
              ))}
            </select>
          </div>

          {/* Stock Status Filter */}
          <div>
            <select aria-label="Filter by stock status"
              value={stockFilter}
              onChange={(e) => setStockFilter(e.target.value)}
              className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs focus:ring-2 focus:ring-amber-600 focus:outline-none bg-white"
            >
              <option value="all">Stock: All</option>
              <option value="in_stock">In Stock (&gt; Min)</option>
              <option value="low_stock">Low Stock Alert (&le; Min)</option>
              <option value="out_of_stock">Out of Stock (0)</option>
            </select>
          </div>

          {/* Product Status Filter (backend: active/inactive/discontinued;
              'all' still excludes discontinued) */}
          <div>
            <select aria-label="Filter by product status"
              value={statusFilter}
              onChange={(e) => setStatusFilter(e.target.value)}
              className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs focus:ring-2 focus:ring-amber-600 focus:outline-none bg-white"
            >
              <option value="all">Status: Active + Inactive</option>
              <option value="active">Active only</option>
              <option value="inactive">Inactive only</option>
              <option value="discontinued">Discontinued</option>
            </select>
          </div>
        </div>

        {/* Quick summary strip */}
        <div className="flex items-center justify-between text-[11px] text-stone-500 pt-2 border-t border-stone-100">
          <span>
            Showing <strong className="text-stone-800">{products.length}</strong>
            {totalCount !== null ? (
              <> of <strong className="text-stone-800">{totalCount}</strong> matching products</>
            ) : (
              <> loaded products</>
            )}
            {totalCount !== null && totalCount > products.length
              ? ' — use Load More below, or refine search/filter'
              : ''}
          </span>
          <div className="flex items-center space-x-3">
            <span className="flex items-center space-x-1">
              <span className="w-2 h-2 rounded-full bg-emerald-500" />
              <span>In Stock</span>
            </span>
            <span className="flex items-center space-x-1">
              <span className="w-2 h-2 rounded-full bg-amber-700" />
              <span>Low Stock</span>
            </span>
            <span className="flex items-center space-x-1">
              <span className="w-2 h-2 rounded-full bg-red-500" />
              <span>Out of Stock</span>
            </span>
          </div>
        </div>
      </div>

      {/* Products Table */}
      <div className="bg-white rounded-xl border border-stone-200 overflow-hidden shadow-xs">
        {products.length === 0 && !isLoading ? (
          <div className="py-16 text-center">
            <Package className="w-10 h-10 text-stone-300 mx-auto mb-2" />
            <p className="text-sm font-semibold text-stone-700">No products found</p>
            <p className="text-xs text-stone-400 mt-0.5">Try clearing your filters or adding a new product.</p>
          </div>
        ) : (
          <div className="overflow-x-auto">
            <table className="w-full min-w-[920px] text-left text-xs border-collapse">
              <thead>
                <tr className="border-b border-stone-200 text-stone-500 uppercase tracking-wider text-[11px] bg-stone-50/50">
                  <th className="py-3 px-4 font-semibold">SKU & Product</th>
                  <th className="py-3 px-4 font-semibold">Category & Brand</th>
                  <th className="py-3 px-4 font-semibold">Unit</th>
                  <th className="py-3 px-4 font-semibold">Current Stock</th>
                  <th className="py-3 px-4 font-semibold text-right">Retail Price</th>
                  {isAdmin && <th className="py-3 px-4 font-semibold text-right">Wholesale</th>}
                  {isAdmin && <th className="py-3 px-4 font-semibold text-right">Purchase Cost</th>}
                  {isAdmin && <th className="py-3 px-4 font-semibold text-center">Margin</th>}
                  <th className="py-3 px-4 font-semibold text-center">Actions</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-stone-100">
                {products.map((p) => {
                  const isOutOfStock = p.current_stock <= 0;
                  const isLowStock = p.current_stock > 0 && p.current_stock <= p.minimum_stock;
                  const margin =
                    p.purchase_price > 0
                      ? (((p.selling_price - p.purchase_price) / p.purchase_price) * 100).toFixed(0)
                      : '0';

                  return (
                    <tr key={p.id} className="hover:bg-stone-50/70 transition-colors">
                      {/* SKU & Product Name */}
                      <td className="py-3 px-4">
                        <div className="flex items-start space-x-3">
                          <div className="w-9 h-9 rounded-lg bg-stone-100 border border-stone-200 overflow-hidden shrink-0 flex items-center justify-center">
                            {p.image_url ? (
                              <img
                                src={p.image_url}
                                alt={p.name}
                                loading="lazy"
                                decoding="async"
                                className="w-full h-full object-cover"
                                referrerPolicy="no-referrer"
                                onError={(e) => {
                                  (e.target as HTMLElement).style.display = 'none';
                                }}
                              />
                            ) : (
                              <Package className="w-4 h-4 text-stone-400" />
                            )}
                          </div>
                          <div className="min-w-[220px]">
                            <button
                              type="button"
                              onClick={() => {
                                setDetailProductId(p.id);
                                setIsDetailOpen(true);
                              }}
                              className="font-semibold text-stone-900 hover:text-amber-800 text-left line-clamp-1 cursor-pointer transition-colors"
                            >
                              {p.name}
                            </button>
                            <div className="flex items-center space-x-2 text-[11px] text-stone-500 font-mono mt-0.5 whitespace-nowrap">
                              <span className="font-bold text-stone-700">{p.sku}</span>
                              {p.barcode && <span>• {p.barcode}</span>}
                            </div>
                          </div>
                        </div>
                      </td>

                      {/* Category & Brand */}
                      <td className="py-3 px-4">
                        <span className="font-medium text-stone-800 block">{p.category_name}</span>
                        <span className="text-[11px] text-stone-400">{p.brand || '—'}</span>
                      </td>

                      {/* Unit */}
                      <td className="py-3 px-4">
                        <span className="px-2 py-0.5 rounded bg-stone-100 text-stone-700 font-medium text-[11px]">
                          {p.unit}
                        </span>
                      </td>

                      {/* Current Stock */}
                      <td className="py-3 px-4">
                        <div className="flex items-center space-x-2">
                          <span
                            className={`font-mono font-bold text-xs ${
                              isOutOfStock
                                ? 'text-red-700'
                                : isLowStock
                                ? 'text-amber-700'
                                : 'text-emerald-800'
                            }`}
                          >
                            {p.current_stock}
                          </span>
                          <span
                            className={`inline-block px-1.5 py-0.5 rounded text-[11px] font-bold ${
                              isOutOfStock
                                ? 'bg-red-100 text-red-800'
                                : isLowStock
                                ? 'bg-amber-100 text-amber-800'
                                : 'bg-emerald-100 text-emerald-800'
                            }`}
                          >
                            {isOutOfStock ? 'OUT' : isLowStock ? 'LOW' : 'OK'}
                          </span>
                        </div>
                        <span className="text-[11px] text-stone-400 block mt-0.5">
                          Min: {p.minimum_stock}
                        </span>
                      </td>

                      {/* Retail Price */}
                      <td className="py-3 px-4 text-right font-mono font-bold text-stone-900">
                        {formatCurrency(p.selling_price)}
                      </td>

                      {/* Wholesale Price (ADMIN only) */}
                      {isAdmin && (
                        <td className="py-3 px-4 text-right font-mono text-stone-700">
                          {formatCurrency(p.wholesale_price || p.selling_price)}
                        </td>
                      )}

                      {/* Purchase Cost (Admin) */}
                      {isAdmin && (
                        <td className="py-3 px-4 text-right">
                          <div className="font-mono text-stone-600 font-semibold text-xs">
                            {formatCurrency(p.purchase_price)}
                          </div>
                          {p.cost_change_percent !== undefined && p.cost_change_percent !== 0 && (
                            <span
                              className={`inline-flex items-center text-[11px] font-mono font-bold px-1 rounded mt-0.5 ${
                                p.cost_change_percent > 0
                                  ? 'bg-red-50 text-red-700'
                                  : 'bg-emerald-50 text-emerald-700'
                              }`}
                              title={`Previous cost: ${p.previous_cost}`}
                            >
                              {p.cost_change_percent > 0 ? (
                                <TrendingUp className="w-2.5 h-2.5 mr-0.5" />
                              ) : (
                                <TrendingDown className="w-2.5 h-2.5 mr-0.5" />
                              )}
                              {p.cost_change_percent > 0 ? '+' : ''}
                              {p.cost_change_percent}%
                            </span>
                          )}
                        </td>
                      )}

                      {/* Margin % & Strategy (Admin) */}
                      {isAdmin && (
                        <td className="py-3 px-4 text-center">
                          <span
                            className={`text-[11px] font-bold font-mono px-1.5 py-0.5 rounded ${
                              Number(margin) < 0
                                ? 'text-rose-800 bg-rose-100'
                                : 'text-emerald-700 bg-emerald-50'
                            }`}
                            title={Number(margin) < 0 ? 'Selling below purchase cost' : undefined}
                          >
                            {Number(margin) > 0 ? '+' : ''}
                            {margin}%
                          </span>
                          <span className="text-[11px] text-stone-400 uppercase font-mono block mt-0.5">
                            {p.pricing_mode === 'MARKUP'
                              ? `+${p.markup_percentage || 0}% MKP`
                              : p.pricing_mode === 'MARGIN'
                              ? `${p.margin_percentage || 0}% MGN`
                              : 'FIXED'}
                          </span>
                        </td>
                      )}

                      {/* Actions */}
                      <td className="py-3 px-4 text-center">
                        <div className="flex items-center justify-center space-x-1">
                          <button
                            type="button"
                            onClick={() => {
                              setDetailProductId(p.id);
                              setIsDetailOpen(true);
                            }}
                            title="View Full Details"
                            className="p-2 text-stone-500 hover:text-stone-900 hover:bg-stone-100 rounded transition-colors"
                          >
                            <Eye className="w-3.5 h-3.5" />
                          </button>

                          {isAdmin && (
                            <>
                              <button
                                type="button"
                                onClick={() => {
                                  setPriceHistoryProduct(p);
                                  setIsPriceHistoryOpen(true);
                                }}
                                title="Price & Cost History Trail"
                                className="p-2 text-amber-800 hover:text-amber-950 hover:bg-amber-100/70 rounded transition-colors"
                              >
                                <History className="w-3.5 h-3.5" />
                              </button>

                              <button
                                type="button"
                                onClick={() => {
                                  setAdjustProduct(p);
                                  setIsAdjustOpen(true);
                                }}
                                title="Adjust Stock"
                                className="p-2 text-stone-600 hover:text-stone-900 hover:bg-stone-100 rounded transition-colors"
                              >
                                <Boxes className="w-3.5 h-3.5" />
                              </button>

                              <button
                                type="button"
                                onClick={() => {
                                  setProductToEdit(p);
                                  setIsFormOpen(true);
                                }}
                                title="Edit Product"
                                className="p-2 text-stone-600 hover:text-stone-800 hover:bg-stone-50 rounded transition-colors"
                              >
                                <Edit2 className="w-3.5 h-3.5" />
                              </button>

                              <button
                                type="button"
                                onClick={() => handleStorefrontToggle(p)}
                                title={(p.show_on_storefront === undefined ? true : Boolean(Number(p.show_on_storefront))) ? 'Shown on public storefront - click to hide (POS only)' : 'POS only - click to show on public storefront'}
                                aria-label={(p.show_on_storefront === undefined ? true : Boolean(Number(p.show_on_storefront))) ? 'Hide from public storefront' : 'Show on public storefront'}
                                className={`p-2 rounded transition-colors ${(p.show_on_storefront === undefined ? true : Boolean(Number(p.show_on_storefront))) ? 'text-emerald-700 hover:bg-emerald-50' : 'text-stone-400 hover:bg-stone-100'}`}
                              >
                                {(p.show_on_storefront === undefined ? true : Boolean(Number(p.show_on_storefront))) ? <Globe className="w-3.5 h-3.5" /> : <EyeOff className="w-3.5 h-3.5" />}
                              </button>

                              <button
                                type="button"
                                onClick={() => handleDelete(p)}
                                title="Delete or Discontinue"
                                className="p-2 text-red-500 hover:text-red-700 hover:bg-red-50 rounded transition-colors"
                              >
                                <Trash2 className="w-3.5 h-3.5" />
                              </button>
                            </>
                          )}
                        </div>
                      </td>
                    </tr>
                  );
                })}
              </tbody>
            </table>
          </div>
        )}
      </div>

      {totalCount !== null && products.length < totalCount && (
        <button
          type="button"
          onClick={() => fetchProducts(true)}
          disabled={isLoadingMore}
          className="w-full py-2.5 bg-white border border-stone-200 rounded-lg text-xs font-bold text-amber-800 hover:bg-amber-50 disabled:opacity-50"
        >
          {isLoadingMore
            ? 'Loading...'
            : `Load More Products (showing ${products.length} of ${totalCount})`}
        </button>
      )}

      {/* Modals */}
      <ProductFormModal
        isOpen={isFormOpen}
        onClose={() => setIsFormOpen(false)}
        onSuccess={() => {
          fetchProducts(false, true);
          fetchMetadata();
          setAlertMessage({
            type: 'success',
            text: productToEdit ? 'Product updated successfully.' : 'Product created successfully.',
          });
        }}
        onReload={() => {
          // S-04 409 reload: refresh to the latest values; the
          // save did NOT happen, so no success message.
          fetchProducts(false, true);
          fetchMetadata();
        }}
        productToEdit={productToEdit}
        categories={categories}
        suppliers={suppliers}
      />

      <ProductDetailModal
        productId={detailProductId}
        isOpen={isDetailOpen}
        onClose={() => {
          setIsDetailOpen(false);
          setDetailProductId(null);
        }}
        onAdjustStock={(p) => {
          setAdjustProduct(p);
          setIsAdjustOpen(true);
        }}
        onEditProduct={(p) => {
          setProductToEdit(p);
          setIsFormOpen(true);
        }}
      />

      <StockAdjustmentModal
        isOpen={isAdjustOpen}
        onClose={() => {
          setIsAdjustOpen(false);
          setAdjustProduct(null);
        }}
        onSuccess={() => {
          fetchProducts(false, true);
          setAlertMessage({ type: 'success', text: 'Stock level updated in database ledger.' });
        }}
        product={adjustProduct}
        allProducts={products}
      />

      <PriceHistoryModal
        productId={priceHistoryProduct?.id || null}
        productName={priceHistoryProduct?.name}
        productSku={priceHistoryProduct?.sku}
        isOpen={isPriceHistoryOpen}
        onClose={() => {
          setIsPriceHistoryOpen(false);
          setPriceHistoryProduct(null);
        }}
      />

      <BulkPriceModal
        isOpen={isBulkPriceOpen}
        onClose={() => setIsBulkPriceOpen(false)}
        onSuccess={(count) => {
          fetchProducts(false, true);
          setAlertMessage({
            type: 'success',
            text: `Successfully updated retail prices for ${count} product(s). All shifts logged to audit trail.`,
          });
        }}
        categories={categories}
        suppliers={suppliers}
      />
    </div>
  );
};
