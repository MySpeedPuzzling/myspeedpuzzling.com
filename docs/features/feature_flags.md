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

## Galleries and event photos (`GALLERIES`, `EVENT_PHOTOS`, `EVENT_COMMUNITY_UPLOADS`)

- **Feature:** `docs/features/galleries.md` (§8). `GALLERIES` = player galleries: albums, sharing the photo wall, the
  `/g/` links and their preview card - and the 3-album cap of free players, which has no flag of its own (Jan, Q 7:
  the cap is on wherever galleries are). `EVENT_PHOTOS` = an event's Photos card and pages with Official uploads.
  `EVENT_COMMUNITY_UPLOADS` = Community uploads by any signed-in player, only together with `EVENT_PHOTOS` - a brake on
  what players upload that keeps the shared finishes and the Official photos.
- **Flag:** env vars → parameters `galleries`, `eventPhotos`, `eventCommunityUploads` (`config/services.php`, default
  `0` as the parameter `env(...)` - **no `.env` line**, the `LEGAL_TEXTS_V2` precedent, so production without the
  variables stays off). Read only through the decision classes `Services\Gallery\GalleriesFeature::isEnabled()` and
  `Services\EventPhotos\EventPhotosFeature::isEnabled()` / `areCommunityUploadsEnabled()` (`#[Autowire(param: …)]`).
  `.env.test` sets all three to `1`; dev turns them on in its own `.env.local`.
- **Gated files:** G0 (2026-12-07) built the schema, the read model and the card infrastructure, which no route uses.
  Twig globals `galleries` / `event_photos` come with the first page that needs them (G1 / E1), and each phase lists
  its gated controllers and templates below.
- **Gated by `GALLERIES` (G1, "Share my photos"):** the Twig global `galleries` (`config/packages/twig.php`, the
  parameter). Controllers answer 404 while it is off: `PhotoWall\PhotoWallController`, `SharePhotoWallController`,
  `StopSharingPhotoWallController`, `ResetPhotoWallLinkController`, `Gallery\GalleryLinkController` (`/g/`),
  `GalleryController`, `GalleryCardController`, `MyGalleriesController` (`GalleriesFlagOffTest`; a link shared while it
  was on is a 404 too). Entry points behind `{% if galleries %}`: "My galleries" in `_account_menu_items.html.twig`
  (web menu and the apps' You page), "Share my photos" on the own photo row (`player_profile.html.twig` →
  `result_photos/_strip.html.twig`) and on the own `result_photos/grid.html.twig`, `photo_sharing` in the free-for-
  everyone list of `membership.html.twig`, `membership/native.html.twig`, `membership/native_store.html.twig`;
  `EditProfileController` reads no gallery and the notice stays out while it is off. Each addition sits inline at the
  start of an existing line, so the flag-off HTML is byte-identical (walked against the base commit: hub, profile,
  photos, Edit profile, guest and signed in; the membership pages 500 in a dev without Stripe keys on both sides). Dev: `GALLERIES=1` in `.env.local`.
- **Gated by `GALLERIES` (G2, albums, 2026-12-08):** `Gallery\MyGalleryController`, `GalleryPickController`,
  `PhotosSelectController`, `NewGalleryController`, `EditGalleryController`, `GalleryVisibilityController`,
  `DeleteGalleryController`, `ResetGalleryLinkController`, `AddToGalleryController`, `AddToGalleryPickerController`,
  `RemoveFromGalleryController`, `ReorderGalleryController`, `PickGalleryCoverController` - all through
  `GalleryOwnerRequest::ensureEnabled()` (404 before any read, `GalleriesFlagOffTest`). Entry points behind
  `{% if galleries %}`, inline on existing lines (flag-off bytes unchanged): "Select" on the own `result_photos/grid.html.twig`,
  the viewer's "Add to gallery" (`result_photos/_tiles.html.twig`, `result_photos/_viewer.html.twig` - an attribute only
  while on), "Add to gallery" on the result (`puzzle_result/_body.html.twig`), and the members' benefit `galleries` in
  `membership/_benefits.html.twig` (`visible: galleries`).
