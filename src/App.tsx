import React, { useState, useEffect, useRef, Suspense, lazy } from 'react';
import { AuthProvider, useAuth } from './context/AuthContext';
import { SettingsProvider, useSettings } from './context/SettingsContext';
// Eager: only the public storefront and staff login stay in the main
// bundle, so a logged-out visitor does not download the POS/dashboard
// (OPS-05: main chunk was ~985 kB). Dashboard and POS load on first
// staff visit via lazyWithRetry below, like every other screen.
import { Login } from './pages/Login';
import { PublicStorefront } from './pages/PublicStorefront';
import { HawalaPublicForm } from './pages/HawalaPublicForm';

// Task 5 (speed): every other screen loads on first visit only, so a
// public storefront visitor no longer downloads the whole POS/admin.
// Pages use named exports, mapped to the default React.lazy expects.
//
// Stale-cache guard: after a deploy, an already-open tab may request a
// chunk file that no longer exists. Reload once (sessionStorage flag
// stops a reload loop if the chunk is genuinely broken) so the fresh
// index.html and chunk names are picked up.
const lazyWithRetry = <T extends React.ComponentType<any>>(
  loader: () => Promise<{ default: T }>
) =>
  lazy(async () => {
    try {
      const mod = await loader();
      try { sessionStorage.removeItem('hs_chunk_reloaded'); } catch (_) {}
      return mod;
    } catch (err) {
      let alreadyReloaded = false;
      try {
        alreadyReloaded = !!sessionStorage.getItem('hs_chunk_reloaded');
        if (!alreadyReloaded) sessionStorage.setItem('hs_chunk_reloaded', '1');
      } catch (_) {}
      if (!alreadyReloaded) {
        window.location.reload();
        // Keep Suspense waiting while the page reloads.
        return new Promise<{ default: T }>(() => {});
      }
      throw err;
    }
  });

const Dashboard = lazyWithRetry(() =>
  import('./pages/Dashboard').then((m) => ({ default: m.Dashboard })));
const PosTerminal = lazyWithRetry(() =>
  import('./pages/PosTerminal').then((m) => ({ default: m.PosTerminal })));
const UsersManagement = lazyWithRetry(() =>
  import('./pages/UsersManagement').then((m) => ({ default: m.UsersManagement })));
const SettingsView = lazyWithRetry(() =>
  import('./pages/SettingsView').then((m) => ({ default: m.SettingsView })));
const Products = lazyWithRetry(() =>
  import('./pages/Products').then((m) => ({ default: m.Products })));
const Categories = lazyWithRetry(() =>
  import('./pages/Categories').then((m) => ({ default: m.Categories })));
const Inventory = lazyWithRetry(() =>
  import('./pages/Inventory').then((m) => ({ default: m.Inventory })));
const SalesRegister = lazyWithRetry(() =>
  import('./pages/SalesRegister').then((m) => ({ default: m.SalesRegister })));
const CustomersView = lazyWithRetry(() =>
  import('./pages/CustomersView').then((m) => ({ default: m.CustomersView })));
const SuppliersView = lazyWithRetry(() =>
  import('./pages/SuppliersView').then((m) => ({ default: m.SuppliersView })));
const PurchasesView = lazyWithRetry(() =>
  import('./pages/PurchasesView').then((m) => ({ default: m.PurchasesView })));
const ExpensesView = lazyWithRetry(() =>
  import('./pages/ExpensesView').then((m) => ({ default: m.ExpensesView })));
const PaintCardsView = lazyWithRetry(() =>
  import('./pages/PaintCardsView').then((m) => ({ default: m.PaintCardsView })));
const HawalaView = lazyWithRetry(() =>
  import('./pages/HawalaView').then((m) => ({ default: m.HawalaView })));
const LoadingFeesView = lazyWithRetry(() =>
  import('./pages/LoadingFeesView').then((m) => ({ default: m.LoadingFeesView })));
const GeneralUdhaarView = lazyWithRetry(() =>
  import('./pages/GeneralUdhaarView').then((m) => ({ default: m.GeneralUdhaarView })));
