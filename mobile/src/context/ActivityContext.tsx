import Constants from 'expo-constants';
import * as Device from 'expo-device';
import * as Notifications from 'expo-notifications';
import { AndroidImportance } from 'expo-notifications';
import { router } from 'expo-router';
import React, { createContext, useCallback, useContext, useEffect, useMemo, useRef, useState } from 'react';
import { AppState, Platform } from 'react-native';
import { endpoints } from '../api/endpoints';
import { useAuth } from './AuthContext';
import { useRealtime } from './RealtimeContext';

/**
 * App-wide activity: unread chat badge, push registration and notification taps.
 * Push permission is asked only after the first match (never on launch).
 * The badge updates live over Ably; polling is a slow safety net (faster when the socket is down).
 */

const POLL_MS = 20_000;
const LIVE_POLL_MS = 120_000;

Notifications.setNotificationHandler({
  handleNotification: async () => ({
    shouldShowBanner: true,
    shouldShowList: true,
    shouldPlaySound: true,
    shouldSetBadge: true,
  }),
});

type ActivityContextValue = {
  unreadMessages: number;
  /** People who liked you and are waiting for an answer. */
  likesCount: number;
  refreshUnread: () => Promise<void>;
  /** Ask for notification permission (after the first match) and register the device. */
  enablePush: () => Promise<boolean>;
  pushStatus: Notifications.PermissionStatus | null;
};

const ActivityContext = createContext<ActivityContextValue | null>(null);

async function ensureAndroidChannels() {
  if (Platform.OS !== 'android') return;
  await Notifications.setNotificationChannelAsync('default', {
    name: 'General',
    importance: AndroidImportance.DEFAULT,
  });
  await Notifications.setNotificationChannelAsync('matches', {
    name: 'New matches',
    importance: AndroidImportance.HIGH,
  });
  await Notifications.setNotificationChannelAsync('messages', {
    name: 'Messages',
    importance: AndroidImportance.HIGH,
  });
}

async function fetchPushToken(): Promise<string | null> {
  if (!Device.isDevice || Platform.OS === 'web') return null;
  const projectId =
    (Constants.expoConfig?.extra as { eas?: { projectId?: string } } | undefined)?.eas?.projectId ??
    Constants.easConfig?.projectId;
  try {
    const { data } = await Notifications.getExpoPushTokenAsync(projectId ? { projectId } : undefined);
    return data;
  } catch {
    // Expo Go on Android and projects without an EAS project id can't get push tokens.
    return null;
  }
}

function openFromNotification(data: Record<string, unknown> | undefined) {
  const conversationId = data?.conversation_id;
  if (typeof conversationId === 'number' || typeof conversationId === 'string') {
    router.push({ pathname: '/chat/[id]', params: { id: String(conversationId) } });
  }
}

export function ActivityProvider({ children }: { children: React.ReactNode }) {
  const { status, user, registerSignOutTask } = useAuth();
  const { live, subscribe } = useRealtime();
  const [unreadMessages, setUnread] = useState(0);
  const [likesCount, setLikes] = useState(0);
  const [pushStatus, setPushStatus] = useState<Notifications.PermissionStatus | null>(null);
  const pushToken = useRef<string | null>(null);
  const ready = status === 'ready';

  const refreshUnread = useCallback((): Promise<void> => {
    if (!ready) return Promise.resolve();
    return endpoints
      .unread()
      .then(({ unread, likes }) => {
        setUnread(unread);
        setLikes(likes ?? 0);
        Notifications.setBadgeCountAsync(unread).catch(() => {});
      })
      .catch(() => {
        // Badge is best-effort.
      });
  }, [ready]);

  const register = useCallback(async () => {
    const token = await fetchPushToken();
    if (!token) return;
    pushToken.current = token;
    await endpoints.registerDevice(token).catch(() => {});
  }, []);

  const enablePush = useCallback(async () => {
    if (Platform.OS === 'web') return false;
    await ensureAndroidChannels();
    const current = await Notifications.getPermissionsAsync();
    let granted = current.granted;
    if (!granted && current.canAskAgain) {
      const asked = await Notifications.requestPermissionsAsync();
      granted = asked.granted;
      setPushStatus(asked.status);
    } else {
      setPushStatus(current.status);
    }
    if (granted) await register();
    return granted;
  }, [register]);

  // Register silently if permission was granted before; never prompt here.
  useEffect(() => {
    if (!ready || Platform.OS === 'web') return;
    Notifications.getPermissionsAsync()
      .then(async (perm) => {
        setPushStatus(perm.status);
        if (perm.granted) {
          await ensureAndroidChannels();
          await register();
        }
      })
      .catch(() => {});
  }, [ready, register]);

  // Remove the device token on sign-out so the next person on this phone doesn't get pushes.
  useEffect(() => {
    registerSignOutTask(async () => {
      if (pushToken.current) {
        await endpoints.unregisterDevice(pushToken.current);
        pushToken.current = null;
      }
      setUnread(0);
      setLikes(0);
      Notifications.setBadgeCountAsync(0).catch(() => {});
    });
  }, [registerSignOutTask]);

  // Live badges: someone else's message, a new like, a match or unmatch, or a resync after a gap.
  const myId = user?.id;
  useEffect(() => {
    if (!ready) return;
    return subscribe((event) => {
      if (
        (event.name === 'message.sent' && event.data.sender_id !== myId) ||
        event.name === 'match.removed' ||
        event.name === 'match.created' ||
        event.name === 'like.received' ||
        event.name === 'resync'
      ) {
        refreshUnread();
      }
    });
  }, [ready, myId, subscribe, refreshUnread]);

  // Poll the unread badge while the app is in the foreground.
  useEffect(() => {
    if (!ready) return;
    refreshUnread();
    const interval = setInterval(() => {
      if (AppState.currentState === 'active') refreshUnread();
    }, live ? LIVE_POLL_MS : POLL_MS);
    const sub = AppState.addEventListener('change', (state) => {
      if (state === 'active') refreshUnread();
    });
    return () => {
      clearInterval(interval);
      sub.remove();
    };
  }, [ready, live, refreshUnread]);

  // Notification taps: warm start via listener, cold start via the last response.
  useEffect(() => {
    if (!ready || Platform.OS === 'web') return;

    const last = Notifications.getLastNotificationResponse();
    if (last) {
      openFromNotification(last.notification.request.content.data);
      Notifications.clearLastNotificationResponse();
    }

    const tapSub = Notifications.addNotificationResponseReceivedListener((response) => {
      openFromNotification(response.notification.request.content.data);
    });
    const receiveSub = Notifications.addNotificationReceivedListener(() => {
      refreshUnread();
    });

    return () => {
      tapSub.remove();
      receiveSub.remove();
    };
  }, [ready, refreshUnread]);

  const value = useMemo(
    () => ({ unreadMessages, likesCount, refreshUnread, enablePush, pushStatus }),
    [unreadMessages, likesCount, refreshUnread, enablePush, pushStatus],
  );

  return <ActivityContext.Provider value={value}>{children}</ActivityContext.Provider>;
}

export function useActivity(): ActivityContextValue {
  const context = useContext(ActivityContext);
  if (!context) throw new Error('useActivity must be used inside <ActivityProvider>');
  return context;
}
