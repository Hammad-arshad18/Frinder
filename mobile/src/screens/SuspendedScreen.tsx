import { Ionicons } from '@expo/vector-icons';
import { router } from 'expo-router';
import React, { useState } from 'react';
import { Alert, Share, StyleSheet, Text, View } from 'react-native';
import { endpoints } from '../api/endpoints';
import { Screen } from '../components/Screen';
import { Sheet } from '../components/Sheet';
import { Button, Card, ListRow, TextField } from '../components/ui';
import { useAuth } from '../context/AuthContext';
import { display, theme } from '../theme';
import { errorMessage } from '../utils/errors';

/** Shown instead of the app when moderation has suspended or banned the account. */
export default function SuspendedScreen() {
  const { user, signOut, deleteAccount, refreshUser } = useAuth();
  const [deleting, setDeleting] = useState(false);
  const [password, setPassword] = useState('');
  const [busy, setBusy] = useState(false);
  const [exporting, setExporting] = useState(false);
  const [checking, setChecking] = useState(false);
  const [signingOut, setSigningOut] = useState(false);
  const banned = user?.account_status === 'banned';

  const exportData = async () => {
    if (exporting) return;
    setExporting(true);
    try {
      const data = await endpoints.exportData();
      await Share.share({ title: 'My Frinder data', message: JSON.stringify(data, null, 2) });
    } catch (e) {
      Alert.alert('Could not export', errorMessage(e));
    } finally {
      setExporting(false);
    }
  };

  const checkStatus = async () => {
    if (checking) return;
    setChecking(true);
    try {
      // If the review is over, the account state changes and this screen is replaced.
      const me = await refreshUser();
      if (me && (me.account_status === 'suspended' || me.account_status === 'banned')) {
        Alert.alert('No change yet', 'Your account is still under review. We will email you when it is done.');
      }
    } catch (e) {
      Alert.alert('Could not check', errorMessage(e));
    } finally {
      setChecking(false);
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

  const confirmDelete = async () => {
    setBusy(true);
    try {
      await deleteAccount(password);
    } catch (e) {
      Alert.alert('Could not delete account', errorMessage(e));
      setBusy(false);
    }
  };

  return (
    <Screen scroll>
      <View style={[styles.icon, { backgroundColor: banned ? theme.colors.danger : theme.colors.warning }]}>
        <Ionicons name={banned ? 'ban' : 'pause'} size={38} color={theme.colors.ink} />
      </View>
      <Text style={styles.title} accessibilityRole="header">
        {banned ? 'Your account has been banned' : 'Your account is under review'}
      </Text>
      <Text style={styles.subtitle}>
        {banned
          ? 'This account broke our Community Guidelines and can no longer use Frinder.'
          : 'Our safety team is reviewing your account. Your profile is hidden until the review is done — this usually takes less than 48 hours.'}
      </Text>
      {user?.status_reason ? (
        <Card style={styles.reason}>
          <Text style={styles.reasonLabel}>Reason</Text>
          <Text style={styles.reasonText}>{user.status_reason}</Text>
        </Card>
      ) : null}

      <Card style={styles.list}>
        <ListRow icon="document-text-outline" label="Community Guidelines" onPress={() => router.push('/legal/guidelines')} />
        <ListRow icon="refresh-outline" iconColor={theme.colors.info} label="Check status again" busy={checking} onPress={checkStatus} />
        <ListRow icon="download-outline" iconColor={theme.colors.info} label="Download my data" busy={exporting} onPress={exportData} />
        <ListRow icon="trash-outline" label="Delete my account" destructive onPress={() => setDeleting(true)} last />
      </Card>

      <Button label="Log out" variant="secondary" loading={signingOut} onPress={logOut} style={styles.logout} />

      <Sheet
        visible={deleting}
        onClose={() => setDeleting(false)}
        title="Delete account"
        subtitle="Your profile disappears now and everything is erased after 30 days. Enter your password to confirm."
      >
        <View style={styles.sheetBody}>
          <TextField label="Password" value={password} onChangeText={setPassword} secureTextEntry autoFocus />
          <Button label="Delete permanently" variant="danger" loading={busy} disabled={!password} onPress={confirmDelete} />
        </View>
      </Sheet>
    </Screen>
  );
}

const styles = StyleSheet.create({
  icon: {
    width: 80,
    height: 80,
    borderRadius: 28,
    alignItems: 'center',
    justifyContent: 'center',
    transform: [{ rotate: '-6deg' }],
    marginTop: theme.space(5),
    marginBottom: theme.space(3),
  },
  title: { color: theme.colors.text, ...display.title },
  subtitle: { color: theme.colors.muted, fontSize: theme.font.md, lineHeight: 23, marginTop: theme.space(1) },
  reason: { marginTop: theme.space(2.5) },
  reasonLabel: { color: theme.colors.muted, fontSize: theme.font.sm, fontWeight: '600' },
  reasonText: { color: theme.colors.text, fontSize: theme.font.md, marginTop: 4 },
  list: { marginTop: theme.space(3), paddingVertical: 0 },
  logout: { marginTop: theme.space(3) },
  sheetBody: { marginTop: theme.space(2), gap: theme.space(1) },
});
