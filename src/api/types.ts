export type Gender = 'male' | 'female' | 'non_binary' | 'other';
export type Preference = 'male' | 'female' | 'everyone';
export type AccountStatus = 'active' | 'suspended' | 'banned';
export type SwipeType = 'like' | 'pass' | 'super_like';
export type RelationshipGoal = 'long_term' | 'long_term_open' | 'short_term_open' | 'short_term' | 'friends' | 'figuring_out';
export const REACTIONS = ['❤️', '😂', '😮', '😢', '👍', '🔥'] as const;
export type Reaction = (typeof REACTIONS)[number];

export type Prompt = { question: string; answer: string };

export type PhotoItem = {
  id: number;
  url: string;
  medium_url: string;
  thumb_url: string;
  width: number | null;
  height: number | null;
  placeholder_color: string | null;
  position: number;
  /** owner only */
  status?: 'pending' | 'approved' | 'rejected';
  rejection_reason?: string;
};

export type NotificationPrefs = {
  matches: boolean;
  messages: boolean;
  quiet_hours_start: number | null;
  quiet_hours_end: number | null;
  /** Off: pushes say "New message" without the name or the text. */
  previews: boolean;
};

/** Optional deck filters. Empty / null / false / 0 means the filter is off. */
export type DiscoveryFilters = {
  goals: RelationshipGoal[];
  height_min: number | null;
  height_max: number | null;
  /** Anyone with at least one of these. */
  interests: string[];
  /** Seen in the last 7 days. */
  active_recently: boolean;
  has_bio: boolean;
  /** 0-3 */
  min_photos: number;
};

export type PrivacySettings = {
  hide_distance: boolean;
  hide_age: boolean;
  hide_activity: boolean;
  /** Reciprocal: off means you don't see other people's "Seen" either. */
  read_receipts: boolean;
  /** Only people you've liked can see your profile. */
  incognito: boolean;
};

/** One device signed in to the account. */
export type Session = {
  id: number;
  device: string;
  current: boolean;
  last_used_at: string | null;
  created_at: string | null;
  expires_at: string | null;
};

export type Preferences = {
  max_distance_km: number;
  age_min: number;
  age_max: number;
  filters?: DiscoveryFilters;
  notifications: NotificationPrefs;
  timezone: string | null;
  locale: string;
};

/** Why someone might be a good match for you. On discovery cards and other people's profiles. */
export type MatchInsight = {
  /** 0-100 estimate that you'd both like each other. Not shown to people; used for the tier. */
  score: number;
  tier: 'great' | 'good' | null;
  /** They already liked you: liking them back is an instant match. */
  likes_you: boolean;
  /** Up to three plain-language reasons, strongest first. */
  reasons: string[];
};

export type User = {
  id: number;
  name: string;
  age: number | null;
  gender: Gender | null;
  interested_in: Preference | null;
  bio: string | null;
  city: string | null;
  job_title: string | null;
  photo_url: string | null;
  photos?: string[];
  photo_items?: PhotoItem[];
  interests: string[];
  prompts: Prompt[];
  relationship_goal?: RelationshipGoal | null;
  height_cm?: number | null;
  distance_km?: number | null;
  super_liked_you?: boolean;
  /** Only on the Likes list. */
  liked_at?: string;
  match?: MatchInsight;
  recently_active: boolean;
  created_at?: string;

  // Only present on your own profile
  email?: string;
  email_verified?: boolean;
  birthdate?: string | null;
  account_status?: AccountStatus;
  status_reason?: string | null;
  is_admin?: boolean;
  profile_completeness?: number;
  has_location?: boolean;
  /** Hidden from discovery while true. */
  paused?: boolean;
  privacy?: PrivacySettings;
  password_changed_at?: string | null;
  preferences?: Preferences;
};

export type Message = {
  id: number;
  conversation_id: number;
  sender_id: number;
  is_mine: boolean;
  body: string;
  client_id?: string | null;
  /** The other person's reaction to this message. */
  reaction?: Reaction | null;
  /** Set on risky messages (money, moving to another app). Only shown under the other person's messages. */
  safety_notice?: string | null;
  read_at: string | null;
  created_at: string;
};

export type Match = {
  id: number;
  user: User;
  matched_at: string;
  conversation_id: number | null;
  last_message: Message | null;
  unread_count: number;
};

