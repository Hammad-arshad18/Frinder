import { router, useLocalSearchParams } from 'expo-router';
import React, { useState } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { api } from '../api/client';
import { Header } from '../components/Header';
import { Screen } from '../components/Screen';
import { useToast } from '../components/Toast';
import { Banner, Button, TextField } from '../components/ui';
import { display, theme } from '../theme';
import { errorMessage, fieldError } from '../utils/errors';

/** Reached from the email deep link frinder://reset-password?token=…&email=… or by pasting the code. */
export default function ResetPasswordScreen() {
  const params = useLocalSearchParams<{ token?: string; email?: string }>();
  const toast = useToast();
  const [email, setEmail] = useState(params.email ?? '');
  const [token, setToken] = useState(params.token ?? '');
  const [password, setPassword] = useState('');
  const [confirm, setConfirm] = useState('');
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState<unknown>(null);

  const valid =
    /\S+@\S+\.\S+/.test(email) && token.trim().length > 10 && password.length >= 8 && password === confirm;

  const submit = async () => {
    setLoading(true);
    setError(null);
    try {
      await api('/auth/password/reset', {
        method: 'POST',
        body: { email: email.trim().toLowerCase(), token: token.trim(), password, password_confirmation: confirm },
      });
      toast.show('Password updated — log in with your new password.', 'success');
      router.replace('/login');
    } catch (e) {
      setError(e);
    } finally {
      setLoading(false);
    }
  };

  const general = error && !fieldError(error, 'password') && !fieldError(error, 'email') ? errorMessage(error) : null;

  return (
    <Screen scroll header={<Header />}>
      <Text style={styles.title} accessibilityRole="header">
        Choose a new password
      </Text>
      <Text style={styles.subtitle}>For your security, this signs you out on every other device.</Text>
      {general ? <Banner tone="danger" text={general} /> : null}
      <View style={styles.form}>
        <TextField label="Email" icon="mail-outline" value={email} onChangeText={setEmail} keyboardType="email-address" error={fieldError(error, 'email')} />
        {!params.token ? (
          <TextField label="Reset code" icon="key-outline" value={token} onChangeText={setToken} placeholder="Paste the code from the email" />
        ) : null}
        <TextField
          label="New password"
          icon="lock-closed-outline"
          value={password}
          onChangeText={setPassword}
          secureTextEntry
          autoComplete="new-password"
          hint="At least 8 characters with a letter and a number."
          error={fieldError(error, 'password')}
        />
        <TextField
          label="Confirm new password"
          icon="lock-closed-outline"
          value={confirm}
          onChangeText={setConfirm}
          secureTextEntry
          error={confirm && confirm !== password ? 'Passwords don\'t match.' : undefined}
        />
      </View>
      <Button label="Update password" onPress={submit} loading={loading} disabled={!valid} />
    </Screen>
  );
}

const styles = StyleSheet.create({
  title: { color: theme.colors.text, ...display.title },
  subtitle: { color: theme.colors.muted, fontSize: theme.font.md, marginTop: theme.space(0.75), marginBottom: theme.space(3) },
  form: { marginBottom: theme.space(1) },
});
