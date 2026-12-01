import { router } from 'expo-router';
import React from 'react';
import { StyleSheet, Text } from 'react-native';
import type { PrivacySettings } from '../api/types';
import { Header } from '../components/Header';
import { Screen } from '../components/Screen';
import { useToast } from '../components/Toast';
import { Banner, Card, ListRow, SectionTitle, ToggleRow } from '../components/ui';
import { useAuth } from '../context/AuthContext';
import { theme } from '../theme';
import { errorMessage } from '../utils/errors';

export default function PrivacyScreen() {
  const { user, updateProfile } = useAuth();
  const toast = useToast();

  if (!user) return null;

  const privacy: PrivacySettings = {
    hide_distance: false,
    hide_age: false,
    hide_activity: false,
    read_receipts: true,
    incognito: false,
    ...user.privacy,
  };
  const previews = user.preferences?.notifications?.previews ?? true;

  const set = async (patch: Partial<PrivacySettings>, done?: string) => {
    try {
      await updateProfile({ privacy: patch });
      if (done) toast.show(done, 'success');
    } catch (e) {
      toast.show(errorMessage(e), 'error');
    }
  };

  const save = async (work: Promise<unknown>) => {
    try {
      await work;
    } catch (e) {
      toast.show(errorMessage(e), 'error');
    }
  };

  return (
    <Screen scroll header={<Header title="Privacy" />}>
      {user.paused ? (
        <Banner tone="warning" icon="pause-circle-outline" text="Your profile is paused, so nobody new can see it at all right now." />
      ) : null}

      <SectionTitle>Who can see me</SectionTitle>
      <Card style={styles.card}>
        <ToggleRow
          icon="glasses"
          iconColor={theme.colors.lilac}
          label="Incognito"
          description="Only people you like can see your profile. Everyone else never comes across you."
          value={privacy.incognito}
          onChange={(v) => set({ incognito: v }, v ? "You're incognito. Only people you like will see you." : "Incognito is off. You're back in people's decks.")}
        />
        <ToggleRow
          icon="pause-circle-outline"
          label="Pause my profile"
          description="Hide from Discover and Likes completely. Matches and chats stay."
          value={!!user.paused}
          onChange={(paused) => save(updateProfile({ paused }))}
          last
        />
      </Card>
      <Text style={styles.note}>Incognito costs money on most dating apps. Here it&apos;s a switch.</Text>

      <SectionTitle>What my profile shows</SectionTitle>
      <Card style={styles.card}>
        <ToggleRow
          icon="navigate-outline"
          label="Hide my distance"
          description="People see your city if you added one, but not how far away you are."
          value={privacy.hide_distance}
          onChange={(v) => set({ hide_distance: v })}
        />
        <ToggleRow
          icon="calendar-outline"
          label="Hide my age"
          description="Your age still decides who you're shown to. It just isn't printed on your profile."
          value={privacy.hide_age}
          onChange={(v) => set({ hide_age: v })}
        />
        <ToggleRow
          icon="pulse-outline"
          label="Hide when I'm active"
          description={'No "Active today" on your profile, and no hints about how fast you reply.'}
          value={privacy.hide_activity}
          onChange={(v) => set({ hide_activity: v })}
          last
        />
      </Card>
      <Text style={styles.note}>Your exact location is never shown to anyone, whatever these are set to.</Text>

      <SectionTitle>Chats and notifications</SectionTitle>
      <Card style={styles.card}>
        <ToggleRow
          icon="checkmark-done-outline"
          label="Read receipts"
          description={'Let people see "Seen" when you read a message. Turn it off and you won\'t see theirs either.'}
          value={privacy.read_receipts}
          onChange={(v) => set({ read_receipts: v })}
        />
        <ToggleRow
          icon="eye-off-outline"
          label="Show message previews"
          description={previews ? 'Notifications show who wrote and what they said.' : 'Notifications only say "You have a new message."'}
          value={previews}
          onChange={(v) => save(updateProfile({ notifications: { previews: v } }))}
          last
        />
      </Card>

      <SectionTitle>My data</SectionTitle>
      <Card style={styles.card}>
        <ListRow icon="ban-outline" label="Blocked accounts" onPress={() => router.push('/blocked-users')} />
        <ListRow icon="lock-closed-outline" label="Privacy Policy" onPress={() => router.push('/legal/privacy')} last />
      </Card>
      <Text style={styles.note}>You can download everything Frinder holds about you, or delete your account, from Settings.</Text>
    </Screen>
  );
}

const styles = StyleSheet.create({
  card: { paddingVertical: 0 },
  note: { color: theme.colors.faint, fontSize: 13, lineHeight: 18, marginTop: theme.space(1.25), marginBottom: theme.space(2.5) },
});
