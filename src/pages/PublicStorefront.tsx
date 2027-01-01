import React, { useState, useEffect, useMemo, useRef } from 'react';
import { idempotencyKeyFor, IdempotencyRef } from '../utils/idempotency';
import { useSettings } from '../context/SettingsContext';
import { useAuth } from '../context/AuthContext';
import { Category } from '../types';
import { apiRequest, SESSION_EXPIRED_KEY } from '../services/api';
import { normalizeWhatsAppNumber } from '../utils/format';
import {
  Store,
  Phone,
  MapPin,
  Clock,
  Search,
  ShoppingCart,
  CheckCircle,
  Truck,
  ShieldCheck,
  Tag,
  MessageCircle,
  Lock,
  ArrowRight,
  ExternalLink,
  ChevronRight,
  X,
  Plus,
  Minus,
  Trash2,
  Paintbrush,
  Wrench,
  Layers,
  Sparkles,
  Building2,
  Send,
  BrickWall,
  AlertCircle,
  RefreshCw,
  Droplets,
  Hammer,
  Bath,
  Package,
} from 'lucide-react';


// Official WhatsApp glyph (white speech bubble with phone handset, tail
// bottom-left) as inline SVG, so the button logo matches WhatsApp exactly.
const WhatsAppIcon: React.FC<{ className?: string }> = ({ className }) => (
  <svg viewBox="0 0 24 24" fill="currentColor" className={className} aria-hidden="true">
    <path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 2.8 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.107 1.871-.154.571-.255 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347m-5.421 7.403h-.004a9.87 9.87 0 01-5.031-1.378l-.361-.214-3.741.982.998-3.648-.235-.374a9.86 9.86 0 01-1.51-5.26c.001-5.45 4.436-9.884 9.888-9.884 2.64 0 5.122 1.04 6.988 2.898a9.825 9.825 0 012.893 6.994c-.003 5.45-4.437 9.884-9.885 9.884m8.413-18.297A11.815 11.815 0 0012.05 0C5.495 0 .16 5.335.157 11.892c0 2.096.547 4.142 1.588 5.945L.057 24l6.305-1.654a11.819 11.819 0 015.683 1.448h.005c6.554 0 11.89-5.335 11.893-11.893a11.821 11.821 0 00-3.48-8.413Z" />
  </svg>
);

interface PublicStorefrontProps {
  onOpenLogin: () => void;
  onGoToDashboard?: () => void;
}

// Public catalog payload: picture + name only. The server deliberately
// does not send selling_price/current_stock to logged-out visitors, so
// this page must not depend on them; availability is the in_stock flag.
interface PublicProduct {
  id: number;
  name: string;
  brand?: string | null;
  sku?: string | null;
  unit?: string | null;
  category_id?: number | null;
  category_name?: string | null;
  image_url?: string | null;
  in_stock?: boolean | number;
}

interface CartItem {
  product: PublicProduct;
  quantity: number;
}


// Category visual used when a product has no photo yet. Elegant local
// gradient + icon panel (no external hotlinks), replaced automatically
// by product.image_url when the store adds a real photo.
const categoryVisual = (product: PublicProduct) => {
  const text = `${product.name} ${product.category_name || ''}`.toLowerCase();
  if (/cement|bajri|rait|sand|crush|aggregate/.test(text))
    return { Icon: Layers, classes: 'from-stone-700 via-stone-800 to-amber-950' };
  if (/eint|brick/.test(text))
    return { Icon: BrickWall, classes: 'from-amber-800 via-amber-900 to-stone-950' };
  if (/sariya|steel|wire|iron/.test(text))
    return { Icon: Building2, classes: 'from-stone-800 via-stone-900 to-black' };
  if (/pipe|pvc|ppr|elbow|socket|tee|fitting/.test(text))
    return { Icon: Droplets, classes: 'from-stone-700 via-amber-900 to-stone-950' };
  if (/basin|commode|urinal|sanitary|ceramic/.test(text))
    return { Icon: Bath, classes: 'from-stone-600 via-stone-800 to-amber-950' };
  if (/tap|mixer|shower|faucet/.test(text))
    return { Icon: Wrench, classes: 'from-amber-700 via-amber-900 to-stone-950' };
  if (/tank|pump|water storage/.test(text))
    return { Icon: Droplets, classes: 'from-stone-800 via-stone-900 to-amber-950' };
  if (/paint|emulsion|weathercoat|enamel|primer|roller/.test(text))
    return { Icon: Paintbrush, classes: 'from-amber-600 via-amber-800 to-stone-950' };
  if (/keel|nail|screw|hinge|lock|handle|karni|trowel|hathora|hammer|tape|wheel|hardware|tool/.test(text))
    return { Icon: Hammer, classes: 'from-stone-700 via-stone-900 to-black' };
  return { Icon: Package, classes: 'from-stone-700 via-stone-800 to-amber-950' };
};

// Local product pictures (public/images/products) matched by SKU first,
// then by name keywords, so every catalog item shows a real picture even
// before the store uploads its own photos via product.image_url.
const PRODUCT_PICTURES: Record<string, string> = {
  'CEM-LUCKY': 'cement', 'CEM-CHERAT': 'cement', 'CEM-BESTWAY': 'cement',
  'CEM-WHITE': 'white-cement',
  'AGG-BAJRI': 'bajri', 'AGG-CRUSH34': 'bajri', 'AGG-RAIT': 'sand',
  'BRK-AWWAL': 'bricks',
  'STL-SARIYA-G60': 'sariya', 'STL-BINDING-WIRE': 'binding-wire',
  'PIP-PVC-1': 'pvc-pipe', 'PIP-PVC-2': 'pvc-pipe', 'PIP-PVC-3': 'pvc-pipe', 'PIP-PVC-4': 'pvc-pipe',
  'PIP-PPR-20': 'ppr-pipe', 'PIP-PPR-25': 'ppr-pipe',
  'PIP-ELBOW-1': 'pipe-fittings', 'PIP-SOCKET-1': 'pipe-fittings', 'PIP-TEE-1': 'pipe-fittings',
  'SAN-BASIN': 'wash-basin', 'SAN-COMMODE': 'commode', 'SAN-URINAL': 'urinal',
  'BTH-TAP': 'bath-tap', 'BTH-MIXER': 'mixer', 'BTH-SHOWER': 'shower',
  'BTH-KITCHEN-TAP': 'kitchen-tap',
  'TNK-500': 'water-tank', 'TNK-300': 'water-tank', 'TNK-PUMP-1HP': 'water-pump',
  'PNT-EMULSION': 'paint-emulsion', 'PNT-WEATHERCOAT': 'paint-weathercoat',
  'PNT-ENAMEL': 'paint-enamel', 'PNT-PRIMER': 'paint-primer', 'PNT-ROLLER': 'paint-roller',
  'HW-NAILS': 'nails', 'HW-SCREWS': 'screws', 'HW-HINGE': 'hinge',
  'HW-LOCK': 'door-lock', 'HW-HANDLE': 'door-handle',
  'HW-TROWEL': 'trowel', 'HW-HAMMER': 'hammer', 'HW-TAPE': 'measuring-tape',
  'HW-WHEELBARROW': 'wheelbarrow',
};

const localProductPicture = (product: PublicProduct): string | null => {
  const bySku = product.sku ? PRODUCT_PICTURES[product.sku.toUpperCase()] : undefined;
  if (bySku) return `/images/products/${bySku}.jpg`;
  const text = product.name.toLowerCase();
  const rules: [RegExp, string][] = [
    [/white cement/, 'white-cement'],
    [/cement/, 'cement'],
    [/bajri|crush/, 'bajri'],
    [/rait|sand/, 'sand'],
    [/eint|brick/, 'bricks'],
    [/sariya|rebar|steel rod/, 'sariya'],
    [/binding wire/, 'binding-wire'],
    [/ppr/, 'ppr-pipe'],
    [/elbow|socket|tee|fitting/, 'pipe-fittings'],
    [/pvc|pipe/, 'pvc-pipe'],
    [/basin/, 'wash-basin'],
    [/commode|wc|toilet/, 'commode'],
    [/urinal/, 'urinal'],
    [/kitchen.*tap|sink tap/, 'kitchen-tap'],
    [/mixer/, 'mixer'],
    [/shower/, 'shower'],
    [/tap|faucet/, 'bath-tap'],
    [/tank/, 'water-tank'],
    [/pump/, 'water-pump'],
    [/roller/, 'paint-roller'],
    [/emulsion/, 'paint-emulsion'],
    [/weathercoat|weather coat/, 'paint-weathercoat'],
    [/enamel/, 'paint-enamel'],
    [/primer/, 'paint-primer'],
    [/paint/, 'paint'],
    [/keel|nail/, 'nails'],
    [/screw/, 'screws'],
    [/hinge/, 'hinge'],
    [/lock/, 'door-lock'],
    [/handle/, 'door-handle'],
    [/karni|trowel/, 'trowel'],
    [/hathora|hammer/, 'hammer'],
    [/tape/, 'measuring-tape'],
    [/wheel|thela|barrow/, 'wheelbarrow'],
  ];
  for (const [pattern, slug] of rules) {
    if (pattern.test(text)) return `/images/products/${slug}.jpg`;
  }
  return null;
};

