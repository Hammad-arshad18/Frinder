import * as LocalAuthentication from 'expo-local-authentication';
import React, { createContext, useCallback, useContext, useEffect, useMemo, useRef, useState } from 'react';
import { AppState, Modal, StyleSheet, Text, View } from 'react-native';
import { BrandMark } from '../components/Brand';
import { Button } from '../components/ui';
import { secureStorage } from '../lib/storage';
import { display, theme } from '../theme';
import { useAuth } from './AuthContext';

const KEY = 'frinder.applock';

/** Leaving the app for less than this doesn't ask again (replying to a text, picking a photo). */
const GRACE_MS = 30_000;

/** What this phone can unlock with. `none` means no screen lock is set up at all. */
export type LockCapability = 'unknown' | 'none' | 'passcode' | 'biometric';

type AppLockValue = {
  enabled: boolean;
  capability: LockCapability;
  /** Asks for the fingerprint, face or passcode first, in both directions. Resolves false if cancelled. */
  setEnabled: (on: boolean) => Promise<boolean>;
};

const AppLockContext = createContext<AppLockValue | null>(null);

async function readCapability(): Promise<LockCapability> {
  try {
    const level = await LocalAuthentication.getEnrolledLevelAsync();
    if (level === LocalAuthentication.SecurityLevel.NONE) return 'none';
    return level === LocalAuthentication.SecurityLevel.SECRET ? 'passcode' : 'biometric';
  } catch {
    return 'none';
  }
}

async function authenticate(promptMessage: string): Promise<boolean> {
  try {
    const result = await LocalAuthentication.authenticateAsync({ promptMessage, cancelLabel: 'Cancel' });
    return result.success;
  } catch {
    return false;
  }
}

/**
 * App lock: with it on, Frinder asks for the phone's fingerprint, face or passcode when it is
 * opened and whenever it comes back after more than 30 seconds away. The setting lives on this
 * device only. While locked the whole app is covered, so chats and photos aren't visible to
 * someone holding the phone. Logging out from the lock screen turns the lock off again.
 */
export function AppLockProvider({ children }: { children: React.ReactNode }) {
  const { status, signOut } = useAuth();
  const [enabled, setEnabledState] = useState(false);
  const [loaded, setLoaded] = useState(false);
  const [locked, setLocked] = useState(false);
  const [capability, setCapability] = useState<LockCapability>('unknown');
  const [busy, setBusy] = useState(false);
  const [loggingOut, setLoggingOut] = useState(false);
  const leftAt = useRef<number | null>(null);
  const prompting = useRef(false);
  const signedIn = status === 'ready';

  useEffect(() => {
    let cancelled = false;
    Promise.all([secureStorage.get(KEY).catch(() => null), readCapability()]).then(([stored, cap]) => {
      if (cancelled) return;
      setCapability(cap);
      setEnabledState(stored === '1');
      // A cold start counts as coming back: lock straight away.
      setLocked(stored === '1');
      setLoaded(true);
    });
    return () => {
      cancelled = true;
    };
  }, []);

  const unlock = useCallback(async () => {
    if (prompting.current) return;
    prompting.current = true;
    setBusy(true);
    try {
      const cap = await readCapability();
      setCapability(cap);

      // The phone's screen lock was removed: nothing left to check against, so the lock can't hold.
      if (cap === 'none') {
        await secureStorage.remove(KEY).catch(() => {});
        setEnabledState(false);
        setLocked(false);
        return;
      }

      if (await authenticate('Unlock Frinder')) setLocked(false);
    } finally {
      prompting.current = false;
      setBusy(false);
    }
  }, []);

  useEffect(() => {
    const subscription = AppState.addEventListener('change', (next) => {
      if (next === 'background') {
        leftAt.current ??= Date.now();
      } else if (next === 'active') {
        if (enabled && leftAt.current !== null && Date.now() - leftAt.current >= GRACE_MS) setLocked(true);
        leftAt.current = null;
      }
    });
    return () => subscription.remove();
  }, [enabled]);

  const showLock = loaded && enabled && signedIn && locked;

  // Signing in with the password is proof enough: don't ask for a fingerprint straight after.
  useEffect(() => {
    if (status !== 'signedOut') return;
    const timer = setTimeout(() => setLocked(false), 0);
    return () => clearTimeout(timer);
  }, [status]);

  // The way out for someone who can't unlock: the session ends, and the lock goes with it.
  const logOut = useCallback(async () => {
    setLoggingOut(true);
    try {
      // Sign out first, with the cover still up, so the app is never shown unlocked.
      await signOut();
      await secureStorage.remove(KEY).catch(() => {});
      setEnabledState(false);
      setLocked(false);
    } finally {
      setLoggingOut(false);
    }
  }, [signOut]);

  // Ask as soon as the lock appears; the button is there if the prompt is dismissed.
  useEffect(() => {
    if (showLock && AppState.currentState === 'active') unlock();
  }, [showLock, unlock]);

  const setEnabled = useCallback(
    async (on: boolean) => {
      const cap = await readCapability();
      setCapability(cap);
      if (cap === 'none') return false;

      if (!(await authenticate(on ? 'Turn on App lock' : 'Turn off App lock'))) return false;

      if (on) await secureStorage.set(KEY, '1');
      else await secureStorage.remove(KEY);
      setEnabledState(on);
      setLocked(false);
      return true;
    },
    [],
  );

  const value = useMemo(() => ({ enabled, capability, setEnabled }), [enabled, capability, setEnabled]);

  return (
    <AppLockContext.Provider value={value}>
      {children}
      <Modal visible={showLock} animationType="none" statusBarTranslucent onRequestClose={() => {}}>
        <View style={styles.cover}>
          <BrandMark size={84} />
          <Text style={styles.title} accessibilityRole="header">
            Frinder is locked
          </Text>
          <Text style={styles.text}>
            {capability === 'passcode' ? "Use your phone's passcode to carry on." : 'Use your fingerprint, face or passcode to carry on.'}
          </Text>
          <View style={styles.actions}>
            <Button label="Unlock" icon="lock-open" loading={busy} disabled={loggingOut} onPress={unlock} />
            <Button label="Log out instead" variant="ghost" loading={loggingOut} onPress={logOut} />
          </View>
        </View>
      </Modal>
    </AppLockContext.Provider>
  );
}

export function useAppLock(): AppLockValue {
  const context = useContext(AppLockContext);
  if (!context) throw new Error('useAppLock must be used inside <AppLockProvider>');
  return context;
}

const styles = StyleSheet.create({
  cover: {
    flex: 1,
    alignItems: 'center',
    justifyContent: 'center',
    backgroundColor: theme.colors.bg,
    padding: theme.space(4),
  },
  title: { ...display.title, color: theme.colors.text, textAlign: 'center', marginTop: theme.space(3) },
  text: { color: theme.colors.muted, fontSize: theme.font.md, lineHeight: 23, textAlign: 'center', marginTop: theme.space(1) },
  actions: { alignSelf: 'stretch', gap: theme.space(1), marginTop: theme.space(4) },
});
