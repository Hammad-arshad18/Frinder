import { Ionicons } from '@expo/vector-icons';
import { Image } from 'expo-image';
import { LinearGradient } from 'expo-linear-gradient';
import React, { useMemo, useState } from 'react';
import { Pressable, StyleSheet, Text, View } from 'react-native';
import type { User } from '../api/types';
import { useAuth } from '../context/AuthContext';
import { distanceLabel, heightLabel } from '../lib/format';
import { haptic } from '../lib/haptics';
import { goalOf } from '../lib/profileOptions';
import { blockColor, display, squircle, theme } from '../theme';

type IconName = React.ComponentProps<typeof Ionicons>['name'];

export function photosOf(user: User): { uri: string; color: string | null }[] {
  if (user.photo_items?.length) {
    return user.photo_items.map((p) => ({ uri: p.url, color: p.placeholder_color }));
  }
  const urls = user.photos?.length ? user.photos : user.photo_url ? [user.photo_url] : [];
  return urls.map((uri) => ({ uri, color: null }));
}

/** One fact about someone, set straight on the photo: icon and a few words, no pill. */
function Fact({ icon, label }: { icon: IconName; label: string }) {
  return (
    <View style={styles.fact}>
      <Ionicons name={icon} size={15} color={theme.colors.white} />
      <Text style={styles.factText} numberOfLines={1}>
        {label}
      </Text>
    </View>
  );
}

/**
 * The full-bleed card in the deck. Tap the left/right side to flip through photos,
 * tap the name for the full profile. Each photo after the first shows one of their prompts,
 * so flipping through reads like a short conversation rather than a slideshow.
 */
