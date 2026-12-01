# Frinder App — Engineering Plan

> **Scope:** `mobile/` — Expo SDK 58 / React Native app (Expo Router, TypeScript).
> **Product:** a fully free Tinder-style dating app. No subscriptions, no ads, no paid swipes.
> **Companion plan:** `../backend/plan.md` (phases are numbered identically so both ship together).

---

## 1. Product principles

| Principle | Consequence for this app |
| --- | --- |
| Free forever | Every screen reachable by every account. No locked tabs, no "upgrade" prompts, no ads. |
| Fast to the deck | Cold start → swipeable card in ≤ 2 taps for a returning user. |
| Safety visible | Block/report are reachable from every profile and chat in ≤ 2 taps. |
| Offline-tolerant | Losing signal must never show a white screen or lose a swipe silently. |
| Native feel | Platform tab bars, native headers where sensible, no web-like hover states. |

## 2. Current state (baseline shipped)

Verified: `tsc --noEmit` clean, `expo lint` clean, `expo-doctor` 20/20, iOS bundle exports successfully.

**Stack**

- Expo `~58.1.0`, React `19.3.0`, React Native `0.88.1`, `expo-router ~58.0.33`
- `expo-linking`, `expo-constants`, `expo-status-bar`, `react-native-screens`, `react-native-safe-area-context`
- `@react-native-async-storage/async-storage` (token + nothing else)
- ESLint via `eslint-config-expo` flat config; scripts: `start`, `android`, `ios`, `web`, `lint`, `typecheck`

**Implemented**

- File-based routing with auth-gated groups (`Stack.Protected` on `token`).
- `AuthContext`: restore token → validate via `/auth/me` → sign in/up/out, profile update.
- `api/client.ts`: fetch wrapper, bearer injection, `ApiError` with `firstMessage`, network-failure message that names the base URL.
- Screens: Login (demo prefilled), Register (gender/preference chips, inline validation), Discover (animated like/pass card, match alert), Matches (focus-refresh list), Profile (edit city/bio, logout).
- Design tokens in `src/theme.ts`; shared `Button`, `TextField`, `Chip`, `ChipRow`, `Avatar` in `src/components/ui.tsx`.
- Dark theme, custom tab bar labels/icons (text glyphs, no icon dependency).

**Known gaps**

- Token sits in **AsyncStorage (unencrypted)** — should be `expo-secure-store`.
- No 401 handling: an expired token leaves the user stuck until relaunch.
- No email verification, password reset, or account deletion screens.
- `npm run web` fails — `react-native-web`/`react-dom` are not installed (decision needed, Phase 0).
- No swipe gestures: decisions are buttons only (expo-router ships `react-native-gesture-handler` transitively, but no `reanimated`).
- No photo picker/upload; profile photos are display-only.
- No chat, blocks, reports, push notifications, deep links beyond the `frinder://` scheme.
- No tests, no error boundary, no offline/retry policy, no telemetry.
- No `eas.json`, no OTA updates, default Expo icons/splash.

## 3. Project structure

```
mobile/
├── app.json                 name Frinder, scheme frinder, dark UI, expo-router plugin, typedRoutes
├── .env                     EXPO_PUBLIC_API_URL (local dev only)
├── eslint.config.js         eslint-config-expo flat config
├── tsconfig.json            strict, paths @/* -> ./src/*
└── src/
    ├── app/                 ROUTES ONLY — thin re-exports / layouts
    │   ├── _layout.tsx      providers + auth gate (Stack.Protected)
    │   ├── (auth)/          _layout, login, register
    │   └── (tabs)/          _layout, index (discover), matches, profile
    ├── screens/             screen implementations (non-route code)
    ├── components/ui.tsx    shared primitives
    ├── context/             AuthContext
    ├── api/                 client.ts, types.ts
    ├── theme.ts
    └── utils/
```

**Working rules** (from `AGENTS.md`, keep them):