export type Conversation = {
  id: number;
  match_id: number;
  user: User;
  last_message: Message | null;
  last_message_at: string | null;
  unread_count: number;
  matched_at: string | null;
};

export type MessagesPage = {
  data: Message[];
  meta: { has_more: boolean; typing: boolean; last_read_id: number | null; can_send: boolean };
};

export type Quota = {
  super_likes_remaining: number;
  rewinds_remaining: number;
  resets_at: string;
};

export type AuthResponse = {
  token: string;
  expires_at: string;
  must_verify_email: boolean;
  user: User;
};

export type SwipeResponse = {
  matched: boolean;
  match: Match | null;
  quota: Quota;
};

export type RewindResponse = {
  user: User | null;
  type: SwipeType;
  quota: Quota;
};

export type LikesPage = { data: User[]; meta: { count: number } };

export type DeckPage = {
  data: User[];
  next_cursor: string | null;
};

export type AppNotification = {
  id: string;
  kind: 'match' | 'message' | 'general';
  title: string;
  body: string;
  data: { conversation_id?: number; match_id?: number; user_id?: number; photo_url?: string | null };
  read_at: string | null;
  created_at: string;
};

export type BlockedUser = { user_id: number; name: string; blocked_at: string };

export type LegalDoc = { slug: string; title: string; version: string; body: string };

export const REPORT_REASONS = [
  { value: 'fake_profile', label: 'Fake profile or catfish', icon: 'person-remove-outline' },
  { value: 'harassment', label: 'Harassment or hate', icon: 'hand-left-outline' },
  { value: 'nudity', label: 'Nudity or sexual content', icon: 'eye-off-outline' },
  { value: 'scam', label: 'Scam or asking for money', icon: 'cash-outline' },
  { value: 'spam', label: 'Spam or selling something', icon: 'megaphone-outline' },
  { value: 'underage', label: 'Might be under 18', icon: 'alert-circle-outline' },
  { value: 'other', label: 'Something else', icon: 'ellipsis-horizontal-circle-outline' },
] as const;

export type ReportReason = (typeof REPORT_REASONS)[number]['value'];

export type RegisterPayload = {
  name: string;
  email: string;
  password: string;
  password_confirmation: string;
  birthdate: string; // YYYY-MM-DD
  gender: Gender;
  interested_in: Preference;
  accept_terms: boolean;
  confirm_age: boolean;
  timezone?: string;
  device_name?: string;
};

export type ProfilePayload = Partial<{
  name: string;
  bio: string | null;
  city: string | null;
  job_title: string | null;
  birthdate: string;
  gender: Gender;
  interested_in: Preference;
  timezone: string | null;
  max_distance_km: number;
  age_min: number;
  age_max: number;
  interests: string[];
  prompts: Prompt[];
  relationship_goal: RelationshipGoal | null;
  height_cm: number | null;
  paused: boolean;
  notifications: Partial<NotificationPrefs>;
  filters: Partial<DiscoveryFilters>;
  privacy: Partial<PrivacySettings>;
}>;

/** Signed Ably token request from POST /realtime/token (subscribe-only, own channel). */
export type RealtimeTokenResponse = {
  token_request: {
    keyName: string;
    clientId?: string;
    ttl?: number;
    capability: string;
    timestamp: number;
    nonce: string;
    mac: string;
  };
  channel: string;
};

/** Events the API publishes on the signed-in person's channel. */
export type RealtimeEvent =
  | { name: 'message.sent'; data: Omit<Message, 'is_mine'> }
  | { name: 'user.typing'; data: { conversation_id: number; user_id: number } }
  | { name: 'messages.read'; data: { conversation_id: number; reader_id: number; last_read_id: number } }
  | { name: 'match.created'; data: { match_id: number; conversation_id: number | null } }
  | { name: 'match.removed'; data: { match_id: number; conversation_id: number | null } }
  | { name: 'like.received'; data: { user_id: number; super: boolean } }
  | { name: 'message.reacted'; data: { conversation_id: number; message_id: number; reaction: Reaction | null; user_id: number } }
  /** Not from the server: the channel (re)attached without continuity, so screens should catch up. */
  | { name: 'resync'; data: null };
