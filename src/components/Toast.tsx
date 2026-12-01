import { Ionicons } from '@expo/vector-icons';
import React, { createContext, useCallback, useContext, useMemo, useRef, useState } from 'react';
import { StyleSheet, Text } from 'react-native';
import Animated, { FadeInUp, FadeOutUp } from 'react-native-reanimated';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import { theme } from '../theme';

type Tone = 'info' | 'success' | 'error';
type Toast = { id: number; message: string; tone: Tone };

type ToastContextValue = { show: (message: string, tone?: Tone) => void };

const ToastContext = createContext<ToastContextValue | null>(null);

const ICONS: Record<Tone, React.ComponentProps<typeof Ionicons>['name']> = {
  info: 'information-circle',
  success: 'checkmark-circle',
  error: 'alert-circle',
};

const COLORS: Record<Tone, string> = {
  info: theme.colors.info,
  success: theme.colors.success,
  error: theme.colors.danger,
};

/** Lightweight, non-blocking feedback. Use Alert only for destructive confirmations. */
export function ToastProvider({ children }: { children: React.ReactNode }) {
  const [toast, setToast] = useState<Toast | null>(null);
  const timer = useRef<ReturnType<typeof setTimeout> | null>(null);
  const insets = useSafeAreaInsets();

  const show = useCallback((message: string, tone: Tone = 'info') => {
    if (timer.current) clearTimeout(timer.current);
    setToast({ id: Date.now(), message, tone });
    timer.current = setTimeout(() => setToast(null), 3200);
  }, []);

  const value = useMemo(() => ({ show }), [show]);

  return (
    <ToastContext.Provider value={value}>
      {children}
      {toast ? (
        <Animated.View
          key={toast.id}
          entering={FadeInUp.duration(220)}
          exiting={FadeOutUp.duration(180)}
          style={[styles.toast, { top: insets.top + 8 }]}
          accessibilityLiveRegion="polite"
          accessibilityRole="alert"
        >
          <Ionicons name={ICONS[toast.tone]} size={22} color={COLORS[toast.tone]} />
          <Text style={styles.text} onPress={() => setToast(null)}>
            {toast.message}
          </Text>
        </Animated.View>
      ) : null}
    </ToastContext.Provider>
  );
}

export function useToast(): ToastContextValue {
  const context = useContext(ToastContext);
  if (!context) throw new Error('useToast must be used inside <ToastProvider>');
  return context;
}

const styles = StyleSheet.create({
  toast: {
    position: 'absolute',
    left: theme.space(2),
    right: theme.space(2),
    flexDirection: 'row',
    alignItems: 'center',
    gap: theme.space(1.25),
    paddingHorizontal: theme.space(2),
    paddingVertical: theme.space(1.75),
    borderRadius: theme.radius.lg,
    backgroundColor: theme.colors.elevated,
    ...theme.shadow,
  },
  text: { flex: 1, color: theme.colors.text, fontSize: 15, fontWeight: '500', lineHeight: 20 },
});