export function ProfileCard({
  user,
  onOpenProfile,
  onMore,
  interactive = true,
}: {
  user: User;
  onOpenProfile?: () => void;
  /** Opens the report / block sheet. */
  onMore?: () => void;
  interactive?: boolean;
}) {
  const { user: me } = useAuth();
  const photos = photosOf(user);
  const [index, setIndex] = useState(0);
  const current = photos[index];

  const shared = useMemo(() => {
    const mine = new Set(me?.interests ?? []);
    return new Set(user.interests.filter((i) => mine.has(i)));
  }, [me?.interests, user.interests]);

  // Shared interests first so the overlap is the first thing you see.
  const interests = useMemo(
    () => [...user.interests].sort((a, b) => Number(shared.has(b)) - Number(shared.has(a))).slice(0, 4),
    [user.interests, shared],
  );

  const step = (delta: number) => {
    const next = index + delta;
    if (next < 0 || next >= photos.length) {
      haptic.warning();
      return;
    }
    haptic.tap();
    setIndex(next);
  };

  const goal = goalOf(user.relationship_goal);
  const distance = distanceLabel(user.distance_km) ?? user.city;
  const height = user.height_cm ? heightLabel(user.height_cm)?.split(' (')[0] : null;
  // Shared interests are already ticked in the tags below, so lead with a different reason when there is one.
  const reasons = user.match?.reasons ?? [];
  const reason = reasons.find((r) => !r.startsWith('You both like')) ?? reasons[0];
  const prompt = index > 0 ? user.prompts[(index - 1) % Math.max(1, user.prompts.length)] : undefined;

  return (
    <View style={styles.card}>
      {current ? (
        <Image
          source={{ uri: current.uri }}
          style={[styles.photo, current.color ? { backgroundColor: current.color } : null]}
          contentFit="cover"
          transition={150}
          recyclingKey={`${user.id}-${index}`}
          accessibilityLabel={`Photo ${index + 1} of ${photos.length} of ${user.name}`}
        />
      ) : (
        <View style={[styles.photo, styles.placeholder]}>
          <Text style={styles.placeholderText}>{user.name.charAt(0)}</Text>
        </View>
      )}

      <LinearGradient colors={['rgba(0,0,0,0.5)', 'rgba(0,0,0,0)']} style={styles.topShade} pointerEvents="none" />
      <LinearGradient colors={theme.colors.scrim} locations={[0, 0.4, 1]} style={styles.scrim} pointerEvents="none" />

      {photos.length > 1 ? (
        <View style={styles.bars} pointerEvents="none">
          {photos.map((_, i) => (
            <View key={i} style={[styles.bar, i === index && styles.barActive]} />
          ))}
        </View>
      ) : null}

      {interactive && photos.length > 1 ? (
        <View style={styles.tapZones}>
          <Pressable style={styles.flex} onPress={() => step(-1)} accessibilityLabel="Previous photo" />
          <Pressable style={styles.flex} onPress={() => step(1)} accessibilityLabel="Next photo" />
        </View>
      ) : null}

      {user.super_liked_you ? (
        <View style={[styles.badge, styles.badgeSun]} pointerEvents="none">
          <Ionicons name="star" size={14} color={theme.colors.ink} />
          <Text style={styles.badgeText}>Super liked you</Text>
        </View>
      ) : user.match?.likes_you ? (
        <View style={[styles.badge, styles.badgePink]} pointerEvents="none">
          <Ionicons name="heart" size={14} color={theme.colors.ink} />
          <Text style={styles.badgeText}>Likes you</Text>
        </View>
      ) : user.match?.tier === 'great' ? (
        <View style={[styles.badge, styles.badgeWhite]} pointerEvents="none">
          <Ionicons name="sparkles" size={13} color={theme.colors.ink} />
          <Text style={styles.badgeText}>Great match</Text>
        </View>
      ) : null}

      {interactive && onMore ? (
        <Pressable
          style={styles.more}
          onPress={onMore}
          hitSlop={10}
          accessibilityRole="button"
          accessibilityLabel={`Report or block ${user.name}`}
        >
          <Ionicons name="ellipsis-horizontal" size={20} color={theme.colors.white} />
        </Pressable>
      ) : null}

      <Pressable
        style={styles.info}
        onPress={onOpenProfile}
        disabled={!interactive || !onOpenProfile}
        accessibilityRole="button"
        accessibilityLabel={`Open ${user.name}'s full profile`}
      >
        <View style={styles.nameRow}>
          <View style={styles.flex}>
            {user.recently_active ? (
              <View style={styles.activeRow}>
                <View style={styles.activeDot} />
                <Text style={styles.activeText}>Active today</Text>
              </View>
            ) : null}
            <Text style={styles.name} numberOfLines={1} adjustsFontSizeToFit minimumFontScale={0.7}>
              {user.name}
              {user.age ? <Text style={styles.age}>{`  ${user.age}`}</Text> : null}
            </Text>
          </View>
          {onOpenProfile ? (
            <View style={styles.infoButton}>
              <Ionicons name="arrow-up" size={20} color={theme.colors.ink} />
            </View>
          ) : null}
        </View>

        {prompt ? (
          <View style={[styles.prompt, { backgroundColor: blockColor(index - 1) }]}>
            <Text style={styles.promptQ}>{prompt.question}</Text>
            <Text style={styles.promptA} numberOfLines={3}>
              {prompt.answer}
            </Text>
          </View>
        ) : (
          <>
            {reason ? (
              <View style={styles.fact}>
                <Ionicons name="sparkles" size={15} color={theme.colors.gold} />
                <Text style={styles.factText} numberOfLines={1}>
                  {reason}
                </Text>
              </View>
            ) : null}

            {user.job_title || distance || height ? (
              <View style={styles.facts}>
                {user.job_title ? <Fact icon="briefcase" label={user.job_title} /> : null}
                {distance ? <Fact icon="location" label={distance} /> : null}
                {height ? <Fact icon="resize" label={height} /> : null}
              </View>
            ) : null}

            {user.bio ? (
              <Text style={styles.bio} numberOfLines={2}>
                {user.bio}
              </Text>
            ) : null}

            {goal || interests.length ? (
              <View style={styles.tags}>
                {goal ? (
                  <View style={[styles.tag, styles.tagGoal]}>
                    <Ionicons name={goal.icon} size={13} color={theme.colors.ink} />
                    <Text style={[styles.tagText, styles.tagTextInk]}>{goal.short}</Text>
                  </View>
                ) : null}
                {interests.map((interest) => {
                  const common = shared.has(interest);
                  return (
                    <View key={interest} style={[styles.tag, common && styles.tagShared]}>
                      {common ? <Ionicons name="checkmark" size={13} color={theme.colors.ink} /> : null}
                      <Text style={[styles.tagText, common && styles.tagTextInk]}>{interest}</Text>
                    </View>
                  );
                })}
              </View>
            ) : null}
          </>
        )}
      </Pressable>
    </View>
  );
}

