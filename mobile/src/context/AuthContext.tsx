import * as Device from 'expo-device';
import React, { createContext, useCallback, useContext, useEffect, useMemo, useRef, useState } from 'react';
import { api, ApiError, EMAIL_TIMEOUT_MS, setAuthToken, setSessionHandlers } from '../api/client';
import { endpoints } from '../api/endpoints';
import type { AuthResponse, ProfilePayload, RegisterPayload, User } from '../api/types';
import { secureStorage } from '../lib/storage';

const TOKEN_KEY = 'frinder.token';

/** How this device is listed under Settings → Security. The model, not the owner's name for it. */
const DEVICE_NAME = (Device.modelName ?? Device.osName ?? 'Mobile device').slice(0, 60);

/**
 * signedOut   → auth screens
 * unverified  → verify-email screen
 * blocked     → suspended / banned screen
 * ready       → the app
 */
export type SessionStatus = 'loading' | 'signedOut' | 'unverified' | 'blocked' | 'ready';

type AuthContextValue = {
  user: User | null;
  token: string | null;
  status: SessionStatus;
  /** Shown once on the login screen, e.g. "Your session expired". */
  notice: string | null;
  clearNotice: () => void;
  signIn: (email: string, password: string) => Promise<void>;
  signUp: (payload: RegisterPayload) => Promise<void>;
  signOut: (notice?: string) => Promise<void>;
  refreshUser: () => Promise<User | null>;
  setUser: (user: User) => void;
  updateProfile: (payload: ProfilePayload) => Promise<User>;
  verifyEmail: (code: string) => Promise<void>;
  /** `sent` is false when a code email went out seconds ago and no second one was needed. */
  resendCode: () => Promise<{ message: string; sent: boolean }>;
  deleteAccount: (password: string) => Promise<void>;
  /** Hook for the notifications layer to clean up the device token on sign-out. */
  registerSignOutTask: (task: () => Promise<void>) => void;
};

const AuthContext = createContext<AuthContextValue | null>(null);

function statusFor(user: User | null, token: string | null): SessionStatus {
  if (!token || !user) return 'signedOut';
  if (user.account_status === 'suspended' || user.account_status === 'banned') return 'blocked';
  if (user.email_verified === false) return 'unverified';
  return 'ready';
}

