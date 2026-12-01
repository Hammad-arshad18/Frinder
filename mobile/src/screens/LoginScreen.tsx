import { router } from 'expo-router';
import React, { useRef, useState } from 'react';
import { StyleSheet, Text, type TextInputInstance, View } from 'react-native';
import { Header } from '../components/Header';
import { Screen } from '../components/Screen';
import { Banner, Button, TextField } from '../components/ui';
import { useAuth } from '../context/AuthContext';
import { display, theme } from '../theme';
import { errorMessage, fieldError } from '../utils/errors';

export default function LoginScreen() {
  const { signIn, notice, clearNotice } = useAuth();
  // Demo credentials are only pre-filled in development builds.
  const [email, setEmail] = useState(__DEV__ ? 'demo@frinder.test' : '');
  const [password, setPassword] = useState(__DEV__ ? 'password' : '');
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState<unknown>(null);
  const passwordRef = useRef<TextInputInstance>(null);

  const valid = /\S+@\S+\.\S+/.test(email.trim()) && password.length > 0;

  const submit = async () => {
    if (!valid || loading) return;
    setLoading(true);
    setError(null);
    clearNotice();
    try {
      await signIn(email.trim().toLowerCase(), password);
    } catch (e) {
      setError(e);
    } finally {
      setLoading(false);
    }
  };

  const emailError = fieldError(error, 'email');
  const generalError = error && !emailError && !fieldError(error, 'password') ? errorMessage(error) : null;

  return (
    <Screen scroll header={<Header />}>
      <Text style={styles.title} accessibilityRole="header">
        Welcome back
      </Text>
      <Text style={styles.subtitle}>Log in to pick up where you left off.</Text>

      {notice ? <Banner tone="warning" icon="time-outline" text={notice} /> : null}
      {generalError ? <Banner tone="danger" icon="cloud-offline-outline" text={generalError} /> : null}

      <View style={styles.form}>
        <TextField
          label="Email"
          icon="mail-outline"
          value={email}
          onChangeText={setEmail}
          keyboardType="email-address"
          autoComplete="email"
          textContentType="emailAddress"
          placeholder="you@example.com"
          returnKeyType="next"
          onSubmitEditing={() => passwordRef.current?.focus()}
          error={emailError}
        />
        <TextField
          ref={passwordRef}
          label="Password"
          icon="lock-closed-outline"
          value={password}
          onChangeText={setPassword}
          secureTextEntry
          autoComplete="current-password"
          textContentType="password"
          placeholder="Your password"
          returnKeyType="go"
          onSubmitEditing={submit}
          error={fieldError(error, 'password')}
        />
        <Text style={styles.forgot} onPress={() => router.push({ pathname: '/forgot-password', params: { email } })} accessibilityRole="link">
          Forgot password?
        </Text>
      </View>

      <Button label="Log in" onPress={submit} loading={loading} disabled={!valid} />

      <View style={styles.footer}>
        <Text style={styles.footerText}>New to Frinder?</Text>
        <Text style={styles.link} onPress={() => router.replace('/register')} accessibilityRole="link">
          Create an account
        </Text>
      </View>

      {__DEV__ ? <Text style={styles.hint}>Dev build: demo account pre-filled (seeded with 70+ profiles).</Text> : null}
    </Screen>
  );
}

const styles = StyleSheet.create({
  title: { color: theme.colors.text, ...display.title },
  subtitle: { color: theme.colors.muted, fontSize: theme.font.md, marginTop: theme.space(0.75), marginBottom: theme.space(3) },
  form: { marginTop: theme.space(2), marginBottom: theme.space(1) },
  forgot: { color: theme.colors.accent, fontWeight: '600', alignSelf: 'flex-end', marginTop: -theme.space(0.5), marginBottom: theme.space(2) },
  footer: { flexDirection: 'row', justifyContent: 'center', gap: 6, marginTop: theme.space(3) },
  footerText: { color: theme.colors.muted },
  link: { color: theme.colors.accent, fontWeight: '700' },
  hint: { color: theme.colors.faint, fontSize: theme.font.xs, textAlign: 'center', marginTop: theme.space(4) },
});
