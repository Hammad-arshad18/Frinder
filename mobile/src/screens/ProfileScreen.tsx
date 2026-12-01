import { Ionicons } from '@expo/vector-icons';
import { Image } from 'expo-image';
import { router, useFocusEffect } from 'expo-router';
import React, { useCallback, useState } from 'react';
import { Pressable, RefreshControl, ScrollView, StyleSheet, Text, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { endpoints } from '../api/endpoints';
import type { Quota } from '../api/types';
import { useToast } from '../components/Toast';
import { Banner, Button, Card, IconButton, ListRow, ProgressBar, Tag } from '../components/ui';
import { useActivity } from '../context/ActivityContext';
import { useAuth } from '../context/AuthContext';
import { genderLabel, heightLabel, preferenceLabel } from '../lib/format';
import { goalOf } from '../lib/profileOptions';
import { display, squircle, theme } from '../theme';
import { errorMessage } from '../utils/errors';

function nextTip(completeness: number, photos: number, hasBio: boolean, interests: number, prompts: number): string | null {
  if (photos < 3) return `Add ${3 - photos} more photo${3 - photos === 1 ? '' : 's'}. Profiles with 3 or more get far more matches.`;
  if (!hasBio) return 'Write a short bio so people have something to reply to.';
  if (prompts < 1) return 'Answer a prompt. It gives people an easy way to start talking.';
  if (interests < 3) return 'Pick a few interests to find people you click with.';
  if (completeness < 100) return 'Almost there. Add your relationship goal and height to finish.';
  return null;
}

export default function ProfileScreen() {
  const { user, refreshUser, updateProfile } = useAuth();
  const { likesCount } = useActivity();
  const [quota, setQuota] = useState<Quota | null>(null);
  const [refreshing, setRefreshing] = useState(false);
  const [resuming, setResuming] = useState(false);
  const toast = useToast();

  const resume = async () => {
    if (resuming) return;
    setResuming(true);
    try {
      await updateProfile({ paused: false });
      toast.show('Welcome back. People can see you again.', 'success');
    } catch (e) {
      toast.show(errorMessage(e), 'error');
    } finally {
      setResuming(false);
    }
  };

  useFocusEffect(
    useCallback(() => {
      endpoints.quota().then(setQuota).catch(() => {});
    }, []),
  );

  const refresh = async () => {
    setRefreshing(true);
    await Promise.all([refreshUser().catch(() => null), endpoints.quota().then(setQuota).catch(() => {})]);
    setRefreshing(false);
  };

  if (!user) return null;

  const completeness = user.profile_completeness ?? 0;
  const photos = user.photo_items ?? [];
  const pending = photos.filter((p) => p.status === 'pending').length;
  const rejected = photos.filter((p) => p.status === 'rejected').length;
  const goal = goalOf(user.relationship_goal);
  const tip = nextTip(completeness, photos.length, !!user.bio, user.interests.length, user.prompts.length);
  const about = [user.job_title, user.city, user.height_cm ? heightLabel(user.height_cm)!.split(' (')[0] : null].filter(Boolean) as string[];
  const preview = () => router.push({ pathname: '/user/[id]', params: { id: String(user.id) } });

  return (
    <SafeAreaView style={styles.safe} edges={['top']}>
      <ScrollView
        contentContainerStyle={styles.content}
        refreshControl={<RefreshControl refreshing={refreshing} onRefresh={refresh} tintColor={theme.colors.accent} />}
        showsVerticalScrollIndicator={false}
      >
        <View style={styles.topBar}>
          <Text style={styles.title} accessibilityRole="header">
            Profile
          </Text>
          <IconButton icon="settings-outline" label="Settings" onPress={() => router.push('/settings')} />
        </View>

        <View style={styles.identity}>
          <Pressable
            onPress={user.photo_url ? preview : () => router.push('/profile-edit')}
            accessibilityRole="button"
            accessibilityLabel={user.photo_url ? 'Preview your profile as others see it' : 'Add your first photo'}
            style={({ pressed }) => [styles.photo, pressed && styles.pressed]}
          >
            {user.photo_url ? (
              <Image source={{ uri: user.photo_url }} style={StyleSheet.absoluteFill} contentFit="cover" transition={200} accessibilityLabel="Your main photo" />
            ) : (
              <Ionicons name="camera" size={30} color={theme.colors.muted} />
            )}
          </Pressable>
          <View style={styles.identityBody}>
            <Text style={styles.name} numberOfLines={2}>
              {user.name}
              {user.age ? <Text style={styles.age}>{`  ${user.age}`}</Text> : null}
            </Text>
            <Text style={styles.meta} numberOfLines={2}>
              {about.length ? about.join(', ') : 'Tell people a little about you'}
            </Text>
            {goal ? (
              <View style={styles.goal}>
                <Ionicons name={goal.icon} size={13} color={theme.colors.ink} />
                <Text style={styles.goalText} numberOfLines={1}>
                  {goal.short}
                </Text>
              </View>
            ) : null}
          </View>
        </View>

        <View style={styles.identityActions}>
          <Button label="Edit profile" icon="create-outline" size="sm" onPress={() => router.push('/profile-edit')} style={styles.flex} />
          <Button label="Preview" icon="eye-outline" size="sm" variant="secondary" onPress={preview} style={styles.flex} />
        </View>

        {user.paused ? (
          <Banner
            tone="warning"
            icon="pause-circle-outline"
            text="Your profile is paused. New people can't see you, but your chats still work."
            action={{ label: 'Resume', onPress: resume, busy: resuming }}
          />
        ) : null}

        <View style={styles.stats}>
          <Stat
            icon="heart"
            color={theme.colors.accent}
            value={likesCount}
            label={likesCount === 1 ? 'person likes you' : 'people like you'}
            onPress={() => router.push('/likes')}
          />
          <Stat icon="star" color={theme.colors.superLike} value={quota?.super_likes_remaining ?? '–'} label="super likes left today" />
          <Stat icon="arrow-undo" color={theme.colors.rewind} value={quota?.rewinds_remaining ?? '–'} label="rewinds left today" />
        </View>

        {completeness < 100 || tip ? (
          <Card style={styles.card}>
            <View style={styles.completeRow}>
              <Text style={styles.completeLabel}>Profile strength</Text>
              <Text style={styles.completeValue}>{completeness}%</Text>
            </View>
            <ProgressBar value={completeness} color={completeness >= 80 ? theme.colors.success : theme.colors.accent} />
            {tip ? <Text style={styles.tip}>{tip}</Text> : null}
          </Card>
        ) : null}

        {pending ? (
          <Banner tone="info" icon="hourglass-outline" text={`${pending} photo${pending > 1 ? 's are' : ' is'} being reviewed. Only you can see ${pending > 1 ? 'them' : 'it'} for now.`} />
        ) : null}
        {rejected ? (
          <Banner
            tone="danger"
            icon="image-outline"
            text={`${rejected} photo${rejected > 1 ? 's were' : ' was'} removed for not meeting our photo guidelines.`}
            action={{ label: 'Replace', onPress: () => router.push('/profile-edit') }}
          />
        ) : null}

        <Card style={styles.rows}>
          <ListRow icon="heart" label="Looking for" value={preferenceLabel(user.interested_in)} onPress={() => router.push('/filters')} />
          <ListRow
            icon="options"
            label="Age & distance"
            value={user.preferences ? `${user.preferences.age_min}–${user.preferences.age_max}, ${user.preferences.max_distance_km} km` : undefined}
            onPress={() => router.push('/filters')}
          />
          <ListRow icon="person" label="I am" value={genderLabel(user.gender)} onPress={() => router.push('/profile-edit')} />
          <ListRow
            icon="sparkles"
            label="Relationship goal"
            value={goal?.short ?? 'Add'}
            onPress={() => router.push('/profile-edit')}
            last
          />
        </Card>

        {user.interests.length ? (
          <Card style={styles.card}>
            <Text style={styles.cardLabel}>Your interests</Text>
            <View style={styles.tags}>
              {user.interests.map((i) => (
                <Tag key={i} label={i} />
              ))}
            </View>
          </Card>
        ) : null}

        <Text style={styles.free}>Frinder is free forever. No subscriptions, no ads.</Text>
      </ScrollView>
    </SafeAreaView>
  );
}

/** A colour block with one big number on it. */
function Stat({
  icon,
  color,
  value,
  label,
  onPress,
}: {
  icon: React.ComponentProps<typeof Ionicons>['name'];
  color: string;
  value: number | string;
  label: string;
  onPress?: () => void;
}) {
  return (
    <Pressable
      style={({ pressed }) => [styles.stat, { backgroundColor: color }, pressed && onPress && styles.pressed]}
      onPress={onPress}
      disabled={!onPress}
      accessibilityRole={onPress ? 'button' : undefined}
      accessibilityLabel={`${value} ${label}`}
    >
      <Ionicons name={icon} size={18} color={theme.colors.ink} />
      <Text style={styles.statValue} numberOfLines={1} adjustsFontSizeToFit>
        {value}
      </Text>
      <Text style={styles.statLabel}>{label}</Text>
    </Pressable>
  );
}

const styles = StyleSheet.create({
  safe: { flex: 1, backgroundColor: theme.colors.bg },
  flex: { flex: 1 },
  content: { paddingHorizontal: theme.space(2.5), paddingTop: theme.space(1), gap: theme.space(2), paddingBottom: theme.space(4) },
  topBar: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between' },
  title: { color: theme.colors.text, ...display.title },
  pressed: { opacity: 0.85, transform: [{ scale: 0.98 }] },

  identity: { flexDirection: 'row', alignItems: 'center', gap: theme.space(2) },
  photo: {
    width: 108,
    height: 136,
    borderRadius: 30,
    overflow: 'hidden',
    alignItems: 'center',
    justifyContent: 'center',
    backgroundColor: theme.colors.cardAlt,
    ...squircle,
  },
  identityBody: { flex: 1, alignItems: 'flex-start', gap: 6 },
  name: { color: theme.colors.text, ...display.title },
  age: { fontFamily: theme.fonts.displayMedium, color: theme.colors.muted, fontSize: 26, letterSpacing: -0.4 },
  meta: { color: theme.colors.muted, fontSize: 15, lineHeight: 21 },
  goal: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 5,
    height: 28,
    maxWidth: '100%',
    paddingHorizontal: 11,
    borderRadius: 14,
    backgroundColor: theme.colors.gold,
    marginTop: 2,
  },
  goalText: { flexShrink: 1, color: theme.colors.ink, fontSize: 13, fontWeight: '700' },
  identityActions: { flexDirection: 'row', gap: theme.space(1) },

  stats: { flexDirection: 'row', gap: theme.space(1) },
  stat: {
    flex: 1,
    minHeight: 132,
    justifyContent: 'space-between',
    padding: theme.space(1.75),
    borderRadius: theme.radius.lg,
    ...squircle,
  },
  statValue: { color: theme.colors.ink, fontFamily: theme.fonts.displayBold, fontSize: 40, lineHeight: 44, letterSpacing: -1.5 },
  statLabel: { color: theme.colors.ink, fontSize: 13, fontWeight: '600', lineHeight: 16 },

  card: { gap: theme.space(1.25) },
  rows: { paddingVertical: theme.space(0.5) },
  completeRow: { flexDirection: 'row', justifyContent: 'space-between', alignItems: 'baseline' },
  completeLabel: { color: theme.colors.text, fontSize: theme.font.md, fontWeight: '700' },
  completeValue: { color: theme.colors.text, fontFamily: theme.fonts.display, fontSize: theme.font.lg, fontVariant: ['tabular-nums'] },
  tip: { color: theme.colors.muted, fontSize: theme.font.sm, lineHeight: 20 },
  cardLabel: { color: theme.colors.muted, fontSize: theme.font.sm, fontWeight: '600' },
  tags: { flexDirection: 'row', flexWrap: 'wrap', gap: theme.space(1) },
  free: { color: theme.colors.faint, fontSize: 13, textAlign: 'center', paddingVertical: theme.space(1) },
});
