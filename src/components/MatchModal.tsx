import { Ionicons } from '@expo/vector-icons';
import { Image } from 'expo-image';
import { StatusBar } from 'expo-status-bar';
import React, { useEffect } from 'react';
import { Modal, Pressable, StyleSheet, Text, useWindowDimensions, View } from 'react-native';
import Animated, { FadeIn, FadeInDown, ZoomIn } from 'react-native-reanimated';
import { SafeAreaView } from 'react-native-safe-area-context';
import type { Match, User } from '../api/types';
import { haptic } from '../lib/haptics';
import { squircle, theme } from '../theme';
import { Button } from './ui';

/** Openers you can send straight from the match screen; they land in the chat composer. */
function openersFor(user: User): string[] {
  const first = user.prompts[0];
  const interest = user.interests[0];
  return [
    `Hey ${user.name}! 👋`,
    first ? `Okay, I need to hear more about "${first.answer.replace(/[.!]+$/, '')}"` : null,
    interest ? `Fellow ${interest.toLowerCase()} fan? Tell me everything.` : null,
  ].filter(Boolean) as string[];
}

function Photo({ uri, name, tilt }: { uri?: string | null; name?: string; tilt: number }) {
  return (
    <View style={[styles.photoFrame, { transform: [{ rotate: `${tilt}deg` }] }]}>
      {uri ? (
        <Image source={{ uri }} style={styles.photo} contentFit="cover" accessibilityLabel={name ? `${name}'s photo` : undefined} />
      ) : (
        <View style={[styles.photo, styles.photoFallback]}>
          <Text style={styles.photoInitial}>{name?.charAt(0) ?? '?'}</Text>
        </View>
      )}
    </View>
  );
}

/**
 * Full-screen "It's a match" moment with a direct path to the conversation.
 * The one place the whole screen turns pink: everything on it is ink or white.
 */
export function MatchModal({
  match,
  me,
  onMessage,
  onClose,
}: {
  match: Match | null;
  me: User | null;
  /** `draft` pre-fills the chat composer. */
  onMessage: (match: Match, draft?: string) => void;
  onClose: () => void;
}) {
  const { height } = useWindowDimensions();
  // Short screens get two openers so nothing collides with the photos.
  const openerCount = height < 720 ? 2 : 3;

  useEffect(() => {
    if (match) haptic.success();
  }, [match]);

  return (
    <Modal visible={!!match} animationType="fade" transparent onRequestClose={onClose} statusBarTranslucent>
      {match ? (
        <View style={styles.root}>
          <StatusBar style="dark" />
          <SafeAreaView style={styles.safe}>
            <Animated.View entering={FadeInDown.duration(420)} style={styles.headline}>
              <Text style={styles.title} accessibilityRole="header" numberOfLines={1} adjustsFontSizeToFit>
                {"It's a match"}
              </Text>
              <Text style={styles.subtitle}>You and {match.user.name} liked each other.</Text>
            </Animated.View>

            <View style={styles.photos}>
              <Animated.View entering={ZoomIn.delay(120).springify()} style={styles.left}>
                <Photo uri={me?.photo_url} name={me?.name} tilt={-7} />
              </Animated.View>
              <Animated.View entering={ZoomIn.delay(260).springify()} style={styles.right}>
                <Photo uri={match.user.photo_url} name={match.user.name} tilt={6} />
              </Animated.View>
              <Animated.View entering={ZoomIn.delay(420).springify()} style={styles.heart}>
                <Ionicons name="heart" size={28} color={theme.colors.accent} />
              </Animated.View>
            </View>

            <Animated.View entering={FadeIn.delay(500)} style={styles.bottom}>
              <Text style={styles.openersLabel}>Break the ice</Text>
              <View style={styles.openers}>
                {openersFor(match.user)
                  .slice(0, openerCount)
                  .map((text) => (
                  <Pressable
                    key={text}
                    accessibilityRole="button"
                    accessibilityLabel={`Start with: ${text}`}
                    onPress={() => {
                      haptic.tap();
                      onMessage(match, text);
                    }}
                    style={({ pressed }) => [styles.opener, pressed && styles.openerPressed]}
                  >
                    <Text style={styles.openerText} numberOfLines={2}>
                      {text}
                    </Text>
                    <Ionicons name="arrow-up-circle" size={24} color={theme.colors.ink} />
                  </Pressable>
                ))}
              </View>
              <Button label={`Message ${match.user.name}`} icon="chatbubble-ellipses" variant="ink" onPress={() => onMessage(match)} />
              <Pressable
                accessibilityRole="button"
                onPress={onClose}
                hitSlop={8}
                style={({ pressed }) => [styles.keep, pressed && styles.openerPressed]}
              >
                <Text style={styles.keepText}>Keep swiping</Text>
              </Pressable>
            </Animated.View>
          </SafeAreaView>
        </View>
      ) : null}
    </Modal>
  );
}

const PHOTO_W = 140;
const PHOTO_H = 184;

const styles = StyleSheet.create({
  root: { flex: 1, backgroundColor: theme.colors.accent },
  safe: { flex: 1, justifyContent: 'space-between', paddingHorizontal: theme.space(3), paddingBottom: theme.space(1.5) },
  headline: { alignItems: 'center', gap: theme.space(0.5), marginTop: theme.space(3) },
  title: {
    color: theme.colors.ink,
    fontFamily: theme.fonts.displayBold,
    fontSize: 56,
    lineHeight: 62,
    letterSpacing: -2.2,
    textAlign: 'center',
  },
  subtitle: { color: theme.colors.ink, fontSize: theme.font.lg, fontWeight: '500', textAlign: 'center' },
  photos: { flexDirection: 'row', alignItems: 'center', justifyContent: 'center', height: PHOTO_H + 48 },
  left: { marginRight: -22, marginTop: -16 },
  right: { marginLeft: -22, marginTop: 24 },
  heart: {
    position: 'absolute',
    bottom: 0,
    alignSelf: 'center',
    width: 60,
    height: 60,
    borderRadius: 30,
    alignItems: 'center',
    justifyContent: 'center',
    backgroundColor: theme.colors.ink,
  },
  photoFrame: { padding: 6, borderRadius: 34, backgroundColor: theme.colors.white, ...squircle },
  photo: { width: PHOTO_W, height: PHOTO_H, borderRadius: 28, backgroundColor: theme.colors.cardAlt, ...squircle },
  photoFallback: { alignItems: 'center', justifyContent: 'center' },
  photoInitial: { color: theme.colors.text, fontSize: 64, fontFamily: theme.fonts.displayBold },
  bottom: { gap: theme.space(1) },
  openersLabel: { color: theme.colors.ink, fontSize: theme.font.sm, fontWeight: '700', marginBottom: 2, paddingHorizontal: 4 },
  openers: { gap: theme.space(1), marginBottom: theme.space(1) },
  opener: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: theme.space(1),
    minHeight: 52,
    paddingVertical: theme.space(1.25),
    paddingLeft: theme.space(2.25),
    paddingRight: theme.space(1.5),
    borderRadius: 26,
    backgroundColor: theme.colors.white,
    ...squircle,
  },
  openerPressed: { opacity: 0.75 },
  openerText: { flex: 1, color: theme.colors.ink, fontSize: 15, fontWeight: '600', lineHeight: 20 },
  keep: { height: 48, alignItems: 'center', justifyContent: 'center' },
  keepText: { color: theme.colors.ink, fontSize: 16, fontWeight: '700' },
});
