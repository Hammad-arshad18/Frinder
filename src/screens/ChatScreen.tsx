import { Ionicons } from '@expo/vector-icons';
import { router, useFocusEffect, useLocalSearchParams } from 'expo-router';
import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import {
  ActivityIndicator,
  AppState,
  FlatList,
  KeyboardAvoidingView,
  Modal,
  Platform,
  Pressable,
  StyleSheet,
  Text,
  TextInput,
  View,
} from 'react-native';
import Animated, { FadeIn, FadeInUp } from 'react-native-reanimated';
import { SafeAreaView } from 'react-native-safe-area-context';
import { endpoints } from '../api/endpoints';
import { type Conversation, type Message, REACTIONS, type Reaction } from '../api/types';
import { SafetySheet } from '../components/SafetySheet';
import { useToast } from '../components/Toast';
import { Avatar, Banner, ErrorState, IconButton, Loading } from '../components/ui';
import { useActivity } from '../context/ActivityContext';
import { useAuth } from '../context/AuthContext';
import { useRealtime } from '../context/RealtimeContext';
import { clockTime, dayLabel, uid } from '../lib/format';
import { haptic } from '../lib/haptics';
import { display, squircle, theme } from '../theme';
import { errorMessage } from '../utils/errors';

/** Fallback only: used while the Ably channel isn't attached. */
const POLL_MS = 3000;
const TYPING_THROTTLE_MS = 3000;
/** Hide "typing…" if no new typing ping arrives within this window. */
const TYPING_VISIBLE_MS = 6000;
const MAX_LENGTH = 2000;

type ChatItem = Message & { status?: 'sending' | 'failed' };

