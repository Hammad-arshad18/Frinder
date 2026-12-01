import { Ionicons } from '@expo/vector-icons';
import { Image } from 'expo-image';
import { LinearGradient } from 'expo-linear-gradient';
import { router, useLocalSearchParams } from 'expo-router';
import React, { useEffect, useState } from 'react';
import { FlatList, StyleSheet, Text, useWindowDimensions, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { endpoints } from '../api/endpoints';
import type { Match, SwipeType, User } from '../api/types';
import { MatchModal } from '../components/MatchModal';
import { SafetySheet } from '../components/SafetySheet';
import { useToast } from '../components/Toast';
import { Button, Card, ErrorState, IconButton, Loading, Tag } from '../components/ui';
import { useActivity } from '../context/ActivityContext';
import { useAuth } from '../context/AuthContext';
import { distanceLabel, genderLabel, heightLabel } from '../lib/format';
import { haptic } from '../lib/haptics';
import { goalOf } from '../lib/profileOptions';
import { blockColor, display, squircle, theme } from '../theme';
import { errorMessage } from '../utils/errors';

/** Full read-only profile: photo carousel, about, prompts, interests, and safety actions. */
export default function UserProfileScreen() {
  const { id, from } = useLocalSearchParams<{ id: string; from?: string }>();
  const { user: me } = useAuth();
  const { refreshUnread } = useActivity();
  const toast = useToast();
  const [match, setMatch] = useState<Match | null>(null);
  const [answering, setAnswering] = useState(false);
  const previewingSelf = !!me && Number(id) === me.id;
  const { width } = useWindowDimensions();
  const [fetched, setFetched] = useState<User | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [index, setIndex] = useState(0);
  const [safetyOpen, setSafetyOpen] = useState(false);

  useEffect(() => {
    if (previewingSelf) return;
    endpoints
      .user(Number(id))
      .then(setFetched)
      .catch((e) => setError(errorMessage(e)));
  }, [id, previewingSelf]);
  // Your own profile ("See how others see you") comes straight from the session.
  const user = previewingSelf ? me : fetched;

  const answer = async (type: SwipeType) => {
    if (!user || answering) return;
    setAnswering(true);
    try {
      const result = await endpoints.swipe(user.id, type);
      refreshUnread();
      if (result.matched && result.match) {
        haptic.success();
        setMatch(result.match);
      } else {
        router.back();
      }
    } catch (e) {
      toast.show(errorMessage(e), 'error');
    } finally {
      setAnswering(false);
    }
  };

  if (error) {
    return (
      <SafeAreaView style={styles.safe}>
        <View style={styles.close}>
          <IconButton icon="close" label="Close" onPress={() => router.back()} />
        </View>
        <View style={styles.center}>
          <ErrorState message={error} onRetry={() => router.back()} />
        </View>
      </SafeAreaView>
    );
  }

  if (!user) {
    return (
      <SafeAreaView style={styles.safe}>
        <Loading />
      </SafeAreaView>
    );
  }

  const photos = user.photo_items?.length ? user.photo_items.map((p) => p.url) : (user.photos ?? []);
  const photoHeight = width * 1.25;
  const isMe = user.id === me?.id;

  const goal = goalOf(user.relationship_goal);
  const facts = [
    user.job_title ? { icon: 'briefcase' as const, text: user.job_title } : null,
    distanceLabel(user.distance_km) ? { icon: 'location' as const, text: distanceLabel(user.distance_km)! } : null,
    user.city ? { icon: 'home' as const, text: `Lives in ${user.city}` } : null,
    user.gender ? { icon: 'person' as const, text: genderLabel(user.gender) } : null,
    user.height_cm ? { icon: 'resize' as const, text: heightLabel(user.height_cm)! } : null,
  ].filter(Boolean) as { icon: React.ComponentProps<typeof Ionicons>['name']; text: string }[];

  const sharedInterests = new Set(me?.interests ?? []);
  const showActions = from === 'likes' && !isMe;

  return (
    <View style={styles.safe}>
      <FlatList
        data={[0]}
        keyExtractor={() => 'profile'}
        showsVerticalScrollIndicator={false}
        renderItem={() => (
          <View>
            <View style={{ height: photoHeight }}>
              <FlatList
                horizontal
                pagingEnabled
                data={photos}
                keyExtractor={(uri, i) => `${uri}-${i}`}
                showsHorizontalScrollIndicator={false}
                onMomentumScrollEnd={(e) => setIndex(Math.round(e.nativeEvent.contentOffset.x / width))}
                renderItem={({ item, index: i }) => (
                  <Image
                    source={{ uri: item }}
                    style={{ width, height: photoHeight }}
                    contentFit="cover"
                    transition={150}
                    accessibilityLabel={`Photo ${i + 1} of ${photos.length}`}
                  />
                )}
                ListEmptyComponent={
                  <View style={[styles.noPhoto, { width, height: photoHeight }]}>
                    <Text style={styles.noPhotoText}>{user.name.charAt(0)}</Text>
                  </View>
                }
              />
              {photos.length > 1 ? (
                <View style={styles.bars} pointerEvents="none">
                  {photos.map((_, i) => (
                    <View key={i} style={[styles.bar, i === index && styles.barActive]} />
                  ))}
                </View>
              ) : null}
              <LinearGradient colors={['transparent', theme.colors.bg]} style={styles.fade} pointerEvents="none" />
            </View>

            <View style={styles.body}>
              {user.super_liked_you ? (
                <View style={[styles.flag, styles.flagSun]}>
                  <Ionicons name="star" size={14} color={theme.colors.ink} />
                  <Text style={styles.flagText}>Super liked you</Text>
                </View>
              ) : !isMe && user.match?.likes_you ? (
                <View style={styles.flag}>
                  <Ionicons name="heart" size={14} color={theme.colors.ink} />
                  <Text style={styles.flagText}>Likes you. Like back to match.</Text>
                </View>
              ) : null}

              <Text style={styles.name}>
                {user.name}
                {user.age ? <Text style={styles.age}>{`  ${user.age}`}</Text> : null}
              </Text>

              {goal || facts.length ? (
                <View style={styles.facts}>
                  {goal ? (
                    <View style={[styles.fact, styles.factGoal]}>
                      <Ionicons name={goal.icon} size={15} color={theme.colors.ink} />
                      <Text style={[styles.factText, styles.factTextInk]}>{goal.label}</Text>
                    </View>
                  ) : null}
                  {facts.map((f) => (
                    <View key={f.text} style={styles.fact}>
                      <Ionicons name={f.icon} size={15} color={theme.colors.muted} />
                      <Text style={styles.factText}>{f.text}</Text>
                    </View>
                  ))}
                </View>
              ) : null}

              {!isMe && user.match?.reasons.length ? (
                <Card style={styles.card}>
                  <Text style={styles.cardLabel}>{user.match.tier === 'great' ? 'Why you might click' : 'What you have in common'}</Text>
                  <View style={styles.reasons}>
                    {user.match.reasons.map((r) => (
                      <View key={r} style={styles.reasonRow}>
                        <Ionicons name="sparkles" size={16} color={theme.colors.gold} />
                        <Text style={styles.reasonText}>{r}</Text>
                      </View>
                    ))}
                  </View>
                </Card>
              ) : null}

              {user.bio ? (
                <Card style={styles.card}>
                  <Text style={styles.cardLabel}>About me</Text>
                  <Text style={styles.bio}>{user.bio}</Text>
                </Card>
              ) : null}

              {user.prompts.map((p, i) => (
                <View key={p.question} style={[styles.prompt, { backgroundColor: blockColor(i) }]}>
                  <Text style={styles.promptQuestion}>{p.question}</Text>
                  <Text style={styles.promptAnswer}>{p.answer}</Text>
                </View>
              ))}

              {user.interests.length ? (
                <Card style={styles.card}>
                  <Text style={styles.cardLabel}>Interests</Text>
                  <View style={styles.tags}>
                    {user.interests.map((i) => (
                      <Tag key={i} label={i} highlighted={!isMe && sharedInterests.has(i)} />
                    ))}
                  </View>
                  {!isMe && user.interests.some((i) => sharedInterests.has(i)) ? (
                    <Text style={styles.shared}>The pink ones are interests you share.</Text>
                  ) : null}
                </Card>
              ) : null}

              {showActions ? <View style={{ height: theme.space(10) }} /> : null}

              {!isMe ? (
                <View style={styles.safety}>
                  <Text style={styles.safetyLink} onPress={() => setSafetyOpen(true)} accessibilityRole="button">
                    <Ionicons name="flag-outline" size={14} /> Report or block {user.name}
                  </Text>
                </View>
              ) : null}
            </View>
          </View>
        )}
      />

      {isMe ? (
        <SafeAreaView edges={['top']} style={styles.previewBanner} pointerEvents="none">
          <View style={styles.previewPill}>
            <Ionicons name="eye" size={15} color={theme.colors.ink} />
            <Text style={styles.previewText}>This is how others see you</Text>
          </View>
        </SafeAreaView>
      ) : null}

      {showActions ? (
        <SafeAreaView edges={['bottom']} style={styles.actionBar}>
          <LinearGradient colors={['rgba(0,0,0,0)', theme.colors.bg]} style={styles.actionFade} pointerEvents="none" />
          <Button label="Pass" icon="close" variant="secondary" disabled={answering} onPress={() => answer('pass')} style={styles.passButton} />
          <Button label="Like back" icon="heart" variant="accent" disabled={answering} onPress={() => answer('like')} style={styles.likeButton} />
        </SafeAreaView>
      ) : null}

      <MatchModal
        match={match}
        me={me}
        onClose={() => {
          setMatch(null);
          router.back();
        }}
        onMessage={(m, draft) => {
          setMatch(null);
          if (m.conversation_id) {
            router.replace({ pathname: '/chat/[id]', params: { id: String(m.conversation_id), ...(draft ? { draft } : {}) } });
          }
        }}
      />

      <SafeAreaView edges={['top']} style={styles.closeOverlay} pointerEvents="box-none">
        <IconButton icon="chevron-down" label="Close profile" background={theme.colors.glass} onPress={() => router.back()} />
      </SafeAreaView>

      <SafetySheet
        target={{ id: user.id, name: user.name }}
        visible={safetyOpen}
        onClose={() => setSafetyOpen(false)}
        onDone={() => {
          setSafetyOpen(false);
          router.back();
        }}
      />
    </View>
  );
}

const styles = StyleSheet.create({
  safe: { flex: 1, backgroundColor: theme.colors.bg },
  center: { flex: 1, justifyContent: 'center' },
  close: { padding: theme.space(2) },
  closeOverlay: { position: 'absolute', top: 0, right: 0, padding: theme.space(2) },
  noPhoto: { backgroundColor: theme.colors.cardAlt, alignItems: 'center', justifyContent: 'center' },
  noPhotoText: { color: theme.colors.faint, fontSize: 140, fontFamily: theme.fonts.displayBold },
  // Below the close button, which floats over the top of the photo.
  bars: { position: 'absolute', top: theme.space(8.5), left: theme.space(2), right: theme.space(2), flexDirection: 'row', gap: 4 },
  bar: { flex: 1, height: 3, borderRadius: 2, backgroundColor: theme.colors.onPhotoFaint },
  barActive: { backgroundColor: theme.colors.white },
  fade: { position: 'absolute', left: 0, right: 0, bottom: 0, height: 140 },
  body: { paddingHorizontal: theme.space(2.5), marginTop: -theme.space(5), paddingBottom: theme.space(6), gap: theme.space(1.5) },
  flag: {
    alignSelf: 'flex-start',
    flexDirection: 'row',
    alignItems: 'center',
    gap: 6,
    height: 34,
    paddingHorizontal: theme.space(1.5),
    borderRadius: 17,
    backgroundColor: theme.colors.accent,
    transform: [{ rotate: '-2deg' }],
  },
  flagSun: { backgroundColor: theme.colors.gold },
  flagText: { color: theme.colors.ink, fontSize: 13, fontWeight: '800' },
  name: { color: theme.colors.text, ...display.hero, fontSize: 44, lineHeight: 48, letterSpacing: -1.4 },
  age: { fontFamily: theme.fonts.displayMedium, fontSize: 32, color: theme.colors.muted, letterSpacing: -0.5 },
  facts: { flexDirection: 'row', flexWrap: 'wrap', gap: theme.space(1) },
  fact: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 7,
    minHeight: 38,
    maxWidth: '100%',
    paddingHorizontal: theme.space(1.75),
    paddingVertical: 8,
    borderRadius: 19,
    backgroundColor: theme.colors.card,
  },
  factGoal: { backgroundColor: theme.colors.gold },
  factText: { flexShrink: 1, color: theme.colors.text, fontSize: 15, fontWeight: '500' },
  factTextInk: { color: theme.colors.ink, fontWeight: '700' },
  reasons: { gap: theme.space(1.25) },
  reasonRow: { flexDirection: 'row', alignItems: 'flex-start', gap: theme.space(1.25) },
  reasonText: { flex: 1, color: theme.colors.text, fontSize: theme.font.md, lineHeight: 22 },
  previewBanner: { position: 'absolute', top: 0, left: 0, padding: theme.space(2) },
  previewPill: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 7,
    paddingHorizontal: 14,
    height: 44,
    borderRadius: 22,
    backgroundColor: theme.colors.white,
  },
  previewText: { color: theme.colors.ink, fontSize: theme.font.sm, fontWeight: '700' },
  actionBar: {
    position: 'absolute',
    left: 0,
    right: 0,
    bottom: 0,
    flexDirection: 'row',
    gap: theme.space(1.25),
    paddingHorizontal: theme.space(2.5),
    paddingTop: theme.space(1),
    paddingBottom: theme.space(1.5),
    backgroundColor: theme.colors.bg,
  },
  actionFade: { position: 'absolute', left: 0, right: 0, top: -32, height: 32 },
  passButton: { flex: 1 },
  likeButton: { flex: 1.5 },
  card: { gap: theme.space(1) },
  cardLabel: { color: theme.colors.muted, fontSize: theme.font.sm, fontWeight: '600' },
  bio: { color: theme.colors.text, fontSize: 17, lineHeight: 26 },
  // Prompts are the loudest thing on a profile: each one is its own colour block.
  prompt: { gap: theme.space(1), padding: theme.space(2.5), borderRadius: 28, ...squircle },
  promptQuestion: { color: theme.colors.ink, opacity: 0.7, fontSize: theme.font.sm, fontWeight: '700' },
  promptAnswer: { color: theme.colors.ink, fontFamily: theme.fonts.display, fontSize: 28, lineHeight: 33, letterSpacing: -0.6 },
  tags: { flexDirection: 'row', flexWrap: 'wrap', gap: theme.space(1) },
  shared: { color: theme.colors.faint, fontSize: 13, marginTop: theme.space(0.5) },
  safety: { alignItems: 'center', marginTop: theme.space(3) },
  safetyLink: { color: theme.colors.muted, fontSize: theme.font.sm, fontWeight: '600', textDecorationLine: 'underline' },
});
