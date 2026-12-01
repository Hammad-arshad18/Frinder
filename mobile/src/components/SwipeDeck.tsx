import { Ionicons } from '@expo/vector-icons';
import { Image } from 'expo-image';
import React, { forwardRef, useCallback, useEffect, useImperativeHandle, useRef } from 'react';
import { StyleSheet, useWindowDimensions, View } from 'react-native';
import { GestureDetector, usePanGesture } from 'react-native-gesture-handler';
import Animated, {
  Extrapolation,
  interpolate,
  type SharedValue,
  useAnimatedStyle,
  useReducedMotion,
  useSharedValue,
  withSpring,
  withTiming,
} from 'react-native-reanimated';
import { scheduleOnRN } from 'react-native-worklets';
import type { SwipeType, User } from '../api/types';
import { haptic } from '../lib/haptics';
import { squircle, theme } from '../theme';
import { ProfileCard } from './ProfileCard';

export type SwipeDeckHandle = {
  /** Programmatic swipe for the action buttons (kept for accessibility). */
  swipe: (type: SwipeType) => void;
};

type Props = {
  cards: User[];
  onSwiped: (user: User, type: SwipeType) => void;
  onOpenProfile: (user: User) => void;
  onMore: (user: User) => void;
  canSuperLike: boolean;
};

const VISIBLE = 3;

/**
 * Gesture deck: drag to rotate, release past the threshold (or flick) to decide.
 * Right = like, left = pass, up = super like. Each card owns its own animation values,
 * so the next card always mounts centred — no flash of the previous position.
 */
export const SwipeDeck = forwardRef<SwipeDeckHandle, Props>(function SwipeDeck(
  { cards, onSwiped, onOpenProfile, onMore, canSuperLike },
  ref,
) {
  const topRef = useRef<SwipeDeckHandle>(null);
  // 0 → 1 as the top card is dragged away; scales up the card underneath.
  const progress = useSharedValue(0);

  useImperativeHandle(ref, () => ({ swipe: (type) => topRef.current?.swipe(type) }), []);

  // Warm the image cache for the next few cards.
  useEffect(() => {
    const urls = cards
      .slice(1, 4)
      .flatMap((c) => c.photo_items?.slice(0, 2).map((p) => p.url) ?? (c.photo_url ? [c.photo_url] : []));
    if (urls.length) Image.prefetch(urls).catch(() => {});
  }, [cards]);

  const handleSwiped = useCallback(
    (user: User, type: SwipeType) => {
      progress.value = 0;
      onSwiped(user, type);
    },
    [onSwiped, progress],
  );

  const stack = cards.slice(0, VISIBLE);

  return (
    <View style={styles.deck}>
      {stack
        .map((user, i) => (
          <DeckCard
            key={user.id}
            ref={i === 0 ? topRef : undefined}
            user={user}
            depth={i}
            progress={progress}
            canSuperLike={canSuperLike}
            onSwiped={handleSwiped}
            onOpenProfile={onOpenProfile}
            onMore={onMore}
          />
        ))
        .reverse()}
    </View>
  );
});

type CardProps = {
  user: User;
  depth: number;
  progress: SharedValue<number>;
  canSuperLike: boolean;
  onSwiped: (user: User, type: SwipeType) => void;
  onOpenProfile: (user: User) => void;
  onMore: (user: User) => void;
};

