import { Ionicons } from '@expo/vector-icons';
import { router, useFocusEffect } from 'expo-router';
import React, { useCallback, useMemo, useRef, useState } from 'react';
import { FlatList, Pressable, RefreshControl, StyleSheet, Text, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { endpoints } from '../api/endpoints';
import type { Conversation, Match } from '../api/types';
import { Avatar, Button, EmptyState, ErrorState, Loading, TextField } from '../components/ui';
import { useActivity } from '../context/ActivityContext';
import { useRealtime } from '../context/RealtimeContext';
import { shortTime } from '../lib/format';
import { display, theme } from '../theme';
import { errorMessage } from '../utils/errors';

/** New matches (no messages yet) on top, then conversations by most recent activity. */
export default function ChatsScreen() {
  const { refreshUnread, likesCount } = useActivity();
  const [query, setQuery] = useState('');
  const { subscribe } = useRealtime();
  const [matches, setMatches] = useState<Match[]>([]);
  const [conversations, setConversations] = useState<Conversation[]>([]);
  const [loading, setLoading] = useState(true);
  const [refreshing, setRefreshing] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const load = useCallback(
    async (mode: 'initial' | 'refresh' | 'silent' = 'initial') => {
      if (mode === 'refresh') setRefreshing(true);
      try {
        const [m, c] = await Promise.all([endpoints.matches(), endpoints.conversations()]);
        setMatches(m);
        setConversations(c);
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

  // First focus shows errors; later focus refreshes are silent.
  const loadedOnce = useRef(false);
  useFocusEffect(
    useCallback(() => {
      load(loadedOnce.current ? 'silent' : 'initial');
      loadedOnce.current = true;
    }, [load]),
  );

  // While visible, keep the inbox live: new messages, matches and unmatches reorder it straight away.
  // Bursts (several messages in a row) collapse into one reload.
  useFocusEffect(
    useCallback(() => {
      let timer: ReturnType<typeof setTimeout> | undefined;
      const unsubscribe = subscribe((event) => {
        if (event.name === 'user.typing') return;
        clearTimeout(timer);
        timer = setTimeout(() => load('silent'), 400);
      });
      return () => {
        clearTimeout(timer);
        unsubscribe();
      };
    }, [subscribe, load]),
  );

  const needle = query.trim().toLowerCase();
  const newMatches = useMemo(
    () => matches.filter((m) => !m.last_message && m.user.name.toLowerCase().includes(needle)),
    [matches, needle],
  );
  const threads = useMemo(
    () =>
      conversations.filter(
        (c) =>
          c.last_message &&
          (c.user.name.toLowerCase().includes(needle) || c.last_message.body.toLowerCase().includes(needle)),
      ),
    [conversations, needle],
  );
  const allThreads = conversations.filter((c) => c.last_message).length;

  const openChat = (conversationId: number | null) => {
    if (conversationId) router.push({ pathname: '/chat/[id]', params: { id: String(conversationId) } });
  };

  if (loading) {
    return (
      <SafeAreaView style={styles.safe} edges={['top']}>
        <Title />
        <Loading />
      </SafeAreaView>
    );
  }

  if (error && !matches.length) {
    return (
      <SafeAreaView style={styles.safe} edges={['top']}>
        <Title />
        <View style={styles.center}>
          <ErrorState message={error} onRetry={() => load('initial')} />
        </View>
      </SafeAreaView>
    );
  }

  if (!matches.length) {
    return (
      <SafeAreaView style={styles.safe} edges={['top']}>
        <Title />
        <View style={styles.center}>
          <EmptyState
            icon="chatbubbles"
            title="No matches yet"
            message="When someone you liked likes you back, they'll show up here and you can start chatting."
            action={
              likesCount > 0 ? (
                <Button label={`See who likes you (${likesCount})`} icon="heart" variant="accent" onPress={() => router.navigate('/likes')} />
              ) : (
                <Button label="Start swiping" icon="flame" onPress={() => router.navigate('/')} />
              )
            }
          />
        </View>
      </SafeAreaView>
    );
  }

  return (
    <SafeAreaView style={styles.safe} edges={['top']}>
      <FlatList
        data={threads}
        keyExtractor={(item) => String(item.id)}
        contentContainerStyle={styles.list}
        refreshControl={<RefreshControl refreshing={refreshing} onRefresh={() => load('refresh')} tintColor={theme.colors.accent} />}
        ListHeaderComponent={
          <View>
            <Title />
            {allThreads > 3 ? (
              <View style={styles.search}>
                <TextField
                  icon="search"
                  value={query}
                  onChangeText={setQuery}
                  placeholder="Search names and messages"
                  returnKeyType="search"
                  accessibilityLabel="Search chats"
                />
              </View>
            ) : null}
            {newMatches.length || (likesCount > 0 && !needle) ? (
              <View style={styles.section}>
                <Text style={styles.sectionTitle}>New matches</Text>
                <FlatList
                  horizontal
                  data={newMatches}
                  ListHeaderComponent={
                    likesCount > 0 && !needle ? (
                      <Pressable
                        onPress={() => router.navigate('/likes')}
                        style={styles.newMatch}
                        accessibilityRole="button"
                        accessibilityLabel={`${likesCount} ${likesCount === 1 ? 'person likes' : 'people like'} you. Open Likes`}
                      >
                        <View style={styles.likesTile}>
                          <Ionicons name="heart" size={20} color={theme.colors.ink} />
                          <Text style={styles.likesTileCount}>{likesCount > 99 ? '99+' : likesCount}</Text>
                        </View>
                        <Text style={styles.newMatchName} numberOfLines={1}>
                          Likes you
                        </Text>
                      </Pressable>
                    ) : undefined
                  }
                  keyExtractor={(m) => String(m.id)}
                  showsHorizontalScrollIndicator={false}
                  contentContainerStyle={styles.newMatches}
                  renderItem={({ item }) => (
                    <Pressable
                      onPress={() => openChat(item.conversation_id)}
                      style={styles.newMatch}
                      accessibilityRole="button"
                      accessibilityLabel={`Start chatting with ${item.user.name}`}
                    >
                      <Avatar uri={item.user.photo_url} name={item.user.name} size={66} ring online={item.user.recently_active} />
                      <Text style={styles.newMatchName} numberOfLines={1}>
                        {item.user.name}
                      </Text>
                    </Pressable>
                  )}
                />
              </View>
            ) : null}
            <Text style={[styles.sectionTitle, styles.messagesTitle]}>Messages</Text>
          </View>
        }
        ListEmptyComponent={
          <View style={styles.noThreads}>
            <Text style={styles.noThreadsText}>
              {needle
                ? `No chats match "${query.trim()}".`
                : 'Say hi to one of your new matches. A question about their profile is a great opener.'}
            </Text>
          </View>
        }
        renderItem={({ item }) => <ThreadRow conversation={item} onPress={() => openChat(item.id)} />}
      />
    </SafeAreaView>
  );
}

function Title() {
  return (
    <View style={styles.header}>
      <Text style={styles.title} accessibilityRole="header">
        Chats
      </Text>
    </View>
  );
}

function ThreadRow({ conversation, onPress }: { conversation: Conversation; onPress: () => void }) {
  const unread = conversation.unread_count > 0;
  const last = conversation.last_message;
  const preview = last ? `${last.is_mine ? 'You: ' : ''}${last.body}` : '';

  return (
    <Pressable
      onPress={onPress}
      style={({ pressed }) => [styles.row, pressed && styles.rowPressed]}
      accessibilityRole="button"
      accessibilityLabel={`${conversation.user.name}. ${unread ? `${conversation.unread_count} unread. ` : ''}${preview}`}
    >
      <Avatar uri={conversation.user.photo_url} name={conversation.user.name} size={58} online={conversation.user.recently_active} />
      <View style={styles.rowBody}>
        <View style={styles.rowTop}>
          <Text style={[styles.rowName, unread && styles.bold]} numberOfLines={1}>
            {conversation.user.name}
          </Text>
          <Text style={[styles.rowTime, unread && styles.rowTimeUnread]}>{shortTime(conversation.last_message_at)}</Text>
        </View>
        <View style={styles.rowBottom}>
          {last?.is_mine && last.read_at ? <Ionicons name="checkmark-done" size={16} color={theme.colors.info} /> : null}
          <Text style={[styles.rowPreview, unread && styles.rowPreviewUnread]} numberOfLines={1}>
            {preview}
          </Text>
          {unread ? (
            <View style={styles.unread}>
              <Text style={styles.unreadText}>{conversation.unread_count}</Text>
            </View>
          ) : null}
        </View>
      </View>
    </Pressable>
  );
}

const styles = StyleSheet.create({
  safe: { flex: 1, backgroundColor: theme.colors.bg },
  center: { flex: 1, justifyContent: 'center' },
  header: { paddingHorizontal: theme.space(2.5), paddingTop: theme.space(1), paddingBottom: theme.space(2) },
  title: { color: theme.colors.text, ...display.title },
  search: { paddingHorizontal: theme.space(2.5), marginBottom: theme.space(0.5) },
  likesTile: {
    width: 76,
    height: 76,
    borderRadius: 38,
    alignItems: 'center',
    justifyContent: 'center',
    backgroundColor: theme.colors.gold,
  },
  likesTileCount: { color: theme.colors.ink, fontFamily: theme.fonts.displayBold, fontSize: 18, lineHeight: 21 },
  list: { paddingBottom: theme.space(4) },
  section: { marginBottom: theme.space(1.5) },
  sectionTitle: {
    color: theme.colors.text,
    ...display.subheading,
    paddingHorizontal: theme.space(2.5),
    marginBottom: theme.space(1.5),
  },
  messagesTitle: { marginTop: theme.space(1.5), marginBottom: theme.space(0.5) },
  newMatches: { paddingHorizontal: theme.space(2.5), gap: theme.space(1.75) },
  newMatch: { alignItems: 'center', width: 78, gap: 8 },
  newMatchName: { color: theme.colors.text, fontSize: 13, fontWeight: '600' },
  row: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: theme.space(1.75),
    paddingHorizontal: theme.space(2.5),
    paddingVertical: theme.space(1.25),
  },
  rowPressed: { backgroundColor: theme.colors.card },
  rowBody: { flex: 1, gap: 3 },
  rowTop: { flexDirection: 'row', alignItems: 'center', gap: theme.space(1) },
  rowName: { flex: 1, color: theme.colors.text, fontSize: 17, fontWeight: '600', letterSpacing: -0.2 },
  bold: { fontWeight: '800' },
  rowTime: { color: theme.colors.faint, fontSize: 13, fontVariant: ['tabular-nums'] },
  rowTimeUnread: { color: theme.colors.accent, fontWeight: '700' },
  rowBottom: { flexDirection: 'row', alignItems: 'center', gap: 6 },
  rowPreview: { flex: 1, color: theme.colors.muted, fontSize: 15, lineHeight: 20 },
  rowPreviewUnread: { color: theme.colors.text, fontWeight: '600' },
  unread: {
    minWidth: 22,
    height: 22,
    paddingHorizontal: 7,
    borderRadius: 11,
    backgroundColor: theme.colors.accent,
    alignItems: 'center',
    justifyContent: 'center',
  },
  unreadText: { color: theme.colors.ink, fontSize: 12, fontWeight: '800' },
  noThreads: { alignItems: 'center', paddingHorizontal: theme.space(4), paddingVertical: theme.space(3) },
  noThreadsText: { color: theme.colors.muted, textAlign: 'center', fontSize: 15, lineHeight: 22 },
});
