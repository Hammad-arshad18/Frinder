<div align="center">

<img src="docs/logo.png" width="88" alt="Frinder logo: a white flame on a pink rounded square">

# Frinder

**Dating with nothing locked.**
A free, open-source dating app. Swiping, matching, chat and every filter, with no paywall and no ads.

[![License: MIT](https://img.shields.io/badge/license-MIT-FF5C8A.svg)](LICENSE)
![Laravel 11](https://img.shields.io/badge/Laravel-11-FF2D20?logo=laravel&logoColor=white)
![PHP 8.2+](https://img.shields.io/badge/PHP-8.2%2B-777BB4?logo=php&logoColor=white)
![Expo SDK 58](https://img.shields.io/badge/Expo-SDK%2058-000020?logo=expo&logoColor=white)
![React Native 0.88](https://img.shields.io/badge/React%20Native-0.88-61DAFB?logo=react&logoColor=black)
![TypeScript](https://img.shields.io/badge/TypeScript-6-3178C6?logo=typescript&logoColor=white)

[**Website**](https://fearless-yellow-pigeon-99.hostingersite.com/) ·
[**Download for Android**](https://fearless-yellow-pigeon-99.hostingersite.com/downloads/Frinder-1.0.0.apk) ·
[**Releases**](https://github.com/Hammad-arshad18/Frinder/releases) ·
[**API reference**](backend/API.md)

<img src="docs/homepage.png" width="100%" alt="The Frinder homepage: the headline 'Dating with nothing locked.', a Download for Android button, and a profile card with LIKE and SUPER stickers">

</div>

---

## Contents

- [Why Frinder](#why-frinder)
- [Features](#features)
- [Tech stack](#tech-stack)
- [Project layout](#project-layout)
- [Getting started](#getting-started)
- [Tests](#tests)
- [Building the Android app](#building-the-android-app)
- [Deploying the API](#deploying-the-api)
- [Before a public launch](#before-a-public-launch)
- [Contributing](#contributing)
- [License](#license)

## Why Frinder

Most dating apps hide the useful parts behind a subscription: who liked you, filters, rewinds, super likes.
Frinder gives all of it to everyone. There are no paid tiers in the code, and the Terms of Service promise
there never will be.

## Features

<table>
<tr>
<td width="50%" valign="top">

### Discover
- Gesture swipe deck: drag or fling right, left or up, with **LIKE / NOPE / SUPER** stamps
- Ranked by who super-liked you, distance, recent activity and profile completeness
- Mutual gender and age preferences, distance radius
- Approximate location only: others see "3 km away", never your position
- One free super like and one free rewind every day

</td>
<td width="50%" valign="top">

### Filter, all free
- Age, distance and who to show
- Relationship goals, height range, interests
- Active this week, has a bio, minimum photos
- Filters shape your deck only, never your Likes list
- **See who likes you**, with no blur and no upsell

</td>
</tr>
<tr>
<td valign="top">

### Match and chat
- Match celebration, new-matches row, inbox with unread badges
- Optimistic sends with retry, typing indicator, read receipts
- Icebreakers, and warnings when a message contains links or contact details
- **Live over [Ably](https://ably.com)**: messages, typing, "Seen", unmatch, badges
- Falls back to polling when no Ably key is set

</td>
<td valign="top">

### Profiles
- Up to 6 photos: resized on the phone, re-encoded on the server with EXIF and GPS removed
- Every photo is reviewed before other people can see it
- Bio, job, city, interests and prompts
- Profile-strength meter

</td>
</tr>
<tr>
<td valign="top">

### Accounts and privacy
- Sign-up with an 18+ check and recorded consent to the Terms, Privacy Policy and age requirement
- **Email verification is required** before the app opens (6-digit code)
- Password reset by deep link, tokens in the Keychain / Keystore that expire after 30 days
- Incognito mode; hide distance, age or activity; reciprocal read receipts
- Signed-in devices with remote sign-out, new-device email alerts, app lock (fingerprint, face or passcode)
- Data export and in-app account deletion (purged after 30 days)

</td>
<td valign="top">

### Safety
- Report (anonymous, and it also blocks) and block from every card, profile and chat
- Reports of an underage user suspend the account instantly
- 3 independent reports hide an account until a moderator reviews it
- Suspended / banned screen, moderator API with an audit log
- Push for matches and messages, quiet hours, per-type toggles, in-app notification list

</td>
</tr>
</table>

## Tech stack

| | |
| --- | --- |
| **API** | Laravel 11, PHP 8.2+, Sanctum tokens, MySQL / MariaDB, database or Redis queues |
| **Realtime** | Ably (short-lived tokens scoped to the user's own channel), polling fallback |
| **Mobile** | Expo SDK 58, React Native 0.88, React 19, Expo Router, Reanimated 4, Gesture Handler, TypeScript |
| **Push** | Expo push notifications, sent from the queue |
| **Website** | Blade views served by the API: homepage, download page and legal pages |
| **Releases** | GitHub Actions builds the Android APK and publishes a release when an app change is merged |

## Project layout

```
Frinder/
├── backend/                  Laravel 11 API and website
│   ├── app/Http/Controllers/
│   │   ├── Api/              auth, profile, photos, discovery, swipes, likes, matches, chat, safety, admin
│   │   └── SiteController    homepage and /legal pages
│   ├── resources/legal/      Terms, Privacy, Guidelines, Safety tips (Markdown, shown in the app and on the web)
│   ├── resources/views/site/ the homepage
│   ├── tests/                150 feature and unit tests
│   └── API.md                endpoint reference
├── mobile/                   Expo / React Native app
│   └── src/
│       ├── app/              screens (Expo Router): auth, tabs, chat, filters, settings, security, ...
│       ├── components/       SwipeDeck, ProfileCard, MatchModal, SafetySheet, ...
│       ├── context/          auth, realtime, app lock, activity
│       └── api/              typed API client
├── docs/                     images for this README
└── .github/workflows/release-app.yml
```

Roadmaps with implementation status: [`backend/plan.md`](backend/plan.md) and [`mobile/plan.md`](mobile/plan.md).

## Getting started

### Prerequisites

- PHP 8.2+ with `gd`, `exif`, `intl`, `pdo_mysql` and Composer
- MySQL 8 or MariaDB (locally, [DBngin](https://dbngin.com) works well)
- Node 22 and npm
- Android Studio (emulator) or Xcode (iOS simulator), or the Expo Go app on a phone

### 1. Run the API

```bash
cd backend
composer install
cp .env.example .env
php artisan key:generate
```

Create the database (DBngin defaults: `127.0.0.1:3306`, user `root`, no password):

```bash
mysql -uroot -h127.0.0.1 -e "CREATE DATABASE frinder CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
```

Then migrate, seed demo people and start the server:

```bash
php artisan migrate --seed
php artisan serve --port=8001
```

In two more terminals, run the queue worker (push and mail) and the scheduler (account purge, token pruning):

```bash
php artisan queue:work
```

```bash
php artisan schedule:work
```

Locally, mail goes to the log, so verification and reset codes appear in `backend/storage/logs/laravel.log`.

**Demo accounts** (from the seeder):

| Account | Email | Password |
| --- | --- | --- |
| Member | `demo@frinder.test` | `password` |
| Moderator | `admin@frinder.test` | `password` |

`php artisan migrate:fresh --seed` resets the database to the demo data. It wipes everything in it.

<details>
<summary><b>Optional: live chat with Ably</b></summary>

1. Create a free app at [ably.com](https://ably.com) and copy an API key with **publish** and **subscribe**.
2. Add it to `backend/.env`:

   ```
   BROADCAST_CONNECTION=ably
   ABLY_KEY=xxxxx.yyyyy:zzzzzzzz
   ```

3. Run `php artisan config:clear`.

The key stays on the server. The app gets short-lived tokens from `POST /api/realtime/token`, and each token can only
listen to its owner's channel. Without a key everything still works, and chat polls every 3 seconds.

</details>

### 2. Run the mobile app

```bash
cd mobile
npm install
cp .env.example .env
npx expo start
```

Press `a` for the Android emulator or `i` for the iOS simulator. Point the app at your API in `mobile/.env`:

| Device | `EXPO_PUBLIC_API_URL` |
| --- | --- |
| iOS simulator | `http://127.0.0.1:8001/api` |
| Android emulator | `http://10.0.2.2:8001/api` |
| Physical phone | `http://<your-lan-ip>:8001/api` |
| Live server | `https://fearless-yellow-pigeon-99.hostingersite.com/api` |

Everything except push notifications works in Expo Go. Push needs a development build
(`npx expo run:android` / `npx expo run:ios`) and an EAS project id; without them the app skips push registration.

**Can't reach the server?** Check that `php artisan serve --port=8001` is running and that the URL matches your device:
Android emulators can't use `127.0.0.1`.

## Tests

```bash
cd backend && php artisan test && vendor/bin/pint --test
```

```bash
cd mobile && npm run typecheck && npm run lint && npx expo-doctor
```

Backend tests use in-memory SQLite by default. To run them against MySQL, create a `frinder_testing` database and run:

```bash
cd backend && DB_CONNECTION=mysql DB_DATABASE=frinder_testing php artisan test
```

Nothing runs these automatically, so run them before opening a pull request.

## Building the Android app

Merging a branch that changes anything under `mobile/` (other than Markdown) makes
[GitHub Actions](.github/workflows/release-app.yml) build the APK and publish it as a release named after the version
in `mobile/app.json`. The build stops straight away if that version already has a release, so every app change comes
with a version bump in `mobile/app.json` and `mobile/package.json`:

| Change | Bump | Example |
| --- | --- | --- |
| Small fix | patch | 1.0.0 → 1.0.1 |
| Medium change | minor | 1.0.0 → 1.1.0 |
| Major change | major | 1.0.0 → 2.0.0 |

Android's `versionCode` is worked out from the version during the build (1.0.1 becomes 10001), so there is no second
number to maintain.

To build the same APK on your own machine:

```bash
cd mobile
npx expo prebuild --platform android --clean --no-install
cd android && ./gradlew assembleRelease -PreactNativeArchitectures=arm64-v8a,armeabi-v7a,x86_64
```

The APK lands in `mobile/android/app/build/outputs/apk/release/`. `expo prebuild` rewrites the `android` and `ios`
scripts in `package.json`, so restore them to `expo start --android` / `expo start --ios` afterwards.

Builds are published on the [Releases](https://github.com/Hammad-arshad18/Frinder/releases) page and on the website.
The website copy is separate: to offer a new version there, bump `frinder.android` in `backend/config/frinder.php` and
upload the APK to `public/downloads/`.
The homepage picks up the new version and file size automatically.

## Deploying the API

The API runs on ordinary PHP hosting; the live copy runs on shared hosting with no Redis and no SSH.

1. Copy `backend/.env.production.example` to `.env` on the server and fill in the database, mail and `APP_KEY`.
2. `composer install --no-dev --optimize-autoloader`, then `php artisan migrate --force`.
3. Serve `backend/public` as the web root, and run `php artisan storage:link`.
4. Cache everything: `php artisan config:cache route:cache view:cache event:cache`. Re-run `config:cache` after any `.env` change.
5. Add two cron jobs, both every minute:
   - `php artisan schedule:run`
   - `php artisan queue:work database --stop-when-empty --max-time=55 --tries=3`

For mail on Laravel 11, use `MAIL_SCHEME=smtp` with port 587 (STARTTLS); `MAIL_ENCRYPTION` is ignored.

## Before a public launch

- [ ] **Upgrade to Laravel 12.** Laravel 11's security support ended in March 2026, so Composer's advisory blocking is
      turned off in `backend/composer.json` (`policy.advisories.block: false`). Run `composer require laravel/framework:^12.0`
      and remove that policy entry.
- [ ] **Release signing.** The current APK is signed with the debug key, which is fine for sideloading but not for Google Play.
- [ ] **Push notifications:** an EAS project id and Firebase (FCM) credentials.
- [ ] **Ably key** for live chat, with a separate Ably app for production.
- [ ] **Automatic photo screening** (an NSFW scorer). Until then keep `PHOTOS_AUTO_APPROVE=false` so every upload is reviewed.
- [ ] **Legal review** of the template Terms and Privacy Policy in `backend/resources/legal/`.
- [ ] Redis and S3 for larger deployments (see `backend/.env.production.example`).

## Contributing

Issues and pull requests are welcome.

1. Fork the repo and create a branch from `main`.
2. Keep the backend green: `php artisan test` and `vendor/bin/pint --test`.
3. Keep the app green: `npm run typecheck` and `npm run lint`.
4. Open a pull request that says what changed and why.

One rule for features: **nothing goes behind a paywall.** Frinder stays free for everyone.

## License

Frinder is released under the [MIT License](LICENSE).

It includes third-party work under its own licenses:
[Bricolage Grotesque](backend/public/fonts/OFL.txt) (SIL Open Font License 1.1),
[Ionicons](https://github.com/ionic-team/ionicons) for the flame mark (MIT),
and the [Expo](https://expo.dev) and [Laravel](https://laravel.com) frameworks (MIT).
