import React, { useState, useEffect, useRef } from 'react';
import { AuthProvider, useAuth } from './context/AuthContext';
import { SettingsProvider } from './context/SettingsContext';
import { Login } from './pages/Login';
import { Dashboard } from './pages/Dashboard';
import { UsersManagement } from './pages/UsersManagement';
import { SettingsView } from './pages/SettingsView';
import { Products } from './pages/Products';
import { Categories } from './pages/Categories';
import { Inventory } from './pages/Inventory';
import { PosTerminal } from './pages/PosTerminal';
import { SalesRegister } from './pages/SalesRegister';
import { CustomersView } from './pages/CustomersView';
import { SuppliersView } from './pages/SuppliersView';
import { PurchasesView } from './pages/PurchasesView';
import { ExpensesView } from './pages/ExpensesView';
import { ProfitLossView } from './pages/ProfitLossView';
import { BusinessReportsView } from './pages/BusinessReportsView';
import { BestSellersView } from './pages/BestSellersView';
import { ZakatCalculatorView } from './pages/ZakatCalculatorView';
import { AuditLogsView } from './pages/AuditLogsView';
import { QuotationsView } from './pages/QuotationsView';
import { BarcodeGeneratorView } from './pages/BarcodeGeneratorView';
import { MultiBranchView } from './pages/MultiBranchView';
import { PublicStorefront } from './pages/PublicStorefront';
import { PhasePlaceholder } from './pages/PhasePlaceholder';
import { Sidebar } from './components/layout/Sidebar';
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
  'expenses', 'profit-loss', 'reports', 'bestsellers', 'zakat',
  'audit-logs', 'users', 'settings',
];
const CASHIER_VIEWS = ['dashboard', 'pos', 'products', 'sales', 'customers', 'quotations', 'expenses'];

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
  const { user, isAuthenticated, isLoading } = useAuth();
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
            Loading Pakistan Building Materials & Paint Store...
          </span>
        </div>
      </div>
    );
  }

  // 1. Not Authenticated: Default to Public Customer-Facing Website (with Staff Login option)
  if (!isAuthenticated) {
    if (showStaffLogin) {
      return <Login onBackToWebsite={goToStore} />;
    }
    return (
      <PublicStorefront
        onOpenLogin={goToLogin}
        onGoToDashboard={() => {}}
      />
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
        <PublicStorefront
          onOpenLogin={() => {}}
          onGoToDashboard={() => navigate(currentView)}
        />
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
        return <Products onNavigate={navigate} />;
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
        return (
          <PhasePlaceholder
            viewId={currentView}
            onBackToDashboard={() => navigate('dashboard')}
          />
        );
    }
  };

  return (
    <div className="flex h-screen min-h-[100dvh] w-full bg-stone-100 text-stone-900 font-sans overflow-x-hidden md:overflow-hidden relative">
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
        <main
          key={user?.id ?? 'guest'}
          className="flex-1 flex flex-col min-h-0 md:overflow-hidden overflow-y-auto touch-scroll"
        >
          {renderCurrentView()}
        </main>
      </div>
    </div>
  );
};

export default function App() {
  return (
    <AuthProvider>
      <SettingsProvider>
        <MainLayout />
      </SettingsProvider>
    </AuthProvider>
  );
}
