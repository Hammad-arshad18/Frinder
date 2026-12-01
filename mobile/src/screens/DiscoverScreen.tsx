import { Ionicons } from '@expo/vector-icons';
import { router } from 'expo-router';
import React, { useCallback, useEffect, useRef, useState } from 'react';
import { ActivityIndicator, Alert, Linking, Pressable, StyleSheet, Text, View } from 'react-native';
import Animated, { FadeIn } from 'react-native-reanimated';
import { SafeAreaView } from 'react-native-safe-area-context';
import { endpoints } from '../api/endpoints';
import type { Match, Quota, SwipeType, User } from '../api/types';
import { Wordmark } from '../components/Brand';
import { MatchModal } from '../components/MatchModal';
import { SafetySheet } from '../components/SafetySheet';
import { SwipeDeck, type SwipeDeckHandle } from '../components/SwipeDeck';
import { useToast } from '../components/Toast';
import { Button, EmptyState, ErrorState, IconButton } from '../components/ui';
import { useActivity } from '../context/ActivityContext';
import { useAuth } from '../context/AuthContext';
import { useLocationSync } from '../hooks/useLocation';
import { activeFilterCount } from '../lib/filters';
import { haptic } from '../lib/haptics';
import { squircle, theme } from '../theme';
import { errorMessage } from '../utils/errors';

const PREFETCH_AT = 5;