- **Gated by `GALLERIES` (G3, chosen people / profile / prompt / reports, 2026-12-08):** `GallerySharing\*Controller`,
  `Gallery\ShowGalleryPhotosController`, `Gallery\PlayerGalleriesController`, `Blocklist\BlockByContentController` and
  `report_content`'s `gallery` type (all 404 before any read, `GalleriesFlagOffTest`); `GetPlayerProfile::byId()`'s
  `has_profile_galleries` (`false` with the flag off - no EXISTS in the statement) and so the profile's galleries row
  (`player_profile.html.twig`, inline on the photo row's line); "Shared with you" lives on `my_galleries` (404 off); the
  blocklist's masked row of a private player ("Hidden Puzzler" + code, `_blocked_players_list.html.twig`,
  `galleries and …` - Edit profile and the blocklist page are byte-identical with the flag off). Admin "Hide gallery"
  shows only on a gallery report (none can exist with the flag off).
- **Gated by `EVENT_PHOTOS` (E1, 2026-12-07):** `src/Controller/EventPhotos/*` (every route 404s with the flag off,
  before any read), `EventUrlRedirectSubscriber` (no lookup for the photos routes), `EventPhotosEntry` (the event and
  edition pages' Photos card and their `withPhotos` column), Twig global `event_photos` in
  `events/_manage_items.html.twig` (⋯ "Photos") and `page_section_form.html.twig` (the Gallery section's hint).
- **Gated by `EVENT_PHOTOS` (E2, 2026-12-08):** the Official uploads - `AttachEventPhotoController`,
  `DeleteEventPhotoController`, `ReorderOfficialPhotosController` (404 before any read with the flag off), the Official
  tab's upload, arranging and delete on the Photos page (which itself 404s), the photos in `hasPhotos` (only read with
  the flag on). The upload needs `DIRECT_PHOTO_UPLOADS` too (without it the tab says uploads are unavailable - no
  multipart fallback). **Keep it off in production until the event-photo lines are in the legal texts in force**
  (galleries.md §7, §10.3 E2).
- **Gated by `EVENT_PHOTOS` (E3, 2026-12-08):** "Report photo" / "Block this player" on event photos
  (`report_content` / `block_by_content` with `event_photo` 404 with the flag off), the uploaders' Delete and the
  team's Hide / Show again (`DeleteEventPhotoController`, `HideEventPhotoController`, `ShowEventPhotoAgainController`),
  the report form's "Shows me without my consent" (`ContentReportFormType` option `privacy_reason` - off = the form's
  reasons as before), the blocklist's masked row (`_blocked_players_list.html.twig`: `galleries or event_photos`).
- **Gated by `EVENT_COMMUNITY_UPLOADS` (E3, 2026-12-08)** - the kill switch of players' uploads, only together with
  `EVENT_PHOTOS` (`EventPhotosFeature::areCommunityUploadsEnabled()`): the Community tab's upload and its guest sign-in
  line (`AbstractEventPhotosPageController` `community_uploads`), `AttachCommunityEventPhotoController` (404 before any
  read), `AddEventPhotoHandler` / `RecordEventPhotoHandler` refuse a Community photo (`EventCommunityUploadsClosed`).
  Off = no upload anywhere; the shared finishes (E1) and the uploads made while it was on stay on the tab, with their
  menu (report, block, hide, delete). Code default `0` with no `.env` line, `.env.test` `1`. **Not on during a store
  review week** (§10.3 E3, UGC) and only once the event-photo lines are in the legal texts in force.
- **Default:** off. Jan switches them on in production (lily), **never between an iOS/Android submission and its
  approval** (D14, `docs/features/mobile-apps/README.md` submission day). The Notes for Review of the first submission
  after `GALLERIES` is on mention the 3-gallery cap.
