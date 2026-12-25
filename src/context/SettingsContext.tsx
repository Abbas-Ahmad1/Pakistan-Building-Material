import React, { createContext, useContext, useState, useEffect } from 'react';
import { StoreSettings } from '../types';
import { useAuth } from './AuthContext';
import { apiRequest } from '../services/api';
import { formatMoney } from '../utils/format';

// Neutral defaults only: real shop identity (name/owner/address/phone)
// comes from the settings table after login, never hard-coded here.
const defaultSettings: StoreSettings = {
  store_name: 'Store',
  owner_name: '',
  tagline: '',
  address: '',
  phone: '',
  phone_primary: '',
  phone_secondary: '',
  whatsapp: '',
  email: '',
  currency: 'Rs.',
  invoice_prefix: 'INV-',
  tax_rate: 0,
  default_discount: 0,
  low_stock_threshold: 10,
  zakat_rate: 2.5,
  allow_negative_stock: 'false',
  store_logo: '',
  silver_rate_per_gram: 260,
  invoice_footer: 'Goods once sold can be exchanged within 7 days with original invoice.',
};

interface SettingsContextType {
  settings: StoreSettings;
  isLoading: boolean;
  refreshSettings: () => Promise<void>;
  formatCurrency: (amount: number) => string;
}

const SettingsContext = createContext<SettingsContextType | undefined>(undefined);

export const SettingsProvider: React.FC<{ children: React.ReactNode }> = ({ children }) => {
  const { user } = useAuth();
  const [settings, setSettings] = useState<StoreSettings>(defaultSettings);
  const [isLoading, setIsLoading] = useState<boolean>(true);

  // Item 17: logged out, GET /api/settings (skipAuth, so no stale token
  // can 401 it) returns only the safe public identity subset
  // (store_name/owner/address/phones/email/whatsapp). Loading it here means the
  // Login screen and storefront show the real store name instead of the
  // neutral 'Store' placeholder. Logged in, the same endpoint returns
  // the full (role-scoped) settings. Only whitelisted public keys are
  // merged when logged out, so no staff-only value can leak into the
  // logged-out state even if the payload shape changes.
  const PUBLIC_KEYS = ['store_name', 'owner_name', 'address', 'phone', 'phone_primary', 'phone_secondary', 'email', 'whatsapp'];
  const refreshSettings = async () => {
    const res = user
      ? await apiRequest('/api/settings')
      : await apiRequest('/api/settings', { skipAuth: true });
    if (res.success && res.data) {
      const raw: any = { ...res.data };
      const data: any = user
        ? raw
        : Object.fromEntries(PUBLIC_KEYS.filter((k) => raw[k]).map((k) => [k, raw[k]]));
      for (const key of ['tax_rate', 'default_discount', 'low_stock_threshold', 'zakat_rate', 'silver_rate_per_gram']) {
        if (data[key] !== undefined) data[key] = Number(data[key]) || 0;
      }
      setSettings({ ...defaultSettings, ...data });
    }
    setIsLoading(false);
  };

  // (Re)load on login/logout/user change: full settings for the new
  // user, public identity when logged out (previous user's staff
  // settings are dropped first either way).
  useEffect(() => {
    setSettings(defaultSettings);
    refreshSettings();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [user?.id]);

  const formatCurrency = (amount: number = 0): string =>
    `${settings.currency} ${formatMoney(amount)}`;

  return (
    <SettingsContext.Provider
      value={{
        settings,
        isLoading,
        refreshSettings,
        formatCurrency,
      }}
    >
      {children}
    </SettingsContext.Provider>
  );
};

export function useSettings() {
  const context = useContext(SettingsContext);
  if (!context) {
    throw new Error('useSettings must be used within a SettingsProvider');
  }
  return context;
}