const styles = StyleSheet.create({
  flex: { flex: 1 },
  card: {
    flex: 1,
    borderRadius: theme.radius.xl,
    overflow: 'hidden',
    backgroundColor: theme.colors.card,
    ...squircle,
  },
  photo: { ...StyleSheet.absoluteFill, backgroundColor: theme.colors.cardAlt },
  placeholder: { alignItems: 'center', justifyContent: 'center' },
  placeholderText: { color: theme.colors.faint, fontSize: 140, fontFamily: theme.fonts.displayBold },
  topShade: { position: 'absolute', left: 0, right: 0, top: 0, height: 120 },
  scrim: { position: 'absolute', left: 0, right: 0, bottom: 0, height: '62%' },
  bars: {
    position: 'absolute',
    top: theme.space(1.5),
    left: theme.space(2),
    right: theme.space(2),
    flexDirection: 'row',
    gap: 4,
  },
  bar: { flex: 1, height: 3, borderRadius: 2, backgroundColor: theme.colors.onPhotoFaint },
  barActive: { backgroundColor: theme.colors.white },
  tapZones: { ...StyleSheet.absoluteFill, bottom: '40%', flexDirection: 'row' },
  more: {
    position: 'absolute',
    top: theme.space(3.5),
    right: theme.space(2),
    width: 40,
    height: 40,
    borderRadius: 20,
    backgroundColor: theme.colors.glass,
    alignItems: 'center',
    justifyContent: 'center',
  },
  badge: {
    position: 'absolute',
    top: theme.space(3.5),
    left: theme.space(2),
    flexDirection: 'row',
    alignItems: 'center',
    gap: 6,
    height: 34,
    paddingHorizontal: theme.space(1.5),
    borderRadius: theme.radius.pill,
    transform: [{ rotate: '-3deg' }],
  },
  badgeSun: { backgroundColor: theme.colors.gold },
  badgePink: { backgroundColor: theme.colors.accent },
  badgeWhite: { backgroundColor: theme.colors.white },
  badgeText: { color: theme.colors.ink, fontWeight: '800', fontSize: 13, letterSpacing: -0.1 },
  info: {
    position: 'absolute',
    left: 0,
    right: 0,
    bottom: 0,
    paddingHorizontal: theme.space(2.5),
    paddingTop: theme.space(2),
    paddingBottom: theme.space(2.5),
    gap: theme.space(1.25),
  },
  nameRow: { flexDirection: 'row', alignItems: 'flex-end', gap: theme.space(1.5) },
  name: { color: theme.colors.white, ...display.hero, fontSize: 40, lineHeight: 44 },
  age: { fontFamily: theme.fonts.displayMedium, fontSize: 30, letterSpacing: -0.5 },
  activeRow: { flexDirection: 'row', alignItems: 'center', gap: 6, marginBottom: 2 },
  activeDot: { width: 8, height: 8, borderRadius: 4, backgroundColor: theme.colors.online },
  activeText: { color: theme.colors.white, fontSize: 13, fontWeight: '600' },
  infoButton: {
    width: 44,
    height: 44,
    borderRadius: 22,
    backgroundColor: theme.colors.white,
    alignItems: 'center',
    justifyContent: 'center',
    marginBottom: 2,
  },
  facts: { flexDirection: 'row', flexWrap: 'wrap', columnGap: theme.space(1.75), rowGap: 6 },
  fact: { flexDirection: 'row', alignItems: 'center', gap: 6, maxWidth: '100%' },
  factText: { color: theme.colors.white, fontSize: 15, fontWeight: '600', flexShrink: 1 },
  bio: { color: theme.colors.white, opacity: 0.86, fontSize: 15, lineHeight: 21 },
  prompt: { gap: 6, padding: theme.space(2), borderRadius: theme.radius.lg, ...squircle },
  promptQ: { color: theme.colors.ink, opacity: 0.7, fontSize: 13, fontWeight: '700' },
  promptA: { color: theme.colors.ink, fontFamily: theme.fonts.display, fontSize: 22, lineHeight: 27, letterSpacing: -0.3 },
  tags: { flexDirection: 'row', flexWrap: 'wrap', gap: 6 },
  tag: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 5,
    height: 30,
    paddingHorizontal: 12,
    borderRadius: theme.radius.pill,
    backgroundColor: theme.colors.onPhoto,
  },
  tagGoal: { backgroundColor: theme.colors.gold },
  tagShared: { backgroundColor: theme.colors.white },
  tagText: { color: theme.colors.white, fontSize: 13, fontWeight: '600' },
  tagTextInk: { color: theme.colors.ink, fontWeight: '700' },
});
