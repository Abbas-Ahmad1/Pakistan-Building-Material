import React, { useState, useEffect } from 'react';
import { useSettings } from '../context/SettingsContext';
import { useAuth } from '../context/AuthContext';
import { apiRequest } from '../services/api';
import { FingerprintLoginSection } from '../components/common/FingerprintLoginSection';
import {
  BranchOption,
  fetchManagedUsers,
  roleIdForUser,
  assignableBranches,
  validateUserEdit,
  updateUserCredentials,
} from '../services/users';
import {
  ArrowLeft,
  Save,
  CheckCircle2,
  AlertCircle,
  ShieldCheck,
  User as UserIcon,
  Key,
  Eye,
  EyeOff,
} from 'lucide-react';

interface SettingsViewProps {
  onBack: () => void;
}

interface UserEditState {
  id: number;
  name: string;
  username: string;
  email: string;
  role: string;
  role_id: number;
  branch_id: number;
  status: string;
  newPassword: string;
  confirmPassword: string;
  showPassword: boolean;
  isSaving: boolean;
  feedback: { type: 'success' | 'error'; text: string } | null;
}

export const SettingsView: React.FC<SettingsViewProps> = ({ onBack }) => {
  const { refreshSettings } = useSettings();
  const { user, currentBranch } = useAuth();
  const defaultBranchId = user?.branch_id || currentBranch?.id || 1;
  // Audit item 14: the form is NEVER seeded from context defaults. It
  // starts empty and disabled, and is initialized only from the settings
  // actually loaded from the database below — so Save can never overwrite
  // real store settings with placeholder/default values.
  const [formData, setFormData] = useState<any>({
    store_name: '',
    owner_name: '',
    tagline: '',
    currency: '',
    address: '',
    phone: '',
    phone_primary: '',
    phone_secondary: '',
    email: '',
    store_logo: '',
    tax_rate: '',
    default_discount: '',
    allow_negative_stock: 'false',
    inventory_costing_method: '',
    invoice_prefix: '',
    low_stock_threshold: '',
    zakat_rate: '',
    silver_rate_per_gram: '',
    invoice_footer: '',
  });
  const [settingsLoaded, setSettingsLoaded] = useState(false);
  const [settingsLoadError, setSettingsLoadError] = useState<string | null>(null);
  const [isSaving, setIsSaving] = useState(false);
  const [message, setMessage] = useState<{ type: 'success' | 'error'; text: string } | null>(null);

  // User credentials management
  const [userStates, setUserStates] = useState<{ [id: number]: UserEditState }>({});
  const [branches, setBranches] = useState<BranchOption[]>([]);
  const [loadingUsers, setLoadingUsers] = useState(false);
  const [usersError, setUsersError] = useState<string | null>(null);

  const fetchUsers = async () => {
    setLoadingUsers(true);
    const { users: loadedUsers, branches: loadedBranches, usersError, branchesError } =
      await fetchManagedUsers();
    if (loadedUsers) {
      const initialStates: { [id: number]: UserEditState } = {};
      loadedUsers.forEach((u) => {
        initialStates[u.id] = {
          id: u.id,
          name: u.name,
          username: u.username,
          email: u.email || '',
          role: u.role,
          role_id: roleIdForUser(u),
          branch_id: Number(u.branch_id) || defaultBranchId,
          status: u.status || 'active',
          newPassword: '',
          confirmPassword: '',
          showPassword: false,
          isSaving: false,
          feedback: null,
        };
      });
      setUserStates(initialStates);
    }
    if (loadedBranches) setBranches(loadedBranches);
    // FE-08: a branches failure is shown too (it was silently dropped,
    // leaving an empty Assigned Branch dropdown with no explanation).
    setUsersError(usersError || branchesError);
    setLoadingUsers(false);
  };

  const loadSettings = async () => {
    setSettingsLoaded(false);
    setSettingsLoadError(null);
    const res = await apiRequest('/api/settings');
    if (res.success && res.data && typeof res.data === 'object') {
      // Initialize ONLY from loaded database values; keys missing in the
      // database stay empty for the admin to fill, never defaulted.
      setFormData((prev: any) => {
        const next: any = { ...prev };
        for (const key of Object.keys(next)) next[key] = '';
        const merged = { ...next, ...res.data };
        merged.allow_negative_stock =
          merged.allow_negative_stock === true ||
          merged.allow_negative_stock === 'true' ||
          merged.allow_negative_stock === 1 ||
          merged.allow_negative_stock === '1'
            ? 'true'
            : 'false';
        return merged;
      });
      setSettingsLoaded(true);
    } else {
      setSettingsLoadError(
        res.message || 'Store settings could not be loaded. Saving is disabled until they load.'
      );
    }
  };

  useEffect(() => {
    loadSettings();
    fetchUsers();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  const handleUserInputChange = (userId: number, field: keyof UserEditState, value: any) => {
    setUserStates((prev) => ({
      ...prev,
      [userId]: {
        ...prev[userId],
        [field]: value,
        feedback: null, // Clear feedback on input change
      },
    }));
  };

  const handleUpdateUserCredentials = async (userId: number) => {
    const uState = userStates[userId];
    if (!uState) return;

    const fields = {
      name: uState.name,
      email: uState.email,
      role_id: uState.role_id,
      branch_id: uState.branch_id,
      status: uState.status,
      password: uState.newPassword,
      confirmPassword: uState.confirmPassword,
    };
    const validationError = validateUserEdit(fields);
    if (validationError) {
      setUserStates((prev) => ({
        ...prev,
        [userId]: { ...prev[userId], feedback: { type: 'error', text: validationError } },
      }));
      return;
    }

    setUserStates((prev) => ({
      ...prev,
      [userId]: { ...prev[userId], isSaving: true, feedback: null },
    }));

    const res = await updateUserCredentials(uState.id, fields);
    if (res.success) {
      setUserStates((prev) => ({
        ...prev,
        [userId]: {
          ...prev[userId],
          isSaving: false,
          newPassword: '',
          confirmPassword: '',
          feedback: {
            type: 'success',
            text:
              res.message ||
              `Credentials for ${uState.role} (${uState.username}) saved successfully! ${
                uState.newPassword ? 'New password is now active.' : 'Details updated.'
              }`,
          },
        },
      }));
    } else {
      setUserStates((prev) => ({
        ...prev,
        [userId]: {
          ...prev[userId],
          isSaving: false,
          feedback: { type: 'error', text: res.message || 'Failed to update credentials.' },
        },
      }));
    }
  };

  const handleChange = (e: React.ChangeEvent<HTMLInputElement | HTMLTextAreaElement | HTMLSelectElement>) => {
    const { name, value } = e.target;
    setFormData((prev) => ({ ...prev, [name]: value }));
  };

  const handleSave = async (e: React.FormEvent) => {
    e.preventDefault();
    // Hard guard (in addition to the disabled button/fieldset): never
    // POST settings that were not loaded from the database first.
    if (!settingsLoaded) {
      setMessage({
        type: 'error',
        text: 'Settings have not loaded yet — saving is disabled so real values are not overwritten.',
      });
      return;
    }
    // Client-side checks mirroring the backend whitelist validation,
    // so a bad value is caught here with a clear message.
    for (const [key, label] of [
      ['tax_rate', 'Tax rate'],
      ['default_discount', 'Default discount'],
    ] as const) {
      const raw = String(formData[key] ?? '').trim();
      if (raw !== '' && (!Number.isFinite(Number(raw)) || Number(raw) < 0 || Number(raw) > 100)) {
        setMessage({ type: 'error', text: `${label} must be between 0 and 100.` });
        return;
      }
    }
    const logo = String(formData.store_logo ?? '').trim();
    if (logo !== '' && !/^(https?:\/\/|\/)/i.test(logo)) {
      setMessage({
        type: 'error',
        text: 'Store logo must be a full http(s) link or a site path starting with / (or leave it empty).',
      });
      return;
    }

    setIsSaving(true);
    setMessage(null);

    // Send ONLY backend-whitelisted keys: echoing back an unknown key
    // loaded from the database would 422 the whole save.
    const WHITELIST = [
      'store_name', 'owner_name', 'tagline', 'store_logo', 'address',
      'phone', 'phone_primary', 'phone_secondary', 'email', 'currency',
      'invoice_prefix', 'invoice_footer', 'tax_rate', 'default_discount',
      'low_stock_threshold', 'zakat_rate', 'silver_rate_per_gram',
      'allow_negative_stock', 'inventory_costing_method',
    ];
    const payload: Record<string, any> = {};
    for (const key of WHITELIST) {
      if (formData[key] !== undefined) payload[key] = formData[key];
    }
    if (!['FIFO', 'WEIGHTED_AVERAGE', 'AVCO'].includes(String(payload.inventory_costing_method || ''))) {
      delete payload.inventory_costing_method;
    }
    payload.allow_negative_stock =
      formData.allow_negative_stock === true ||
      formData.allow_negative_stock === 'true' ||
      formData.allow_negative_stock === 1 ||
      formData.allow_negative_stock === '1'
        ? 'true'
        : 'false';

    const res = await apiRequest('/api/settings', {
      method: 'POST',
      body: JSON.stringify(payload),
    });

    if (res.success) {
      await refreshSettings();
      setMessage({ type: 'success', text: 'Store settings updated successfully in the database.' });
    } else {
      setMessage({ type: 'error', text: res.message || 'Failed to update settings.' });
    }
    setIsSaving(false);
  };

  return (
    <div className="flex-1 p-3 sm:p-6 lg:p-8 bg-stone-50 overflow-y-auto">
      <div className="max-w-4xl mx-auto space-y-6">
        <button
          type="button"
          onClick={onBack}
          className="inline-flex items-center space-x-1 text-xs font-semibold text-stone-600 hover:text-stone-900 transition-colors"
        >
          <ArrowLeft className="w-4 h-4" />
          <span>Back to Dashboard</span>
        </button>

        <div className="flex items-center justify-between">
          <div>
            <h1 className="text-xl font-bold text-stone-900">Store Profile & Global Settings</h1>
            <p className="text-xs text-stone-500 mt-0.5">
              General business configuration, invoice defaults, and user passwords/credentials
            </p>
          </div>
        </div>

        {message && (
          <div
            className={`p-3.5 rounded-lg text-xs flex items-center space-x-2.5 ${
              message.type === 'success'
                ? 'bg-emerald-50 text-emerald-800 border border-emerald-200'
                : 'bg-red-50 text-red-800 border border-red-200'
            }`}
          >
            {message.type === 'success' ? (
              <CheckCircle2 className="w-4 h-4 text-emerald-600 shrink-0" />
            ) : (
              <AlertCircle className="w-4 h-4 text-red-600 shrink-0" />
            )}
            <span>{message.text}</span>
          </div>
        )}

        {/* SECTION 1: Store Business Configuration */}
        <form onSubmit={handleSave} className="bg-white rounded-xl border border-stone-200 p-6 shadow-xs space-y-6">
          <div className="border-b border-stone-100 pb-3">
            <h2 className="text-sm font-bold text-stone-800">Shop Profile & Printing Details</h2>
            <p className="text-xs text-stone-500">Information printed on invoices and sales receipts</p>
          </div>

          {!settingsLoaded && !settingsLoadError && (
            <div className="p-3 rounded-lg bg-stone-50 border border-stone-200 text-xs font-semibold text-stone-600">
              Loading saved store settings… fields unlock once your real settings are loaded.
            </div>
          )}
          {settingsLoadError && (
            <div className="p-3 rounded-lg bg-red-50 border border-red-200 text-xs font-semibold text-red-800 flex items-center justify-between gap-3">
              <span>{settingsLoadError}</span>
              <button
                type="button"
                onClick={loadSettings}
                className="shrink-0 px-3 py-1.5 bg-red-700 hover:bg-red-800 text-white rounded-lg text-xs font-bold"
              >
                Retry
              </button>
            </div>
          )}

          <fieldset disabled={!settingsLoaded || isSaving} className="min-w-0 border-0 p-0 m-0">
          <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
            <div>
              <label className="block text-xs font-semibold text-stone-700 uppercase tracking-wider mb-1">
                Store Business Name
              </label>
              <input
                type="text"
                name="store_name"
                value={formData.store_name}
                onChange={handleChange}
                required
                className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs focus:ring-2 focus:ring-amber-600 focus:outline-none"
              />
            </div>

            <div>
              <label className="block text-xs font-semibold text-stone-700 uppercase tracking-wider mb-1">
                Owner / Proprietor Name
              </label>
              <input
                type="text"
                name="owner_name"
                value={formData.owner_name || ''}
                onChange={handleChange}
                placeholder="e.g. Imtayaz Ali"
                className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs focus:ring-2 focus:ring-amber-600 focus:outline-none font-bold text-stone-900"
              />
            </div>

            <div>
              <label className="block text-xs font-semibold text-stone-700 uppercase tracking-wider mb-1">
                Store Tagline / Subtitle
              </label>
              <input
                type="text"
                name="tagline"
                value={formData.tagline || ''}
                onChange={handleChange}
                placeholder="e.g. Wholesale & Retail Hardware, Sanitary, Building Materials & Paints"
                className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs focus:ring-2 focus:ring-amber-600 focus:outline-none"
              />
            </div>

            <div>
              <label className="block text-xs font-semibold text-stone-700 uppercase tracking-wider mb-1">
                Currency Symbol
              </label>
              <input
                type="text"
                name="currency"
                value={formData.currency}
                onChange={handleChange}
                required
                className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs focus:ring-2 focus:ring-amber-600 focus:outline-none"
              />
            </div>

            <div className="md:col-span-2">
              <label className="block text-xs font-semibold text-stone-700 uppercase tracking-wider mb-1">
                Shop Address (Printed on Invoices)
              </label>
              <input
                type="text"
                name="address"
                value={formData.address}
                onChange={handleChange}
                required
                className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs focus:ring-2 focus:ring-amber-600 focus:outline-none"
              />
            </div>

            <div>
              <label className="block text-xs font-semibold text-stone-700 uppercase tracking-wider mb-1">
                Contact Phone(s)
              </label>
              <input
                type="text"
                name="phone"
                value={formData.phone}
                onChange={handleChange}
                required
                className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs focus:ring-2 focus:ring-amber-600 focus:outline-none"
              />
            </div>

            <div>
              <label className="block text-xs font-semibold text-stone-700 uppercase tracking-wider mb-1">
                Primary Phone / WhatsApp
              </label>
              <input
                type="text"
                inputMode="tel"
                name="phone_primary"
                value={formData.phone_primary || ''}
                onChange={handleChange}
                placeholder="e.g. 0300 1234567 (storefront WhatsApp button uses this)"
                className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs focus:ring-2 focus:ring-amber-600 focus:outline-none"
              />
            </div>

            <div>
              <label className="block text-xs font-semibold text-stone-700 uppercase tracking-wider mb-1">
                Secondary Phone
              </label>
              <input
                type="text"
                inputMode="tel"
                name="phone_secondary"
                value={formData.phone_secondary || ''}
                onChange={handleChange}
                placeholder="Optional second contact number"
                className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs focus:ring-2 focus:ring-amber-600 focus:outline-none" aria-label="Optional second contact number" />
            </div>

            <div className="md:col-span-2">
              <label className="block text-xs font-semibold text-stone-700 uppercase tracking-wider mb-1">
                Store Logo (image link or site path)
              </label>
              <div className="flex items-center space-x-2">
                <input
                  type="text"
                  inputMode="url"
                  name="store_logo"
                  value={formData.store_logo || ''}
                  onChange={handleChange}
                  placeholder="https://.../logo.png or /uploads/logo.png (empty = no logo)"
                  className="flex-1 px-3 py-2 border border-stone-300 rounded-lg text-xs focus:ring-2 focus:ring-amber-600 focus:outline-none" aria-label="https:///logo.png or /uploads/logo.png (empty = no logo)" />
                {formData.store_logo && (
                  <img
                    src={formData.store_logo}
                    alt="Store logo preview"
                    className="w-9 h-9 rounded-lg border border-stone-300 object-contain bg-stone-50 shrink-0"
                    onError={(e) => {
                      (e.target as HTMLElement).style.display = 'none';
                    }}
                  />
                )}
              </div>
            </div>

            <div>
              <label className="block text-xs font-semibold text-stone-700 uppercase tracking-wider mb-1">
                Official Email
              </label>
              <input
                type="email"
                name="email"
                value={formData.email}
                onChange={handleChange}
                required
                className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs focus:ring-2 focus:ring-amber-600 focus:outline-none"
              />
            </div>

            <div>
              <label className="block text-xs font-semibold text-stone-700 uppercase tracking-wider mb-1">
                Invoice Number Prefix
              </label>
              <input
                type="text"
                name="invoice_prefix"
                value={formData.invoice_prefix}
                onChange={handleChange}
                required
                className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs focus:ring-2 focus:ring-amber-600 focus:outline-none"
              />
            </div>

            <div>
              <label className="block text-xs font-semibold text-stone-700 uppercase tracking-wider mb-1">
                Default Low-Stock Safety Threshold
              </label>
              <input
                type="number"
                name="low_stock_threshold"
                value={formData.low_stock_threshold}
                onChange={handleChange}
                required
                min="1"
                className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs focus:ring-2 focus:ring-amber-600 focus:outline-none"
              />
            </div>

            <div>
              <label className="block text-xs font-semibold text-stone-700 uppercase tracking-wider mb-1">
                Annual Business Zakat Rate (%)
              </label>
              <input
                type="number"
                step="0.1"
                name="zakat_rate"
                value={formData.zakat_rate}
                onChange={handleChange}
                required
                className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs focus:ring-2 focus:ring-amber-600 focus:outline-none"
              />
            </div>

            <div>
              <label className="block text-xs font-semibold text-stone-700 uppercase tracking-wider mb-1">
                Silver Rate for Zakat Nisab (Rs. / gram)
              </label>
              <input
                type="number"
                step="0.01"
                min="0"
                name="silver_rate_per_gram"
                value={formData.silver_rate_per_gram}
                onChange={handleChange}
                placeholder="e.g. 260"
                className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs focus:ring-2 focus:ring-amber-600 focus:outline-none"
              />
            </div>

            <div>
              <label className="block text-xs font-semibold text-stone-700 uppercase tracking-wider mb-1">
                Tax Rate (% — included in price)
              </label>
              <input
                type="number"
                step="0.01"
                min="0"
                max="100"
                name="tax_rate"
                value={formData.tax_rate ?? ''}
                onChange={handleChange}
                placeholder="0 = no tax shown"
                className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs focus:ring-2 focus:ring-amber-600 focus:outline-none" aria-label="0 = no tax shown" />
            </div>

            <div>
              <label className="block text-xs font-semibold text-stone-700 uppercase tracking-wider mb-1">
                Default Discount (%)
              </label>
              <input
                type="number"
                step="0.01"
                min="0"
                max="100"
                name="default_discount"
                value={formData.default_discount ?? ''}
                onChange={handleChange}
                placeholder="0 = none"
                className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs focus:ring-2 focus:ring-amber-600 focus:outline-none" aria-label="0 = none" />
            </div>

            <div className="md:col-span-2">
              <label className="block text-xs font-semibold text-stone-700 uppercase tracking-wider mb-1">
                Allow Negative Stock (bill without stock)
              </label>
              <select
                name="allow_negative_stock"
                value={formData.allow_negative_stock === 'true' ? 'true' : 'false'}
                onChange={handleChange}
                className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs bg-white focus:ring-2 focus:ring-amber-600 focus:outline-none"
              >
                <option value="false">No — block billing when stock is insufficient (recommended)</option>
                <option value="true">Yes — allow billing beyond available stock</option>
              </select>
              {formData.allow_negative_stock === 'true' && (
                <p className="text-[11px] font-semibold text-amber-800 mt-1">
                  Warning: stock can go below zero. Only enable this if the physical
                  register is ahead of the system stock.
                </p>
              )}
            </div>

            <div className="md:col-span-2">
              <label className="block text-xs font-semibold text-stone-700 uppercase tracking-wider mb-1">
                Inventory Costing Method
              </label>
              <select
                name="inventory_costing_method"
                value={['FIFO', 'WEIGHTED_AVERAGE', 'AVCO'].includes(formData.inventory_costing_method) ? formData.inventory_costing_method : ''}
                onChange={handleChange}
                className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs bg-white focus:ring-2 focus:ring-amber-600 focus:outline-none"
              >
                <option value="">Not set — keep current server setting</option>
                <option value="FIFO">FIFO — oldest stock batch cost first</option>
                <option value="WEIGHTED_AVERAGE">Weighted Average — average cost of stock on hand</option>
                <option value="AVCO">AVCO — average cost (same calculation as Weighted Average)</option>
              </select>
              <p className="text-[11px] text-stone-500 mt-1">
                Decides how cost of goods sold is worked out on new bills. Changing it does not
                rewrite old bills. If unsure, keep FIFO.
              </p>
            </div>

            <div className="md:col-span-2">
              <label className="block text-xs font-semibold text-stone-700 uppercase tracking-wider mb-1">
                Invoice Footer Notice
              </label>
              <textarea
                name="invoice_footer"
                rows={3}
                value={formData.invoice_footer}
                onChange={handleChange}
                className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs focus:ring-2 focus:ring-amber-600 focus:outline-none"
              />
            </div>
          </div>

          </fieldset>

          <div className="flex justify-end pt-4 border-t border-stone-200">
            <button
              type="submit"
              disabled={!settingsLoaded || isSaving}
              className="flex items-center space-x-2 px-5 py-2.5 bg-amber-800 hover:bg-amber-900 text-white rounded-lg text-xs font-semibold shadow-xs transition-colors disabled:opacity-50"
            >
              <Save className="w-4 h-4" />
              <span>{isSaving ? 'Saving Profile...' : settingsLoaded ? 'Save Store Profile' : 'Loading Settings…'}</span>
            </button>
          </div>
        </form>

        {/* Fingerprint login: ADMIN own device only, never cashiers */}
        {user?.role === 'ADMIN' && <FingerprintLoginSection />}

        {/* SECTION 2: User Passwords & Credentials Management (Admin & Cashier) */}
        <div className="bg-white rounded-xl border border-stone-200 p-6 shadow-xs space-y-6">
          <div className="border-b border-stone-100 pb-3 flex items-center justify-between">
            <div>
              <div className="flex items-center space-x-2">
                <Key className="w-4 h-4 text-amber-800" />
                <h2 className="text-sm font-bold text-stone-900">
                  Password & Security Settings (Admin & Cashier)
                </h2>
              </div>
              <p className="text-xs text-stone-500 mt-0.5">
                Change Admin and Cashier passwords and branch assignments here. Usernames cannot be changed.
              </p>
            </div>
            <span className="text-[11px] font-medium text-stone-500 bg-stone-100 px-2.5 py-1 rounded-full border border-stone-200">
              Admin Protected
            </span>
          </div>

          {usersError && (
            <div className="p-3 bg-red-50 border border-red-200 rounded-lg text-xs text-red-700 flex items-center space-x-2">
              <AlertCircle className="w-4 h-4 text-red-600 shrink-0" />
              <span>{usersError}</span>
            </div>
          )}

          {loadingUsers ? (
            <div className="py-6 text-center text-xs text-stone-400">Loading user accounts...</div>
          ) : (
            <div className="grid grid-cols-1 md:grid-cols-2 gap-6">
              {(Object.values(userStates) as UserEditState[]).map((u) => {
                const isAdmin = u.role === 'ADMIN';
                return (
                  <div
                    key={u.id}
                    className={`rounded-xl border p-5 flex flex-col justify-between ${
                      isAdmin
                        ? 'border-amber-200 bg-amber-50/20 shadow-xs'
                        : 'border-stone-200 bg-stone-50/20 shadow-xs'
                    }`}
                  >
                    <div className="space-y-4">
                      {/* Header */}
                      <div className="flex items-center justify-between">
                        <div className="flex items-center space-x-2.5">
                          <div
                            className={`w-9 h-9 rounded-xl flex items-center justify-center font-bold ${
                              isAdmin ? 'bg-amber-100 text-amber-900' : 'bg-stone-100 text-stone-900'
                            }`}
                          >
                            {isAdmin ? <ShieldCheck className="w-5 h-5" /> : <UserIcon className="w-5 h-5" />}
                          </div>
                          <div>
                            <div className="text-xs font-bold text-stone-900">{u.name}</div>
                            <span
                              className={`inline-block text-[11px] font-extrabold uppercase px-1.5 py-0.5 rounded tracking-wide ${
                                isAdmin ? 'bg-amber-100 text-amber-900' : 'bg-stone-100 text-stone-900'
                              }`}
                            >
                              {u.role === 'ADMIN' ? 'Owner / Full Admin' : 'Cashier / POS Terminal'}
                            </span>
                          </div>
                        </div>
                      </div>

                      {/* Feedback Message */}
                      {u.feedback && (
                        <div
                          className={`p-2.5 rounded-lg text-xs flex items-center space-x-2 ${
                            u.feedback.type === 'success'
                              ? 'bg-emerald-100/90 text-emerald-900 border border-emerald-300'
                              : 'bg-red-100/90 text-red-900 border border-red-300'
                          }`}
                        >
                          {u.feedback.type === 'success' ? (
                            <CheckCircle2 className="w-3.5 h-3.5 text-emerald-700 shrink-0" />
                          ) : (
                            <AlertCircle className="w-3.5 h-3.5 text-red-700 shrink-0" />
                          )}
                          <span className="font-medium text-[11px]">{u.feedback.text}</span>
                        </div>
                      )}

                      {/* Inputs */}
                      <div className="space-y-3">
                        <div>
                          <label className="block text-[11px] font-semibold text-stone-700 uppercase tracking-wider mb-1">
                            Full Name / Title
                          </label>
                          <input
                            type="text"
                            value={u.name}
                            onChange={(e) => handleUserInputChange(u.id, 'name', e.target.value)}
                            className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs bg-white focus:ring-2 focus:ring-amber-600 focus:outline-none font-medium"
                            placeholder="Full Name"
                          />
                        </div>

                        <div>
                          <label className="block text-[11px] font-semibold text-stone-700 uppercase tracking-wider mb-1">
                            Username (Login ID)
                          </label>
                          <input
                            type="text"
                            value={u.username}
                            readOnly
                            title="Username cannot be changed"
                            className="w-full px-3 py-2 border border-stone-200 rounded-lg text-xs bg-stone-100 text-stone-500 font-mono focus:outline-none"
                            placeholder="Username" aria-label="Username" />
                        </div>

                        <div>
                          <label className="block text-[11px] font-semibold text-stone-700 uppercase tracking-wider mb-1">
                            Email
                          </label>
                          <input
                            type="email"
                            value={u.email}
                            onChange={(e) => handleUserInputChange(u.id, 'email', e.target.value)}
                            className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs bg-white focus:ring-2 focus:ring-amber-600 focus:outline-none"
                            placeholder="Email address"
                          />
                        </div>

                        <div>
                          <label className="block text-[11px] font-semibold text-stone-700 uppercase tracking-wider mb-1">
                            Assigned Branch
                          </label>
                          <select
                            value={u.branch_id}
                            onChange={(e) => handleUserInputChange(u.id, 'branch_id', Number(e.target.value))}
                            className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs bg-white focus:ring-2 focus:ring-amber-600 focus:outline-none"
                          >
                            {assignableBranches(branches, u.branch_id).map((b) => (
                                <option key={b.id} value={b.id}>
                                  {b.name}
                                </option>
                              ))}
                          </select>
                        </div>

                        <div className="pt-2 border-t border-stone-200">
                          <label className="block text-[11px] font-bold text-stone-800 uppercase tracking-wider mb-1">
                            New Password (نیا پاس ورڈ)
                          </label>
                          <div className="relative">
                            <input
                              type={u.showPassword ? 'text' : 'password'}
                              value={u.newPassword}
                              onChange={(e) => handleUserInputChange(u.id, 'newPassword', e.target.value)}
                              placeholder="Leave blank if not changing"
                              aria-label="Leave blank if not changing"
                              className="w-full px-3 py-2 pr-9 border border-stone-300 rounded-lg text-xs bg-white focus:ring-2 focus:ring-amber-600 focus:outline-none"
                            />
                            <button
                              type="button"
                              onClick={() => handleUserInputChange(u.id, 'showPassword', !u.showPassword)}
                              className="absolute inset-y-0 right-0 pr-2.5 flex items-center text-stone-400 hover:text-stone-600"
                              title={u.showPassword ? 'Hide password' : 'Show password'}
                            >
                              {u.showPassword ? <EyeOff className="w-3.5 h-3.5" /> : <Eye className="w-3.5 h-3.5" />}
                            </button>
                          </div>
                        </div>

                        {u.newPassword && (
                          <div>
                            <label className="block text-[11px] font-semibold text-stone-700 uppercase tracking-wider mb-1">
                              Confirm New Password (تصدیق کریں)
                            </label>
                            <input
                              type={u.showPassword ? 'text' : 'password'}
                              value={u.confirmPassword}
                              onChange={(e) => handleUserInputChange(u.id, 'confirmPassword', e.target.value)}
                              placeholder="Re-enter new password"
                              aria-label="Re-enter new password"
                              className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs bg-white focus:ring-2 focus:ring-amber-600 focus:outline-none"
                            />
                          </div>
                        )}
                      </div>
                    </div>

                    {/* Submit Button */}
                    <div className="mt-5 pt-3 border-t border-stone-200">
                      <button
                        type="button"
                        onClick={() => handleUpdateUserCredentials(u.id)}
                        disabled={u.isSaving}
                        className={`w-full flex items-center justify-center space-x-1.5 py-2 px-3 rounded-lg text-xs font-bold transition-all disabled:opacity-50 text-white shadow-xs ${
                          isAdmin
                            ? 'bg-amber-800 hover:bg-amber-900 focus:ring-2 focus:ring-amber-700'
                            : 'bg-stone-700 hover:bg-stone-800 focus:ring-2 focus:ring-stone-600'
                        }`}
                      >
                        <Save className="w-3.5 h-3.5" />
                        <span>
                          {u.isSaving
                            ? 'Updating...'
                            : `Update ${isAdmin ? 'Admin' : 'Cashier'} Credentials`}
                        </span>
                      </button>
                    </div>
                  </div>
                );
              })}
            </div>
          )}
        </div>
      </div>
    </div>
  );
};
