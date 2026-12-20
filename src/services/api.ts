export const TOKEN_KEY = 'hs_auth_token';

const API_BASE_URL = ((import.meta as any).env?.VITE_API_BASE_URL || '').replace(/\/$/, '');

export async function apiRequest<T = any>(
  endpoint: string,
  options: RequestInit = {}
): Promise<{ success: boolean; data?: T; total?: number; summary?: any; message?: string; errors?: any; http_status?: number; [key: string]: any }> {
  const token = localStorage.getItem(TOKEN_KEY);
  const headers = new Headers(options.headers || {});

  if (!headers.has('Content-Type') && !(options.body instanceof FormData)) {
    headers.set('Content-Type', 'application/json');
  }

  if (token) {
    headers.set('Authorization', `Bearer ${token}`);
  }

  const resolvedUrl = endpoint.startsWith('http') ? endpoint : `${API_BASE_URL}${endpoint}`;

  try {
    const res = await fetch(resolvedUrl, {
      ...options,
      headers,
    });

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
      message: 'Unable to connect to the server. Please try again.',
    };
  }
}