export default function DiscoverScreen() {
  const { user: me } = useAuth();
  const { enablePush, pushStatus, refreshUnread } = useActivity();
  const toast = useToast();
  const deckRef = useRef<SwipeDeckHandle>(null);

  const [cards, setCards] = useState<User[]>([]);
  const [cursor, setCursor] = useState<string | null>(null);
  const [exhausted, setExhausted] = useState(false);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [quota, setQuota] = useState<Quota | null>(null);
  const [match, setMatch] = useState<Match | null>(null);
  const [canRewind, setCanRewind] = useState(false);
  const [rewinding, setRewinding] = useState(false);
  /** Loading the next page failed; shown instead of "all caught up" once the deck is empty. */
  const [moreError, setMoreError] = useState<string | null>(null);
  const [safetyTarget, setSafetyTarget] = useState<User | null>(null);
  const fetching = useRef(false);
  const cursorRef = useRef<string | null>(null);

  const generation = useRef(0);

  // State is only ever set from promise callbacks, so this is safe to call from effects.
  const fetchDeck = useCallback((mode: 'reset' | 'more') => {
    if (mode === 'more' && fetching.current) return;
    if (mode === 'reset') generation.current += 1;
    const gen = generation.current;
    fetching.current = true;

    endpoints
      .deck(mode === 'more' ? cursorRef.current : null)
      .then((page) => {
        if (gen !== generation.current) return; // a newer reset superseded this request
        setCards((prev) => {
          const base = mode === 'reset' ? [] : prev;
          const seen = new Set(base.map((c) => c.id));
          return [...base, ...page.data.filter((c) => !seen.has(c.id))];
        });
        cursorRef.current = page.next_cursor;
        setCursor(page.next_cursor);
        setExhausted(!page.next_cursor);
        setError(null);
        setMoreError(null);
      })
      .catch((e) => {
        if (gen !== generation.current) return;
        if (mode === 'reset') setError(errorMessage(e));
        else setMoreError(errorMessage(e));
      })
      .finally(() => {
        fetching.current = false;
        if (gen === generation.current) setLoading(false);
      });
  }, []);

  const reload = useCallback(() => {
    setLoading(true);
    setError(null);
    setMoreError(null);
    fetchDeck('reset');
  }, [fetchDeck]);

  const location = useLocationSync(reload);

  useEffect(() => {
    fetchDeck('reset');
    endpoints.quota().then(setQuota).catch(() => {});
  }, [fetchDeck]);

  // Filters changed (age, distance, who to show) → rebuild the deck from scratch.
  const prefsKey = me
    ? [
        me.interested_in,
        me.gender,
        me.preferences?.age_min,
        me.preferences?.age_max,
        me.preferences?.max_distance_km,
        JSON.stringify(me.preferences?.filters ?? null),
      ].join('|')
    : '';
  const lastPrefs = useRef(prefsKey);
  useEffect(() => {
    if (lastPrefs.current !== prefsKey) {
      lastPrefs.current = prefsKey;
      fetchDeck('reset');
    }
  }, [prefsKey, fetchDeck]);

  // Refill before the deck runs dry so the next card is always ready.
  useEffect(() => {
    if (!loading && cards.length <= PREFETCH_AT && cursor && !exhausted) {
      fetchDeck('more');
    }
  }, [cards.length, cursor, exhausted, loading, fetchDeck]);

  const onSwiped = useCallback(
    async (user: User, type: SwipeType) => {
      // Optimistic: the card is gone immediately; it comes back if the request fails.
      setCards((prev) => prev.filter((c) => c.id !== user.id));
      try {
        const result = await endpoints.swipe(user.id, type);
        setQuota(result.quota);
        setCanRewind(!result.matched);
        if (result.matched && result.match) {
          setMatch(result.match);
          refreshUnread();
        }
      } catch (e) {
        setCards((prev) => [user, ...prev.filter((c) => c.id !== user.id)]);
        toast.show(`Couldn't save that swipe. ${errorMessage(e)}`, 'error');
      }
    },
    [refreshUnread, toast],
  );

  const rewind = async () => {
    if (rewinding) return;
    setRewinding(true);
    try {
      const result = await endpoints.rewind();
      setQuota(result.quota);
      setCanRewind(false);
      if (result.user) {
        haptic.success();
        setCards((prev) => [result.user!, ...prev.filter((c) => c.id !== result.user!.id)]);
      }
    } catch (e) {
      haptic.warning();
      toast.show(errorMessage(e), 'error');
    } finally {
      setRewinding(false);
    }
  };

  const closeMatch = async () => {
    setMatch(null);
    // Ask for notifications only now — after a match, when the value is obvious.
    if (pushStatus === 'undetermined' || pushStatus === null) {
      Alert.alert('Know when they reply?', "We'll only notify you about new matches and messages. No spam.", [
        { text: 'Not now', style: 'cancel' },
        { text: 'Turn on', onPress: () => enablePush().catch(() => {}) },
      ]);
    }
  };

  const openChat = (m: Match, draft?: string) => {
    setMatch(null);
    if (m.conversation_id) {
      router.push({ pathname: '/chat/[id]', params: { id: String(m.conversation_id), ...(draft ? { draft } : {}) } });
    }
    if (pushStatus === 'undetermined' || pushStatus === null) enablePush().catch(() => {});
  };

  const superLeft = quota?.super_likes_remaining ?? 0;
  const rewindLeft = quota?.rewinds_remaining ?? 0;
  const current = cards[0];
  const needsLocation = me?.has_location === false;
  const filterCount = activeFilterCount(me?.preferences?.filters);

  const enableLocation = async () => {
    if (location.permission === 'blocked') {
      Linking.openSettings();
      return;
    }
    try {
      const ok = await location.request();
      if (!ok) toast.show('Location is off. You can still swipe, but distances won\'t show.', 'info');
    } catch (e) {
      toast.show(errorMessage(e), 'error');
    }
  };

  return (
    <SafeAreaView style={styles.safe} edges={['top']}>
      <View style={styles.header}>
        <Wordmark size={26} />
        <View style={styles.headerActions}>
          <IconButton icon="notifications-outline" label="Notifications" onPress={() => router.push('/notifications')} />
          <IconButton
            icon="options-outline"
            label={filterCount > 0 ? `Discovery filters, ${filterCount} on` : 'Discovery filters'}
            badge={filterCount}
            onPress={() => router.push('/filters')}
          />
        </View>
      </View>

      {needsLocation && cards.length > 0 ? (
        <Pressable style={styles.locationBar} onPress={enableLocation} disabled={location.busy} accessibilityRole="button" accessibilityState={{ busy: location.busy }}>
          <Ionicons name="navigate" size={16} color={theme.colors.ink} />
          <Text style={styles.locationText}>{location.busy ? 'Finding where you are…' : "Turn on location to see who's nearby"}</Text>
          {location.busy ? <ActivityIndicator size="small" color={theme.colors.ink} /> : <Ionicons name="chevron-forward" size={16} color={theme.colors.ink} />}
        </Pressable>
      ) : null}

      <View style={styles.deckArea}>
        {loading ? (
          <DeckSkeleton />
        ) : error ? (
          <ErrorState message={error} onRetry={reload} />
        ) : !current && moreError ? (
          <ErrorState message={moreError} onRetry={reload} />
        ) : current ? (
          <SwipeDeck
            ref={deckRef}
            cards={cards}
            onSwiped={onSwiped}
            canSuperLike={superLeft > 0}
            onOpenProfile={(u) => router.push({ pathname: '/user/[id]', params: { id: String(u.id), from: 'deck' } })}
            onMore={setSafetyTarget}
          />
        ) : needsLocation ? (
          <EmptyState
            icon="navigate"
            color={theme.colors.sky}
            title="Find people near you"
            message="Frinder uses your approximate location to show people nearby. Others only ever see a distance, never where you are."
            action={
              <View style={styles.emptyActions}>
                <Button label={location.permission === 'blocked' ? 'Open settings' : 'Enable location'} icon="navigate" loading={location.busy} onPress={enableLocation} />
                <Button label="Refresh" variant="ghost" onPress={reload} />
              </View>
            }
          />
        ) : (
          <Animated.View entering={FadeIn}>
            <EmptyState
              icon="sparkles"
              color={theme.colors.gold}
              title="You're all caught up"
              message={
                filterCount > 0
                  ? `You've seen everyone who fits. You have ${filterCount} extra ${filterCount === 1 ? 'filter' : 'filters'} on, so loosening one will bring more people in.`
                  : "You've seen everyone who matches your filters right now. Widen your distance or age range, or check back later."
              }
              action={
                <View style={styles.emptyActions}>
                  <Button label="Adjust filters" icon="options-outline" onPress={() => router.push('/filters')} />
                  <Button label="Refresh" variant="ghost" icon="refresh" onPress={reload} />
                </View>
              }
            />
          </Animated.View>
        )}
      </View>

      <View style={styles.actions}>
        <ActionButton
          icon="arrow-undo"
          iconColor={theme.colors.rewind}
          size={52}
          label={`Rewind last swipe, ${rewindLeft} left today`}
          disabled={!canRewind || rewindLeft === 0 || rewinding}
          onPress={rewind}
        />
        <ActionButton
          icon="close"
          size={66}
          label="Pass"
          disabled={!current}
          onPress={() => deckRef.current?.swipe('pass')}
        />
        <ActionButton
          icon="star"
          fill={theme.colors.superLike}
          size={52}
          label={`Super like, ${superLeft} left today`}
          count={superLeft}
          disabled={!current || superLeft === 0}
          onPress={() => deckRef.current?.swipe('super_like')}
        />
        <ActionButton
          icon="heart"
          fill={theme.colors.like}
          size={76}
          label="Like"
          disabled={!current}
          onPress={() => deckRef.current?.swipe('like')}
        />
      </View>

      <MatchModal match={match} me={me} onMessage={openChat} onClose={closeMatch} />

      <SafetySheet
        target={safetyTarget}
        visible={!!safetyTarget}
        onClose={() => setSafetyTarget(null)}
        onDone={() => {
          const removed = safetyTarget;
          setSafetyTarget(null);
          if (removed) setCards((prev) => prev.filter((c) => c.id !== removed.id));
        }}
      />
    </SafeAreaView>
  );
}

