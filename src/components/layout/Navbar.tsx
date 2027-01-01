import React, { useState, useEffect } from 'react';
import { useAuth } from '../../context/AuthContext';
import { useSettings } from '../../context/SettingsContext';
import { apiRequest } from '../../services/api';
import { useEscapeKey } from '../../hooks/useEscapeKey';
import {
  LogOut,
  Store,
  Clock,
  Globe,
  Menu,
  PanelLeftClose,
  KeyRound,
  X,
} from 'lucide-react';

interface NavbarProps {
  onToggleSidebar?: () => void;
  isSidebarOpen?: boolean;
  activeView: string;
  onViewWebsite?: () => void;
}

export const Navbar: React.FC<NavbarProps> = ({
  activeView,
  onViewWebsite,
  onToggleSidebar,
  isSidebarOpen,
}) => {
  const { user, logout } = useAuth();
  const { settings } = useSettings();
  const [time, setTime] = useState<string>('');
  const [showPasswordModal, setShowPasswordModal] = useState(false);
  const [currentPassword, setCurrentPassword] = useState('');
  const [newPassword, setNewPassword] = useState('');
  const [confirmPassword, setConfirmPassword] = useState('');
  const [passwordFeedback, setPasswordFeedback] = useState<string | null>(null);
  // F-13: success must be confirmed visibly, not just close silently.
  const [passwordSuccess, setPasswordSuccess] = useState<string | null>(null);
  const [passwordSubmitting, setPasswordSubmitting] = useState(false);
  useEscapeKey(() => setShowPasswordModal(false), showPasswordModal);

  const handleChangePassword = async () => {
    setPasswordFeedback(null);
    setPasswordSuccess(null);
    if (newPassword.length < 10) {
      setPasswordFeedback('New password must be at least 10 characters.');
      return;
    }
    if (newPassword !== confirmPassword) {
      setPasswordFeedback('New passwords do not match.');
      return;
    }
    setPasswordSubmitting(true);
    const res = await apiRequest('/api/auth/change-password', {
      method: 'POST',
      body: JSON.stringify({ current_password: currentPassword, new_password: newPassword }),
    });
    setPasswordSubmitting(false);
    if (res.success) {
      setCurrentPassword('');
      setNewPassword('');
      setConfirmPassword('');
      setPasswordSuccess(
        res.message || 'Password changed successfully. Other signed-in sessions have been signed out.'
      );
    } else {
      setPasswordFeedback(res.message || 'Password change failed.');
    }
  };

  useEffect(() => {
    const updateTime = () => {
      const now = new Date();
      setTime(
        now.toLocaleTimeString('en-US', {
          // R-11: shop clock is Asia/Karachi on any device.
          timeZone: 'Asia/Karachi',
          hour: '2-digit',
          minute: '2-digit',
          second: '2-digit',
          hour12: true,
        })
      );
    };
    updateTime();
    const timer = setInterval(updateTime, 1000);
    return () => clearInterval(timer);
  }, []);

  return (
    <header className="h-16 bg-white border-b border-stone-200 px-2 sm:px-6 flex items-center justify-between gap-2 sticky top-0 z-20 shadow-xs">
      {/* Left: Sidebar Toggle, View Title & Store Name */}
      <div className="flex items-center gap-2 sm:gap-4 min-w-0 flex-1">
        {onToggleSidebar && (
          <button
            type="button"
            onClick={onToggleSidebar}
            className={`shrink-0 flex items-center space-x-1.5 px-2.5 py-2 sm:py-1.5 rounded-lg border text-xs font-bold transition-all shadow-2xs ${
              isSidebarOpen
                ? 'bg-stone-100 hover:bg-stone-200 text-stone-700 border-stone-300'
                : 'bg-amber-50 hover:bg-amber-100 text-amber-900 border-amber-300'
            }`}
            title={isSidebarOpen ? 'Hide Sidebar Menu' : 'Show Sidebar Menu'}
            aria-label="Toggle Navigation Menu"
          >
            {isSidebarOpen ? (
              <PanelLeftClose className="w-4 h-4 text-stone-700" />
            ) : (
              <Menu className="w-4 h-4 text-amber-700" />
            )}
            <span className="hidden sm:inline">
              {isSidebarOpen ? 'Hide Menu' : 'Menu'}
            </span>
          </button>
        )}

        <div className="hidden sm:flex items-center space-x-2 text-stone-800 shrink-0">
          <Store className="w-5 h-5 text-amber-700" />
          <span className="font-semibold text-sm tracking-tight text-stone-900 hidden md:inline">
            {settings.store_name}
          </span>
        </div>
        <span className="text-stone-300 hidden sm:inline">|</span>
        <span className="text-[11px] sm:text-xs font-medium uppercase tracking-wider text-stone-500 bg-stone-100 px-2 sm:px-2.5 py-1 rounded-md truncate max-w-[110px] sm:max-w-none">
          {activeView.replace('-', ' ')}
        </span>
      </div>

      {/* Right: Live Clock, Website Preview, User Profile & Logout */}
      <div className="flex items-center gap-1.5 sm:gap-4 shrink-0">
        {/* Real-time Clock */}
        <div className="hidden md:flex items-center space-x-1.5 text-stone-500 text-xs font-mono bg-stone-50 px-3 py-1.5 rounded-lg border border-stone-200">
          <Clock className="w-3.5 h-3.5 text-stone-400" />
          <span>{time}</span>
        </div>

        {/* View Public Customer Website Button (Admin only, hidden on POS billing screen) */}
        {onViewWebsite && activeView !== 'pos' && user?.role === 'ADMIN' && (
          <button
            type="button"
            onClick={onViewWebsite}
            className="shrink-0 flex items-center space-x-1.5 px-2 sm:px-3 py-2 sm:py-1.5 bg-emerald-50 hover:bg-emerald-100 text-emerald-800 border border-emerald-300 rounded-lg text-xs font-bold transition-all shadow-2xs"
            title="Open Public Customer Website & Catalog"
          >
            <Globe className="w-3.5 h-3.5 text-emerald-600" />
            <span className="hidden sm:inline">View Public Website</span>
          </button>
        )}

        {/* User Card */}
        <div className="flex items-center gap-1 sm:gap-3 pl-1.5 sm:pl-2 border-l border-stone-200 shrink-0">
          <div className="flex flex-col text-right">
            <span className="hidden sm:block text-xs font-semibold text-stone-900 whitespace-nowrap">{user?.name}</span>
            <span
              className={`text-[11px] font-bold uppercase tracking-wider px-1.5 py-0.5 rounded-sm inline-block self-end ${
                user?.role === 'ADMIN'
                  ? 'bg-amber-100 text-amber-900'
                  : 'bg-stone-100 text-stone-900'
              }`}
            >
              {user?.role}
            </span>
          </div>

          <button
            type="button"
            onClick={() => { setPasswordFeedback(null); setPasswordSuccess(null); setShowPasswordModal(true); }}
            title="Change password"
            className="shrink-0 p-2.5 sm:p-2 text-stone-500 hover:text-amber-800 hover:bg-amber-50 rounded-lg transition-colors" aria-label="Change password"
          >
            <KeyRound className="w-4 h-4" />
          </button>

          <button
            type="button"
            onClick={logout}
            title="Sign out"
            className="shrink-0 p-2.5 sm:p-2 text-stone-500 hover:text-red-700 hover:bg-red-50 rounded-lg transition-colors" aria-label="Sign out"
          >
            <LogOut className="w-4 h-4" />
          </button>
        </div>
      </div>

      {showPasswordModal && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/40 px-4">
          <div className="w-full max-w-sm rounded-2xl bg-white p-6 shadow-xl" role="dialog" aria-modal="true" aria-label="Change password">
            <div className="mb-4 flex items-center justify-between">
              <h3 className="text-sm font-bold text-stone-900">Change Password</h3>
              <button type="button" onClick={() => setShowPasswordModal(false)} className="p-2 text-stone-400 hover:text-stone-700" aria-label="Close">
                <X className="w-4 h-4" />
              </button>
            </div>
            {passwordSuccess && (
              <div className="mb-3 rounded-lg border border-emerald-300 bg-emerald-50 p-3 text-xs font-semibold text-emerald-800" role="status">
                {passwordSuccess}
              </div>
            )}
            {passwordFeedback && (
              <div className="mb-3 rounded-lg border border-red-300 bg-red-50 p-3 text-xs font-medium text-red-800" role="alert">
                {passwordFeedback}
              </div>
            )}
            <form
              onSubmit={(e) => {
                e.preventDefault();
                handleChangePassword();
              }}
            >
              <div className="space-y-3">
                <div>
                  <label htmlFor="navbar-current-password" className="mb-1 block text-xs font-semibold text-stone-700">Current password</label>
                  <input id="navbar-current-password" type="password" value={currentPassword} onChange={(e) => setCurrentPassword(e.target.value)} autoComplete="current-password" className="w-full rounded-lg border border-stone-300 px-3 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-amber-600" />
                </div>
                <div>
                  <label htmlFor="navbar-new-password" className="mb-1 block text-xs font-semibold text-stone-700">New password (min 10 characters)</label>
                  <input id="navbar-new-password" type="password" value={newPassword} onChange={(e) => setNewPassword(e.target.value)} autoComplete="new-password" className="w-full rounded-lg border border-stone-300 px-3 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-amber-600" />
                </div>
                <div>
                  <label htmlFor="navbar-confirm-password" className="mb-1 block text-xs font-semibold text-stone-700">Confirm new password</label>
                  <input id="navbar-confirm-password" type="password" value={confirmPassword} onChange={(e) => setConfirmPassword(e.target.value)} autoComplete="new-password" className="w-full rounded-lg border border-stone-300 px-3 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-amber-600" />
                </div>
              </div>
              {passwordSuccess ? (
                <button type="button" onClick={() => setShowPasswordModal(false)} className="mt-4 w-full rounded-lg bg-emerald-700 py-2.5 text-sm font-semibold text-white hover:bg-emerald-800">
                  Done
                </button>
              ) : (
                <button type="submit" disabled={passwordSubmitting} className="mt-4 w-full rounded-lg bg-amber-800 py-2.5 text-sm font-semibold text-white hover:bg-amber-900 disabled:opacity-50">
                  {passwordSubmitting ? 'Changing...' : 'Change Password'}
                </button>
              )}
            </form>
            <p className="mt-2 text-center text-[11px] text-stone-500">Other signed-in sessions will be signed out.</p>
          </div>
        </div>
      )}
    </header>
  );
};
