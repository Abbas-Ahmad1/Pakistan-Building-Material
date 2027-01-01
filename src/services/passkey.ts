import { apiRequest } from './api';

// ADMIN-only fingerprint / passkey (WebAuthn) login.
// The fingerprint never leaves the device: the browser asks the
// platform authenticator to sign a server challenge, and the
// server verifies the signature against the registered public
// key. Cashier accounts are refused by the server on every
// endpoint; the UI additionally only offers registration inside
// the ADMIN settings screen.

export interface PasskeyDevice {
  id: number;
  device_name: string;
  transports: string | null;
  created_at: string;
  last_used_at: string | null;
}

export function passkeySupported(): boolean {
  return (
    typeof window !== 'undefined' &&
    window.isSecureContext &&
    'PublicKeyCredential' in window &&
    !!navigator.credentials &&
    typeof navigator.credentials.create === 'function' &&
    typeof navigator.credentials.get === 'function'
  );
}

function base64UrlToBuffer(value: string): ArrayBuffer {
  const padded = value.replace(/-/g, '+').replace(/_/g, '/');
  const withPadding = padded + '='.repeat((4 - (padded.length % 4)) % 4);
  const binary = atob(withPadding);
  const bytes = new Uint8Array(binary.length);
  for (let i = 0; i < binary.length; i++) bytes[i] = binary.charCodeAt(i);
  return bytes.buffer;
}

function bufferToBase64Url(buffer: ArrayBuffer): string {
  const bytes = new Uint8Array(buffer);
  let binary = '';
  bytes.forEach((b) => {
    binary += String.fromCharCode(b);
  });
  return btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
}

function friendlyError(err: any, fallback: string): string {
  const name = err?.name || '';
  if (name === 'NotAllowedError') {
    return 'Fingerprint was cancelled or timed out. Please try again, or use your password.';
  }
  if (name === 'InvalidStateError') {
    return 'This device is already registered for fingerprint login.';
  }
  if (name === 'NotSupportedError') {
    return 'This device does not support fingerprint login. Please use your password.';
  }
  return err?.message || fallback;
}

/** Register this device for the signed-in ADMIN. */
export async function registerPasskey(
  deviceName: string,
  currentPassword: string
): Promise<{ success: boolean; message?: string }> {
  if (!passkeySupported()) {
    return { success: false, message: 'This device or browser does not support fingerprint login.' };
  }
  const optionsRes = await apiRequest<any>('/api/auth/passkey/register/options', {
    method: 'POST',
    body: JSON.stringify({}),
  });
  if (!optionsRes.success || !optionsRes.data) {
    return { success: false, message: optionsRes.message || 'Could not start fingerprint registration.' };
  }
  const options = optionsRes.data;
  let credential: PublicKeyCredential | null;
  try {
    credential = (await navigator.credentials.create({
      publicKey: {
        challenge: base64UrlToBuffer(options.challenge),
        rp: options.rp,
        user: {
          id: base64UrlToBuffer(options.user.id),
          name: options.user.name,
          displayName: options.user.displayName,
        },
        pubKeyCredParams: options.pubKeyCredParams,
        timeout: options.timeout,
        attestation: options.attestation,
        authenticatorSelection: options.authenticatorSelection,
        excludeCredentials: (options.excludeCredentials || []).map((c: any) => ({
          type: 'public-key' as const,
          id: base64UrlToBuffer(c.id),
        })),
      },
    })) as PublicKeyCredential | null;
  } catch (err: any) {
    return { success: false, message: friendlyError(err, 'Fingerprint registration was cancelled.') };
  }
  if (!credential) {
    return { success: false, message: 'Fingerprint registration was cancelled.' };
  }
  const response = credential.response as AuthenticatorAttestationResponse;
  const transports =
    typeof (response as any).getTransports === 'function'
      ? (response as any).getTransports()
      : [];
  const verifyRes = await apiRequest('/api/auth/passkey/register/verify', {
    method: 'POST',
    body: JSON.stringify({
      credential_id: bufferToBase64Url(credential.rawId),
      client_data_json: bufferToBase64Url(response.clientDataJSON),
      attestation_object: bufferToBase64Url(response.attestationObject),
      device_name: deviceName,
      current_password: currentPassword,
      transports,
    }),
  });
  return {
    success: verifyRes.success,
    message: verifyRes.message || (verifyRes.success ? 'Fingerprint login registered.' : 'Registration failed.'),
  };
}

/**
 * Usernameless fingerprint login. Returns the same token+user
 * payload as password login for AuthContext to apply.
 */
export async function loginWithPasskey(): Promise<{
  success: boolean;
  message?: string;
  http_status?: number;
  data?: { token: string; user: any };
}> {
  if (!passkeySupported()) {
    return { success: false, message: 'This device or browser does not support fingerprint login.' };
  }
  const optionsRes = await apiRequest<any>('/api/auth/passkey/login/options', {
    method: 'POST',
    body: JSON.stringify({}),
    skipAuth: true,
  });
  if (!optionsRes.success || !optionsRes.data) {
    return {
      success: false,
      message: optionsRes.message || 'Fingerprint login is unavailable. Please use your password.',
      http_status: optionsRes.http_status,
    };
  }
  const options = optionsRes.data;
  let credential: PublicKeyCredential | null;
  try {
    credential = (await navigator.credentials.get({
      publicKey: {
        challenge: base64UrlToBuffer(options.challenge),
        rpId: options.rpId,
        timeout: options.timeout,
        userVerification: options.userVerification,
      },
    })) as PublicKeyCredential | null;
  } catch (err: any) {
    return { success: false, message: friendlyError(err, 'Fingerprint login was cancelled.') };
  }
  if (!credential) {
    return { success: false, message: 'Fingerprint login was cancelled.' };
  }
  const response = credential.response as AuthenticatorAssertionResponse;
  const verifyRes = await apiRequest<{ token: string; user: any }>(
    '/api/auth/passkey/login/verify',
    {
      method: 'POST',
      skipAuth: true,
      body: JSON.stringify({
        credential_id: bufferToBase64Url(credential.rawId),
        client_data_json: bufferToBase64Url(response.clientDataJSON),
        authenticator_data: bufferToBase64Url(response.authenticatorData),
        signature: bufferToBase64Url(response.signature),
        user_handle: response.userHandle ? bufferToBase64Url(response.userHandle) : '',
      }),
    }
  );
  return {
    success: verifyRes.success,
    message: verifyRes.message,
    http_status: verifyRes.http_status,
    data: verifyRes.data,
  };
}

export async function listPasskeyDevices(): Promise<{
  success: boolean;
  message?: string;
  devices: PasskeyDevice[];
}> {
  const res = await apiRequest<PasskeyDevice[]>('/api/auth/passkey/credentials');
  return {
    success: res.success,
    message: res.message,
    devices: res.success && Array.isArray(res.data) ? res.data : [],
  };
}

export async function removePasskeyDevice(
  id: number,
  currentPassword: string
): Promise<{ success: boolean; message?: string }> {
  const res = await apiRequest(`/api/auth/passkey/credentials/${id}`, {
    method: 'DELETE',
    body: JSON.stringify({ current_password: currentPassword }),
  });
  return { success: res.success, message: res.message };
}