const ProductPicture: React.FC<{ product: PublicProduct }> = ({ product }) => {
  // Fallback chain: uploaded photo -> local picture -> icon panel, so a
  // broken upload never leaves an empty card.
  const [failedSrcs, setFailedSrcs] = useState<string[]>([]);
  const { Icon, classes } = categoryVisual(product);
  const candidates = [product.image_url, localProductPicture(product)]
    .filter((src): src is string => Boolean(src))
    .filter((src, index, all) => all.indexOf(src) === index);
  const pictureSrc = candidates.find((src) => !failedSrcs.includes(src));
  if (pictureSrc) {
    return (
      <img
        key={pictureSrc}
        src={pictureSrc}
        alt={product.name}
        loading="lazy"
        decoding="async"
        onError={() => setFailedSrcs((prev) => [...prev, pictureSrc])}
        className="h-full w-full object-cover transition-transform duration-500 group-hover:scale-105"
      />
    );
  }
  return (
    <div className={`relative flex h-full w-full items-center justify-center bg-gradient-to-br ${classes}`}>
      <div className="absolute inset-0 opacity-15 bg-[radial-gradient(#f59e0b_1px,transparent_1px)] [background-size:14px_14px]" />
      <Icon className="relative h-20 w-20 text-amber-400/90 transition-transform duration-500 group-hover:scale-110" strokeWidth={1.1} />
      <span className="absolute bottom-3 left-0 right-0 text-center text-[11px] font-bold uppercase tracking-[0.2em] text-amber-200/70">
        {product.category_name || 'Building Materials'}
      </span>
    </div>
  );
};

// Major department cards (FE-10): preferred groupings of catalog
// categories, matched against the categories the API actually returns.
// A grouping is only shown when at least one of its categories exists,
// and any API category not covered by a grouping gets its own card — so
// renaming/adding a category in the POS can never leave a dead card or
// an unreachable category. Selecting a department filters by these
// category names/ids, never by the card id.
const DEPARTMENT_GROUPS = [
  { id: 'paints', label: 'Paints & Finishes', icon: Paintbrush, color: 'text-rose-600 bg-rose-50 border-rose-200', categories: ['Paints & Wall Finishes'] },
  { id: 'sanitary', label: 'Sanitary Ware', icon: Sparkles, color: 'text-stone-700 bg-stone-100 border-stone-300', categories: ['Sanitary Ware & Ceramics'] },
  { id: 'pipes', label: 'Pipes & Fittings', icon: Layers, color: 'text-emerald-600 bg-emerald-50 border-emerald-200', categories: ['Pipes & Fittings'] },
  { id: 'faucets', label: 'Faucets & Mixers', icon: Wrench, color: 'text-amber-600 bg-amber-50 border-amber-200', categories: ['Bath & Kitchen Fittings'] },
  { id: 'hardware', label: 'Hardware & Tools', icon: Building2, color: 'text-stone-600 bg-stone-100 border-stone-300', categories: ['Hardware & Tools'] },
  { id: 'building', label: 'Building Materials', icon: Store, color: 'text-amber-800 bg-amber-50 border-amber-300', categories: ['Cement & Aggregates', 'Water Storage & Pumps'] },
];

