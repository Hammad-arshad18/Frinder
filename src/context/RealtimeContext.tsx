import * as Ably from 'ably';
import React, { createContext, useCallback, useContext, useEffect, useMemo, useRef, useState } from 'react';
import { AppState } from 'react-native';
import { endpoints } from '../api/endpoints';
import type { RealtimeEvent, RealtimeTokenResponse } from '../api/types';
import { errorMessage } from '../utils/errors';
import { useAuth } from './AuthContext';

/**
 * Live updates over Ably.
 *
 * One connection per signed-in person, subscribed to their own channel (`private:user.{id}`).
 * The API publishes new messages, typing, read receipts and match changes there.
 * Tokens come from POST /realtime/token: subscribe-only, own channel only, renewed automatically.
 *
 * The socket is closed while the app is in the background (push notifications cover that)
 * and reopened on return. When the server has no Ably key, or the socket is down,
 * `live` is false and screens fall back to polling.
 */

type Listener = (event: RealtimeEvent) => void;

type RealtimeContextValue = {
  /** True while subscribed to the live channel. Screens poll only when this is false. */
  live: boolean;
  /** Listen to every event on this person's channel. Returns the unsubscribe function. */
  subscribe: (listener: Listener) => () => void;
};

const RealtimeContext = createContext<RealtimeContextValue | null>(null);

const EVENTS = new Set<RealtimeEvent['name']>([
  'message.sent',
  'user.typing',
  'messages.read',
  'match.created',
  'match.removed',
  'like.received',
  'message.reacted',
]);

export function RealtimeProvider({ children }: { children: React.ReactNode }) {
  const { status, user } = useAuth();
  const userId = status === 'ready' ? (user?.id ?? null) : null;
  const [live, setLive] = useState(false);
  const listeners = useRef(new Set<Listener>());

  const emit = useCallback((event: RealtimeEvent) => {
    listeners.current.forEach((listener) => {
      try {
        listener(event);
      } catch {
        // One broken screen shouldn't stop the others hearing about it.
      }
    });
  }, []);

  useEffect(() => {
    if (!userId) return;

    let client: Ably.Realtime | null = null;
    let starting = false;
    let disposed = false;

    const stop = () => {
      client?.close();
      client = null;
      setLive(false);
    };

    const start = async () => {
      if (client || starting || disposed) return;
      starting = true;
      let first: RealtimeTokenResponse | null;
      try {
        first = await endpoints.realtimeToken();
      } catch {
        // Ably not configured on the server, or offline: stay on polling, try again on next foreground.
        first = null;
      } finally {
        starting = false;
      }
      if (!first || disposed || client || AppState.currentState !== 'active') return;

      let prefetched: RealtimeTokenResponse | null = first;
      const realtime = new Ably.Realtime({
        authCallback: (_params, callback) => {
          const ready = prefetched;
          prefetched = null;
          (ready ? Promise.resolve(ready) : endpoints.realtimeToken())
            .then((response) => callback(null, response.token_request))
            .catch((error) => callback(errorMessage(error), null));
        },
        // We only ever subscribe; the API does all publishing.
        echoMessages: false,
        closeOnUnload: false,
      });
      client = realtime;

      const channel = realtime.channels.get(first.channel);

      channel.on((change) => {
        if (client !== realtime) return;
        setLive(change.current === 'attached');
        // First attach, or a re-attach that lost continuity: anything published meanwhile was missed.
        if (change.current === 'attached' && !change.resumed) emit({ name: 'resync', data: null });
      });

      channel
        .subscribe((message) => {
          if (client !== realtime || !message.name || !EVENTS.has(message.name as RealtimeEvent['name'])) return;
          emit({ name: message.name, data: message.data } as RealtimeEvent);
        })
        .catch(() => {
          // Attach failed (e.g. token refused). Ably retries; polling covers the gap.
        });
    };

    start();

    const appState = AppState.addEventListener('change', (next) => {
      if (next === 'active') start();
      else if (next === 'background') stop();
    });

    return () => {
      disposed = true;
      appState.remove();
      stop();
    };
  }, [userId, emit]);

  const subscribe = useCallback((listener: Listener) => {
    listeners.current.add(listener);
    return () => {
      listeners.current.delete(listener);
    };
  }, []);

  const value = useMemo(() => ({ live: live && !!userId, subscribe }), [live, userId, subscribe]);

  return <RealtimeContext.Provider value={value}>{children}</RealtimeContext.Provider>;
}

export function useRealtime(): RealtimeContextValue {
  const context = useContext(RealtimeContext);
  if (!context) throw new Error('useRealtime must be used inside <RealtimeProvider>');
  return context;
}
