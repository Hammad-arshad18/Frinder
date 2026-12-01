import { Ionicons } from '@expo/vector-icons';
import React, { useEffect, useRef, useState } from 'react';
import { Pressable, StyleSheet, Text, TextInput, type TextInputInstance, View } from 'react-native';
import { Screen } from '../components/Screen';
import { useToast } from '../components/Toast';
import { Button } from '../components/ui';
import { useAuth } from '../context/AuthContext';
import { haptic } from '../lib/haptics';
import { display, theme } from '../theme';
import { errorMessage } from '../utils/errors';

const LENGTH = 6;
const RESEND_SECONDS = 30;

export default function VerifyEmailScreen() {
  const { user, verifyEmail, resendCode, signOut } = useAuth();
  const toast = useToast();
  const [code, setCode] = useState('');
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [cooldown, setCooldown] = useState(RESEND_SECONDS);
  const input = useRef<TextInputInstance>(null);

  useEffect(() => {
    if (cooldown <= 0) return;
    const t = setTimeout(() => setCooldown((c) => c - 1), 1000);
    return () => clearTimeout(t);
  }, [cooldown]);

  const submit = async (value = code) => {
    if (value.length !== LENGTH || loading) return;
    setLoading(true);
    setError(null);
    try {
      await verifyEmail(value);
      haptic.success();
    } catch (e) {
      haptic.warning();
      setError(errorMessage(e));
      setCode('');
    } finally {
      setLoading(false);
    }
  };

  const resend = async () => {
    try {
      const message = await resendCode();
      toast.show(message, 'success');
      setCooldown(RESEND_SECONDS);
    } catch (e) {
      toast.show(errorMessage(e), 'error');
    }
  };

  return (
    <Screen scroll>
      <View style={styles.icon}>
        <Ionicons name="mail-unread-outline" size={36} color={theme.colors.accent} />
      </View>
      <Text style={styles.title} accessibilityRole="header">
        Check your email
      </Text>
      <Text style={styles.subtitle}>
        We sent a 6-digit code to <Text style={styles.email}>{user?.email}</Text>. Enter it below to start meeting people.
      </Text>

      <Pressable style={styles.boxes} onPress={() => input.current?.focus()} accessibilityLabel="Verification code">
        {Array.from({ length: LENGTH }).map((_, i) => {
          const char = code[i];
          const active = i === code.length && !loading;
          return (
            <View key={i} style={[styles.box, active && styles.boxActive, error ? styles.boxError : null]}>
              <Text style={styles.boxText}>{char ?? ''}</Text>
            </View>
          );
        })}
      </Pressable>
      <TextInput
        ref={input}
        value={code}
        onChangeText={(t) => {
          const digits = t.replace(/\D/g, '').slice(0, LENGTH);
          setCode(digits);
          setError(null);
          if (digits.length === LENGTH) submit(digits);
        }}
        keyboardType="number-pad"
        textContentType="oneTimeCode"
        autoComplete="one-time-code"
        autoFocus
        maxLength={LENGTH}
        style={styles.hidden}
        accessibilityLabel="Verification code input"
      />
      {error ? <Text style={styles.error}>{error}</Text> : null}

      <Button label="Verify" onPress={() => submit()} loading={loading} disabled={code.length !== LENGTH} style={styles.button} />

      <Text style={styles.resend}>
        Didn&apos;t get it? Check spam, or{' '}
        {cooldown > 0 ? (
          <Text style={styles.muted}>resend in {cooldown}s</Text>
        ) : (
          <Text style={styles.link} onPress={resend} accessibilityRole="button">
            send a new code
          </Text>
        )}
      </Text>

      <Text style={styles.signOut} onPress={() => signOut()} accessibilityRole="button">
        Wrong email? Log out
      </Text>
    </Screen>
  );
}

const styles = StyleSheet.create({
  icon: {
    width: 76,
    height: 76,
    borderRadius: 26,
    backgroundColor: theme.colors.accent,
    alignItems: 'center',
    justifyContent: 'center',
    transform: [{ rotate: '-6deg' }],
    marginTop: theme.space(6),
    marginBottom: theme.space(3),
  },
  title: { color: theme.colors.text, ...display.title },
  subtitle: { color: theme.colors.muted, fontSize: theme.font.md, lineHeight: 22, marginTop: theme.space(1) },
  email: { color: theme.colors.text, fontWeight: '700' },
  boxes: { flexDirection: 'row', gap: theme.space(1), marginTop: theme.space(4) },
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
  boxText: { color: theme.colors.text, fontFamily: theme.fonts.displayBold, fontSize: 28 },
  hidden: { position: 'absolute', opacity: 0, height: 1, width: 1 },
  error: { color: theme.colors.danger, marginTop: theme.space(1.5) },
  button: { marginTop: theme.space(3) },
  resend: { color: theme.colors.muted, textAlign: 'center', marginTop: theme.space(3), lineHeight: 21 },
  muted: { color: theme.colors.faint },
  link: { color: theme.colors.accent, fontWeight: '700' },
  signOut: { color: theme.colors.muted, textAlign: 'center', marginTop: theme.space(3), textDecorationLine: 'underline' },
});
