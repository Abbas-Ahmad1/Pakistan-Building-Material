import React, { useEffect, useState } from 'react';
import { useAuth } from '../context/AuthContext';
import { useSettings } from '../context/SettingsContext';
import { apiRequest } from '../services/api';
import { Store, ShieldCheck, User as UserIcon, Lock, ArrowRight, AlertCircle, CheckCircle, Eye, EyeOff, RefreshCw, Mail, Fingerprint } from 'lucide-react';
import { passkeySupported } from '../services/passkey';

interface LoginProps {
  onBackToWebsite?: () => void;
}

export const Login: React.FC<LoginProps> = ({ onBackToWebsite }) => {
  const { login, loginWithFingerprint } = useAuth();
  const { settings } = useSettings();

  const [setupRequired, setSetupRequired] = useState<boolean | null>(null);
  // B2-01: when the server has SETUP_TOKEN configured, setup-status
  // says so (never the token itself) and the form asks for it.
  const [setupTokenRequired, setSetupTokenRequired] = useState(false);
  const [setupToken, setSetupToken] = useState('');
  // SEC-01: production without a long enough SETUP_TOKEN fail-closes
  // setup on the server; setup-status sends the exact operator-facing
  // reason so the form can show it and stay disabled instead of
  // accepting a submission that can never succeed.
  const [setupBlockedReason, setSetupBlockedReason] = useState<string | null>(null);
  // Item 18: a failed setup-status check must not silently fall through
  // to the login form (on a fresh install that hides the one-time admin
  // setup; on a down server it looks like a wrong-password problem).
  const [setupStatusError, setSetupStatusError] = useState<string | null>(null);
  const [isCheckingSetup, setIsCheckingSetup] = useState(true);
  const [name, setName] = useState('');
  const [username, setUsername] = useState('');
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [confirmPassword, setConfirmPassword] = useState('');
  const [showPassword, setShowPassword] = useState(false);
  const [feedback, setFeedback] = useState<{ type: 'error' | 'success'; text: string } | null>(null);
  const [isSubmitting, setIsSubmitting] = useState(false);
  const [isFingerprintSubmitting, setIsFingerprintSubmitting] = useState(false);
  const fingerprintAvailable = passkeySupported();

  const checkSetupStatus = async () => {
    setIsCheckingSetup(true);
    setSetupStatusError(null);
    const res = await apiRequest<{
      setup_required: boolean;
      setup_token_required?: boolean;
      setup_blocked?: boolean;
      setup_blocked_reason?: string | null;
    }>('/api/auth/setup-status', {
      skipAuth: true,
    });
    setIsCheckingSetup(false);
    if (res.success && res.data && typeof res.data.setup_required === 'boolean') {
      setSetupRequired(res.data.setup_required);
      setSetupTokenRequired(res.data.setup_token_required === true);
      setSetupBlockedReason(
        res.data.setup_blocked === true
          ? res.data.setup_blocked_reason ||
              'Initial setup is disabled on this server. Set a random SETUP_TOKEN of at least 32 characters in php-backend/.env, then reload this page.'
          : null
      );
    } else {
      setSetupRequired(null);
      setSetupStatusError(
        res.http_status === 0 || !res.http_status
          ? 'Unable to connect to the server. Please check your connection and try again.'
          : res.message || 'Could not check whether initial setup is required. Please try again.'
      );
    }
  };

  useEffect(() => {
    checkSetupStatus();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (isSubmitting) return;
    setFeedback(null);

    if (setupRequired) {
      if (setupBlockedReason) {
        setFeedback({ type: 'error', text: setupBlockedReason });
        return;
      }
      if (password.length < 10) {
        setFeedback({ type: 'error', text: 'Password must be at least 10 characters.' });
        return;
      }
      if (password !== confirmPassword) {
        setFeedback({ type: 'error', text: 'Passwords do not match.' });
        return;
      }
      setIsSubmitting(true);
      const res = await apiRequest('/api/auth/setup', {
        method: 'POST',
        body: JSON.stringify({ name, username, email, password, setup_token: setupToken.trim() || undefined }),
      });
      setIsSubmitting(false);
      if (res.success) {
        setSetupRequired(false);
        setPassword('');
        setConfirmPassword('');
        setSetupToken('');
        setFeedback({ type: 'success', text: 'Administrator account created. Please sign in.' });
      } else {
        setFeedback({ type: 'error', text: res.message || 'Setup failed. Please try again.' });
      }
      return;
    }

    setIsSubmitting(true);
    try {
      const res = await login(username.trim(), password);
      if (res.success) {
        setFeedback({ type: 'success', text: res.message || 'Login successful. Welcome back!' });
      } else {
        const text =
          res.http_status === 401
            ? 'Invalid username or password. Please try again.'
            : res.http_status === 429
              ? res.message || 'Too many failed login attempts. Please wait a few minutes and try again.'
              : res.http_status === 0 || !res.http_status
                ? 'Unable to connect to the server. Please check your connection and try again.'
                : res.message || 'Login failed. Please try again.';
        setFeedback({ type: 'error', text });
        setPassword('');
        setIsSubmitting(false);
      }
    } catch {
      setFeedback({ type: 'error', text: 'Unable to connect to the server. Please try again.' });
      setIsSubmitting(false);
    }
  };


  // ADMIN fingerprint login (passkey). Password stays the fallback;
  // the server refuses cashier accounts even if a credential exists.
  const handleFingerprintLogin = async () => {
    if (isSubmitting || isFingerprintSubmitting) return;
    setFeedback(null);
    setIsFingerprintSubmitting(true);
    try {
      const res = await loginWithFingerprint();
      if (res.success) {
        setFeedback({ type: 'success', text: res.message || 'Login successful. Welcome back!' });
      } else {
        setFeedback({
          type: 'error',
          text: res.message || 'Fingerprint login failed. Please use your password.',
        });
        setIsFingerprintSubmitting(false);
      }
    } catch {
      setFeedback({ type: 'error', text: 'Fingerprint login failed. Please use your password.' });
      setIsFingerprintSubmitting(false);
    }
  };

  const inputClass = `block w-full pl-10 pr-3 py-2.5 border rounded-lg text-sm transition-all focus:outline-none focus:ring-2 disabled:opacity-60 ${
    feedback?.type === 'error'
      ? 'border-red-400 bg-red-50/20 text-red-900 focus:ring-red-500'
      : 'border-stone-300 placeholder-stone-400 focus:ring-amber-600 focus:border-transparent'
  }`;

  return (
    <div className="min-h-screen bg-stone-100 flex flex-col justify-center py-10 sm:px-6 lg:px-8 relative">
      {onBackToWebsite && (
        <div className="absolute top-6 left-6">
          <button
            type="button"
            onClick={onBackToWebsite}
            className="flex items-center space-x-1.5 px-3.5 py-2 bg-white hover:bg-stone-50 border border-stone-300 rounded-lg text-xs font-bold text-stone-700 shadow-xs transition-colors"
          >
            <span>← Back to Customer Website</span>
          </button>
        </div>
      )}

      <div className="sm:mx-auto sm:w-full sm:max-w-md">
        <div className="flex justify-center">
          <div className="w-14 h-14 rounded-2xl bg-amber-800 text-white flex items-center justify-center shadow-md border-2 border-amber-600">
            <Store className="w-8 h-8 text-amber-100" />
          </div>
        </div>
        <h2 className="mt-3 text-center text-2xl font-bold tracking-tight text-stone-900">
          {settings.store_name}
        </h2>
        <p className="mt-1 text-center text-xs text-stone-600">
          {setupRequired
            ? 'One-time setup: create the administrator account'
            : 'POS & Store Management System'}
        </p>
      </div>

      <div className="mt-6 sm:mx-auto sm:w-full sm:max-w-md">
        <div className="bg-white py-7 px-6 shadow-sm border border-stone-200 sm:rounded-2xl sm:px-9">
          {feedback && (
            <div
              role="alert"
              className={`mb-5 rounded-xl p-4 border-2 shadow-xs transition-all ${
                feedback.type === 'success'
                  ? 'bg-emerald-50 border-emerald-300 text-emerald-900'
                  : 'bg-red-50 border-red-300 text-red-900'
              }`}
            >
              <div className="flex items-start space-x-3">
                {feedback.type === 'success' ? (
                  <CheckCircle className="w-5 h-5 text-emerald-600 shrink-0 mt-0.5" />
                ) : (
                  <AlertCircle className="w-5 h-5 text-red-600 shrink-0 mt-0.5" />
                )}
                <div className="text-xs leading-relaxed font-medium">{feedback.text}</div>
              </div>
            </div>
          )}

          {setupStatusError ? (
            <div role="alert" className="py-4 text-center space-y-3">
              <AlertCircle className="w-8 h-8 text-red-600 mx-auto" />
              <p className="text-xs font-semibold text-red-900 leading-relaxed">
                {setupStatusError}
              </p>
              <p className="text-[11px] text-stone-500">
                Sign-in is paused until the server answers — this does not mean your
                username or password is wrong.
              </p>
              <button
                type="button"
                onClick={checkSetupStatus}
                disabled={isCheckingSetup}
                className="inline-flex items-center space-x-1.5 px-4 py-2 bg-amber-700 hover:bg-amber-800 disabled:opacity-50 text-white rounded-lg text-xs font-bold shadow-xs transition-colors"
              >
                <RefreshCw className={`w-3.5 h-3.5 ${isCheckingSetup ? 'animate-spin' : ''}`} />
                <span>{isCheckingSetup ? 'Checking...' : 'Retry'}</span>
              </button>
            </div>
          ) : setupRequired === null ? (
            <div className="flex items-center justify-center py-6 text-stone-500">
              <RefreshCw className="w-4 h-4 animate-spin mr-2" />
              <span className="text-xs font-medium">Checking setup status...</span>
            </div>
          ) : (
            <form className="space-y-4" onSubmit={handleSubmit}>
              {setupRequired && (
                <>
                  <div className="rounded-xl border border-amber-300 bg-amber-50 p-3.5 flex items-start space-x-2.5">
                    <ShieldCheck className="w-4 h-4 text-amber-800 shrink-0 mt-0.5" />
                    <p className="text-[11px] leading-relaxed text-amber-900 font-medium">
                      No user account exists yet. Create the first administrator
                      account below. This setup form disables itself permanently
                      afterwards. There is no default password.
                    </p>
                  </div>
                  {setupBlockedReason && (
                    <div role="alert" className="rounded-xl border-2 border-red-300 bg-red-50 p-3.5 flex items-start space-x-2.5">
                      <AlertCircle className="w-4 h-4 text-red-600 shrink-0 mt-0.5" />
                      <p className="text-[11px] leading-relaxed text-red-900 font-medium">
                        {setupBlockedReason}
                      </p>
                    </div>
                  )}
                  <div>
                    <label className="block text-xs font-semibold text-stone-700 uppercase tracking-wider mb-1">
                      Full Name
                    </label>
                    <div className="relative">
                      <div className="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none text-stone-400">
                        <UserIcon className="w-4 h-4" />
                      </div>
                      <input type="text" required disabled={isSubmitting} value={name} onChange={(e) => setName(e.target.value)} placeholder="e.g. Owner name" autoComplete="name" className={inputClass} />
                    </div>
                  </div>
                  <div>
                    <label className="block text-xs font-semibold text-stone-700 uppercase tracking-wider mb-1">
                      Email
                    </label>
                    <div className="relative">
                      <div className="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none text-stone-400">
                        <Mail className="w-4 h-4" />
                      </div>
                      <input type="email" required disabled={isSubmitting} value={email} onChange={(e) => setEmail(e.target.value)} placeholder="owner@example.com" autoComplete="email" className={inputClass} />
                    </div>
                  </div>
                </>
              )}

              <div>
                <label className="block text-xs font-semibold text-stone-700 uppercase tracking-wider mb-1">
                  Username (یوزر نیم)
                </label>
                <div className="relative">
                  <div className="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none text-stone-400">
                    <UserIcon className="w-4 h-4" />
                  </div>
                  <input type="text" required disabled={isSubmitting} value={username} onChange={(e) => { setUsername(e.target.value); if (feedback?.type === 'error') setFeedback(null); }} placeholder="Your username" autoComplete="username" className={inputClass} />
                </div>
              </div>

              <div>
                <label className="block text-xs font-semibold text-stone-700 uppercase tracking-wider mb-1">
                  Password (پاس ورڈ)
                </label>
                <div className="relative">
                  <div className="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none text-stone-400">
                    <Lock className="w-4 h-4" />
                  </div>
                  <input
                    type={showPassword ? 'text' : 'password'}
                    required
                    disabled={isSubmitting}
                    value={password}
                    onChange={(e) => { setPassword(e.target.value); if (feedback?.type === 'error') setFeedback(null); }}
                    placeholder="••••••••"
                    autoComplete={setupRequired ? 'new-password' : 'current-password'}
                    className={`${inputClass} pr-10`}
                  />
                  <button
                    type="button"
                    disabled={isSubmitting}
                    onClick={() => setShowPassword(!showPassword)}
                    className="absolute inset-y-0 right-0 pr-3 flex items-center text-stone-400 hover:text-stone-600 disabled:opacity-50"
                    tabIndex={-1}
                    title={showPassword ? 'Hide password' : 'Show password'}
                  >
                    {showPassword ? <EyeOff className="w-4 h-4" /> : <Eye className="w-4 h-4" />}
                  </button>
                </div>
                {setupRequired && (
                  <p className="mt-1 text-[11px] text-stone-500">Minimum 10 characters. Choose a strong password only you know.</p>
                )}
              </div>

              {setupRequired && (
                <div>
                  <label className="block text-xs font-semibold text-stone-700 uppercase tracking-wider mb-1">
                    Setup Token{setupTokenRequired ? '' : ' (if configured on server)'}
                  </label>
                  <div className="relative">
                    <div className="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none text-stone-400">
                      <ShieldCheck className="w-4 h-4" />
                    </div>
                    <input type="password" required={setupTokenRequired} disabled={isSubmitting} value={setupToken} onChange={(e) => setSetupToken(e.target.value)} placeholder="SETUP_TOKEN from server .env" autoComplete="off" className={inputClass} />
                  </div>
                  <p className="mt-1 text-[11px] text-stone-500">
                    {setupTokenRequired
                      ? 'This server requires the one-time setup token set in php-backend/.env before deployment.'
                      : 'Leave blank unless a SETUP_TOKEN was set in php-backend/.env before deployment.'}
                  </p>
                </div>
              )}

              {setupRequired && (
                <div>
                  <label className="block text-xs font-semibold text-stone-700 uppercase tracking-wider mb-1">
                    Confirm Password
                  </label>
                  <div className="relative">
                    <div className="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none text-stone-400">
                      <Lock className="w-4 h-4" />
                    </div>
                    <input type={showPassword ? 'text' : 'password'} required disabled={isSubmitting} value={confirmPassword} onChange={(e) => setConfirmPassword(e.target.value)} placeholder="••••••••" autoComplete="new-password" className={inputClass} />
                  </div>
                </div>
              )}

              <button
                type="submit"
                disabled={isSubmitting || (setupRequired === true && setupBlockedReason !== null)}
                className="w-full mt-3 flex justify-center items-center py-2.5 px-4 border border-transparent rounded-lg shadow-xs text-sm font-semibold text-white bg-amber-800 hover:bg-amber-900 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-amber-700 disabled:opacity-50 transition-colors"
              >
                {isSubmitting ? (
                  <span className="flex items-center space-x-2">
                    <RefreshCw className="w-4 h-4 animate-spin" />
                    <span>{setupRequired ? 'Creating account...' : 'Signing in...'}</span>
                  </span>
                ) : (
                  <span className="flex items-center space-x-2">
                    <span>{setupRequired ? 'Create Administrator Account' : 'Sign In'}</span>
                    <ArrowRight className="w-4 h-4" />
                  </span>
                )}
              </button>

              {!setupRequired && fingerprintAvailable && (
                <button
                  type="button"
                  onClick={handleFingerprintLogin}
                  disabled={isSubmitting || isFingerprintSubmitting}
                  className="w-full flex justify-center items-center py-2.5 px-4 border border-amber-800 rounded-lg shadow-xs text-sm font-semibold text-amber-900 bg-amber-50 hover:bg-amber-100 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-amber-700 disabled:opacity-50 transition-colors"
                >
                  {isFingerprintSubmitting ? (
                    <span className="flex items-center space-x-2">
                      <RefreshCw className="w-4 h-4 animate-spin" />
                      <span>Waiting for fingerprint...</span>
                    </span>
                  ) : (
                    <span className="flex items-center space-x-2">
                      <Fingerprint className="w-4 h-4" />
                      <span>Login with Fingerprint (Admin)</span>
                    </span>
                  )}
                </button>
              )}

              {!setupRequired && fingerprintAvailable && (
                <p className="text-center text-[11px] text-stone-500">
                  Fingerprint login works only on the device and website address where
                  it was registered. If it does not work here, sign in with your password.
                </p>
              )}
              {!setupRequired && (
                <p className="text-center text-[11px] text-stone-500">
                  You will sign in to your assigned branch automatically.
                </p>
              )}
            </form>
          )}
        </div>

        <div className="mt-4 text-center text-xs text-stone-500">
          Pakistan Materials Hardware POS • Secured Role Authentication
        </div>
      </div>
    </div>
  );
};