export default function ChatScreen() {
  const { id, draft: initialDraft } = useLocalSearchParams<{ id: string; draft?: string }>();
  const conversationId = Number(id);
  const toast = useToast();
  const { refreshUnread } = useActivity();
  const { live, subscribe } = useRealtime();
  const { user: me } = useAuth();
  const myId = me?.id;

  const [conversation, setConversation] = useState<Conversation | null>(null);
  const [messages, setMessages] = useState<ChatItem[]>([]); // newest first (inverted list)
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [hasMore, setHasMore] = useState(false);
  const [loadingOlder, setLoadingOlder] = useState(false);
  const [typing, setTyping] = useState(false);
  const [lastReadId, setLastReadId] = useState<number | null>(null);
  const [canSend, setCanSend] = useState(true);
  // An opener picked on the match screen arrives pre-filled.
  const [draft, setDraft] = useState(initialDraft ?? '');
  const [picker, setPicker] = useState<ChatItem | null>(null);
  const [warning, setWarning] = useState<string | null>(null);
  const [safetyOpen, setSafetyOpen] = useState(false);
  const [reportMessageId, setReportMessageId] = useState<number | undefined>();
  const lastTypingPing = useRef(0);
  const typingTimer = useRef<ReturnType<typeof setTimeout> | undefined>(undefined);

  const showTyping = useCallback((on: boolean) => {
    clearTimeout(typingTimer.current);
    setTyping(on);
    if (on) typingTimer.current = setTimeout(() => setTyping(false), TYPING_VISIBLE_MS);
  }, []);
  useEffect(() => () => clearTimeout(typingTimer.current), []);

  const newestServerId = useMemo(() => messages.find((m) => m.id > 0)?.id, [messages]);
  const newestRef = useRef<number | undefined>(undefined);
  useEffect(() => {
    newestRef.current = newestServerId;
  }, [newestServerId]);

  const markRead = useCallback(async () => {
    await endpoints.markRead(conversationId).catch(() => {});
    refreshUnread();
  }, [conversationId, refreshUnread]);

  // Initial load
  useEffect(() => {
    let active = true;
    (async () => {
      try {
        const [conv, page] = await Promise.all([endpoints.conversation(conversationId), endpoints.messages(conversationId)]);
        if (!active) return;
        setConversation(conv);
        setMessages(page.data);
        setHasMore(page.meta.has_more);
        showTyping(page.meta.typing);
        setLastReadId(page.meta.last_read_id);
        setCanSend(page.meta.can_send);
        markRead();
      } catch (e) {
        if (active) setError(errorMessage(e));
      } finally {
        if (active) setLoading(false);
      }
    })();
    return () => {
      active = false;
    };
  }, [conversationId, markRead, showTyping]);

  /**
   * Add messages from the server (live event or catch-up fetch), newest first.
   * A message matching one of our optimistic bubbles by client_id replaces it in place.
   */
  const mergeIncoming = useCallback((incoming: Message[]) => {
    if (!incoming.length) return;
    setMessages((prev) => {
      let next = prev;
      const fresh: ChatItem[] = [];
      for (const message of incoming) {
        if (next.some((m) => m.id === message.id) || fresh.some((m) => m.id === message.id)) continue;
        const pending = message.client_id ? next.findIndex((m) => m.client_id === message.client_id) : -1;
        if (pending >= 0) {
          next = next.map((m, i) => (i === pending ? { ...message, status: undefined } : m));
        } else {
          fresh.push(message);
        }
      }
      return fresh.length ? [...fresh.sort((a, b) => b.id - a.id), ...next] : next;
    });
  }, []);

  /** Fetch anything newer than what we have, plus typing / receipt / can-send state. */
  const catchUp = useCallback(async () => {
    if (AppState.currentState !== 'active') return;
    try {
      const page = await endpoints.messages(conversationId, newestRef.current ? { after: newestRef.current } : {});
      showTyping(page.meta.typing);
      setLastReadId(page.meta.last_read_id);
      setCanSend(page.meta.can_send);
      mergeIncoming(page.data);
      if (page.data.some((m) => !m.is_mine)) {
        haptic.tap();
        markRead();
      }
    } catch {
      // The next event, resync or poll will try again.
    }
  }, [conversationId, markRead, mergeIncoming, showTyping]);

  // Live: messages, typing, read receipts and unmatch arrive over Ably the moment they happen.
  useEffect(
    () =>
      subscribe((event) => {
        if (event.name === 'resync') {
          catchUp();
          return;
        }
        if (event.name === 'like.received' || event.data.conversation_id !== conversationId) return;

        switch (event.name) {
          case 'message.sent': {
            const mine = event.data.sender_id === myId;
            mergeIncoming([{ ...event.data, is_mine: mine }]);
            if (!mine) {
              showTyping(false);
              haptic.tap();
              markRead();
            }
            break;
          }
          case 'user.typing':
            if (event.data.user_id !== myId) showTyping(true);
            break;
          case 'message.reacted': {
            const { message_id, reaction } = event.data;
            setMessages((prev) => prev.map((m) => (m.id === message_id ? { ...m, reaction } : m)));
            if (event.data.user_id !== myId && reaction) haptic.tap();
            break;
          }
          case 'messages.read':
            setLastReadId((prev) => Math.max(prev ?? 0, event.data.last_read_id));
            break;
          case 'match.removed':
            showTyping(false);
            setCanSend(false);
            break;
        }
      }),
    [subscribe, conversationId, myId, catchUp, mergeIncoming, markRead, showTyping],
  );

  // Fallback: poll while this screen is focused and the live channel is down (or Ably isn't set up).
  useFocusEffect(
    useCallback(() => {
      if (live) return;
      const interval = setInterval(catchUp, POLL_MS);
      return () => clearInterval(interval);
    }, [live, catchUp]),
  );

  const loadOlder = async () => {
    if (!hasMore || loadingOlder) return;
    const oldest = [...messages].reverse().find((m) => m.id > 0);
    if (!oldest) return;
    setLoadingOlder(true);
    try {
      const page = await endpoints.messages(conversationId, { before: oldest.id });
      setMessages((prev) => [...prev, ...page.data]);
      setHasMore(page.meta.has_more);
    } catch (e) {
      toast.show(errorMessage(e), 'error');
    } finally {
      setLoadingOlder(false);
    }
  };

  const deliver = async (item: ChatItem) => {
    try {
      const { data, warning: w } = await endpoints.sendMessage(conversationId, item.body, item.client_id!);
      // The live event may have landed first; either way the bubble ends up as the server copy, once.
      setMessages((prev) =>
        prev
          .filter((m) => m.id !== data.id || m.client_id === item.client_id)
          .map((m) => (m.client_id === item.client_id ? { ...data, status: undefined } : m)),
      );
      if (w) setWarning(w);
    } catch (e) {
      haptic.warning();
      setMessages((prev) => prev.map((m) => (m.client_id === item.client_id ? { ...m, status: 'failed' } : m)));
      toast.show(errorMessage(e), 'error');
    }
  };

  const send = () => {
    const body = draft.trim();
    if (!body || !canSend) return;
    haptic.tap();
    const pending: ChatItem = {
      id: -Date.now(),
      conversation_id: conversationId,
      sender_id: 0,
      is_mine: true,
      body,
      client_id: uid(),
      read_at: null,
      created_at: new Date().toISOString(),
      status: 'sending',
    };
    setMessages((prev) => [pending, ...prev]);
    setDraft('');
    deliver(pending);
  };

  const retry = (item: ChatItem) => {
    setMessages((prev) => prev.map((m) => (m.client_id === item.client_id ? { ...m, status: 'sending' } : m)));
    deliver(item);
  };

  const onChangeDraft = (text: string) => {
    setDraft(text);
    const now = Date.now();
    if (text.length > 0 && now - lastTypingPing.current > TYPING_THROTTLE_MS) {
      lastTypingPing.current = now;
      endpoints.typing(conversationId).catch(() => {});
    }
  };

  /** React to one of their messages. Optimistic; picking the same reaction again removes it. */
  const react = async (item: ChatItem, reaction: Reaction) => {
    if (item.is_mine || item.id < 0 || !canSend) return;
    const next = item.reaction === reaction ? null : reaction;
    const previous = item.reaction ?? null;
    const set = (value: Reaction | null) =>
      setMessages((prev) => prev.map((m) => (m.id === item.id ? { ...m, reaction: value } : m)));
    haptic.tap();
    set(next);
    try {
      await endpoints.react(conversationId, item.id, next);
    } catch (e) {
      set(previous);
      toast.show(errorMessage(e), 'error');
    }
  };

  const onLongPress = (item: ChatItem) => {
    if (item.is_mine || item.id < 0 || !conversation) return;
    haptic.tap();
    setPicker(item);
  };

  const other = conversation?.user;
  const myLastSent = messages.find((m) => m.is_mine && m.id > 0);
  const seen = !!(myLastSent && lastReadId && lastReadId >= myLastSent.id);

  const icebreakers = useMemo(() => {
    if (!other) return [];
    const ideas: string[] = [];
    if (other.prompts[0]) ideas.push(`"${other.prompts[0].answer}" — tell me more!`);
    if (other.interests[0]) ideas.push(`You're into ${other.interests[0].toLowerCase()} too? 👀`);
    ideas.push(`Hey ${other.name}! How's your week going?`);
    return ideas.slice(0, 3);
  }, [other]);

  if (loading) {
    return (
      <SafeAreaView style={styles.safe}>
        <Loading />
      </SafeAreaView>
    );
  }

  if (error || !conversation || !other) {
    return (
      <SafeAreaView style={styles.safe}>
        <View style={styles.headerBar}>
          <IconButton icon="chevron-back" label="Back" onPress={() => router.back()} />
        </View>
        <View style={styles.center}>
          <ErrorState message={error ?? 'This conversation is no longer available.'} onRetry={() => router.back()} />
        </View>
      </SafeAreaView>
    );
  }

  return (
    <SafeAreaView style={styles.safe} edges={['top', 'bottom']}>
      <View style={styles.headerBar}>
        <IconButton icon="chevron-back" label="Back" onPress={() => router.back()} />
        <Pressable
          style={styles.headerPerson}
          onPress={() => router.push({ pathname: '/user/[id]', params: { id: String(other.id) } })}
          accessibilityRole="button"
          accessibilityLabel={`View ${other.name}'s profile`}
        >
          <Avatar uri={other.photo_url} name={other.name} size={42} online={other.recently_active} />
          <View style={styles.flex}>
            <Text style={styles.headerName} numberOfLines={1}>
              {other.name}
            </Text>
            <Text style={[styles.headerSub, typing && styles.headerTyping]}>
              {typing ? 'typing…' : other.recently_active ? 'Active recently' : 'Tap to view profile'}
            </Text>
          </View>
        </Pressable>
        <IconButton
          icon="shield-checkmark-outline"
          label="Safety options: report, block or unmatch"
          onPress={() => {
            setReportMessageId(undefined);
            setSafetyOpen(true);
          }}
        />
      </View>

      <KeyboardAvoidingView style={styles.flex} behavior={Platform.OS === 'ios' ? 'padding' : undefined} keyboardVerticalOffset={0}>
        <FlatList
          inverted
          data={messages}
          keyExtractor={(m) => m.client_id ?? String(m.id)}
          contentContainerStyle={styles.list}
          onEndReached={loadOlder}
          onEndReachedThreshold={0.3}
          keyboardDismissMode="interactive"
          keyboardShouldPersistTaps="handled"
          ListFooterComponent={
            loadingOlder ? (
              <ActivityIndicator color={theme.colors.accent} style={styles.older} />
            ) : !hasMore ? (
              <MatchIntro name={other.name} photo={other.photo_url} matchedAt={conversation.matched_at} />
            ) : undefined
          }
          ListHeaderComponent={
            <View>
              {typing ? <TypingBubble /> : null}
              {seen ? <Text style={styles.seen}>Seen</Text> : null}
            </View>
          }
          renderItem={({ item, index }) => {
            const older = messages[index + 1];
            const newer = messages[index - 1];
            const showDay = !older || new Date(older.created_at).toDateString() !== new Date(item.created_at).toDateString();
            // Same sender directly above: sit close. Same sender directly below: no tail yet.
            const groupedWithOlder = !showDay && !!older && older.is_mine === item.is_mine && !older.reaction;
            const groupedWithNewer = !!newer && newer.is_mine === item.is_mine;
            return (
              <View>
                {showDay ? <Text style={styles.day}>{dayLabel(item.created_at)}</Text> : null}
                <Bubble
                  item={item}
                  tight={groupedWithOlder}
                  joined={groupedWithNewer && !item.reaction}
                  onRetry={() => retry(item)}
                  onLongPress={() => onLongPress(item)}
                  onDoubleTap={() => react(item, '❤️')}
                />
              </View>
            );
          }}
        />

        {messages.length === 0 && canSend ? (
          <Animated.View entering={FadeIn} style={styles.icebreakers}>
            <Text style={styles.icebreakerTitle}>Need an opener?</Text>
            {icebreakers.map((text) => (
              <Pressable key={text} style={styles.icebreaker} onPress={() => setDraft(text)} accessibilityRole="button">
                <Text style={styles.icebreakerText} numberOfLines={2}>
                  {text}
                </Text>
                <Ionicons name="arrow-up-circle" size={22} color={theme.colors.muted} />
              </Pressable>
            ))}
          </Animated.View>
        ) : null}

        {warning ? (
          <View style={styles.warning}>
            <Banner tone="warning" icon="shield-half-outline" text={warning} action={{ label: 'OK', onPress: () => setWarning(null) }} />
          </View>
        ) : null}

        {canSend ? (
          <View style={styles.composer}>
            <TextInput
              value={draft}
              onChangeText={onChangeDraft}
              placeholder={`Message ${other.name}…`}
              placeholderTextColor={theme.colors.faint}
              style={styles.input}
              multiline
              maxLength={MAX_LENGTH}
              selectionColor={theme.colors.accent}
              keyboardAppearance="dark"
              accessibilityLabel="Message"
            />
            <Pressable
              onPress={send}
              disabled={!draft.trim()}
              accessibilityRole="button"
              accessibilityLabel="Send message"
              style={({ pressed }) => [styles.send, !draft.trim() && styles.sendDisabled, pressed && styles.sendPressed]}
            >
              <Ionicons name="arrow-up" size={24} color={theme.colors.ink} />
            </Pressable>
          </View>
        ) : (
          <View style={styles.closed}>
            <Ionicons name="lock-closed-outline" size={16} color={theme.colors.muted} />
            <Text style={styles.closedText}>You can no longer message {other.name}.</Text>
          </View>
        )}
      </KeyboardAvoidingView>

      <Modal visible={!!picker} transparent animationType="fade" onRequestClose={() => setPicker(null)} statusBarTranslucent>
        <Pressable style={styles.pickerBackdrop} onPress={() => setPicker(null)} accessibilityLabel="Close">
          {picker ? (
            <Animated.View entering={FadeInUp.duration(160)} style={styles.pickerCard}>
              <Text style={styles.pickerQuote} numberOfLines={3}>
                {picker.body}
              </Text>
              {canSend ? (
                <View style={styles.pickerRow}>
                  {REACTIONS.map((r) => (
                    <Pressable
                      key={r}
                      accessibilityRole="button"
                      accessibilityLabel={picker.reaction === r ? `Remove ${r} reaction` : `React with ${r}`}
                      onPress={() => {
                        react(picker, r);
                        setPicker(null);
                      }}
                      style={({ pressed }) => [styles.pickerEmoji, picker.reaction === r && styles.pickerEmojiActive, pressed && styles.sendPressed]}
                    >
                      <Text style={styles.pickerEmojiText}>{r}</Text>
                    </Pressable>
                  ))}
                </View>
              ) : null}
              <Pressable
                accessibilityRole="button"
                onPress={() => {
                  setReportMessageId(picker.id);
                  setPicker(null);
                  setSafetyOpen(true);
                }}
                style={({ pressed }) => [styles.pickerAction, pressed && { opacity: 0.7 }]}
              >
                <Ionicons name="flag-outline" size={18} color={theme.colors.danger} />
                <Text style={styles.pickerActionText}>Report message</Text>
              </Pressable>
            </Animated.View>
          ) : null}
        </Pressable>
      </Modal>

      <SafetySheet
        target={{ id: other.id, name: other.name }}
        visible={safetyOpen}
        matchId={conversation.match_id}
        messageId={reportMessageId}
        onClose={() => setSafetyOpen(false)}
        onDone={() => {
          setSafetyOpen(false);
          refreshUnread();
          router.back();
        }}
      />
    </SafeAreaView>
  );
}

