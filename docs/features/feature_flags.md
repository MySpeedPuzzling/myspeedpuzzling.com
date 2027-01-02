# Feature Flags

This file documents all active feature flags in the codebase — where they are, what feature they gate, and when they can be removed.

> **Operational note on flags exposed as Twig globals.** A flag registered in `config/packages/twig.php` is resolved on **nearly every page render**, not only where it is used - an unresolvable env var there breaks every page, not one. The image always carries the defaults from the committed `.env` (`.dockerignore` excludes only `.env.*`; production resolves them from `/app/.env` unless the box overrides them). Keep every such flag defined in `.env`.

## Retired: `FREE_TRIAL_ENABLED` (removed 2026-09-21)

The free trial (`docs/features/free-trial/README.md`) shipped dark behind it for a few hours and was then rolled out to everyone - Jan's call. Nothing reads it; a box `.env` that still sets it is harmless. There is no kill switch: pausing the offer means a code change (`PlayerProfile::canStartFreeTrial()` is the one door).

## Retired: Auth0 migration flags (removed 2026-09-18, Phase 6)

`NATIVE_REGISTRATION_ENABLED`, `NATIVE_LOGIN_ENABLED`, `AUTH0_TRICKLE_LOGIN_ENABLED`, `AUTH0_FALLBACK_LOGIN_ENABLED` and `SIGN_IN_CHANGES_NOTICE_ENABLED` were deleted with the Auth0 stack (`docs/features/auth-migration/implementation-plan.md` Phase 6). Native registration, login and password reset are unconditional; the trickle gateway, the `/login/auth0` fallback, the `/login` footnote and the "sign-in is moving" explainer page (its URLs now 301 to `/login`) are gone. A box `.env` that still sets any of them is harmless - nothing reads them.

## Retired: `SOCIAL_LOGIN_FACEBOOK_ENABLED` + Meta App Review preview (removed 2026-09-30)

Meta App Review approved + app published (2026-09-30), so Facebook lost its flag and follows the credentials rule like Google, Microsoft and Apple: available and shown iff `FACEBOOK_APP_ID` + `FACEBOOK_APP_SECRET` are configured (`SocialLoginSettings::isAvailable()`; templates ask `social_login.isProviderAvailable('facebook')`). `isShown()` / `isProviderShown()` / `isAnyShown()` collapsed into `isAvailable()` / `isProviderAvailable()` / `isAnyAvailable()`. The review preview (`?facebook_preview=1`, the `msp_fb_preview` cookie set by `NativeAuthPageSubscriber`, `FacebookReviewPreviewTest`) is gone too - a leftover cookie in a browser is harmless, nothing reads it; so is a box `.env` / Infisical that still sets the flag. Kill switch = empty the credentials.

## Retired: `COMPETITION_TOOLKIT_FOR_ORGANISERS` (removed 2026-11-17)

Jan: no flag - every organiser of an event (`COMPETITION_EDIT`) gets the competition toolkit's settings and editors (hub, round formats, the reveal at the stopwatch start, standings, advancement steps, competitor pages + QR tags, displays). The flag's service is gone; `COMPETITION_TOOLKIT_MANAGE` (`CompetitionToolkitVoter`) stays as the attribute name the toolkit's controllers and templates ask, and grants exactly `COMPETITION_EDIT` on the competition. A box `.env` that still sets the flag is harmless - nothing reads it.

## Retired: `EVENT_CREATION_WIZARD` (removed 2026-11-17)

Jan: no flag - the event creation wizard (`docs/features/competitions-management/toolkit/W-creation-wizard-research.md`, delivery record `toolkit/STATUS.md` "Creation wizard") is the way every signed-in player creates an event. Since 2026-11-18 the classic create forms are retired (`creation-wizard.md` "Classic create retired"): `add_competition` (`?classic=1` too) redirects to `event_wizard` (`?organization=` kept, `?recurring=1` → the series path), `add_edition` / `add_editions` to "Add the next dates" - a POST with 303, creating nothing; the classic form remains the edit form only. `EventCreationWizardFeature`, the env var, parameter and binding are gone; the wizard's routes ask only for a signed-in player (`EventWizardAccess`, `EventWizardSeriesAccess`) and `COMPETITION_EDIT` / `COMPETITION_SERIES_EDIT` on a draft; the "Get ready" checklist and "Continue setting up" show for whoever edits the event. `EditPageWithoutWizardGoldenTest` (the edit page byte-identical without the wizard) went with the flag - that page no longer exists. A box `.env` that still sets the flag is harmless - nothing reads it.

## Retired: `GALLERIES`, `EVENT_PHOTOS`, `EVENT_COMMUNITY_UPLOADS` (removed 2026-12-08)

Removed 2026-12-08, Jan: shipped for everybody. Player galleries (albums, the photo wall, `/g/` links, chosen people, the profile row, gallery reports - with the 3-album cap of free players) and an event's Photos pages (Official and Community uploads, their moderation) simply run (`docs/features/galleries.md` §8). `GalleriesFeature`, `EventPhotosFeature`, `GalleryOwnerRequest::ensureEnabled()`, the parameters, the Twig globals `galleries` / `event_photos` and the flag-off tests are gone; Community uploads still need a publicly visible event (`EventCommunityUploadsClosed`). A box `.env` that still sets the flags is harmless - nothing reads them.

## Retired: `HOME_FEED` (removed 2026-12-09)

Removed 2026-12-09, Jan: the Home feed is on for everybody ("you can remove the switch since it is online for everyone
already now"). `hub` always renders the catch-up feed (`templates/home_feed/feed.html.twig`,
docs/features/home-feed/phase-2-feed.md); the old Home (`hub.html.twig`, the two Recent activity tabs, the
`RecentActivity` favourites mode) and its `hub.recent_*` / `hub.no_favorites` / `hub.not_logged` keys are gone - the
Recent activity page stays (D15). `HomeFeedFeature`, the `homeFeed` parameter and binding and the Twig function
`home_feed_visible()` are gone; every `hub_feed_*` route keeps only its own rules (guests: the reads, signed in: the
personal actions - `HomeFeedGateTest`). `HOME_FEED_GUEST_CACHE` stays. A box `.env` that still sets the flag is
harmless - nothing reads it.

## Retired: `ONLINE_ROUNDS_FOR_ORGANISERS` (removed 2026-12-09)

Removed 2026-12-09, Jan (docs/features/online-competitions/join-link.md D1: "no feature flag, everyone from day 1"):
online timing of competition rounds (personal links, the participant page, the control room, the review, the studio)
is for every organiser of an online event. `OnlineRoundsFeature`, the `onlineRoundsForOrganisers` parameter and binding
are gone; `ONLINE_ROUNDS_MANAGE` (`OnlineRoundsVoter`) stays as the attribute name the online pages ask and grants
exactly `COMPETITION_EDIT` on the competition. The scheduled start of the round stopwatch ("Start in 10 s", "Start at a
set time", "Cancel the start") is for every organiser too: `can_schedule` and `AbstractRoundStopwatchController::act()`'s
`requiredAttribute` are gone (the `scheduling_unavailable` texts are no longer produced). `OnlineRoundTools` now costs a
signed-in viewer one statement per online event (before: none while the flag was off). Tests:
`OnlineRoundsVoterTest`, `ScheduledStartAccessTest` (was `ScheduledStartFeatureFlagTest`). A box `.env` that still sets
the flag is harmless - nothing reads it.

## Retired: `GIFT_VOUCHER_ANNOUNCEMENT` (removed 2026-12-10)

Removed 2026-12-10, Jan: the gift voucher announcement modal (docs/features/gift-vouchers.md "Announcement modal")
was released to everyone on production the same day, so the switch (`off` | `admins` | `everyone`) went:
`GiftVoucherAnnouncementRule` now asks only the season (15 Nov - 20 Dec since 2026-12-14, `GiftVoucherSeason::isBeforeChristmas()`);
the `giftVoucherAnnouncement` parameter and the `$giftVoucherAnnouncementMode` binding are gone. The env var left in
lily's compose files does nothing. It replaced `GIFT_PROMO` (the lava-lamp promo card on Home, the own profile and the
membership page, #730), removed earlier that day together with the card.

## Retired: `PAIRS_TEAMS_PICKER_PUBLIC` (removed 2026-12-27)

Removed 2026-12-27, Jan: the Solo / Pair / Team picker (`docs/features/pairs-and-teams/README.md`) is the add/edit form's only
way to say who solved it - on for everybody since 2026-09-20. The old co-puzzler rows (`_group_puzzler_input.html.twig`,
`add_copuzzler_controller.js`), their texts, `CoPuzzlerPicker::isEnabled()`, the parameter and the Twig global are gone. There is
no kill switch any more: a fault of the picker is fixed forward. The field stays `group_players[]`, so a form of the old rows
still saves; one with an empty row is refused and keeps what was typed (`CoPuzzlerPickerTest`, `PuzzleAddControllerTest`,
`EditTimeControllerTest`). A box `.env` that still sets the flag is harmless - nothing reads it.

## Retired: `TYPED_BARCODE` (removed 2026-12-24)

Removed 2026-12-24, Jan: typing a barcode in the add form (`docs/features/barcode-scanner/typed-barcode.md`) is for
everybody, without a switch: "Type it" beside the scan button, "Type the number instead" in the barcode reader, and an
unknown code proposed for the existing puzzle picked by name. `TypedBarcodeTwigExtension` (`typed_barcode_enabled()`), the
`typedBarcode` parameter, the scan button that stood alone while it was off and the text `scan.puzzle_form.not_found` are
gone. A box `.env` that still sets the flag is harmless - nothing reads it.

## Retired: `INSIGHTS_PUBLIC` (removed 2026-12-10)

Removed 2026-12-10, Jan: Insights launched for everybody (`docs/features/insights/implementation-plan.md` §8 step 4,
PR #728). The page, its lazy frames and Live component, the own profile's tab, the menu row, the "See why" links, the
estimate sheet and the personal time estimates reach every signed-in player; free vs members is unchanged (locks with
counts, the free 3 / 6 month window, estimates locked for free players, `InsightsCriteria` strips members-only values).
`InsightsFeature`, the Twig function `insights_visible()`, the `insightsPublic` parameter and binding and the `.env`
entry are gone - every surface asks only "signed in" (guests: the page redirects to sign-in, no estimates, nothing
queried). The "while hidden" branches went with it: the puzzle page Insights panel's own prediction and
`PuzzleDetailController`'s `GetPlayerPrediction` call, the Picker card's old prediction row and its
`GetPlayerPredictions` call, `PersonalEstimates::predictions()`. The membership benefits list Insights for everybody.
Not gated by the flag and unchanged: `ImageEstimateGate` (picture-only estimates only where it passed) and
`SkillMapBuilder::IMAGE_TRAITS_ARE_PREVIEW` (`false` since 2026-12-11 - image traits count like every other group). A box `.env` that
still sets the flag is harmless - nothing reads it.

## Retired: `FEED_REACTIONS` (removed 2026-12-11)

Removed 2026-12-11, Jan: applause, the post's footer, "who applauded", the story share card, og tags on the result detail and the `ResultReactions` / `FasterThanYou` notifications are on for everybody (docs/features/home-feed/phase-3-reactions-share.md); `ReactionsFeature`, the `feedReactions` parameter and binding, the Twig function `reactions_visible()` and the admins-only branches (`GetNotifications::socialRowsShown()`, `GetOvertakenPlayers::byFinish()`, the story card's owner check) are gone, so is `ResultSocialGateTest`; only the player's "Hide applause" opt-out stays (`ReactionsVisibility`, Twig `reactions_shown()`). A box `.env` that still sets the flag is harmless - nothing reads it.

## Retired: `FEED_COMMENTS` (removed 2026-12-11)

Removed 2026-12-11, Jan: comments on results, "Your comments" and the `ResultComments` / `ResultCommentReplies` notifications are on for everybody (docs/features/home-feed/phase-4-comments.md); `CommentsFeature`, the `feedComments` parameter and binding and the Twig function `comments_visible()` are gone; only the player's "Hide comments" opt-out stays (`CommentsVisibility`, Twig `comments_shown()`; `ResultCommentsGateTest` now pins it per route). A box `.env` that still sets the flag is harmless - nothing reads it.

## Retired: `PUZZLED_2026` (removed 2026-12-11)

Removed 2026-12-11, Jan ("launch the Puzzled 2026 for everyone - remove the feature flag need"), a week before the
planned 18 Dec. The year-in-review story (docs/features/puzzled-2026.md) is live: every signed-in player with a solve
of 2026 gets the story, the menu row and the Hub / own-profile card; a guest opening the story goes through the
sign-in and back; the opt-in public pages `/puzzled/2026/{code}` open for anybody, guests too; every owner's signed
card is served (`public, max-age=3600`). `PuzzledFeature` stays the single decision point (`isVisibleTo()` = signed
in, `isMosaicServedTo()`, `isPublicPageOpenTo()`, `isAdmin()` for the `?as=` preview); `isOn()`, `isOwnCardServed()`,
`isCardServedTo()`, `isPublicPageVisible()`, the `puzzled2026` parameter and binding are gone, and so are the flag-off
cases of `PuzzledGateTest` / `PuzzledEntryPointsTest`. The menu row's solve check (`PuzzledStoryAvailability`) now costs
every signed-in page view one indexed `EXISTS` (memoized per request; measured on production 0.07-0.4 ms), and the Hub
and the own profile one statement more - the entry card's dismissed-hint lookup (`HintType::Puzzled2026Entry`); the
query budget tests were raised by those 1 / 2 statements. A box `.env` that still sets the flag is harmless
- nothing reads it.

## Retired: `PUZZLED_2026_ANNOUNCEMENT` (removed 2026-12-11)

Removed 2026-12-11, Jan: no announcement modal for Puzzled 2026 - the Hub's (and the own profile's) Puzzled card
announces the story. The switch was never on outside tests; production has no `puzzled_2026` row in
`player_modal_impression` (checked before removal), so the enum case went with it. Gone: `AnnouncementModal::Puzzled2026`,
`Puzzled2026AnnouncementRule`, `templates/modals/announcements/_puzzled_2026.html.twig`, the
`puzzled2026Announcement` parameter and binding, the `puzzled.announcement.*` texts in all six locales and the modal's
cases in `PuzzledEntryPointsTest`. A box `.env` that still sets the flag is harmless - nothing reads it.

