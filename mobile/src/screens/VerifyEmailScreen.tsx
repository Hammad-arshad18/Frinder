import { Ionicons } from '@expo/vector-icons';
import React, { useCallback, useEffect, useRef, useState } from 'react';
import { ActivityIndicator, Keyboard, Pressable, StyleSheet, Text, TextInput, type TextInputInstance, View } from 'react-native';
import { ApiError } from '../api/client';
import { Screen } from '../components/Screen';
import { useToast } from '../components/Toast';
import { Button } from '../components/ui';
import { useAuth } from '../context/AuthContext';
import { haptic } from '../lib/haptics';
import { display, theme } from '../theme';
import { errorMessage } from '../utils/errors';

const LENGTH = 6;
const RESEND_SECONDS = 30;

/** 25 → "25s", 150 → "2:30". */
function countdown(seconds: number): string {
  if (seconds < 60) return `${seconds}s`;
  return `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`;
}

export default function VerifyEmailScreen() {
  const { user, verifyEmail, resendCode, signOut } = useAuth();
  const toast = useToast();
  const [code, setCode] = useState('');
  const [loading, setLoading] = useState(false);
  const [resending, setResending] = useState(false);
  const [signingOut, setSigningOut] = useState(false);
  const [focused, setFocused] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [cooldown, setCooldown] = useState(RESEND_SECONDS);
  const input = useRef<TextInputInstance>(null);
  const busy = useRef(false);

  useEffect(() => {
    if (cooldown <= 0) return;
    const t = setTimeout(() => setCooldown((c) => c - 1), 1000);
    return () => clearTimeout(t);
  }, [cooldown]);

  /**
   * Bring the keyboard up, whatever state the field is in. After the keyboard is dismissed
   * (back button, swipe) the field still counts as focused, and focusing a focused field does
   * nothing — so drop the focus first.
   */
  const openKeyboard = useCallback(() => {
    const field = input.current;
    if (!field) return;
    if (field.isFocused() && !Keyboard.isVisible()) field.blur();
    setTimeout(() => input.current?.focus(), 60);
  }, []);

  // `autoFocus` alone can lose the race with the screen transition on Android.
  useEffect(() => {
    const t = setTimeout(() => {
      if (!Keyboard.isVisible()) openKeyboard();
    }, 450);
    return () => clearTimeout(t);
  }, [openKeyboard]);

  // When the keyboard is dismissed, let go of the focus too, so the next tap on the boxes is a
  // plain "focus this field" and always brings the keyboard back. The first second is skipped:
  // the keyboard of the screen we came from may still be closing.
  useEffect(() => {
    const mountedAt = Date.now();
    const sub = Keyboard.addListener('keyboardDidHide', () => {
      if (Date.now() - mountedAt > 1000) input.current?.blur();
    });
    return () => sub.remove();
  }, []);

  const submit = async (value = code) => {
    if (value.length !== LENGTH || busy.current) return;
    busy.current = true;
    setLoading(true);
    setError(null);
    try {
      await verifyEmail(value);
      haptic.success();
    } catch (e) {
      haptic.warning();
      setError(errorMessage(e));
      setCode('');
      openKeyboard();
    } finally {
      busy.current = false;
      setLoading(false);
    }
  };

  const resend = async () => {
    if (resending || cooldown > 0) return;
    setResending(true);
    setError(null);
    try {
      // Every email carries the same code, so whichever arrives first can be used.
      const { message, sent } = await resendCode();
      toast.show(message, sent ? 'success' : 'info');
      setCode('');
      setCooldown(RESEND_SECONDS);
      openKeyboard();
    } catch (e) {
      // Rate limited: show the wait as a countdown on the button instead of a dead end.
      if (e instanceof ApiError && e.isRateLimited && e.retryAfter) setCooldown(Math.ceil(e.retryAfter));
      toast.show(errorMessage(e), 'error');
    } finally {
      setResending(false);
    }
  };

  const logOut = async () => {
    if (signingOut) return;
    setSigningOut(true);
    try {
      await signOut();
    } finally {
      setSigningOut(false);
    }
  };

  return (
    <Screen scroll>
      <View style={styles.icon}>
        <Ionicons name="mail-unread-outline" size={32} color={theme.colors.ink} />
      </View>
      <Text style={styles.title} accessibilityRole="header">
        Check your email
      </Text>
      <Text style={styles.subtitle}>
        We sent a 6-digit code to <Text style={styles.email}>{user?.email}</Text>. Enter it below to start meeting people.
      </Text>

      <View style={styles.boxes}>
        {Array.from({ length: LENGTH }).map((_, i) => {
          const active = focused && !loading && i === Math.min(code.length, LENGTH - 1);
          return (
            <View key={i} style={[styles.box, active && styles.boxActive, error ? styles.boxError : null, loading && styles.boxBusy]}>
              <Text style={styles.boxText}>{code[i] ?? ''}</Text>
            </View>
          );
        })}
        {/*
          The real field lies invisibly over the boxes, so a tap on them is a tap on the field
          itself and the system reopens the keyboard — also after it was dismissed.
        */}
        <TextInput
          ref={input}
          value={code}
          onChangeText={(t) => {
            if (busy.current) return;
            const digits = t.replace(/\D/g, '').slice(0, LENGTH);
            setCode(digits);
            setError(null);
            if (digits.length === LENGTH) submit(digits);
          }}
          onPressIn={openKeyboard}
          onFocus={() => setFocused(true)}
          onBlur={() => setFocused(false)}
          keyboardType="number-pad"
          keyboardAppearance="dark"
          textContentType="oneTimeCode"
          autoComplete="one-time-code"
          importantForAutofill="yes"
          autoFocus
          caretHidden
          selectionColor="transparent"
          selectionHandleColor="transparent"
          underlineColorAndroid="transparent"
          maxLength={LENGTH}
          style={styles.capture}
          accessibilityLabel="Verification code"
          accessibilityHint="Enter the 6-digit code from the email"
        />
      </View>

      <View style={styles.status} accessibilityLiveRegion="polite">
        {loading ? (
          <View style={styles.checking}>
            <ActivityIndicator size="small" color={theme.colors.accent} />
            <Text style={styles.checkingText}>Checking your code…</Text>
          </View>
        ) : error ? (
          <Text style={styles.error}>{error}</Text>
        ) : null}
      </View>

      <Button label="Verify" onPress={() => submit()} loading={loading} disabled={code.length !== LENGTH} />

      <Text style={styles.resendHint}>It can take a minute to arrive. Check your spam folder too.</Text>
      <Button
        label={cooldown > 0 ? `Send it again in ${countdown(cooldown)}` : 'Send the code again'}
        icon={cooldown > 0 ? 'time-outline' : 'refresh'}
        variant="secondary"
        onPress={resend}
        loading={resending}
        disabled={cooldown > 0 || loading}
        accessibilityHint="Emails you the 6-digit code again"
      />

      <Pressable onPress={logOut} disabled={signingOut} accessibilityRole="button" style={styles.signOut} hitSlop={8}>
        {signingOut ? <ActivityIndicator size="small" color={theme.colors.muted} /> : null}
        <Text style={styles.signOutText}>{signingOut ? 'Logging out…' : 'Wrong email? Log out'}</Text>
      </Pressable>
    </Screen>
  );
}