const DeckCard = forwardRef<SwipeDeckHandle, CardProps>(function DeckCard(
  { user, depth, progress, canSuperLike, onSwiped, onOpenProfile, onMore },
  ref,
) {
  const { width, height } = useWindowDimensions();
  const reduceMotion = useReducedMotion();
  const tx = useSharedValue(0);
  const ty = useSharedValue(0);
  const isTop = depth === 0;

  const threshold = width * 0.28;
  const upThreshold = height * 0.16;
  const offX = width * 1.5;
  const duration = reduceMotion ? 120 : 260;

  const finish = useCallback(
    (type: SwipeType) => {
      if (type === 'super_like') haptic.success();
      else haptic.swipe();
      onSwiped(user, type);
    },
    [onSwiped, user],
  );

  const fling = useCallback(
    (type: SwipeType) => {
      if (type === 'super_like' && !canSuperLike) {
        haptic.warning();
        return;
      }
      const toX = type === 'like' ? offX : type === 'pass' ? -offX : 0;
      const toY = type === 'super_like' ? -height : 40;
      progress.value = withTiming(1, { duration });
      ty.value = withTiming(toY, { duration });
      tx.value = withTiming(toX, { duration }, (done) => {
        'worklet';
        if (done) scheduleOnRN(finish, type);
      });
    },
    [canSuperLike, duration, finish, height, offX, progress, tx, ty],
  );

  useImperativeHandle(ref, () => ({ swipe: fling }), [fling]);

  const pan = usePanGesture({
    enabled: isTop,
    minDistance: 6,
    onUpdate: (e) => {
      'worklet';
      tx.value = e.translationX;
      ty.value = e.translationY;
      progress.value = Math.min(1, Math.max(Math.abs(e.translationX) / threshold, -e.translationY / upThreshold, 0));
    },
    onDeactivate: (e) => {
      'worklet';
      const flickX = Math.abs(e.velocityX) > 900;
      const goUp = canSuperLike && (e.translationY < -upThreshold || e.velocityY < -1200) && Math.abs(e.translationX) < threshold;

      let type: SwipeType | null = null;
      if (goUp) type = 'super_like';
      else if (e.translationX > threshold || (flickX && e.velocityX > 0 && e.translationX > 40)) type = 'like';
      else if (e.translationX < -threshold || (flickX && e.velocityX < 0 && e.translationX < -40)) type = 'pass';

      if (!type) {
        tx.value = withSpring(0, { damping: 18, stiffness: 180 });
        ty.value = withSpring(0, { damping: 18, stiffness: 180 });
        progress.value = withTiming(0, { duration: 180 });
        return;
      }

      const toX = type === 'like' ? offX : type === 'pass' ? -offX : e.translationX;
      const toY = type === 'super_like' ? -height : e.translationY + e.velocityY * 0.1;
      progress.value = withTiming(1, { duration });
      ty.value = withTiming(toY, { duration });
      tx.value = withTiming(toX, { duration }, (done) => {
        'worklet';
        if (done) scheduleOnRN(finish, type);
      });
    },
  });

  const cardStyle = useAnimatedStyle(() => {
    if (depth === 0) {
      const rotate = interpolate(tx.value, [-width, 0, width], [-14, 0, 14], Extrapolation.CLAMP);
      return {
        transform: [{ translateX: tx.value }, { translateY: ty.value }, { rotate: `${rotate}deg` }],
      };
    }
    // Cards underneath grow into place as the top card leaves.
    const base = 1 - depth * 0.05;
    const scale = base + progress.value * 0.05;
    const translateY = depth * 12 - progress.value * 12;
    return { transform: [{ translateY }, { scale }], opacity: depth === 2 ? 0.6 + progress.value * 0.4 : 1 };
  });

  // The whole card takes on the colour of the decision, and a badge grows in as you commit to it.
  const likeStyle = useAnimatedStyle(() => ({
    opacity: interpolate(tx.value, [20, threshold], [0, 1], Extrapolation.CLAMP),
  }));
  const nopeStyle = useAnimatedStyle(() => ({
    opacity: interpolate(tx.value, [-threshold, -20], [1, 0], Extrapolation.CLAMP),
  }));
  const superStyle = useAnimatedStyle(() => ({
    opacity: interpolate(ty.value, [-upThreshold, -30], [1, 0], Extrapolation.CLAMP) *
      interpolate(Math.abs(tx.value), [0, threshold * 0.8], [1, 0], Extrapolation.CLAMP),
  }));
  const badgeStyle = useAnimatedStyle(() => ({
    transform: [{ scale: interpolate(progress.value, [0, 1], [0.6, 1], Extrapolation.CLAMP) }],
  }));

  return (
    <GestureDetector gesture={pan}>
      <Animated.View
        style={[styles.card, cardStyle]}
        pointerEvents={isTop ? 'auto' : 'none'}
        accessibilityElementsHidden={!isTop}
        importantForAccessibility={isTop ? 'auto' : 'no-hide-descendants'}
      >
        <ProfileCard user={user} interactive={isTop} onOpenProfile={() => onOpenProfile(user)} onMore={() => onMore(user)} />

        {isTop ? (
          <>
            <Animated.View style={[styles.wash, styles.washLike, likeStyle]} pointerEvents="none">
              <Animated.View style={[styles.verdict, { backgroundColor: theme.colors.like }, badgeStyle]}>
                <Ionicons name="heart" size={46} color={theme.colors.ink} />
              </Animated.View>
            </Animated.View>
            <Animated.View style={[styles.wash, styles.washNope, nopeStyle]} pointerEvents="none">
              <Animated.View style={[styles.verdict, { backgroundColor: theme.colors.white }, badgeStyle]}>
                <Ionicons name="close" size={50} color={theme.colors.ink} />
              </Animated.View>
            </Animated.View>
            <Animated.View style={[styles.wash, styles.washSuper, superStyle]} pointerEvents="none">
              <Animated.View style={[styles.verdict, { backgroundColor: theme.colors.superLike }, badgeStyle]}>
                <Ionicons name="star" size={44} color={theme.colors.ink} />
              </Animated.View>
            </Animated.View>
          </>
        ) : null}
      </Animated.View>
    </GestureDetector>
  );
});

const styles = StyleSheet.create({
  deck: { flex: 1 },
  card: {
    ...StyleSheet.absoluteFill,
    borderRadius: theme.radius.xl,
  },
  wash: {
    ...StyleSheet.absoluteFill,
    borderRadius: theme.radius.xl,
    alignItems: 'center',
    justifyContent: 'center',
    ...squircle,
  },
  washLike: { backgroundColor: theme.colors.washLike },
  washNope: { backgroundColor: theme.colors.washPass },
  washSuper: { backgroundColor: theme.colors.washSuper },
  verdict: { width: 104, height: 104, borderRadius: 52, alignItems: 'center', justifyContent: 'center' },
});
