import { router, useLocalSearchParams } from 'expo-router';
import React, { useState } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { api, EMAIL_TIMEOUT_MS } from '../api/client';
import { Header } from '../components/Header';
import { Screen } from '../components/Screen';
import { Banner, Button, EmptyState, TextField } from '../components/ui';
import { display, theme } from '../theme';
import { errorMessage } from '../utils/errors';

export default function ForgotPasswordScreen() {
  const params = useLocalSearchParams<{ email?: string }>();
  const [email, setEmail] = useState(params.email ?? '');
  const [loading, setLoading] = useState(false);
  const [sent, setSent] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const submit = async () => {
    if (loading || !/\S+@\S+\.\S+/.test(email.trim())) return;
    setLoading(true);
    setError(null);
    try {
      await api('/auth/password/forgot', {
        method: 'POST',
        body: { email: email.trim().toLowerCase() },
        timeoutMs: EMAIL_TIMEOUT_MS,
      });
      setSent(true);
    } catch (e) {
      setError(errorMessage(e));
    } finally {
      setLoading(false);
    }
  };

  if (sent) {
    return (
      <Screen header={<Header />} contentStyle={styles.center}>
        <EmptyState
          icon="mail-open-outline"
          title="Check your inbox"
          message={`If an account exists for ${email.trim()}, we've sent a link to reset your password. Tap it on this phone, or paste the code from the email.`}
          action={
            <View style={styles.actions}>
              <Button
                label="I have a code"
                onPress={() => router.replace({ pathname: '/reset-password', params: { email: email.trim().toLowerCase() } })}
              />
              <Button label="Back to log in" variant="ghost" onPress={() => router.replace('/login')} />
            </View>
          }
        />
      </Screen>
    );
  }

  return (
    <Screen scroll header={<Header />}>
      <Text style={styles.title} accessibilityRole="header">
        Reset your password
      </Text>
      <Text style={styles.subtitle}>Enter the email you signed up with and we&apos;ll send you a reset link.</Text>
      {error ? <Banner tone="danger" text={error} /> : null}
      <View style={styles.form}>
        <TextField
          label="Email"
          icon="mail-outline"
          value={email}
          onChangeText={setEmail}
          keyboardType="email-address"
          autoComplete="email"
          placeholder="you@example.com"
          returnKeyType="send"
          onSubmitEditing={submit}
        />
      </View>
      <Button label="Send reset link" onPress={submit} loading={loading} disabled={!/\S+@\S+\.\S+/.test(email.trim())} />
    </Screen>
  );
}

const styles = StyleSheet.create({
  center: { justifyContent: 'center' },
  title: { color: theme.colors.text, ...display.title },
  subtitle: { color: theme.colors.muted, fontSize: theme.font.md, marginTop: theme.space(0.75), marginBottom: theme.space(3), lineHeight: 21 },
  form: { marginBottom: theme.space(1) },
  actions: { gap: theme.space(1) },
});
