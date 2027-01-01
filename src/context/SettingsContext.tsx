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
  // No hard-coded silver rate (FE-10): 0 until settings load; the Zakat
  // screen reads the real rate from its API and blocks saving without one.
  silver_rate_per_gram: 0,
  invoice_footer: '',
};

interface SettingsContextType {
  settings: StoreSettings;
  isLoading: boolean;
  // FE-08: set when the settings fetch fails, so the staff layout can
  // show it instead of silently running on placeholder defaults.
  settingsError: string | null;
  refreshSettings: () => Promise<void>;
  formatCurrency: (amount: number) => string;
}

const SettingsContext = createContext<SettingsContextType | undefined>(undefined);

export const SettingsProvider: React.FC<{ children: React.ReactNode }> = ({ children }) => {
  const { user } = useAuth();
  const [settings, setSettings] = useState<StoreSettings>(defaultSettings);
  const [isLoading, setIsLoading] = useState<boolean>(true);
  const [settingsError, setSettingsError] = useState<string | null>(null);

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
      let data: any = user
        ? raw
        : Object.fromEntries(PUBLIC_KEYS.filter((k) => raw[k]).map((k) => [k, raw[k]]));
      if (user) {
        // F-10: the authenticated settings payload for a cashier
        // omits owner_name/email, so cashier-printed bills showed a
        // blank "Proprietor:" / "Email:". Those fields are public
        // storefront identity, so fill any blanks from the public
        // (skipAuth) payload; authenticated values always win.
        try {
          const pub = await apiRequest('/api/settings', { skipAuth: true });
          if (pub.success && pub.data) {
            const filled: any = { ...data };
            for (const k of PUBLIC_KEYS) {
              if (!filled[k] && (pub.data as any)[k]) filled[k] = (pub.data as any)[k];
            }
            data = filled;
          }
        } catch {
          // Public identity is a print-header nicety; the
          // authenticated settings above still stand on their own.
        }
      }
      for (const key of ['tax_rate', 'default_discount', 'low_stock_threshold', 'zakat_rate', 'silver_rate_per_gram']) {
        if (data[key] !== undefined) data[key] = Number(data[key]) || 0;
      }
      setSettings({ ...defaultSettings, ...data });
      setSettingsError(null);
    } else {
      setSettingsError(
        res.message ||
          'Store settings could not be loaded. Names, phones and rates on screen may be placeholders — please retry.'
      );
    }
    setIsLoading(false);
  };

  // (Re)load on login/logout/user change: full settings for the new
  // user, public identity when logged out (previous user's staff
  // settings are dropped first either way).
  useEffect(() => {
    setSettings(defaultSettings);
    setSettingsError(null);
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
        settingsError,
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