const styles = StyleSheet.create({
  icon: {
    width: 64,
    height: 64,
    borderRadius: 22,
    backgroundColor: theme.colors.accent,
    alignItems: 'center',
    justifyContent: 'center',
    transform: [{ rotate: '-6deg' }],
    marginTop: theme.space(2),
    marginBottom: theme.space(2.5),
  },
  title: { color: theme.colors.text, ...display.title },
  subtitle: { color: theme.colors.muted, fontSize: theme.font.md, lineHeight: 22, marginTop: theme.space(1) },
  email: { color: theme.colors.text, fontWeight: '700' },
  boxes: { flexDirection: 'row', gap: theme.space(1), marginTop: theme.space(3) },
  box: {
    flex: 1,
    aspectRatio: 0.82,
    borderRadius: theme.radius.md,
    borderWidth: 1.5,
    borderColor: 'transparent',
    backgroundColor: theme.colors.input,
    alignItems: 'center',
    justifyContent: 'center',
  },
  boxActive: { borderColor: theme.colors.text, backgroundColor: theme.colors.card },
  boxError: { borderColor: theme.colors.danger },
  boxBusy: { opacity: 0.5 },
  boxText: { color: theme.colors.text, fontFamily: theme.fonts.displayBold, fontSize: 28 },
  // Covers the whole row of boxes; its own text, caret and selection are invisible.
  capture: { ...StyleSheet.absoluteFill, color: 'transparent', fontSize: 1, padding: 0 },
  status: { minHeight: 44, justifyContent: 'center', paddingVertical: theme.space(1) },
  checking: { flexDirection: 'row', alignItems: 'center', gap: theme.space(1) },
  checkingText: { color: theme.colors.muted, fontSize: theme.font.sm },
  error: { color: theme.colors.danger, fontSize: theme.font.sm, lineHeight: 20 },
  resendHint: { color: theme.colors.muted, textAlign: 'center', marginTop: theme.space(3), marginBottom: theme.space(1.25) },
  signOut: {
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'center',
    gap: theme.space(1),
    marginTop: theme.space(2.5),
    paddingVertical: theme.space(1),
  },
  signOutText: { color: theme.colors.muted, textDecorationLine: 'underline' },
});