1. Routes live in `src/app/`; anything not a route stays outside it.
2. Never trust remembered Expo APIs — check `https://docs.expo.dev/versions/v58.0.0/` first.
3. Always `npx expo install <pkg>` (never `npm i`) so versions match the SDK.
4. Don't hand-write `ios/`/`android/`; use `app.json` + config plugins (CNG).
5. Native modules added → dev build required (`npx expo run:ios` or EAS).
6. `npm run typecheck && npm run lint` before declaring anything done.

## 4. Navigation map

```
/                       (tabs)/index        Discover — default after login
/matches                (tabs)/matches      Matches
/profile                (tabs)/profile      Profile
/login                  (auth)/login        only when signed out
/register               (auth)/register     only when signed out
```

Planned additions:

```
/chat/[matchId]         conversation
/user/[id]              read-only profile detail
/settings               account, notifications, privacy, delete account
/safety                 reports/blocks center
/verify-email           pending state after registration
/forgot-password, /reset-password
/profile/photos         photo manager
/profile/edit           bio, prompts, interests, preferences
```

Deep links (Phase 6): `frinder://chat/<matchId>`, `frinder://user/<id>`, plus universal links once a domain exists.

## 5. App architecture

**Layers**

```
src/app (routing) → src/screens (UI + data orchestration) → src/api (contracts) → Laravel
                       ↘ src/components (presentational)   ↘ src/context (session)
```

**State strategy**

- Session: React Context (`AuthContext`). Stays.
- Screen data: local `useState`/`useEffect` today.
- **When to add TanStack Query (Phase 3):** more than three server-backed screens, needing cache invalidation (swipe → matches refresh), retry/backoff, or pull-to-refresh consistency. Then: queries per resource, `invalidateQueries(['matches'])` after a swiping session, auth stays in context.
- Do **not** add Redux. There is no complex client state here.

**Network policy (to implement in Phase 1)**

- Single client with: base URL from env, 10s timeout via `AbortController`, JSON parse guards, error → typed `ApiError`.
- 401 → clear session once, no retry storm; 5xx → retry twice with backoff for idempotent GETs only.
- Every mutation is optimistic with rollback on failure (swipe removes card immediately; restores on error).
- No request in a render path; all in effects/handlers.

**Errors**

- Root `ErrorBoundary` route (`src/app/+not-found.tsx` exists implicitly; add an error boundary at the root layout) showing "Something broke" + reload.
- Inline errors for forms; `Alert` only for destructive/async results.

## 6. Design system

Tokens live in `src/theme.ts` — never hardcode a color in a screen.

| Token | Value | Use |
| --- | --- | --- |
| `bg` | `#0E0E12` | app background |
| `card` / `cardAlt` | `#191921` / `#21212B` | surfaces, chips |
| `text` / `muted` | `#F5F5F7` / `#9A9AA8` | primary / secondary |
| `accent` / `accentDark` | `#FF4D67` / `#C4283E` | like, CTA, selected chip |
| `success` | `#2ECC71` | LIKE badge |
| `border` | `#2A2A35` | 1px separators |

Rules: spacing via `theme.space(n)`; radii `sm/md/lg`; one accent per screen; destructive actions never use accent; type scale 12/13/15/17/20/24/28/44.

**Component inventory to grow**

- Now: `Button` (primary/outline/ghost), `TextField`, `Chip`/`ChipRow`, `Avatar`.
- Next: `Card` (surface), `ProfileCardSkeleton`, `EmptyState`, `ErrorState`, `Sheet` (bottom sheet for filters), `Badge`, `IconButton` (round actions), `MessageBubble`, `PhotoGrid`.
- Icons: add `@expo/vector-icons` (bundled with Expo, no native build) instead of text glyphs when we touch the tab bar next.

**Motion**: 220–260 ms ease-out, transform/opacity only, honor Reduce Motion (`AccessibilityInfo.isReduceMotionEnabled`).

## 7. Roadmap

Effort: **S** ≤ 1 day, **M** 2–4 days, **L** 1–2 weeks, **XL** > 2 weeks (one engineer).

### Phase 0 — Baseline hygiene (S) → do first

