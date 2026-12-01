import { Ionicons } from '@expo/vector-icons';
import { Image } from 'expo-image';
import { LinearGradient } from 'expo-linear-gradient';
import { router, useFocusEffect } from 'expo-router';
import React, { useCallback, useRef, useState } from 'react';
import { FlatList, Pressable, RefreshControl, StyleSheet, Text, useWindowDimensions, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { endpoints } from '../api/endpoints';
import type { Match, SwipeType, User } from '../api/types';
import { MatchModal } from '../components/MatchModal';
import { useToast } from '../components/Toast';
import { Button, EmptyState, ErrorState } from '../components/ui';
import { useActivity } from '../context/ActivityContext';
import { useAuth } from '../context/AuthContext';
import { useRealtime } from '../context/RealtimeContext';
import { timeAgo } from '../lib/format';
import { haptic } from '../lib/haptics';
import { goalOf } from '../lib/profileOptions';
import { display, squircle, theme } from '../theme';
import { errorMessage } from '../utils/errors';

const GAP = 12;
const PADDING = 16;

/**
 * Everyone who liked you and is waiting for an answer. Frinder is free, so nothing is blurred:
 * like someone back and it's an instant match; pass and they quietly leave the list.
 */
export default function LikesScreen() {
  const { user: me } = useAuth();
  const { refreshUnread, likesCount } = useActivity();
  const { subscribe } = useRealtime();
  const toast = useToast();
  const { width } = useWindowDimensions();
  const tileWidth = (width - PADDING * 2 - GAP) / 2;

  const [people, setPeople] = useState<User[]>([]);
  const [loading, setLoading] = useState(true);
  const [refreshing, setRefreshing] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [match, setMatch] = useState<Match | null>(null);

  const load = useCallback(
    async (mode: 'initial' | 'refresh' | 'silent' = 'initial') => {
      if (mode === 'refresh') setRefreshing(true);
      try {
        const page = await endpoints.likes();
        setPeople(page.data);
        setError(null);
        refreshUnread();
      } catch (e) {
        if (mode !== 'silent') setError(errorMessage(e));
      } finally {
        setLoading(false);
        setRefreshing(false);
      }
    },
    [refreshUnread],
  );

  const loadedOnce = useRef(false);
  useFocusEffect(
    useCallback(() => {
      load(loadedOnce.current ? 'silent' : 'initial');
      loadedOnce.current = true;
      // A new like while you're looking at the list slots straight in.
      return subscribe((event) => {
        if (event.name === 'like.received' || event.name === 'resync') load('silent');
      });
    }, [load, subscribe]),
  );

  const answer = async (user: User, type: SwipeType) => {
    setPeople((prev) => prev.filter((p) => p.id !== user.id));
    try {
      const result = await endpoints.swipe(user.id, type);
      if (result.matched && result.match) setMatch(result.match);
      refreshUnread();
    } catch (e) {
      setPeople((prev) => [user, ...prev.filter((p) => p.id !== user.id)]);
      toast.show(errorMessage(e), 'error');
    }
  };

  const header = (
    <View style={styles.header}>
      <View style={styles.titleRow}>
        <Text style={styles.title} accessibilityRole="header">
          Likes
        </Text>
        {people.length ? (
          <View style={styles.count}>
            <Text style={styles.countText}>{likesCount || people.length}</Text>
          </View>
        ) : null}
      </View>
      <Text style={styles.subtitle}>
        {people.length ? 'Like someone back and it\'s a match straight away.' : 'People who like you show up here.'}
      </Text>
    </View>
  );

  if (error && !people.length) {
    return (
      <SafeAreaView style={styles.safe} edges={['top']}>
        {header}
        <View style={styles.center}>
          <ErrorState message={error} onRetry={() => load('initial')} />
        </View>
      </SafeAreaView>
    );
  }

  return (
    <SafeAreaView style={styles.safe} edges={['top']}>
      <FlatList
        data={loading ? [] : people}
        keyExtractor={(u) => String(u.id)}
        numColumns={2}
        columnWrapperStyle={styles.row}
        contentContainerStyle={styles.list}
        ListHeaderComponent={header}
        refreshControl={<RefreshControl refreshing={refreshing} onRefresh={() => load('refresh')} tintColor={theme.colors.accent} />}
        ListEmptyComponent={
          loading ? (
            <View style={styles.row}>
              {[0, 1].map((i) => (
                <View key={i} style={[styles.tile, styles.skeleton, { width: tileWidth, height: tileWidth * 1.35 }]} />
              ))}
            </View>
          ) : (
            <View style={styles.empty}>
              <EmptyState
                icon="heart"
                title="No new likes yet"
                message="A full profile gets noticed. Add a few photos and a prompt or two, then keep swiping."
                action={<Button label="Polish my profile" icon="create-outline" onPress={() => router.push('/profile-edit')} />}
              />
            </View>
          )
        }
        renderItem={({ item }) => (
          <LikeTile
            user={item}
            width={tileWidth}
            sharedCount={item.interests.filter((i) => me?.interests.includes(i)).length}
            onOpen={() => router.push({ pathname: '/user/[id]', params: { id: String(item.id), from: 'likes' } })}
            onLike={() => {
              haptic.success();
              answer(item, 'like');
            }}
            onPass={() => {
              haptic.tap();
              answer(item, 'pass');
            }}
          />
        )}
      />

      <MatchModal
        match={match}
        me={me}
        onClose={() => setMatch(null)}
        onMessage={(m, draft) => {
          setMatch(null);
          if (m.conversation_id) {
            router.push({ pathname: '/chat/[id]', params: { id: String(m.conversation_id), ...(draft ? { draft } : {}) } });
          }
        }}
      />
    </SafeAreaView>
  );
}

function LikeTile({
  user,
  width,
  sharedCount,
  onOpen,
  onLike,
  onPass,
}: {
  user: User;
  width: number;
  sharedCount: number;
  onOpen: () => void;
  onLike: () => void;
  onPass: () => void;
}) {
  const goal = goalOf(user.relationship_goal);
  const photo = user.photo_items?.[0]?.medium_url ?? user.photo_url;

  return (
    <Pressable
      onPress={onOpen}
      accessibilityRole="button"
      accessibilityLabel={`${user.name}${user.age ? `, ${user.age}` : ''}${user.super_liked_you ? ', super liked you' : ''}. Open profile`}
      style={({ pressed }) => [styles.tile, { width, height: width * 1.35 }, pressed && styles.pressed]}
    >
      {photo ? (
        <Image source={{ uri: photo }} style={StyleSheet.absoluteFill} contentFit="cover" transition={150} />
      ) : (
        <View style={[StyleSheet.absoluteFill, styles.noPhoto]}>
          <Text style={styles.noPhotoText}>{user.name.charAt(0)}</Text>
        </View>
      )}
      <LinearGradient colors={theme.colors.scrim} locations={[0.35, 0.6, 1]} style={StyleSheet.absoluteFill} />

      {user.super_liked_you ? (
        <View style={styles.super}>
          <Ionicons name="star" size={12} color={theme.colors.ink} />
          <Text style={styles.superText}>Super like</Text>
        </View>
      ) : null}

      <View style={styles.tileInfo}>
        <Text style={styles.tileName} numberOfLines={1}>
          {user.name}
          {user.age ? <Text style={styles.tileAge}>{` ${user.age}`}</Text> : null}
        </Text>
        <Text style={styles.tileMeta} numberOfLines={1}>
          {sharedCount > 0
            ? `${sharedCount} ${sharedCount === 1 ? 'interest' : 'interests'} in common`
            : goal
              ? goal.short
              : `Liked you ${timeAgo(user.liked_at)}`}
        </Text>
        <View style={styles.tileActions}>
          <Pressable
            onPress={onPass}
            hitSlop={6}
            accessibilityRole="button"
            accessibilityLabel={`Pass on ${user.name}`}
            style={({ pressed }) => [styles.tileButton, styles.passButton, pressed && styles.pressed]}
          >
            <Ionicons name="close" size={22} color={theme.colors.white} />
          </Pressable>
          <Pressable
            onPress={onLike}
            hitSlop={6}
            accessibilityRole="button"
            accessibilityLabel={`Like ${user.name} back`}
            style={({ pressed }) => [styles.tileButton, styles.likeButton, pressed && styles.pressed]}
          >
            <Ionicons name="heart" size={20} color={theme.colors.ink} />
          </Pressable>
        </View>
      </View>
    </Pressable>
  );
}

const styles = StyleSheet.create({
  safe: { flex: 1, backgroundColor: theme.colors.bg },
  center: { flex: 1, justifyContent: 'center' },
  header: { paddingTop: theme.space(1), paddingBottom: theme.space(2.5), paddingHorizontal: 4, gap: 6 },
  titleRow: { flexDirection: 'row', alignItems: 'center', gap: theme.space(1.25) },
  title: { color: theme.colors.text, ...display.title },
  count: {
    minWidth: 30,
    height: 30,
    paddingHorizontal: 9,
    borderRadius: 15,
    alignItems: 'center',
    justifyContent: 'center',
    backgroundColor: theme.colors.gold,
    transform: [{ rotate: '-4deg' }],
  },
  countText: { color: theme.colors.ink, fontFamily: theme.fonts.displayBold, fontSize: 16, lineHeight: 19 },
  subtitle: { color: theme.colors.muted, fontSize: theme.font.md, lineHeight: 22 },
  list: { paddingHorizontal: PADDING, paddingBottom: theme.space(4), flexGrow: 1 },
  row: { gap: GAP, marginBottom: GAP },
  empty: { flex: 1, justifyContent: 'center', paddingTop: theme.space(6) },
  tile: { borderRadius: 26, overflow: 'hidden', backgroundColor: theme.colors.card, ...squircle },
  skeleton: { backgroundColor: theme.colors.card },
  pressed: { opacity: 0.85, transform: [{ scale: 0.97 }] },
  noPhoto: { backgroundColor: theme.colors.cardAlt, alignItems: 'center', justifyContent: 'center' },
  noPhotoText: { color: theme.colors.faint, fontSize: 64, fontFamily: theme.fonts.displayBold },
  super: {
    position: 'absolute',
    top: 10,
    left: 10,
    flexDirection: 'row',
    alignItems: 'center',
    gap: 4,
    height: 26,
    paddingHorizontal: 9,
    borderRadius: 13,
    backgroundColor: theme.colors.gold,
    transform: [{ rotate: '-3deg' }],
  },
  superText: { color: theme.colors.ink, fontSize: 11, fontWeight: '800' },
  tileInfo: { position: 'absolute', left: 0, right: 0, bottom: 0, padding: 12, gap: 2 },
  tileName: { color: theme.colors.white, fontFamily: theme.fonts.display, fontSize: 22, lineHeight: 26, letterSpacing: -0.4 },
  tileAge: { fontFamily: theme.fonts.displayMedium },
  tileMeta: { color: theme.colors.white, opacity: 0.82, fontSize: theme.font.xs, fontWeight: '600' },
  tileActions: { flexDirection: 'row', gap: 8, marginTop: 10 },
  tileButton: { flex: 1, height: 40, borderRadius: 20, alignItems: 'center', justifyContent: 'center' },
  passButton: { backgroundColor: theme.colors.glass },
  likeButton: { backgroundColor: theme.colors.accent },
});