/**
 * Round deck action. The two things you can give someone (a like, a super like) are solid
 * colour blocks; passing and rewinding stay neutral.
 */
function ActionButton({
  icon,
  size,
  label,
  onPress,
  disabled,
  count,
  fill,
  iconColor = theme.colors.text,
}: {
  icon: React.ComponentProps<typeof Ionicons>['name'];
  size: number;
  label: string;
  onPress: () => void;
  disabled?: boolean;
  count?: number;
  /** Solid colour block behind an ink icon. */
  fill?: string;
  iconColor?: string;
}) {
  return (
    <Pressable
      accessibilityRole="button"
      accessibilityLabel={label}
      accessibilityState={{ disabled: !!disabled }}
      disabled={disabled}
      hitSlop={6}
      onPress={() => {
        haptic.tap();
        onPress();
      }}
      style={({ pressed }) => [
        styles.action,
        { width: size, height: size, borderRadius: size / 2 },
        fill ? { backgroundColor: fill } : null,
        pressed && styles.actionPressed,
        disabled && styles.actionDisabled,
      ]}
    >
      <Ionicons name={icon} size={Math.round(size * 0.46)} color={fill ? theme.colors.ink : iconColor} />
      {count !== undefined && count > 0 ? (
        <View style={styles.actionCount}>
          <Text style={styles.actionCountText}>{count}</Text>
        </View>
      ) : null}
    </Pressable>
  );
}

