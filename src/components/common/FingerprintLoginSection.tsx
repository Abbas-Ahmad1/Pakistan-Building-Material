import React, { useCallback, useEffect, useState } from 'react';
import { Fingerprint, Trash2, RefreshCw, CheckCircle2, AlertCircle } from 'lucide-react';
import {
  passkeySupported,
  registerPasskey,
  listPasskeyDevices,
  removePasskeyDevice,
  PasskeyDevice,
} from '../../services/passkey';

// Settings section (ADMIN only): register this device's fingerprint
// for login, see registered devices, remove them. The server
// refuses cashier accounts on every passkey endpoint; this section
// is additionally only rendered for the ADMIN in SettingsView.
export const FingerprintLoginSection: React.FC = () => {
  const [devices, setDevices] = useState<PasskeyDevice[]>([]);
  const [isLoading, setIsLoading] = useState(true);
  const [isRegistering, setIsRegistering] = useState(false);
  const [removingId, setRemovingId] = useState<number | null>(null);
  const [deviceName, setDeviceName] = useState('');
  const [currentPassword, setCurrentPassword] = useState('');
  const [feedback, setFeedback] = useState<{ type: 'success' | 'error'; text: string } | null>(null);
  const supported = passkeySupported();

  const loadDevices = useCallback(async () => {
    setIsLoading(true);
    const res = await listPasskeyDevices();
    setIsLoading(false);
    if (res.success) {
      setDevices(res.devices);
    } else {
      setFeedback({
        type: 'error',
        text: res.message || 'Could not load fingerprint devices.',
      });
    }
  }, []);

  useEffect(() => {
    loadDevices();
  }, [loadDevices]);

  const handleRegister = async () => {
    if (isRegistering) return;
    if (!currentPassword) {
      setFeedback({ type: 'error', text: 'Enter your current password to register a fingerprint device.' });
      return;
    }
    setFeedback(null);
    setIsRegistering(true);
    const name = deviceName.trim() || 'This device';
    const res = await registerPasskey(name, currentPassword);
    setIsRegistering(false);
    if (res.success) {
      setDeviceName('');
      setCurrentPassword('');
      setFeedback({
        type: 'success',
        text: 'Fingerprint login registered for this website address on this device. Next time, use "Login with Fingerprint" on the sign-in page here — a different address or browser will need its own registration.',
      });
      loadDevices();
    } else {
      setFeedback({ type: 'error', text: res.message || 'Fingerprint registration failed.' });
    }
  };

  const handleRemove = async (device: PasskeyDevice) => {
    if (removingId !== null) return;
    if (!currentPassword) {
      setFeedback({ type: 'error', text: 'Enter your current password to remove a fingerprint device.' });
      return;
    }
    if (!window.confirm(`Remove fingerprint login for "${device.device_name}"? Password login will still work.`)) {
      return;
    }
    setFeedback(null);
    setRemovingId(device.id);
    const res = await removePasskeyDevice(device.id, currentPassword);
    setRemovingId(null);
    if (res.success) {
      setFeedback({ type: 'success', text: res.message || 'Fingerprint device removed.' });
      loadDevices();
    } else {
      setFeedback({ type: 'error', text: res.message || 'Could not remove the device.' });
    }
  };

  return (
    <div className="bg-white rounded-xl border border-stone-200 p-6 shadow-xs space-y-4">
      <div className="border-b border-stone-100 pb-3 flex items-center justify-between">
        <div>
          <div className="flex items-center space-x-2">
            <Fingerprint className="w-4 h-4 text-amber-800" />
            <h2 className="text-sm font-bold text-stone-900">Fingerprint Login (Admin Only)</h2>
          </div>
          <p className="text-xs text-stone-500 mt-0.5">
            Register your own phone or laptop fingerprint to sign in without typing the
            password. Cashier accounts cannot use fingerprint login. Your fingerprint
            never leaves this device.
          </p>
          {/* R-22: domain/device binding warning — the common
              "fingerprint stopped working" causes, said up front. */}
          <p className="text-xs text-amber-900 bg-amber-50 border border-amber-200 rounded-lg p-2.5 mt-2" role="note">
            <strong>Important:</strong> fingerprint login is tied to this exact website
            address and this device/browser. It will not work on a different address
            (for example the demo link vs the live shop address), another browser, or
            after browser data is cleared — register again there, or sign in with your
            password. Only register your own device: anyone whose fingerprint is
            enrolled on a registered device can sign in as ADMIN. If a device is lost
            or sold, remove it below immediately.
          </p>
        </div>
        <span className="text-[11px] font-medium text-stone-500 bg-stone-100 px-2.5 py-1 rounded-full border border-stone-200">
          Admin Protected
        </span>
      </div>

      {feedback && (
        <div
          role="alert"
          className={`p-3 rounded-lg text-xs flex items-center space-x-2 border ${
            feedback.type === 'success'
              ? 'bg-emerald-50 text-emerald-800 border-emerald-200'
              : 'bg-red-50 text-red-800 border-red-200'
          }`}
        >
          {feedback.type === 'success' ? (
            <CheckCircle2 className="w-4 h-4 shrink-0" />
          ) : (
            <AlertCircle className="w-4 h-4 shrink-0" />
          )}
          <span>{feedback.text}</span>
        </div>
      )}

      {!supported ? (
        <p className="text-xs text-stone-600 bg-stone-50 border border-stone-200 rounded-lg p-3">
          This device or browser does not support fingerprint login. Open this page on
          your phone (Chrome/Safari) over the secure site address and register there.
        </p>
      ) : (
        <div className="flex flex-col sm:flex-row gap-2">
          <input
            type="password"
            value={currentPassword}
            onChange={(e) => setCurrentPassword(e.target.value)}
            placeholder="Current password *"
            autoComplete="current-password"
            disabled={isRegistering}
            className="flex-1 px-3 py-2.5 border border-stone-300 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-amber-600 focus:border-transparent disabled:opacity-60"
          />
          <input
            type="text"
            value={deviceName}
            onChange={(e) => setDeviceName(e.target.value)}
            placeholder="Device name (e.g. My Phone)"
            maxLength={100}
            disabled={isRegistering}
            className="flex-1 px-3 py-2.5 border border-stone-300 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-amber-600 focus:border-transparent disabled:opacity-60"
          />
          <button
            type="button"
            onClick={handleRegister}
            disabled={isRegistering}
            className="flex items-center justify-center space-x-2 px-5 py-2.5 bg-amber-800 hover:bg-amber-900 text-white rounded-lg text-xs font-semibold shadow-xs transition-colors disabled:opacity-50"
          >
            {isRegistering ? (
              <>
                <RefreshCw className="w-4 h-4 animate-spin" />
                <span>Waiting for fingerprint...</span>
              </>
            ) : (
              <>
                <Fingerprint className="w-4 h-4" />
                <span>Register This Device</span>
              </>
            )}
          </button>
        </div>
      )}

      <div>
        <h3 className="text-xs font-bold text-stone-700 uppercase tracking-wider mb-2">
          Registered Devices
        </h3>
        {isLoading ? (
          <p className="text-xs text-stone-500 flex items-center space-x-2">
            <RefreshCw className="w-3.5 h-3.5 animate-spin" />
            <span>Loading devices...</span>
          </p>
        ) : devices.length === 0 ? (
          <p className="text-xs text-stone-500">
            No fingerprint device registered yet. Register this device above, then sign
            out and try "Login with Fingerprint".
          </p>
        ) : (
          <ul className="divide-y divide-stone-100 border border-stone-200 rounded-lg">
            {devices.map((device) => (
              <li key={device.id} className="flex items-center justify-between px-3.5 py-2.5">
                <div className="min-w-0">
                  <p className="text-sm font-semibold text-stone-800 truncate">
                    {device.device_name}
                  </p>
                  <p className="text-[11px] text-stone-500">
                    Registered {device.created_at}
                    {device.last_used_at ? ` · Last used ${device.last_used_at}` : ' · Not used yet'}
                  </p>
                </div>
                <button
                  type="button"
                  onClick={() => handleRemove(device)}
                  disabled={removingId !== null}
                  className="flex items-center space-x-1.5 px-3 py-1.5 border border-red-300 text-red-700 hover:bg-red-50 rounded-lg text-xs font-semibold transition-colors disabled:opacity-50 shrink-0 ml-3"
                >
                  {removingId === device.id ? (
                    <RefreshCw className="w-3.5 h-3.5 animate-spin" />
                  ) : (
                    <Trash2 className="w-3.5 h-3.5" />
                  )}
                  <span>Remove</span>
                </button>
              </li>
            ))}
          </ul>
        )}
      </div>
    </div>
  );
};
