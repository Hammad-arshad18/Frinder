# Frinder — a free Tinder-style dating app

**Laravel 11 API** + **React Native (Expo SDK 58)** app.
No paywalls, no paid features, no ads — swiping, matching, chat and profiles are all free.

```
Frinder/
├── backend/   Laravel 11 API — Sanctum auth, profiles, photos, discovery, chat, safety, push
└── mobile/    Expo / React Native app — Expo Router, gesture swipe deck, chat, settings
```

**Docs:** [`backend/API.md`](backend/API.md) (endpoint reference) ·
roadmaps [`backend/plan.md`](backend/plan.md) / [`mobile/plan.md`](mobile/plan.md) (each ends with an implementation-status section).

## What works

**Accounts** — register (18+ check, ToS/privacy/age consent recorded), 6-digit email verification,
login, password reset by deep link (`frinder://reset-password`), tokens stored in the Keychain/Keystore that expire after 30 days,
data export, in-app account deletion (purged after 30 days).

**Profiles** — up to 6 photos (resized on-device, re-encoded server-side with EXIF/GPS stripped, reviewed before others see them),
bio, job, city, interests, prompts, profile-strength meter.

**Discovery** — gesture deck (drag/fling right, left or up) with LIKE/NOPE/SUPER stamps and a 3-card stack.
Ranked by super-liked-you, distance, recent activity and profile completeness. Mutual gender and age preferences, distance radius,
approximate location only (others see "3 km away"). One free super-like and one free rewind per day.

**Filters** — on top of age, distance and who to show: relationship goals, height range, interests, active this week,
has a bio, minimum photos. All free; they shape your deck only, never the Likes list.

**Privacy & security** — incognito (only people you like can see you), hide distance / age / activity, reciprocal read receipts,
notification previews off, profiles can't be read by walking ids. In-app password change, list of signed-in devices with remote
sign-out, email alerts for new devices and password changes, and an app lock (fingerprint, face or passcode).

**Matches & chat** — match celebration, new-matches row, inbox with unread badges, chat with optimistic sends, retry,
typing indicator, read receipts, icebreakers, link/contact-detail safety warnings, unmatch.
Everything in chat is **live over Ably** (messages, typing, "Seen", unmatch, inbox, badge); without an Ably key the app polls.

**Safety** — report (anonymous, also blocks) and block from every card, profile and chat; underage reports suspend instantly;
3 independent reports hide an account until reviewed; suspended/banned screen; moderator API with an audit log.

**Notifications** — Expo push for matches and messages (asked for only after the first match), quiet hours,
per-type toggles, in-app notification list.

## 1. Run the API

The API uses **MySQL from DBngin** (`127.0.0.1:3306`, user `root`, no password, database `frinder`).
Start the "MYSQL 8" server in DBngin, then:

```bash
cd backend
php artisan migrate --seed            # first time: creates the tables and demo people around Lahore
php artisan serve --port=8001
```

For a clean slate with demo data: `php artisan migrate:fresh --seed` (wipes the `frinder` database).
If the database doesn't exist yet: `mysql -uroot -h127.0.0.1 -e "CREATE DATABASE frinder CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"`.

### Live chat (Ably)

1. Create a free app at [ably.com](https://ably.com) and copy an API key with **publish** and **subscribe**.
2. Put it in `backend/.env`:

   ```
   BROADCAST_CONNECTION=ably
   ABLY_KEY=xxxxx.yyyyy:zzzzzzzz
   ```

3. `php artisan config:clear`.

The key stays on the server. The app gets short-lived tokens from `POST /api/realtime/token`, and each token can only
listen to its owner's channel. With `ABLY_KEY` empty everything still works; chat just polls every 3 s.

> Port **8001** is used because port 8000 is already taken by another app on this machine.

Queue worker (push notifications) and scheduler (account purge, token pruning):

```bash
php artisan queue:work
```

```bash
php artisan schedule:work
```

Mail goes to the log locally: verification and reset codes appear in `backend/storage/logs/laravel.log`.

Demo accounts (seeded):

| Account | Login |
| --- | --- |
| Member | `demo@frinder.test` / `password` |
| Moderator | `admin@frinder.test` / `password` |

## 2. Run the mobile app

```bash
cd mobile
npm install
npx expo start
```

Press `i` for the iOS simulator or `a` for the Android emulator. API URL lives in `mobile/.env`:

| Device                  | `EXPO_PUBLIC_API_URL`              |
| ----------------------- | ---------------------------------- |
| iOS simulator           | `http://127.0.0.1:8001/api`        |
| Android emulator        | `http://10.0.2.2:8001/api`         |
| Physical phone          | `http://<your-lan-ip>:8001/api`    |

**Expo Go vs dev build:** everything except push notifications works in Expo Go. Push tokens need a development
build (`npx expo run:ios` / `npx expo run:android`) and an EAS project id. Without them the app runs normally and simply
skips push registration.

**Can't reach the server?** Make sure `php artisan serve --port=8001` is running and the URL in `mobile/.env` matches
your device type (Android emulators can't use `127.0.0.1`).

## Checks

```bash
cd backend && php artisan test && vendor/bin/pint --test
```

Tests use in-memory SQLite by default. To run them on DBngin MySQL (database `frinder_testing`):

```bash
cd backend && DB_CONNECTION=mysql DB_DATABASE=frinder_testing php artisan test
```

```bash
cd mobile && npm run typecheck && npm run lint && npx expo-doctor
```

CI runs both in `.github/workflows/ci.yml`.

## ⚠️ Framework version note

This project is on **Laravel 11 as requested**, which is past its security-support
window (ended March 2026). Composer's advisory block is disabled in
`backend/composer.json` (`policy.advisories.block: false`) to allow the install,
and Laravel 11 currently has unpatched advisories.

Before this touches real users, upgrade: `composer require laravel/framework:^12.0`
and re-enable advisory blocking by removing that policy entry.

## Next steps before launch

1. Add your Ably key (see "Live chat" above); use a separate Ably app and key for production.
2. An NSFW scorer for photo uploads (set `PHOTOS_AUTO_APPROVE=false` in production meanwhile so every upload is reviewed).
3. Add Redis + S3 in production (see `backend/.env.production.example`); MySQL is already the database.
4. EAS project (`eas.json`, project id) for push, builds and OTA updates; real icon and store assets.
5. Legal review of the template Terms / Privacy Policy in `backend/resources/legal/`.
