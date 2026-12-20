import React, { createContext, useContext, useState, useEffect } from 'react';
import { User, Branch } from '../types';
import { apiRequest, TOKEN_KEY, SESSION_EXPIRED_EVENT, SESSION_EXPIRED_KEY } from '../services/api';

interface AuthContextType {
  user: User | null;
  token: string | null;
  branches: Branch[];
  currentBranch: Branch | null;
  isAuthenticated: boolean;
  isLoading: boolean;
  login: (username: string, password: string) => Promise<{ success: boolean; message?: string; http_status?: number }>;
  logout: () => Promise<void>;
  switchBranch: (branchId: number) => Promise<boolean>;
  refreshBranches: () => Promise<void>;
}

const AuthContext = createContext<AuthContextType | undefined>(undefined);

export const AuthProvider: React.FC<{ children: React.ReactNode }> = ({ children }) => {
  const [user, setUser] = useState<User | null>(null);
  const [token, setToken] = useState<string | null>(() => localStorage.getItem(TOKEN_KEY));
  const [branches, setBranches] = useState<Branch[]>([]);
  const [isLoading, setIsLoading] = useState<boolean>(true);

  const fetchBranches = async () => {
    try {
      const res = await apiRequest<Branch[]>('/api/branches');
      if (res.success && res.data) {
        setBranches(res.data);
      }
    } catch (e) {
      console.error('Failed to load branches:', e);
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

  const login = async (username: string, password: string) => {
    // Do NOT set global isLoading here: App.tsx swaps the whole screen for a
    // spinner while isLoading, which unmounts the Login form and wipes its
    // error message state before the user can see why sign-in failed.
    // isLoading is only for the initial session check on mount.
    const res = await apiRequest<{ token: string; user: User }>('/api/auth/login', {
      method: 'POST',
      body: JSON.stringify({ username, password }),
    });

    if (res.success && res.data) {
      try {
        sessionStorage.removeItem(SESSION_EXPIRED_KEY);
      } catch (_) {}
      localStorage.setItem(TOKEN_KEY, res.data.token);
      setToken(res.data.token);
      setUser(res.data.user);
      fetchBranches();
      return { success: true, message: res.message || 'Login successful. Welcome back!', http_status: res.http_status };
    }

    return { success: false, message: res.message, http_status: res.http_status };
  };

  const clearSession = () => {
    localStorage.removeItem(TOKEN_KEY);
    setToken(null);
    setUser(null);
    setBranches([]);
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
    code: user.branch_code || 'BR-01',
    is_main: user.branch_id === 1,
    status: 'ACTIVE',
  } as Branch : null);

  return (
    <AuthContext.Provider
      value={{
        user,
        token,
        branches,
        currentBranch,
        isAuthenticated: !!user,
        isLoading,
        login,
        logout,
        switchBranch,
        refreshBranches: fetchBranches,
      }}
    >
      {children}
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
