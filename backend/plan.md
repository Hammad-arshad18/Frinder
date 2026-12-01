# Frinder API — Engineering Plan

> **Scope:** `backend/` — Laravel 11 + Sanctum REST API.
> **Product:** a fully free Tinder-style dating app. No subscriptions, no paid swipes, no ads.
> **Companion plan:** `../mobile/plan.md` (phases are numbered identically so both can ship together).

---

## 1. Product principles

These constrain every technical decision below:

| Principle | Engineering consequence |
| --- | --- |
| Free forever | No paywall endpoints, no "like quota" paid tier, no ad SDKs. All features reachable by every account. |
| Safety first | Dating is high-abuse. Block/report, moderation, rate limits and 18+ enforcement are launch blockers, not stretch goals. |
| Privacy by default | Exact location is never exposed. Photos and matches are private to participants. Data deletion actually deletes. |
| Mobile-first contracts | Responses are shaped for the app: small payloads, stable keys, ISO-8601 dates, no HTML errors. |
| Boring and debuggable | Standard Laravel patterns over clever abstractions. New dev should read the code without a guide. |

## 2. Current state (baseline shipped)

Verified working at time of writing: 7 passing feature tests, live end-to-end curl run, 61 seeded profiles.

**Implemented**

- Laravel 11.57 scaffold, MySQL 8 (dev), Sanctum `^4.0`, API routes wired in `bootstrap/app.php`.
- Models: `User`, `Photo`, `Swipe`, `MatchRecord` (renamed because `match` is a PHP 8 keyword).
- Tables: `users` (+ birthdate, gender, interested_in, bio, city, photo_url, last_active_at), `photos`, `swipes`, `matches`.
- Endpoints: register, login, logout, me; profile show/update; photo add/remove by URL; discover; swipe; matches list.
- Discovery: excludes self, excludes already-swiped, 18+ only, filters by `interested_in` and mutual interest.
- Match creation inside a DB transaction with `unique(user_one_id, user_two_id)`.
- `UserResource` hides email from other users; `MatchResource` exposes only the counterpart.
- Throttle: `10/min` on login and register only.
- Tests: mutual match, pass never matches, self-swipe rejected, discover excludes swiped, under-18 registration rejected.

**Known gaps (all addressed in the phases below)**

- Tokens never expire (`config/sanctum.php` → `expiration: null`).
- No email verification, no password reset, no account deletion.
- Photos are URLs only — no upload, no validation of actual content, no moderation.
- No chat, no blocks, no reports, no unmatch.
- No geo: `city` is a free-text string, no coordinates, no distance.
- Discovery is `inRandomOrder()` with a hard `limit(30)`; no pagination, no ranking, no exclusions caching.
- `super_like` is accepted but has no meaning or quota.
- No queue jobs, no scheduler usage, no notifications.
- No API versioning, no OpenAPI spec, no CI.
- Laravel 11 is past security support and Composer advisory blocking is disabled (`policy.advisories.block: false`) — see §10.

## 3. Architecture

```
mobile app ──HTTPS──> routes/api.php ──> Api\*Controller ──> Eloquent models ──> DB
                                            │
                                            └──> Http\Resources (response shape)
```

**Conventions (keep these)**

- One controller per resource, under `app/Http/Controllers/Api/`.
- Validation inline in the controller via `$request->validate()` until a controller grows past ~3 actions, then extract a FormRequest.
- All responses go through `JsonResource`; never return raw models.
- Multi-step writes wrapped in `DB::transaction()`.
- Hidden fields (`password`, `remember_token`) stay in `$hidden`; never serialize `email` to other users.
- Dates: ISO-8601 via `->toIso8601String()`, storage in UTC (`APP_TIMEZONE=UTC`).
- Status codes: `201` create, `200` read/update, `204` delete-no-body, `422` validation, `403` authorization, `404` missing, `429` throttled.
- `abort_unless(...)` for ownership checks until policies are introduced (Phase 3).

## 4. Data model

### Current