function Bubble({
  item,
  tight,
  joined,
  onRetry,
  onLongPress,
  onDoubleTap,
}: {
  item: ChatItem;
  tight: boolean;
  /** Another bubble from the same person follows, so this one has no tail corner. */
  joined: boolean;
  onRetry: () => void;
  onLongPress: () => void;
  onDoubleTap: () => void;
}) {
  const mine = item.is_mine;
  const failed = item.status === 'failed';
  const lastTap = useRef(0);

  const onPress = () => {
    if (failed) return onRetry();
    if (mine) return;
    const now = Date.now();
    if (now - lastTap.current < 300) {
      lastTap.current = 0;
      onDoubleTap();
    } else {
      lastTap.current = now;
    }
  };

  const body = (
    <Text style={[styles.bubbleText, mine && !failed && styles.bubbleTextMine]} selectable>
      {item.body}
    </Text>
  );

  return (
    <Animated.View entering={item.id < 0 ? FadeInUp.duration(180) : undefined} style={[styles.bubbleRow, mine && styles.bubbleRowMine, tight && styles.tight]}>
      <Pressable
        onPress={onPress}
        onLongPress={onLongPress}
        delayLongPress={350}
        accessibilityLabel={`${mine ? 'You' : 'They'} said: ${item.body}${item.reaction ? `. Reacted ${item.reaction}` : ''}${failed ? '. Not sent, tap to retry' : ''}`}
        accessibilityHint={mine ? undefined : 'Double tap twice to heart it, long press to react or report'}
        style={[
          styles.bubble,
          mine ? styles.bubbleMine : styles.bubbleTheirs,
          joined && (mine ? styles.bubbleMineJoined : styles.bubbleTheirsJoined),
          failed && styles.bubbleFailed,
        ]}
      >
        {body}
        <View style={styles.meta}>
          <Text style={[styles.time, mine && !failed && styles.timeMine]}>{clockTime(item.created_at)}</Text>
          {item.status === 'sending' ? <Ionicons name="time-outline" size={12} color={theme.colors.ink} /> : null}
        </View>
      </Pressable>
      {item.reaction ? (
        <Animated.View entering={FadeIn.duration(150)} style={[styles.reaction, mine ? styles.reactionMine : styles.reactionTheirs]}>
          <Text style={styles.reactionText}>{item.reaction}</Text>
        </Animated.View>
      ) : null}
      {failed ? (
        <Text style={styles.failed} onPress={onRetry}>
          Not sent. Tap to retry.
        </Text>
      ) : null}
      {!mine && item.safety_notice ? (
        <Pressable
          onPress={onLongPress}
          accessibilityRole="button"
          accessibilityLabel={`Safety notice: ${item.safety_notice} Opens options to report this message.`}
          style={styles.notice}
        >
          <Ionicons name="shield-checkmark" size={15} color={theme.colors.gold} />
          <Text style={styles.noticeText}>
            {item.safety_notice} <Text style={styles.noticeLink}>Report</Text>
          </Text>
        </Pressable>
      ) : null}
    </Animated.View>
  );
}