- **Removal:** three months after each is on in production with no incident.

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
  photos, on-phone finish detection, the advisory completeness check, round data, LiveKit live video + studio - not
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

- **Feature:** which model makes the prediction players see - `v3` (the statistical model, `TimePredictionCalculator`)
  or `v7` (the candidate model v7, `CandidatePredictionCalculator` - Jan's decision 2026-10-31 after the live paired
  comparison). `docs/features/puzzle-intelligence/README.md` "Step 8", "The shown model switch"
- **Flag:** env var `PREDICTION_SHOWN_MODEL` (`v3` | `v7`) → parameter `predictionShownModel` (`config/services.php`),
  read by `#[Autowire(param:)]` as a string and turned into `Value\ShownPredictionModel::fromSetting()` - **an unknown
  value is `v3`**. Not a Twig global
- **Default:** `v3` (`.env`, `.env.test` - every existing test and query budget measures v3; `ShownModelV7Test` boots
  its kernel with `v7`)
- **Rollback:** set it back to `v3` - every number computed on read (the puzzle page, collections, the Picker and its
  filters, API v1, the Insights estimates) is v3's again at once, nothing is migrated: both models keep being computed
  side by side (`solving_time_prediction`). Stored shown predictions made while v7 was on keep their numbers and say so
  (`prediction_model_version = 7`) - live ones are history; `backfill-solving-time-predictions --recompute-reconstructed`
  turns the reconstructed ones back into v3's. What reads stored predictions as a model input (the repeats' residuals,
  the time verification) reads the statistical side row of a v7-labelled time, so it is v3's exactly either way
- **Gated files:**
  - `src/Query/GetPlayerPrediction.php` — `forPuzzle()` (the puzzle page, API v1 `me/predicted-time`, the recap's
    fallback while a time is pending); `model: ShownPredictionModel::V3` for the time verification's form check
  - `src/Query/GetPlayerPredictions.php` — collections, the Picker's cards, API v1 puzzles, Insights readers;
    `candidatePaces()` for the Picker's SQL
  - `src/Query/GetPuzzlePickerSuggestions.php` — the pre-LIMIT centre: `CandidateCentreSql` instead of
    `StatisticalInputsSql::centreSql()`
  - `src/Query/GetPersonalEstimates.php` — the Insights personal estimates (still behind `INSIGHTS_PUBLIC`)
  - `src/Services/PuzzleIntelligence/SolvingTimePredictor.php` — the live shown prediction of an added time (and its
    candidate row, whatever `PREDICTION_CANDIDATE_ROWS` says)
  - `src/MessageHandler/BackfillSolvingTimePredictionsHandler.php`, `src/ConsoleCommands/BackfillSolvingTimePredictionsConsoleCommand.php`
    — the reconstructed shown prediction and what `--recompute-reconstructed` replaces
  - `src/Query/GetPredictionCalibration.php` — the calibration report reads the shown model's live rows
- **Not gated (on purpose):** the time verification (`GetSuspiciousTimeCandidates`, `SingleTimeSuspicionCheck`) - it keeps
  the statistical model's expectations; the fits, the batch and the side-by-side rows (both models always)
- **Remove when:** v7 has been shown for the rollback window without a flip back (docs/TODO.md "Shown prediction model
  switch v3 → v7")

## Candidate prediction model rows (`PREDICTION_CANDIDATE_ROWS`)

- **Feature:** the candidate prediction model's (v4, never shown) rows of `solving_time_prediction` -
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
- **Remove when:** the candidate becomes the shown model (a `MODEL_VERSION` bump) or is dropped

## Pair/team prediction rows (`PREDICTION_GROUP_ROWS`)

- **Feature:** the pair/team prediction model's (never shown) rows of `solving_time_prediction` - predictors `group` and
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

## Insights (`INSIGHTS_PUBLIC`)

- **Feature:** the player's own Insights page and everything new it brings (`docs/features/insights/README.md`,
  page: `docs/features/insights/page.md`): the page, the profile tab, the menu row, the "See why" links, the personal
  time estimates (`docs/features/insights/estimates.md`, stream 6c); later (stream 6b) the lazy sections
