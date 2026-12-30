# Google Play: applying for production access

**Granted 2026-12-17** (e-mail to Jan in the afternoon, less than a day after applying). **The first public release was sent to
Google on 2026-12-17 at 18:09 Prague** with Jan's OK: **1.2.0, build 1577**, 177 countries + rest of world, full rollout, and the Play icon
with the Santa hat. Google approved it in under 24 minutes: **public since 2026-12-17, before 18:33 Prague** (store page checked in us, cz, de, jp).

- Build 1577 = the testers' build 1539 (`5686477de`) + the Christmas icon, from the release branch `android-1-2-0-santa` (never merged).
  Build 1496 (1.1.0 with the hat, branch `android-1-1-0-santa`) is on the internal track only and is not used.
- The store icon: "do not label" in Google's question about AI-made pictures was Jan's decision (own logo, the hat drawn in code).
- **Switched on on lily the same evening**: `APP_PUBLIC_SINCE_ANDROID=2026-12-17`, `STREAK_WIDGET_PUBLIC=1` and
  `STORE_BILLING_DISCOUNTS_ANDROID=5,10,15,20`; `/get-app` leads to Google Play, the App Store or (on a computer) the app page.
- **With 1.5.0 the hat ends** (in main since 2026-12-30): both apps have the normal icon again; still by hand with the release: the normal Play icon
  (`android/fastlane/metadata/android/en-US/images/icon.png`; the old one is still in the Console's asset library).
- An upload through the Play API (a test build, store listings) also sends every change waiting in the Console's overview - look there first.

## The application (history)

**Applied 2026-12-16 at 20:38 Prague** (Jan's OK: 2026-12-15), with the answers below word for word; the Console shows "Máme vaši
žádost o produkční přístup". Google answers the account owner by e-mail, usually within 7 days. Access is only a permission: nothing is
published by it. The Android release follows when access is granted **and** Jan says so. Until the answer arrives keep the closed test
running and remove nobody from the tester list. If Google refuses, its e-mail says what is missing; the answers here are the starting point
for the next application.

The form asks the questions below ([Play Console help](https://support.google.com/googleplay/android-developer/answer/14151465)); the wording may
differ. Every answer is under 300 characters, in case the fields are short.
The tester numbers are those of 2026-12-16 (activity by day: `/admin/apps`).

## 1. The closed test

**How did you recruit users for your closed test? (friends and family, a paid provider?)** - 300 characters, seen in the Console
2026-12-14

> We asked the community of our own website, MySpeedPuzzling.com. Its users offered to help and got an e-mail with the link to join
> the test; we stopped accepting offers after 40 testers. All are volunteers from several countries. Nobody was paid, no testing provider.

**How easy was it to recruit testers?** → *Easy* (the website's players volunteered).

**How did testers engage with the app?**

> More than 40 players of our website tested the app, 23 to 32 of them every day since 2 December. They used it like real users: logging solve times, the
> stopwatch, photos, their puzzle collection, statistics, comments and notifications. This matches how players use our website.

**Summary of the feedback, and how it was collected**

> Testers wrote to our support e-mail and through the form in the app. They reported problems with the menu and sharing, side swipes
> that refreshed the page, the camera not opening for photos, and an empty sign-in screen. They also asked for a dark theme.

## 2. The app

**Who is the audience?**

> Adults and teenagers who do jigsaw puzzles as a hobby, from collectors who want their puzzles in order to speed puzzlers who time themselves and
> go to puzzle events. Worldwide, in six languages. Not made for children.

**What value does it give?**

> It keeps a puzzler's collection, wish list, lent puzzles and solve times in one place, shows their progress, predicts how long a puzzle will take
> and finds puzzle events. It is built on 600,000+ real solve times shared by the community.

**Expected installs in the first year** → the lowest range (the website has about 13,000 players, and only a part of them uses Android).

## 3. Ready for production

**What did you change because of the test?**

> We released new builds through the whole test: a new navigation menu, repaired sharing and photo taking, swipes that no longer refresh the page,
> no crash when returning to the app, clearer notification settings, and crash reporting for every release.

**How did you decide it is ready?**

> Testers use the app every day for their real results. The problems they reported and the crashes we saw were fixed in new builds
> during the test. Every change passes automated tests, and crash reporting shows us at once if something new breaks.

## Before the production release

- The listing with its pictures is uploaded (updating-listings.md), the old title "Jigsaw Tracker" is gone.
- Data safety matches `privacy-answers.md`. In-app search history (row S1) was added and sent for review on
  2026-12-14 (Jan's OK). The e-mail address is no longer marked as shared (P4), so the store page
  says that no data is shared with third parties.
- The verified social sign-in callback (`NATIVE_AUTH_HTTPS_CALLBACK_ANDROID`, STATUS.md "MUST before the public launch"): walk on a
  real Android phone, then switch on. Jan 2026-12-17: does **not** block the release (iOS went out the same way), still to do.
- Build: 1495 (commit `2e53c5ecd`, closed test since 2026-12-16) or newer, never 1462 or 1473. First look in Sentry (project
  `android`) for "Page stays empty", a report new in that build: if ordinary pages raise it, fix that before the release.
- Main moves to 1.2.0 (share studio, approved by Jan, merged after 2026-12-17): no Android 1.1.1 build is ever made, its
  Android lines (short profile link, Me menu) ride in 1.2.0. Neither the access request nor the release needs a 1.1.1.
  First 1.2.0 build: 1539 (main 5686477de), closed test since 2026-12-17 00:17 UTC. Jan picked 1.2.0 on 2026-12-17.
- Sentry before sending (2026-12-17): no "Page stays empty" at all; in 1495 and 1539 only Google's own review device
  (`os.build` QKR1.191246.002) and Android ending a web view in the background (`webview.did_crash` false).