function TypingBubble() {
  return (
    <Animated.View entering={FadeIn} style={[styles.bubbleRow]}>
      <View style={[styles.bubble, styles.bubbleTheirs, styles.typing]} accessibilityLabel="Typing">
        {[0, 1, 2].map((i) => (
          <View key={i} style={[styles.dot, { opacity: 0.4 + i * 0.25 }]} />
        ))}
      </View>
    </Animated.View>
  );
}

function MatchIntro({ name, photo, matchedAt }: { name: string; photo: string | null; matchedAt: string | null }) {
  return (
    <View style={styles.intro}>
      <Avatar uri={photo} name={name} size={92} ring />
      <Text style={styles.introTitle}>You matched with {name}</Text>
      {matchedAt ? <Text style={styles.introSub}>{new Date(matchedAt).toLocaleDateString(undefined, { day: 'numeric', month: 'long', year: 'numeric' })}</Text> : null}
      <Text style={styles.introTip}>Keep chats on Frinder until you trust someone. Never send money.</Text>
    </View>
  );
}

const styles = StyleSheet.create({
  safe: { flex: 1, backgroundColor: theme.colors.bg },
  flex: { flex: 1 },
  center: { flex: 1, justifyContent: 'center' },
  headerBar: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: theme.space(1),
    paddingHorizontal: theme.space(2),
    paddingVertical: theme.space(1),
  },
  headerPerson: { flex: 1, flexDirection: 'row', alignItems: 'center', gap: theme.space(1.25), marginLeft: theme.space(0.5) },
  headerName: { color: theme.colors.text, fontSize: 17, fontWeight: '700', letterSpacing: -0.2 },
  headerSub: { color: theme.colors.muted, fontSize: 13, marginTop: 1 },
  headerTyping: { color: theme.colors.accent, fontWeight: '600' },
  list: { paddingHorizontal: theme.space(2), paddingVertical: theme.space(1.5) },
  older: { marginVertical: theme.space(2) },
  day: {
    color: theme.colors.faint,
    fontSize: theme.font.xs,
    fontWeight: '600',
    textAlign: 'center',
    marginTop: theme.space(2.5),
    marginBottom: theme.space(1),
  },
  bubbleRow: { alignItems: 'flex-start', marginTop: theme.space(1.25) },
  bubbleRowMine: { alignItems: 'flex-end' },
  tight: { marginTop: 3 },
  // A run of messages reads as one shape: the tail corner only appears on the last bubble.
  bubble: {
    maxWidth: '80%',
    paddingHorizontal: theme.space(1.75),
    paddingTop: theme.space(1.1),
    paddingBottom: theme.space(0.9),
    borderRadius: 22,
    ...squircle,
  },
  bubbleMine: { borderBottomRightRadius: 6, backgroundColor: theme.colors.accent },
  bubbleTheirs: { borderBottomLeftRadius: 6, backgroundColor: theme.colors.cardAlt },
  bubbleMineJoined: { borderBottomRightRadius: 22 },
  bubbleTheirsJoined: { borderBottomLeftRadius: 22 },
  bubbleFailed: { backgroundColor: theme.colors.card, borderWidth: 1.5, borderColor: theme.colors.danger },
  bubbleText: { color: theme.colors.text, fontSize: theme.font.md, lineHeight: 22 },
  bubbleTextMine: { color: theme.colors.ink },
  meta: { flexDirection: 'row', alignItems: 'center', gap: 4, alignSelf: 'flex-end', marginTop: 2 },
  time: { color: theme.colors.faint, fontSize: 11, fontVariant: ['tabular-nums'] },
  timeMine: { color: theme.colors.ink, opacity: 0.6 },
  failed: { color: theme.colors.danger, fontSize: theme.font.xs, fontWeight: '600', marginTop: 4 },
  notice: {
    flexDirection: 'row',
    alignItems: 'flex-start',
    gap: 8,
    maxWidth: '82%',
    marginTop: 6,
    paddingHorizontal: 14,
    paddingVertical: 12,
    borderRadius: theme.radius.md,
    backgroundColor: theme.colors.goldSoft,
    ...squircle,
  },
  noticeText: { flex: 1, color: theme.colors.text, fontSize: theme.font.sm, lineHeight: 20 },
  noticeLink: { color: theme.colors.gold, fontWeight: '700' },
  seen: { color: theme.colors.faint, fontSize: theme.font.xs, fontWeight: '600', textAlign: 'right', marginTop: 5, marginRight: 6 },
  typing: { flexDirection: 'row', gap: 5, paddingVertical: theme.space(1.75) },
  dot: { width: 8, height: 8, borderRadius: 4, backgroundColor: theme.colors.muted },
  intro: { alignItems: 'center', gap: theme.space(0.75), paddingVertical: theme.space(4) },
  introTitle: { color: theme.colors.text, ...display.heading, textAlign: 'center', marginTop: theme.space(1.5) },
  introSub: { color: theme.colors.muted, fontSize: theme.font.sm },
  introTip: { color: theme.colors.faint, fontSize: 13, lineHeight: 18, textAlign: 'center', maxWidth: 270, marginTop: theme.space(1) },
  icebreakers: { paddingHorizontal: theme.space(2), gap: theme.space(1), paddingBottom: theme.space(1) },
  icebreakerTitle: { color: theme.colors.muted, fontSize: theme.font.sm, fontWeight: '600', paddingHorizontal: 4 },
  icebreaker: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: theme.space(1),
    minHeight: 50,
    paddingVertical: theme.space(1.25),
    paddingLeft: theme.space(2),
    paddingRight: theme.space(1.5),
    borderRadius: 25,
    backgroundColor: theme.colors.card,
    ...squircle,
  },
  icebreakerText: { flex: 1, color: theme.colors.text, fontSize: 15, lineHeight: 20 },
  warning: { paddingHorizontal: theme.space(2), paddingBottom: theme.space(1) },
  composer: {
    flexDirection: 'row',
    alignItems: 'flex-end',
    gap: theme.space(1),
    paddingHorizontal: theme.space(1.5),
    paddingTop: theme.space(1),
    paddingBottom: theme.space(1),
  },
  input: {
    flex: 1,
    minHeight: 48,
    // ~5 lines, then it scrolls
    maxHeight: 128,
    color: theme.colors.text,
    fontSize: theme.font.md,
    backgroundColor: theme.colors.card,
    borderRadius: 24,
    paddingHorizontal: theme.space(2.25),
    paddingTop: 13,
    paddingBottom: 13,
    ...squircle,
  },
  send: {
    width: 48,
    height: 48,
    borderRadius: 24,
    alignItems: 'center',
    justifyContent: 'center',
    backgroundColor: theme.colors.accent,
  },
  sendDisabled: { backgroundColor: theme.colors.cardAlt, opacity: 0.6 },
  sendPressed: { transform: [{ scale: 0.92 }] },
  closed: {
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'center',
    gap: theme.space(1),
    margin: theme.space(2),
    padding: theme.space(2),
    borderRadius: theme.radius.md,
    backgroundColor: theme.colors.card,
  },
  closedText: { color: theme.colors.muted, fontSize: 15 },
  reaction: {
    marginTop: -10,
    minWidth: 30,
    height: 28,
    paddingHorizontal: 6,
    borderRadius: 14,
    alignItems: 'center',
    justifyContent: 'center',
    backgroundColor: theme.colors.elevated,
    borderWidth: 2.5,
    borderColor: theme.colors.bg,
  },
  reactionMine: { marginRight: 10 },
  reactionTheirs: { marginLeft: 10 },
  reactionText: { fontSize: 13 },
  pickerBackdrop: { flex: 1, backgroundColor: theme.colors.overlay, justifyContent: 'center', padding: theme.space(3) },
  pickerCard: {
    backgroundColor: theme.colors.card,
    borderRadius: theme.radius.xl,
    padding: theme.space(2.5),
    gap: theme.space(2),
    ...squircle,
  },
  pickerQuote: { color: theme.colors.muted, fontSize: theme.font.md, lineHeight: 23 },
  pickerRow: { flexDirection: 'row', justifyContent: 'space-between' },
  pickerEmoji: { width: 48, height: 48, borderRadius: 24, alignItems: 'center', justifyContent: 'center', backgroundColor: theme.colors.cardAlt },
  pickerEmojiActive: { backgroundColor: theme.colors.white },
  pickerEmojiText: { fontSize: 24 },
  pickerAction: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: theme.space(1),
    paddingTop: theme.space(2),
    borderTopWidth: StyleSheet.hairlineWidth,
    borderTopColor: theme.colors.border,
  },
  pickerActionText: { color: theme.colors.danger, fontSize: theme.font.md, fontWeight: '600' },
});
