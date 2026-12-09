# Crash, hang and freeze reporting in the apps (#708)

**Decided 2026-12-09 (Jan)**: "we must know about crashes and debug info to fix it without users letting us know".
This reverses V1-PLAN decision #8 ("no Sentry SDK in the shells for v1"). Why: a tester reported that the Android app
"sometimes freezes", and the first real crash (#707) was found only by opening Play Console by hand. Play vitals only
sees users who share diagnostics with Google, it lags about a day, and it gives a bare stack trace. Xcode Organizer is
similar. A blank or stuck screen is not a crash at all, so no console reports it.

## Where it goes

| | Sentry project | DSN |
|---|---|---|
| Android | `speedpuzzling/android` (created 2026-12-09) | `https://9401c4f153ed034a0484350b24fcd6c5@o4506172941991936.ingest.us.sentry.io/4512572737912832` |
| iOS | `speedpuzzling/ios` (created 2026-12-09) | `https://6d5ccab6e6602b1dabe7db3035f8bee0@o4506172941991936.ingest.us.sentry.io/4512572738109440` |

These are separate from the `web` project, so a crash wave in an app never eats the web's 1,000 events/hour, and each
platform gets its own issues, alerts and symbolication. A DSN of a mobile app is public by nature: it is inside every
binary. It only lets someone send events, it cannot read anything. So it lives in the build configuration (release
builds only), not in a secret.

## What every app event carries

- **release** = the SDK's default `<bundle id>@<version>+<build>` (e.g. `com.myspeedpuzzling.app@1.0.0+1327`), so it
  matches the build number shown at the bottom of the menu.
- **environment**: `production` (a release build against myspeedpuzzling.com) or `sandbox` (a build whose base URL is
  sandbox.myspeedpuzzling.com). Debug builds send nothing (no DSN) unless a developer passes one for a test.
- **tags**: `app.platform` (`android` / `ios`) and `app.build` (the build number), the same names the server's
  `NativeAppSentryTagger` puts on web events from the apps. A crash and the server errors around it then line up.
- **No personal data**: `sendDefaultPii` off, never the player's account, e-mail, name or IP on an event. The SDK's
  **random installation id** stays (the id it creates at first start, not the account and not an advertising id): it is
  what lets Sentry count "users affected" and crash-free users, so an alert can say a crash hits many people. Both stores
  already declare a device/installation id, and it is never joined with the account. No IP: the project setting
  "Prevent storing of IP addresses" is on in both projects. No screenshots, no view hierarchy, no session replay (the
  pages show other players' data), no tracing or profiling (not needed to fix crashes; may come later).
- **Rate limit**: 300 events per hour per DSN key (set 2026-12-09), so a crash loop or someone sending junk with the
  public key never eats the organisation's quota.
- **One sanitizer** for everything that leaves the app (`beforeBreadcrumb` + `beforeSend`): any URL or path in a
  breadcrumb, a message, an exception value or a tag is reduced to its **path template** (allowlist: only a path of
  known shape survives - no host, no query, no fragment; UUIDs, numbers, tokens and codes become `:id`). The SDKs' own
  **network (HTTP) breadcrumbs are off** (they would carry full URLs, e.g. `/native/browser/t/{ticket}`,
  `/native-auth?token=`). Unit-tested on both platforms with the dangerous inputs (tickets, sign-in tokens, push
  tokens, `?return=`, e-mail addresses).
- **Breadcrumbs** (the trail that makes a crash debuggable), from the shell itself:
  - visits: proposed, started, rendered, completed, failed (with the error kind and HTTP status), dropped by
    `RouteWhenReady` (Android). Every location is reduced to its **path template**: no host, no query, no fragment,
    UUIDs and numbers replaced with `:id` (e.g. `/en/puzzle/:id`). Never a full URL.
  - tab selected, tab started over, sheet / modal opened and closed, app to background / foreground, memory warnings
    (the SDKs add lifecycle and memory breadcrumbs themselves).
  - bridge messages: component and event name only, never their data.
  - the WebView's render process gone (Android) / web content process terminated (iOS).

## What is reported

| Kind | Android | iOS |
|---|---|---|
| Crashes | Java/Kotlin uncaught exceptions + NDK native crashes | signals, Mach exceptions, uncaught NSExceptions |
| Not responding | ANR (main thread blocked 5 s) | app hangs (main thread blocked 2 s) and watchdog terminations |
| Out of memory | (the system's low-memory kill is not a crash; breadcrumbs only) | out-of-memory terminations |
| **Stuck screen** | our watchdog (below) | our watchdog (below) |
| WebView died | render process gone → event + the existing recovery | web content process terminated → event + the existing recovery |

### Stuck screen watchdog (our own, both apps)

A web screen that is **in front** and has **no rendered page** after **15 s** (counted only while the app is in the
foreground; a hidden app pauses it) sends one Sentry event `Screen stuck without a page` (level warning) with:
the screen's path template, how it got there (visit proposed / started / never started), seconds waited, whether the
WebView is attached to this screen, the session's ready state, and the breadcrumbs. Fingerprint
`["screen-stuck", <path template>]`, at most one event per screen instance. A rendered page, an error screen (which
already has its own visit-error beacon) or leaving the screen clears it. This catches the blank tab that caused the
2026-12-09 reports (a screen that never got a visit at all) and any future visit that hangs.

## Symbols (readable stack traces)

- Android: R8 mapping uploaded by the Sentry Gradle plugin in the signed release job (`android.yml`), with
  `SENTRY_AUTH_TOKEN` (repo secret). Without the token (local builds, PRs) nothing is uploaded and the build still
  works.
- iOS: the archive's dSYMs uploaded with `sentry-cli debug-files upload` in the TestFlight job (`ios.yml`).

## Store privacy answers

See `store/privacy-answers.md` C11-C12: Apple "Diagnostics - Crash Data" and Google "App info and performance -
Crash logs" become **Yes**, not linked to the user, App functionality. The privacy policy already names Sentry
(Functional Software, Inc., USA) for error reports, so no legal text changes.

## Alerts

Sentry alert rules in both projects: a new issue → e-mail to the team; an issue seen by 5+ users (installations) in an hour → e-mail.

## As built

Filled in per platform by its PR: files, how to send a test event, what was verified.

### Android
(pending)

### iOS
(pending)
