# Store launch plan - reaching the most players

How MySpeedPuzzling goes from the first test build to a launch that puzzlers actually notice. Sources and store rules:
[research/D-store-marketing.md](../research/D-store-marketing.md) (store facts) and
[research/C-store-policy-payments.md](../research/C-store-policy-payments.md) (policy). Listing texts:
`ios/fastlane/metadata/`, `android/fastlane/metadata/android/`; visuals: [storyboard.md](storyboard.md).

## The shape of it

- **Google Play sets the pace.** A personal developer account must run a closed test with **at least 12 testers who
  stay opted in for 14 days in a row**, then apply for production; that review "usually takes seven days or less"
  (research C [G7]). So Android needs about **3-4 weeks** from the first closed-test build.
- **Apple is fast but can bounce.** Apple reviews 50 % of submissions in under 24 hours and 90 % in under 48 (research
  D §8); budget **one
  rejection round** (research C: the no-purchase setup is a medium risk at the first review). Submit iOS so that it is
  approved before Android, then release it by hand on launch day ("Manually release this version").
- **One launch day (L) for both stores.** One message, one newsletter item, one website change. If Apple is still stuck
  in review on L, launch Android alone and add iOS when it lands (a second, smaller wave of posts).
- **Velocity matters in the first days**: installs, ratings and early retention in the first weeks shape how both stores
  rank a new app (research D §10). Concentrate the outreach into L to L+3, not a trickle.

## Timeline

`B` = the day the first Android build is uploaded to the closed-test track. Day counts are calendar days.

