import { Ionicons } from '@expo/vector-icons';
import { router } from 'expo-router';
import React from 'react';
import { StyleSheet, Text, useWindowDimensions, View } from 'react-native';
import Animated, { FadeInDown, ZoomIn } from 'react-native-reanimated';
import { SafeAreaView } from 'react-native-safe-area-context';
import { Wordmark } from '../components/Brand';
import { Banner, Button } from '../components/ui';
import { useAuth } from '../context/AuthContext';
import { theme } from '../theme';

type Sticker = {
  icon: React.ComponentProps<typeof Ionicons>['name'];
  text: string;
  color: string;
  tilt: number;
  align: 'flex-start' | 'center' | 'flex-end';
};

/** The three promises, slapped on like stickers. */
const STICKERS: Sticker[] = [
  { icon: 'gift', text: 'Free. Actually free.', color: theme.colors.accent, tilt: -4, align: 'flex-start' },
  { icon: 'shield-checkmark', text: 'Report and block in two taps', color: theme.colors.gold, tilt: 3, align: 'flex-end' },
  { icon: 'lock-closed', text: 'Your location stays private', color: theme.colors.lilac, tilt: -2, align: 'center' },
];

export default function WelcomeScreen() {
  const { notice, clearNotice } = useAuth();
  const { height } = useWindowDimensions();
  const compact = height < 720;

  return (
    <SafeAreaView style={styles.safe}>
      <Wordmark size={26} />

      <View style={styles.stickers} accessibilityRole="list">
        {STICKERS.map((s, i) => (
          <Animated.View
            key={s.text}
            entering={ZoomIn.delay(150 + i * 110).springify().damping(14)}
            style={{ alignSelf: s.align }}
          >
            <View style={[styles.sticker, { backgroundColor: s.color, transform: [{ rotate: `${s.tilt}deg` }] }]}>
              <Ionicons name={s.icon} size={20} color={theme.colors.ink} />
              <Text style={styles.stickerText}>{s.text}</Text>
            </View>
          </Animated.View>
        ))}
      </View>

      <Animated.View entering={FadeInDown.duration(420)} style={styles.bottom}>
        <Text style={[styles.headline, compact && styles.headlineCompact]} accessibilityRole="header">
          Meet people worth meeting.
        </Text>
        <Text style={styles.tagline}>Swipe, match and talk with people near you. No subscriptions, no paid swipes, no ads.</Text>

        <View style={styles.actions}>
          {notice ? <Banner tone="warning" icon="alert-circle-outline" text={notice} action={{ label: 'OK', onPress: clearNotice }} /> : null}
          <Button label="Create account" onPress={() => router.push('/register')} />
          <Button label="I already have an account" variant="secondary" onPress={() => router.push('/login')} />
          <Text style={styles.legal}>
            By continuing you agree to our{' '}
            <Text style={styles.link} onPress={() => router.push('/legal/terms')}>
              Terms
            </Text>{' '}
            and{' '}
            <Text style={styles.link} onPress={() => router.push('/legal/privacy')}>
              Privacy Policy
            </Text>
            . You must be 18+.
          </Text>
        </View>
      </Animated.View>
    </SafeAreaView>
  );
}

const styles = StyleSheet.create({
  safe: {
    flex: 1,
    backgroundColor: theme.colors.bg,
    paddingHorizontal: theme.space(3),
    paddingTop: theme.space(1.5),
    justifyContent: 'space-between',
  },
  stickers: { flex: 1, justifyContent: 'center', gap: theme.space(2), paddingVertical: theme.space(2) },
  sticker: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: theme.space(1.25),
    maxWidth: '100%',
    paddingVertical: theme.space(1.75),
    paddingHorizontal: theme.space(2.25),
    borderRadius: theme.radius.pill,
  },
  stickerText: { flexShrink: 1, color: theme.colors.ink, fontFamily: theme.fonts.display, fontSize: 17, lineHeight: 22, letterSpacing: -0.2 },
  bottom: { gap: theme.space(1.5) },
  headline: {
    color: theme.colors.text,
    fontFamily: theme.fonts.displayBold,
    fontSize: 46,
    lineHeight: 50,
    letterSpacing: -1.6,
  },
  headlineCompact: { fontSize: 38, lineHeight: 42, letterSpacing: -1.2 },
  tagline: { color: theme.colors.muted, fontSize: theme.font.lg, lineHeight: 26 },
  actions: { gap: theme.space(1.25), marginTop: theme.space(1.5), paddingBottom: theme.space(1.5) },
  legal: { color: theme.colors.faint, fontSize: theme.font.xs, textAlign: 'center', lineHeight: 18, marginTop: theme.space(0.5) },
  link: { color: theme.colors.muted, textDecorationLine: 'underline' },
});
