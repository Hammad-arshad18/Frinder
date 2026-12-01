import { Ionicons } from '@expo/vector-icons';
import { router } from 'expo-router';
import React, { useCallback, useEffect, useState } from 'react';
import { FlatList, Pressable, RefreshControl, StyleSheet, Text, View } from 'react-native';
import { endpoints } from '../api/endpoints';
import type { AppNotification } from '../api/types';
import { Header } from '../components/Header';
import { Screen } from '../components/Screen';
import { Avatar, EmptyState, ErrorState, Loading } from '../components/ui';
import { shortTime } from '../lib/format';
import { theme } from '../theme';
import { errorMessage } from '../utils/errors';

export default function NotificationsScreen() {
  const [items, setItems] = useState<AppNotification[] | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [refreshing, setRefreshing] = useState(false);

  const load = useCallback(() => {
    endpoints
      .notifications()
      .then(({ data }) => {
        setItems(data);
        setError(null);
        // Opening the list counts as seeing them.
        endpoints.readAllNotifications().catch(() => {});
      })
      .catch((e) => setError(errorMessage(e)))
      .finally(() => setRefreshing(false));
  }, []);

  useEffect(() => {
    load();
  }, [load]);

  const open = (n: AppNotification) => {
    if (n.data.conversation_id) {
      router.push({ pathname: '/chat/[id]', params: { id: String(n.data.conversation_id) } });
    }
  };

  return (
    <Screen header={<Header title="Notifications" />} edges={['top']}>
      {error ? (
        <ErrorState
          message={error}
          onRetry={() => {
            // Back to the spinner while it tries again.
            setError(null);
            load();
          }}
        />
      ) : !items ? (
        <Loading />
      ) : (
        <FlatList
          data={items}
          keyExtractor={(n) => n.id}
          contentContainerStyle={items.length ? styles.list : styles.empty}
          refreshControl={
            <RefreshControl
              refreshing={refreshing}
              onRefresh={() => {
                setRefreshing(true);
                load();
              }}
              tintColor={theme.colors.accent}
            />
          }
          ListEmptyComponent={
            <EmptyState icon="notifications" color={theme.colors.lilac} title="All quiet" message="New matches and messages will show up here." />
          }
          renderItem={({ item }) => (
            <Pressable
              onPress={() => open(item)}
              style={({ pressed }) => [styles.row, !item.read_at && styles.unread, pressed && styles.pressed]}
              accessibilityRole="button"
              accessibilityLabel={`${item.title}. ${item.body}`}
            >
              {item.data.photo_url ? (
                <Avatar uri={item.data.photo_url} size={48} />
              ) : (
                <View style={[styles.icon, { backgroundColor: item.kind === 'match' ? theme.colors.accent : theme.colors.info }]}>
                  <Ionicons name={item.kind === 'match' ? 'heart' : 'chatbubble-ellipses'} size={22} color={theme.colors.ink} />
                </View>
              )}
              <View style={styles.flex}>
                <Text style={[styles.title, !item.read_at && styles.titleUnread]} numberOfLines={1}>
                  {item.title}
                </Text>
                <Text style={styles.body} numberOfLines={2}>
                  {item.body}
                </Text>
              </View>
              <View style={styles.trailing}>
                <Text style={styles.time}>{shortTime(item.created_at)}</Text>
                {!item.read_at ? <View style={styles.dot} /> : null}
              </View>
            </Pressable>
          )}
        />
      )}
    </Screen>
  );
}

const styles = StyleSheet.create({
  flex: { flex: 1 },
  list: { paddingVertical: theme.space(1) },
  empty: { flexGrow: 1, justifyContent: 'center' },
  row: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: theme.space(1.5),
    paddingHorizontal: theme.space(2.5),
    paddingVertical: theme.space(1.5),
  },
  unread: {},
  pressed: { backgroundColor: theme.colors.card },
  icon: { width: 48, height: 48, borderRadius: 24, alignItems: 'center', justifyContent: 'center' },
  title: { color: theme.colors.text, fontSize: theme.font.md, fontWeight: '500' },
  titleUnread: { fontWeight: '700' },
  body: { color: theme.colors.muted, fontSize: theme.font.sm, marginTop: 2, lineHeight: 19 },
  trailing: { alignItems: 'flex-end', gap: 8 },
  time: { color: theme.colors.faint, fontSize: theme.font.xs },
  dot: { width: 9, height: 9, borderRadius: 5, backgroundColor: theme.colors.accent },
});
