import React, { useCallback, useEffect, useState } from 'react';
import { FlatList, StyleSheet, Text, View } from 'react-native';
import { endpoints } from '../api/endpoints';
import type { BlockedUser } from '../api/types';
import { Header } from '../components/Header';
import { Screen } from '../components/Screen';
import { useToast } from '../components/Toast';
import { Avatar, Button, EmptyState, ErrorState, Loading } from '../components/ui';
import { theme } from '../theme';
import { errorMessage } from '../utils/errors';

export default function BlockedUsersScreen() {
  const toast = useToast();
  const [items, setItems] = useState<BlockedUser[] | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [unblocking, setUnblocking] = useState<number | null>(null);

  const fetchBlocks = useCallback(() => {
    endpoints
      .blocks()
      .then((b) => {
        setItems(b);
        setError(null);
      })
      .catch((e) => setError(errorMessage(e)));
  }, []);

  useEffect(() => {
    fetchBlocks();
  }, [fetchBlocks]);

  const load = () => {
    setError(null);
    fetchBlocks();
  };

  const unblock = async (item: BlockedUser) => {
    if (unblocking !== null) return;
    setUnblocking(item.user_id);
    try {
      await endpoints.unblock(item.user_id);
      setItems((prev) => prev?.filter((b) => b.user_id !== item.user_id) ?? null);
      toast.show(`${item.name} is unblocked. They may appear in Discover again.`, 'success');
    } catch (e) {
      toast.show(errorMessage(e), 'error');
    } finally {
      setUnblocking(null);
    }
  };

  return (
    <Screen header={<Header title="Blocked accounts" />} edges={['top']}>
      {error ? (
        <ErrorState message={error} onRetry={load} />
      ) : !items ? (
        <Loading />
      ) : (
        <FlatList
          data={items}
          keyExtractor={(b) => String(b.user_id)}
          contentContainerStyle={items.length ? styles.list : styles.empty}
          ListEmptyComponent={
            <EmptyState icon="happy-outline" title="Nobody blocked" message="People you block will appear here. Unblocking won't bring back old matches or chats." />
          }
          renderItem={({ item }) => (
            <View style={styles.row}>
              <Avatar name={item.name} size={44} />
              <View style={styles.flex}>
                <Text style={styles.name}>{item.name}</Text>
                <Text style={styles.meta}>Blocked {new Date(item.blocked_at).toLocaleDateString()}</Text>
              </View>
              <Button
                label="Unblock"
                variant="secondary"
                size="sm"
                loading={unblocking === item.user_id}
                disabled={unblocking !== null}
                onPress={() => unblock(item)}
              />
            </View>
          )}
        />
      )}
    </Screen>
  );
}

const styles = StyleSheet.create({
  flex: { flex: 1 },
  list: { padding: theme.space(2) },
  empty: { flexGrow: 1, justifyContent: 'center' },
  row: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: theme.space(1.5),
    paddingVertical: theme.space(1.5),
    borderBottomWidth: StyleSheet.hairlineWidth,
    borderBottomColor: theme.colors.border,
  },
  name: { color: theme.colors.text, fontSize: theme.font.md, fontWeight: '600' },
  meta: { color: theme.colors.muted, fontSize: theme.font.xs, marginTop: 2 },
});
