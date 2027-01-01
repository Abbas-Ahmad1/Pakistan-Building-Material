import React, { createContext, useContext, useState, useEffect, useRef, useCallback } from 'react';
import { User, Branch } from '../types';
import { apiRequest, TOKEN_KEY, SESSION_EXPIRED_EVENT, SESSION_EXPIRED_KEY } from '../services/api';
import { loginWithPasskey } from '../services/passkey';

interface AuthContextType {
  user: User | null;
  token: string | null;
  branches: Branch[];
  // FE-08: set when the branch list fails to load (branch switching and
  // branch labels would otherwise silently use stale/empty data).
  branchesError: string | null;
  currentBranch: Branch | null;
  isAuthenticated: boolean;
  isLoading: boolean;
  login: (username: string, password: string) => Promise<{ success: boolean; message?: string; http_status?: number }>;
  loginWithFingerprint: () => Promise<{ success: boolean; message?: string; http_status?: number }>;
  logout: () => Promise<void>;
  switchBranch: (branchId: number) => Promise<boolean>;
  refreshBranches: () => Promise<void>;
}

const AuthContext = createContext<AuthContextType | undefined>(undefined);

// Item 7 (idle timeout): a signed-in counter terminal left unattended
// must not stay signed in. 30 minutes without activity signs out, with
// a warning + countdown 2 minutes before. Last-activity is kept in
// localStorage so activity in another tab of the same browser counts,
// and reopening the tab after >30 idle minutes does not revive the
// session. Activity while the warning is up does NOT dismiss it —
// only the explicit "Stay signed in" button does.
const IDLE_LIMIT_MS = 30 * 60 * 1000;
const IDLE_WARN_MS = 28 * 60 * 1000;
const LAST_ACTIVITY_KEY = 'hs_last_activity';

