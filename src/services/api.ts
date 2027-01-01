export const TOKEN_KEY = 'hs_auth_token';
// Set when an authenticated request comes back 401 (expired/revoked
// session). AuthContext listens for SESSION_EXPIRED_EVENT and clears the
// signed-in user; PublicStorefront checks this flag on mount and opens
// the staff login instead of leaving the user on the public page with a
// dead session (audit item 20). There is no router, so this flag + event
// is the redirect-to-login mechanism.
export const SESSION_EXPIRED_KEY = 'hs_session_expired';
export const SESSION_EXPIRED_EVENT = 'hs:session-expired';

const API_BASE_URL = ((import.meta as any).env?.VITE_API_BASE_URL || '').replace(/\/$/, '');

export interface ApiRequestOptions extends RequestInit {
  // Public endpoints (storefront catalog/settings/inquiry) must be called
  // WITHOUT the staff token: the backend serves its safe public payload
  // only when no token is sent, and a stale/expired token would turn a
  // public call into a 401.
  skipAuth?: boolean;
  // Per-request timeout override (ms). Defaults below; 0 disables.
  timeoutMs?: number;
}

// FE-12: a hung connection (loadshedding, dead host) must not leave a
// screen spinning forever. Normal API calls time out after 30s; file
// uploads (FormData, up to 5MB on a slow link) get 120s. On timeout the
// caller gets the usual { success: false } shape with a visible English
// message — and is told to check before retrying a save, because the
// server may have completed it before the connection died.
export const API_TIMEOUT_MS = 30000;
export const API_UPLOAD_TIMEOUT_MS = 120000;

/**
 * Authenticated binary fetch (e.g. ADMIN-only Hawala proof pictures,
 * which have no public URL). Same base URL, Bearer token, timeout and
 * session-expiry handling as apiRequest, but returns the raw Blob
 * instead of parsing JSON. Throws on a non-2xx response so callers can
 * show a visible load failure.
 */
export async function apiFetchBlob(endpoint: string): Promise<Blob> {
  const token = localStorage.getItem(TOKEN_KEY);
  const resolvedUrl = endpoint.startsWith('http') ? endpoint : `${API_BASE_URL}${endpoint}`;
  const controller = new AbortController();
  const timer = setTimeout(() => controller.abort(), API_TIMEOUT_MS);
  try {
    const res = await fetch(resolvedUrl, {
      headers: token ? { Authorization: `Bearer ${token}` } : {},
      signal: controller.signal,
    });
    if (res.status === 401 && token) {
      localStorage.removeItem(TOKEN_KEY);
      try {
        sessionStorage.setItem(SESSION_EXPIRED_KEY, '1');
      } catch (_) {
        // sessionStorage unavailable: the event below still clears auth.
      }
      window.dispatchEvent(new Event(SESSION_EXPIRED_EVENT));
    }
    if (!res.ok) throw new Error(`HTTP ${res.status}`);
    return await res.blob();
  } finally {
    clearTimeout(timer);
  }
}

export async function apiRequest<T = any>(
  endpoint: string,
  options: ApiRequestOptions = {}
): Promise<{ success: boolean; data?: T; total?: number; summary?: any; message?: string; errors?: any; http_status?: number; [key: string]: any }> {
  const { skipAuth, timeoutMs, signal: callerSignal, ...requestOptions } = options;
  const token = skipAuth ? null : localStorage.getItem(TOKEN_KEY);
  const headers = new Headers(requestOptions.headers || {});

  if (!headers.has('Content-Type') && !(requestOptions.body instanceof FormData)) {
    headers.set('Content-Type', 'application/json');
  }

  if (token) {
    headers.set('Authorization', `Bearer ${token}`);
  }

  const resolvedUrl = endpoint.startsWith('http') ? endpoint : `${API_BASE_URL}${endpoint}`;

  const effectiveTimeout =
    timeoutMs ?? (requestOptions.body instanceof FormData ? API_UPLOAD_TIMEOUT_MS : API_TIMEOUT_MS);
  const controller = new AbortController();
  let timedOut = false;
  const timer =
    effectiveTimeout > 0
      ? setTimeout(() => {
          timedOut = true;
          controller.abort();
        }, effectiveTimeout)
      : null;
  // A caller-supplied signal still cancels the request (not a timeout).
  const onCallerAbort = () => controller.abort();
  if (callerSignal) {
    if (callerSignal.aborted) controller.abort();
    else callerSignal.addEventListener('abort', onCallerAbort, { once: true });
  }

  try {
    const res = await fetch(resolvedUrl, {
      ...requestOptions,
      headers,
      signal: controller.signal,
    });

    // Session expired/revoked mid-use: clear the dead token and notify
    // the app so it drops to the login screen instead of every screen
    // silently failing. A 401 from the login/setup endpoints themselves
    // (wrong password) is NOT a session expiry, and public skipAuth
    // calls never trigger this.
    if (
      res.status === 401 &&
      token &&
      !endpoint.includes('/api/auth/login') &&
      !endpoint.includes('/api/auth/setup')
    ) {
      localStorage.removeItem(TOKEN_KEY);
      try {
        sessionStorage.setItem(SESSION_EXPIRED_KEY, '1');
      } catch (_) {
        // sessionStorage unavailable: the event below still clears auth.
      }
      window.dispatchEvent(new Event(SESSION_EXPIRED_EVENT));
    }

    const data = await res.json().catch(() => null);
    if (!data) {
      return {
        success: false,
        http_status: res.status,
        message: res.ok ? 'Unexpected response from server.' : 'Unable to connect to the server. Please try again.',
      };
    }
    // Surface the HTTP status (403/409/422 etc.) alongside the JSON body so
    // callers can show it; existing success/message/data handling is unchanged.
    return typeof data === 'object' ? { ...data, http_status: res.status } : data;
  } catch (error: any) {
    console.error(`API Error on ${endpoint}:`, error);
    return {
      success: false,
      http_status: 0,
      message: timedOut
        ? 'The server took too long to respond. Please check your connection and try again. ' +
          'If you were saving something, first check whether it was saved before submitting again.'
        : 'Unable to connect to the server. Please try again.',
    };
  } finally {
    if (timer) clearTimeout(timer);
    if (callerSignal) callerSignal.removeEventListener('abort', onCallerAbort);
  }
}
