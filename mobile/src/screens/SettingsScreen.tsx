import Constants from 'expo-constants';
import { router } from 'expo-router';
import React, { useState } from 'react';
import { Alert, Linking, Share, StyleSheet, Text, View } from 'react-native';
import { endpoints } from '../api/endpoints';
import type { NotificationPrefs } from '../api/types';
import { Header } from '../components/Header';
import { Screen } from '../components/Screen';
import { Sheet } from '../components/Sheet';
import { useToast } from '../components/Toast';
import { Button, Card, ListRow, SectionTitle, Stepper, TextField, ToggleRow } from '../components/ui';
import { useActivity } from '../context/ActivityContext';
import { useAppLock } from '../context/AppLockContext';
import { useAuth } from '../context/AuthContext';
import { activeFilterCount } from '../lib/filters';
import { theme } from '../theme';
import { errorMessage } from '../utils/errors';

const hour = (h: number) => `${String(h).padStart(2, '0')}:00`;

export default function SettingsScreen() {
  const { user, updateProfile, signOut, deleteAccount } = useAuth();
  const { pushStatus, enablePush } = useActivity();
  const appLock = useAppLock();
  const toast = useToast();
  const [deleteOpen, setDeleteOpen] = useState(false);
  const [password, setPassword] = useState('');
  const [deleting, setDeleting] = useState(false);
  const [exporting, setExporting] = useState(false);
  const [signingOut, setSigningOut] = useState(false);
  const [enablingPush, setEnablingPush] = useState(false);

  if (!user) return null;
  const notif = user.preferences?.notifications;
  const quiet = notif?.quiet_hours_start != null && notif?.quiet_hours_end != null;

  const setNotif = async (patch: Partial<NotificationPrefs>) => {
    try {
      await updateProfile({ notifications: patch, timezone: Intl.DateTimeFormat().resolvedOptions().timeZone });
    } catch (e) {
      toast.show(errorMessage(e), 'error');
    }
  };

  const exportData = async () => {
    setExporting(true);
    try {
      const data = await endpoints.exportData();
      await Share.share({ title: 'My Frinder data', message: JSON.stringify(data, null, 2) });
    } catch (e) {
      toast.show(errorMessage(e), 'error');
    } finally {
      setExporting(false);
    }
  };

  const confirmDelete = async () => {
    setDeleting(true);
    try {
      await deleteAccount(password);
    } catch (e) {
      toast.show(errorMessage(e), 'error');
      setDeleting(false);
    }
  };

  const logout = () =>
    Alert.alert('Log out?', undefined, [
      { text: 'Cancel', style: 'cancel' },
      {
        text: 'Log out',
        style: 'destructive',
        onPress: async () => {
          setSigningOut(true);
          try {
            await signOut();
          } finally {
            setSigningOut(false);
          }
        },
      },
    ]);

  const pushOff = pushStatus !== 'granted';
  const extraFilters = activeFilterCount(user.preferences?.filters);

  return (
    <Screen scroll header={<Header title="Settings" />}>
      <SectionTitle>Discovery</SectionTitle>
      <Card style={styles.card}>
        <ListRow
          icon="options-outline"
          label="Discovery filters"
          value={
            user.preferences
              ? `${user.preferences.age_min}–${user.preferences.age_max}, ${user.preferences.max_distance_km} km${extraFilters ? `, +${extraFilters}` : ''}`
              : undefined
          }
          onPress={() => router.push('/filters')}
        />
        <ListRow icon="create-outline" label="Edit profile" onPress={() => router.push('/profile-edit')} />
        <ToggleRow
          icon="pause-circle-outline"
          label="Pause my profile"
          description="Hide from Discover and Likes. Your matches and chats stay as they are."
          value={!!user.paused}
          onChange={async (paused) => {
            try {
              await updateProfile({ paused });
              toast.show(paused ? "Profile paused. New people won't see you." : 'Welcome back. People can see you again.', 'success');
            } catch (e) {
              toast.show(errorMessage(e), 'error');
            }
          }}
          last
        />
      </Card>

      <SectionTitle>Notifications</SectionTitle>
      <Card style={styles.card}>
        {pushOff ? (
          <ListRow
            icon="notifications-off-outline"
            iconColor={theme.colors.warning}
            label="Push notifications are off"
            value="Turn on"
            busy={enablingPush}
            onPress={async () => {
              setEnablingPush(true);
              try {
                const granted = await enablePush();
                if (!granted) Linking.openSettings();
              } catch (e) {
                toast.show(errorMessage(e), 'error');
              } finally {
                setEnablingPush(false);
              }
            }}
          />
        ) : null}
        <ToggleRow icon="heart-outline" label="New matches" value={notif?.matches ?? true} onChange={(v) => setNotif({ matches: v })} />
        <ToggleRow icon="chatbubble-outline" label="Messages" value={notif?.messages ?? true} onChange={(v) => setNotif({ messages: v })} />
        <ToggleRow
          icon="moon-outline"
          label="Quiet hours"
          description={quiet ? `No pushes ${hour(notif!.quiet_hours_start!)}–${hour(notif!.quiet_hours_end!)}` : 'Silence pushes overnight'}
          value={quiet}
          onChange={(v) => setNotif(v ? { quiet_hours_start: 22, quiet_hours_end: 8 } : { quiet_hours_start: null, quiet_hours_end: null })}
          last={!quiet}
        />
        {quiet ? (
          <View style={styles.quiet}>
            <Stepper label="From" value={notif!.quiet_hours_start!} min={0} max={23} format={hour} onChange={(v) => setNotif({ quiet_hours_start: v })} />
            <Stepper label="Until" value={notif!.quiet_hours_end!} min={0} max={23} format={hour} onChange={(v) => setNotif({ quiet_hours_end: v })} />
          </View>
        ) : null}
        <Text style={styles.note}>We never tell you who liked you — that&apos;s a paywall trick, and Frinder has no paywall.</Text>
      </Card>

      <SectionTitle>Privacy & security</SectionTitle>
      <Card style={styles.card}>
        <ListRow
          icon="eye-off-outline"
          iconColor={theme.colors.lilac}
          label="Privacy"
          value={user.privacy?.incognito ? 'Incognito' : undefined}
          onPress={() => router.push('/privacy')}
        />
        <ListRow
          icon="lock-closed-outline"
          iconColor={theme.colors.mint}
          label="Security"
          value={appLock.enabled ? 'App lock on' : undefined}
          onPress={() => router.push('/security')}
          last
        />
      </Card>

      <SectionTitle>Safety</SectionTitle>
      <Card style={styles.card}>
        <ListRow icon="ban-outline" iconColor={theme.colors.warning} label="Blocked accounts" onPress={() => router.push('/blocked-users')} />
        <ListRow icon="shield-checkmark-outline" iconColor={theme.colors.success} label="Dating safety tips" onPress={() => router.push('/legal/safety')} />
        <ListRow icon="people-outline" iconColor={theme.colors.info} label="Community guidelines" onPress={() => router.push('/legal/guidelines')} last />
      </Card>

      <SectionTitle>Legal</SectionTitle>
      <Card style={styles.card}>
        <ListRow icon="document-text-outline" label="Terms of Service" onPress={() => router.push('/legal/terms')} />
        <ListRow icon="lock-closed-outline" label="Privacy Policy" onPress={() => router.push('/legal/privacy')} last />
      </Card>

      <SectionTitle>Account</SectionTitle>
      <Card style={styles.card}>
        <ListRow icon="mail-outline" label="Email" value={user.email} />
        <ListRow icon="download-outline" iconColor={theme.colors.info} label={exporting ? 'Preparing your data…' : 'Download my data'} busy={exporting} onPress={exportData} />
        <ListRow icon="log-out-outline" label={signingOut ? 'Logging out…' : 'Log out'} busy={signingOut} onPress={logout} />
        <ListRow icon="trash-outline" label="Delete account" destructive onPress={() => setDeleteOpen(true)} last />
      </Card>

      <Text style={styles.version}>
        Frinder {Constants.expoConfig?.version ?? ''}, free forever.{'\n'}No subscriptions, no ads, no tracking.
      </Text>

      <Sheet
        visible={deleteOpen}
        onClose={() => setDeleteOpen(false)}
        title="Delete your account?"
        subtitle="Your profile, matches and messages disappear immediately and are permanently erased after 30 days. This can't be undone."
      >
        <View style={styles.sheet}>
          <TextField label="Confirm with your password" value={password} onChangeText={setPassword} secureTextEntry autoFocus />
          <Button label="Delete my account" variant="danger" icon="trash-outline" loading={deleting} disabled={!password} onPress={confirmDelete} />
          <Button label="Keep my account" variant="ghost" onPress={() => setDeleteOpen(false)} />
        </View>
      </Sheet>
    </Screen>
  );
}

const styles = StyleSheet.create({
  card: { paddingVertical: 0, marginBottom: theme.space(2) },
  quiet: { paddingBottom: theme.space(1), borderBottomWidth: StyleSheet.hairlineWidth, borderBottomColor: theme.colors.border },
  note: { color: theme.colors.faint, fontSize: theme.font.xs, lineHeight: 17, paddingVertical: theme.space(1.5) },
  version: { color: theme.colors.faint, fontSize: theme.font.xs, textAlign: 'center', lineHeight: 18, marginTop: theme.space(1) },
  sheet: { marginTop: theme.space(2), gap: theme.space(1) },
});