export const PublicStorefront: React.FC<PublicStorefrontProps> = ({
  onOpenLogin,
  onGoToDashboard,
}) => {
  const { settings } = useSettings();
  const { isAuthenticated } = useAuth();

  const [products, setProducts] = useState<PublicProduct[]>([]);
  const [categories, setCategories] = useState<Category[]>([]);
  const [isLoading, setIsLoading] = useState<boolean>(true);
  const [searchQuery, setSearchQuery] = useState<string>('');
  const [selectedCategory, setSelectedCategory] = useState<string>('all');
  const [onlyInStock, setOnlyInStock] = useState<boolean>(false);
  const [cart, setCart] = useState<CartItem[]>([]);
  const [isCartOpen, setIsCartOpen] = useState<boolean>(false);

  // Inquiry form fields
  const [customerName, setCustomerName] = useState<string>('');
  const [customerAddress, setCustomerAddress] = useState<string>('');
  const [customerPhone, setCustomerPhone] = useState<string>('');
  const [customerNotes, setCustomerNotes] = useState<string>('');
  const [isSubmittingInquiry, setIsSubmittingInquiry] = useState<boolean>(false);
  const [inquirySuccessInfo, setInquirySuccessInfo] = useState<{ quotationNumber: string; whatsappOpened: boolean } | null>(null);
  const [inquiryError, setInquiryError] = useState<string | null>(null);
  // WhatsApp link of the last inquiry attempt, shown as a manual fallback
  // only if the browser blocked the automatic WhatsApp window.
  const [inquiryWhatsAppUrl, setInquiryWhatsAppUrl] = useState<string | null>(null);
  // Safe public store identity (audit item 15): fetched without auth from
  // GET /api/settings, which returns only store_name / owner_name /
  // address / phone(s) / email / whatsapp to logged-out visitors.
  const [publicSettings, setPublicSettings] = useState<Record<string, string> | null>(null);
  // Server-side catalog paging/search: the public API supports
  // search + category_id + limit/offset and returns `total`, so items
  // beyond the first page are reachable and search covers the WHOLE
  // catalog, not just the first 100 loaded.
  const PAGE_SIZE = 60;
  const [totalCount, setTotalCount] = useState<number | null>(null);
  const [isLoadingMore, setIsLoadingMore] = useState(false);
  const [loadMoreError, setLoadMoreError] = useState<string | null>(null);
  const catalogSeqRef = useRef(0);
  const inquiryIdempotencyRef = useRef<IdempotencyRef>(null);
  // Item 22: a failed catalog request must not look like an empty shop.
  const [catalogError, setCatalogError] = useState<string | null>(null);

  // Department cards derived from the loaded API categories (FE-10).
  // While categories are still loading (or if that fetch failed, which
  // catalogError already reports) the preferred groupings are shown as
  // a placeholder so the section does not flash empty.
  const departments = useMemo(() => {
    if (categories.length === 0) return DEPARTMENT_GROUPS;
    const apiNames = new Set(categories.map((c) => c.name.toLowerCase()));
    const covered = new Set<string>();
    const groups = DEPARTMENT_GROUPS.filter((dept) =>
      dept.categories.some((name) => apiNames.has(name.toLowerCase()))
    ).map((dept) => {
      const present = dept.categories.filter((name) => apiNames.has(name.toLowerCase()));
      present.forEach((name) => covered.add(name.toLowerCase()));
      return { ...dept, categories: present };
    });
    const extras = categories
      .filter((c) => !covered.has(c.name.toLowerCase()))
      .map((c) => ({
        id: `cat-${c.id}`,
        label: c.name,
        icon: Package,
        color: 'text-stone-700 bg-stone-100 border-stone-300',
        categories: [c.name],
      }));
    return [...groups, ...extras];
  }, [categories]);

  // Audit item 20: landed here because the staff session expired —
  // go straight to the login form instead of the public page.
  useEffect(() => {
    try {
      if (sessionStorage.getItem(SESSION_EXPIRED_KEY)) {
        sessionStorage.removeItem(SESSION_EXPIRED_KEY);
        onOpenLogin();
      }
    } catch (_) {}
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  // One page of the public catalog. Every filter goes to the server
  // (M-10): search, a single category pill (category_id), a department
  // card (category_ids = the department's real category ids), and the
  // in-stock toggle (in_stock=1). The returned `total` therefore
  // reflects the active filters, and no client-side department/stock
  // filtering is applied over the loaded pages.
  const departmentCategoryIds = (category: string): string[] => {
    if (!category.startsWith('dept:')) return [];
    const dept = departments.find((d) => `dept:${d.id}` === category);
    const names = (dept?.categories || []).map((n) => n.toLowerCase());
    return categories
      .filter((c) => names.includes(c.name.toLowerCase()))
      .map((c) => c.id.toString());
  };

  const fetchProductsPage = async (
    append: boolean,
    query: string,
    category: string,
    currentCount: number,
    inStockOnly: boolean
  ): Promise<boolean> => {
    const seq = ++catalogSeqRef.current;
    if (append) setIsLoadingMore(true);
    const params = new URLSearchParams({
      limit: String(PAGE_SIZE),
      offset: String(append ? currentCount : 0),
    });
    if (query.trim()) params.set('search', query.trim());
    if (/^\d+$/.test(category)) {
      params.set('category_id', category);
    } else if (category.startsWith('dept:')) {
      const ids = departmentCategoryIds(category);
      if (ids.length > 0) params.set('category_ids', ids.join(','));
    }
    if (inStockOnly) params.set('in_stock', '1');
    try {
      const res = await apiRequest<PublicProduct[]>(`/api/products?${params.toString()}`, {
        skipAuth: true,
      });
      if (seq !== catalogSeqRef.current) return true; // superseded
      if (res.success && Array.isArray(res.data)) {
        setProducts((prev) =>
          append
            ? [...prev, ...res.data!.filter((r) => !prev.some((p) => p.id === r.id))]
            : res.data!
        );
        setTotalCount(
          res.total !== undefined && res.total !== null ? Number(res.total) : null
        );
        setLoadMoreError(null);
        return true;
      }
      if (append) {
        setLoadMoreError('More products could not be loaded. Please try again.');
      }
      return false;
    } catch (err) {
      if (seq !== catalogSeqRef.current) return true;
      if (append) setLoadMoreError('More products could not be loaded. Please try again.');
      return false;
    } finally {
      if (seq === catalogSeqRef.current) setIsLoadingMore(false);
    }
  };

  const hasMoreProducts =
    totalCount !== null ? products.length < totalCount : products.length >= PAGE_SIZE;

  // Fetch public products and categories (retryable: item 22)
  const fetchCatalog = async () => {
    setIsLoading(true);
    setCatalogError(null);
    try {
      // skipAuth: public payloads only, even if a staff token exists —
      // a stale token must not turn the public page into a 401.
      const [productsOk, catRes, settingsRes] = await Promise.all([
        fetchProductsPage(false, searchQuery, selectedCategory, 0, onlyInStock),
        apiRequest<Category[]>('/api/categories', { skipAuth: true }),
        apiRequest<Record<string, string>>('/api/settings', { skipAuth: true }),
      ]);

      if (settingsRes.success && settingsRes.data) {
        setPublicSettings(settingsRes.data);
      }

      const failures: string[] = [];
      if (!productsOk) failures.push('products could not be loaded');
      if (!settingsRes.success) failures.push('store contact details could not be loaded');
      if (catRes.success && Array.isArray(catRes.data)) {
        setCategories(catRes.data);
      } else {
        failures.push('categories could not be loaded');
      }
      if (failures.length > 0) {
        setCatalogError(
          `Sorry — ${failures.join(' and ')}. This does not mean the store has no stock; please retry, or contact the shop directly.`
        );
      }
    } catch (err) {
      console.error('Failed to load public catalog:', err);
      setCatalogError(
        'Sorry — the product catalog could not be loaded. This does not mean the store has no stock; please retry, or contact the shop directly.'
      );
    } finally {
      setIsLoading(false);
    }
  };

  useEffect(() => {
    fetchCatalog();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  // Debounced server search / category change: reset to page 1.
  // (Skips the first run — fetchCatalog already loaded page 1.)
  const searchEffectReadyRef = useRef(false);
  useEffect(() => {
    if (!searchEffectReadyRef.current) {
      searchEffectReadyRef.current = true;
      return;
    }
    const timer = setTimeout(() => {
      fetchProductsPage(false, searchQuery, selectedCategory, 0, onlyInStock);
    }, 350);
    return () => clearTimeout(timer);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [searchQuery, selectedCategory, onlyInStock]);

  // If a department was selected before the category list arrived
  // (e.g. categories failed, then Retry succeeded), its category_ids
  // could not be resolved for that fetch — refetch once they can.
  useEffect(() => {
    if (categories.length > 0 && selectedCategory.startsWith('dept:')) {
      fetchProductsPage(false, searchQuery, selectedCategory, 0, onlyInStock);
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [categories]);

  // Server-filtered catalog rows (search / category / department /
  // in-stock are all applied by the API, and `totalCount` is the
  // matching total) — render them as returned.
  const filteredProducts = products;

  // Unfiltered catalog total, for the "All Items" counts: totalCount is
  // the FILTERED total, so it is only shown as an all-items count when
  // no filter is active.
  const allItemsCountSuffix =
    selectedCategory === 'all' && !searchQuery && !onlyInStock && totalCount !== null
      ? ` (${totalCount})`
      : '';

  // Cart operations
  const addToCart = (product: PublicProduct) => {
    setCart((prev) => {
      const existing = prev.find((item) => item.product.id === product.id);
      if (existing) {
        return prev.map((item) =>
          item.product.id === product.id
            ? { ...item, quantity: item.quantity + 1 }
            : item
        );
      }
      return [...prev, { product, quantity: 1 }];
    });
    setIsCartOpen(true);
  };

  const updateQuantity = (productId: number, delta: number) => {
    setCart((prev) =>
      prev
        .map((item) => {
          if (item.product.id === productId) {
            const step = item.quantity <= 1 || item.quantity % 1 !== 0 ? 0.5 : 1;
            const newQty = Math.round((item.quantity + delta * step) * 1000) / 1000;
            return newQty > 0 ? { ...item, quantity: newQty } : null;
          }
          return item;
        })
        .filter(Boolean) as CartItem[]
    );
  };

  const setQuantity = (productId: number, qty: number) => {
    if (!Number.isFinite(qty)) return;
    const rounded = Math.round(qty * 1000) / 1000;
    setCart((prev) =>
      prev
        .map((item) =>
          item.product.id === productId
            ? rounded > 0
              ? { ...item, quantity: rounded }
              : null
            : item
        )
        .filter(Boolean) as CartItem[]
    );
  };

  const removeFromCart = (productId: number) => {
    setCart((prev) => prev.filter((item) => item.product.id !== productId));
  };

  const totalItemsCount = useMemo(() => {
    return cart.reduce((sum, item) => sum + item.quantity, 0);
  }, [cart]);

  // Effective store identity: public settings (real name/address/email/
  // phones, logged-out safe) win over the context values, which are
  // placeholders ('Store', empty) until a staff login loads them.
  const store = {
    ...settings,
    ...Object.fromEntries(
      Object.entries(publicSettings || {}).filter(
        ([, v]) => typeof v === 'string' && v.trim() !== ''
      )
    ),
  };

  // Store identity comes ONLY from public settings — no hard-coded
  // proprietor name or phone fallbacks. A stale/wrong number shown to
  // customers is worse than showing nothing until settings are filled.
  const ownerName = (store.owner_name || '').trim();
  const storeAddress = (store.address || '').trim();
  const storeEmail = (store.email || '').trim();
  const primaryPhone = (store.phone_primary || store.phone || '').trim();
  const secondaryPhoneRaw = (store.phone_secondary || '').trim();
  const secondaryPhone =
    secondaryPhoneRaw && secondaryPhoneRaw !== primaryPhone ? secondaryPhoneRaw : '';
  // Dedicated WhatsApp setting wins; otherwise the primary phone is
  // the shop's WhatsApp (the floating button uses this number).
  const whatsappPhone = String((store as any).whatsapp || '').trim() || primaryPhone;

  const cleanPhone = (num: string) => normalizeWhatsAppNumber(num);

  const waNumber1 = cleanPhone(whatsappPhone);
  const waNumber2 = cleanPhone(secondaryPhone);
  const hasWhatsApp = waNumber1 !== '';
  const ownerInitials = ownerName
    ? ownerName.split(/\s+/).slice(0, 2).map((w) => w[0]).join('').toUpperCase()
    : '';
  const waGreetingName = ownerName ? ` ${ownerName} Sahib` : '';

  // FE-10/SEO: once the real store identity loads from settings, point
  // the page title and share-preview meta at it instead of the static
  // index.html copy. (Crawlers that do not run JavaScript still see the
  // static tags — those are updated at deployment when the domain and
  // final identity are confirmed; og:image stays relative until then,
  // see the note in index.html / OPS-13.)
  const seoStoreName = String((store as any).store_name || '').trim();
  useEffect(() => {
    if (!seoStoreName || seoStoreName === 'Store') return;
    const title = ownerName ? `${seoStoreName} - ${ownerName}` : seoStoreName;
    const description =
      `Official website and catalog for ${seoStoreName}` +
      (ownerName ? ` owned by ${ownerName}` : '') +
      (storeAddress ? ` at ${storeAddress}` : '') +
      '. Quality paints, bathroom sanitary, pipes, hardware & building materials.';
    document.title = title;
    const setMeta = (selector: string, value: string) => {
      document.querySelector(selector)?.setAttribute('content', value);
    };
    setMeta('meta[name="description"]', description);
    setMeta('meta[property="og:title"]', title);
    setMeta('meta[property="og:description"]', description);
    setMeta('meta[name="twitter:title"]', title);
    setMeta('meta[name="twitter:description"]', description);
  }, [seoStoreName, ownerName, storeAddress]);

  // Generate WhatsApp inquiry link and save quotation to backend
  const sendWhatsAppInquiry = async () => {
    if (cart.length === 0 || isSubmittingInquiry) return;
    // Name + a valid mobile are required so the shop can reply; a
    // placeholder phone would make the saved inquiry unreachable.
    const phoneDigits = customerPhone.replace(/\D+/g, '');
    const canonicalPhone = phoneDigits.startsWith('0092')
      ? '0' + phoneDigits.slice(4)
      : phoneDigits.startsWith('92') && phoneDigits.length === 12
      ? '0' + phoneDigits.slice(2)
      : phoneDigits.length === 10 && phoneDigits.startsWith('3')
      ? '0' + phoneDigits
      : phoneDigits;
    if (!customerName.trim()) {
      setInquiryError('Please enter your name so the shop knows who to reply to.');
      return;
    }
    if (!/^03\d{9}$/.test(canonicalPhone)) {
      setInquiryError('Please enter a valid mobile / WhatsApp number, e.g. 0300 1234567.');
      return;
    }
    if (cart.some((item) => !(item.quantity > 0))) {
      setInquiryError('Every item needs a quantity greater than 0.');
      return;
    }
    setIsSubmittingInquiry(true);
    setInquiryError(null);
    setInquirySuccessInfo(null);
    setInquiryWhatsAppUrl(null);
    // Open the WhatsApp tab NOW, inside the click gesture: opening it
    // after the await below is popup-blocked by many browsers, which
    // would make any "opened in WhatsApp" message untrue (item 16).
    // No configured WhatsApp number: save-only, no tab.
    const waWindow = hasWhatsApp ? window.open('', '_blank') : null;

    let createdQuotationNumber = '';
    let savedInStoreSystem = false;
    let saveFailureMessage = '';
    try {
      // 1. Save quotation automatically to backend database
      const quotePayload = {
        customer_name: customerName.trim(),
        customer_phone: canonicalPhone,
        project_title: customerAddress.trim() ? `Delivery Site: ${customerAddress.trim()}` : 'Website Material Estimate',
        notes: customerNotes.trim() || 'Submitted via online website catalog cart.',
        // Product + quantity only: the server prices the inquiry from
        // its own catalog; the public page never sends a price.
        items: cart.map((item) => ({
          product_id: item.product.id,
          quantity: item.quantity,
        })),
      };

      // skipAuth: a public inquiry must not carry a (possibly stale)
      // staff token; the server prices and stores it as a draft inquiry.
      const res = await apiRequest<{ id: number; quotation_number: string }>('/api/quotations', {
        method: 'POST',
        skipAuth: true,
        // Same cart retried after a failure reuses the key: no
        // duplicate inquiry quotations in the staff system.
        headers: {
          'Idempotency-Key': idempotencyKeyFor(inquiryIdempotencyRef, quotePayload, 'storefront-inquiry'),
        },
        body: JSON.stringify(quotePayload),
      });
      if (res.success) inquiryIdempotencyRef.current = null;

      if (res.success) {
        savedInStoreSystem = true;
        createdQuotationNumber =
          res.data?.quotation_number || (res as any).quotation_number || '';
      } else {
        saveFailureMessage = res.message || '';
      }
    } catch (e) {
      console.warn('Could not save estimate to database directly, continuing to WhatsApp:', e);
    } finally {
      setIsSubmittingInquiry(false);
    }

    // 2. Prepare WhatsApp message
    let message = `*Assalam o Alaikum! New Order / Estimate Inquiry*\n`;
    if (createdQuotationNumber) {
      message += `*Estimate Ref:* #${createdQuotationNumber}\n`;
    }
    message += `*Store:* ${store.store_name}\n`;
    if (ownerName) message += `*Proprietor:* ${ownerName}\n`;
    if (storeAddress) message += `*Location:* ${storeAddress}\n`;
    message += `----------------------------------------\n`;

    if (customerName.trim()) {
      message += `*Customer/Contractor Name:* ${customerName.trim()}\n`;
    }
    if (customerPhone.trim()) {
      message += `*Contact:* ${customerPhone.trim()}\n`;
    }
    if (customerAddress.trim()) {
      message += `*Project Site / Delivery Address:* ${customerAddress.trim()}\n`;
    }
    if (customerNotes.trim()) {
      message += `*Special Note:* ${customerNotes.trim()}\n`;
    }

    message += `----------------------------------------\n`;
    message += `*Requested Items:*\n`;

    cart.forEach((item, index) => {
      const p = item.product;
      message += `${index + 1}. ${p.name} (${p.brand || 'Standard'})\n`;
      message += `   Qty: ${item.quantity} ${p.unit || 'pcs'}\n`;
    });

    message += `----------------------------------------\n`;
    message += `Please share the price and confirm availability and delivery schedule. Thank you!`;

    const whatsAppUrl = hasWhatsApp
      ? `https://wa.me/${waNumber1}?text=${encodeURIComponent(message)}`
      : '';
    let whatsAppOpened = false;
    if (hasWhatsApp && waWindow && !waWindow.closed) {
      waWindow.location.href = whatsAppUrl;
      whatsAppOpened = true;
    } else if (hasWhatsApp) {
      whatsAppOpened = !!window.open(whatsAppUrl, '_blank');
    }
    if (hasWhatsApp && !whatsAppOpened) {
      // Browser blocked the window: give a tappable link instead of
      // claiming WhatsApp opened.
      setInquiryWhatsAppUrl(whatsAppUrl);
    }

    // Truthful result messaging (audit item 16): "saved" only when the
    // server confirmed the save; otherwise an amber not-saved notice
    // with the WhatsApp fallback stated plainly.
    if (savedInStoreSystem) {
      setInquirySuccessInfo({ quotationNumber: createdQuotationNumber, whatsappOpened: whatsAppOpened });
    } else {
      setInquiryError(
        (saveFailureMessage ? `${saveFailureMessage} ` : '') +
          'Your inquiry could NOT be saved in the store system.' +
          (whatsAppOpened
            ? ' It has been opened in WhatsApp instead — please press Send there so the shop receives it.'
            : hasWhatsApp
            ? ' Please use the WhatsApp link below to send it to the shop.'
            : ' Please try again, or contact the shop directly.')
      );
    }
  };

  const sendSingleItemInquiry = (product: PublicProduct) => {
    if (!hasWhatsApp) return;
    const text = `Assalam o Alaikum${waGreetingName}! I am interested in: *${product.name}*${product.brand ? ` (${product.brand})` : ''}. Please share price and availability.`;
    window.open(`https://wa.me/${waNumber1}?text=${encodeURIComponent(text)}`, '_blank');
  };

  return (
    <div className="min-h-screen bg-stone-50 text-stone-900 font-sans flex flex-col selection:bg-amber-100 selection:text-amber-900">
      {/* 1. TOP ANNOUNCEMENT BAR */}
      <div className="bg-stone-900 text-stone-200 text-xs py-2 px-4 border-b border-stone-800">
        <div className="max-w-7xl mx-auto flex flex-col sm:flex-row justify-between items-center gap-2">
          <div className="flex items-center space-x-2 text-stone-300">
            <span className="font-semibold text-amber-400">🇵🇰 {store.store_name}</span>
            {ownerName && (
              <>
                <span className="text-stone-600 hidden md:inline">•</span>
                <span className="hidden md:inline text-stone-400">
                  Proprietor: <strong className="text-stone-200">{ownerName}</strong>
                </span>
              </>
            )}
            <span className="text-stone-600 hidden lg:inline">•</span>
            <span className="hidden lg:inline text-stone-400">Wholesale & Retail Authorized Dealer</span>
          </div>

          <div className="flex items-center space-x-3">
            {(primaryPhone || secondaryPhone) && (
              <div className="flex items-center space-x-2 text-stone-300">
                {primaryPhone && (
                  <a
                    href={`tel:${primaryPhone.replace(/\s+/g, '')}`}
                    className="flex items-center space-x-1 hover:text-amber-400 transition-colors font-semibold"
                    title="Call Primary Phone"
                  >
                    <Phone className="w-3.5 h-3.5 text-amber-500" />
                    <span>{primaryPhone}</span>
                  </a>
                )}
                {primaryPhone && secondaryPhone && <span className="text-stone-600">/</span>}
                {secondaryPhone && (
                  <a
                    href={`tel:${secondaryPhone.replace(/\s+/g, '')}`}
                    className="hover:text-amber-400 transition-colors text-stone-300 font-medium"
                    title="Call Secondary Phone"
                  >
                    <span>{secondaryPhone}</span>
                  </a>
                )}
              </div>
            )}

            <div className="h-3 w-px bg-stone-700 hidden sm:block" />

            {/* Staff / POS Login Button */}
            {isAuthenticated ? (
              <button
                type="button"
                onClick={onGoToDashboard}
                className="flex items-center space-x-1.5 px-3 py-1 bg-amber-700 hover:bg-amber-800 text-white rounded font-medium transition-colors shadow-xs"
              >
                <span>POS & Store Management</span>
                <ArrowRight className="w-3.5 h-3.5" />
              </button>
            ) : (
              <button
                type="button"
                onClick={onOpenLogin}
                className="flex items-center space-x-1 text-stone-300 hover:text-amber-400 transition-colors"
              >
                <Lock className="w-3.5 h-3.5 text-amber-400" />
                <span>Staff & Owner Login</span>
              </button>
            )}
          </div>
        </div>
      </div>

      {/* 2. MAIN STORE HEADER */}
      <header className="bg-white border-b border-stone-200 sticky top-0 z-30 shadow-xs">
        <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-3.5">
          <div className="flex items-center justify-between gap-4">
            {/* Store Brand / Logo */}
            <div className="flex items-center space-x-3">
              <div className="w-11 h-11 rounded-xl bg-gradient-to-br from-amber-700 to-amber-900 text-white flex items-center justify-center shadow-md border border-amber-600 shrink-0">
                <Store className="w-6 h-6 text-amber-100" />
              </div>
              <div>
                <h1 className="text-lg sm:text-xl font-black text-stone-900 tracking-tight leading-tight uppercase">
                  {store.store_name}
                </h1>
                <p className="text-xs text-stone-600 font-medium hidden sm:block">
                  {ownerName && (
                    <>
                      Proprietor: <span className="text-amber-900 font-bold">{ownerName}</span> •{' '}
                    </>
                  )}
                  Hardware, Sanitary, Pipes & Paints
                </p>
              </div>
            </div>

            {/* Search Bar */}
            <div className="flex-1 max-w-md hidden md:block">
              <div className="relative">
                <Search className="w-4 h-4 absolute left-3 top-1/2 -translate-y-1/2 text-stone-400" />
                <input
                  type="text"
                  placeholder="Search Berger paint, Sonex mixer, PPRC pipe, cement..."
                  aria-label="Search Berger paint, Sonex mixer, PPRC pipe, cement"
                  value={searchQuery}
                  onChange={(e) => setSearchQuery(e.target.value)}
                  className="w-full pl-9 pr-4 py-2 border border-stone-300 rounded-lg text-xs bg-stone-50 focus:bg-white focus:ring-2 focus:ring-amber-600 focus:outline-none transition-all"
                />
                {searchQuery && (
                  <button
                    type="button"
                    onClick={() => setSearchQuery('')}
                    className="absolute right-1 top-1/2 -translate-y-1/2 text-stone-500 hover:text-stone-700 text-xs font-semibold p-2"
                    aria-label="Clear search"
                  >
                    Clear
                  </button>
                )}
              </div>
            </div>

            {/* Action Buttons (Cart / WhatsApp) */}
            <div className="flex items-center space-x-3">
              {hasWhatsApp && (
              <a
                href={`https://wa.me/${waNumber1}?text=${encodeURIComponent(`Assalam o Alaikum${waGreetingName}! I want to inquire about building materials, sanitary and paint prices.`)}`}
                target="_blank"
                rel="noopener noreferrer"
                className="flex items-center space-x-2 pl-1.5 pr-3 py-1.5 bg-white hover:bg-emerald-50 border border-stone-300 hover:border-emerald-600 text-stone-900 rounded-full text-xs font-bold transition-colors shadow-xs focus:outline-none focus:ring-2 focus:ring-emerald-600/30"
                aria-label="Order on WhatsApp"
                title="Order on WhatsApp"
              >
                <span className="w-6 h-6 rounded-full bg-emerald-600 flex items-center justify-center shrink-0">
                  <WhatsAppIcon className="w-3.5 h-3.5 text-white" />
                </span>
                <span className="hidden sm:inline">WhatsApp Order</span>
              </a>
              )}

              {/* Estimate / Inquiry Basket Button */}
              <button
                type="button"
                onClick={() => setIsCartOpen(true)}
                className="relative flex items-center space-x-2 px-3.5 py-2 bg-amber-800 hover:bg-amber-900 text-white rounded-lg text-xs font-bold transition-all shadow-xs"
              >
                <ShoppingCart className="w-4 h-4" />
                <span className="hidden sm:inline">Inquiry List</span>
                {totalItemsCount > 0 && (
                  <span className="bg-amber-400 text-stone-900 text-[11px] font-black w-5 h-5 rounded-full flex items-center justify-center -ml-1">
                    {totalItemsCount}
                  </span>
                )}
              </button>
            </div>
          </div>

          {/* Mobile Search Bar */}
          <div className="mt-3 md:hidden">
            <div className="relative">
              <Search className="w-4 h-4 absolute left-3 top-1/2 -translate-y-1/2 text-stone-400" />
              <input
                type="text"
                placeholder="Search paints, sanitary, valves, pipes..."
                aria-label="Search paints, sanitary, valves, pipes"
                value={searchQuery}
                onChange={(e) => setSearchQuery(e.target.value)}
                className="w-full pl-9 pr-4 py-2 border border-stone-300 rounded-lg text-xs bg-stone-50 focus:bg-white focus:ring-2 focus:ring-amber-600 focus:outline-none"
              />
            </div>
          </div>
        </div>
      </header>

      {/* 3. HERO SECTION */}
      <section className="relative bg-gradient-to-br from-stone-900 via-stone-800 to-amber-950 text-white py-12 px-4 sm:px-6 lg:px-8 overflow-hidden">
        <div className="absolute inset-0 opacity-10 bg-[radial-gradient(#f59e0b_1px,transparent_1px)] [background-size:16px_16px]" />
        
        <div className="max-w-7xl mx-auto relative z-10">
          <div className="grid grid-cols-1 lg:grid-cols-12 gap-8 items-center">
            <div className="lg:col-span-8 space-y-4">
              <div className="inline-flex items-center space-x-2 px-3 py-1 rounded-full bg-amber-500/20 border border-amber-500/30 text-amber-300 text-xs font-semibold">
                <Sparkles className="w-3.5 h-3.5" />
                <span>Wholesale & Retail Construction Depot{ownerName ? ` • ${ownerName}` : ''}</span>
              </div>

              <h2 className="text-3xl sm:text-4xl lg:text-5xl font-black tracking-tight leading-tight text-white">
                Everything for Your Building, Sanitary & Paint Needs
              </h2>

              <p className="text-sm sm:text-base text-stone-300 max-w-2xl leading-relaxed">
                Authorized dealer of high-grade construction materials, Berger & Brighto paints, Master & Sonex sanitary fittings, PPRC/PVC water pipelines, and hardware tools. Direct supply for home owners, builders & commercial contractors.
              </p>

              {/* Value Badges */}
              <div className="grid grid-cols-2 sm:grid-cols-3 gap-3 pt-2">
                <div className="flex items-center space-x-2 text-xs text-stone-200 bg-white/5 backdrop-blur-xs p-2.5 rounded-lg border border-white/10">
                  <ShieldCheck className="w-4 h-4 text-amber-400 shrink-0" />
                  <span>Building Materials & Sanitary</span>
                </div>
                <div className="flex items-center space-x-2 text-xs text-stone-200 bg-white/5 backdrop-blur-xs p-2.5 rounded-lg border border-white/10">
                  <Tag className="w-4 h-4 text-emerald-400 shrink-0" />
                  <span>Ask for Contractor Rates</span>
                </div>
                <div className="flex items-center space-x-2 text-xs text-stone-200 bg-white/5 backdrop-blur-xs p-2.5 rounded-lg border border-white/10 col-span-2 sm:col-span-1">
                  <Truck className="w-4 h-4 text-amber-400 shrink-0" />
                  <span>Site Loading on Request</span>
                </div>
              </div>

              {/* Action Buttons */}
              <div className="pt-3 flex flex-wrap gap-3">
                <button
                  type="button"
                  onClick={() =>
                    document.getElementById('catalog')?.scrollIntoView({ behavior: 'smooth' })
                  }
                  className="px-5 py-2.5 bg-amber-700 hover:bg-amber-800 text-white rounded-lg text-xs font-bold tracking-wide transition-all shadow-md flex items-center space-x-2"
                >
                  <span>Explore Product Catalog</span>
                  <ChevronRight className="w-4 h-4" />
                </button>

                {hasWhatsApp && (
                <a
                  href={`https://wa.me/${waNumber1}?text=${encodeURIComponent(`Assalam o Alaikum${waGreetingName}! We have a construction project and need a bulk quotation for cement, sanitary and paints.`)}`}
                  target="_blank"
                  rel="noopener noreferrer"
                  className="px-5 py-2.5 bg-emerald-600 hover:bg-emerald-500 text-white rounded-lg text-xs font-bold tracking-wide transition-all shadow-md flex items-center space-x-2"
                >
                  <MessageCircle className="w-4 h-4" />
                  <span>Request WhatsApp Estimate</span>
                </a>
                )}
              </div>
            </div>

            {/* Quick Contact & Shop Card */}
            <div className="lg:col-span-4 bg-white/10 backdrop-blur-md rounded-2xl p-6 border border-white/15 text-stone-100 shadow-xl space-y-4">
              <div className="flex items-center space-x-3 pb-3 border-b border-white/15">
                <div className="w-10 h-10 rounded-lg bg-amber-700 text-white flex items-center justify-center font-black text-base">
                  {ownerInitials || <Store className="w-5 h-5" />}
                </div>
                <div>
                  <h3 className="font-bold text-sm text-white">{ownerName || store.store_name}</h3>
                  <p className="text-xs text-amber-300 font-medium">
                    {ownerName ? 'Proprietor / Managing Partner' : 'Wholesale & Retail Dealer'}
                  </p>
                </div>
              </div>

              <div className="space-y-2.5 text-xs text-stone-300">
                {storeAddress && (
                  <div className="flex items-start space-x-2.5">
                    <MapPin className="w-4 h-4 text-amber-400 shrink-0 mt-0.5" />
                    <span className="font-semibold text-white">{storeAddress}</span>
                  </div>
                )}
                {(primaryPhone || secondaryPhone) && (
                  <div className="flex items-start space-x-2.5">
                    <Phone className="w-4 h-4 text-emerald-400 shrink-0 mt-0.5" />
                    <div className="flex flex-col space-y-0.5">
                      {primaryPhone && (
                        <div className="flex items-center space-x-1.5">
                          <a href={`tel:${primaryPhone.replace(/\s+/g, '')}`} className="font-bold text-emerald-300 hover:underline">
                            {primaryPhone}
                          </a>
                          <span className="text-[11px] bg-emerald-950/70 text-emerald-300 px-1.5 py-0.2 rounded border border-emerald-700/50">
                            {hasWhatsApp && whatsappPhone === primaryPhone ? 'Primary / WhatsApp' : 'Primary'}
                          </span>
                        </div>
                      )}
                      {secondaryPhone && (
                        <div className="flex items-center space-x-1.5 text-stone-300">
                          <a href={`tel:${secondaryPhone.replace(/\s+/g, '')}`} className="hover:underline text-stone-200 font-medium">
                            {secondaryPhone}
                          </a>
                          <span className="text-[11px] text-stone-400">Secondary</span>
                        </div>
                      )}
                    </div>
                  </div>
                )}
                <div className="flex items-center space-x-2.5">
                  <Clock className="w-4 h-4 text-amber-400 shrink-0" />
                  <span>Sat – Thu (Full Week Open): 8:00 AM – 8:30 PM • Friday OFF (Emergency Loading Available)</span>
                </div>
              </div>

              <div className="pt-2">
                <div className="bg-stone-900/60 p-3 rounded-lg border border-white/10 text-center">
                  <span className="text-[11px] text-amber-300 font-bold block mb-1">
                    Special Contractor & Plumber Khata
                  </span>
                  <p className="text-[11px] text-stone-400">
                    Kachha Bill, Project Estimates and credit facility available for verified builders.
                  </p>
                </div>
              </div>
            </div>
          </div>
        </div>
      </section>

      {/* 4. FEATURED PRODUCT CATEGORIES */}
      <section className="py-8 px-4 sm:px-6 lg:px-8 max-w-7xl mx-auto w-full">
        <div className="flex flex-col sm:flex-row justify-between items-start sm:items-end mb-6 gap-2">
          <div>
            <h2 className="text-xl sm:text-2xl font-black text-stone-900 tracking-tight">
              Major Department Categories
            </h2>
            <p className="text-xs text-stone-600 mt-1">
              Select a category to browse our products
            </p>
          </div>
          <button
            type="button"
            onClick={() => {
              setSelectedCategory('all');
              setSearchQuery('');
              setOnlyInStock(false);
            }}
            className="text-xs text-amber-800 hover:text-amber-900 font-bold"
          >
            Show All Items{allItemsCountSuffix}
          </button>
        </div>

        {/* Categories Grid */}
        <div className="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-6 gap-3">
          {departments.map((cat) => {
            const Icon = cat.icon;
            const isSelected = selectedCategory === `dept:${cat.id}`;
            return (
              <button
                key={cat.id}
                type="button"
                onClick={() => {
                  // Clicking the active department again shows all items.
                  setSelectedCategory(isSelected ? 'all' : `dept:${cat.id}`);
                  setSearchQuery('');
                  setOnlyInStock(false);
                  const catalogEl = document.getElementById('catalog');
                  if (catalogEl) catalogEl.scrollIntoView({ behavior: 'smooth' });
                }}
                className={`flex flex-col items-center justify-center p-4 rounded-xl border text-center transition-all ${
                  isSelected
                    ? 'border-amber-700 bg-amber-50 ring-2 ring-amber-600 ring-offset-1'
                    : 'border-stone-200 bg-white hover:border-stone-400 hover:shadow-xs'
                }`}
              >
                <div className={`w-10 h-10 rounded-lg flex items-center justify-center mb-2 ${cat.color}`}>
                  <Icon className="w-5 h-5" />
                </div>
                <span className="text-xs font-bold text-stone-900 leading-snug">
                  {cat.label}
                </span>
              </button>
            );
          })}
        </div>
      </section>

      {/* 5. PRODUCT CATALOG & LIVE INQUIRY */}
      <section id="catalog" className="py-8 px-4 sm:px-6 lg:px-8 max-w-7xl mx-auto w-full flex-1">
        {/* Filter Controls Bar */}
        <div className="bg-white p-4 rounded-xl border border-stone-200 shadow-xs mb-6 space-y-4">
          <div className="flex flex-col md:flex-row justify-between items-start md:items-center gap-4">
            {/* Category Pills */}
            <div className="flex items-center space-x-2 overflow-x-auto w-full pb-1 md:pb-0 scrollbar-none">
              <button
                type="button"
                onClick={() => setSelectedCategory('all')}
                className={`shrink-0 px-3 py-1.5 rounded-lg text-xs font-bold whitespace-nowrap transition-colors ${
                  selectedCategory === 'all'
                    ? 'bg-stone-900 text-white'
                    : 'bg-stone-100 text-stone-700 hover:bg-stone-200'
                }`}
              >
                All Products{allItemsCountSuffix}
              </button>
              {categories.map((c) => {
                // Pill stays highlighted when its category is part of the
                // selected department, so pills and cards stay in sync.
                const activeDept = departments.find(
                  (d) => selectedCategory === `dept:${d.id}`
                );
                const isPillActive =
                  selectedCategory === c.id.toString() ||
                  !!activeDept?.categories.some(
                    (n) => n.toLowerCase() === c.name.toLowerCase()
                  );
                return (
                <button
                  key={c.id}
                  type="button"
                  onClick={() => setSelectedCategory(c.id.toString())}
                  className={`shrink-0 px-3 py-1.5 rounded-lg text-xs font-bold whitespace-nowrap transition-colors ${
                    isPillActive
                      ? 'bg-stone-900 text-white'
                      : 'bg-stone-100 text-stone-700 hover:bg-stone-200'
                  }`}
                >
                  {c.name}
                </button>
                );
              })}
            </div>

            {/* In-stock toggle */}
            <label className="flex items-center space-x-2 text-xs font-semibold text-stone-700 cursor-pointer shrink-0">
              <input
                type="checkbox"
                checked={onlyInStock}
                onChange={(e) => setOnlyInStock(e.target.checked)}
                className="rounded text-amber-600 focus:ring-amber-500 w-4 h-4"
              />
              <span>In-Stock Only</span>
            </label>
          </div>

          {/* Active filter summary */}
          {(searchQuery || selectedCategory !== 'all' || onlyInStock) && (
            <div className="flex items-center justify-between pt-2 border-t border-stone-100 text-xs text-stone-600">
              <span>
                Showing <strong>{filteredProducts.length}</strong>
                {totalCount !== null && (
                  <> of <strong>{totalCount}</strong></>
                )}{' '}
                matching products
              </span>
              <button
                type="button"
                onClick={() => {
                  setSearchQuery('');
                  setSelectedCategory('all');
                  setOnlyInStock(false);
                }}
                className="text-amber-800 font-bold hover:underline"
              >
                Reset All Filters
              </button>
            </div>
          )}
        </div>

        {catalogError && !isLoading && (
          <div role="alert" className="mb-5 p-4 bg-red-50 border border-red-200 rounded-2xl text-xs font-semibold text-red-800 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
            <span className="flex items-start space-x-2">
              <AlertCircle className="w-4 h-4 shrink-0 mt-0.5" />
              <span>{catalogError}</span>
            </span>
            <button type="button" onClick={fetchCatalog} className="inline-flex items-center justify-center space-x-1.5 px-4 py-2 bg-red-700 hover:bg-red-800 text-white rounded-lg font-bold shrink-0">
              <RefreshCw className="w-3.5 h-3.5" />
              <span>Retry</span>
            </button>
          </div>
        )}

        {/* Products Grid */}
        {isLoading ? (
          <div className="py-20 text-center text-stone-500 space-y-3">
            <div className="w-8 h-8 border-2 border-amber-800 border-t-transparent rounded-full animate-spin mx-auto" />
            <p className="text-xs font-semibold uppercase tracking-wider">Loading items catalog...</p>
          </div>
        ) : filteredProducts.length === 0 ? (
          <div className="bg-white rounded-2xl border border-stone-200 p-12 text-center max-w-md mx-auto space-y-3">
            <Search className="w-10 h-10 text-stone-400 mx-auto" />
            <h3 className="font-bold text-stone-800 text-sm">
              {catalogError ? 'Catalog could not be loaded' : 'No items found matching your search'}
            </h3>
            <p className="text-xs text-stone-500">
              {catalogError
                ? 'Please use Retry above, or contact us on WhatsApp for prices and availability.'
                : 'Try searching with a broader word, or add items to your inquiry list for a custom order.'}
            </p>
            <button
              type="button"
              onClick={() => {
                setSearchQuery('');
                setSelectedCategory('all');
                setOnlyInStock(false);
              }}
              className="px-4 py-2 bg-stone-900 text-white rounded-lg text-xs font-bold"
            >
              Reset Search
            </button>
          </div>
        ) : (
          <div className="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 lg:grid-cols-4 gap-5">
            {filteredProducts.map((product) => {
              const cartItem = cart.find((i) => i.product.id === product.id);
              return (
                <article
                  key={product.id}
                  className="group overflow-hidden rounded-2xl border border-stone-200 bg-white shadow-xs transition-all duration-300 hover:-translate-y-1 hover:border-amber-600/50 hover:shadow-xl"
                >
                  {/* Picture */}
                  <div className="relative aspect-[4/3] overflow-hidden bg-stone-100">
                    <ProductPicture product={product} />
                    {product.category_name && (
                      <span className="absolute left-3 top-3 rounded-full bg-stone-950/70 px-2.5 py-1 text-[11px] font-bold uppercase tracking-wider text-amber-200 backdrop-blur-xs">
                        {product.category_name}
                      </span>
                    )}
                  </div>

                  {/* Name + actions only */}
                  <div className="space-y-3 p-4">
                    <h3 className="min-h-[2.5rem] text-sm font-bold leading-snug text-stone-900 transition-colors group-hover:text-amber-900">
                      {product.name}
                    </h3>
                    <div className={`grid gap-2 ${hasWhatsApp ? 'grid-cols-2' : 'grid-cols-1'}`}>
                      <button
                        type="button"
                        onClick={() => addToCart(product)}
                        className={`flex w-full items-center justify-center space-x-1 rounded-lg px-2.5 py-2 text-xs font-bold transition-all ${
                          cartItem
                            ? 'border border-amber-300 bg-amber-100 text-amber-900'
                            : 'bg-stone-900 text-white hover:bg-amber-800'
                        }`}
                      >
                        <ShoppingCart className="h-3.5 w-3.5" />
                        <span>{cartItem ? `In List (${cartItem.quantity})` : 'Add to List'}</span>
                      </button>
                      {hasWhatsApp && (
                      <button
                        type="button"
                        onClick={() => sendSingleItemInquiry(product)}
                        className="flex w-full items-center justify-center space-x-1 rounded-lg border border-emerald-300 bg-emerald-50 px-2 py-2 text-xs font-bold text-emerald-800 transition-colors hover:bg-emerald-100"
                        title="Ask price on WhatsApp"
                      >
                        <MessageCircle className="h-3.5 w-3.5 text-emerald-600" />
                        <span>WhatsApp</span>
                      </button>
                      )}
                    </div>
                  </div>
                </article>
              );
            })}
          </div>
        )}

        {/* Catalog pagination: further pages from the server */}
        {!isLoading && products.length > 0 && (
          <div className="mt-8 flex flex-col items-center gap-2">
            <span className="text-xs text-stone-500">
              Showing <strong className="text-stone-800">{filteredProducts.length}</strong>
              {totalCount !== null ? (
                <> of <strong className="text-stone-800">{totalCount}</strong> products</>
              ) : (
                <> products</>
              )}
            </span>
            {loadMoreError && (
              <span role="alert" className="text-xs font-bold text-red-700">{loadMoreError}</span>
            )}
            {hasMoreProducts && (
              <button
                type="button"
                disabled={isLoadingMore}
                onClick={() =>
                  fetchProductsPage(true, searchQuery, selectedCategory, products.length, onlyInStock)
                }
                className="inline-flex items-center space-x-1.5 px-6 py-2.5 bg-stone-900 hover:bg-amber-800 disabled:opacity-50 text-white rounded-xl text-xs font-bold shadow-sm transition-colors"
              >
                <RefreshCw className={`w-3.5 h-3.5 ${isLoadingMore ? 'animate-spin' : ''}`} />
                <span>{isLoadingMore ? 'Loading...' : 'Load More Products'}</span>
              </button>
            )}
          </div>
        )}
      </section>

      {/* 6. CONTRACTOR & TRADE DISCOUNTS CALLOUT */}
      <section className="bg-amber-900 text-amber-50 py-10 px-4 sm:px-6 lg:px-8 my-8">
        <div className="max-w-7xl mx-auto flex flex-col md:flex-row items-center justify-between gap-6">
          <div className="space-y-2 text-center md:text-left">
            <span className="text-amber-300 text-xs font-bold uppercase tracking-wider">
              Contractor & Builder Trade Service
            </span>
            <h3 className="text-2xl font-black text-white">
              Planning a Plaza, House, or Commercial Project?
            </h3>
            <p className="text-xs sm:text-sm text-amber-200 max-w-2xl">
              Ask the shop for bulk pricing on cement, steel, sanitary sets, paints and PVC pipelines, and for site delivery and project khata terms.
            </p>
          </div>

          {(primaryPhone || secondaryPhone) && (
          <div className="flex flex-col sm:flex-row items-center gap-3 shrink-0">
            {primaryPhone && (
            <a
              href={`tel:${primaryPhone.replace(/\s+/g, '')}`}
              className="w-full sm:w-auto px-5 py-3 bg-white text-stone-900 hover:bg-amber-100 rounded-xl font-black text-xs uppercase tracking-wider shadow-lg transition-all flex items-center justify-center space-x-2"
              title="Call Primary Phone"
            >
              <Phone className="w-4 h-4 text-emerald-700" />
              <span>Call: {primaryPhone}</span>
            </a>
            )}
            {secondaryPhone && (
            <a
              href={`tel:${secondaryPhone.replace(/\s+/g, '')}`}
              className="w-full sm:w-auto px-5 py-3 bg-amber-700 hover:bg-amber-800 text-white border border-amber-600 rounded-xl font-bold text-xs uppercase tracking-wider shadow-lg transition-all flex items-center justify-center space-x-2"
              title="Call Secondary Phone"
            >
              <Phone className="w-4 h-4 text-amber-300" />
              <span>Call: {secondaryPhone}</span>
            </a>
            )}
          </div>
          )}
        </div>
      </section>

      {/* 7. STORE LOCATION, TIMINGS & TRUST */}
      <section className="py-10 px-4 sm:px-6 lg:px-8 max-w-7xl mx-auto w-full">
        <div className="grid grid-cols-1 md:grid-cols-3 gap-6">
          {/* Card 1: Address & Location */}
          <div className="bg-white p-6 rounded-2xl border border-stone-200 shadow-xs space-y-3">
            <div className="w-10 h-10 rounded-xl bg-amber-100 text-amber-900 flex items-center justify-center">
              <MapPin className="w-5 h-5" />
            </div>
            <h4 className="font-bold text-stone-900 text-sm">Store Location</h4>
            {storeAddress ? (
              <p className="text-xs font-semibold text-stone-800 leading-relaxed">
                {storeAddress}
              </p>
            ) : (
              <p className="text-xs text-stone-500">Store address will be updated soon.</p>
            )}
          </div>

          {/* Card 2: Business Hours */}
          <div className="bg-white p-6 rounded-2xl border border-stone-200 shadow-xs space-y-3">
            <div className="w-10 h-10 rounded-xl bg-stone-200 text-stone-800 flex items-center justify-center">
              <Clock className="w-5 h-5" />
            </div>
            <h4 className="font-bold text-stone-900 text-sm">Working Hours & Schedule</h4>
            <p className="text-xs text-stone-600 leading-relaxed">
              Please call or WhatsApp the shop to confirm today's opening hours,
              loading availability and delivery timing before visiting.
            </p>
          </div>

          {/* Card 3: Direct Contact */}
          <div className="bg-white p-6 rounded-2xl border border-stone-200 shadow-xs space-y-3">
            <div className="w-10 h-10 rounded-xl bg-emerald-100 text-emerald-900 flex items-center justify-center">
              <Phone className="w-5 h-5" />
            </div>
            <h4 className="font-bold text-stone-900 text-sm">Direct Contacts</h4>
            <p className="text-xs text-stone-600">
              For price inquiry, billing, and freight booking:
            </p>
            <div className="space-y-2 text-xs">
              {primaryPhone && (
                <div className="p-2.5 bg-stone-50 rounded-lg border border-stone-200">
                  <div className="text-[11px] text-stone-500 font-bold uppercase">
                    {hasWhatsApp && whatsappPhone === primaryPhone ? 'Primary Contact / WhatsApp' : 'Primary Contact'}
                  </div>
                  <div className="flex items-center justify-between mt-1">
                    <a href={`tel:${primaryPhone.replace(/\s+/g, '')}`} className="font-bold text-stone-900 hover:text-amber-700">
                      {primaryPhone}
                    </a>
                    {hasWhatsApp && (
                      <a
                        href={`https://wa.me/${waNumber1}`}
                        target="_blank"
                        rel="noopener noreferrer"
                        className="text-[11px] font-bold text-emerald-700 hover:underline flex items-center space-x-1 p-2 -m-1"
                        aria-label="Chat on WhatsApp"
                      >
                        <span>Chat</span>
                        <ExternalLink className="w-3 h-3" />
                      </a>
                    )}
                  </div>
                </div>
              )}

              {secondaryPhone && (
                <div className="p-2.5 bg-stone-50 rounded-lg border border-stone-200">
                  <div className="text-[11px] text-stone-500 font-bold uppercase">Secondary Contact</div>
                  <div className="flex items-center justify-between mt-1">
                    <a href={`tel:${secondaryPhone.replace(/\s+/g, '')}`} className="font-bold text-stone-900 hover:text-amber-700">
                      {secondaryPhone}
                    </a>
                    {waNumber2 && (
                      <a
                        href={`https://wa.me/${waNumber2}`}
                        target="_blank"
                        rel="noopener noreferrer"
                        className="text-[11px] font-bold text-emerald-700 hover:underline flex items-center space-x-1 p-2 -m-1"
                        aria-label="Chat on WhatsApp (secondary number)"
                      >
                        <span>Chat</span>
                        <ExternalLink className="w-3 h-3" />
                      </a>
                    )}
                  </div>
                </div>
              )}

              {!primaryPhone && !secondaryPhone && (
                <p className="text-stone-500">Contact details will be updated soon.</p>
              )}

              {(ownerName || storeEmail) && (
                <div className="text-stone-600 pt-1">
                  {ownerName && <>Owner: <strong>{ownerName}</strong></>}
                  {ownerName && storeEmail && ' • '}
                  {storeEmail && (
                    <>Email: <span className="font-mono text-stone-800">{storeEmail}</span></>
                  )}
                </div>
              )}
            </div>
          </div>
        </div>
      </section>

      {/* 8. FOOTER */}
      <footer className="bg-stone-900 text-white text-sm border-t border-stone-800 mt-auto">
        <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-10">
          <div className="flex flex-col md:flex-row items-center md:items-start justify-between gap-8 text-center md:text-left">
            {/* Store identity */}
            <div className="space-y-2 max-w-md">
              <div className="flex items-center justify-center md:justify-start space-x-2.5">
                <span className="w-9 h-9 rounded-xl bg-amber-600/15 border border-amber-500/30 flex items-center justify-center shrink-0">
                  <Store className="w-5 h-5 text-amber-500" />
                </span>
                <span className="font-black text-stone-100 text-base tracking-tight">
                  {store.store_name}
                </span>
              </div>
              <p className="text-white leading-relaxed">
                Wholesale &amp; Retail Building Materials, Sanitary, Pipes &amp; Paint Dealer.
              </p>
              {ownerName && (
                <p className="text-white">
                  Proprietor: <span className="font-bold text-white">{ownerName}</span>
                </p>
              )}
            </div>

            {/* Staff access */}
            <div className="space-y-2">
              <p className="text-[11px] font-black uppercase tracking-widest text-white">Staff Access</p>
              {isAuthenticated ? (
                <button
                  type="button"
                  onClick={onGoToDashboard}
                  className="inline-flex items-center space-x-1.5 px-4 py-2 rounded-lg bg-amber-700 hover:bg-amber-800 text-white font-bold transition-colors"
                >
                  <span>Back to POS / Management</span>
                  <ArrowRight className="w-3.5 h-3.5" />
                </button>
              ) : (
                <button
                  type="button"
                  onClick={onOpenLogin}
                  className="inline-flex items-center space-x-1.5 px-4 py-2 rounded-lg border border-stone-700 hover:border-amber-500 hover:text-amber-400 text-stone-300 font-bold transition-colors"
                >
                  <Lock className="w-3.5 h-3.5" />
                  <span>Staff Login Portal</span>
                </button>
              )}
            </div>
          </div>

          {/* Bottom bar: copyright + developer credit */}
          <div className="mt-8 pt-5 border-t border-stone-800 flex flex-col sm:flex-row items-center justify-between gap-3 text-center sm:text-left">
            <p className="text-white text-xs font-medium">
              © {new Date().getFullYear()} {store.store_name}. All rights reserved.
            </p>
            <a
              href="https://wa.me/923070070074"
              target="_blank"
              rel="noopener noreferrer"
              className="inline-flex items-center space-x-1.5 text-xs font-semibold text-white hover:text-emerald-300 transition-colors"
              title="Chat with Abbas on WhatsApp"
            >
              <MessageCircle className="w-3.5 h-3.5 text-emerald-500" />
              <span>Design and developed by <span className="font-bold text-white">Abbas</span></span>
            </a>
          </div>
        </div>
      </footer>

      {/* Floating WhatsApp button (bottom-right), using the configured
          WhatsApp/primary number only — hidden when none is set.
          z-40 keeps it below the inquiry drawer (z-50). */}
      {hasWhatsApp && (
      <a
        href={`https://wa.me/${waNumber1}`}
        target="_blank"
        rel="noopener noreferrer"
        aria-label="Chat with us on WhatsApp"
        title="Chat with us on WhatsApp"
        className="group fixed bottom-5 right-5 sm:bottom-6 sm:right-6 z-40"
      >
        <span className="absolute inset-0 animate-ping rounded-full bg-emerald-400 opacity-25 [animation-duration:2.5s]" />
        <span className="relative flex h-14 items-center overflow-hidden rounded-full bg-emerald-500 px-4 text-white shadow-xl ring-2 ring-white">
          <WhatsAppIcon className="h-7 w-7 shrink-0 text-white" />
          <span className="hidden max-w-0 overflow-hidden whitespace-nowrap text-sm font-bold opacity-0 transition-all duration-500 ease-in-out group-hover:ml-2.5 group-hover:max-w-[130px] group-hover:opacity-100 md:block">
            Chat with us
          </span>
        </span>
      </a>
      )}

      {/* 9. SLIDE-OUT INQUIRY & ESTIMATE DRAWER */}
      {isCartOpen && (
        <div className="fixed inset-0 z-50 flex justify-end">
          {/* Very light overlay: page behind stays visible and readable.
              Clicking outside the drawer closes it. */}
          <button
            type="button"
            aria-label="Close inquiry list"
            onClick={() => setIsCartOpen(false)}
            className="absolute inset-0 bg-stone-900/10 cursor-default"
          />
          <div className="relative w-full max-w-md bg-white h-full shadow-2xl border-l border-stone-200 flex flex-col animate-in slide-in-from-right duration-300">
            {/* Drawer Header */}
            <div className="p-4 border-b border-stone-200 flex items-center justify-between bg-stone-900 text-white">
              <div className="flex items-center space-x-2">
                <ShoppingCart className="w-5 h-5 text-amber-400" />
                <h3 className="font-bold text-sm">
                  Order & Estimate Inquiry ({totalItemsCount} items)
                </h3>
              </div>
              <button
                type="button"
                onClick={() => setIsCartOpen(false)}
                className="text-stone-400 hover:text-white p-2"
                aria-label="Close inquiry list"
              >
                <X className="w-5 h-5" />
              </button>
            </div>

            {/* Drawer Body: Cart Items List */}
            <div className="flex-1 overflow-y-auto p-4 space-y-3">
              {cart.length === 0 ? (
                <div className="py-12 text-center text-stone-400 space-y-2">
                  <ShoppingCart className="w-10 h-10 mx-auto text-stone-300" />
                  <p className="text-xs font-semibold">Your inquiry list is empty</p>
                  <p className="text-[11px] text-stone-500">
                    Add products from the catalog to prepare a custom estimate inquiry.
                  </p>
                </div>
              ) : (
                <>
                  <div className="space-y-2.5">
                    {cart.map((item) => {
                      const p = item.product;
                      return (
                        <div
                          key={p.id}
                          className="bg-stone-50 rounded-xl border border-stone-200 p-3 flex items-start justify-between gap-3"
                        >
                          <div className="flex-1 min-w-0">
                            <h4 className="font-bold text-xs text-stone-900 truncate">
                              {p.name}
                            </h4>
                            <p className="text-[11px] text-stone-500">
                              Unit: {p.unit || 'unit'}
                            </p>
                          </div>

                          <div className="flex items-center space-x-2 shrink-0">
                            <div className="flex items-center border border-stone-300 rounded-lg bg-white">
                              <button
                                type="button"
                                onClick={() => updateQuantity(p.id, -1)}
                                className="p-2 text-stone-600 hover:text-stone-900"
                                aria-label={`Decrease quantity of ${p.name}`}
                              >
                                <Minus className="w-3 h-3" />
                              </button>
                              <input
                                type="number"
                                inputMode="decimal"
                                step="0.5"
                                min="0"
                                aria-label={`Quantity of ${p.name} (${p.unit || 'unit'})`}
                                value={item.quantity}
                                onChange={(e) => setQuantity(p.id, Number(e.target.value))}
                                className="w-16 px-1 py-1 text-center text-xs font-bold text-stone-800 focus:outline-none"
                              />
                              <button
                                type="button"
                                onClick={() => updateQuantity(p.id, 1)}
                                className="p-2 text-stone-600 hover:text-stone-900"
                                aria-label={`Increase quantity of ${p.name}`}
                              >
                                <Plus className="w-3 h-3" />
                              </button>
                            </div>

                            <button
                              type="button"
                              onClick={() => removeFromCart(p.id)}
                              className="p-2 text-stone-400 hover:text-red-600"
                              aria-label={`Remove ${p.name} from inquiry list`}
                            >
                              <Trash2 className="w-4 h-4" />
                            </button>
                          </div>
                        </div>
                      );
                    })}
                  </div>

                  {/* Customer Information Form */}
                  <div className="mt-6 pt-4 border-t border-stone-200 space-y-3">
                    <h4 className="font-bold text-xs text-stone-900 uppercase tracking-wider">
                      Your Contact / Site Details
                    </h4>

                    <div>
                      <label className="block text-[11px] font-semibold text-stone-600 mb-1">
                        Your Name / Contractor Name *
                      </label>
                      <input
                        type="text"
                        placeholder="e.g. Tariq Contractor / Muhammad Bilal"
                        maxLength={100}
                        value={customerName}
                        onChange={(e) => setCustomerName(e.target.value)}
                        className="w-full px-3 py-1.5 border border-stone-300 rounded-lg text-xs"
                      />
                    </div>

                    <div>
                      <label className="block text-[11px] font-semibold text-stone-600 mb-1">
                        Project Site / Delivery Area
                      </label>
                      <input
                        type="text"
                        placeholder="e.g. DHA Phase 5 / Gulberg / Model Town"
                        maxLength={200}
                        value={customerAddress}
                        onChange={(e) => setCustomerAddress(e.target.value)}
                        className="w-full px-3 py-1.5 border border-stone-300 rounded-lg text-xs"
                      />
                    </div>

                    <div>
                      <label className="block text-[11px] font-semibold text-stone-600 mb-1">
                        Phone / WhatsApp *
                      </label>
                      <input
                        type="text"
                        placeholder="e.g. 0300 1234567"
                        maxLength={20}
                        value={customerPhone}
                        onChange={(e) => setCustomerPhone(e.target.value)}
                        className="w-full px-3 py-1.5 border border-stone-300 rounded-lg text-xs"
                      />
                    </div>

                    <div>
                      <label className="block text-[11px] font-semibold text-stone-600 mb-1">
                        Notes for the Shop (optional)
                      </label>
                      <textarea
                        rows={2}
                        maxLength={500}
                        placeholder="e.g. Need delivery this week, please confirm loading charges"
                        value={customerNotes}
                        onChange={(e) => setCustomerNotes(e.target.value)}
                        className="w-full px-3 py-1.5 border border-stone-300 rounded-lg text-xs"
                      />
                    </div>
                  </div>
                </>
              )}
            </div>

            {/* Drawer Footer: Total & WhatsApp Submit */}
            {cart.length > 0 && (
              <div className="p-4 border-t border-stone-200 bg-stone-50 space-y-3">
                {inquirySuccessInfo && (
                  <div className="p-3 bg-emerald-50 border border-emerald-300 rounded-xl text-emerald-950 flex items-start space-x-2.5">
                    <CheckCircle className="w-5 h-5 text-emerald-600 shrink-0 mt-0.5" />
                    <div className="text-xs">
                      <div className="font-bold">
                        {inquirySuccessInfo.quotationNumber
                          ? `Estimate Saved #${inquirySuccessInfo.quotationNumber}!`
                          : 'Estimate Saved in Store System!'}
                      </div>
                      <div className="text-emerald-800 text-[11px] mt-0.5">
                        Your inquiry has been recorded in the store database
                        {inquiryWhatsAppUrl
                          ? '. WhatsApp could not open automatically — use the link below to also send it on WhatsApp.'
                          : inquirySuccessInfo.whatsappOpened
                          ? ' and opened in WhatsApp — please press Send there for instant response.'
                          : '. The shop will review it and contact you.'}
                      </div>
                    </div>
                  </div>
                )}

                {inquiryError && (
                  <div className="p-3 bg-amber-50 border border-amber-300 rounded-xl text-amber-900 text-xs font-semibold">
                    {inquiryError}
                  </div>
                )}

                {inquiryWhatsAppUrl && (
                  <a
                    href={inquiryWhatsAppUrl}
                    target="_blank"
                    rel="noopener noreferrer"
                    className="block p-3 bg-emerald-600 hover:bg-emerald-700 text-white rounded-xl text-xs font-bold text-center"
                  >
                    Open WhatsApp to Send Your Inquiry
                  </a>
                )}

                <p className="text-xs font-semibold text-stone-600">
                  Prices will be confirmed by the shop{hasWhatsApp ? ' on WhatsApp' : ''}.
                </p>

                <button
                  type="button"
                  onClick={sendWhatsAppInquiry}
                  disabled={isSubmittingInquiry}
                  className="w-full py-3 px-4 bg-emerald-600 hover:bg-emerald-700 disabled:opacity-50 text-white rounded-xl text-xs font-bold transition-all shadow-md flex items-center justify-center space-x-2"
                >
                  <Send className="w-4 h-4" />
                  <span>
                    {isSubmittingInquiry
                      ? 'Saving Estimate to Store Database...'
                      : hasWhatsApp
                      ? `Send Estimate${ownerName ? ` to ${ownerName}` : ''} on WhatsApp`
                      : 'Save Estimate Inquiry'}
                  </span>
                </button>

                <p className="text-[11px] text-center text-stone-500">
                  {hasWhatsApp
                    ? 'We will save your inquiry in the store system and open WhatsApp with your item list. If saving fails, we will tell you here and WhatsApp will still open.'
                    : 'We will save your inquiry in the store system for the shop to review. If saving fails, we will tell you here.'}
                </p>
              </div>
            )}
          </div>
        </div>
      )}
    </div>
  );
};