```sql
users        id, name, email(uq), email_verified_at, password, birthdate,
             gender, interested_in, bio, city, photo_url, last_active_at,
             remember_token, timestamps
photos       id, user_id(fk cascade), url, position(tinyint), timestamps
             index(user_id, position)
swipes       id, swiper_id(fk), swiped_id(fk), type(16), timestamps
             unique(swiper_id, swiped_id), index(swiped_id, type)
matches      id, user_one_id(fk), user_two_id(fk), timestamps
             unique(user_one_id, user_two_id)   -- always lower id first
```

### Planned additions

| Phase | Change | Why |
| --- | --- | --- |
| 1 | `users.deleted_at` (soft deletes → hard purge job), `users.last_login_at`, `users.locale` | account deletion with a grace window, i18n |
| 1 | `password_reset_tokens` (framework default) | password reset |
| 2 | `photos.disk`, `photos.path`, `photos.width`, `photos.height`, `photos.status` (pending/approved/rejected) | real uploads + moderation |
| 2 | `photos.blurhash` | placeholder while loading |
| 3 | `users.latitude`, `users.longitude`, `users.geohash`, `users.location_updated_at` | distance-based discovery |
| 3 | `users.last_active_at` index | "online now" filtering |
| 3 | `swipes.expires_at` / `swipes.rewound_at` | undo (rewind) window |
| 4 | `conversations` (match_id uq, last_message_at), `messages` (conversation_id, sender_id, body, read_at), `message_attachments` | chat |
| 5 | `blocks`, `reports`, `moderation_actions` | safety |
| 6 | `push_tokens` (user_id, token, platform, uq token), `notifications` | push + in-app |
| 7 | `users.interests` (json), `users.prompts` (json) | richer profiles |
| 9 | `consents` (user_id, type, version, accepted_at, ip) | GDPR/ToS proof |

### Indexing rules

- Every FK gets an index (Laravel `foreignId()->constrained()` covers it).
- Discovery query will need composite indexes; after Phase 3 measure with `EXPLAIN` on MySQL 8 using real data volumes.
- Never add an index "just in case" — add it with the query that needs it, then verify.

## 5. API surface

### Shipped (`/api` prefix)

| Method | Path | Auth | Notes |
| --- | --- | --- | --- |
| POST | `/auth/register` | no | 18+ enforced, returns `{token, user}` |
| POST | `/auth/login` | no | returns `{token, user}`, updates `last_active_at` |
| GET | `/auth/me` | yes | |
| POST | `/auth/logout` | yes | revokes current token only |
| GET | `/profile` | yes | own profile + photos |
| PUT | `/profile` | yes | partial update |
| POST | `/profile/photos` | yes | `{url}` — temporary |
| DELETE | `/profile/photos/{photo}` | yes | ownership checked |
| GET | `/discover` | yes | up to 30 candidates |
| POST | `/swipes` | yes | `{user_id, type}` → `{matched, match}` |
| GET | `/matches` | yes | all matches, newest first |

### Planned

```
POST   /auth/email/verify/{id}/{hash}     signed URL
POST   /auth/email/resend                 throttled
POST   /auth/password/forgot              throttled, generic response
POST   /auth/password/reset
DELETE /account                           soft delete + 30-day purge
POST   /devices                           register push token
DELETE /devices/{id}
POST   /profile/photos                    multipart upload (Phase 2)
POST   /profile/photos/reorder            {ids:[]}
GET    /discover?cursor=&limit=           cursor pagination (Phase 3)
POST   /swipes/{swipe}/undo               rewind within window
POST   /blocks                            {user_id}
DELETE /blocks/{user}
POST   /reports                           {user_id, reason, details}
DELETE /matches/{match}                   unmatch (also hides chat)
GET    /conversations
GET    /conversations/{id}/messages?before=
POST   /conversations/{id}/messages
POST   /conversations/{id}/read
GET    /notifications
POST   /notifications/read-all
```

**Contract rules**

- Never break a shipped key. Add new keys, or introduce `/v2` (Phase 7).
- 422 body: `{message, errors:{field:[...]}}` — the app already renders `errors[first]`.
- Errors are JSON even for 500s (`Accept: application/json` is always sent by the app).