const ProfitLossView = lazyWithRetry(() =>
  import('./pages/ProfitLossView').then((m) => ({ default: m.ProfitLossView })));
const BusinessReportsView = lazyWithRetry(() =>
  import('./pages/BusinessReportsView').then((m) => ({ default: m.BusinessReportsView })));
const BestSellersView = lazyWithRetry(() =>
  import('./pages/BestSellersView').then((m) => ({ default: m.BestSellersView })));
const ZakatCalculatorView = lazyWithRetry(() =>
  import('./pages/ZakatCalculatorView').then((m) => ({ default: m.ZakatCalculatorView })));
const AuditLogsView = lazyWithRetry(() =>
  import('./pages/AuditLogsView').then((m) => ({ default: m.AuditLogsView })));
const QuotationsView = lazyWithRetry(() =>
  import('./pages/QuotationsView').then((m) => ({ default: m.QuotationsView })));
const BarcodeGeneratorView = lazyWithRetry(() =>
  import('./pages/BarcodeGeneratorView').then((m) => ({ default: m.BarcodeGeneratorView })));
const MultiBranchView = lazyWithRetry(() =>
  import('./pages/MultiBranchView').then((m) => ({ default: m.MultiBranchView })));
import { Sidebar } from './components/layout/Sidebar';
import { ErrorBoundary } from './components/common/ErrorBoundary';
import { Navbar } from './components/layout/Navbar';
import { RefreshCw } from 'lucide-react';

// Item 23 (hash routing): the current screen lives in the URL hash
// (#/sales, #/pos, #/login, #/store, ...) so refresh stays on the same
// screen, Back/Forward move between screens, and a link/bookmark to a
// screen opens it (after sign-in if needed). Hash (not path) routing
// needs no server rewrite rules on shared hosting.
const KNOWN_VIEWS = [
  'dashboard', 'pos', 'products', 'categories', 'inventory', 'branches',
  'barcodes', 'purchases', 'suppliers', 'customers', 'quotations', 'sales',
  'expenses', 'paint-cards', 'hawala-hundi', 'loading-fees', 'general-udhaar', 'profit-loss', 'reports', 'bestsellers', 'zakat',
  'audit-logs', 'users', 'settings',
];
const CASHIER_VIEWS = ['dashboard', 'pos', 'products', 'sales', 'customers', 'quotations', 'expenses', 'paint-cards', 'hawala-hundi', 'loading-fees'];