- **Flag:** env var `INSIGHTS_PUBLIC` → parameter `insightsPublic` (`config/services.php`, bound as `$insightsPublic`)
  → `InsightsFeature::isVisibleTo(?PlayerProfile)` = flag **or** `ADMIN_ACCESS`, the single decision point (nobody signed
  in never). Twig function `insights_visible()` (`InsightsTwigExtension`) for the links. Not a Twig global
- **Default:** `0` (`.env`). Admins always see it
- **Gated files:**
  - `src/Services/Insights/InsightsFeature.php` — `isVisibleTo()`
  - `src/Controller/InsightsController.php` — 404 while hidden
  - `src/Component/Insights.php` — the Live component renders nothing while hidden (its `/_components` endpoint too)
  - `src/Component/PlayerHeader.php` — `PlayerHeaderTab::Insights`, own profile only
  - `templates/base.html.twig` — the user menu row (`insights_visible()`)
  - `templates/membership/_benefits.html.twig` — the Insights line and tile of the membership benefits (`visible: insights_visible()`); drop the `visible:` when the flag goes
  - `templates/added_time_recap.html.twig`, `templates/puzzle_result/_body.html.twig` — the "See why" links (own results only)
  - Personal time estimates (stream 6c, `docs/features/insights/estimates.md`) - all through
    `src/Services/Insights/ResolvePersonalEstimates.php` (`forViewer()` = null while hidden: nothing queried, the
    templates render what they did before):
    - `src/Controller/PuzzleDetailController.php` — the estimate card; the Insights panel's own prediction (and its
      `GetPlayerPrediction` call) only while hidden
    - `src/Controller/SystemCollectionDetailController.php`, `src/Controller/CollectionDetailController.php`,
      `src/Controller/Wishlist/WishListDetailController.php`, `src/Controller/UnsolvedPuzzlesDetailController.php` — the
      `estimates` of the list rows
    - `src/Controller/PuzzlePickerController.php` — the card's estimate in place of its prediction row
    - `src/Component/MarketplaceListing.php` — `getEstimates()` for the cards (line + estimated corner)
    - `templates/base.html.twig` — the estimate sheet (`insights/estimate/_sheet.html.twig`, members only)
    - `templates/puzzle_detail.html.twig`, `templates/puzzle/_difficulty_section.html.twig`,
      `templates/_puzzle_library_item.html.twig`, `templates/puzzle_picker/_card.html.twig`,
      `templates/marketplace/_listing_card.html.twig`, `templates/_difficulty_corner.html.twig` — render the new parts
      only when `estimates` is set (whitespace-identical output otherwise)
    - **Not gated by the flag, on purpose:** `ImageEstimateGate` - picture-only estimates show only where it passed,
      also after the flag is gone; `ShelfPicks` (the Insights page's own part) asks it too
- **Tests:** `OverridesFeatureFlagEnv` (`overrideFeatureFlagEnv('INSIGHTS_PUBLIC', …)` before the kernel boots) -
  `tests/Controller/InsightsControllerTest.php`, `tests/Controller/PersonalEstimatesDisplayTest.php` (flag off: no
  markup and no statement on every estimate surface)
- **Remove when:** the launch (`docs/features/insights/implementation-plan.md` §8): every analyzer but `describe` is
  complete (Jan 2026-10-23: `describe` runs last, after the launch), the estimate gates pass and Jan says yes. Then delete the flag check in `InsightsFeature` (keep the class as the place that
  says who gets the page if useful), the `.env` entry and the binding; move this section to "Retired". With it go the
  "while hidden" branches of the estimate surfaces: the Insights panel's own prediction block
  (`_difficulty_section.html.twig`), the Picker card's old prediction row, the collections "+ predictions" pill and
  the `GetPlayerPrediction` / `GetPlayerPredictions` calls they need (`estimates.md` "At the launch")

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

## Pairs & teams picker rollout (`PAIRS_TEAMS_PICKER_PUBLIC`)

- **Feature:** the Solo / Pair / Team picker of the add/edit time form (`docs/features/pairs-and-teams/README.md`)
- **Flag:** env var `PAIRS_TEAMS_PICKER_PUBLIC` → parameter `pairsTeamsPickerPublic` (`config/services.php`), read through `CoPuzzlerPicker::isEnabled()` and exposed as Twig global `pairs_teams_picker_public`. Twig global — keep it resolvable in `.env` (see the operational note at the top).
- **Default:** **ON** since launch (2026-09-20, Jan's call: full rollout, fix forward). It is the kill switch now: `0` sends everybody but admins (`is_granted('ADMIN_ACCESS')`) back to the old co-puzzler rows. Only the *form UI* is gated: teams are resolved for every group time, the "Pairs & teams" page, team pages and filters are live for everyone.
- **Gated files:**
  - `src/Services/CoPuzzlerPicker.php` — `isEnabled()`, the single decision point
  - `src/Controller/PuzzleAddController.php`, `src/Controller/EditTimeController.php` — pass `copuzzler_picker_enabled`; the old rows' favorites query only runs while the old UI renders
  - `templates/_solving_time_form.html.twig` — picker vs. old rows (`_group_puzzler_input.html.twig` + `add_copuzzler_controller.js`)
- **Remove when:** the picker has been live without trouble for a couple of weeks — then delete `templates/_group_puzzler_input.html.twig`, `assets/controllers/add_copuzzler_controller.js`, the `favorite_players` template variable of both controllers, `forms.choose_from_favorites` / `puzzle_add.teamplayer` / `puzzle_add.add_puzzler` / `puzzle_add.group_puzzling` / `puzzle_add.player_code_info` translations, and the flag itself

## Online competitions for organisers (`ONLINE_ROUNDS_FOR_ORGANISERS`)

- **Feature:** online timing of competition rounds - personal links, the participant page, the control room and the review (`docs/features/online-competitions/`, the prototype on its way to the first public online competition in Q1 2027)
- **Flag:** env var `ONLINE_ROUNDS_FOR_ORGANISERS` → parameter `onlineRoundsForOrganisers` (`config/services.php`, bound as `$onlineRoundsForOrganisers`) → `OnlineRoundsFeature::isAvailableTo(?string $playerId)`, the single decision point → voter attribute `ONLINE_ROUNDS_MANAGE` (`OnlineRoundsVoter`, subject = competition id: `COMPETITION_EDIT` **and** the feature). Not a Twig global - templates ask `is_granted('ONLINE_ROUNDS_MANAGE', competitionId)`
- **Default:** `0` (`.env`). Admins (`is_granted('ADMIN_ACCESS')`) always have it - they set up the test cups; `1` opens it to every organiser of an event (anyone with `COMPETITION_EDIT` on it)
- **Gated files:**
  - `src/Services/OnlineRounds/OnlineRoundsFeature.php` — `isAvailableTo()`
  - `src/Security/OnlineRoundsVoter.php` — `ONLINE_ROUNDS_MANAGE`
  - the organiser pages and menu entries of online timing check the voter (added by the Phase 1 streams - list them here)
    - C1 (organiser set-up): `src/Controller/OnlineRounds/{OnlineRoundSettings,OnlineLinks,OnlineLinksCsv,OnlineLinksQrSheet,RegenerateOnlineLink}Controller.php` (`denyAccessUnlessGranted(ONLINE_ROUNDS_MANAGE)`); the event's ⋯ menu "Online timing" (`templates/events/_manage_items.html.twig`, `is_granted('ONLINE_ROUNDS_MANAGE', item.id)` for online events); the round tools "Online timing" + "Personal links" (`templates/official_results/_round_tool_links.html.twig` → Twig `online_round_tools()` → `OnlineRoundTools`: `OnlineRoundsFeature` first - no statement while it is off - the voter last)
  - the scheduled start of the round stopwatch (stream D) - `templates/manage_round_stopwatch.html.twig`: "Start in 10 s", "Start at a set time" and "Cancel the start" only with `can_schedule` (`is_granted('ONLINE_ROUNDS_MANAGE', competitionId)`); `src/Controller/ScheduleRoundStartController.php` + `src/Controller/CancelRoundStartController.php` pass `requiredAttribute: ONLINE_ROUNDS_MANAGE` to `AbstractRoundStopwatchController::act()` (403 `{"error": "scheduling_unavailable"}` for JSON, a flash otherwise, nothing changes). Start / Stop / Reset and the countdown display stay for every organiser (`COMPETITION_EDIT`)
- **Not gated:** a personal link (`/{_locale}/compete/{token}` and its API) - the token is the access right, and a link exists only after someone the voter allowed turned online timing on. Nor are the places that show existing links to whom they already belong: the event page's "Open my competition page" (the participant's own link) and the participants sheet's read-only "Personal link" column (organisers with `COMPETITION_EDIT` of an event whose round uses online timing)
- **Tests:** `OverridesFeatureFlagEnv` (`overrideFeatureFlagEnv('ONLINE_ROUNDS_FOR_ORGANISERS', true)` before the kernel boots), `tests/Security/OnlineRoundsVoterTest.php`, `tests/Controller/ScheduledStartFeatureFlagTest.php`
- **Remove when:** the public launch opens online competitions to every organiser (implementation-plan.md 4.7) - delete the flag and `OnlineRoundsFeature`; `ONLINE_ROUNDS_MANAGE` becomes `COMPETITION_EDIT` alone (or the voter goes). The scheduled start may open earlier, right after the test cups (docs/TODO.md "Online competitions"): drop `can_schedule` and the two `requiredAttribute` arguments

## Display image preset (`DISPLAY_IMAGE_PRESET` = configuration, no flag)

- **Feature:** the pictures of timer screens and stream overlays (competition toolkit D7, `docs/features/competitions-management/displays.md`, design `toolkit/D-displays-overlays.md` §10.2) are served through imgproxy with a preset sized for a 1920 × 1080 screen
- **Config:** env var `DISPLAY_IMAGE_PRESET` → parameter `displayImagePreset` (`config/services.php`, `%env(trim:string:…)%`) → `DisplayImages` (the URL builder of the display renderer). `display` (the `.env` default - dev, tests and production) = `{NGINX_PROXY_BASE_URL}/preset:display/plain/<path>`; empty = the original upload, `{NGINX_PROXY_BASE_URL}/original/<path>` (`UploaderHelper::getPublicPath()`). A value that is no plain name (`[a-z0-9_]{1,40}`) falls back to the original - a typo never breaks a running event's pictures
- **Preset:** `display=rs:fit:1920:1920` (no format pinned = WebP with alpha kept) in dev `compose.yml` and on lily (`apps/myspeedpuzzling/compose.yaml` `IMGPROXY_PRESETS`, applied 2026-11-17, lily.srv journal) - no manual step. A new preset name must reach imgproxy **before** the app names it (imgproxy refuses an unknown preset, every display picture breaks); roll back by setting `DISPLAY_IMAGE_PRESET=` (empty) in the web env
- **Remove when:** never - it is configuration; empty is the safe fallback

## Live video of online competitions (`LIVEKIT_*` = the switch, no flag)

- **Feature:** live video of online rounds - puzzle cameras in the control room, the host's voice, the studio, spectators (`docs/features/online-competitions/README.md` §5.12, `contracts/phase-1b.md`)
- **Switch:** `LiveKitSettings::isAvailable()` - `LIVEKIT_API_URL`, `LIVEKIT_PUBLIC_URL`, `LIVEKIT_API_KEY` set and `LIVEKIT_API_SECRET` at least 32 characters (HS256). Off = the `.env` default, and production until its LiveKit server exists (lily.srv ADR D78): every video endpoint answers 409 `video_unavailable`, the participant state / heartbeat answers carry no `studio` / `studioInviteId` key (byte-identical to before), the online timing page shows no video switches. On top, per round: `online_round.video_enabled` and `participants_see_each_other`. Locally: the four dev values from `.env`'s comments into `.env.local` + `docker compose --profile video up -d livekit`
- **Gated files:** `src/Services/LiveKit/*`; `src/Controller/Compete/{ApiVideoToken,ApiStudioAnswer}Controller.php`, `src/Controller/OnlineRounds/{OnlineVideoToken,OnlineStudioInvite,OnlineStudioEnd}Controller.php`, `src/Controller/LiveKitWebhookController.php`; the `studio` parts of `ApiStateController` / `ApiHeartbeatController`; the video switches of `OnlineRoundSettingsController` + `templates/online_rounds/settings.html.twig`; later the video parts of the participant page, the control room / studio and the watch page (Phase 1B streams VP / VM / VS)
- **Tests:** `.env.test` turns it on with fake values and a mocked server API (`config/services_test.php`); the off path is tested by replacing `LiveKitSettings` in the test container
- **Remove when:** never - it is configuration, like the social login credentials. Emptying the four values is the kill switch

## Completeness check of online finish photos (`ONLINE_CV_URL` = the switch, no flag)

- **Feature:** the automated, advisory "no missing pieces" check of every finish photo of an online round (`docs/features/online-competitions/README.md` §5.8, Phase 3): the CV worker (`tools/online-cv/`) answers complete / gap (boxes) / unsure; the review shows the verdict on each finish photo and lists "needs a look" first, the accuracy report compares it with the reviewer. Nothing decides by it.
- **Switch:** `OnlineCvSettings::isOn()` - `ONLINE_CV_URL`, the worker's base URL on the internal network. **On in production since 2026-10-14** (Jan's yes; lily.srv runs the `online-cv` worker, `ONLINE_CV_URL=http://online-cv:8000`). Off = the `.env` default (dev, tests): no photo is sent anywhere (`VerifyOnlineMediaHandler` dispatches nothing, `CheckOnlineFinishPhotoHandler` returns at once), the review's JSON carries no `check` / `completenessCheck` key and its page no badge, switch or text of it, the accuracy report no completeness line (its CSV keeps the two columns, empty). Locally: `ONLINE_CV_URL=http://online-cv:8000` in `.env.local` + `docker compose --profile cv up -d online-cv`
- **Gated files:** `src/Services/OnlineRounds/{OnlineCvSettings,OnlineCvClient,OnlineCvInputs}.php`, `src/MessageHandler/{CheckOnlineFinishPhoto,CheckOnlineRoundFinishPhotos}Handler.php` (+ the dispatch in `VerifyOnlineMediaHandler`), `src/ConsoleCommands/CheckOnlineRoundCompletenessCommand.php`, the completeness parts of `OnlineReview` / `OnlineAccuracy` and of `templates/online_rounds/{review,review_texts,accuracy}.html.twig`, `assets/online/review_check.js` (used only while `round.completenessCheck`); the reference image card of `OnlineRoundSettingsController` + `templates/online_rounds/settings.html.twig` (stream RF - the upload form, preview, "Remove", "Check the finish photos again"; off: no card - an uploaded reference stays and is used again once the check is on)
- **Tests:** `.env.test` keeps it off; the tests of it turn it on (`tests/OnlineCvTesting.php`) with the worker answering from `OnlineCvHttpMock`
- **Remove when:** never - it is configuration, like `LIVEKIT_*`. Emptying it is the kill switch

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