- [ ] Decide web: either `npx expo install react-native-web react-dom` (and keep `npm run web`), or delete the `web` script + `web.favicon` until needed. Today it silently fails.
- [ ] Replace default Expo icon/splash with Frinder assets (`app.json`, 1024×1024 icon, `expo-splash-screen` config).
- [ ] Add `src/app/+not-found.tsx` and a root error boundary with a retry action.
- [ ] Confirm `expo-doctor`, `typecheck`, `lint` are the pre-PR trio; add them to CI (Phase 8).
- [ ] Document API URL per device in README (already done) and add a one-line troubleshooting note for "can't reach server".
- **Done when:** a fresh clone runs `npm install && npx expo start` and shows Login with no warnings.

### Phase 1 — Auth & session hardening (M)

- [ ] Move token to `expo-secure-store` (Keychain/Keystore) behind a `storage.ts` adapter with a web fallback (`localStorage`) so the API doesn't leak platform checks.
- [ ] Handle `401` globally: clear token, redirect to `/login`, show "Session expired".
- [ ] Gate registration on email verification UI (`/verify-email` + resend button); unverified users can't reach tabs.
- [ ] Forgot/reset password screens (deep link `frinder://reset-password?token=...`).
- [ ] Account deletion flow in `/settings` (typed confirmation → `DELETE /account` → sign out).
- [ ] Optional: biometric unlock (`expo-local-authentication`) as a privacy lock for the app.
- [ ] Form UX: disable submit while invalid, show server field errors under the right input (client already has `ApiError.errors`), keyboard `returnKeyType` chaining.
- **Acceptance:** killing the API and reopening the app lands on Login with a readable error, not a spinner; expired token never leaves a blank tabs screen; token is not readable from plain AsyncStorage.

### Phase 2 — Photos & profile depth (M)

- [ ] `expo-image-picker` (library + camera) → `expo-image-manipulator` (resize to ≤ 1440px, strip EXIF client-side too) → multipart upload.
- [ ] Photo manager: 6-slot grid, drag/reorder (press-and-hold), delete with confirm, set primary, `pending review` badge for unapproved photos.
- [ ] `expo-image` for all remote images (memory/disk cache, blurhash placeholder, `contentFit="cover"`).
- [ ] Profile editing: name, bio (char counter), city, birthdate (read-only after 18+ check, or require re-verification), gender, preferences (age range, distance, show-me).
- [ ] Prompt cards ("Two truths and a lie") and interest chips — matches backend Phase 7 fields.
- [ ] Photo guidelines screen (no minors, no nudity) before first upload — store-review requirement.
- **Acceptance:** uploading a 12 MP HEIC from an iPhone yields a <1 MB JPEG on the server with no GPS EXIF; pending photos show only to the owner.

### Phase 3 — Discovery & swiping (L)

- [ ] Gesture deck with `react-native-gesture-handler` + `react-native-reanimated` (drag, rotate, LIKE/NOPE badges, spring-back, fling threshold) — replaces the button-only interaction; buttons stay for accessibility.
- [ ] Card stack of 3 (current + two underneath with scale/offset), prefetch the next page when 5 remain.
- [ ] Optimistic swipe + rollback on failure, with a toast "Couldn't save that swipe".
- [ ] Undo (rewind) button with the free daily allowance from the backend; disabled when unavailable.
- [ ] Super-like gesture/button with remaining-today indicator.
- [ ] Filters sheet: show-me, age range, max distance → backend query params.
- [ ] Distance badge on cards (`3 km away`) — never exact coordinates.
- [ ] Empty deck states: "no one nearby" (widen filters CTA) vs. "you've seen everyone" (come back later + notification opt-in).
- [ ] Adopt TanStack Query here: `useInfiniteQuery` for the deck (cursor), `useMutation` for swipes, invalidate matches on success.
- **Acceptance:** 60 fps drag on a mid-range Android; a swipe queued offline while on a dead network surfaces one error and restores the card; no duplicate cards across pages.

### Phase 4 — Chat (L)