| When | What | Who |
|---|---|---|
| B-14 to B-1 | **Recruit 18-20 Android testers** (aim above 12: some drop out, and the rule needs 12 "opted in continuously for the preceding 14 days" [research C G7] - a drop below 12 most likely restarts the count (unconfirmed)). Channels: the Instagram Story (drafted separately), personal messages to known active Android players, puzzling Discord servers and Facebook groups (posts below). Testers join a **Google Group** that is set as the closed test's tester list - they join themselves, so no e-mail addresses are collected by hand and none are ever written into the repo. | Jan |
| B-7 | Play listing complete in the console (title, short/full description, icon, feature graphic, 2+ screenshots - the English set is enough for the test), Data safety, content rating, privacy policy URL, app access instructions (demo account). Play Console's dashboard lists these as set-up tasks before a first release (unconfirmed that every one blocks a closed test - do them anyway, they are needed for production). Texts: this folder. | Jan + agent |
| **B** | Upload the build to the closed track; post the opt-in link in the Google Group with the "what to try" list below. | Jan |
| B+1 | Play Console → Testing → Closed testing: check that **≥ 12 testers have opted in** (the 14 days are counted while 12 are opted in, so in practice from the day the 12th joins - unconfirmed how Play counts a mid-test dip). Nudge whoever signed up but did not opt in. | Jan |
| B+3, B+7, B+11 | Short message to the testers: one thing to try, thanks, "reply here with anything that felt broken". Fix what they find; **ship at least one update during the test** - Google's production application asks what the test changed. | Jan |
| B+12 to B+18 | iOS: TestFlight build to a few iPhone players (external testing needs a short Beta App Review), then **submit for App Review** with the review notes (`ios/fastlane/metadata/review_information/notes.txt`), demo account and "Manually release". | Jan |
| B+14 (earliest; really 14 days after the 12th opt-in) | **Apply for production** in the Play Console. Answer the questions about the test honestly: how testers were recruited, how many were active, what feedback came in and what changed. | Jan |
| B+15 to B+21 | Review of the **production-access application** ("usually takes seven days or less", research D §8 [S24]). Meanwhile: final screenshots in all 6 locales, the website changes ready behind `is_web()` and a store-URL config value, the launch posts scheduled. | Jan + agents |
| P (access granted) to P+7 | Create the production release with the same build and roll it out; it goes through Play's **app review** once more - its duration for a first production release is not documented (unconfirmed; plan up to a week). Submit iOS so its approval lands in this window. | Jan |
| **L** (both approved; aim for a Tuesday or Wednesday morning Prague time - a quiet time for the site, and the weekend's puzzling traffic comes after any first-day fixes) | Release iOS by hand, publish Android to production (100 % rollout - there is nothing to stage for a webview shell whose content ships from the server). Website: switch on the app badges and the Smart App Banner (below). Post everywhere (below). | Jan |
| L to L+3 | Answer every review and every comment. Watch crashes/ANRs and the store consoles daily. | Jan |
| L+2 to L+5 | Newsletter: the app is the lead item of the next monthly issue (pick L so that the monthly issue goes out a few days after it). | Jan |
| L+7 to L+14 | First update with fixes and real release notes. Second wave: post results/screenshots from players, a "how to add your times in the app" Story. | Jan |
| L+30 | Review the numbers (below) and decide on the next steps: keywords, screenshots order, the review prompt. | Jan + agent |

### "What to try" list for testers (send with the opt-in link)

1. Open the app without signing in: browse puzzles, open a puzzle you know, look at the leaderboards and events.
2. Sign in with your usual e-mail and password (Google/Apple/Microsoft/Facebook sign-in may not work in the test app yet).
3. Add a time - with the stopwatch or one you measured - with a photo.
4. Check your profile and the Community tab.
5. Anything that feels like "this is just a website", slow, or broken: write it in the group or use Send feedback.

## Website, only after the apps are live

Linking to your own App Store / Google Play page from your website is ordinary marketing and allowed in both stores
(App Store guideline 3.1.3 restricts what the **app** says about buying, not what the website says about the app).
Use the official badges ("Download on the App Store", "Get it on Google Play"), unmodified, in the user's language.

- **Smart App Banner** (iOS Safari): `<meta name="apple-itunes-app" content="app-id=…">` in `base.html.twig`, web only
  (`is_web()`). Safari shows it only to iPhone visitors who do not have the app.
- **Android**: there is no system banner. A small dismissable hint (`HintType`, the existing hint mechanism) for
  signed-in players on Android Chrome only, once.
- **Badges** on the Puzzle Tracker App page (`/en/puzzle-tracker-app`, which already ranks for "puzzle tracker app" and is
  a natural landing page for the store links), in the footer's "MySpeedPuzzling" column, and on the native welcome
  page's web counterpart if one exists. Never inside the apps (`is_web()`).
- **Switch on the links**: `APP_PUBLIC_SINCE_IOS` / `APP_PUBLIC_SINCE_ANDROID` = that app's launch day (Y-m-d) on lily - the footer's "Get the app", the buttons on
  the Puzzle Tracker App page, `/get-app`, and the statistics on `/admin/apps` start from that day. In every post, mail and
  QR code use `https://myspeedpuzzling.com/get-app?from=newsletter` (`instagram`, `facebook`, `discord`, `event`, `qr`,
  `email`), never a bare store link: the stores then report the installs per place (`docs/features/activity-analytics.md`).
- The **Marketing URL** in App Store Connect points to the Puzzle Tracker App page; once the badges are there, the two
  link each other.

## Posts (English drafts; other locales after Jan's OK)

Tone (Jan, 2026-12-02): **track and community first**, then self-improvement (see your progress, beat your personal
best, compare with others). Rankings and racing never lead - most puzzlers are not fast and should feel the app is
for them. Plain and friendly; no "free", no "best", no ranking claims about the app, no prices. Numbers are the
rounded floors from `tools/store-metadata/numbers.json` (refreshed by `refresh_numbers.py`). The membership is sold
in the apps, but the posts do not advertise it.

### Tester call - Facebook groups / Discord (before B)

> **Android puzzlers wanted for 2 weeks**
>
> We are bringing MySpeedPuzzling to Google Play and need about 20 Android users to test the app for 14 days before it
> can go public. You need an Android phone and a Google account. You join a Google Group, install the test version
> from Google Play and use it the way you use the site: track your puzzles, browse, look at events. Tell us what
> breaks. Interested? Join here: <Google Group link>. Thank you - every tester counts, Google requires 12 who stay for
> the full 14 days.

### iPhone launch, December 2026 (Android follows - use these first)

iOS went out alone on 2026-12-14. Each link counts its own place (`?from=`); on a phone other than an iPhone it opens the
Puzzle Tracker App page, which says the Android app is coming soon. Drafts - Jan approves before anything is posted.

**Instagram (feed)**

> Your puzzles now have an app. 🧩
>
> MySpeedPuzzling Puzzle Tracker is in the App Store for iPhone. Log every puzzle you finish, keep your collection and
> wish list in order, remember who borrowed what, and watch your progress over the year. With a stopwatch, or without
> one - it is for everyone who loves puzzles.
>
> Already with us? Sign in and everything is there.
>
> Android puzzlers: yours is being tested right now and comes next.
>
> Link in bio. If you try it, an honest rating in the App Store helps other puzzlers find us. Thank you!

**Instagram (Story)**: the first App Store picture + "Our iPhone app is here" + link sticker
`https://myspeedpuzzling.com/get-app?from=instagram`

**Facebook**

> MySpeedPuzzling now has an iPhone app! It is the same account and the same puzzles, made for the puzzle table: log a
> finished puzzle in a few taps, see your collection and wish list, keep track of puzzles you lent, and look at your
> year in puzzles. You do not have to be fast, or time yourself at all.
>
> The Android app is in testing and comes next.
>
> https://myspeedpuzzling.com/get-app?from=facebook
>
> We would love to hear what you think, here or as an honest rating in the App Store. It helps other puzzlers find us.

**Discord**

> The MySpeedPuzzling iPhone app is out: https://myspeedpuzzling.com/get-app?from=discord
> Same account as the website. Android is in closed testing and follows. Found a bug or miss something? Reply here or use
> Send feedback in the app.

**Newsletter item**

> **MySpeedPuzzling on your iPhone.** The app is in the App Store. It is the MySpeedPuzzling you know - your puzzles,
> times, collection and the community - with everything one tap away at the puzzle table. Sign in with the account you
> already have. The Android app is being tested and follows. If something does not work the way you expect, reply to this
> e-mail, it reaches us. [Get the app](https://myspeedpuzzling.com/get-app?from=newsletter)

### Launch - Instagram (feed post + Story)

> Track your puzzles. Join the community. MySpeedPuzzling is now in the App Store and on Google Play.
>
> Log every puzzle you solve, time it with the built-in stopwatch, and watch yourself get faster - your times, photos
> and progress in one place. Curious how you compare? Line up your times with friends, or with the fastest puzzlers in
> the world, on the same puzzles.
>
> Already have an account? Just sign in, everything is there.
>
> Link in bio. Tell us what you think - an honest review in the store helps other puzzlers find us.

Story: frame 1 screenshot + "Track your puzzles. Join the community." + link sticker to the Puzzle Tracker App page
(one link that works for both platforms).

### Launch - Facebook groups (only where the group allows it; ask the admins first)

> Hi all - Jan from MySpeedPuzzling here. MySpeedPuzzling now has apps for iPhone and Android. It is the same account
> and the same times, made for the puzzle table: track every puzzle you finish in a few taps, keep the stopwatch one
> tap away, see your progress over time, and check how long a puzzle really takes before you open the box. Links:
> <App Store> · <Google Play>. Happy to answer questions here, and very grateful for honest feedback.

### Launch - Reddit (r/Jigsawpuzzles and similar; read each subreddit's self-promotion rule first, post as the maker)

> **I built a jigsaw puzzle tracker and it now has apps - feedback welcome**
>
> Hi! Simona and I run MySpeedPuzzling, a site where puzzlers track the jigsaws they finish - how long they took,
> solo, in pairs or as a team - and watch themselves get faster over time. You don't have to be fast: most of our
> puzzlers just like seeing their own progress, and comparing notes with others on the same puzzles. It has grown to
> 12,000+ puzzlers and 600,000+ recorded solve times on 45,000+ puzzles, so you can see how long a puzzle takes
> before you start it. Today it is in the App Store and on Google Play. I am a single developer, so honest feedback
> (what is confusing, what is missing) is exactly what I am after.

### Launch - Discord (speed puzzling servers)

> MySpeedPuzzling apps are live (iPhone + Android). Same account as the website: track your solves, the stopwatch is
> one tap away, and your progress charts and comparisons come along. Bugs and ideas → reply here or Send feedback in
> the app.

### Newsletter item (feature news - the newsletter promises "no marketing, no promotions")

> **MySpeedPuzzling on your phone.** The app is now in the App Store and on Google Play. It is the same
> MySpeedPuzzling - your account, times, progress and the community - with a tab bar at the bottom, a stopwatch that
> is always one tap away, and tracking a puzzle right at the puzzle table. Sign in with the account you already have.
> If something does not work the way you expect, reply to this e-mail - it reaches us.

## Ratings and reviews

- **Now (no native review bridge yet):** ask in person - testers and players who write to us happily - for an honest
  review. Never offer anything in return, never ask only the happy ones through a "do you like us?" filter (both stores
  forbid incentives and gating; research D §6). Reply to every review in the first weeks, in the reviewer's language.
- **Later (phase 7, needs a native bridge component - e.g. `review-prompt` advertised by the shell like
  `barcode-scanner`):** the website asks the shell to show the system review dialog (iOS `RequestReviewAction`,
  Android In-App Review API) **right after a successful moment**: a time saved, the player has saved at least 3 times,
  the app was installed at least 3 days ago, and our own cap of once per 4 months. Never on the first session, never
  after an error, never from a button labelled "rate us". The system decides whether to show it (iOS at most 3 times a
  year); the web side only signals the moment.

## Numbers to watch

| Where | What | Why |
|---|---|---|
| App Store Connect → Analytics | Impressions, product page views, **conversion rate** (views → downloads), sources (search / browse / web referrer), downloads by territory, crashes, deletions | Conversion tells whether icon + first 3 screenshots work; the web referrer shows what the site's badges bring |
| Play Console → Statistics / Store performance | Store listing visitors, **acquisition** (search vs explore vs external), conversion per country, installs and uninstalls, ratings | Same, plus which search terms lead in |
| Play Console → Android vitals | User-perceived crash rate and ANR rate | Above Google's bad-behaviour thresholds the listing is shown less |
| Our own activity analytics | Sessions and sign-ups with the app user agents (`PlatformDetector`), times added from the apps | Whether the apps add activity or only move it from the mobile web |
| Ratings | Average and count per store, the words people use in reviews | Feed the next listing iteration (people's words = keywords) |

After 30 days: if conversion from product page views is low, change the order of screenshots first (cheapest test),
then the icon; Play's store listing experiments can A/B test this once there is enough traffic (research D §7).

## Questions only Jan can answer

Answered since (2026-12-07): 1 (the Help and support page `/en/contact` is live in 6 locales and is the
support URL), 2, 5 (four review accounts - releasing.md), 6 (`primary_category.txt` / `secondary_category.txt`), 7
(camera scanner and photo upload work in both shells), 10 (GA off in the apps), 11, 12 (Report built -
`docs/features/content-reports.md`), 13 (`name.txt`). The questions stay below for the record.

1. **Support URL - a blocker before submission, not a preference.** `/en/contact` is an unfinished Czech prototype
   ("Tato stránka nefunguje!") - it must not be the support URL. The listings point to the FAQ page for now, but it
   was not confirmed that the FAQ shows a way to contact us, which Apple requires (1.5: an easy way to contact you).
   Needed: a small public support page with the e-mail address in all 6 locales (or the contact page finished), then
   change `support_url.txt` in every locale.
   Also: the bot-blocker answered 403 to plain `curl` for `/en/contact` and `/en/puzzle-tracker-app` while the privacy
   policy answered 200 - make sure the support, marketing and privacy URLs open for Apple's and Google's reviewers
   (allow-list them at the edge).
2. **Support e-mail** in the listings and review notes: **decided 2026-12-02 - `support@myspeedpuzzling.com`**, the one
   public address everywhere (`Value\SupportContact`).
3. **Real events and organisations** in screenshots and posts (e.g. a real championship by name) - yes, or made-up
   sandbox events only? The listings name none today.
4. **Puzzle box art** in screenshots: real puzzles' pictures (other companies' artwork and logos) - OK, or only
   puzzles without a visible brand logo?
5. **Demo account** for both reviewers: a dedicated non-member player with ~30 times (and optionally a member one so
   the reviewer sees both states, as research C suggests) - which accounts, and should they live on production?
6. **Category**: Sports (primary) + Lifestyle (secondary) on iOS, Sports on Play - agree? (research D §5)
7. **The barcode scanner and photo upload inside the shells**: do the camera and the file picker work in the shells
   (WKWebView / Android WebView permissions)? The listings mention photos but not scanning until this is confirmed.
8. **Tester call channels**: which Facebook groups and Discord servers is MySpeedPuzzling already welcome in?
9. **Launch timing** vs. the monthly newsletter date.
10. **Google Analytics inside the apps** (privacy-answers.md P1): switch it off in the apps (`is_web()`), or keep it and
    confirm Google Signals / Ads linking are off? This changes the privacy labels.
11. **Minimum age** for accounts (privacy-answers.md P5): **decided 2026-12-03** (replacing "none" of 12-02): the Art. 8 GDPR age of digital consent in the EU/EEA (15 CZ, 13-16 elsewhere) and 13 everywhere else; a younger child's account is deleted; organisers may enter younger participants with a parent's or guardian's permission; texts only, no age gate.
12. **Report button** on profiles, photos and marketplace listings before the first review (privacy-answers.md P3) -
    build it now, or risk a 1.2 question?
13. **Name** - decided 2026-12-14: "MySpeedPuzzling Puzzle Tracker", subtitle "Jigsaw Collection & Timer" (EN). **The same name in every language except Japanese** (Jan, after the release: being found by "Puzzle Tracker" matters most) - the local words are in the App Store subtitle and Play's short description. App Store: from version 1.0.1. Was: "MySpeedPuzzling Jigsaw Tracker" (EN) / localised suffixes (research D §13) - OK to rename the App Store
    Connect record from plain "MySpeedPuzzling"?