export const AuthProvider: React.FC<{ children: React.ReactNode }> = ({ children }) => {
  const [user, setUser] = useState<User | null>(null);
  const [token, setToken] = useState<string | null>(() => localStorage.getItem(TOKEN_KEY));
  const [branches, setBranches] = useState<Branch[]>([]);
  const [branchesError, setBranchesError] = useState<string | null>(null);
  const [isLoading, setIsLoading] = useState<boolean>(true);
  const [idleSecondsLeft, setIdleSecondsLeft] = useState<number | null>(null);
  const idleWarningRef = useRef(false);
  const lastActivityWriteRef = useRef(0);

  const markActivity = useCallback(() => {
    const now = Date.now();
    // Throttle storage writes (mousemove fires constantly).
    if (now - lastActivityWriteRef.current < 5000) return;
    lastActivityWriteRef.current = now;
    try { localStorage.setItem(LAST_ACTIVITY_KEY, String(now)); } catch (_) {}
  }, []);

  const fetchBranches = async () => {
    try {
      const res = await apiRequest<Branch[]>('/api/branches');
      if (res.success && res.data) {
        setBranches(res.data);
        setBranchesError(null);
      } else {
        setBranchesError(
          res.message ||
            'Branch list could not be loaded. Branch names and switching may be unavailable — please retry.'
        );
      }
    } catch (e) {
      console.error('Failed to load branches:', e);
      setBranchesError(
        'Branch list could not be loaded. Branch names and switching may be unavailable — please retry.'
      );
    }
  };

  // Check existing session on mount
  useEffect(() => {
    async function verifyUserSession() {
      const savedToken = localStorage.getItem(TOKEN_KEY);
      if (!savedToken) {
        setIsLoading(false);
        return;
      }

      const res = await apiRequest<User>('/api/auth/me');
      if (res.success && res.data) {
        // Idle limit already exceeded while the tab was closed.
        const last = Number(localStorage.getItem(LAST_ACTIVITY_KEY) || 0);
        if (last && Date.now() - last > IDLE_LIMIT_MS) {
          try { sessionStorage.setItem(SESSION_EXPIRED_KEY, '1'); } catch (_) {}
          await apiRequest('/api/auth/logout', { method: 'POST' });
          localStorage.removeItem(TOKEN_KEY);
          localStorage.removeItem(LAST_ACTIVITY_KEY);
          setToken(null);
          setUser(null);
          setIsLoading(false);
          return;
        }
        if (!last) markActivity();
        setUser(res.data);
        setToken(savedToken);
        fetchBranches();
      } else {
        localStorage.removeItem(TOKEN_KEY);
        setToken(null);
        setUser(null);
      }
      setIsLoading(false);
    }

    verifyUserSession();
  }, []);

  // Shared by password and fingerprint login: both endpoints return
  // the same token+user payload.
  const applyLoginResponse = (res: {
    success: boolean;
    message?: string;
    http_status?: number;
    data?: { token: string; user: User };
  }) => {
    if (res.success && res.data) {
      try {
        sessionStorage.removeItem(SESSION_EXPIRED_KEY);
      } catch (_) {}
      localStorage.setItem(TOKEN_KEY, res.data.token);
      lastActivityWriteRef.current = 0;
      markActivity();
      setToken(res.data.token);
      setUser(res.data.user);
      fetchBranches();
      return { success: true, message: res.message || 'Login successful. Welcome back!', http_status: res.http_status };
    }
    return { success: false, message: res.message, http_status: res.http_status };
  };

  const login = async (username: string, password: string) => {
    // Do NOT set global isLoading here: App.tsx swaps the whole screen for a
    // spinner while isLoading, which unmounts the Login form and wipes its
    // error message state before the user can see why sign-in failed.
    // isLoading is only for the initial session check on mount.
    const res = await apiRequest<{ token: string; user: User }>('/api/auth/login', {
      method: 'POST',
      body: JSON.stringify({ username, password }),
    });
    return applyLoginResponse(res);
  };

  // ADMIN fingerprint (passkey) login; server refuses cashiers.
  const loginWithFingerprint = async () => {
    const res = await loginWithPasskey();
    return applyLoginResponse(res);
  };

  const clearSession = () => {
    localStorage.removeItem(TOKEN_KEY);
    localStorage.removeItem(LAST_ACTIVITY_KEY);
    idleWarningRef.current = false;
    setIdleSecondsLeft(null);
    setToken(null);
    setUser(null);
    setBranches([]);
    setBranchesError(null);
  };

  // Audit item 20: any authenticated API call returning 401 (expired or
  // revoked session) clears the signed-in user immediately. App then
  // falls back to the public storefront, which sees the session-expired
  // flag set by api.ts and opens the staff login.
  useEffect(() => {
    const onSessionExpired = () => clearSession();
    window.addEventListener(SESSION_EXPIRED_EVENT, onSessionExpired);
    return () => window.removeEventListener(SESSION_EXPIRED_EVENT, onSessionExpired);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  const logout = async () => {
    await apiRequest('/api/auth/logout', { method: 'POST' });
    clearSession();
  };

  const staySignedIn = () => {
    idleWarningRef.current = false;
    setIdleSecondsLeft(null);
    lastActivityWriteRef.current = 0;
    markActivity();
  };

  // Idle watcher: activity listeners + 1s tick while signed in.
  useEffect(() => {
    if (!user) return;
    markActivity();
    const onActivity = () => {
      if (!idleWarningRef.current) markActivity();
    };
    const events: (keyof WindowEventMap)[] = ['pointerdown', 'keydown', 'touchstart', 'mousemove', 'wheel'];
    events.forEach((e) => window.addEventListener(e, onActivity, { passive: true }));
    const tick = window.setInterval(() => {
      const last = Number(localStorage.getItem(LAST_ACTIVITY_KEY) || Date.now());
      const idleFor = Date.now() - last;
      if (idleFor >= IDLE_LIMIT_MS) {
        window.clearInterval(tick);
        // Route to staff login (same flag as a 401 expiry) so the
        // cashier sees sign-in, not the public storefront.
        try { sessionStorage.setItem(SESSION_EXPIRED_KEY, '1'); } catch (_) {}
        void logout();
      } else if (idleFor >= IDLE_WARN_MS) {
        idleWarningRef.current = true;
        setIdleSecondsLeft(Math.max(0, Math.ceil((IDLE_LIMIT_MS - idleFor) / 1000)));
      } else if (idleWarningRef.current) {
        // Activity in another tab reset the clock.
        idleWarningRef.current = false;
        setIdleSecondsLeft(null);
      }
    }, 1000);
    return () => {
      events.forEach((e) => window.removeEventListener(e, onActivity));
      window.clearInterval(tick);
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [user?.id]);

  const switchBranch = async (branchId: number) => {
    try {
      const res = await apiRequest<{ branch_id: number; branch_name: string; branch_code: string }>('/api/auth/switch-branch', {
        method: 'POST',
        body: JSON.stringify({ branch_id: branchId }),
      });
      if (res.success && res.data && user) {
        setUser({
          ...user,
          branch_id: res.data.branch_id,
          branch_name: res.data.branch_name,
          branch_code: res.data.branch_code,
        });
        return true;
      }
      return false;
    } catch (err) {
      console.error('Failed to switch branch:', err);
      return false;
    }
  };

  const currentBranch = branches.find((b) => b.id === user?.branch_id) || (user?.branch_id ? {
    id: user.branch_id,
    name: user.branch_name || 'Current Branch',
    code: user.branch_code || '',
    is_main: user.branch_id === 1,
    status: 'ACTIVE',
  } as Branch : null);

  return (
    <AuthContext.Provider
      value={{
        user,
        token,
        branches,
        branchesError,
        currentBranch,
        isAuthenticated: !!user,
        isLoading,
        login,
        loginWithFingerprint,
        logout,
        switchBranch,
        refreshBranches: fetchBranches,
      }}
    >
      {children}
      {user && idleSecondsLeft !== null && (
        <div className="fixed inset-0 z-[100] bg-stone-950/60 flex items-center justify-center p-4" role="alertdialog" aria-modal="true" aria-label="Session timeout warning">
          <div className="bg-white rounded-2xl shadow-xl border border-stone-200 max-w-sm w-full p-6 text-center space-y-3">
            <h2 className="text-base font-black text-stone-900">Still there?</h2>
            <p className="text-xs text-stone-600 leading-relaxed">
              For security this terminal signs out after 30 minutes without activity.
              You will be signed out in{' '}
              <strong className="text-stone-900">
                {Math.floor(idleSecondsLeft / 60)}:{String(idleSecondsLeft % 60).padStart(2, '0')}
              </strong>
              . Any unsaved form on screen will be lost.
            </p>
            <div className="flex gap-2 pt-1">
              <button type="button" onClick={staySignedIn} autoFocus className="flex-1 px-4 py-2.5 bg-amber-700 hover:bg-amber-800 text-white rounded-lg text-xs font-bold shadow-xs transition-colors">
                Stay signed in
              </button>
              <button type="button" onClick={() => void logout()} className="flex-1 px-4 py-2.5 bg-white border border-stone-300 hover:bg-stone-50 text-stone-700 rounded-lg text-xs font-bold transition-colors">
                Sign out now
              </button>
            </div>
          </div>
        </div>
      )}
    </AuthContext.Provider>
  );
};

export function useAuth() {
  const context = useContext(AuthContext);
  if (!context) {
    throw new Error('useAuth must be used within an AuthProvider');
  }
  return context;
}