- [ ] Conversations list (tab badge with unread count) + `/chat/[matchId]`.
- [ ] Message list: inverted `FlashList`, day separators, own/other bubbles from theme tokens, optimistic send with clock→check→failed states, retry on tap.
- [x] Realtime: `ably` JS SDK, one connection per signed-in person (`RealtimeProvider`), token via `authCallback` → `POST /realtime/token`; closed in background, reopened on foreground; catch-up fetch on every non-resumed attach; polls only while the channel is down.
- [ ] Typing indicator (debounced 3s), read receipts, unread markers.
- [ ] Keyboard handling: `KeyboardAvoidingView` + safe-area insets, input grows to 5 lines, send docked.
- [ ] Long-press: copy, delete for me, report message.
- [ ] Unmatch action (double confirm) → conversation removed both sides.
- [ ] Image messages reuse the Phase 2 pipeline.
- **Acceptance:** message appears on the other device <1s on the same network; airplane mode → send shows "failed" and retries after reconnect without duplication (idempotency key).

### Phase 5 — Safety (L) — **launch blocker**

- [ ] Report sheet reachable from card, profile detail, and chat: reasons enum + optional details; confirmation that it's anonymous.
- [ ] Block from the same sheet (and from chat header); blocked user disappears everywhere immediately.
- [ ] "Blocked accounts" list in `/settings` with unblock.
- [ ] Safety center: tips, community guidelines, link to ToS/privacy.
- [ ] Handle backend moderation notices: account suspended screen, photo rejected banner with re-upload CTA.
- [ ] Underage reporting path with clear copy.
- **Acceptance:** every user surface that shows another person has a report/block entry point within 2 taps; blocked content never flashes before disappearing on next fetch.

### Phase 6 — Notifications & deep links (M)

- [ ] `expo-notifications`: permission priming **after** first match (not on launch), Android channel config, token registration to `/devices`.
- [ ] Handle notification taps: match → `/chat/[id]`, message → conversation scrolled to message, verification → `/verify-email`.
- [ ] `expo-linking` config + `expo-router` typed routes for `frinder://chat/<id>` and `frinder://user/<id>`; test cold-start and warm-start paths.
- [ ] In-app notification list (settings → notifications) with per-type toggles; quiet hours display.
- [ ] Badge count sync (`expo-notifications` badge + reset on open).
- [ ] Universal links behind a placeholder for later (`apple-app-site-association` / assetlinks) — only when a domain exists.
- **Acceptance:** tapping a push with the app killed opens the right conversation in <3s; declining notifications leaves the app fully usable.

### Phase 7 — Performance & scale (M)

- [ ] `FlashList` for matches, messages, notifications.
- [ ] `expo-image` everywhere; prefetch the next 3 deck photos.
- [ ] React Compiler (SDK 58 supports it) after a profiling baseline; do not enable blind.
- [ ] Memo boundaries only where measured (`React.memo` on card, `useCallback` on handlers); no blanket memoization.
- [ ] Startup: measure with `expo start --profile`; lazy-load chat/settings routes; keep JS bundle < 2.5 MB (current iOS bundle 2.5 MB).
- [ ] Detect low-end Android: reduce animations via Reduce Motion + `PixelRatio`/`isLowRamDevice` check.
- [ ] Image cache size cap; clear on logout.
- **Budget:** cold start < 2s mid-range Android, deck drag 60fps, first card visible < 500ms after login.

### Phase 8 — Build, release, observability (M)

- [ ] `eas.json` with `development` (dev client), `preview` (internal distribution), `production` profiles.
- [ ] `app.config.ts` replacing `app.json` so API URL, bundle ids and version come from env: `EXPO_PUBLIC_API_URL` for dev, EAS secrets for production. Never ship a `127.0.0.1` URL.
- [ ] `expo-updates` (EAS Update) on a `production` channel; OTA only for JS/config, native changes need a build.
- [ ] Sentry (`@sentry/react-native`) with source maps uploaded on build; release health.
- [ ] Lightweight analytics (self-hosted PostHog or none) — **no ad SDKs**, aligned with the free principle.
- [ ] CI: EAS Build on tag, `expo-doctor` + typecheck + lint on PR.
- [ ] Versioning: `version` + `ios.buildNumber` + `android.versionCode` auto-increment.
- **Acceptance:** a tagged commit produces an installable build from CI; a JS-only fix ships via OTA without a store review.