function DeckSkeleton() {
  return (
    <View style={styles.skeleton} accessibilityLabel="Loading people">
      <View style={styles.skeletonInfo}>
        <View style={[styles.skeletonLine, { width: '55%', height: 26 }]} />
        <View style={[styles.skeletonLine, { width: '35%' }]} />
        <View style={[styles.skeletonLine, { width: '80%' }]} />
      </View>
    </View>
  );
}

const styles = StyleSheet.create({
  safe: { flex: 1, backgroundColor: theme.colors.bg },
  header: {
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'space-between',
    paddingHorizontal: theme.space(2.5),
    paddingTop: theme.space(0.5),
    paddingBottom: theme.space(1.25),
  },
  headerActions: { flexDirection: 'row', gap: theme.space(1) },
  locationBar: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: theme.space(1),
    marginHorizontal: theme.space(1.5),
    marginBottom: theme.space(1.25),
    paddingHorizontal: theme.space(2),
    height: 44,
    borderRadius: theme.radius.pill,
    backgroundColor: theme.colors.sky,
  },
  locationText: { flex: 1, color: theme.colors.ink, fontSize: theme.font.sm, fontWeight: '700' },
  deckArea: { flex: 1, marginHorizontal: theme.space(1.5), justifyContent: 'center' },
  emptyActions: { gap: theme.space(1) },
  actions: {
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'center',
    gap: theme.space(2),
    paddingTop: theme.space(1.75),
    // Clears the fade the tab bar draws above itself, so it doesn't dim the bottom of the buttons.
    paddingBottom: theme.space(2.5),
  },
  action: { alignItems: 'center', justifyContent: 'center', backgroundColor: theme.colors.cardAlt },
  actionPressed: { transform: [{ scale: 0.9 }], opacity: 0.85 },
  actionDisabled: { opacity: 0.3 },
  actionCount: {
    position: 'absolute',
    top: -4,
    right: -4,
    minWidth: 22,
    height: 22,
    paddingHorizontal: 5,
    borderRadius: 11,
    alignItems: 'center',
    justifyContent: 'center',
    backgroundColor: theme.colors.white,
    borderWidth: 2,
    borderColor: theme.colors.bg,
  },
  actionCountText: { color: theme.colors.ink, fontSize: 11, fontWeight: '800' },
  skeleton: {
    flex: 1,
    borderRadius: theme.radius.xl,
    backgroundColor: theme.colors.card,
    justifyContent: 'flex-end',
    padding: theme.space(2.5),
    ...squircle,
  },
  skeletonInfo: { gap: theme.space(1.25) },
  skeletonLine: { height: 14, borderRadius: 7, backgroundColor: theme.colors.elevated },
});