## 6. Roadmap

Effort: **S** ≤ 1 day, **M** 2–4 days, **L** 1–2 weeks, **XL** > 2 weeks (one engineer).

### Phase 0 — Baseline hygiene (S) → do first

- [ ] Re-enable Composer advisory blocking; record the current advisory list in an issue.
- [ ] Switch the connection to MySQL 8: `DB_CONNECTION=mysql`, create the `frinder` database, and point `phpunit.xml` at a separate `frinder_test` database.
- [ ] `php artisan test` + a `composer audit` step in CI (Phase 8) so regressions are visible.
- [ ] Add `php artisan route:list --path=api` snapshot to docs.
- [ ] Seed command split: `DemoSeeder` behind `--class` so production never seeds fakes.
- [ ] Confirm `APP_DEBUG=false`, `APP_ENV=production` checklist in a `.env.production.example`.
- **Done when:** a fresh clone runs migrate/seed/test in one command and CI is green.

### Phase 1 — Accounts & auth hardening (M)

- [ ] Email verification (`MustVerifyEmail`), require it before discovery/swiping, resend throttled.
- [ ] Password reset via signed token; single-use; invalidates all sessions.
- [ ] Token expiry: `sanctum.expiration` = 30 days, plus a refresh strategy (issue new token on login; app re-auths on 401 — see mobile plan Phase 1).
- [ ] Token abilities: `swipe`, `chat` scopes so a leaked chat token can't delete the account.
- [ ] Password rules: `Password::min(8)->uncompromised()`.
- [ ] Per-user throttling on auth endpoints keyed by email + IP (currently IP-only via `throttle:10,1`).
- [ ] Account deletion: `DELETE /account` → soft delete, revoke tokens, hide from discovery immediately, purge job after 30 days.
- [ ] `last_login_at`, `last_seen_at` (separate from swipe activity).
- [ ] Login response includes `must_verify_email` flag.
- **Acceptance:** unverified user gets `403` from `/discover`; deleted user vanishes from decks and matches; expired token returns `401` and the app logs out cleanly.

### Phase 2 — Photos & media pipeline (M)

- [ ] Multipart upload to `POST /profile/photos` (`image` file), max 10 MB, jpeg/png/webp only.
- [ ] Re-encode server-side (GD/Imagick) to strip EXIF/GPS, generate 3 sizes (thumb/medium/full), store on `public` disk now, S3-compatible later via Flysystem.
- [ ] Max 6 photos per user; reorder endpoint; first photo = primary.
- [ ] Async moderation job: NSFW scoring + human review queue; `status=pending` photos are visible only to owner until approved.
- [ ] Serve through signed/expiring URLs or a thin image controller so URLs can't be hotlinked forever.
- [ ] Migration from `photo_url`/`url` strings to `disk+path`; keep the URL column as a fallback for one release.
- **Acceptance:** upload with EXIF GPS returns a photo whose EXIF has no GPS; oversized/invalid files rejected with 422; pending photo invisible to others.

### Phase 3 — Discovery, swiping, matching (L)

- [ ] Geo: `latitude/longitude` set from device (app sends rounded coordinates), `geohash` for fast bucketing, `max_distance_km` preference.
- [ ] Ranking: distance → mutual-preference match → recency of activity → profile completeness. Start with a simple score, keep it in one `DiscoveryService` class.
- [ ] Cursor pagination on `/discover` (`next_cursor`), so the deck refills without duplicates.
- [ ] Query hygiene: `whereKeyNot`, `whereNotIn` replaced with a `NOT EXISTS` subquery on `swipes` at scale; cache the exclusion set per user for 60s.
- [ ] Super-like: real meaning (priority delivery) + 1/day free quota, resets at midnight UTC.
- [ ] Rewind/undo: one free per day, only the most recent swipe, 24h window.
- [ ] Unmatch: deletes match, hides conversation, prevents re-matching unless both re-swipe (decide: default = allowed).
- [ ] Policies (`SwipePolicy`, `MatchPolicy`) replace ad-hoc `abort_unless`.
- **Acceptance:** 10k seeded users return a page in <150 ms on MySQL 8; two users 5,000 km apart never appear when max distance is 50 km; undo restores the card and the swipe row is gone.