## Two-factor sign-in (`TWO_FACTOR_ENABLED`)

Not a rollout flag: an emergency switch, kept for good. 1 in `.env` (production and the sandbox need no configuration), 0
in `.env.dev` and `.env.test`. Set to 0 in a server's compose file, nobody is asked for a code (everything
under `/admin` opens with the sign-in alone) and Settings do not offer it; what is set up stays stored. Read by
`TwoFactorPending`. Until 2026-12-22 it was `ADMIN_TWO_FACTOR_ENABLED`. One locked-out admin does not need it:
`myspeedpuzzling:two-factor:reset <email>` (`docs/features/auth-hardening/two-factor.md`).

## The apps' top bar layout (`NATIVE_TOP_BAR_VARIANT`)

- **Feature:** which of three layouts the apps' native top bar uses (`docs/features/mobile-apps/native-chrome.md`
  "Top bar"): `1` avatar left, title, actions right; `2` avatar left, a search field in the middle; `3` a large title,
  every action right with the avatar last. Jan picks after seeing all three; the shells draw whichever the page sends.
- **Flag:** env var → parameter `nativeTopBarVariant` (`config/services.php`, default `1` as an `env(...)` parameter -
  no `.env` line needed) → Twig global `native_top_bar_variant`, read by `templates/native/_nav_buttons.html.twig`.
