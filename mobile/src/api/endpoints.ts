import { Platform } from 'react-native';
import { api } from './client';
import type {
  AppNotification,
  BlockedUser,
  Conversation,
  DeckPage,
  LikesPage,
  LegalDoc,
  Match,
  Message,
  MessagesPage,
  ProfilePayload,
  Reaction,
  RealtimeTokenResponse,
  Quota,
  ReportReason,
  RewindResponse,
  Session,
  SwipeResponse,
  SwipeType,
  User,
} from './types';

type Wrapped<T> = { data: T };

/** Thin, typed wrappers so screens never build URLs by hand. */
export const endpoints = {
  // profile
  profile: () => api<Wrapped<User>>('/profile').then((r) => r.data),
  updateProfile: (payload: ProfilePayload) =>
    api<Wrapped<User>>('/profile', { method: 'PUT', body: payload }).then((r) => r.data),
  updateLocation: (latitude: number, longitude: number, city?: string | null) =>
    api<Wrapped<User>>('/profile/location', { method: 'POST', body: { latitude, longitude, city } }).then((r) => r.data),
  uploadPhoto: (uri: string) => {
    const form = new FormData();
    // React Native's FormData accepts {uri, name, type} file descriptors.
    form.append('image', { uri, name: 'photo.jpg', type: 'image/jpeg' } as unknown as Blob);
    return api<Wrapped<User>>('/profile/photos', { method: 'POST', form }).then((r) => r.data);
  },
  deletePhoto: (id: number) =>
    api<Wrapped<User>>(`/profile/photos/${id}`, { method: 'DELETE' }).then((r) => r.data),
  reorderPhotos: (ids: number[]) =>
    api<Wrapped<User>>('/profile/photos/reorder', { method: 'POST', body: { ids } }).then((r) => r.data),

  // discovery
  deck: (cursor?: string | null) =>
    api<DeckPage>(`/discover?limit=20${cursor ? `&cursor=${encodeURIComponent(cursor)}` : ''}`),
  user: (id: number) => api<Wrapped<User>>(`/users/${id}`).then((r) => r.data),
  swipe: (userId: number, type: SwipeType) =>
    api<SwipeResponse>('/swipes', { method: 'POST', body: { user_id: userId, type } }),
  quota: () => api<Quota>('/swipes/quota'),
  rewind: () => api<RewindResponse>('/swipes/rewind', { method: 'POST' }),
  /** People who liked you and you haven't answered yet. */
  likes: () => api<LikesPage>('/likes'),

  // matches & chat
  matches: () => api<Wrapped<Match[]>>('/matches').then((r) => r.data),
  unmatch: (matchId: number) => api<null>(`/matches/${matchId}`, { method: 'DELETE' }),
  conversations: () => api<Wrapped<Conversation[]>>('/conversations').then((r) => r.data),
  conversation: (id: number) => api<Wrapped<Conversation>>(`/conversations/${id}`).then((r) => r.data),
  unread: () => api<{ unread: number; likes?: number }>('/conversations/unread'),
  messages: (id: number, params: { before?: number; after?: number } = {}) => {
    const query = new URLSearchParams();
    if (params.before) query.set('before', String(params.before));
    if (params.after) query.set('after', String(params.after));
    const qs = query.toString();
    return api<MessagesPage>(`/conversations/${id}/messages${qs ? `?${qs}` : ''}`);
  },
  sendMessage: (id: number, body: string, clientId: string) =>
    api<{ data: Message; warning: string | null }>(`/conversations/${id}/messages`, {
      method: 'POST',
      body: { body, client_id: clientId },
    }),
  markRead: (id: number) => api<{ marked: number }>(`/conversations/${id}/read`, { method: 'POST' }),
  react: (conversationId: number, messageId: number, reaction: Reaction | null) =>
    api<{ data: Message }>(`/conversations/${conversationId}/messages/${messageId}/reaction`, {
      method: 'POST',
      body: { reaction },
    }).then((r) => r.data),
  typing: (id: number) => api<{ ok: boolean }>(`/conversations/${id}/typing`, { method: 'POST' }),

  // realtime (Ably) — 503 `realtime_disabled` when the server has no Ably key
  realtimeToken: () => api<RealtimeTokenResponse>('/realtime/token', { method: 'POST' }),

  // safety
  report: (payload: { user_id: number; reason: ReportReason; details?: string; message_id?: number; photo_id?: number }) =>
    api<{ message: string }>('/reports', { method: 'POST', body: payload }),
  block: (userId: number) => api<{ message: string }>('/blocks', { method: 'POST', body: { user_id: userId } }),
  unblock: (userId: number) => api<null>(`/blocks/${userId}`, { method: 'DELETE' }),
  blocks: () => api<Wrapped<BlockedUser[]>>('/blocks').then((r) => r.data),

  // notifications
  notifications: () =>
    api<{ data: AppNotification[]; meta: { unread: number; has_more: boolean } }>('/notifications'),
  readAllNotifications: () => api<{ unread: number }>('/notifications/read-all', { method: 'POST' }),
  registerDevice: (token: string) =>
    api<{ id: number }>('/devices', { method: 'POST', body: { token, platform: Platform.OS } }),
  unregisterDevice: (token: string) => api<null>('/devices', { method: 'DELETE', body: { token } }),

  // security
  changePassword: (currentPassword: string, password: string) =>
    api<{ message: string; signed_out: number; password_changed_at: string }>('/auth/password', {
      method: 'PUT',
      body: { current_password: currentPassword, password, password_confirmation: password },
    }),
  sessions: () => api<Wrapped<Session[]>>('/auth/sessions').then((r) => r.data),
  revokeSession: (id: number) => api<null>(`/auth/sessions/${id}`, { method: 'DELETE' }),
  revokeOtherSessions: () => api<{ signed_out: number }>('/auth/sessions/revoke-others', { method: 'POST' }),

  // account
  exportData: () => api<Record<string, unknown>>('/account/export'),
  deleteAccount: (password: string) => api<null>('/account', { method: 'DELETE', body: { password } }),
  legal: (doc: string) => api<LegalDoc>(`/legal/${doc}`),
};