### Phase 9 — Store compliance & privacy (M) — **launch blocker**

- [ ] iOS `Info.plist` usage strings via `app.json`: `NSPhotoLibraryUsageDescription`, `NSCameraUsageDescription` (only the ones actually used).
- [ ] Apple privacy manifest / App Privacy answers: data linked to the user (photos, contact info), no tracking, no ads.
- [ ] Google Play Data safety form + "Dating" app declaration + 18+ content rating.
- [ ] Account deletion must be reachable in-app (Apple requirement) — Phase 1.
- [ ] UGC requirements: block, report, moderation, EULA acceptance at signup — Phase 5 + backend Phase 9.
- [ ] Store assets: 1024 icon, 6.7"/6.5" iPhone screenshots, 1080×1920 Android shots, short description (mentions free, no paywalls).
- [ ] Privacy policy + ToS links in `/settings` and at registration.
- [ ] Age gate copy ("You must be 18+") and a report path for minors.
- **Acceptance:** build passes App Store Connect upload validation and Play Console pre-launch report without policy warnings.

### Phase 10 — Accessibility, i18n & docs (S, continuous)

- [ ] Accessibility pass: labels on every icon-only button, `accessibilityRole`, 4.5:1 contrast on muted text, dynamic type support (no fixed heights on text rows), screen-reader walkthrough of login → swipe → match.
- [ ] Haptics on swipe/like/match (`expo-haptics`) — also a low-vision affordance.
- [ ] i18n scaffold (`expo-localization` + `i18n-js`), extract strings, ship English first; RTL-safe layouts (use `start`/`end` not `left`/`right`).
- [ ] `docs/` in-repo: screen inventory, design tokens, API contract link, release runbook.
- [ ] Storybook for `ui.tsx` primitives? Only if the component count passes ~15.

## 8. Testing strategy

| Layer | Tool | What |
| --- | --- | --- |
| Unit | `jest-expo` + jest | `api/client` (401, network error, 422 parsing), `utils/errors`, theme helpers |
| Component | `@testing-library/react-native` | `Button` loading/disabled, `ChipRow` selection, form validation rendering |
| Hook | `@testing-library/react-native` renderHook | `AuthContext` restore/expire/sign-out with a mocked client |
| E2E | Maestro | login → swipe → match alert → matches list; chat send; report flow |
| Manual device matrix | iOS sim (small + Pro), Android emulator (API 34, low-RAM), one physical device per OS | gestures, keyboard, safe areas, dark mode |

Minimum bar before launch: unit + component suites green in CI, 5 Maestro flows passing on both platforms.

## 9. Risks & open decisions

| Risk / decision | Impact | Mitigation |
| --- | --- | --- |
| Token in plaintext AsyncStorage today | Session theft on rooted/jailbroken devices | Phase 1 `expo-secure-store` |
| No web support despite `npm run web` | Confusing dead script | Phase 0: install deps or delete script |
| Reanimated on new architecture | Gesture deck may need SDK-matched versions | `npx expo install` only; keep deck isolated in one component |
| Websocket drops in background | Missed messages | Push notifications + reconnect refetch + poll fallback |
| Photo upload size on slow networks | Failed uploads | Client-side resize before upload, progress UI, retry |
| Free-product hosting costs | Ops burden | Single VPS with MySQL 8; Ably free tier for realtime (sockets closed in background) |
| 18+ only | Store policy + safety | Age gate, verification consent, report path |
| `typedRoutes` type generation | Route literals typecheck only after `expo start`/export | Run `expo export` or dev server before `tsc` in CI |

## 10. Definition of Done (every PR)

1. Route file stays thin; logic lives in `src/screens` or `src/api`.
2. No hardcoded colors/spacing — theme tokens only.
3. Loading, empty, and error states exist for every async surface.
4. Accessibility labels on icon-only controls; text scales with font size setting.
5. `npm run typecheck`, `npm run lint`, `npx expo-doctor` green.
6. Verified on iOS simulator **and** Android emulator (or a note saying why not).
7. No new native dependency without confirming it works in Expo Go, or flagging the dev-build requirement.
8. Nothing paywalled, no tracking SDK added.

