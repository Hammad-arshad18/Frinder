/**
 * Set EXPO_PUBLIC_API_URL in mobile/.env to point at the Laravel server.
 * iOS simulator:     http://127.0.0.1:8001/api
 * Android emulator:  http://10.0.2.2:8001/api
 * Physical device:   http://<your-lan-ip>:8001/api
 */
const BASE_URL = (process.env.EXPO_PUBLIC_API_URL ?? 'http://127.0.0.1:8001/api').replace(/\/+$/, '');

const TIMEOUT_MS = 10_000;
const UPLOAD_TIMEOUT_MS = 60_000;

let authToken: string | null = null;

type SessionHandlers = {
  /** Token rejected — the app clears the session once and returns to login. */
  onUnauthorized?: () => void;
  /** 403 with a machine-readable code (email_unverified, account_suspended, account_banned). */
  onForbiddenCode?: (code: string) => void;
};

let handlers: SessionHandlers = {};

export function setAuthToken(token: string | null): void {
  authToken = token;
}

export function setSessionHandlers(next: SessionHandlers): void {
  handlers = next;
}

export class ApiError extends Error {
  status: number;
  errors?: Record<string, string[]>;
  code?: string;

  constructor(message: string, status: number, errors?: Record<string, string[]>, code?: string) {
    super(message);
    this.status = status;
    this.errors = errors;
    this.code = code;
  }

  /** First validation message, or the generic message. */
  get firstMessage(): string {
    const first = this.errors ? Object.values(this.errors)[0]?.[0] : undefined;
    return first ?? this.message;
  }

  /** Message for one field, for showing errors under the right input. */
  field(name: string): string | undefined {
    return this.errors?.[name]?.[0];
  }

  get isNetwork(): boolean {
    return this.status === 0;
  }
}

type Method = 'GET' | 'POST' | 'PUT' | 'PATCH' | 'DELETE';

type Options = {
  method?: Method;
  body?: unknown;
  /** multipart upload instead of JSON */
  form?: FormData;
  /** skip the global 401 handler (used while restoring a session) */
  silent401?: boolean;
  signal?: AbortSignal;
};

const sleep = (ms: number) => new Promise((resolve) => setTimeout(resolve, ms));

export async function api<T>(path: string, options: Options = {}): Promise<T> {
  const method = options.method ?? 'GET';
  // Idempotent reads retry twice on 5xx / network errors with backoff; writes never auto-retry.
  const attempts = method === 'GET' ? 3 : 1;

  let lastError: unknown;
  for (let attempt = 0; attempt < attempts; attempt++) {
    try {
      return await request<T>(path, method, options);
    } catch (e) {
      lastError = e;
      const retryable = e instanceof ApiError && (e.status === 0 || e.status >= 500);
      if (!retryable || attempt === attempts - 1 || options.signal?.aborted) break;
      await sleep(400 * 2 ** attempt);
    }
  }
  throw lastError;
}

async function request<T>(path: string, method: Method, { body, form, silent401, signal }: Options): Promise<T> {
  const controller = new AbortController();
  const timer = setTimeout(() => controller.abort(), form ? UPLOAD_TIMEOUT_MS : TIMEOUT_MS);
  const onAbort = () => controller.abort();
  signal?.addEventListener('abort', onAbort);

  let response: Response;
  try {
    response = await fetch(`${BASE_URL}${path}`, {
      method,
      headers: {
        Accept: 'application/json',
        ...(body !== undefined && !form ? { 'Content-Type': 'application/json' } : {}),
        ...(authToken ? { Authorization: `Bearer ${authToken}` } : {}),
      },
      body: form ?? (body !== undefined ? JSON.stringify(body) : undefined),
      signal: controller.signal,
    });
  } catch {
    if (signal?.aborted) throw new ApiError('Request cancelled.', -1);
    throw new ApiError(
      controller.signal.aborted
        ? 'The server is taking too long to respond. Check your connection and try again.'
        : `Can't reach Frinder right now. Check your connection (server: ${BASE_URL}).`,
      0,
    );
  } finally {
    clearTimeout(timer);
    signal?.removeEventListener('abort', onAbort);
  }

  const text = await response.text();
  const data = (text ? safeParse(text) : null) as
    | { message?: string; errors?: Record<string, string[]>; code?: string }
    | null;

  if (!response.ok) {
    if (response.status === 401 && authToken && !silent401) {
      handlers.onUnauthorized?.();
    }
    if (response.status === 403 && data?.code) {
      handlers.onForbiddenCode?.(data.code);
    }

    throw new ApiError(
      data?.message ?? defaultMessage(response.status),
      response.status,
      data?.errors,
      data?.code,
    );
  }

  return data as T;
}

function defaultMessage(status: number): string {
  if (status === 401) return 'Your session has expired. Please log in again.';
  if (status === 404) return 'That could not be found.';
  if (status === 429) return 'Slow down a little and try again in a moment.';
  if (status >= 500) return 'Something went wrong on our side. Please try again.';
  return `Request failed (${status})`;
}

function safeParse(text: string): unknown {
  try {
    return JSON.parse(text);
  } catch {
    return null;
  }
}

export { BASE_URL };
