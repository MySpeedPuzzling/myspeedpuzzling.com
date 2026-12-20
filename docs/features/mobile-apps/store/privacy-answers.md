# App Privacy (Apple), Data safety (Google) and age rating - draft answers

Draft of 2026-12-02, derived from the code of the `mobile-apps` branch (web app + both shells), not from memory. Each
answer names its evidence; line numbers are those of 2026-12-02 (GA gating, Sentry `send_default_pii` and the hidden
footer were re-checked against the committed code that day). **Read "Fix or decide first" before filling in the consoles** - two of the answers change
depending on it. Paths are relative to the repo root; "PP" = the English privacy policy text
(`translations/messages.en.yml`, `privacy_policy.*`).

## Fix or decide first

| # | Finding | Evidence | Proposal |
|---|---|---|---|
| P1 | **Google Analytics loads inside both apps.** It is gated only on the bot-blocker header, not on `is_web()`; gtag is injected after the first tap or scroll, no `user_id`; custom events from the events page/calendar | `templates/base.html.twig` (`load_analytics`, line 179 on 2026-12-02), `assets/controllers/analytics_controller.js:80-90`, `events_page_controller.js:1244`, `events_calendar_controller.js:637` | **Add `and is_web()`** - the apps then send nothing to Google and the "Device ID / Analytics / Search history" rows below become "No". If GA stays: check in the GA property that Google Signals and Ads linking are **off**, otherwise Apple's "Tracking" becomes Yes and the app needs the App Tracking Transparency prompt **Done 2026-12-02** (`load_analytics` … `and is_web()` in `base.html.twig`, pinned by `ContactControllerTest`) - Jan can veto; the answers below assume it. |
| P2 | **No privacy-policy link in the apps.** The footer is hidden in the apps; the policy is linked only from the sign-up consent box | `templates/base.html.twig` (`{% block footer %}`, "No footer in the native apps"), `_registration_consents.html.twig` | Add Privacy policy + Terms + Data deletion links to the profile menu / edit profile (both stores want it reachable in the app) **Done 2026-12-02**: Help and support + Privacy + Terms + Data deletion at the end of the app menu (`_legal_links.html.twig` in `native/_menu_items.html.twig`), in Edit profile (apps only) and on the Help and support page (`/en/contact`, the support URL). |
| P3 | **Report coverage** (Apple 1.2, Google UGC): report exists for chat and feature-request comments; block exists on profiles and chat. **No report** on profiles, finish photos, result comments, marketplace listings, reviews | `report_conversation`, `feature_request/detail.html.twig`, `components/PlayerHeader.html.twig:214`, `conversation_detail.html.twig:48` | A generic "Report" entry (profile menu at least) before the first review. The review notes describe only what exists today **Done 2026-12-02** for profiles, result comments and marketplace listings (`docs/features/content-reports.md`: report form, admin section on `/admin/moderation`, e-mail per report). Finish photos became a surface on 2026-12-07 ("Show to others", `docs/features/result-photos.md` phase 2): "Report photo" in the photo viewer → the same report form with "Inappropriate picture", admin "Remove photo" deletes the photo. **Galleries and event photos (2026-12-08, `docs/features/galleries.md`)**: "Report photo" in every photo viewer (finish, album, photo link, an event's Official and Community photos), "Report gallery" on a gallery (its title and description), "Block this player" from a gallery and from an event photo; admin hides a gallery or removes an event photo, an event's team hides a Community photo from its event; uploaders to an event confirm they may publish the photos and the people in them know. Result comments (2026-12-11) and puzzle Q&A - questions, answers, tips (2026-12-11): Report and Block in each entry's ⋯ menu, owner delete, admin remove. Still no report on ratings/reviews. |
| P4 | ~~WJPF sync sends players' e-mail addresses to an independent organisation~~ **Gone 2026-12-14**: accounts are connected only when the player confirms it on our page, no e-mail address is sent | `docs/features/wjpf-pairing/README.md`, PP section 11 | "Email address" is **not shared** (Google Play). Apple has no "shared" notion (only tracking) |
| P5 | **No minimum age** in the Terms or the privacy policy, no age gate | `messages.en.yml` `terms_of_service.*` (covers only membership) | Decide a minimum age (e.g. 13, or 15 = the Czech age of digital consent) and state it; Play's target audience then = 13+ **Decided 2026-12-03 (Jan), replacing "no minimum age" of 12-02: the Art. 8 GDPR age of digital consent in the EU/EEA (15 CZ, 13-16 elsewhere) and 13 everywhere else; a younger child's account is deleted; organisers may enter younger participants with a parent's or guardian's permission; texts only, no age gate (privacy section 20, Terms "Your account").** Superseded: The drafts say: children below their country's age of digital consent (15 CZ, 16 some EU, 13 US) use MySpeedPuzzling with a parent's or guardian's permission, a parent may create and manage the account (Terms "Your account", privacy policy section 20 "Children", Art. 8 GDPR, no marketing to children). **Store ratings decided 2026-12-03 (Jan):** Apple 13+, Play target audience 13-15 / 16-17 / 18+ (no under-13 group, which would bring the Families policy); lower in 1.1 after child safeguards ("Age rating" below). |
| P6 | **Sign in with Apple tokens are not revoked on account deletion** (no token is stored) | PP §8, `DeletePlayerHandler` | **Done 2026-12-02**: the refresh token is stored at every Apple sign-in (`OauthIdentity::$appleRefreshToken`) and revoked after the deletion commits (`RevokeAppleSignInTokens`, best effort) |
| P7 | The privacy policy does not mention the apps, jsDelivr / Google storage (scanner libraries), Turnstile or LiveKit, and still names Seznam for e-mail (SES only since 2026-10) | PP | Update the policy before the listing links to it **Draft 2026-12-02** (for Jan): Seznam removed, Cloudflare Turnstile + jsDelivr added, section 19 (the apps) and 20 (minimum age); LiveKit was self-hosted, so no processor (**changed 2026-12-20**: live video is Cloudflare RealtimeKit - the policy text is pull request 1006's). The draft keeps in-app subscriptions neutral ("paid through and managed in your App Store / Google Play account"). |

## Console changes after the legal review (2026-12-03, stream `legal-code`)

The rows below were re-checked against the code on 2026-12-03 (privacy policy review, PR #539). **Claude changes these
in App Store Connect and the Play Console later (Chrome)** - until then the consoles still hold the 2026-12-02 answers.
Each item names the row; ✱ = a change against what the consoles say now.

| # | Store | Row | Set to | Why |
|---|---|---|---|---|
| C1 ✱ | Apple | User Content - Photos or Videos | Yes, linked, App Functionality (keep) - **purpose text/notes**: also the online-competition evidence photos | evidence photos of online competitions (`online_entry_media`: periodic, start, finish, end photos, finish bursts) - periodic 30 days, the rest 12 months, deleted on request (`online-competitions/media-consent-withdrawal.md`) |
| C2 ✱ | Apple | Identifiers - Device ID | **Yes**, linked, App Functionality | push shipped (#521: APNs token on `push_device`) and the online-competition page keeps a random device id per browser (`deviceIdFrom()`, `online_entry.active_device_id`, the phone's events) |
| C3 | Apple | User Content - Audio | **No** (keep) | the studio's live talk goes through Cloudflare RealtimeKit in real time (until 2026-12-20 our own LiveKit) and is never stored - Apple: "collect" = kept longer than needed to serve the request in real time. Same for live video (not "Photos or Videos" for that part) |
| C4 | Apple | User Content - Emails or Text Messages | Yes (keep) | chat |
| C5 ✱ | Google | Photos and videos - Photos | Yes, **Optional**, App functionality - note the evidence photos | as C1 |
| C6 ✱ | Google | Device or other IDs | Yes, Required, App functionality + Fraud prevention, security and compliance | session cookie, FCM token (push shipped), the online-competition device id |
| C7 | Google | Messages - Other in-app messages | Yes, Optional, App functionality (keep) | chat |
| C8 | Google | Files and docs | Yes, Optional, App functionality (keep) | spreadsheet import (`data_import.file_key`, 30 days) |
| C9 ✱ | Google | Audio - Voice or sound recordings, Photos and videos - Videos | **Decided 2026-12-03 (Jan): Yes, collected, "processed ephemerally: Yes", Optional, App functionality** for both - never stored, the stream is only processed and dropped (Google: ephemerally processed data goes into the form and is not shown on the listing) | the studio's live talk and the live camera of an online competition pass Cloudflare RealtimeKit (until 2026-12-20 our own LiveKit), never stored (no recording) |
| C11 ✱ | Apple | Diagnostics - Crash Data | **Yes**, **not linked** to the user, no tracking, App Functionality | crash, hang and stuck-screen reports through the Sentry SDK in the app (#708, `crash-reporting.md`): stack trace, device model, OS and app version, a path template of the screen, a random installation id - never the account, e-mail or IP. **Change before the first App Store submission with the SDK** |
| C12 ✱ | Google | App info and performance - Crash logs | **Yes**, collected, not shared (Sentry processes it for us), **Required** (no opt-out in the app), not ephemeral, App functionality + Analytics | as C11. **Change before the first build with the SDK reaches the closed test** (Data safety applies to closed testing too; only internal-test-only apps are exempt) |
| C13 | both | Device ID / Device or other IDs | no change - already Yes; note: also the crash reporter's random installation id (counts how many installations a crash hits, never joined with the account) | as C11 |
| C10 ✱ | both | App permissions | Android now declares `RECORD_AUDIO` + `MODIFY_AUDIO_SETTINGS` (next bundle) - Play shows "Microphone" in the listing's permissions; no Play declaration form exists for it. iOS asks with the new camera/microphone texts | the studio's microphone was refused on Android before (see "What the apps themselves contain") |

## What the apps themselves contain

- **Third-party SDKs: Sentry (crash reporting, since #708 - 2026-12-09) and, on Android, FCM.** iOS: Hotwire Native
  and Sentry (`ios/project.yml`) - push goes through APNs directly, no Firebase SDK. Android: Hotwire, Material,
  ConstraintLayout, **Firebase Cloud Messaging** (`firebase-messaging`, no Analytics - collection switched off in the
  manifest, no Crashlytics) and Sentry. No advertising ID. **Crash reporting** (`crash-reporting.md`): crashes, ANRs /
  app hangs, out-of-memory and watchdog terminations and our "screen stuck without a page" report go to our Sentry
  projects `android` / `ios` with a random installation id, device model, OS and app version and breadcrumbs reduced
  to path templates - never the account, e-mail, IP, full URLs, screenshots or replays. The privacy policy already
  names Sentry (Functional Software, Inc., USA) for error reports.
- **Push notifications** (docs/features/mobile-apps/push-notifications.md, from build 1.1 / when WP20 ships): off until
  the player taps "Turn on notifications"; the app's push token is stored with the account (`push_device`) for app
  functionality only, never shared or used for tracking, deleted on sign-out, account deletion or a dead-token answer.
  Apple / Google deliver the notification (service providers for that purpose).
- **Permissions**: camera on both - the web barcode scanner, finish photos, and online competitions (the compete page's
  evidence photos and live camera, the organisers' studio/control room - `compete_page`, `online_studio`,
  `online_control_room` run inside the app's web view, `base.html.twig`, not in `EXTERNAL_ROUTES`); **microphone** on
  both for the online competition's live studio (`compete_video_runtime.js` talk-back, `console_video.js`) - iOS
  `NSMicrophoneUsageDescription` (also the photo picker's video option), Android `RECORD_AUDIO` +
  `MODIFY_AUDIO_SETTINGS` since 2026-12-03 (Hotwire's `WebViewPermissionDelegate` grants WebView capture to our own
  origin only after the runtime prompt and refused every microphone request while they were undeclared); photo library
  on iOS. The permission texts (6 locales, `ios/MySpeedPuzzling/*.lproj/InfoPlist.strings`) name the scanner, finished
  puzzles, online competitions' photos + live video and the live studio. No location. Android `allowBackup=false`.
- **HTTPS only** in release builds (Android `network_security_config.xml` `cleartextTrafficPermitted="false"`; iOS
  allows plain HTTP only to the local network for development, `ios/project.yml:61-62`).
- Other sites open in an in-app browser (Hotwire default, `STATUS.md` phase 1).

So everything below is what the **website** collects through the app - which is what both stores ask about.

## Apple - App Privacy ("nutrition label")

**Tracking: No** (no data is linked with third-party data for advertising, no data broker; Google Analytics is not loaded in the apps since 2026-12-02 - P1).

| Apple data type | Collected | Linked to identity | Purposes | Evidence |
|---|---|---|---|---|
| Contact Info - Name | Yes | Yes | App Functionality | `Player` public name (`src/Entity/Player.php:347`), sign-up name (`RegistrationFormType.php:69`) |
| Contact Info - Email Address | Yes | Yes | App Functionality; Developer's Advertising or Marketing (newsletter - opt-in, digest e-mails) | `UserAccount.php:22-50`; newsletter README |
| Contact Info - Phone, Physical Address | No | | | Not stored; only free text a seller may type into marketplace contact info |
| Contact Info - Other | No | | | Social handles counted under Other User Content |
| Health & Fitness, Financial Info, Sensitive Info, Contacts, Browsing History | No | | | |
| Location - Precise | No | | | No geolocation code anywhere; photo GPS is stripped (`src/Services/ImageMetadata.php:49-54`) |
| Location - Coarse | **Yes** (conservative) | Yes | App Functionality | Typed country + city on the profile (`Player.php:63-87`), time zone from the browser (`DetectTimezoneController`) |
| User Content - Emails or Text Messages | Yes | Yes | App Functionality | Chat between players (`ChatMessage.php:42-58`) |
| User Content - Photos or Videos | Yes | Yes | App Functionality | Avatar, finish photos, puzzle photos, feedback screenshots (metadata stripped); **online-competition evidence photos and finish bursts** (`online_entry_media` - may show the person, their hands and home; periodic 30 days, the rest 12 months, deleted on request - C1); **since 2026-12-08** finish photos the player shares by link or in galleries, and photos players and organisers upload to an event's Photos page (metadata stripped; shown to everybody who can see the event) - the same type and purpose, no change in the console (G1) |
| User Content - Audio | No | | | The microphone serves only the live studio of an online competition (real time through Cloudflare RealtimeKit, never stored - C3) and the sound of a video the iOS photo picker offers to record (the site's photo fields take images) |
| User Content - Gameplay Content | No | | | Solve times are put under Other User Content |
| User Content - Customer Support | Yes | Yes | App Functionality | Feedback form + up to 3 screenshots (`FeedbackController`) |
| User Content - Other User Content | Yes | Yes | App Functionality; Product Personalization (difficulty, predictions) | Solve times (`PuzzleSolvingTime.php`), comments, bio, social handles, marketplace listings and ratings (`SellSwapListItem.php`, `TransactionRating.php`), feature requests, custom fields, imported spreadsheets (kept 30 days), galleries' titles and descriptions and the people a gallery is shared with (2026-12-08) |
| Identifiers - User ID | Yes | Yes | App Functionality | Account id, player code |
| Identifiers - Device ID | **Yes** (C2) | Yes | App Functionality | The APNs push token, stored with the account to deliver the notifications the player turned on (`PushDevice`, shipped #521); the online-competition page's random device id (`online_entry.active_device_id` - which phone holds the round); no advertising id |
| Purchases - Purchase History | **Yes** (store billing shipped, #524) | Yes | App Functionality | The membership is sold in the apps (StoreKit 2 / Play Billing): the server receives and keeps the store's purchase confirmation with the account to grant the membership |
| Usage Data - Product Interaction | Yes | Yes | Analytics | "Active on this day" (`docs/features/activity-analytics.md`; since 2026-12-13 also the app version, the kind of device and from where results were added - same purpose, no device id, no answer changes) and which pushes were opened (`sent_push`, push-notifications.md "Opens", 2026-12-12 - covered by this row, no answer changes) - first-party only, GA is off in the apps (P1) |
| Usage Data - Advertising Data, Other Usage Data | No | | | No ads |
| Search History | **Yes** (S1, since 2026-12-12) | Yes (the server access log) | Analytics, App Functionality | The search-query log (`search_query_log`, `docs/features/search-query-log.md`): the text typed into the site search and the puzzle search, 90 days, no player, session or IP - used to improve the search. GA stays off in the apps (P1) |
| Diagnostics - Crash Data | **Yes** (C11) | **No** | App Functionality | Sentry SDK in both apps (#708): crash/hang/stuck-screen reports, random installation id, never the account |
| Diagnostics - Performance Data | Yes | Yes | App Functionality | Sentry server-side performance traces with the user id (`config/packages/sentry.php`, `data_collection.user_info: true`; `send_default_pii: true` until sentry/sentry 5) |
| Diagnostics - Other Diagnostic Data | Yes | Yes | App Functionality | Sentry errors with IP and user id; photo-upload/asset beacons to our own Loki |
| Other Data | Yes | Yes | App Functionality | IP address + user agent in the sign-in security log, 24 months (`AuthenticationAuditSubscriber.php:101-102`) - security is part of App Functionality; the optional year of birth (since 2026-12-07, `docs/features/player-birth-year.md` - Apple has no age type) for age-group filters/statistics, never shown |

Privacy policy URL: `https://myspeedpuzzling.com/en/privacy-policy` (localised per App Store locale in
`ios/fastlane/metadata/<locale>/privacy_url.txt`).

## Google Play - Data safety

- **Does your app collect or share any of the required user data types?** Yes.
- **Is all of the user data collected by your app encrypted in transit?** Yes.
- **Do you provide a way for users to request that their data is deleted?** Yes - in the app (Profile → Edit
  profile → Delete my account, confirmed by e-mail) and on the web.
- **Delete-account URL**: `https://myspeedpuzzling.com/en/data-deletion` (names MySpeedPuzzling, as Play requires).
- **Shared**: nothing (the WJPF e-mail sync is gone, P4). Messages to other players,
  public profiles and API access the user approves are user-initiated and not "sharing".

| Category - type | Collected | Optional? | Purposes |
|---|---|---|---|
| Location - Approximate location | Yes (typed city/country, time zone) | Optional | App functionality |
| Location - Precise location | No | | |
| Personal info - Name | Yes | Optional | App functionality, Account management |
| Personal info - Email address | Yes (not shared, P4) | Required | App functionality, Account management, Developer communications, Fraud prevention, security and compliance |
| Personal info - User IDs | Yes | Required | App functionality, Account management |
| Personal info - Other info | Yes (bio, social handles, year of birth since 2026-12-07 - Google lists date of birth here) | Optional | App functionality |
| Personal info - Address, Phone, Race, Political, Sexual orientation, Religious | No | | |
| Financial info - Purchase history | **Yes** (store billing shipped, #524) | Required for a purchase | App functionality: the server keeps the store's purchase confirmation to grant the membership |
| Financial info - payment info, credit score, other | No | | Payment details stay with Stripe (web) or Apple/Google (in-app) |
| Health and fitness | No | | |
| Messages - Other in-app messages | Yes | Optional | App functionality |
| Messages - Emails, SMS | No | | |
| Photos and videos - Photos | Yes (incl. online-competition evidence photos - C5; galleries and event photos since 2026-12-08 - G2) | Optional | App functionality |
| Photos and videos - Videos | **Yes, processed ephemerally** (C9, decided 2026-12-03) | Optional | Online-competition live video passes Cloudflare RealtimeKit and is never stored; its snapshots are photos |
| Audio - Voice or sound recordings | **Yes, processed ephemerally** (C9, decided 2026-12-03) | Optional | The live studio's talk, never stored |
| Audio - Music, Other audio | No | | |
| Files and docs | Yes (spreadsheet import, kept 30 days) | Optional | App functionality |
| Calendar, Contacts | No | | |
| App activity - App interactions | Yes | Required | Analytics |
| App activity - Other user-generated content | Yes (solve times, comments, listings, reviews, galleries' titles and descriptions) | Optional | App functionality, Personalization |
| App activity - In-app search history | **Yes** (S1) | Required (no switch) | Analytics - the search-query log, never who searched; not shared. GA is off in the apps (P1) |
| Web browsing | No | | |
| App info and performance - Crash logs | **Yes** (C12) | Required | App functionality, Analytics - Sentry SDK in both apps (#708), not shared (service provider) |
| App info and performance - Diagnostics | Yes | Required | App functionality, Analytics |
| Device or other IDs | Yes (session cookie; the FCM push token - push shipped #521; the online-competition page's device id - C6) | Required (the token: optional - only after the player turns notifications on) | App functionality, Fraud prevention, security and compliance. Not shared: Google delivers the push as our service provider |

## Age rating

### Content (both stores)
No violence, sexual content or nudity, profanity, drugs/alcohol/tobacco, horror, medical or treatment content,
simulated or real gambling, no ads.

### Capabilities that decide the result (Jan, 2026-12-03)
- **Digital purchases**: **Yes** - the membership subscription is sold in the apps (StoreKit 2 / Play Billing, #524).
- **User-generated content**: **Yes** - profiles, photos (also galleries and an event's Photos page, 2026-12-08), comments, ratings, marketplace listings.
- **Messaging and chat**: **Yes** - private messages between players.
- **Social media** (Apple): **Yes** - the activity feed, comments on results, following players.
- **Contests** (Apple): **Frequent** - rankings, leaderboards and competitions are everywhere in the app. No prizes or
  sweepstakes in the app; it records results of real-world puzzle events (any entry fee is organiser text,
  `CompetitionRegistrationFormType.php:58-64`).
- **Meeting in person**: possible - marketplace hand-overs at events and the partner finder for real-world events.
- **Shares location with other users**: No device location; only a typed country/city on the profile.
- **Unrestricted web access**: **No** - external links (chat links, social links) open in an in-app browser
  without an address bar (Safari View Controller / Custom Tabs), not a general-purpose browser. Yes would mean 16+
  on Apple's scale (the earlier "18+" note here was wrong).
- **Age assurance / parental controls (Apple)**: none.
- **Made for Kids** (Apple) / the Families programme (Google): **never select it** - the app is not designed for
  children, and the Kids category forbids the chat, the social features and the in-app purchase as built.

### Results (Jan, 2026-12-03)
- **Apple** (4+/9+/13+/16+/18+ scale): **13+**. UGC and messaging on their own would still allow 4+; social media
  and frequent contests without parental controls or age assurance put the app at 13+. Unrestricted web access
  would be 16+ (answered No, see above).
- **IARC (Google)**: answer honestly (no violence, sexual content, gambling or the like), interactive elements
  **"Users Interact"** and **"In-App Purchases"** ("Shares Info" and "Shares Location": No). Confirm the resulting
  PEGI / ESRB / USK in the console.
- **Google Play target audience**: **13-15, 16-17 and 18+**. Never an under-13 group in 1.0 - that would pull the app
  into the Families policy.
- **Lower in 1.1** after child safeguards (docs/TODO.md "Mobile apps"): Apple 9+ and Play 9-12.

### Moderation facts for both questionnaires
Report (2026-12-02): player profiles (⋯ menu), result comments, marketplace listings, chat, feature-request comments;
since 2026-12-07/08 also every photo in a photo viewer (finish, album, photo link, event photos) and galleries ("Report
gallery"), with block from a gallery or an event photo, admin "Remove photo" / gallery hide and the event team's hide -
every report of a profile, result, listing or chat is e-mailed to the team and listed on `/admin/moderation`
(`docs/features/content-reports.md`; chat reports e-mailed since 2026-12-07, without the messages; one e-mail per reporter and chat while a recent report of theirs waits). Block: profiles and chat (site-wide, the blocked side cannot tell). Admin tools:
mute a player's messaging, exclude from the marketplace (`Player.php:162-170`), remove a listing, block on a player's
behalf. The Terms carry community rules with zero tolerance and "as soon as we can" (no hour promise in public; the App Review
notes may say 24 hours).
Contact: the Help and support page `https://myspeedpuzzling.com/en/contact` (`SupportContact`). Since 2026-12-11 also result comments and puzzle Q&A (questions, answers, tips): Report + Block per entry, owner
delete, admin remove. Gaps: no report on ratings; no admin action that clears an avatar / bio (content-reports.md "Open").

## Filled in the consoles (2026-12-03, Jan approved the recommendations)

- App Store Connect: App Privacy published (14 data types, all linked, tracking No; Coarse Location = the typed
  country/city + time zone, App Functionality - kept on purpose, Jan 2026-12-03); privacy policy URL set; User Privacy
  Choices URL empty. Age rating questionnaire saved: 13+ in 171 countries (Australia / Vietnam 16+, Brazil A16, South
  Korea 15+; not sold in Afghanistan and Morocco by Apple's local-law rule). Answers beyond the list above, confirmed
  by Jan: "Social Media disabled for users under 13" No (no age check), Dating No (the partner finder is for puzzle
  events), Health or Wellness No.
- Google Play: Data safety updated with C9 (live audio/video processed ephemerally) and sent for review; Purchase
  history stays Optional (nobody has to buy - Jan 2026-12-03); target audience 13+, IARC ratings as above, ads No.
- **Crash reporting (2026-12-09, #708):** App Store Connect App Privacy published with C11 (Crash Data: App
  Functionality, not linked, no tracking - 15 data types). Play Data safety C12 saved (Crash logs: collected, not
  shared, not ephemeral, required, App functionality + Analytics) - waiting in the Publishing overview to be sent once
  the alpha 1.0.0 (1327) review clears. Sentry "Prevent storing of IP addresses" on in `android` and `ios`.
- **To update (2026-12-07, year of birth in Edit profile):** App Store Connect App Privacy - "Other Data" purposes
  unchanged, note now covers the year of birth (confirmed by Jan 2026-12-07: it is for age-group filters - no change in
  App Store Connect). Google Play Data safety: no change
  needed - "Other info" was already declared (collected, not shared, not ephemeral, optional, App functionality;
  checked in the console 2026-12-07); Google's form has no per-item list, so the year of birth falls under it.

## Galleries and event photos (2026-12-08, checked against the code after #676)

Galleries (photo link, albums, chosen people, `/g/` links) and an event's Photos page (Official photos by organisers,
Community uploads by any signed-in player) are live for everybody since 2026-12-08 (`docs/features/galleries.md`).

| # | Store | Row | Set to | Why |
|---|---|---|---|---|
| G1 | Apple | User Content - Photos or Videos; Other User Content | **No change** (Yes, linked, App Functionality) | the same kinds of data for the same purpose: photos the player chooses to upload and show, and text they write (a gallery's title and description); photo metadata is stripped (`ImageMetadata`) |
| G2 | Google | Photos and videos - Photos; App activity - Other user-generated content | **No change** (Yes, Optional, App functionality, not shared) | as G1; showing photos to other players is user-initiated, which Play does not count as "sharing" |
| G3 | both | Age rating | **No change** | user-generated content and "Users Interact" were already Yes |
| G4 | Apple | App Review notes (`ios/fastlane/metadata/review_information/notes.txt`) | **Updated 2026-12-08** - goes up with the next version's metadata | the 1.2 part said "finish photos are visible only to their owner" (wrong since 2026-12-07); it now names Show to others, the event-upload confirmation, the 4th gallery as a members-only lock, "Report photo" / "Report gallery", block from a gallery or an event photo and the organisers' hide (3,936 characters, room for the password line). **Updated 2026-12-12**: Report names a result comment and a puzzle question, answer or tip; the actions name removing comments and Q&A posts (3,931 characters) |

For galleries nothing to change in App Store Connect or the Play Console; only the review notes, with the next submission.

## Personal home-screen widget (Android, 2026-12-12)

Android's widget can show the player's own month, level, MSP Rating and the followed puzzlers' newest results
(`docs/features/mobile-apps/widget.md` "Personal widget").

| # | Store | Row | Set to | Why |
|---|---|---|---|---|
| W1 | Google | Data safety | **No change** | no new data type and no new purpose: the widget shows the player's own account data and other players' public results, which the app already shows (App functionality). The read-only widget token and the last payload stay in the app's private storage on the phone, are never shared, and go on sign-out |
| W2 | Apple | App Privacy | **No change** | checked again for "My puzzling" (1.1.0, 2026-12-15): the iPhone widget shows the player's own numbers from our own server, which the app already shows and which are declared (App functionality); nothing new is collected. The read-only widget token stays in the Keychain of this device, the last numbers in the widget's own storage |
| E1 | both | App Privacy / Data safety | **No change** | the error screen's checks (2026-12-16, native-chrome.md "The reason on the error screen"): when a page did not load, one tiny request each to our server, to Cloudflare for our pictures' address, and to the address the phone's own system uses to test a network (Apple: `captive.apple.com`, Android: Google's `connectivitycheck.gstatic.com`). No cookie, account, page or identifier, the answer is used at once and not kept; beyond what every request carries (the IP address) nothing is sent |

## Audit before the iOS submission (2026-12-13, privacy policy + both consoles against `main`)

Third-party AI (Apple 5.1.2(i)): **no feature of the site or the apps sends personal data to one** - checked in the code of
this repository, `tools/puzzle-vision` and myspeedpuzzling/ai: the model exports go to our own `msp-ai` system on our server
(internal network), the picture models run on our own computers. Not covered by that check: AI assistants used by the team
on production data or support mail (Jan's call whether the policy names such a processor).

**Change in the consoles** (✱), everything else stays:

| # | Store | Row | Set to | Why |
|---|---|---|---|---|
| S1 ✱ | Apple | App Privacy → Search History | **Collected: Yes. Purposes: Analytics, App Functionality. Linked to the user: Yes. Tracking: No** (16 data types) - **published 2026-12-14** | the search-query log (#772, live 2026-12-12) keeps the typed text 90 days; Apple exempts only what is dropped once the request is served |
| S1 ✱ | Google | Data safety → App activity → In-app search history | **Collected: Yes, Shared: No, Ephemeral: No, Required, Analytics** | as above |
| S2 | both | Product Interaction / App interactions | no change | push opens (`sent_push`, #792) are covered by the row |
| S3 | both | Purchase History | no change | gift vouchers are bought on the website only, linked to the buyer's account like the membership |
| S4 | both | Other User Content / Other user-generated content | no change | unknown barcodes (`ean_scan_miss`), join-link names, Puzzled's public page, "Previously owned" |
| S5 | both | Photos | no change | private photos of the player's copy (`copy_photo`); finished-puzzle photos of public profiles measured by our own program (`finished_photo_analysis`) |
| S6 | both | Email Address | no change | the optional e-mail of a guest joining an online competition |

Privacy policy: lines for all of the above in `privacy_policy.content_v2` + `data_deletion.content` (6 locales, 2026-12-13).

**Read against the stores' own rules (2026-12-14)** - Apple 5.1.1(i)-(v) and 5.1.2(i), Google Play User Data policy and the
Data safety definitions:
- Section 13 now says that the service providers must protect the data at least as well as the policy describes - Apple asks
  for this confirmation by name. It stands on the data processing agreements with them.
- "No analytics of other companies in the apps" holds: Google Analytics loads only with `is_web()` (`base.html.twig`).
- Model copies: the snapshot job keeps 14 daily and 12 monthly copies, so "at most 12 months" is true.
- WJPF (section 11): connected only when the player confirms it on our page (Jan 2026-12-14); the bulk sync of
  2026-08-09..11 and the lookup by e-mail are removed from the code. Apple 5.1.2(i) (permission before personal data goes
  to a third party) is met.
- Search History is declared **linked**, not "not linked" as first written: our search log is anonymous, but the access log
  of the server keeps the page address (with `?search=`) next to the IP address for up to 30 days (security).
- App Store Connect, same day: DAC7 answered "No" (no personal services); age rating complete (13+, Shared Location No).
