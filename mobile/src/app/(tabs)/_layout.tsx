import { Ionicons } from '@expo/vector-icons';
import { LinearGradient } from 'expo-linear-gradient';
import { Tabs } from 'expo-router';
import type { BottomTabBarProps } from 'expo-router/tabs';
import React from 'react';
import { Pressable, StyleSheet, Text, View } from 'react-native';
import Animated, { LinearTransition, useReducedMotion } from 'react-native-reanimated';
import { useActivity } from '@/context/ActivityContext';
import { haptic } from '@/lib/haptics';
import { theme } from '@/theme';

type IconName = React.ComponentProps<typeof Ionicons>['name'];

const ICONS: Record<string, [IconName, IconName]> = {
  index: ['flame', 'flame-outline'],
  likes: ['heart', 'heart-outline'],
  chats: ['chatbubble-ellipses', 'chatbubble-ellipses-outline'],
  profile: ['person', 'person-outline'],
};

export default function TabsLayout() {
  const { unreadMessages, likesCount } = useActivity();

  return (
    <Tabs
      tabBar={(props) => <TabBar {...props} />}
      screenOptions={{ headerShown: false, sceneStyle: { backgroundColor: theme.colors.bg } }}
    >
      <Tabs.Screen name="index" options={{ title: 'Discover', tabBarAccessibilityLabel: 'Discover people' }} />
      <Tabs.Screen
        name="likes"
        options={{ title: 'Likes', tabBarAccessibilityLabel: likesCount > 0 ? `Likes, ${likesCount} waiting` : 'Likes' }}
      />
      <Tabs.Screen
        name="chats"
        options={{ title: 'Chats', tabBarAccessibilityLabel: unreadMessages > 0 ? `Chats, ${unreadMessages} unread` : 'Chats' }}
      />
      <Tabs.Screen name="profile" options={{ title: 'Profile' }} />
    </Tabs>
  );
}

/**
 * A floating pill instead of the platform bar. The tab you're on opens up into a white
 * capsule with its name; the others stay as quiet icons. It sits in the layout (not over it),
 * so no screen needs to pad for it — a short fade above softens where lists end.
 */
function TabBar({ state, descriptors, emitter, navigateToTab, insets }: BottomTabBarProps) {
  const { unreadMessages, likesCount } = useActivity();
  const reduceMotion = useReducedMotion();
  const badges: Record<string, { count: number; color: string }> = {
    likes: { count: likesCount, color: theme.colors.gold },
    chats: { count: unreadMessages, color: theme.colors.accent },
  };

  return (
    <View style={[styles.wrap, { paddingBottom: Math.max(insets.bottom, 12) }]}>
      <LinearGradient colors={['rgba(0,0,0,0)', theme.colors.bg]} style={styles.fade} pointerEvents="none" />
      <View style={styles.pill} accessibilityRole="tablist">
        {state.routes.map((route, index) => {
          const focused = index === state.index;
          const { options } = descriptors[route.key];
          const title = options.title ?? route.name;
          const [active, inactive] = ICONS[route.name] ?? ['ellipse', 'ellipse-outline'];
          const badge = badges[route.name];

          const onPress = () => {
            const event = emitter.emit({ type: 'tabPress', target: route.key, canPreventDefault: true });
            if (!focused && !event.defaultPrevented) {
              haptic.tap();
              navigateToTab(route.key);
            }
          };

          return (
            <Animated.View
              key={route.key}
              layout={reduceMotion ? undefined : LinearTransition.duration(theme.motion.base)}
              style={focused ? styles.slotFocused : styles.slot}
            >
              <Pressable
                accessibilityRole="tab"
                accessibilityState={{ selected: focused }}
                accessibilityLabel={options.tabBarAccessibilityLabel ?? title}
                onPress={onPress}
                onLongPress={() => emitter.emit({ type: 'tabLongPress', target: route.key })}
                style={({ pressed }) => [styles.item, focused && styles.itemFocused, pressed && !focused && styles.itemPressed]}
              >
                <View>
                  <Ionicons
                    name={focused ? active : inactive}
                    size={24}
                    color={focused ? theme.colors.ink : theme.colors.muted}
                  />
                  {badge && badge.count > 0 ? (
                    <View style={[styles.badge, { backgroundColor: badge.color }, focused && styles.badgeOnWhite]}>
                      <Text style={styles.badgeText}>{badge.count > 99 ? '99+' : badge.count}</Text>
                    </View>
                  ) : null}
                </View>
                {focused ? (
                  <Text style={styles.label} numberOfLines={1}>
                    {title}
                  </Text>
                ) : null}
              </Pressable>
            </Animated.View>
          );
        })}
      </View>
    </View>
  );
}

const BAR_HEIGHT = 64;

const styles = StyleSheet.create({
  wrap: { backgroundColor: theme.colors.bg, paddingHorizontal: theme.space(2.5), paddingTop: theme.space(0.75) },
  fade: { position: 'absolute', left: 0, right: 0, top: -20, height: 20 },
  pill: {
    flexDirection: 'row',
    alignItems: 'center',
    height: BAR_HEIGHT,
    padding: 6,
    gap: 2,
    borderRadius: BAR_HEIGHT / 2,
    backgroundColor: theme.colors.card,
  },
  slot: { flex: 1, height: '100%' },
  slotFocused: { flex: 1.9, height: '100%' },
  item: {
    flex: 1,
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'center',
    gap: 8,
    borderRadius: (BAR_HEIGHT - 12) / 2,
  },
  itemFocused: { backgroundColor: theme.colors.white },
  itemPressed: { backgroundColor: theme.colors.cardAlt },
  label: { flexShrink: 1, color: theme.colors.ink, fontSize: 15, fontWeight: '700', letterSpacing: -0.2 },
  badge: {
    position: 'absolute',
    top: -6,
    right: -10,
    minWidth: 18,
    height: 18,
    paddingHorizontal: 4,
    borderRadius: 9,
    alignItems: 'center',
    justifyContent: 'center',
    borderWidth: 2,
    borderColor: theme.colors.card,
  },
  badgeOnWhite: { borderColor: theme.colors.white },
  badgeText: { color: theme.colors.ink, fontSize: 10, fontWeight: '800' },
});
