# Frinder API reference

Base URL: `http://127.0.0.1:8001/api` (local). Every request sends `Accept: application/json`.
Authenticated routes need `Authorization: Bearer <token>`.

## Conventions

| Topic | Rule |
| --- | --- |
| Dates | ISO-8601, UTC |
| Validation errors | `422 {message, errors: {field: [..]}}` |
| Machine-readable 403s | `{message, code}` — `code` is `email_unverified`, `account_suspended` or `account_banned` |
| Rate limits | `429 {message}` |
| Location | Never returned for other people. They only get `distance_km` (rounded, min 1). |
| Photos | Uploaded photos are served via signed URLs that stay stable for a day |
| Contract | Keys are never removed or repurposed. New keys are additive. |
| Headers | Every API response is `Cache-Control: no-store, private`, `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`, `Referrer-Policy: no-referrer` (plus HSTS over HTTPS) |

Middleware tiers: **auth** → **active** (suspended/banned stop here) → **verified** (email code entered).

## Auth & account

| Method | Path | Auth | Notes |
| --- | --- | --- | --- |
| POST | `/auth/register` | – | `name, email, password, password_confirmation, birthdate (YYYY-MM-DD, 18+), gender, interested_in, accept_terms, confirm_age, timezone?`. Returns `{token, expires_at, must_verify_email, user}`. Emails a 6-digit code. |
| POST | `/auth/login` | – | `{email, password, device_name?}` → same shape as register. 5/min per email+IP. `device_name` (≤60) labels the session; a sign-in on a device name the account hasn't used emails the owner. `register` takes `device_name` too. |
| GET | `/auth/me` | auth | `{user}` (works when suspended, so the app can show the suspended screen) |
| POST | `/auth/logout` | auth | Revokes the current token |
| POST | `/auth/email/verify` | auth | `{code}` → `{user}` |
| POST | `/auth/email/resend` | auth | 3 per 10 min |
| POST | `/auth/password/forgot` | – | `{email}` — always the same generic answer. Emails a `frinder://reset-password?token=…&email=…` link. |
| POST | `/auth/password/reset` | – | `{email, token, password, password_confirmation}` — signs out every device |
| PUT | `/auth/password` | auth | `{current_password, password, password_confirmation}` → `{message, signed_out, password_changed_at}`. Keeps this device signed in, signs out every other one, emails the owner. 5 per 10 min. |
| GET | `/auth/sessions` | auth | `{data: [{id, device, current, last_used_at, created_at, expires_at}]}` — devices signed in, this one first |
| DELETE | `/auth/sessions/{id}` | auth | Sign one device out → 204 (404 for a session that isn't yours) |
| POST | `/auth/sessions/revoke-others` | auth | Sign out everywhere except this device → `{signed_out}` |
| DELETE | `/account` | auth | `{password}` → 204. Hidden immediately, purged after 30 days. 5 per 10 min. |
| GET | `/account/export` | auth | Full JSON export (GDPR/CCPA). 5/hour. |

Tokens expire after 30 days. The app treats any `401` as "session expired".

## Profile & photos

| Method | Path | Notes |
| --- | --- | --- |
| GET | `/profile` | Own profile (`data`) including `preferences`, `profile_completeness`, `photo_items[].status` |
| PUT | `/profile` | Partial update: `name, bio, city, job_title, birthdate, gender, interested_in, timezone, locale, max_distance_km (1-500), age_min, age_max (18-99), interests[] (≤10), prompts[{question, answer}] (≤3), notifications{matches, messages, quiet_hours_start, quiet_hours_end}, relationship_goal (nullable), height_cm (nullable, 120-230), paused (bool), filters{…}, privacy{…}` (see below). `notifications.previews` (bool): off makes pushes say "You have a new message." with no name or text. |
| POST | `/profile/location` | `{latitude, longitude, city?}` — stored rounded to 3 decimals (~100 m) |
| POST | `/profile/photos` | multipart `image` (jpeg/png/webp ≤ 10 MB). Re-encoded server-side (EXIF/GPS stripped), 3 sizes. Max 6. Starts `pending` until moderation approves. 20/day. |
| POST | `/profile/photos/reorder` | `{ids: [..all photo ids..]}` — first becomes primary |
| DELETE | `/profile/photos/{id}` | Owner only |

### Deck filters and privacy

Both are partial updates on `PUT /profile` and come back on the owner's profile only
(`preferences.filters`, `privacy`). Nobody else ever sees them.

| `filters` key | Meaning (off value) |
| --- | --- |
| `goals[]` | Only these `relationship_goal`s (`[]`) |
| `height_min`, `height_max` | Height range in cm, 120-230; a reversed range is swapped (`null`) |
| `interests[]` | At least one of these, max 5 (`[]`) |
| `active_recently` | Seen in the last 7 days (`false`) |
| `has_bio` | Wrote a bio (`false`) |
| `min_photos` | At least this many approved photos, 0-3 (`0`) |

Filters narrow `/discover` only. `/likes` ignores them. Someone who left a field blank doesn't pass a filter on it.

| `privacy` key | Effect on what other people get |
| --- | --- |
| `incognito` | Only in the deck of, and only readable by, people this user has liked (or matched) |
| `hide_distance` | `distance_km: null` |
| `hide_age` | `age: null` (age still drives who they are shown to) |
| `hide_activity` | `recently_active: false`, and no reply-speed match reasons |
| `read_receipts` | Default `true`. Reciprocal: if either person has it off, `read_at` on your own messages and `meta.last_read_id` are `null` and `messages.read` isn't sent. Messages are still marked read for the unread badge. |

### User object

```json
{
  "id": 12, "name": "Sara", "age": 26, "gender": "female", "interested_in": "male",
  "bio": "…", "city": "Lahore", "job_title": "Architect",
  "relationship_goal": "long_term", "height_cm": 168,
  "photo_url": "https://…", "photos": ["https://…"],
  "photo_items": [{"id": 3, "url": "…", "medium_url": "…", "thumb_url": "…", "width": 1440, "height": 1920, "placeholder_color": "#A0563C", "position": 1}],
  "interests": ["Coffee", "Hiking"],
  "prompts": [{"question": "My ideal Sunday", "answer": "…"}],
  "distance_km": 4, "super_liked_you": false, "recently_active": true,
  "match": {"score": 74, "tier": "great", "likes_you": false, "reasons": ["You both like Coffee and Hiking", "You both want a long-term relationship"]},
  "created_at": "…"
}
```

- `match` — only on discovery cards and `GET /users/{id}` for someone else (see "How the deck is
  ranked"). `tier` is `great` (score ≥ 70), `good` (≥ 60) or `null`. `likes_you: true` means liking
  back is an instant match. `reasons` are up to three plain-language lines, strongest first.

Owner-only extras: `email, email_verified, birthdate, account_status, status_reason, is_admin, profile_completeness, has_location, paused, preferences{max_distance_km, age_min, age_max, notifications, timezone, locale}`.

- `relationship_goal` — always present, `null` when unset; one of `long_term`, `long_term_open`,
  `short_term_open`, `short_term`, `friends`, `figuring_out`.
- `height_cm` — always present, `null` when unset; integer 120–230.
- `profile_completeness` counts 10 things: ≥1 photo, ≥3 photos, bio, city, job title, ≥3 interests,
  ≥1 prompt, location, relationship goal, height.
- `paused` (owner only) — `PUT /profile {paused: true}` hides the profile from everyone else's deck
  and likes list (the original pause time is kept if already paused); `{paused: false}` shows it again.
  A paused person still sees their own deck, can swipe, and keeps their matches and chats.

## Discovery & swiping (verified)

| Method | Path | Notes |
| --- | --- | --- |
| GET | `/discover?cursor=&limit=` | `{data: User[], next_cursor}`. Mutual gender + age preferences, distance radius, blocks both ways. Never shows paused or risk-limited profiles, or people who already passed on you. Ranked as below. |
| GET | `/users/{id}` | Read-only profile. 404 unless the profile could reach you: a match, or active + verified + not paused + not risk-limited + no block, and (if incognito) they liked you. 90/min. |
| POST | `/swipes` | `{user_id, type: like\|pass\|super_like}` → `{matched, match, quota}`. 500/day. |
| GET | `/swipes/quota` | `{super_likes_remaining, rewinds_remaining, resets_at}` — 1 free super-like and 1 free rewind per UTC day. Never sold. |
| POST | `/swipes/rewind` | Undo the latest swipe (< 24 h, not if it matched) → `{user, type, quota}` |
| GET | `/likes` | People who liked or super-liked me and are waiting for my answer (see below) |
| GET | `/matches` | Match list with `conversation_id`, `last_message`, `unread_count` |
| DELETE | `/matches/{id}` | Unmatch — deletes the conversation for both; neither reappears in the other's deck |

### How the deck is ranked

Each card's score estimates how likely it is that **both** people say yes and then actually talk.

1. **p(you like them)**: learned from your last 300 swipes (which ages, interests and relationship
   goals you really say yes to, smoothed so a few swipes can't create a strong opinion), plus shared
   interests, relationship-goal fit, distance, photo count and profile completeness.
2. **p(they like you)**: the same model run from their side with *their* swipe history. If they
   already liked you it is 1, so they rank near the top.
3. **mutual** = harmonic mean of the two, so a one-sided fit can't score well. This is `match.score`.
4. **responsiveness**: recently active, answers most first messages, answers quickly (from their chats).
5. Damped for people with many unanswered likes (they won't get to yours soon), nudged up for accounts
   under 3 days old (so newcomers get seen), halved for accounts with risk 30–49.

Super likers always come first. Everyone who already liked you is always in the candidate pool.
Signals are stored in `user_signals`, refreshed in the background after swiping or chatting and nightly
(`php artisan frinder:refresh-signals`).

**Measuring it:** `php artisan frinder:evaluate-matching` prints the live like-to-match and
connected rates, and backtests the model (learns from older swipes, predicts the newest 20%, reports
AUC and the hit rate of its top 25%). It needs at least 100 swipes.

### Conversation chemistry ("Resonance")

A sixth factor asks whether two people's **chat styles go together**, learned from how real
conversations on Frinder went. It is off until a model proves itself; until then the deck is ranked
exactly as above.

- **Outcome log** (`match_outcomes`): one numbers-only row per match (messages, characters,
  questions, emoji, turns, reply times and hours of the day per person). No message text. It is
  written before an unmatch, block, report or account deletion removes the conversation, kept for
  12 months after the conversation ends, erased with the account, and included in the data export.
- **Real conversation**: within 14 days of matching, both people sent 3+ messages with 4+ changes of
  speaker, or swapped contact details after both wrote. A block is a failure. Reports, deleted
  accounts, risky or banned accounts and matches older than the log are never learned from.
- **Chat style** (`user_signals.style`): pace, message length, how often they write first, questions,
  messages per turn, emoji use and chatting hours. Each trait becomes a score from -1 to +1: where the
  person sits among people of their gender, pulled towards 0 while they have few messages.
- **Model** (`chemistry_models`): a small ridge logistic regression. Each person's own traits and
  track record are main effects; chemistry is only the interaction terms (`score_a × score_b` per
  trait, plus overlap of chatting hours). Positive means similar styles click, negative means
  opposites do. Because scores are centred, nobody is ranked down for how they write.
- **Score**: `× exp(clamp(interaction, ±0.3))`, about ×0.74 to ×1.35. Exactly ×1 when ranking is
  off, no model is active, either style is unknown, or the pair is in the 15% control group.
- **Going live**: `php artisan frinder:chemistry` (nightly, 03:30) updates the log, styles and
  model. A model is active only with 300+ settled matches, 60+ real conversations, and a backtest
  where the interaction terms beat both a model without them and 20 refits with scrambled pairings.
  Then set `FRINDER_CHEMISTRY_RANKING=true`. `FRINDER_CHEMISTRY_EXPLAIN=true` adds the reason
  "Your chat styles tend to click" (never for people who hide activity).

`frinder:evaluate-matching` also reports the chemistry backtest and compares real-conversation
rates for adjustable pairs against the control group.

### Likes you

`GET /likes` lists everyone whose like or super like I haven't answered yet. Excluded: people I
already swiped on or matched with, blocks in either direction, and accounts others can't see
(suspended, banned, shadowbanned, unverified, paused, deleted). Super likes come first, then the most
recent like. At most 60 people; `meta.count` is the full, uncapped total (same as `likes` on
`/conversations/unread`).

```json
{
  "data": [
    { "id": 12, "name": "Sara", "...": "User object (photos included)", "super_liked_you": true, "liked_at": "2026-12-02T10:15:00+00:00" }
  ],
  "meta": { "count": 7 }
}
```

Answer with the usual `POST /swipes`: a like or super like back creates the match (`matched: true`,
`match.created` event); a pass removes them from the list.

## Chat (verified)

| Method | Path | Notes |
| --- | --- | --- |
| GET | `/conversations` | Inbox, newest activity first: `{id, match_id, user, last_message, last_message_at, unread_count}` |
| GET | `/conversations/unread` | `{unread, likes}` — unread messages for the chat tab badge, and the likes-you count (same as `/likes` `meta.count`) |
| GET | `/conversations/{id}` | One conversation |
| GET | `/conversations/{id}/messages?before=&after=&limit=` | Newest first. `before` pages history; `after` is for polling. `meta: {has_more, typing, last_read_id, can_send}` |
| POST | `/conversations/{id}/messages` | `{body (≤2000), client_id?}` → `201 {data, warning}`. Same `client_id` = idempotent retry. Links/phone/email/abuse/money/moving-to-another-app → `warning`; more than 5 flagged per hour → 429. 20/min. |
| POST | `/conversations/{id}/messages/{messageId}/reaction` | `{reaction: "❤️"\|"😂"\|"😮"\|"😢"\|"👍"\|"🔥"\|null}` → `200 {data: Message}`. `null` removes it. One reaction per message, only on messages the other person sent (own message → `422 "You can't react to your own message."`). Not a participant → 403; message not in this conversation → 404; blocked → 403 like sending. Values must match exactly (❤️ includes U+FE0F). 60/min. |
| POST | `/conversations/{id}/read` | Marks the other person's messages read |
| POST | `/conversations/{id}/typing` | Ephemeral (5 s) |

### Message object

Same shape in the messages list, the send response, the reaction response and every `last_message`:

```json
{ "id": 91, "conversation_id": 4, "sender_id": 12, "is_mine": false, "body": "Hey!", "reaction": "❤️", "safety_notice": null, "read_at": null, "created_at": "…" }
```

`client_id` is added on your own messages. `reaction` is `null` when there is none. `safety_notice`
is a sentence to show under the other person's message when it mentions money or crypto, or asks to
move to another app or share contact details; it is always `null` on your own messages.

## Realtime (Ably)

| Method | Path | Notes |
| --- | --- | --- |
| POST | `/realtime/token` | Verified accounts. `{token_request, channel}`: a signed Ably TokenRequest that can only **subscribe** to the caller's own channel `private:user.{id}`, valid 60 min (`ABLY_TOKEN_TTL_MINUTES`). Pass it to Ably's `authCallback`; Ably asks again to renew. `503 {code: "realtime_disabled"}` when `ABLY_KEY` isn't set: poll instead. 30/min. |

Events published on `private:user.{id}` (Ably message `name` → `data`):

| Event | Sent to | Data |
| --- | --- | --- |
| `message.sent` | sender and recipient | `{id, conversation_id, sender_id, body, client_id, reaction, safety_notice, read_at, created_at}` (show `safety_notice` only on the other person's messages) |
| `message.reacted` | both people | `{conversation_id, message_id, reaction, user_id}` — `user_id` is who reacted; `reaction: null` means removed |
| `user.typing` | the other person | `{conversation_id, user_id}`; hide after ~6 s without another |
| `messages.read` | the sender | `{conversation_id, reader_id, last_read_id}` |
| `match.created` | both people | `{match_id, conversation_id}` |
| `like.received` | the liked person | `{user_id, super}` — a like/super like that didn't make a match. Only sent when the liker actually shows up in `/likes` (never for shadowbanned or paused likers, or if you already passed on them). Passes send nothing; mutual likes send `match.created` instead. |
| `match.removed` | both people (unmatch or block) | `{match_id, conversation_id}` |

Ably may miss events while a device is offline. After any attach that isn't `resumed`, fetch
`/conversations/{id}/messages?after=<newest id>` (and the inbox) to catch up.

## Safety

| Method | Path | Notes |
| --- | --- | --- |
| POST | `/reports` | `{user_id, reason, details?, photo_id?, message_id?}`. Reasons: `harassment, spam, fake_profile, nudity, underage, scam, other` (other needs details). Also blocks. Underage → instant suspension. 3 distinct open reports → hidden until reviewed. Evidence is snapshotted. 10/day. |
| GET | `/blocks` | `{data: [{user_id, name, blocked_at}]}` |
| POST | `/blocks` | `{user_id}` — ends any match/chat |
| DELETE | `/blocks/{userId}` | Unblock |

Profiles can't contain links, emails, phone numbers or wallet addresses: `PUT /profile` answers 422
on `bio`, `job_title` or `prompts.N.answer`.

### Scam and fake-account checks

`TrustService` gives every account a risk score from 0 to 100, re-run in the background after
messages, swipes, reports, photo uploads and profile edits, and nightly. Points add up from:

| Signal | Points |
| --- | --- |
| Liked 95%+ of 40+ profiles in a day | 20 |
| 150+ swipes in 15 minutes | 15 |
| Same message (ignoring digits and punctuation) in 4+ chats within 3 days | 30 |
| Money or crypto talk in 3+ chats (2 chats: 15; 1 chat on a new account: 10) | 30 |
| A crypto wallet address in a message | 15 |
| Asking to move to another app or sharing contact details in 4+ chats (2+: 10) | 25 |
| Doing that within their first 3 messages in 2+ chats | 10 |
| Account under 48 h old messaging 10+ chats | 15 |
| Contact details or money talk on the profile | 20 |
| A photo whose fingerprint matches another account's photo | 40 |
| Each person with an open report (max 45), plus each scam/fake/spam report (max 30) | 15 / 10 |
| Blocked by 3+ people in 14 days (without a report) | 15 |

At **30** the account is shown less often. At **50** it disappears from decks and likes lists, but
existing chats keep working, with safety notices on risky messages. At **80** it is shadowbanned
pending review. Crossing 50 in either direction is logged in `moderation_actions`. When a moderator
sets an account back to `active`, automatic limits stay off it for 30 days.

## Notifications

| Method | Path | Notes |
| --- | --- | --- |
| POST | `/devices` | `{token: "ExponentPushToken[…]", platform: ios\|android\|web}` |
| DELETE | `/devices` | `{token}` — call on logout |
| GET | `/notifications` | `{data: [{id, kind: match\|message, title, body, data, read_at, created_at}], meta: {unread, has_more}}` |
| POST | `/notifications/read-all` | |
| POST | `/notifications/{id}/read` | |

Pushes go through the free Expo Push API for new matches and messages (one push per conversation per 5 min).
"Someone liked you" is deliberately never sent as a push (the open app gets `like.received` instead). Quiet hours and per-type toggles are respected.

## Legal (public)

`GET /legal/{terms|privacy|guidelines|safety}` → `{slug, title, version, body (markdown)}`

## Admin (is_admin)

| Method | Path | Notes |
| --- | --- | --- |
| GET | `/admin/reports?status=open\|resolved\|dismissed\|all` | |
| POST | `/admin/reports/{id}/resolve` | `{action: dismiss\|warn\|suspend\|ban\|restore, note?}` — closes all open reports on that person |
| GET | `/admin/photos` | Pending photo queue |
| POST | `/admin/photos/{id}/review` | `{decision: approve\|reject, reason?}` |
| POST | `/admin/users/{id}/status` | `{status: active\|suspended\|banned\|shadowbanned, reason?}` |
| GET | `/admin/users/{id}/actions` | Audit trail |
| GET | `/admin/risk?min=30` | Accounts with a risk score of at least `min`, riskiest first, with `risk_reasons[{code, points}]` |
| POST | `/admin/users/{id}/risk` | Re-run the scam checks now → `{id, risk_score, risk_reasons, account_status}` |
| GET | `/admin/metrics/matching?days=30` | `{likes_sent, like_to_match_rate, matches, conversation_started_rate, connected_rate, reply_rate, median_minutes_to_first_message, median_minutes_to_reply}` |

Grant access with `php artisan frinder:make-admin someone@example.com`. Every moderation decision is
written to `moderation_actions` (actor, target, action, reason, timestamp).