// Returns a view id, 'login', 'store', or null (empty/unknown hash).
const parseHash = (): string | null => {
  const raw = window.location.hash.replace(/^#\/?/, '').split(/[?/]/)[0].trim().toLowerCase();
  if (!raw) return null;
  if (raw === 'login' || raw === 'store') return raw;
  return KNOWN_VIEWS.includes(raw) ? raw : null;
};
const writeHash = (route: string, replace = false) => {
  const target = `#/${route}`;
  if (window.location.hash === target) return;
  if (replace) window.history.replaceState(null, '', target);
  else window.location.hash = target;
};

const MainLayout: React.FC = () => {
  const { user, isAuthenticated, isLoading, branchesError, refreshBranches } = useAuth();
  const { settings, settingsError, refreshSettings } = useSettings();
  const initialRoute = parseHash();
  const [currentView, setCurrentView] = useState<string>(
    initialRoute && initialRoute !== 'login' && initialRoute !== 'store' ? initialRoute : 'dashboard'
  );
  const [showStaffLogin, setShowStaffLogin] = useState<boolean>(initialRoute === 'login');
  const [isViewingPublicWebsite, setIsViewingPublicWebsite] = useState<boolean>(initialRoute === 'store');
  const [isSidebarOpen, setIsSidebarOpen] = useState<boolean>(false);
  const [isSidebarPinned, setIsSidebarPinned] = useState<boolean>(false);

  // Navigation helpers: state + hash together, so every screen change
  // is a history entry Back can return from.
  const navigate = (view: string) => {
    setCurrentView(view);
    setIsViewingPublicWebsite(false);
    setShowStaffLogin(false);
    writeHash(view);
  };
  const goToStore = () => {
    setShowStaffLogin(false);
    setIsViewingPublicWebsite(true);
    writeHash('store');
  };
  const goToLogin = () => {
    setIsViewingPublicWebsite(false);
    setShowStaffLogin(true);
    writeHash('login');
  };

  // Back/Forward and manual hash edits.
  useEffect(() => {
    const onHashChange = () => {
      // In-page anchors (e.g. storefront #catalog) are not routes:
      // only #/... hashes drive navigation, anything else is left to
      // the browser's normal anchor scrolling.
      if (window.location.hash && !window.location.hash.startsWith('#/')) return;
      const route = parseHash();
      if (route === 'login') {
        if (isAuthenticated) {
          // Back onto #/login while signed in: stay in the app.
          setShowStaffLogin(false);
          writeHash(currentView, true);
        } else {
          setIsViewingPublicWebsite(false);
          setShowStaffLogin(true);
        }
      } else if (route === 'store') {
        setShowStaffLogin(false);
        setIsViewingPublicWebsite(true);
      } else if (route) {
        setCurrentView(route);
        setIsViewingPublicWebsite(false);
        // Logged-out staff deep link: login first, hash preserved so
        // sign-in continues to this screen.
        setShowStaffLogin(!isAuthenticated);
      } else {
        // Back to the original no-hash entry: default screen.
        setShowStaffLogin(false);
        setIsViewingPublicWebsite(!isAuthenticated);
        if (isAuthenticated) setCurrentView('dashboard');
      }
    };
    window.addEventListener('hashchange', onHashChange);
    return () => window.removeEventListener('hashchange', onHashChange);
  }, [isAuthenticated, currentView]);

  // A cashier deep-linking/refreshing onto an admin screen is sent to
  // the dashboard and the hash is corrected (replace, so Back does not
  // bounce between the forbidden screen and the dashboard).
  useEffect(() => {
    if (
      isAuthenticated && user?.role !== 'ADMIN' &&
      !isViewingPublicWebsite && !CASHIER_VIEWS.includes(currentView)
    ) {
      setCurrentView('dashboard');
      writeHash('dashboard', true);
    }
  }, [isAuthenticated, user?.role, currentView, isViewingPublicWebsite]);

  // User transitions. First sign-in/session-restore keeps the hash
  // screen (refresh/deep-link safe); switching to a DIFFERENT user
  // resets to the dashboard so nobody inherits the previous user's
  // screen; signing out goes to the public store, except a session
  // expiry/idle sign-out (flag set) which lands on staff login.
  const lastUserIdRef = useRef<number | null>(null);
  const authResolvedRef = useRef(false);
  useEffect(() => {
    if (isLoading) return;
    const uid = user?.id ?? null;
    const prev = lastUserIdRef.current;
    if (!authResolvedRef.current) {
      authResolvedRef.current = true;
      lastUserIdRef.current = uid;
      // Logged-out deep link to a staff screen: show login, keep the
      // hash so sign-in continues to that screen.
      if (!uid && parseHash() && parseHash() !== 'store' && parseHash() !== 'login') {
        setShowStaffLogin(true);
      }
      return;
    }
    if (prev === uid) return;
    lastUserIdRef.current = uid;
    setIsSidebarOpen(false);
    if (prev !== null && uid !== null) {
      setCurrentView('dashboard');
      setIsViewingPublicWebsite(false);
      setShowStaffLogin(false);
      writeHash('dashboard', true);
    } else if (uid === null) {
      setCurrentView('dashboard');
      let expired = false;
      try { expired = !!sessionStorage.getItem('hs_session_expired'); } catch (_) {}
      if (expired) {
        setIsViewingPublicWebsite(false);
        setShowStaffLogin(true);
        writeHash('login', true);
      } else {
        setShowStaffLogin(false);
        setIsViewingPublicWebsite(true);
        writeHash('store', true);
      }
    } else {
      // Fresh sign-in: continue to the hash screen if one is set.
      const route = parseHash();
      setShowStaffLogin(false);
      if (route === 'store') {
        setIsViewingPublicWebsite(true);
      } else {
        setIsViewingPublicWebsite(false);
        if (route && route !== 'login') setCurrentView(route);
        else { setCurrentView('dashboard'); writeHash('dashboard', true); }
      }
    }
  }, [user?.id, isLoading]);

  if (isLoading) {
    return (
      <div className="min-h-screen bg-stone-100 flex items-center justify-center">
        <div className="flex flex-col items-center space-y-3">
          <RefreshCw className="w-8 h-8 animate-spin text-amber-800" />
          <span className="text-xs font-semibold text-stone-600 tracking-wide uppercase">
            Loading {settings.store_name || 'Store'}...
          </span>
        </div>
      </div>
    );
  }

  // 1. Not Authenticated: Default to Public Customer-Facing Website (with Staff Login option)
  if (!isAuthenticated) {
    if (showStaffLogin) {
      return (
        <ErrorBoundary resetKey="login">
          <Login onBackToWebsite={goToStore} />
        </ErrorBoundary>
      );
    }
    return (
      <ErrorBoundary resetKey="store">
        <PublicStorefront
          onOpenLogin={goToLogin}
          onGoToDashboard={() => {}}
        />
      </ErrorBoundary>
    );
  }

  // 2. Authenticated, but user clicked "View Public Website": Show public website with return bar
  if (isViewingPublicWebsite) {
    return (
      <div className="relative">
        <div className="bg-amber-900 text-amber-100 text-xs px-4 py-2 flex items-center justify-between sticky top-0 z-50 shadow-md">
          <div className="flex items-center space-x-2">
            <span className="w-2 h-2 rounded-full bg-emerald-400 animate-pulse" />
            <span>
              Previewing Customer Website as <strong>{user?.name}</strong> ({user?.role})
            </span>
          </div>
          <button
            type="button"
            onClick={() => navigate(currentView)}
            className="px-3 py-1 bg-amber-700 hover:bg-amber-800 text-white rounded font-bold text-xs shadow-xs transition-colors"
          >
            ← Return to Store POS & Management
          </button>
        </div>
        <ErrorBoundary resetKey="store-preview">
          <PublicStorefront
            onOpenLogin={() => {}}
            onGoToDashboard={() => navigate(currentView)}
          />
        </ErrorBoundary>
      </div>
    );
  }

  // View Switcher
  const renderCurrentView = () => {
    // Admin Only Gated Views: every non-ADMIN role (cashier) is limited to
    // the daily counter flow. Admin screens (suppliers, purchases,
    // inventory, branches/transfers, reports, profit-loss, best sellers,
    // zakat, users, audit logs, settings, categories, barcodes) are never
    // rendered for them, matching the backend 403s.
    if (user?.role !== 'ADMIN') {
      if (!CASHIER_VIEWS.includes(currentView)) {
        return <Dashboard onNavigate={navigate} />;
      }
    }

    switch (currentView) {
      case 'dashboard':
        return <Dashboard onNavigate={navigate} />;
      case 'pos':
        return <PosTerminal />;
      case 'products':
        return <Products />;
      case 'categories':
        return <Categories onBack={() => navigate('products')} />;
      case 'inventory':
        return <Inventory onNavigate={navigate} />;
      case 'branches':
        return <MultiBranchView />;
      case 'barcodes':
        return <BarcodeGeneratorView />;
      case 'purchases':
        return <PurchasesView />;
      case 'suppliers':
        return <SuppliersView />;
      case 'customers':
        return <CustomersView />;
      case 'quotations':
        return <QuotationsView />;
      case 'sales':
        return <SalesRegister />;
      case 'expenses':
        return <ExpensesView />;
      case 'paint-cards':
        return <PaintCardsView />;
      case 'hawala-hundi':
        return <HawalaView />;
      case 'loading-fees':
        return <LoadingFeesView />;
      case 'general-udhaar':
        return <GeneralUdhaarView />;
      case 'profit-loss':
        return <ProfitLossView />;
      case 'reports':
        return <BusinessReportsView />;
      case 'bestsellers':
        return <BestSellersView />;
      case 'zakat':
        return <ZakatCalculatorView />;
      case 'audit-logs':
        return <AuditLogsView />;
      case 'users':
        return <UsersManagement onBack={() => navigate('dashboard')} />;
      case 'settings':
        return <SettingsView onBack={() => navigate('dashboard')} />;
      default:
        return <Dashboard onNavigate={navigate} />;
    }
  };

  return (
    <div className="flex h-[100dvh] w-full bg-stone-100 text-stone-900 font-sans overflow-x-hidden md:overflow-hidden relative">
      {/* Sidebar Navigation */}
      <Sidebar
        currentView={currentView}
        onSelectView={(view) => {
          navigate(view);
          if (!isSidebarPinned) {
            setIsSidebarOpen(false);
          }
        }}
        onViewWebsite={goToStore}
        isOpen={isSidebarOpen}
        onClose={() => setIsSidebarOpen(false)}
        isPinned={isSidebarPinned}
        onTogglePin={() => setIsSidebarPinned(!isSidebarPinned)}
      />

      {/* Main Content Area */}
      <div className="flex-1 flex flex-col min-w-0 md:overflow-hidden min-h-0">
        <Navbar
          activeView={currentView}
          onViewWebsite={goToStore}
          onToggleSidebar={() => setIsSidebarOpen(!isSidebarOpen)}
          isSidebarOpen={isSidebarOpen}
        />
        {/* FE-08: settings/branch load failures are visible here, with
            retry, instead of silently running on placeholder data. */}
        {(settingsError || branchesError) && (
          <div className="shrink-0 space-y-1.5 px-3 pt-2 sm:px-4" role="alert">
            {settingsError && (
              <div className="flex flex-wrap items-center gap-2 rounded-lg border border-red-300 bg-red-50 px-3 py-2 text-xs font-semibold text-red-800">
                <span className="min-w-0 flex-1">{settingsError}</span>
                <button
                  type="button"
                  onClick={() => void refreshSettings()}
                  className="shrink-0 rounded bg-red-700 px-2.5 py-1 font-bold text-white hover:bg-red-800"
                >
                  Retry
                </button>
              </div>
            )}
            {branchesError && (
              <div className="flex flex-wrap items-center gap-2 rounded-lg border border-red-300 bg-red-50 px-3 py-2 text-xs font-semibold text-red-800">
                <span className="min-w-0 flex-1">{branchesError}</span>
                <button
                  type="button"
                  onClick={() => void refreshBranches()}
                  className="shrink-0 rounded bg-red-700 px-2.5 py-1 font-bold text-white hover:bg-red-800"
                >
                  Retry
                </button>
              </div>
            )}
          </div>
        )}
        <main
          key={user?.id ?? 'guest'}
          className="flex-1 flex flex-col min-h-0 md:overflow-hidden overflow-y-auto touch-scroll"
        >
          <Suspense
            fallback={
              <div className="flex-1 flex items-center justify-center bg-stone-100">
                <div className="flex flex-col items-center space-y-3">
                  <RefreshCw className="w-8 h-8 animate-spin text-amber-800" />
                  <span className="text-xs font-semibold text-stone-600 tracking-wide uppercase">
                    Loading screen...
                  </span>
                </div>
              </div>
            }
          >
            <ErrorBoundary resetKey={currentView}>
              {renderCurrentView()}
            </ErrorBoundary>
          </Suspense>
        </main>
      </div>
    </div>
  );
};

const hawalaFormToken = (): string | null => {
  const m = window.location.hash.match(/^#\/hawala-form\/([A-Za-z0-9_-]+)/);
  return m ? m[1] : null;
};

export default function App() {
  // Public hawala form: #/hawala-form/<token> opens without login,
  // before any auth/settings loading. L-11: react to hash changes too —
  // opening the form link while the app is already open (or leaving it
  // via Back) previously kept showing the old screen until a reload.
  const [formToken, setFormToken] = useState<string | null>(hawalaFormToken);
  useEffect(() => {
    const onHashChange = () => setFormToken(hawalaFormToken());
    window.addEventListener('hashchange', onHashChange);
    return () => window.removeEventListener('hashchange', onHashChange);
  }, []);
  if (formToken) return <HawalaPublicForm key={formToken} token={formToken} />;
  return (
    <AuthProvider>
      <SettingsProvider>
        <MainLayout />
      </SettingsProvider>
    </AuthProvider>
  );
}
