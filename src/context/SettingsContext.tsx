import React, { createContext, useContext, useState, useEffect } from 'react';
import { StoreSettings } from '../types';
import { useAuth } from './AuthContext';
import { apiRequest } from '../services/api';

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
  email: '',
  currency: 'Rs.',
  invoice_prefix: 'INV-',
  tax_rate: 0,
  default_discount: 0,
  low_stock_threshold: 10,
  zakat_rate: 2.5,
  invoice_footer: 'Thank you for your business! Goods once sold can be exchanged within 7 days with original invoice.',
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

  const refreshSettings = async () => {
    const res = await apiRequest('/api/settings');
    if (res.success && res.data) {
      const data: any = { ...res.data };
      for (const key of ['tax_rate', 'default_discount', 'low_stock_threshold', 'zakat_rate']) {
        if (data[key] !== undefined) data[key] = Number(data[key]) || 0;
      }
      setSettings((prev) => ({ ...prev, ...data }));
    }
    setIsLoading(false);
  };

  // Settings endpoint needs auth, so (re)load after login/session restore
  // and whenever the signed-in user changes.
  useEffect(() => {
    if (user) {
      refreshSettings();
    } else {
      setIsLoading(false);
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [user?.id]);

  const formatCurrency = (amount: number = 0): string => {
    return `${settings.currency} ${Number(amount || 0).toLocaleString('en-US', {
      minimumFractionDigits: 0,
      maximumFractionDigits: 2,
    })}`;
  };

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