### Phase 4 — Chat & realtime (L)

- [ ] `conversations` created automatically with a match; `messages` with soft delete.
- [ ] REST send/read with optimistic UI support; `last_message_at` for inbox ordering.
- [x] Realtime via **Ably** (Laravel's built-in `ably` broadcaster): one private channel per person, `private:user.{id}`; the app gets a subscribe-only token for its own channel from `POST /realtime/token`. *(Chosen over self-hosted Reverb: no socket server to run; Ably's free tier covers early usage.)*
- [ ] Read receipts, typing indicator (ephemeral, not persisted), unread counts per conversation.
- [ ] Message rules: max 2,000 chars, rate limit 20/min per user, no links until verified? (decide), block sends if a block exists.
- [ ] Media messages arrive with Phase 2 pipeline (reuse moderation).
- [ ] Retention: messages deleted with the conversation on unmatch/account deletion.
- **Acceptance:** message delivered to the other device in <1s over websocket; blocked pair cannot send; unread badge matches DB.

### Phase 5 — Safety & moderation (L) — **launch blocker**

- [ ] Blocks: hides both directions from discovery, matches, chat; silently ends conversation.
- [ ] Reports: reasons enum (harassment, spam, fake profile, nudity, underage, other) + free text; auto-hide reported photo pending review; 3 open reports → shadowban (visible to no one) until reviewed.
- [ ] Admin surface: minimal `/admin` (Filament is the cheapest path) listing reports, photos pending review, ban/unban. Protect with a separate guard + 2FA.
- [ ] Age verification: 18+ date check already exists; add "confirm you are 18+" consent record at signup, and a report path for suspected minors with immediate suspension.
- [ ] Content filtering in chat: profanity/contact-info/URL heuristics, warn then throttle.
- [ ] Audit log for every moderation action (`moderation_actions`).
- [ ] Rate limits: swipes 500/day, photos 20/day, reports 10/day, messages per Phase 4.
- **Acceptance:** reporting a profile hides it from the reporter instantly; moderator action is logged with actor, target, reason, timestamp; an underage report suspends the account within one request.

### Phase 6 — Notifications (M)