## 11. Environment matrix

| Value | Local | Preview (EAS) | Production |
| --- | --- | --- | --- |
| API URL | `http://127.0.0.1:8001/api` (`10.0.2.2` on Android) | staging API | `https://api.<domain>/api` |
| Bundle ID | `com.frinder.app` (dev) | `com.frinder.app.preview` | `com.frinder.app` |
| Channel | `development` | `preview` | `production` |
| Updates | off | EAS Update preview branch | EAS Update production |
| Logging | Metro console | Sentry (staging project) | Sentry (production project) |

## 12. Suggested order of work

1. Phase 0 + Phase 1 (foundation: routing, secure session, error boundary)
2. Backend Phase 3 in parallel with app Phase 3 gestures (deck is the product)
3. Backend Phase 4 + app Phase 4 (chat) — biggest single feature block
4. Phase 5 safety on both sides before any public build
5. Phase 6 notifications, then Phase 8 release plumbing
6. Phase 2 photos and Phase 7 profile depth can slot in anywhere after Phase 1
7. Phase 9 compliance as the final gate before submission

## 13. Implementation status (2026-11-30)

`npm run typecheck`, `npm run lint`, `npx expo-doctor` (20/20) all clean; iOS bundle exports. Not run on a device or simulator yet.

| Phase | Status | Notes |
| --- | --- | --- |
| 0 Hygiene | Done | Web script removed (decision: no web for now), `+not-found`, root error boundary, splash held until the session is restored, `react-dom` override so `npm ci` works. App icon is still the Expo default. |
| 1 Auth | Done | `expo-secure-store` token (web falls back to localStorage), global 401 → "session expired", 403 codes route to verify/suspended screens, verify-email (6-digit code), forgot/reset (deep link), delete account, field-level server errors, return-key chaining, 3-step registration with consents. Biometric lock not built. |
| 2 Photos | Done | Picker (library/camera) → on-device resize to 1440 px JPEG → upload; 6-slot grid, main photo, delete, in-review/rejected badges, guidelines prompt; `expo-image` everywhere. Drag-to-reorder replaced by "Make main photo". |
| 3 Discovery | Done | Gesture Handler v3 + Reanimated 4 deck (drag, fling, swipe-up super-like, stamps, 3-card stack), buttons kept, optimistic swipe + rollback toast, rewind, super-like count, filters modal, distance on cards, two empty states, prefetch at 5 cards, image prefetch. TanStack Query **not adopted** — plain hooks were enough. |
| 4 Chat | Done (live) | Inbox + new-matches row, tab badge, inverted list, day separators, optimistic send with retry (idempotent), typing, "Seen", icebreakers, safety warning banner, report message (long-press), unmatch. Messages, typing, "Seen", unmatch, inbox and badge update live over Ably; 3 s polling only when the live channel is down. |
| 5 Safety | Done | One `SafetySheet` (report reasons, block, unmatch) from card (⋯), full profile and chat header; blocked-accounts list; safety tips/guidelines; suspended/banned screen. |
| 6 Notifications | Done | Permission asked after a match only, Android channels, token registration/unregistration on logout, cold/warm tap routing to chat, badge sync, in-app list, quiet hours + toggles. Needs a dev build + EAS project id for real push. |
| 7 Performance | Partial | `expo-image` cache + prefetch, per-card animation values. FlashList, React Compiler and profiling not done. |
| 8 Release | Not started | No `eas.json` / `app.config.ts` / Sentry yet. Bundle id `com.frinder.app` set. |
| 9 Store compliance | Partial | Permission strings via config plugins, unused permissions blocked, in-app deletion, consents at signup, legal screens. Privacy manifest and store assets remain. |
| 10 Accessibility | Partial | Labels/roles on icon buttons, haptics, Reduce Motion respected in the deck, contrast-checked muted text. i18n not started. |