export function AuthProvider({ children }: { children: React.ReactNode }) {
  const [user, setUserState] = useState<User | null>(null);
  const [token, setToken] = useState<string | null>(null);
  const [restoring, setRestoring] = useState(true);
  const [notice, setNotice] = useState<string | null>(null);
  const signOutTasks = useRef<(() => Promise<void>)[]>([]);
  const clearing = useRef(false);

  const clearSession = useCallback(async (message?: string) => {
    if (clearing.current) return;
    clearing.current = true;
    try {
      setAuthToken(null);
      await secureStorage.remove(TOKEN_KEY);
      setToken(null);
      setUserState(null);
      if (message) setNotice(message);
    } finally {
      clearing.current = false;
    }
  }, []);

  const persistSession = useCallback(async (session: AuthResponse) => {
    setAuthToken(session.token);
    await secureStorage.set(TOKEN_KEY, session.token);
    setToken(session.token);
    setUserState(session.user);
    setNotice(null);
  }, []);

  const refreshUser = useCallback(async () => {
    try {
      const { user: me } = await api<{ user: User }>('/auth/me');
      setUserState(me);
      return me;
    } catch (e) {
      if (e instanceof ApiError && e.status === 401) return null;
      throw e;
    }
  }, []);

  // Global API reactions: an expired token signs out once; moderation codes refresh the account state.
  useEffect(() => {
    setSessionHandlers({
      onUnauthorized: () => {
        clearSession('Your session expired. Please log in again.');
      },
      onForbiddenCode: (code) => {
        if (code === 'email_unverified') {
          setUserState((prev) => (prev ? { ...prev, email_verified: false } : prev));
        } else if (code.startsWith('account_')) {
          refreshUser().catch(() => {});
        }
      },
    });
  }, [clearSession, refreshUser]);

  // Restore the saved token on launch, then validate it against the API.
  useEffect(() => {
    let cancelled = false;

    (async () => {
      try {
        const stored = await secureStorage.get(TOKEN_KEY);
        if (!stored) return;

        setAuthToken(stored);
        const { user: me } = await api<{ user: User }>('/auth/me', { silent401: true });

        if (!cancelled) {
          setToken(stored);
          setUserState(me);
        }
      } catch (e) {
        if (e instanceof ApiError && e.status === 401) {
          await clearSession('Your session expired. Please log in again.');
        } else {
          // Offline or server down: keep the user signed out but explain why.
          setAuthToken(null);
          if (!cancelled) setNotice(e instanceof Error ? e.message : 'Could not restore your session.');
        }
      } finally {
        if (!cancelled) setRestoring(false);
      }
    })();

    return () => {
      cancelled = true;
    };
  }, [clearSession]);

  const signIn = useCallback(
    async (email: string, password: string) => {
      const session = await api<AuthResponse>('/auth/login', {
        method: 'POST',
        body: { email, password, device_name: DEVICE_NAME },
      });
      await persistSession(session);
    },
    [persistSession],
  );

  const signUp = useCallback(
    async (payload: RegisterPayload) => {
      const session = await api<AuthResponse>('/auth/register', {
        method: 'POST',
        body: { ...payload, device_name: DEVICE_NAME },
        // The server emails the code before it answers.
        timeoutMs: EMAIL_TIMEOUT_MS,
      });
      await persistSession(session);
    },
    [persistSession],
  );

  const signOut = useCallback(
    async (message?: string) => {
      for (const task of signOutTasks.current) {
        await task().catch(() => {});
      }
      try {
        await api('/auth/logout', { method: 'POST', silent401: true });
      } catch {
        // Token may already be invalid; clearing locally is enough.
      }
      await clearSession(message);
    },
    [clearSession],
  );

  const updateProfile = useCallback(async (payload: ProfilePayload) => {
    const updated = await endpoints.updateProfile(payload);
    setUserState(updated);
    return updated;
  }, []);

  const verifyEmail = useCallback(async (code: string) => {
    const { user: me } = await api<{ user: User }>('/auth/email/verify', { method: 'POST', body: { code } });
    setUserState(me);
  }, []);

  const resendCode = useCallback(async () => {
    const { message, sent } = await api<{ message: string; sent?: boolean }>('/auth/email/resend', {
      method: 'POST',
      timeoutMs: EMAIL_TIMEOUT_MS,
    });
    return { message, sent: sent !== false };
  }, []);

  const deleteAccount = useCallback(
    async (password: string) => {
      for (const task of signOutTasks.current) {
        await task().catch(() => {});
      }
      await endpoints.deleteAccount(password);
      await clearSession('Your account has been deleted. We\'re sorry to see you go.');
    },
    [clearSession],
  );

  const registerSignOutTask = useCallback((task: () => Promise<void>) => {
    signOutTasks.current = [task];
  }, []);

  const setUser = useCallback((next: User) => setUserState(next), []);
  const clearNotice = useCallback(() => setNotice(null), []);

  const status: SessionStatus = restoring ? 'loading' : statusFor(user, token);

  const value = useMemo(
    () => ({
      user,
      token,
      status,
      notice,
      clearNotice,
      signIn,
      signUp,
      signOut,
      refreshUser,
      setUser,
      updateProfile,
      verifyEmail,
      resendCode,
      deleteAccount,
      registerSignOutTask,
    }),
    [user, token, status, notice, clearNotice, signIn, signUp, signOut, refreshUser, setUser, updateProfile, verifyEmail, resendCode, deleteAccount, registerSignOutTask],
  );

  return <AuthContext.Provider value={value}>{children}</AuthContext.Provider>;
}

export function useAuth(): AuthContextValue {
  const context = useContext(AuthContext);
  if (!context) throw new Error('useAuth must be used inside <AuthProvider>');
  return context;
}