- [ ] `push_tokens` + Expo Push API integration (`expo-notifications` client side). Free tier is sufficient.
- [ ] Triggers: new match, new message (batched if >1 in 5 min), "someone liked you" is deliberately **not** sent (it's a paywall-style dark pattern).
- [ ] Respect quiet hours from device timezone; per-type preferences table.
- [ ] Email: verification, password reset, match digest (weekly, opt-in). Use a free-tier transactional provider.
- [ ] In-app notification list mirrors push (`/notifications`).
- [ ] Idempotency: one push per event via queued job with unique key.
- **Acceptance:** disabling message pushes in settings stops them within one request; duplicate jobs never double-send.

### Phase 7 — Scale & performance (L)

- [ ] Standardise on MySQL 8 in every environment, same major version locally, in CI, staging and production.
- [ ] Use MySQL native types where they help: `JSON` for interests/prompts, `POINT SRID 4326` + `SPATIAL INDEX` for coordinates (or a `geohash` prefix column if spatial indexes prove slower), `ST_Distance_Sphere` for distance math.
- [ ] Redis for cache, sessions (not needed for tokens), queues, and the exclusion set.
- [ ] Queue workers for: photos, moderation, push, digests, account purge. `queue:work --tries=3` under supervisor.
- [ ] Horizon for queue visibility (free).
- [ ] Kill N+1s: eager-load `photos` everywhere it's serialized (already done in discover/matches); add `Model::preventLazyLoading()` in non-production.
- [ ] Response caching for static-ish resources; ETags for profile.
- [ ] API versioning (`/api/v2`) before the first breaking change; keep v1 for 90 days.
- [ ] Load test with k6: 1k concurrent swipes/min, p95 < 300 ms.
- **Acceptance:** load test meets budget; `preventLazyLoading` throws nothing in test suite.

### Phase 8 — Observability, CI/CD, infra (M)

- [ ] GitHub Actions: `composer install`, `php artisan test`, `composer audit`, `pint --test`.
- [ ] Laravel Pint + a `pint.json` preset (keep diffs small, consistent style).
- [ ] Static analysis: Larastan level 5+ on `app/`.
- [ ] Sentry (free tier) for exceptions; structured JSON logs with request id.
- [ ] Laravel Pulse or simple `/up` + DB/Redis checks for health; uptime monitor.
- [ ] Deploy target: single small VPS + Forge/Ploi-style script, or Fly.io/Railway. Must run: `migrate --force`, `config:cache`, `route:cache`, `queue:restart`, `storage:link`.
- [ ] Nightly `spatie/laravel-backup` to S3-compatible storage; **restore drill once per quarter**.
- [ ] Secrets in environment, never in repo; `.env` gitignored (already).
- **Acceptance:** a red test blocks merge; a forced 500 lands in Sentry with request id; a restored backup boots the app.

### Phase 9 — Compliance & legal (M) — **launch blocker**

- [ ] Privacy policy + Terms of Service pages (public URLs required by both app stores).
- [ ] Consent records for ToS and 18+ at signup (`consents` table, versioned).
- [ ] GDPR/CCPA: data export (`GET /account/export`, JSON zip) and hard delete within 30 days; document retention per table.
- [ ] Location handling: rounded coordinates (3 decimal places ≈ 100 m), never return another user's exact coordinates — only `distance_km`.
- [ ] Data minimization: no contacts upload, no ad IDs, no device fingerprinting.
- [ ] Apple App Store: UGC apps need block/report, moderation, and a EULA link — Phase 5 covers the mechanics.
- [ ] Google Play: Data safety form + "Dating" declaration; 18+ rating.
- [ ] Incident response: breach notification runbook (72h GDPR).
- **Acceptance:** export returns everything tied to the user; delete leaves only anonymized moderation/audit records required by law.

### Phase 10 — Developer experience & docs (S, continuous)

- [ ] OpenAPI 3.1 spec generated from routes (`dedoc/scramble` is the low-effort option) served at `/docs/api`.
- [ ] Postman/Insomnia collection linked from README.
- [ ] `ARCHITECTURE.md` for anything non-obvious (ranking, matching, moderation states).
- [ ] Changelog per release.

## 7. Testing strategy

| Layer | Tool | What |
| --- | --- | --- |
| Unit | PHPUnit | Services (ranking, moderation scoring), value objects |
| Feature | PHPUnit + `RefreshDatabase` against a dedicated MySQL test database | Every endpoint: happy path, validation, 401/403, throttling |
| Contract | Snapshot of `UserResource`/`MatchResource` JSON | Guarantees app keys don't silently break |
| Load | k6 | Swipe + discover budgets |
| Security | `composer audit`, OWASP checklist review | Dependencies, IDOR, mass assignment, token leakage |

Mandatory cases per new endpoint: unauthenticated → 401; someone else's resource → 403/404; invalid payload → 422; happy path → exact JSON shape.

## 8. Definition of Done (every PR)

1. Route + controller + resource, consistent with §3.
2. Feature tests cover happy, invalid, unauthorized.
3. No N+1 introduced (eager load anything serialized).
4. Rate limit considered and applied where abuse is plausible.
5. Docs/OpenAPI updated.
6. `php artisan test` and `pint --test` green.
7. Privacy check: does this expose another user's email, exact coordinates, or token? If yes, stop.

## 9. Risks & open decisions

| Risk / decision | Impact | Mitigation |
| --- | --- | --- |
| Laravel 11 EOL + disabled advisory block | Unpatched CVEs | Upgrade to 12 before public launch (§10); treat as Phase 0 blocker for production |
| No chat moderation | Store rejection, abuse | Phase 5 content filter + report path before launch |
| Dev/prod database drift | Parity bugs that only appear in production | MySQL 8 everywhere from Phase 0, same minor version in CI |
| Ably free-tier limits (connections / messages per month) | Live chat degrades | Sockets close in the background; the app falls back to polling if Ably refuses; self-hosted Reverb remains an option (same events) |
| Unmatch re-match policy | User expectation | Default: allowed only if both swipe again; document |
| Distance precision | Safety (doxxing) | 3-decimal rounding + `distance_km` only |
| Super-like quota | Could feel paywalled | 1/day free, no purchase option, ever |

## 10. Framework version

Laravel 11 security support ended March 2026. `backend/composer.json` currently sets
`policy.advisories.block: false` so the install succeeded — this is a deliberate, temporary
exception at the user's request.

**Required before production:**
1. `composer require laravel/framework:^12.0` and re-run the suite.
2. Delete the `policy` entry so advisories block again.
3. Re-audit Sanctum/serialization changes between majors.

## 11. Environment matrix

| Setting | Local | Staging | Production |
| --- | --- | --- | --- |
| `APP_ENV` | local | staging | production |
| `APP_DEBUG` | true | false | false |
| DB | MySQL 8 (local) | MySQL 8 | MySQL 8 (managed) |
| Cache/Queue | database | Redis | Redis |
| Mail | log | mailpit | transactional provider |
| Files | public disk | S3 | S3 + CDN |
| Realtime | Ably (dev app key) | Ably | Ably (separate production app + key) |

## 12. Implementation status (2026-11-30)

67 feature tests passing (`php artisan test`), Pint clean. Endpoint reference: `API.md`.

| Phase | Status | Notes |
| --- | --- | --- |
| 0 Hygiene | Mostly done | `DemoSeeder` split (no fakes in production), `.env.production.example`, JSON errors everywhere, CI workflow. **Not done:** MySQL switch (code is DB-agnostic, local still SQLite), advisory blocking (blocked on Laravel 12 upgrade). |
| 1 Accounts | Done | 6-digit email code (instead of signed URL — better on mobile), password reset (token + deep link, signs out all devices), 30-day token expiry, `Password::defaults` (+ HIBP in production), per-email+IP login throttling, soft delete + 30-day purge, `last_login_at`, `must_verify_email`. **Not done:** token abilities/scopes. |
| 2 Photos | Done | Multipart upload, GD re-encode (EXIF/GPS stripped, orientation baked in), 3 sizes, placeholder colour, max 6, reorder, pending/approved/rejected, signed day-stable URLs. Moderation is auto-approve or human queue — **no NSFW scorer yet**. |
| 3 Discovery | Done | Rounded coordinates, bounding box + haversine, `DiscoveryService` ranking, keyset cursor, `NOT EXISTS` swipe exclusion, mutual age/gender prefs, super-like (1/day, priority), rewind (1/day, 24 h), unmatch (both become passes), policies. Not yet load-tested at 10k users. |
| 4 Chat | Done (live) | Conversations, idempotent `client_id`, history/poll paging, read receipts, typing (cache, 5 s), unread counts, 2,000-char + 20/min limits, block check. Live over **Ably**: `message.sent`, `user.typing`, `messages.read`, `match.created`, `match.removed` on `private:user.{id}`; `POST /realtime/token` issues subscribe-only tokens. Without `ABLY_KEY` the API runs normally and the app polls. |
| 5 Safety | Done (API) | Blocks, reports with evidence snapshots, auto-block on report, underage → instant suspension, 3 reports → shadowban, admin API + `moderation_actions` audit, content filter (warn then throttle), rate limits. **No admin web UI / 2FA** (API-only by request). |
| 6 Notifications | Done | `push_tokens`, Expo Push channel with dead-token pruning, match + message notifications (5-min batching), quiet hours, per-type prefs, `/notifications`. Weekly email digest not built. |
| 7 Scale | Partial | Interests/prompts/job title shipped. Redis, Horizon, `/v2`, k6, `preventLazyLoading` not done. |
| 8 Infra | Partial | CI + Pint. Sentry, Larastan, backups not done. |
| 9 Compliance | Done (API) | Versioned consents, `/account/export`, deletion, location rounding, `/legal/{doc}` templates (need legal review). |
| 10 Docs | Partial | `API.md` written by hand; no generated OpenAPI yet. |