- **Default:** `1` (Jan's preferred layout).
- **Since the top bar of Jan's decision (2026-12-02):** a shell advertising `top-bar` always gets that bar
  (native-chrome.md "Top bar") - the switch only steers older builds. Remove it once no build without `top-bar` is
  in use.
- **Removal:** when Jan has picked for good - keep the chosen layout and drop the other two from the template and the
  shells.

## Old app versions: "please update" (`NATIVE_APP_MIN_VERSION_IOS` / `_ANDROID`, `NATIVE_APP_MIN_BUILD_IOS` / `_ANDROID`)

- **Feature:** the emergency brake for installed app versions that must not be used any more (V1-PLAN.md WP14, §5.4;
  `docs/features/mobile-apps/native-chrome.md`). An app whose own version (`MySpeedPuzzling iOS/1.0.0;` in the user
  agent; the `build/<n>;` token after it counts only for the minimum build below) is lower than the minimum gets `native/update_required.html.twig` - a normal 200 page with the store link -
  instead of every GET page, except the path configuration, the legal pages, support and sign-out
  (`NativeAppMinimumVersionSubscriber::ALWAYS_ALLOWED_ROUTES`). A shell without our version prefix counts as older.
  Exempt as well: the JSON the shells and the home-screen widgets fetch (`native_widget_community`,
  `native_widget_open`, `native_unread_counts`, `native_store_apple_intro_eligibility`); every POST passes.
- **Minimum build** (`NATIVE_APP_MIN_BUILD_IOS` / `NATIVE_APP_MIN_BUILD_ANDROID`, architecture review R3-4): targets one
  bad build of a version (nothing enforces a version bump - a hotfix can ship as the same "1.0.0"). An app whose
  `build/<n>` token is lower gets the same page; an app without the token (a binary from before it) counts as older
  only while a minimum build is set. Integers; a value that is no number counts as off. Either check alone is enough to
  send an app to the page.
- **Flag:** env vars → parameters `nativeAppMinVersionIos` / `nativeAppMinVersionAndroid` / `nativeAppMinBuildIos` /
  `nativeAppMinBuildAndroid` (`config/services.php`, default empty as `env(...)` parameters - no `.env` line needed),
  injected into the subscriber. Not a Twig global.
- **Default:** **OFF** (empty). Set e.g. `NATIVE_APP_MIN_VERSION_IOS=1.1.0` or `NATIVE_APP_MIN_BUILD_ANDROID=1200` on the
  box to switch it on for that platform.
- **Removal:** never - it is the permanent switch for old versions (no native code needed).

## Privacy policy + Terms drafts of the mobile apps (`LEGAL_TEXTS_V2`)

- **Feature:** the privacy policy and Terms of Service drafts written for the store submissions
  (`docs/features/mobile-apps/STATUS.md` "Store review readiness"): a section about the iOS / Android apps (in-app
  subscriptions through the stores), **children** (minimum age since Jan's decision of 2026-12-03, replacing "no minimum
  age" of 12-02: the age of digital consent of Art. 8 GDPR in the EU/EEA - 15 CZ, 13-16 elsewhere - and 13 everywhere
  else; a younger child's account is deleted; no marketing to children; no age gate in code), community rules
  ("we review every report as soon as we can" - no hour promise), reports kept when the reported player deletes the
  account (section 18), Turnstile + jsDelivr added; the Terms split into general / the Stripe membership part (web
  only) / **membership bought in the app** (`terms_of_service.store_membership_v2` with `terms_of_service.store.*` and
  `store_company.*`, added by #524, which also rewrote privacy section 6) / final.
  **Review fixes of 2026-12-03** (Jan's decisions that day): Simona Mikešová stays the operator and controller, the
  apps are published by Jan Mikeš on her behalf (privacy section 1, Terms "Who We Are"), in-app subscriptions are
  bought from and billed by Apple or Google; what stays after an account deletion is named (reports and moderation
  records, the store purchase record, Stripe/Apple/Google payment records - "as long as needed for these purposes, or
  as required by law", no fixed period); the Apple refresh token kept for revocation (section 8); processors: Seznam
  back as the **inbound mailbox** (MX on Seznam Email Profi - sending is SES only), APNs, FCM + Google Cloud Pub/Sub,
  CrowdSec's shared blocklist, Apple and Google as independent controllers for in-app purchases; the EU ODR platform
  (closed 20 July 2025) dropped, ČOI kept; web membership monthly or yearly, no "including VAT" (no VAT is added on
  the web); push token removal as the code does it; register fixed (cs/de "vy"/"Sie" everywhere). **Jan has not
  approved them yet** - the merge of `mobile-apps` must not publish them.
  **Legal review follow-ups (2026-12-03, branch `legal-followups`):** privacy sections **21** (competitions and events:
  organisers, participants added by them, what is public, organiser-only note and e-mail erased 60 days after the
  event, analytics pages, the entry after an account deletion), **22** (online competitions: consent-gated evidence
  photos, on-phone finish detection, the advisory completeness check, round data, live video + studio - not
  recorded, organiser's own YouTube stream, 30 days / 12 months from when a photo was taken, kept after an account
  deletion) and **23** (private messages incl. admin access, marketplace + partner finder, names of other people, the
  spreadsheet import, My fields, time zone, upload metadata summary, time verification + ratings + predictions, the
  24-month graveyard, feedback screenshots, public feature requests, e-mail copies 90 days, referral supporters);
  section 10 names the footer form's IP record, section 16 the competition entries kept. Appended after section 20
  so no cross-reference moved; `ContactControllerTest` checks every locale has the same sections.
  **Independent legal review of #539 (2026-12-03, Jan follows it):** consent withdrawal for the online photos
  (section 22 + the consent screen, which now names the empty-mat and raised-hands photos, who sees the live video,
  "30 days after they were taken" and links `#online-competitions`), what stays after an account deletion (section 21,
  16 and the ungated `data_deletion.content`), the round data in full (background/camera/connection moments, browser
  identification, screen size, camera settings), the organisers' and our roles, the legal-basis list of section 23
  with the right to object, the microphone in section 19; the claim invitation e-mail links `#competitions` (Art. 14);
  the Terms got "Organising events" (V2 only).
  **Texts outside the gate point into V2 sections 21-23** - the online consent screen (`compete.page.consent_privacy`
  links `#online-competitions`), the claim invitation e-mail (`participant_claim_invitation.privacy` links
  `#competitions`) and `data_deletion.content` (what stays after a deletion). **Do not switch `LEGAL_TEXTS_V2` off**
  without changing those texts too - the in-force texts have no such sections or ids.
  **Jan's F7 (2026-12-03, branch `legal-photos-li`):** the online photos rest on legitimate interest for rounds after
  the deploy (section 22's legal basis and "How long", the consent screen became an information screen with the right
  to object and "I understand"); photos taken before December 2026 keep their consent, which can be withdrawn.
  **Store purchases + EULA (Jan, 2026-12-03, same branch):** the Terms' in-app part says billing, cancellation and
  refunds go through the store under its rules and links the store's own refund page (`terms_of_service.store_refund.*`
  by `store_key` - the iOS app links only Apple's, Android only Google's); the web part says its refund terms cover
  Stripe payments only; "Who We Are" adds that Apple's standard EULA applies to the iOS app together with the Terms.
  There is no EU 14-day withdrawal clause in V1 or V2 (nothing to reconcile - adding one is Jan's call).
  **The online venue (branch `venue-privacy`, 2026-12-17; merged only in the release that switches the venue on - go-live
  list in `docs/features/online-competitions/venue.md` §7):** section 22 (and 13, 15, 16, 19, 23,
  `data_deletion.content`) says live video runs through Cloudflare RealtimeKit (not recorded), photos and time-lapses
  of online rounds are stored at Cloudflare R2 in the EU, who can see the puzzle camera, the lounge and the retention table -
  only in the V2 keys (the texts in force have no online section).
- **Flag:** env var `LEGAL_TEXTS_V2` → parameter `legalTextsV2` (`config/services.php`, default `0` as the parameter
  `env(LEGAL_TEXTS_V2)` - no `.env` line needed), injected into `PrivacyPolicyController` and
  `TermsOfServiceController`, passed to the templates as `legal_texts_v2`. Not a Twig global.
- **Production:** **ON** (`1`) on production and sandbox since 2026-12-03 (Jan approved the texts; lily.srv `33bc1e9`).
- **Galleries and event photos (2026-12-08, Jan approved the lines):** privacy sections 16, 19, 21 ("Event photos"),
  23 ("Photos you upload": photo link, galleries, event photos and removal; the legal basis) and the Terms' "Organising
  events" / "Your content" in the V2 keys, 6 locales; the ungated `data_deletion.content` names the Official photos that
  stay with an event (galleries.md §7).
- **Default:** **OFF** (`0`, the code's default - tests and a bare dev setup): both pages render the texts in force (`privacy_policy.content`, `terms_of_service.content`
  - the ones on main before the apps work, only the contact address is the one support address since 2026-12-02) in
  all 6 locales. `1` renders the drafts
  (`privacy_policy.content_v2`, `terms_of_service.general_v2` / `membership_v2` / `store_membership_v2` / `final_v2`).
  The texts in force got only the fixes of statements that were already false (2026-12-03): the Apple refresh token
  (section 8), what is kept after a deletion (section 16 - reports and moderation records), monthly or yearly, the
  closed ODR platform; `data_deletion.content` (not gated) names the same exceptions.
- **Gated files:** `templates/privacy-policy.html.twig`, `templates/terms-of-service.html.twig` - the only places that
  use the drafts' keys (no sign-up text, report form or support page carries draft content).
  Tests: `ContactControllerTest::testWithTheFlagOffTheLegalPagesKeepTheTextsInForce` (every locale: the text in force,
  no heading only the drafts have, no "24 hours", no apps section); the drafts' own tests switch it on.
- **Caveat while off:** the apps show the old Terms too, which are all about the Stripe membership - fine for the closed
  test, but **turn it on before any store review** (G-B privacy policy, G-TF terms; V1-PLAN.md).
- **Remove when:** now (approved and on in production since 2026-12-03 - `docs/TODO.md`): a cleanup PR: the `*_v2` keys
  become `privacy_policy.content` / `terms_of_service.*` (general, membership, store membership with `store.*` /
  `store_company.*`, final), the old `content` keys, the parameter and this entry go.

## The apps' social sign-in callback, per platform (`NATIVE_AUTH_HTTPS_CALLBACK_*`, `NATIVE_AUTH_SCHEME_FALLBACK_*`)

- **Feature:** `docs/features/mobile-apps/social-sign-in.md` "Verified https callback" and "Callback policy":
  `NativeAuthCallbackPolicy`, read by `NativeAuthBeginController` (https offered?) and `NativeAuthStartController`
  (custom scheme allowed?).
- **Flags** (env → bound parameters, `config/services.php`, defaults there and in `.env`):
  - `NATIVE_AUTH_HTTPS_CALLBACK_IOS`, `NATIVE_AUTH_HTTPS_CALLBACK_ANDROID` - `begin` asks shells that advertise
    `social-sign-in-https` to use the claimed https callback. **Default off** (`0`).
  - `NATIVE_AUTH_SCHEME_FALLBACK_IOS`, `NATIVE_AUTH_SCHEME_FALLBACK_ANDROID` - whether `start` accepts the custom-scheme
    mode at all on that platform (judged by the system browser's user agent). `0` closes the downgrade: no token ever goes
    through the custom scheme there, our shells' fallback included. **Default on** (`1`). `begin` also tells the shell
    its own platform's value as `schemeFallback` (R3-2): shells from 2026-12-04 switch to the scheme after a cancelled
    https attempt only while it is true.
  - Tests: `.env.test` switches the https callback on; `NativeSocialSignInTest` swaps the policy service for the rest.
- **Rollout:**
  1. First deploy: https `0`/`0`, scheme `1`/`1` = exactly today's behaviour (custom scheme + confirmation page).
  2. After the association files are reachable from outside (sandbox gate, bot-blocker, CrowdSec) and the device walk
     passed on a platform: that platform's `NATIVE_AUTH_HTTPS_CALLBACK_*=1`. Watch `native_auth` in Loki
     (`https_callback_page` with `has_token`, `start` with `fallback: true`).
  3. iOS, once https works there **and the minimum iOS version/build is a binary that reads `schemeFallback`**
     (`NATIVE_APP_MIN_VERSION_IOS` / `NATIVE_APP_MIN_BUILD_IOS` - an older shell latches to the scheme after any cancel
     and would be refused until the app is force-quit): `NATIVE_AUTH_SCHEME_FALLBACK_IOS=0`. Android: keep `1` until Auth
     Tab coverage is known (`begin` with `offered: scheme` on Android) - residual risk documented in social-sign-in.md.
- **Kill switch:** any of them back without a release; flows already started keep their mode.
- **Remove when:** both platforms run https with the scheme closed for a while - then the https switches go (always on)
  and the scheme switches stay as the policy.

## In-app store billing: sandbox purchases (`STORE_BILLING_ACCEPT_SANDBOX`)

- **Feature:** in-app store billing (`docs/features/mobile-apps/research/H-billing-verification.md`, as built in
  `docs/features/mobile-apps/STATUS.md` "In-app billing - server"): App Review and TestFlight buy in Apple's sandbox
  against production, Google license testers make test purchases - recorded as `store_subscription.environment =
  sandbox`.
- **Flag:** env var `STORE_BILLING_ACCEPT_SANDBOX` (bool, `.env` default `1`) → `StoreBillingSettings::$acceptSandbox`.
  `1` = sandbox purchases give membership for their (compressed) sandbox life; `0` = refused: still recorded in the
  ledger, never a membership's writer, a sandbox writer loses access at its next sync, an unacknowledged Google test
  purchase is left to Google's automatic refund. Refuse-only - V1-PLAN §5.2 / §7 row 5, accepted by Jan 2026-12-02.
- **Removal:** a permanent switch (App Review keeps buying in the sandbox for every release); not a Twig global.

## In-app store billing: selling per app (`STORE_BILLING_ENABLED_IOS`, `STORE_BILLING_ENABLED_ANDROID`)

- **Feature:** membership sold inside the apps through the App Store / Google Play (`docs/features/mobile-apps/STATUS.md`
  "Stream: billing", runbook `docs/features/mobile-apps/billing-runbook.md`). The shells advertise the
  `store-subscription` bridge component by default (`MSP_STORE_BILLING`, `-Pmsp.storeBilling`) - this server switch
  decides whether that binary actually sells, so a build released before the store's products exist never shows an
  empty paywall.
- **Flag:** env vars `STORE_BILLING_ENABLED_IOS` / `STORE_BILLING_ENABLED_ANDROID` (bool, `.env` default `0`, `.env.test`
  `1`) → `StoreBillingSettings::sellsIn(Platform)`, read by `PlatformDetector::sellsInApp()` (and so
  `sells_membership()`, the membership page) and by `NativeAppPurchaseGuardSubscriber` for every
  `#[OnlyInNativeApp(bridgeComponent: 'store-subscription')]` route. Not a Twig global.
- **Off:** the app gets the members' status page as before billing - no paywall, no Manage / Restore, members-only locks
  and teasers without a membership link (and never a web purchase link, D5); `POST /native/store/{apple,google}/purchases`
  and `GET /native/store/apple/intro-eligibility` answer 404. Store notifications, the reconcile and `/admin` keep
  working (server to server). Pinned by `NativeAppPurchaseCanaryTest::testASellingBinaryOfAPlatformSwitchedOffSellsNothing`
  / `testAndroidHasItsOwnSwitch`.
- **Needs `LEGAL_TEXTS_V2`** (review S5): `sellsIn()` is false while the Terms drafts with the in-app subscription
  section are off - the reconcile warns when a selling switch is on without them. Tests count the drafts as published
  for billing (`config/services_test.php`), the gate itself is unit tested (`StoreBillingSettingsTest`).
- **Turn on** per platform only after that store's console products exist and a sandbox purchase passed against the
  host (billing-runbook.md). A server gate only narrows (D7): switching it off again hides the paywall in a reviewed
  binary, it never adds a capability the review did not see.
- **Removal:** once both stores sell in production for a release - then the component alone decides again.

## In-app store billing: percentage vouchers (`STORE_BILLING_DISCOUNTS_IOS`, `STORE_BILLING_DISCOUNTS_ANDROID`)

- **Feature:** a player with a percentage voucher buys a discounted store product (`docs/features/mobile-apps/in-app-discounts.md`).
- **Flag:** env vars with percentages separated by commas (`5,10,15,20`, default empty) → `StoreBillingSettings::discountsIn()`,
  read by `InAppDiscounts` for the paywall, which also asks for app 1.1.0 or newer.
- **Production:** iOS on with `5,10,15,20` since 2026-12-16, Android the same since 2026-12-17.
- **Off (empty):** the paywall says that the discount cannot be used in the app and sells the standard products.
- **Display only:** `StoreDiscountAuthorization` decides who gets a discounted membership, whatever is listed here.
- **Turn on** a percentage only once that store's products of it can be bought.
- **Preview:** `STORE_BILLING_DISCOUNTS_PREVIEW_PLAYERS` (player ids separated by commas, default empty) sees every discount
  before that, still only with a voucher of it: the App Review account and our own test purchases. Empty it afterwards.
- **Removal:** a permanent setting.

## In-app store billing: the free trial in the apps (`STORE_BILLING_OFFER_TRIAL`)

- **Feature:** the stores' free-trial intro offer on the in-app paywall (H §8 option (c), §13.3). **Decided by Jan
  2026-12-02:** a 1-week store intro offer on both stores, eligibility decided by our server (`StoreTrialEligibility`:
  never a store trial for a player who already had the web trial or any membership; no account-age condition - Jan
  dropped the 7 days for the apps and the web). As built: `docs/features/mobile-apps/STATUS.md` "Stream: billing"; console steps:
  `docs/features/mobile-apps/billing-runbook.md`.
- **Flag:** env var `STORE_BILLING_OFFER_TRIAL` (bool, `.env` default `0`) → `StoreBillingSettings::$offerTrial`, read by
  `StoreTrialEligibility::isEligible()` - off means nobody is eligible: the paywall shows no trial line, the Apple
  intro offer eligibility JWS signs `allowIntroductoryOffer: false`, the Android page buys the base plan's offer.
  Not a Twig global.
- **Default:** OFF until the intro offers exist in both consoles and the Apple sandbox spike (H §13.3,
  `allowIntroductoryOffer: false` really suppresses the trial on iOS 17/18) passed - then `1` on production.
- **Removal:** after it has been on in production for a release: drop the flag, the one trial rule stays.

## Membership plan switch (`STRIPE_PLAN_SWITCH_PORTAL_CONFIGURATION`)

- **Feature:** monthly <-> yearly switch on the membership page (`docs/features/stripe.md` "Switching plans")
- **Flag:** env var `STRIPE_PLAN_SWITCH_PORTAL_CONFIGURATION` = id of the Stripe portal configuration that allows the switch (printed by `myspeedpuzzling:stripe:sync-plan-switch-portal`) → `MembershipPlanSwitching::isAvailable()`. Not a Twig global (the membership controller passes `plan_switch_available`)
- **Default:** empty in `.env` (off); `.env.test` sets a dummy id so the page shows the switch in tests
- **Gated:** `templates/membership/_plan_switch.html.twig` (button only - the plan line shows either way), `SwitchMembershipPlanController` (refuses)
- **Removal:** it is configuration, not a rollout flag - stays. Kill switch = empty it

## Shown prediction model (`PREDICTION_SHOWN_MODEL`)

- **Feature:** which model makes the prediction players see - `v3` (the statistical model, `TimePredictionCalculator`),
  `v7` (the candidate model v7, `CandidatePredictionCalculator` - Jan's decision 2026-10-31 after the live paired
  comparison; production since then) or `v8` (v7 whose repeats account for the skill change and the forgetting since
  the last solve, `RepeatSkillModel` - first tries are v7's and stay labelled 7, repeats are labelled 8; until the
  candidate's fit carries the v8 repeat model `v8` shows v7's repeats - `ShownPredictionModel::effective()`) or `v9`
  (v8 whose repeats are corrected by explicit terms, `RepeatCorrectionModel` - repeats labelled 9, first tries v7's;
  until the fit carries `repeat_correction` `v9` shows v8's repeats) or `v10` (v9's correction with the player's own
  recent miss and miss after long breaks - repeats labelled 10; until the fit carries `repeat_correction_v10` `v10`
  shows v9's repeats) or `v11` (v10's repeat moved by terms per gap group, `RepeatRefinementModel` - repeats labelled 11; until
  the fit carries `repeat_refinement` `v11` shows v10's repeats) or `v12` (v11's repeats and v7's
  first tries moved by the player's own record, `OwnRecordModel` - both labelled 12; until it has its own fit `v12` shows v11's) or `v13` (v12's
  repeats moved by how the player's times usually change, `UsualChangeModel` - repeats labelled 13, first tries v12's; until it has its own fit `v13` shows v12's).
  `docs/features/puzzle-intelligence/README.md` "Step 8", "The shown model switch", "Candidate v8", "Candidate v9", "Candidate v10", "Candidate v11", "Candidate v12", "Candidate v13"
- **Flag:** env var `PREDICTION_SHOWN_MODEL` (`v3` | `v7` | `v8` | `v9` | `v10` | `v11` | `v12` | `v13`) → parameter `predictionShownModel` (`config/services.php`),
  read by `#[Autowire(param:)]` as a string and turned into `Value\ShownPredictionModel::fromSetting()` - **an unknown
  value is `v3`**, so set a new one only once every service runs an image that knows it. Not a Twig global
- **Default:** `v3` (`.env`, `.env.test` - every existing test and query budget measures v3; `ShownModelV7Test` boots
  its kernel with `v7`, `ShownModelV8Test` - every v7 test again plus v8's own - with `v8`, `ShownModelV9Test` - every v7
  and v8 test again plus v9's own - with `v9`, `ShownModelV10Test` - every v7, v8 and v9 test again plus v10's own - with `v10`, `ShownModelV11Test` and `ShownModelV12Test` - the same one and two steps further - and `ShownModelV13Test` - v11's again plus v13's own - with `v13`). Production: `v13` since 2026-12-15 22:39 (lily adc67b5, after #893, its own fit and the v13 rows of 171,972 repeats - README "Candidate v13"); `v12` from 2026-12-15 18:23 (lily 45760bb, after #886, its own fit and the v12 rows of 475,807 times - README "Candidate v12"); `v11` from 2026-12-15 15:44 (lily a36891e, after #881, the fit with `repeat_refinement` and the v11 rows of all 176,835 repeats); `v10` earlier on
  2026-12-15 (lily 295f522, after #873, the candidate's fit with `repeat_correction_v10` and the backfill of 176,767 v10
  rows - README "Candidate v10"); `v9` from 2026-12-12 evening (Jan; lily e538b8a, after #812 +
  the long-gap fade #824 and the refit with it - README "Candidate v9"); `v8` earlier on
  2026-12-12 (Jan; lily 533fec4, after the deploy of #786, the candidate's fit with `repeat_skill` and the backfill of
  175,867 v8 rows - README "Candidate v8"); `v7` from 2026-10-31 to 2026-12-12
- **Rollback:** `v12` undoes v13 at once, by this setting only; every older value works the same way. Set to `v3`, every number computed on read (the puzzle page, collections, the Picker and its
  filters, API v1, the Insights estimates) is v3's again at once, nothing is migrated: both models keep being computed
  side by side (`solving_time_prediction`). Stored shown predictions made while v7 was on keep their numbers and say so
  (`prediction_model_version` 7-13), live and reconstructed alike - since 2026-12-09 no run rewrites a stored shown
  prediction (`prediction-history.md` "A shown prediction is frozen"); new ones are v3's again. What reads stored predictions as a model input (the repeats' residuals,
  the time verification) reads the statistical side row of a time labelled 7-13, so it is v3's exactly either way.
  From `v8` back to `v7`: the same - v7's repeat rows keep being written next to v8's; from `v9` back to `v8` likewise, and so on up to `v13` back to `v12`
- **Gated files:**
  - `src/Query/GetPlayerPrediction.php` — `forPuzzle()` (API v1 `me/predicted-time` - the puzzle page shows the
    Insights estimate since the launch, 2026-12-10; the recap's
    fallback while a time is pending reads `PredictionReconstructor` + `ReconstructionScopeProvider` since 2026-12-09); `model: ShownPredictionModel::V3` for the time verification's form check
  - `src/Query/GetPlayerPredictions.php` — API v1 puzzles, the Insights rating and
    radar, the analytics studio, the Picker's filters (`forAllSolvedPuzzles()`, `candidatePaces()` for its SQL - its cards show the
    Insights estimate since the launch, 2026-12-10)
  - `src/Query/GetPuzzlePickerSuggestions.php` — the pre-LIMIT centre: `CandidateCentreSql` instead of
    `StatisticalInputsSql::centreSql()`
  - `src/Query/GetPersonalEstimates.php` — the Insights personal estimates
  - `v8` only: `GetCandidatePrediction::skillRepeatOf()` in each reader above (the repeat's first-try view: the
    single-puzzle reader one statement more, the bulk reader its candidate statement over the solved puzzles asked for)
  - `v9` only: `GetCandidatePrediction::correctedRepeatOf()` on v8's in each reader above - its inputs
    (`StatisticalInputsSql::repeatVolumeColumns()`, two counts) ride statements that already run: the one-puzzle
    candidate statement, the bulk reader's ratio statement, the estimates statement's player row; none at `v8` (the add of a
    repeat: one small statement in v9's own savepoint, once the fit carries the correction)
  - `src/Services/PuzzleIntelligence/SolvingTimePredictor.php` — the live shown prediction of an added time (and its
    candidate row, whatever `PREDICTION_CANDIDATE_ROWS` says)
  - `src/MessageHandler/BackfillSolvingTimePredictionsHandler.php`, `src/ConsoleCommands/BackfillSolvingTimePredictionsConsoleCommand.php`
    — the shown prediction of a pending / re-evaluated time (through `ReconstructionScopeProvider`, also used by the
    back-dated add in `SolvingTimePredictor` and the recap's fallback in `GetSolvingTimePrediction`)
  - `src/Query/GetPredictionCalibration.php` — the calibration report reads the shown model's live rows
  - `src/Services/PuzzleIntelligence/ImageEstimates/ImageEstimateGate.php` — which rules open a picture-only first try:
    gate v2's while v3 is shown, gate v3 (the picture model's ranking + v7's own k = 0 picture-only numbers, a gate v3
    record) while v7 or later is shown (`docs/features/insights/image-estimate-gates.md` "Gate v3")
- **Not gated (on purpose):** the time verification (`GetSuspiciousTimeCandidates`, `SingleTimeSuspicionCheck`) - it keeps
  the statistical model's expectations; the fits, the batch and the side-by-side rows (both models always)
- **Remove when:** v7 has been shown for the rollback window without a flip back (docs/TODO.md "Shown prediction model
  switch v3 → v7")

## Candidate prediction model rows (`PREDICTION_CANDIDATE_ROWS`)

- **Feature:** the candidate prediction model's (v4-v13) rows of `solving_time_prediction` -
  `docs/features/puzzle-intelligence/prediction-history.md` "The candidate model (v4)"
- **Flag:** env var `PREDICTION_CANDIDATE_ROWS` → parameter `predictionCandidateRows` (`config/services.php`), read by
  `#[Autowire(param:)]`. Not a Twig global
- **Default:** `0` (`.env`, `.env.test` - every query budget test measures the production default;
  `CandidatePredictionsSideBySideTest` switches it on before its kernel boots). Turned on by hand after the first manual
  fill (`backfill-solving-time-predictions --candidate`), so the 4×-daily backfill cron does not start listing every solo
  time by itself
- **Gated files:**
  - `src/Services/PuzzleIntelligence/SolvingTimePredictor.php` — the live candidate row of an added time
  - `src/MessageHandler/BackfillSolvingTimePredictionsHandler.php` — candidate rows of the backfill (also when the
    message asks: `BackfillSolvingTimePredictions::$candidateRows`)
  - `src/ConsoleCommands/BackfillSolvingTimePredictionsConsoleCommand.php` — the work list's candidate condition;
    `--candidate` forces it
- **Not gated:** the candidate's own commands (`fit-candidate-prediction-model`, `refresh-candidate-prediction-evidence`) -
  their tables are read only by the candidate
- **Remove when:** the v3 path is removed (the candidate has been the shown model since 2026-10-31)

## Pair/team prediction rows (`PREDICTION_GROUP_ROWS`)

- **Feature:** the pair/team prediction model's daily rows (never shown themselves; the shown one is
  `group_shown`, not behind this flag) of `solving_time_prediction` - predictors `group` and
  `group_baseline` - `docs/features/puzzle-intelligence/README.md` "Pair and team predictions",
  `prediction-history.md` "Pair and team predictions"
- **Flag:** env var `PREDICTION_GROUP_ROWS` → parameter `predictionGroupRows` (`config/services.php`), read by
  `#[Autowire(param:)]`. Not a Twig global
- **Default:** `0` (`.env`, `.env.test`). Turned on by hand after the first fill (`fit-group-prediction-model --rows`)
- **Gated files:**
  - `src/MessageHandler/FitGroupPredictionModelHandler.php` — the daily job writes rows only while 1 (or with
    `--rows`, `FitGroupPredictionModel::$writeRows`)
- **Not gated:** the fit itself (`group_prediction_fit`, read only by the pair/team model); nothing on the add-time path
  exists to gate - an added pair/team time costs no statement either way
- **Remove when:** pair/team predictions are shown (a decision of their own) or dropped

## Home feed guest cache (`HOME_FEED_GUEST_CACHE`)

- **Feature:** a guest's Home feed rows (no viewer, default settings) kept for 30 seconds with their read mark
  (`HomeFeedGuestCache`, docs/features/home-feed/phase-2-feed.md "As built")
- **Flag:** env var `HOME_FEED_GUEST_CACHE` (`config/services.php`, default `1` as an `env(...)` parameter - no `.env`
  line), `0` in `.env.test` (tests seed rows and read again within one kernel; `HomeFeedActionsTest` switches it on)
- **Default:** on. Kill switch: `0` - every guest reads the statement live
- **Remove when:** never planned - a switch for load testing and tests, like `TIMES_BOARD_GUEST_CACHE`

## Puzzle Q&A (`FEED_QA`)

- **Feature:** puzzle Q&A - the puzzle page's "Tips and questions" section and its entry-line items, the Q&A page
  (`puzzle_qa_list`), the question page, asking / answering / tips / Helpful, routing a question to the players who
  solved the puzzle, the feed's question card and its Customize kind "Questions for you", the three notification types
  (`PuzzleQuestionAsked`, `PuzzleQuestionAnswered`, `PuzzleAnswerHelpful`) and the `questions` push category, the two
  switches in Edit profile, the `puzzle_qa_entry` report type, "Your questions and tips" (`puzzle_qa_mine`, `/my-questions`,
  linked from Edit profile) and the `private_profile_help` variant naming comments, questions, answers and tips
  (docs/features/home-feed/phase-5-puzzle-qa.md)
- **Flag:** env var `FEED_QA` → parameter `feedQa` (`config/services.php`, default `0` as an `env(...)` parameter -
  **no `.env` line**), bound as `$feedQa` → `PuzzleQaFeature` (`src/Services/PuzzleQa/`): `isVisible()` (the session:
  `ADMIN_ACCESS`, or the flag on - guests included), `isOnFor()` (a routed receiver, a notification's reader - no
  session), `isOn()` (SQL); Twig `puzzle_qa_visible()`
- **Independent** of applause and comments (their flags `FEED_REACTIONS` / `FEED_COMMENTS` were retired 2026-12-11)
- **Default:** off. Every `puzzle_qa_*` route and the question card's `hub_feed_*` routes answer **404** to everybody but
  an admin (`PuzzleQaGateTest`, `HomeFeedGateTest`); the puzzle page, Home and the bell are statement for statement
  today's (no section, no entry-line items, no card, the three types dropped from list and badge); **only admins are
  routed to** - an admin's question on production reaches only admins who solved the puzzle. A hidden push category
  keeps its stored value when the page is saved
- **Guests:** the flag also opens the anonymous guest view (2026-12-11, phase doc "As built: the guest view"): tips and
  answered questions with their answers, no names, private authors left out, on the puzzle page, the Q&A page and the
  question page, edge-cached 60 s; the sitemap's `lastmod` takes those entries' changes (`GetPuzzleIdsForSitemap::qaChange()`)
  only while the flag is on. A guest has no admin flag - while dark a guest sees exactly the page of before
- **State: ON for everybody on production and the sandbox since 2026-12-11** (Jan: "run it for everyone publicly,
  we will try it out on public"; lily.srv `apps/myspeedpuzzling/compose.yaml` every PHP service + the sandbox's
  `x-app-env`)
- **Switch on (Jan) - the plan before:** the sandbox first (`FEED_QA=1` for the sandbox only - the routing loop is walked there, the
  8-step checklist in docs/features/home-feed/phase-5-puzzle-qa.md "Rollout"); production after his walk (web, iOS,
  Android) - the privacy policy section and the data download's `puzzle_qa` section are live (2026-12-11) - after the
  mobile-apps UGC checklist names Q&A, and not while an iOS App Review runs. Kill switch
  `0`: the section, the card, the guest view and the rows disappear at once; routing stops; data stays
- **Remove when:** a few weeks after on for everybody

## "What did you solve?" on puzzles that come in bags (`BAG_QUESTION`)

- **Flag:** env var → parameter `bagQuestion` (`config/services.php`, no `.env` line) → `BagQuestionFeature`. Values `nobody` |
  `admins` | `everybody` (`SideMenuAudience`).
- **Default: `everybody`** (Jan, 2027-01-01: live for everybody at once).
- **Gates:** the question in the add and edit form and the card after a saved bag (`docs/features/bag-question.md`). An answer
  that was sent is honoured whatever the switch says: one bag is never saved as the whole.
- **The way back:** `nobody`. Bags added before stay ordinary puzzles.
- **Remove when:** everybody has had it for a few weeks.

## Puzzle chess (`PUZZLE_CHESS`)

- **Feature:** two people, one puzzle, one phone between them, each half with its own clock (`docs/features/puzzle-chess.md`)
- **Flag:** env var → parameter `puzzleChess` (`config/services.php`, **no `.env` line**) → `PuzzleChessFeature::isOn()`. Values `nobody` |
  `admins` | `everybody` (`SideMenuAudience`); any other word = `nobody`. One switch for the website and both apps
- **Default: `admins`.** Everybody else gets a 404. The page is linked from nowhere yet and `noindex`
- **Also behind it:** `POST /api/puzzle-chess`, "Our games" and the page of one game (404 while off), the games in the data download and the line about them on its page. What the server
  keeps stays there while the switch is off, and goes with the account
- **Kill switch:** `nobody`. A game kept on a phone stays there and is not shown. The page's copy for a moment without a signal exists only with
  `everybody` and goes with the next 404 of the page
- **Before `everybody`:** a game on a real iPhone and a real Android phone, in the browser and in the app; a link to it; whether it stays `noindex`
- **Remove when:** a few weeks after on for everybody

## The list under a field goes down to the keyboard (`LISTS_TO_KEYBOARD`)

- **Feature:** on a phone a tap into Brand, Puzzle, Artist, Event or another field with a list brings the field to the top, its list goes down to
  the keyboard and ends inside a row, with an × beside the field's words (`docs/design-system/forms.md` "On a phone the list goes down to the keyboard")
- **Flag:** env var → parameter `listsToKeyboard` (`config/services.php`, **no `.env` line**) → `ListsToKeyboard::isOn()`, Twig
  `lists_to_keyboard_is_on()` → `<body class="lists-to-keyboard">`, which the scripts ask. Values `nobody` | `admins` | `everybody`
  (`SideMenuAudience`); any other word = `nobody`. One switch for the website and both apps
- **Default: `admins`.** Everybody else keeps the 200 px of before on the website and today's list in the apps
- **Never**, whatever the switch says: the pages of `OnlineEventPages::includes()`
- **Not behind it:** typed letters are bold in every list
- **Kill switch:** `nobody`; the next page has the lists of before
- **Before `everybody`:** a walk of the add form on a real iPhone (Safari and app) and a real Android phone (Chrome and app)
- **Remove when:** a few weeks after on for everybody, with `listEnd()` and the 320 px in `native_keyboard_fields_controller.js`

## A stopwatch for several people (`STOPWATCH_TOGETHER`)

- **Feature:** a stopwatch is prepared with the people it is for, and more can be added to it (`docs/features/stopwatch.md` "Together").
  With it on, the stopwatch's page offers people and the puzzle before Start, and a clock for each with one common start ("Own pace").
  Who is added to such a one is told ("The invitation")
- **Flag:** env var → parameter `stopwatchTogether` (`config/services.php`, **no `.env` line**) → `StopwatchTogether::isOn()`. Values
  `nobody` | `admins` | `everybody`; any other word = `nobody`
- **Default: `everybody`** since 2027-01-01. The page of a fresh stopwatch costs two statements more, every other page none
- **Back to `admins`:** the one line in `config/services.php`, or the variable on the server. For everybody else `/stopwatch-people/new` and
  `/stopwatch-people/{id}/add` then answer 404, and the page is as before, except for a stopwatch that has people already: it keeps its row,
  "Back to 0:00" and the people in the save form. An admin can add anybody, but only admins are told (`isOnFor()` the receiver), and only they see
  the switch in Settings → Privacy
- **Not on the pages of online events** until 28 February 2027: they name one live topic less (`mercure_subscribe_topics()` in `base.html.twig`)
- **Kill switch:** `nobody`. Nobody is added any more; a list that exists is still shown, people can be taken off it, and "Back to 0:00"
  keeps it. No join code opens anything (`isOnForSomebody()`), who has joined stays in
- **Remove when:** a few quiet weeks after on for everybody, with the audience check of the invitation (`docs/TODO.md`)

## One clock on several phones (`STOPWATCH_SAME_CLOCK`)

- **Feature:** who solves one puzzle together has the same stopwatch on every phone, and anybody starts, stops and continues it
  (`docs/features/stopwatch.md` "The same clock")
- **Flag:** env var → parameter `stopwatchSameClock` (`config/services.php`, **no `.env` line**) → `StopwatchSameClock::isOnFor()`. Values
  `nobody` | `admins` | `everybody`; any other word = `nobody`. **The owner of the stopwatch is asked, not who joins**
- **Default: `admins`** (since 2027-01-02, for the try with two phones). An admin's stopwatch can be joined by whoever has its code. Everybody
  else's stays one of one phone, or "Each their own time" (`SameClockForAdminsTest`)
- **Only joining asks it** (the code, the list, an invitation), and what leads to it on the owner's page: "Show a code" in "Who is solving", "Add and invite". Back to `nobody`: nobody new comes in, a clock several people are in goes on until its result is
  saved
- **Needs `STOPWATCH_TOGETHER`** as well: without it no code opens anything
- **Before `everybody`:** the joining page walked inside both apps, and the measurement with two phones
- **Remove when:** a few quiet weeks after on for everybody

## The website's bar on a phone (`PHONE_BAR_WEB`)

- **Feature:** the five places at the bottom of the website up to 575.98 px, the header that goes with them, the menu behind its ☰ and the page Me
  (`docs/design-system/phone-bar.md`)
- **Flag:** env var → parameter `phoneBarWeb` (`config/services.php`, **no `.env` line**) → `PhoneBar::isOn()`, Twig `phone_bar_is_on()`. Values
  `nobody` | `admins` | `everybody` (`SideMenuAudience`); any other word = `nobody`
- **Default: `admins`.** Everybody else keeps the header of before, byte for byte. The address of Me answers whoever asks, only the bar links it
- **Never**, whatever the switch says: the apps, and the pages of `OnlineEventPages::staysLight()`
- **Kill switch:** `nobody`; the next page has the header of before
- **Remove when:** a few weeks after on for everybody, with the old header below 576 px

## The apps' menu under the page (`SIDE_MENU_IOS`, `SIDE_MENU_ANDROID`)

- **Feature:** the ☰ on the left of a tab's first page that slides the page aside and shows the menu under it
  (`docs/features/mobile-apps/side-menu.md`)
- **Flags:** one env var per phone → parameters `sideMenuIos` / `sideMenuAndroid` (`config/services.php`, **no `.env`
  line**) → `NativeSideMenu::isOffered()`, Twig `native_side_menu_is_on()`. Values `nobody` | `admins` | `everybody`
  (`SideMenuAudience`); any other word = `nobody`
- **Status: everybody** by default, on both phones, guests too. An app without the name `side-menu` in
  its user agent (1.3.1 and older) keeps the ☰ and the menu of before whatever the switch says. The menu's own addresses answer always, nothing links them
- **Goes with it:** the shortcuts on Puzzles and Community (`docs/design-system/shortcuts.md`): some pages of the menu of
  before are only there (`MOVED` in `NativeSideMenuTest`)
- **Kill switch:** `nobody`; the next page an app opens has today's ☰ again
- **Remove when:** no supported version of the apps is older than the first one with the menu

## Times boards: the shared snapshot (`TIMES_BOARD_SNAPSHOT`) and the guest cache (`TIMES_BOARD_GUEST_CACHE`)

- **Feature:** the ladder's Times boards (`GetFastestPlayers` / `GetFastestPairs` / `GetFastestGroups::window()`,
  `docs/performance-optimizations.md` "Server time of the lazy parts", `.claude/rules/features/results.md`).
  - `TIMES_BOARD_SNAPSHOT` - `TimesBoardSnapshot`: every entry's best time per board (type + piece count) kept for
    10 minutes and shared by every viewer who hides nobody; each read checks it against the database (who may stand on
    the board, the country, a changed or deleted stored best) and reads new times and the viewer's own live.
  - `TIMES_BOARD_GUEST_CACHE` - `TimesBoardGuestCache`: a guest's whole board rows for a minute.
- **Flag:** env var → `$enabled` of the service (`config/services.php`, default as an `env(...)` parameter - no `.env`
  line needed). Both `0` in `.env.test` (a query test reads a board, changes times and reads it again within one
  kernel); `TimesBoardSnapshotTest` and the board canaries' "with the shared snapshot" variants
  (`tests/TimesBoardSnapshotSwitch.php`) switch the snapshot on.
- **Default:** `1` (on) for both - the snapshot since Jan's call of 2026-12-05. Measured on production that day (EXPLAIN,
  statement + planning): solo 500 live 112 ms, snapshot hit 63 ms, miss 157 ms (building it costs 118 ms); pairs 500
  live 109, hit ~69, miss ~110; teams boards about even (their pool is 20 ms). The solo boards hit ~57 % of page views
  (Tempo, 96 h, 10-minute snapshot) against a break-even of ~48 %, and "Show more" / the gap row nearly always hit.
- **Turn off:** set the variable to `0` on the box (production `.env` / compose) and restart the web containers -
  every board is then read live, as before 2026-12.
- **Removal:** kill switches for a cache, not rollout flags - keep them.

## Background photo uploads (`DIRECT_PHOTO_UPLOADS`)

- **Feature:** the add/edit-time form and multiscan quick-add upload each photo in the background, straight to object
  storage, and save with a token (`docs/features/photo-uploads/README.md`)
- **Flag:** env var `DIRECT_PHOTO_UPLOADS` → parameter `directPhotoUploads` (`config/services.php`), exposed as Twig global
  `direct_photo_uploads`. Twig global — keep it resolvable in `.env` (see the operational note at the top).
- **Default:** **ON** (`1`) from launch. It is the kill switch: `0` makes the pages stop asking (photos go with the form,
  as before) and `PhotoUploadStartController` answer 404 `disabled` to a page still open from before. The browser also
  falls back to the plain form by itself whenever an upload cannot work, so the switch is for "it works but misbehaves".
- **Gated files:**
  - `templates/_solving_time_form.html.twig` — the `submit-prevention` upload values
  - `templates/multiscan/index.html.twig` — the `multiscan` upload values
  - `src/Controller/PhotoUploadStartController.php` — 404 while off
- **Remove when:** a few weeks of telemetry without trouble — then drop the flag, keep the code paths.

## Result photos: up to 5 per result (`RESULT_PHOTOS`)

- **Feature:** the photo row of the add/edit-time form and the separate step saving photos 2-5
  (`docs/features/result-photos.md` "As built: phase 1")
- **Flag:** env var `RESULT_PHOTOS` → parameter `resultPhotos` (`config/services.php`), read only by
  `ResultPhotosForm::isEnabled()` (also needs `directPhotoUploads` - photos 2-5 travel only as tokens).
- **Default:** **ON** (`1`). It is the kill switch: `0` = the form is the single photo field again and a submitted row
  is ignored; photos already saved stay shown.
- **Gated files:** `src/Services/ResultPhotos/ResultPhotosForm.php` (`forForm()` null → `_solving_time_form.html.twig`
  shows the old field; `saveSubmitted()` / `coverBeforeEdit()` do nothing)
- **Phase 2** (Show to others): `0` also hides the form's "Show to others" switch and saves no switch; what is already
  switched on stays shown to visitors (the read side, the viewer, reports and the Edit profile card are not gated - to
  take every photo off for visitors, switch them off in SQL: `UPDATE result_media SET photos_public = false`).
- **Phase 3** (photo links, "See all" grids, leaderboard camera): not gated either - they list what is switched on, so
  the same SQL takes them off.
- **Remove when:** phase 2 has been live a few weeks without trouble - then drop the flag, keep the fail-open step.

## "Don't show this result yet" in the add form (`HIDDEN_RESULTS`)

- **Feature:** hidden results - a result saved hidden until a set time or the start of an event round, then added as a
  normal result (`docs/features/hidden-results.md` §15 "As built (P1)")
- **Flag:** env var `HIDDEN_RESULTS` → parameter `hiddenResults` (`config/services.php`), read by
  `AddFormHiddenUntil::isEnabled()` (the form) and `ApiHiddenResultCheck::isEnabled()` (API v1, P2).
- **Default:** **ON** (`1`). It is the kill switch: `0` = the add form has no field (its bytes as before: the partial
  is included only while `forForm()` gives a state). A page rendered before the switch went off that asks to hide the
  result is refused with a 422 (`isRequestedWhileSwitchedOff()`, "nothing was saved") - never saved publicly instead;
  the form comes back without the field, so the next Save is the player's informed public save. API v1: `0` = a
  `POST /me/solving-times` with `hidden_until` / `hidden_until_round_id` is a 422 on that field ("switched off",
  nothing saved) - never a shown result instead; without the fields the create is as always.
- **Not gated on purpose:** the owner's "Hidden for now" block and its actions (also `GET` / `PATCH` / `DELETE
  /api/v1/me/hidden-results`), the notifications, the delayed release
  message and the safety-net command `myspeedpuzzling:release-hidden-results` - nothing already waiting may get stuck.
- **Secret round puzzles (P3, §8):** `0` also closes the organisers' way to save a secret puzzle's result hidden - the
  add form's notice is the old "save times after the reveal" again (`PuzzleAddController` asks `isEnabled()`), and a
  submit is refused as before. Rows already waiting for a reveal keep waiting and are released as usual.
- **Gated files:** `src/Services/HiddenResults/AddFormHiddenUntil.php` (`isRequested()`, `isRequestedWhileSwitchedOff()`, `forForm()`), used by
  `PuzzleAddController`; `src/Services/HiddenResults/ApiHiddenResultCheck.php` (`isEnabled()`), used by
  `CreateSolvingTimeProcessor::createHidden()`.
- **Remove when:** P1 has been live a few weeks without trouble and P2 (API v1) has shipped - then drop the flag.

## Boxes in the add form (`BOXES_IN_ADD_FORM`)

- **Feature:** a scanned barcode of a box with several puzzles asks "Which puzzle from the box is it?", a new puzzle can be
  marked as part of a box, and the result page offers the next one (`docs/features/multi-box/README.md` "As built: part 3").
- **Flag:** env var `BOXES_IN_ADD_FORM` → parameter `boxesInAddForm` (`config/services.php`, default `1` as an `env(...)`
  parameter), read by `ScannedBoxesForForm` and `AddFormSameBox`.
- **Default:** **ON** everywhere - a **kill switch**, because this form must never break: set `BOXES_IN_ADD_FORM=0` (Infisical, then
  a deploy) and the form is what it was before. Multiscan, the box page and the moderators' pages do not ask it.
- **Remove when:** it has been live a few weeks without trouble.

## "Who can see this puzzle?" in the add form (`ONLY_ME_IN_ADD_FORM`)

- **Feature:** a new puzzle can be kept for the player alone, in a collection or with a solve
  (`docs/features/data-import/unlisted-puzzles.md` "On the add form").
- **Flag:** env var `ONLY_ME_IN_ADD_FORM` → parameter `onlyMeInAddForm` (`config/services.php`, default `1` as an `env(...)`
  parameter), read by `AddFormWhoSees`.
- **Default:** **ON** everywhere - a **kill switch**, because this form must never break: set `ONLY_ME_IN_ADD_FORM=0` (Infisical,
  then a deploy) and the form is what it was before. A page opened before that still asks for "Only me": it is refused once
  and says so, never saved for everybody instead. Private puzzles that are there already stay in their collections.
- **Remove when:** it has been live a few weeks without trouble.

## The photo of the box in the add form (`BOX_PHOTO_IN_ADD_FORM`)

- **Feature:** "The box" beside the photos of the finished puzzle in the add and the edit form, while the puzzle has no picture of
  its box (`docs/features/result-photos.md` "The photo of the box").
- **Flag:** env var `BOX_PHOTO_IN_ADD_FORM` → parameter `boxPhotoInAddForm` (`config/services.php`, default `1` as an `env(...)`
  parameter), read by `ResultBoxPhoto`. Off as well while `RESULT_PHOTOS` is.
- **Default:** **ON** everywhere - a **kill switch**, because this form must never break: set `BOX_PHOTO_IN_ADD_FORM=0` (Infisical,
  then a deploy) and the form is what it was before. "Suggest a change" does not ask it.
- **Remove when:** it has been live a few weeks without trouble.

## Back keeps what was typed into the add form (`ADD_FORM_KEEPS_TYPED`)

- **Feature:** a filled add form that was left for another page is there again on Back (`assets/form_set_aside.js`,
  `.claude/rules/features/add-form.md`).
- **Flag:** env var `ADD_FORM_KEEPS_TYPED` → parameter `addFormKeepsTyped` (`config/services.php`, default `1` as an `env(...)`
  parameter), read by `AddFormSetAside`: without it the form has no mark, and the script leaves such a form alone.
- **Default:** **ON** everywhere - a **kill switch**, because this form must never break: set `ADD_FORM_KEEPS_TYPED=0` (Infisical, then
  a deploy) and Back shows a fresh form as before.
- **Remove when:** it has been live a few weeks without trouble.

## Pushes to the lock screen cards (`LIVE_CARD_PUSHES`)

- **What it gates:** what our server sends to the cards on a phone's lock screen (`docs/features/mobile-apps/push-notifications.md` "Lock
  screen cards", "The card of a round"): a stopwatch changed on another device, the end of an iPhone's card two hours after a Stop, and
  everything about the card of a competition round, its switch "Your competitions" in the settings and the card on the pages included.
- **Flag:** env var `LIVE_CARD_PUSHES`, **default `0`** (`.env`), read by `Services\LiveCard\LiveCardPushSwitch`.
- **Off:** nothing is queued or sent. The page still tells its own app about every tap, phones still register their cards' tokens, so
  switching on needs no waiting. A stopped card can stay on an iPhone for up to 8 hours. One clock on several phones has no card
  (`StopwatchCardAccess::mayHaveCard()`).
- **On:** `LIVE_CARD_PUSHES=1` in the environment of the web **and** of the workers (Infisical, then a deploy): the web queues, the workers
  send. Before that: the apps 1.6.0 on a real iPhone and a real Android phone, against APNs and FCM themselves, and the changes of one
  clock on several phones told to everybody in it, for its card comes with this switch.
- **Remove when:** the apps 1.6.0 have been out for a while without trouble; the switch in the player's settings stays.

## Photos of the player's own copy (`COPY_PHOTOS`)

- **Feature:** up to 6 private photos on a collection item ("Your copy"), kept on "Previously owned" and offered to a
  sell/swap listing as public copies (`docs/features/collections/home-collection/README.md` D2/D3). The objects live
  under `private/copies/<playerId>/` in the site's bucket and are shown to the owner through short-lived presigned GET
  URLs - never through the images host.
- **Flag:** env var `COPY_PHOTOS` → parameter `copyPhotos` (`config/services.php`, default `1` as an `env(...)` parameter
  too), exposed as Twig global `copy_photos`. Twig global — keep it resolvable in `.env` (see the operational note at
  the top).
- **Default:** **ON** everywhere (`.env`, dev, tests) since 2026-12-06 (Jan: no gate needed) - a **kill switch**: set
  `COPY_PHOTOS=0` (Infisical, then a deploy) to take the photos off without reverting code.
- **What made it safe to be on:** the lily.srv images nginx answers 404 for every `private/` key - `/original/private/`,
  `/puzzle/private/`, `…/plain/private/` - and accepts only `/preset:<name>/plain/<key>` on presets, so imgproxy's
  base64 source form cannot carry a key past the deny (lily.srv `apps/myspeedpuzzling/nginx-imgproxy.conf`). The dev
  mirror is `.docker/nginx-imgproxy.conf`.
- **Gated files:** `templates/copy_photos/_section.html.twig` (renders nothing - and reads nothing - while off),
  `CopyPhotoUrls` (answers null while off) and every route of `src/Controller/CopyPhotos/` (404 while off:
  `copy_photos_section`, `_attach`, `_upload`, `_remove`, `_move`, `_caption`). The prune command and the export's
  `photos` count run whatever the flag (with the flag off there is nothing to prune and the count is 0).
- **Also gated (S5, home-collection README "Selling and swapping", "On a listing"):** `CopyPhotoUrls::ofOwnPuzzle()` /
  `ofPreviouslyOwnedPuzzle()` answer `[]` while off; `ListingPhotoPicker` offers no picker and `submitted()` answers
  null (a posted picker is ignored - the listing's photos are left alone), so nothing is published while off. Not
  gated: a sale re-points the item's photo rows to "Previously owned" (rows only, nothing shown), the "Previously
  owned" sheet shows the photo count instead of the photos, and photos already published stay on their listings
  (public copies - they exist only if the flag was on).
- **Respects `DIRECT_PHOTO_UPLOADS`:** with that kill switch off the section sends each photo as a file to
  `copy_photos_upload` (the plain form's path) instead of the background upload.
- **Remove when:** a few weeks of photos in production without an incident - then drop the flag, keep the code.

## Spreadsheet import: the safety switch that pauses adding (`data_import_settings.adding_paused`)

- **Feature:** adding an import's rows to the profile (`docs/features/data-import/adding.md` "The switch")
- **Flag:** a row in the database, not an env var (an env var would need every container restarted):
  `data_import_settings.adding_paused` with who flipped it, when and why. Flipped by admins on `/admin/imports`
  (`ChangeImportAddingPaused`; pausing needs a reason; every flip is a warning in the log → Sentry). No row = never
  paused. Read with one indexed statement by `DataImportSettingsRepository::isAddingPaused()` - never cached
- **Default:** off (adding works)
- **Gated:** `AddImportRowsHandler` (answers `paused`, queues nothing), `BeginImportBatchTurnHandler` and
  `ProcessImportBatchHandler` (a running batch stops after the row it is at and waits), `ContinueImportBatchesHandler`
  (the sweeper does not wake paused batches). **Not gated:** reading, mapping, pairing, and Undo - the player's and
  the admins' - which is the point of the switch
- **Switching it on again:** waiting batches go on with the sweeper's next run
  (`myspeedpuzzling:continue-import-batches`, every 5 minutes)
- **Removal:** never - it is a safety switch, not a rollout flag

## Custom fields in the add-result form (`CUSTOM_FIELDS_IN_ADD_FORM`)

- **Feature:** the player's own fields ("My fields") in the add-result form (`docs/features/custom-fields.md` "The add form")
- **Flag:** env var `CUSTOM_FIELDS_IN_ADD_FORM` → parameter `customFieldsInAddForm` (`config/services.php`, with the
  default `1` as the parameter `env(CUSTOM_FIELDS_IN_ADD_FORM)` - no `.env` line needed), injected into
  `Services\CustomFields\AddFormCustomFields`, the Twig function `my_fields_in_add_form()` and the block route. Not a Twig global.
- **Default:** **ON** (`1`). It is the kill switch: `0` = the add form never loads, shows or saves custom fields - it
  is the form of a player without fields for everybody, and a form opened before the flip still saves its result
  (without the fields). The custom fields page, the values form of a result and the result detail's block keep working.
- **Gated files:** `src/Services/CustomFields/AddFormCustomFields.php` (`forForm()` returns null, `saveSubmitted()`
  does nothing) - the block is `templates/my_fields/_add_form_block.html.twig`, included only when `forForm()` gave fields;
  `src/Twig/CustomFieldsTwigExtension.php` (`my_fields_in_add_form()` - the add page's "Add your own field" line and
  fields dialog, `_add_form_area.html.twig`) and `src/Controller/CustomFields/AddFormMyFieldsBlockController.php` (404)
- **Remove when:** never - it is the off switch of an optional part of the app's most important form.

## The new puzzle's artists in the add-result form (`ARTISTS_IN_ADD_FORM`)

- **Feature:** the "Artist" picker under Brand code in the add form's new-puzzle block, saved after the result
  (`docs/features/artists/README.md` "P3")
- **Flag:** env var `ARTISTS_IN_ADD_FORM` → parameter `artistsInAddForm` (`config/services.php`, with the default `1` as
  the parameter `env(ARTISTS_IN_ADD_FORM)` - no `.env` line needed), injected into `Services\AddFormArtists`. Not a Twig
  global.
- **Default:** **ON** (`1`). It is the kill switch: `0` = the add form never renders the picker (`forForm()` returns
  null - the page is the page as it was before, byte for byte, `AddFormArtistsTest`) and never saves artists
  (`saveSubmitted()` does nothing - a form opened before the flip still saves its result and puzzle, without artists).
  The moderators' forms (direct edit, approval queue) keep their picker.
- **Gated files:** `src/Services/AddFormArtists.php`; the picker is rendered by `templates/_solving_time_form.html.twig`
  only when the controller's `add_form_artists` is not null
- **Remove when:** never - it is the off switch of an optional part of the app's most important form.

## The add form's brand + event lists loaded after the page (`ADD_FORM_LISTS_AFTER_PAGE`)

- **Feature:** the add-result form carries only the option each of its brand and "Competition / event" pickers opens
  with; the whole lists are fetched right after the page has drawn (`add_form_brands` / `add_form_competitions`,
  `.claude/rules/features/results.md` "The add form's brand + event lists load after the page") - the brand list was
  ~0.9 MB of the ~1.2 MB page
- **Flag:** env var `ADD_FORM_LISTS_AFTER_PAGE` → parameter `addFormListsAfterPage` (`config/services.php`, with the
  default `1` as the parameter `env(ADD_FORM_LISTS_AFTER_PAGE)` - no `.env` line needed), injected into
  `FormType\PuzzleAddFormType`. Not a Twig global.
- **Default:** **ON** (`1`). It is the kill switch: `0` = the add form embeds both whole lists in the page again and
  carries no `data-brand-options-url` / `data-competition-options-url`, so the pickers fetch nothing - the form as it
  was before (`AddFormPickerListsTest`). The two endpoints keep answering either way (a page opened before the flip).
- **Gated files:** `src/FormType/PuzzleAddFormType.php`; the fetching lives in `time_form_autocomplete_controller.js`
  and `competition_picker_controller.js`, which do nothing without the attributes
- **Remove when:** never - it is the off switch of a change to the app's most important form.

## "I didn't finish within the time limit" in the add/edit-time form (`UNFINISHED_RESULTS_FORM`)

- **Feature:** the switch, pieces placed and the round hint of the add/edit-time form
  (`docs/features/competitions-management/unfinished-results-plan.md`, step 4)
- **Flag:** env var `UNFINISHED_RESULTS_FORM` → parameter `unfinishedResultsForm` (`config/services.php`, with the
  default `1` as the parameter `env(UNFINISHED_RESULTS_FORM)` - no `.env` line needed), injected into
  `Services\UnfinishedResults\UnfinishedResultHint`. Not a Twig global.
- **Default:** **ON** (`1`). It is the kill switch: `0` = the form never asks it - no switch, no `unfinished-result`
  controller, the hint endpoint answers `{"round": null}`, and the add form ignores a posted switch (a page opened
  before the flip saves a finished result as before). An unfinished result **being edited** keeps its switch (on) and
  saves through its own message, so it is never turned into a relax solve; the API (`pieces_placed`), the event results
  import and My data are not affected. It also switches off the **typed time limit** (unfinished-results-plan.md, status
  "typed time limit"): the hint never answers `asksLimit`, so no limit field is shown - an unfinished result being edited
  keeps its stored limit through its handler.
- **Gated files:** `src/Services/UnfinishedResults/UnfinishedResultHint.php` (`forPick()` null),
  `src/Services/UnfinishedResults/UnfinishedResultForm.php` (`state()` null unless the result is unfinished, `check()`
  leaves an edit to its handler), `src/Controller/PuzzleAddController.php` (posted switch dropped),
  `templates/_solving_time_form.html.twig` / `templates/_unfinished_result_fields.html.twig` (nothing rendered)
- **Remove when:** never - it is the off switch of a new part of the app's most important form.

## "When was it?" day suggestion in the add/edit-time form (`EVENT_DAY_HINT`)

- **Feature:** the line under the "Competition / event" picker that offers the event's day for the puzzle when it is
  earlier than the form's date (`docs/features/event-day-hint.md`)
- **Flag:** env var `EVENT_DAY_HINT` → parameter `eventDayHint` (`config/services.php`, default `1` as the parameter
  `env(EVENT_DAY_HINT)` - no `.env` line needed), injected into `Services\EventDayHint`. Not a Twig global.
- **Default:** **ON** (`1`). It is the kill switch: `0` = the form carries no endpoint URL (Twig
  `event_day_hint_enabled()`), so the controller stays idle and asks nothing, and the endpoint
  `solving_time_event_day_hint` answers `{"hint": null}` (a page opened before the flip). Nothing is ever saved by it: the date changes only by the player's tap,
  so switching it off changes no stored data and no save.
- **Gated files:** `src/Services/EventDayHint.php` (`forPick()` null), `src/Twig/EventDayHintTwigExtension.php` +
  `templates/_solving_time_form.html.twig` (no URL)
- **Remove when:** never - it is the off switch of a new part of the app's most important form.

## A far too fast pair/team in the add/edit-time form (`TIME_QUESTION_TOGETHER`)

- **Feature:** the form's "Please check the time before saving" for a pair's or team's time that is far faster than these
  people would need together (`docs/features/suspicious-time-review.md`, "Pairs and teams while typing")
- **Flag:** env var `TIME_QUESTION_TOGETHER` → parameter `timeQuestionTogether` (`config/services.php`, default `1` as the
  parameter `env(TIME_QUESTION_TOGETHER)` - no `.env` line needed), injected into
  `Services\SuspiciousTimes\GroupTimeExpectation`
- **Default:** **ON** (`1`). It is the kill switch: `0` = a pair or team is asked about a far too slow time only, as before;
  a solo time is asked about either way, and the scan judges every saved time whatever the switch says. Nothing stored
  depends on it.
- **Gated files:** `src/Services/SuspiciousTimes/GroupTimeExpectation.php` (`of()` answers null)
- **Remove when:** never - it is the off switch of a question in the app's most important form.

## The online venue's time-lapse (`ONLINE_TIMELAPSE`)

- **Owner:** Jan (online venue, `docs/features/online-competitions/venue.md` §5, part G).
- **Feature:** "Make my time-lapse" on the compete page of a camera round: a picture every 3 s on the filming phone,
  sent in chunks, rendered into a video by the `timelapse` worker (part G's pull request 2), "Your time-lapse is ready"
  (page, bell, push) and watching it (`/en/time-lapse/{videoId}`, the round's results page).
- **Purpose of the switch:** keep the time-lapse invisible and inert until its videos exist. Without it production
  would show the switch in every camera round, and with `ONLINE_MEDIA_PRIMARY_*` empty the chunks would land in the
  site's `S3_*` bucket.
- **Flag:** env var `ONLINE_TIMELAPSE` (`.env` `0`), read in one place: `OnlineTimelapseSettings::isOn()`
  (`#[Autowire(env: 'bool:ONLINE_TIMELAPSE')]`) = the switch **and** the own bucket configured in full
  (`OnlineMediaStores::hasDedicated()`) - switched on without `ONLINE_MEDIA_PRIMARY_*` it still counts as off, so no chunk
  ever lands in `S3_BUCKET` (`OnlineTimelapseSettingsTest`). Not a Twig global - the compete page gets it as
  `timelapse_offered`.
- **The privacy policy follows it:** with the switch (or with the own bucket at R2's `eu` endpoint, `ONLINE_MEDIA_PRIMARY_*`) the policy and the
  data deletion page say more (`legal_text_parts`, venue.md §7) - move `PrivacyPolicyController::UPDATED_ON` when you flip it.
  Turning it off must not hide the promises about data that still exists: read venue.md §7 first.
- **Default:** **OFF** (`.env`, dev, tests). **On in production since 2026-12-28** (Jan: "i want timelapses to be testable",
  before the Canadian online event's tests on 24 + 28 Feb 2027; lily.srv `ONLINE_TIMELAPSE=1` + service `timelapse-consumer`),
  on the sandbox since 2026-12-20. The person's own consent stays off by default when it is on.
- **Off means:**
  - the state's `participant.timelapseOffered` and `participant.timelapse` are false - the phone takes no pictures,
    even with a consent left on the row (`OnlineRoundState`);
  - the phone drops every chunk still on it (`MediaOutbox::dropTimelapse()` on a state with `participant.timelapse`
    false - also after switching off or a withdrawn consent);
  - `templates/compete/_panels.html.twig` renders no `timelapse` mount element and no texts, and
    `assets/online/timelapse_panel.js` mounts only with `timelapseOffered`;
  - `POST /api/compete/{token}/timelapse` answers `404 timelapse_off` (`ApiTimelapseController`);
  - every `timelapse_chunk` presign is refused, `409 timelapse_off` (`RegisterOnlineMediaHandler::admitTimelapseChunk()`);
  - no video is planned or rendered (`PlanOnlineTimelapseRenderHandler`, the Done / last-chunk / round-end triggers ask
    nothing), the compete page gets no `timelapse_video` panel nor its API URL (`GET|POST
    /api/compete/{token}/timelapse/video` = `404 timelapse_off`), the watch / download / share pages 404 and the round's
    results page lists no video (`online_timelapse_videos()` returns `[]` without a statement).
  The prune, the deletions and account deletion handle chunk and video rows whatever the switch.
- **Tests:** `ApiTimelapseControllerTest::testNothingOfItWhileItIsNotOffered()` and
  `OnlineTimelapseWatchTest::testNothingOfItWhileTheTimelapseIsOff()` (off), `::testThePageAndTheStateOfferItWhileItIsOn()`
  (on); the rest of the time-lapse tests turn it on (`OverridesFeatureFlagEnv`, `OnlineTimelapseScene::env()`).
- **Turn on:** when all three are true - (1) the venue's own bucket (`ONLINE_MEDIA_PRIMARY_*`, R2) is configured,
  (2) the `timelapse` consumer runs on lily (`messenger:consume timelapse`, venue.md §5 "As built: G, pull request 2":
  2 CPUs, ~1 GB, the image with ffmpeg), (3) the privacy texts of venue.md §7 are live in 6 locales - then
  `ONLINE_TIMELAPSE=1` on lily. Without the consumer the videos wait in the queue and the panel says "being made".
- **Remove when:** the time-lapse has run at a real event without trouble - then drop the switch, keep the code.

## Voices before pictures on a thin line (`ONLINE_VOICES_FIRST`)

- **Owner:** Jan (online venue).
- **Feature:** when a voice and the pictures both lose packets for 3 s, the participant's page lets the other cameras of the
  strip, the Lounge and a second screen go until the voices are whole again, and takes them back in parts (`venue.md` §2.1
  "Voices first"). The Stage and the page's own camera are never touched.
- **Flag:** env var `ONLINE_VOICES_FIRST` (`.env` `1`), read in one place: `VoicesFirstSettings::isOn()`. A page already open
  keeps what it was loaded with.
- **Default:** **ON** everywhere. It is a way back, should the rule take pictures away wrongly in a real round.
- **Off means:** the page receives every picture as before and measures nothing.
- **Remove when:** a few real rounds ran with it and nobody lost pictures on a good line.

## Participants see each other while they puzzle (`ONLINE_CALLS_WHILE_PUZZLING`)

- **Owner:** Jan (online venue, the call while puzzling).
- **Feature:** a round's "Cameras of the others while puzzling" (Nobody / Only on a second screen / On the filming phone too)
  on its Online timing page. Participants are asked before the start; `docs/features/online-competitions/call-while-puzzling.md`
  "Who is shown".
- **Flag:** env var `ONLINE_CALLS_WHILE_PUZZLING` (`.env` `0`), read in one place: `CallsWhilePuzzlingSettings::isOffered()` =
  the switch **and** live video configured.
- **Default:** **OFF**. Meant for the sandbox until the pages that show the pictures are out.
- **Off means:** the choice is shown nowhere and a save keeps what the round has. It does not stop a round that has it on:
  for that choose "Nobody" there, which works in the middle of a round.
- **Remove when:** the pages are live and one event ran with it.

## The measuring page of the puzzlers' call (`ONLINE_CALL_MEASUREMENT`)

- **Owner:** Jan (online venue, the call while puzzling).
- **Feature:** `/admin/call` (the filming phone) and `/admin/call/pictures` (a computer of ours that sends made-up moving
  pictures): how many pictures of others a phone can receive while it films, takes its regular pictures, records the
  time-lapse and looks for raised hands. Our own tool, linked from nowhere, English only. A finished run's numbers go by
  themselves into `call_measurement_result` (`/admin/call/result`; what the server did not take waits on the phone) and are
  listed at `/admin/call/results`: nothing of the camera, and not who measured.
- **Flag:** env var `ONLINE_CALL_MEASUREMENT` (`.env` `0`), read in one place: `CallMeasurementSettings::isOn()` = the
  switch **and** live video configured.
- **Default:** **OFF** everywhere. Meant for the sandbox during a walk; a run connects 11 people, billed by the minute.
- **Off means:** every address of it answers 404, for admins too. Nothing else changes.
- **Remove when:** the limits of the call are settled and measured - then the switch, the pages, `CallMeasurement*` and the table go.

## The apps are public (`APP_PUBLIC_SINCE_IOS`, `APP_PUBLIC_SINCE_ANDROID`)

**Where:** `AppLaunch` (`config/services.php`, default empty): `/get-app`, Twig `ios_app_is_public()` / `android_app_is_public()` (footer link, the buttons on the Puzzle Tracker App page, "The Android app is coming soon" there while only iOS is out - web only), the start of every period on `/admin/apps` (the earlier of the two days).
**Value:** the UTC day (`Y-m-d`) that app became public in its store; empty, invalid or in the future = not public, nothing links to that store. **Set each on its own launch day** on lily, once the store page answers (`docs/features/mobile-apps/store/launch-plan.md`).
**Remove when:** the apps are out and stay out - keep the day itself, the statistics start from it.

## The dark look (`DARK_MODE`)

- **Feature:** the dark look of the website and of the pages inside the apps, with the choice Automatic / Light / Dark (`docs/features/dark-mode.md`)
- **Switch:** `PageAppearance::isOffered()` - `DARK_MODE` (`config/services.php`, default `everybody`): `nobody`, `admins` or `everybody`; any other word means `nobody`, every page asks it. On top of it the build must have the sheet `dark` and an app must carry the bridge component `appearance`
- **Status: everybody**, guests too, since app 1.4.0 came out (Jan, 2026-12-28). The website follows the device from the first page on, with the message "Dark now follows your device." once and the page "Appearance" in Settings and at the foot; in the apps from 1.4.0. An older app gets the same page as before, to the byte
- **Kill switch:** `DARK_MODE=nobody` on the server; the next page is light, the page "Appearance" and `choose_appearance` answer 404, the apps are told nothing. Only the offline page (`public/offline.html`) does not know the switch and keeps following the device. `admins` keeps it for us alone. One person alone: "Light" on the page "Appearance"
- **With `everybody`** the privacy policy (section 14) names the cookie `msp_look` by itself, in 6 languages (`legal_text_parts`, passage `dark_look`); `PrivacyPolicyController::UPDATED_ON` is the day it went live
- **Remove when:** it has been open for everybody for a few weeks; the check for the bridge component goes once `NATIVE_APP_MIN_VERSION_*` is at least 1.4.0

## A big collection's page with a part of its rows (`COLLECTION_WINDOW`)

- **Feature:** the page of a player's **own** collection with 300 puzzles or more comes with its first 50 rows; the list comes as data, the other rows when they are to be seen (`docs/design-system/long-lists.md` "A collection with a part of its rows in the page")
- **Switch:** `CollectionWindow::rowsOf()` - `COLLECTION_WINDOW` (`config/services.php`, default `everybody`): `nobody`, `admins` or `everybody`; any other word means `nobody`. Only the owner's own page asks it; everybody else's page asks `VISITOR_COLLECTION_WINDOW`
- **Why 300** (`CollectionWindow::FROM`): a row is about 44 elements and 5 KB, so 300 rows are some 13,000 elements and 1.5 MB, and a phone begins to feel it. Below that the page needs no second request, prints whole, and the browser's own search finds every row
- **Status: everybody** (30 December 2026; from 29 December for admins). The two answers it asks (`collection_list_data`, `collection_list_rows` and the main collection's) are there for whoever may open the page, switch or not
- **Kill switch:** `COLLECTION_WINDOW=nobody`; the next page has every row again
- **What had to be there before `everybody`:** the whole list can be printed ("Print the list"), the search finds the owner's comments and the names of the people a puzzle is lent to, and Back comes to the same row
- **Remove when:** it has been open for everybody for a few weeks

## A big collection of somebody else with a part of its rows (`VISITOR_COLLECTION_WINDOW`)

- **Feature:** the same for everybody but the owner: guests, players, the people a collection is shared with, and everybody on an organization's collection (`docs/design-system/long-lists.md` "Somebody else's collection the same way")
- **Switch:** `CollectionWindow::rowsOf()` - `VISITOR_COLLECTION_WINDOW` (`config/services.php`, default `everybody`): `nobody`, `admins` or `everybody`; any other word means `nobody`. It says who looks, not whose collection it is
- **Why a switch of its own:** a guest's page may be kept by a cache for everybody and is what search engines read, so it was looked at on production before it followed `COLLECTION_WINDOW`
- **Status: everybody** (30 December 2026; the same day for admins first)
- **Kill switch:** `VISITOR_COLLECTION_WINDOW=nobody`; the next page has every row again (a guest's within a minute)
- **Not behind the switch:** the list on paper (`collection_print`, `main_collection_print`) is there for whoever may see the collection; only a page with a part of its rows offers it
- **Remove when:** it has been open for everybody for a few weeks

## A big list of solved puzzles with a part of its rows (`SOLVED_WINDOW`)

- **Feature:** the same for the page "Solved puzzles" of the player themself, from 300 puzzles on (`docs/design-system/long-lists.md` "The solved puzzles the same way")
- **Switch:** `SolvedWindow::rowsOf()` - `SOLVED_WINDOW` (`config/services.php`, default `admins`): `nobody`, `admins` or `everybody`; any other word means `nobody`. Only the owner's own page asks it; everybody else's page asks `VISITOR_LISTS_WINDOW`
- **Why a switch of its own:** `COLLECTION_WINDOW` goes to everybody first; this page is looked at on production before it follows
- **Status: admins** (30 December 2026). `solved_list_data`, `solved_list_rows` and `solved_puzzles_print` are there for whoever may open the page, switch or not
- **Kill switch:** `SOLVED_WINDOW=nobody`; the next page has every row again
- **Remove when:** it has been open for everybody for a few weeks

## A big list of unsolved puzzles with a part of its rows (`UNSOLVED_WINDOW`)

- **Feature:** the same for the page "Unsolved puzzles" of the player themself, from 300 rows on (`docs/design-system/long-lists.md` "The unsolved puzzles the same way")
- **Switch:** `UnsolvedWindow::rowsOf()` - `UNSOLVED_WINDOW` (`config/services.php`, default `admins`): `nobody`, `admins` or `everybody`; any other word means `nobody`. Only the owner's own page asks it; everybody else's page asks `VISITOR_LISTS_WINDOW`
- **Why a switch of its own:** as `SOLVED_WINDOW`; it is the only one of these lists where one puzzle may have two rows
- **Status: admins** (30 December 2026). `unsolved_list_data`, `unsolved_list_rows` and `unsolved_puzzles_print` are there for whoever may open the page, switch or not
- **Kill switch:** `UNSOLVED_WINDOW=nobody`; the next page has every row again
- **Remove when:** it has been open for everybody for a few weeks

## A big wishlist with a part of its rows (`WISHLIST_WINDOW`)

- **Feature:** the same for the wishlist of the player themself, from 300 puzzles on (`docs/design-system/long-lists.md` "The wishlist the same way")
- **Switch:** `WishlistWindow::rowsOf()` - `WISHLIST_WINDOW` (`config/services.php`, default `admins`): `nobody`, `admins` or `everybody`; any other word means `nobody`. Only the owner's own page asks it; everybody else's page asks `VISITOR_LISTS_WINDOW`
- **Why a switch of its own:** as `SOLVED_WINDOW`; it is the only one of these lists that says who could lend a puzzle
- **Status: admins** (30 December 2026). `wishlist_data`, `wishlist_rows` and `wishlist_print` are there for whoever may open the page, switch or not
- **Kill switch:** `WISHLIST_WINDOW=nobody`; the next page has every row again
- **Remove when:** it has been open for everybody for a few weeks

## Somebody else's big solved and unsolved puzzles and wishlist with a part of their rows (`VISITOR_LISTS_WINDOW`)

- **Feature:** the pages "Solved puzzles", "Unsolved puzzles" and the wishlist for everybody but their owner - guests and players - from 300 rows on (`docs/design-system/long-lists.md` "Somebody else's solved and unsolved puzzles", "Somebody else's wishlist")
- **Switch:** `SolvedWindow::rowsOf()`, `UnsolvedWindow::rowsOf()` and `WishlistWindow::rowsOf()` - `VISITOR_LISTS_WINDOW` (`config/services.php`, default `admins`): `nobody`, `admins` or `everybody`; any other word means `nobody`. It says who looks, not whose list it is
- **Why one switch for these lists, and one of its own:** they are the same page and are looked at together; a guest's page may be kept by a cache for everybody and is what search engines read, so it does not go along with the owner's switches
- **Status: admins** (30 December 2026)
- **Kill switch:** `VISITOR_LISTS_WINDOW=nobody`; the next page has every row again (a guest's within a minute)
- **Not behind the switch:** the data, the rows and the list on paper are there for whoever may see the page
- **Remove when:** it has been open for everybody for a few weeks

## One puzzle's times: a tap brings only its new rows (`PUZZLE_TIMES_IN_STEPS`)

- **Feature:** "Show 100 more", "Show all" and the "⋯ N more" row of the times on a puzzle's page bring their new rows instead of drawing every row again; the "⋯ N more" row opens from both ends, 50 places a tap, as on the MSP Rating and Records (`docs/features/puzzle-leaderboard-chart.md` "Update 2026-12-30")
- **Switch:** `PuzzleTimesInSteps::isOn()` - `PUZZLE_TIMES_IN_STEPS` (`config/services.php`, default `everybody`): `nobody`, `admins` or `everybody`; any other word means `nobody`
- **Status: everybody**, guests too (1 January 2027; from 30 December for admins). Walked before in the Android app with a list of about 1,500 invented times: opened to its end tap by tap, no row twice and none moved, also with letters at 200 %; filter, a whole page and Back in Chrome and WebKit
- **Known limits:** Back brings at most 200 opened rows (`KeptRows::UP_TO`), further down the place is lost, and pull to refresh in the apps opens the page without the chosen filter - both the same with the old buttons. In the apps the whole opened list now comes back as long as no tab, filter or chart was changed. The other chart starts the list from its top, with the old buttons the opened rows stayed. A tap takes longer the more rows are open
- **Kill switch:** `PUZZLE_TIMES_IN_STEPS=nobody`; the next page has the old buttons again
- **Not behind the switch:** the rows' address (`puzzle_times_rows`) answers whoever may see the puzzle, so a page opened before the switch was turned keeps working
- **Remove when:** it has been open for everybody for a few weeks; then the Live actions `showMore`, `revealGap` and `showAll` of `PuzzleTimes` go too

## The streak widget among the members' benefits (`STREAK_WIDGET_PUBLIC`)

- **Feature:** the line "Your streak on your home screen" in the list of what a membership unlocks (`templates/membership/_benefits.html.twig`, item `streak_widget`; `docs/features/mobile-apps/widget.md` "My puzzling"). Only the line: the widget itself has no flag, it ships with the apps' version 1.1.0
- **Switch:** `StreakWidget::isOut()` (Twig `streak_widget_is_out()`) - `STREAK_WIDGET_PUBLIC` (`config/services.php`, default `0`), website and apps alike: test builds carry the number 1.1.0 before the widget is in them. **In the apps** also the app's own version, 1.1.0 or newer - an older app never reads about a widget it does not have
- **Status: on in production since 2026-12-17** (`STREAK_WIDGET_PUBLIC=1` on lily)
- **Remove when:** 1.1.0 is out and the line is on - then the switch goes, the apps' version check once `NATIVE_APP_MIN_VERSION_*` is at least 1.1.0

## Store numbers (`APP_STORE_CONNECT_*`, `GOOGLE_PLAY_REPORTS_BUCKET`, `APP_STORE_PROVIDER_TOKEN`)

**Where:** `AppStoreReports`, `GooglePlayReports` (`config/services.php`, default empty), read by the daily `myspeedpuzzling:import-store-statistics`.
**Value:** `APP_STORE_CONNECT_KEY_ID` + `_ISSUER_ID` + `_PRIVATE_KEY` (a "Sales and Reports" key) switch the App Store on, `GOOGLE_PLAY_REPORTS_BUCKET` Google Play (with the billing's service account). Empty = that store is skipped ("not configured"). `APP_STORE_PROVIDER_TOKEN` is the `pt` of our App Store links (`StoreLinks`): without it Apple ignores the campaign.
**How to get them:** `docs/features/activity-analytics.md` "Store numbers". Credentials, not a rollout switch - they stay.

## Display image preset (`DISPLAY_IMAGE_PRESET` = configuration, no flag)

- **Feature:** the pictures of timer screens and stream overlays (competition toolkit D7, `docs/features/competitions-management/displays.md`, design `toolkit/D-displays-overlays.md` §10.2) are served through imgproxy with a preset sized for a 1920 × 1080 screen
- **Config:** env var `DISPLAY_IMAGE_PRESET` → parameter `displayImagePreset` (`config/services.php`, `%env(trim:string:…)%`) → `DisplayImages` (the URL builder of the display renderer). `display` (the `.env` default - dev, tests and production) = `{NGINX_PROXY_BASE_URL}/preset:display/plain/<path>`; empty = the original upload, `{NGINX_PROXY_BASE_URL}/original/<path>` (`UploaderHelper::getPublicPath()`). A value that is no plain name (`[a-z0-9_]{1,40}`) falls back to the original - a typo never breaks a running event's pictures
- **Preset:** `display=rs:fit:1920:1920` (no format pinned = WebP with alpha kept) in dev `compose.yml` and on lily (`apps/myspeedpuzzling/compose.yaml` `IMGPROXY_PRESETS`, applied 2026-11-17, lily.srv journal) - no manual step. A new preset name must reach imgproxy **before** the app names it (imgproxy refuses an unknown preset, every display picture breaks); roll back by setting `DISPLAY_IMAGE_PRESET=` (empty) in the web env
- **Remove when:** never - it is configuration; empty is the safe fallback

## Instagram story button of the apps (`INSTAGRAM_STORIES_APP_ID` = the switch, no flag)

- **Feature:** the picture editor's button that opens Instagram's story editor with the photo and our label as two layers, in an app from 1.2.0 on a phone with Instagram (`docs/features/mobile-apps/share-studio.md` "Instagram stories")
- **Switch:** a Meta App ID, which Instagram requires. Empty (`.env`) = no button and nothing of it in the page. Public, not a secret. The value is the ID of our Facebook sign-in app (Jan, 2026-12-17), set by hand on production only, after the test builds of 1.2.0 are out; the code never takes it from `FACEBOOK_APP_ID`
- **Gated files:** `templates/result_picture/editor.html.twig` (`tells_stories`); the shells take the number from the page, so switching needs no app release
- **Remove when:** never - it is configuration. Emptying it is the kill switch

## Live video of online competitions (`REALTIMEKIT_*` = the switch, no flag)

- **Feature:** live video of online rounds - puzzle cameras in the control room, the host's voice, the studio, spectators (`docs/features/online-competitions/venue.md` §2, `live-video-operations.md`)
- **Switch:** `LiveVideoSettings::isAvailable()` - `REALTIMEKIT_ACCOUNT_ID`, `REALTIMEKIT_APP_ID` and `REALTIMEKIT_API_TOKEN` all set (Cloudflare RealtimeKit, an app per environment). Any empty = off, the `.env` default: every video endpoint answers 409 `video_unavailable`, the participant state / heartbeat answers carry no `studio` / `studioInviteId` key, the online timing page shows no video switches. On top, per round: `online_round.video_enabled` and `participants_see_each_other`. Set the values only with the privacy texts of venue.md §7
- **LiveKit is gone (2026-12-20):** `LIVE_VIDEO_PROVIDER` and `LIVEKIT_*` are not read any more. The release before it reads them: keep `LIVE_VIDEO_PROVIDER=realtimekit` until it can no longer come back (`live-video-operations.md` §4)
- **Gated files:** `src/Services/LiveVideo/*`; `src/Controller/Compete/{ApiVideoToken,ApiStudioAnswer}Controller.php`, `src/Controller/OnlineRounds/{OnlineVideoToken,OnlineStudioInvite,OnlineStudioEnd}Controller.php`; the `studio` parts of `ApiStateController` / `ApiHeartbeatController`; the video switches of `OnlineRoundSettingsController` + `templates/online_rounds/settings.html.twig`; the video parts of the participant page, the control room, the studio and the watch page
- **Tests:** `.env.test` turns it on with fake values and a mocked server API (`config/services_test.php`); the off path is tested with `LiveVideoTesting::turnLiveVideoOff()`
- **Remove when:** never - it is configuration, like the social login credentials. Emptying one of the three values is the kill switch

## Completeness check of online finish photos (`ONLINE_CV_URL` = the switch, no flag)

- **Feature:** the automated, advisory "no missing pieces" check of every finish photo of an online round (`docs/features/online-competitions/README.md` §5.8, Phase 3): the CV worker (`tools/online-cv/`) answers complete / gap (boxes) / unsure; the review shows the verdict on each finish photo and lists "needs a look" first, the accuracy report compares it with the reviewer. Nothing decides by it.
- **Switch:** `OnlineCvSettings::isOn()` - `ONLINE_CV_URL`, the worker's base URL on the internal network. **On in production since 2026-10-14** (Jan's yes; lily.srv runs the `online-cv` worker, `ONLINE_CV_URL=http://online-cv:8000`). Off = the `.env` default (dev, tests): no photo is sent anywhere (`VerifyOnlineMediaHandler` dispatches nothing, `CheckOnlineFinishPhotoHandler` returns at once), the review's JSON carries no `check` / `completenessCheck` key and its page no badge, switch or text of it, the accuracy report no completeness line (its CSV keeps the two columns, empty). Locally: `ONLINE_CV_URL=http://online-cv:8000` in `.env.local` + `docker compose --profile cv up -d online-cv`
- **Gated files:** `src/Services/OnlineRounds/{OnlineCvSettings,OnlineCvClient,OnlineCvInputs}.php`, `src/MessageHandler/{CheckOnlineFinishPhoto,CheckOnlineRoundFinishPhotos}Handler.php` (+ the dispatch in `VerifyOnlineMediaHandler`), `src/ConsoleCommands/CheckOnlineRoundCompletenessCommand.php`, the completeness parts of `OnlineReview` / `OnlineAccuracy` and of `templates/online_rounds/{review,review_texts,accuracy}.html.twig`, `assets/online/review_check.js` (used only while `round.completenessCheck`); the reference image card of `OnlineRoundSettingsController` + `templates/online_rounds/settings.html.twig` (stream RF - the upload form, preview, "Remove", "Check the finish photos again"; off: no card - an uploaded reference stays and is used again once the check is on)
- **Tests:** `.env.test` keeps it off; the tests of it turn it on (`tests/OnlineCvTesting.php`) with the worker answering from `OnlineCvHttpMock`
- **Remove when:** never - it is configuration, like `REALTIMEKIT_*`. Emptying it is the kill switch

## Open Icecat on a missed scan (`ICECAT_USERNAME` = the switch, no flag)

- **Feature:** when a scanned barcode finds no puzzle and its brand code suggests none, the add-time form asks Open Icecat what the product is and shows "Looks like: …" with the catalogue's puzzles that are it, or "Add it" (`docs/features/barcode-scanner/missed-scan-suggestions.md` §2-3)
- **Switch:** `IcecatLookup::isEnabled()` - `ICECAT_USERNAME` non-empty. `.env` sets Open Icecat's public account `openIcecat-live` (free, no key), so it is **on wherever the committed `.env` is read**. Production overrides it with our own account `myspeedpuzzling` + `ICECAT_API_TOKEN` (Infisical; the `api-token` header, optional elsewhere). Empty = off: no request to Icecat, the add form carries no `icecat-url` value (`icecat_lookup_enabled()`), never shows "Looking it up…"; the endpoint answers `{found: false}`; the link endpoint links brand-code suggestions only. The brand-code suggestions (§1) have no switch
- **Gated files:** `src/Services/Icecat/IcecatLookup.php`, `src/Controller/SearchPuzzleByEanIcecatController.php`, the Icecat half of `LinkSuggestedPuzzleEanController::isSuggested()`, `src/Twig/IcecatTwigExtension.php` + the `icecat-url` value in `templates/_solving_time_form.html.twig`, the Icecat part of `time_form_autocomplete_controller.js` (`_offerMissSuggestions()`)
- **Tests:** on in the test container with `Tests\TestDouble\IcecatHttpMock` (`config/services_test.php`) - no test calls the real service
- **Remove when:** never - it is configuration. Emptying it is the kill switch (also if Icecat ever changes its terms)

## Retired: Google/Apple social login flags + admin-only stage (removed 2026-09-29)

`SOCIAL_LOGIN_ADMIN_ONLY`, `SOCIAL_LOGIN_GOOGLE_ENABLED` and `SOCIAL_LOGIN_APPLE_ENABLED` were deleted at the public launch of Google + Apple sign-in (both verified end to end in production, Jan's call). There is no admin-only stage any more: the buttons render on `/login` + `/register` for everyone, rule-4 registration via the `/register/social` interstitial is on, and every signed-in player gets the "Connected sign-in methods" card. Google and Apple are now available **iff their credentials are configured** (`SocialLoginSettings::isAvailable()` — Google: `GOOGLE_CLIENT_ID` + `GOOGLE_CLIENT_SECRET`; Apple: `APPLE_CLIENT_ID` + `APPLE_TEAM_ID` + `APPLE_KEY_ID` + `APPLE_PRIVATE_KEY`), so local dev and tests without credentials show no button and 404 the provider's routes. Emptying a provider's credentials is the kill switch. A box `.env` / Infisical that still sets the old flags is harmless - nothing reads them. Microsoft (shipped 2026-09-30) follows the same rule from day one - available iff `MICROSOFT_CLIENT_ID` + `MICROSOFT_CLIENT_SECRET` are set, no flag.

## XP launch switch — `xp-launch` (replaced the `xp-system` env flag at the launch, 2026-10)

- **Feature:** XP / Levels / Achievements (`docs/features/xp-levels/`, decisions in `launch-2026-10.md`)
- **Switch:** `xp_settings.launch_ready_at` (one-row table, migration `Version20261010212501`) → `SpeedPuzzling\Web\Services\Xp\XpLaunchReadiness` (`CachedXpLaunchReadiness`: shared cache pool `xp_launch_readiness_cache` on Redis, kept per request - no query per page view) → `XpFeatureGate::isVisibleFor(?PlayerProfile)` = **switch on OR admin**, `isEmailSendingEnabled()` = switch on. The old env var `XP_SYSTEM_ADMIN_ONLY` is gone
- **Status: ON since 2026-10-12 01:02 Prague** (`launch_ready_at` = 2026-10-11 23:02:26 UTC, set by the launch backfill - `xp-levels/launch-runbook.md` §"Launch log")
- **Who flips it:** nobody by hand. `myspeedpuzzling:xp-backfill` recalculates every player in its own process, then dispatches `MarkXpLaunchReady`, whose handler sets the marker **only when `GetXpLaunchVerification` passes** (every player with a counted solving time has ledger rows, `xp_total` = SUM(ledger), level matches XP, `achievement_points` = SUM of their achievements); the command then drops the cache entry so every worker and container sees it on its next request. `--verify-only` checks again (and flips) without recalculating; `--no-launch` recalculates and verifies without flipping
- **While off:** XP / level / achievement surfaces, `/my/xp-reveal` (redirects to the profile) and the other XP pages are for admins only; the launch announcement modal never opens and nothing is claimed; the activity digest is not sent. Admins see everything - to check production before the switch
- **Tests** run launched: the switch is `Tests\TestDouble\FixedXpLaunchReadiness` (static, `true`; `config/services_test.php`) so pages cost what production pays; a "before the launch" test sets `FixedXpLaunchReadiness::$ready = false` and `XpLaunchSwitchResetExtension` (phpunit.xml.dist) puts it back before every test; hand-built gates take `XpLaunchReadinessStub`; `XpLaunchSwitchTest` flips it off, `MarkXpLaunchReadyHandlerTest` covers the marker and `CachedXpLaunchReadiness`
- **Rollback:** `UPDATE xp_settings SET launch_ready_at = NULL;` then `bin/console cache:pool:clear xp_launch_readiness_cache` (or wait for the 5-minute TTL) - everything disappears for non-admins again, data stays
- **Gated files (pending cleanup):** components `BadgesProfileSection`, `XpRing`, `XpSolveReceipt`, `XpRecapCelebration`, `XpPuzzleEstimate`, `XpRevealInvite`; controllers `BadgesOverviewController`, `AchievementDetailController`, `AchievementInfoController`, `ProgressLeaderboardController`, `XpHistoryController`, `XpExplainerController`, `FairPlayXpController`, `XpLaunchRevealController`, `XpShareCardController`, `RevealBadgeController`, `BadgeRevealsController`, `EditTimeController`, `EditProfileController`, `MyActivityController` ("your week"), `KarmaHistoryController`, `KarmaExplainerController`; the `{% if xp_system_visible() %}` wrappers in templates (`XpTwigExtension`: profile karma chip, progression hub links, footer, navbar ring, e-mail preferences' activity frequency); digest suppression in `PlanContentDigestRunsHandler` (outcome `not_ready`) + `SendPlayerContentDigestHandler`; `XpLaunchRevealRule`. The activity digest also leaves out achievements earned before `launch_ready_at` (`XpLaunchReadiness::readyAt()` in `PlayerPeriodActivityReader`) - the backfill stamped them, they are the reveal's, not news
- **Remove when:** the launch is settled (a few weeks after the switch went on): delete `XpFeatureGate`, the `xp_system_visible()` wrappers and the readiness check in `XpLaunchRevealRule`; `XpLaunchReadiness` + `launch_ready_at` can go with them. Then add `xp_leaderboard` (both tabs) and `achievement_detail` to `BlocklistCanaryTest` + `PrivateProfileCanaryTest` if not done yet

## Competition Table Layout (admin-only)

- **Feature:** Table layout management for competition rounds
- **Flag:** `is_granted('ADMIN_ACCESS')` check in template
- **Gated files:**
  - `templates/manage_competition_rounds.html.twig` — Tables button visibility
- **Remove when:** Table layout feature is ready for all competition organizers
