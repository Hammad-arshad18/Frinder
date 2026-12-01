import { Ionicons } from '@expo/vector-icons';
import React, { useCallback, useEffect, useState } from 'react';
import { Alert, Linking, Platform, StyleSheet, Text, View } from 'react-native';
import { ApiError } from '../api/client';
import { endpoints } from '../api/endpoints';
import type { Session } from '../api/types';
import { Header } from '../components/Header';
import { Screen } from '../components/Screen';
import { Sheet } from '../components/Sheet';
import { useToast } from '../components/Toast';
import { Button, Card, ListRow, SectionTitle, TextField, ToggleRow } from '../components/ui';
import { useAppLock } from '../context/AppLockContext';
import { useAuth } from '../context/AuthContext';
import { timeAgo } from '../lib/format';
import { theme } from '../theme';
import { errorMessage } from '../utils/errors';

export default function SecurityScreen() {
  const { user, refreshUser } = useAuth();
  const lock = useAppLock();
  const toast = useToast();

  const [sessions, setSessions] = useState<Session[] | null>(null);
  const [sessionsError, setSessionsError] = useState<string | null>(null);
  const [revoking, setRevoking] = useState<number | 'others' | null>(null);

  const [passwordOpen, setPasswordOpen] = useState(false);
  const [current, setCurrent] = useState('');
  const [next, setNext] = useState('');
  const [errors, setErrors] = useState<{ current?: string; next?: string }>({});
  const [saving, setSaving] = useState(false);

  const loadSessions = useCallback(() => {
    endpoints
      .sessions()
      .then((list) => {
        setSessions(list);
        setSessionsError(null);
      })
      .catch((e) => setSessionsError(errorMessage(e)));
  }, []);

  useEffect(() => {
    loadSessions();
  }, [loadSessions]);

  if (!user) return null;

  const others = sessions?.filter((s) => !s.current) ?? [];

  const toggleLock = async (on: boolean) => {
    if (lock.capability === 'none') {
      Alert.alert(
        'Set up a screen lock first',
        'App lock uses your phone\'s fingerprint, face or passcode. Add one in your phone\'s settings, then come back.',
        [
          { text: 'Not now', style: 'cancel' },
          { text: 'Open settings', onPress: () => Linking.openSettings() },
        ],
      );
      return;
    }
    const changed = await lock.setEnabled(on);
    if (changed) toast.show(on ? 'App lock is on.' : 'App lock is off.', 'success');
  };

  const closePassword = () => {
    setPasswordOpen(false);
    setCurrent('');
    setNext('');
    setErrors({});
  };

  const changePassword = async () => {
    setSaving(true);
    setErrors({});
    try {
      const result = await endpoints.changePassword(current, next);
      await refreshUser().catch(() => {});
      closePassword();
      loadSessions();
      toast.show(
        result.signed_out > 0
          ? `Password updated. ${result.signed_out} other ${result.signed_out === 1 ? 'device was' : 'devices were'} signed out.`
          : 'Password updated.',
        'success',
      );
    } catch (e) {
      if (e instanceof ApiError && e.errors) {
        setErrors({ current: e.field('current_password'), next: e.field('password') });
      } else {
        toast.show(errorMessage(e), 'error');
      }
    } finally {
      setSaving(false);
    }
  };

  const revoke = (session: Session) =>
    Alert.alert(`Sign out ${session.device}?`, 'That device will need the password to get back in.', [
      { text: 'Cancel', style: 'cancel' },
      {
        text: 'Sign out',
        style: 'destructive',
        onPress: async () => {
          setRevoking(session.id);
          try {
            await endpoints.revokeSession(session.id);
            setSessions((prev) => prev?.filter((s) => s.id !== session.id) ?? null);
          } catch (e) {
            toast.show(errorMessage(e), 'error');
          } finally {
            setRevoking(null);
          }
        },
      },
    ]);

  const revokeOthers = async () => {
    setRevoking('others');
    try {
      const { signed_out } = await endpoints.revokeOtherSessions();
      setSessions((prev) => prev?.filter((s) => s.current) ?? null);
      toast.show(`Signed out of ${signed_out} other ${signed_out === 1 ? 'device' : 'devices'}.`, 'success');
    } catch (e) {
      toast.show(errorMessage(e), 'error');
    } finally {
      setRevoking(null);
    }
  };

  const lockDescription =
    lock.capability === 'none'
      ? 'Needs a screen lock on this phone'
      : lock.capability === 'passcode'
        ? "Ask for this phone's passcode when Frinder opens"
        : 'Ask for your fingerprint, face or passcode when Frinder opens';

  return (
    <Screen scroll header={<Header title="Security" />}>
      <SectionTitle>This phone</SectionTitle>
      <Card style={styles.card}>
        <ToggleRow
          icon="finger-print"
          iconColor={theme.colors.mint}
          label="App lock"
          description={lockDescription}
          value={lock.enabled}
          onChange={toggleLock}
          last
        />
      </Card>
      <Text style={styles.note}>
        Frinder locks again after 30 seconds away. This setting stays on this phone. Your login is kept in the{' '}
        {Platform.OS === 'ios' ? 'Keychain' : 'Android Keystore'}, never in plain storage.
      </Text>

      <SectionTitle>Password</SectionTitle>
      <Card style={styles.card}>
        <ListRow
          icon="key-outline"
          label="Change password"
          value={user.password_changed_at ? `Changed ${timeAgo(user.password_changed_at)}` : undefined}
          onPress={() => setPasswordOpen(true)}
          last
        />
      </Card>
      <Text style={styles.note}>Changing it signs out every other device and sends a heads-up to {user.email}.</Text>

      <SectionTitle>Where you&apos;re signed in</SectionTitle>
      <Card style={styles.card}>
        {sessionsError ? (
          <ListRow icon="cloud-offline-outline" label={sessionsError}
            value="Retry"
            onPress={() => {
              // Back to the loading row while it tries again.
              setSessionsError(null);
              loadSessions();
            }}
            last
          />
        ) : !sessions ? (
          <ListRow icon="phone-portrait-outline" label="Loading devices…" last />
        ) : (
          sessions.map((session, i) => (
            <View key={session.id} style={[styles.session, i < sessions.length - 1 && styles.sessionDivider]}>
              <View style={[styles.sessionIcon, session.current && styles.sessionIconCurrent]}>
                <Ionicons name="phone-portrait-outline" size={18} color={session.current ? theme.colors.ink : theme.colors.text} />
              </View>
              <View style={styles.flex}>
                <Text style={styles.sessionName} numberOfLines={1}>
                  {session.device}
                </Text>
                <Text style={styles.sessionMeta}>
                  {session.current
                    ? 'This phone'
                    : session.last_used_at
                      ? `Last used ${timeAgo(session.last_used_at)}`
                      : `Signed in ${timeAgo(session.created_at)}`}
                </Text>
              </View>
              {session.current ? null : (
                <Button label="Sign out" variant="secondary" size="sm" loading={revoking === session.id} onPress={() => revoke(session)} />
              )}
            </View>
          ))
        )}
      </Card>
      {others.length > 0 ? (
        <View style={styles.revokeAll}>
          <Button
            label={`Sign out of ${others.length === 1 ? 'the other device' : `all ${others.length} other devices`}`}
            variant="outline"
            icon="log-out-outline"
            loading={revoking === 'others'}
            onPress={revokeOthers}
          />
        </View>
      ) : null}
      <Text style={styles.note}>
        See a device you don&apos;t recognise? Sign it out, then change your password. We email you whenever a new device signs in.
      </Text>

      <Sheet visible={passwordOpen} onClose={closePassword} title="Change password" subtitle="At least 8 characters, with a letter and a number.">
        <View style={styles.sheet}>
          <TextField
            label="Current password"
            value={current}
            onChangeText={setCurrent}
            secureTextEntry
            autoFocus
            autoComplete="current-password"
            textContentType="password"
            error={errors.current}
          />
          <TextField
            label="New password"
            value={next}
            onChangeText={setNext}
            secureTextEntry
            autoComplete="new-password"
            textContentType="newPassword"
            error={errors.next}
          />
          <Button label="Update password" icon="key-outline" loading={saving} disabled={!current || next.length < 8} onPress={changePassword} />
          <Button label="Cancel" variant="ghost" onPress={closePassword} />
        </View>
      </Sheet>
    </Screen>
  );
}

const styles = StyleSheet.create({
  flex: { flex: 1 },
  card: { paddingVertical: 0 },
  note: { color: theme.colors.faint, fontSize: 13, lineHeight: 18, marginTop: theme.space(1.25), marginBottom: theme.space(2.5) },
  session: { flexDirection: 'row', alignItems: 'center', gap: theme.space(1.5), paddingVertical: theme.space(1.5) },
  sessionDivider: { borderBottomWidth: StyleSheet.hairlineWidth, borderBottomColor: theme.colors.border },
  sessionIcon: {
    width: 34,
    height: 34,
    borderRadius: 11,
    alignItems: 'center',
    justifyContent: 'center',
    backgroundColor: theme.colors.elevated,
  },
  sessionIconCurrent: { backgroundColor: theme.colors.mint },
  sessionName: { color: theme.colors.text, fontSize: theme.font.md, fontWeight: '600' },
  sessionMeta: { color: theme.colors.muted, fontSize: theme.font.xs, marginTop: 2 },
  revokeAll: { marginTop: theme.space(1.5) },
  sheet: { marginTop: theme.space(2), gap: theme.space(1) },
});
