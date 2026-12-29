---
paths:
  - "src/**/*PlayerHeader*"
  - "src/**/*CommunityScope*"
  - "src/**/*CommunityPlayer*"
  - "src/**/*CommunityStats*"
  - "src/**/*CommunityPeriod*"
  - "src/**/*CommunityFacts*"
  - "src/**/*MostActive*"
  - "src/**/*PlayerMoment*"
  - "src/**/*PlayerCard*"
  - "src/**/*Comparison*"
  - "src/**/*FindSimilarSpeedPuzzler*"
  - "src/**/*UserBlock*"
  - "src/**/*HiddenPlayers*"
  - "src/**/*PrivateProfile*"
  - "src/**/*Timezone*"
  - "src/**/*GettingStarted*"
  - "src/**/*FinishProfile*"
  - "src/**/*WhatStandsAbove*"
  - "src/**/*Notification*"
  - "src/**/*RecentActivity*"
  - "src/**/*HintType*"
  - "src/**/*DismissHint*"
  - "src/**/*AnnouncementModal*"
  - "src/**/*ModalImpression*"
  - "src/**/*OptOut*"
  - "src/**/*Karma*"
  - "src/**/*Xp*"
  - "src/**/*Achievement*"
  - "src/**/*Badge*"
  - "src/**/*PlayerCode*"
  - "src/**/ProfileLink/**"
  - "templates/profile_link/**"
  - "docs/features/profile-link.md"
  - "src/**/*Feedback*"
  - "src/**/*FeatureRequestEmail*"
  - "src/**/*Favorite*"
  - "src/Services/Karma/**"
  - "src/Services/Xp/**"
  - "src/Services/Badges/**"
  - "src/Services/Progression/**"
  - "src/Services/Community/**"
  - "src/Services/AnnouncementModals/**"
  - "templates/player/**"
  - "templates/players/**"
  - "templates/components/Players/**"
  - "assets/styles/players/**"
  - "src/**/*PlayersScope*"
  - "src/Controller/PlayersController.php"
  - "templates/comparison*/**"
  - "templates/private_profile/**"
  - "templates/onboarding/**"
  - "templates/notifications/**"
  - "templates/karma/**"
  - "templates/xp/**"
  - "templates/player_favorite_puzzlers.html.twig"
  - "templates/_player_line.html.twig"
  - "templates/feature_request_emails/**"
  - "templates/_footer*"
  - "templates/**/_footer*"
  - "assets/**/*relative_time*"
  - "assets/**/*live_refresh*"
  - "assets/**/*notification*"
  - "assets/**/*timezone*"
  - "assets/**/*compar*"
  - "assets/**/*holo*"
  - "docs/features/player-header.md"
  - "docs/features/player-profile.md"
  - "templates/player_profile/**"
  - "docs/features/players-page/**"
  - "docs/features/home-feed/**"
  - "docs/features/player-comparison.md"
  - "docs/features/player-blocklist.md"
  - "docs/features/content-reports.md"
  - "src/**/*ContentReport*"
  - "templates/report_content/**"
  - "docs/features/private-profile-allow-list.md"
  - "docs/features/player-timezone.md"
  - "docs/features/getting-started-guide.md"
  - "docs/features/notifications.md"
  - "docs/features/live-activity-feed.md"
  - "docs/features/hint-dismissing.md"
  - "docs/features/announcement-modals.md"
  - "docs/features/opt-out.md"
  - "docs/features/karma.md"
  - "docs/features/xp-levels/**"
  - "docs/features/badges.md"
  - "docs/features/feedback-screenshots.md"
  - "docs/features/feature-requests.md"
  - "docs/features/site-footer.md"
  - "src/**/*Hub*"
  - "src/**/*EditProfile*"
  - "src/**/*PlayerProfile*"
  - "src/**/*Avatar*"
  - "src/**/*Leaderboard*"
  - "templates/**/*player*"
  - "assets/**/*player*"
  - "templates/**/*achievement*"
  - "assets/**/*achievement*"
  - "templates/**/*xp*"
  - "assets/**/*xp*"
  - "templates/karma/**"
  - "assets/**/*karma*"
  - "templates/**/*live_refresh*"
  - "templates/**/*page_crumbs*"
  - "templates/**/*country_field*"
  - "templates/**/*language_menu*"
  - "templates/**/*feedback*"
  - "assets/**/*feedback*"
  - "templates/**/*footer*"
  - "assets/**/*footer*"
  - "assets/**/*compact_bar*"
  - "assets/**/*share_link*"
  - "assets/**/*page_ticker*"
  - "assets/**/*translation_choice*"
  - "assets/**/*last_piece_reveal*"
  - "templates/**/*comparison*"
  - "assets/**/*comparison*"
  - "templates/**/*Comparison*"
  - "templates/**/*PlayerHeader*"
  - "templates/**/*RecentActivity*"
  - "templates/**/*hub*"
  - "assets/**/*hub*"
  - "templates/**/*welcome*"
  - "templates/**/*finish_profile*"
  - "templates/**/*getting_started*"
  - "src/**/PrivateProfile/**"
  - "src/**/FeatureRequestEmails/**"
  - "src/**/Players/**"
  - "src/**/Xp/**"
  - "src/**/Karma/**"
  - "src/**/*Block*"
  - "src/**/*PlayersDirectory*"
  - "src/**/*Spotlight*"
  - "src/**/*SuggestedPlayers*"
  - "src/**/*PlayersPerCountry*"
  - "src/**/*PlayerConnections*"
  - "src/**/*Progression*"
  - "src/**/*PlayerVisibility*"
  - "src/**/*PlayerCountry*"
  - "src/**/*PlayerStatistics*"
  - "src/**/*PlayerStats*"
  - "src/**/*SubscribedPlayers*"
---

# Players, profiles and social features

Loaded automatically when you read or edit files of this area (the player header, Players page, compare, blocklist and private profiles, notifications, the activity feed, onboarding, karma/XP/achievements, hints and modals). Read on purpose when planning work here before touching code. Each entry is the as-built summary; its doc under `docs/features/` is the design of record - read it before changing behaviour, and update both when behaviour changes.

- **Player header**: `docs/features/player-header.md` — every page of one player uses `<twig:PlayerHeader player tab=… />`: one row of 52 px, once in the page (picture with the level ring, name - `:heading="true"` = H1 -, #CODE, Member, one round button on the profile - own Share, else Follow -, ⋯ with everything else, `player/_header_actions_menu.html.twig`) and the tabs, at the same height on every page. Sticky below 992 px, the thin bar from there (`slim_header_controller.js`, publishes `--compact-bar-height`). Tier, MSP place, karma and the signs (team, moderator, artist) = `<twig:PlayerStanding>` under the profile's tabs: no lock for guests, never a lock alone. Owner-only form/history pages: `:compact="true"` → one-line strip. The page of people you follow is the owner's alone (302 for anyone else), a blocked or private follower is not named (`GetFavoritePlayers::followersOf()`)
- **Tabs, the profile and Results**: `docs/features/player-results-page.md` — Profile · Results · Statistics · Insights (own) · Library (`Value\PlayerHeaderTab`); a player's other pages are rows on the profile (`tab="profile" :within="true"`). The body: `docs/features/player-profile.md` - its numbers (results, not puzzles) equal the pages they open; others: usual time only
- **Community page (was Players page)**: `docs/features/home-feed/phase-1-community.md` (design of record) + `docs/features/players-page/README.md` (people discovery, history) — route `players`, URLs `/en/puzzlers` unchanged, labelled "Community" (`menu.community`, H1 `puzzlers.title`; `menu.players` stays for GlobalSearch). World by default (`?scope=cz`, `CommunityScope`), period `?period=` (`CommunityPeriod`: Week = 7 d, Month = rolling 30 d (default), Last month = closed calendar month, All time). Header per platform (`players/_header.html.twig`): the apps title + one button beside it → scope sheet `players_scope` (`/native/{locale}/community/scope`, native modal, iOS `modal_style: medium` via `NativePathConfiguration::SCOPE_SHEET_ROUTES`, Android a bottom sheet), web dropdown (typeahead); from a pushed country screen another country `data-turbo-action="replace"`, World = the root URL (expected to pop back - not yet walked on the shells). Search: web/old shells the instant `Players:Search`, iOS (and Android without `top-bar`) a row → `native_search?type=players` (start type carried also with no text), Android `top-bar` none. Sections: `Players:Facts` (period switch `players/_period_switch.html.twig` + all four panels, `players_tabs_controller.js` group `period` on `.community-period-wrapper`, styles key on `aria-selected`/`aria-current` - survives the apps' morph), `Players:MostActive` (5 per period, every result counts, chips Week/Month only, "Show all" = directory `?period=`), `Players:People` (Most followed + New faces), Suggested for you (signed in only, a `target="_top"` frame `players_suggestions` loaded after the page with a placeholder of the section's height - `GetSuggestedPlayers` is 25-45 ms; `?return=` = the page, `ReturnUrl`; never morphed in the apps), country tiles + Country Cup (own windows), "Add your country" nudge; player card = Turbo Frame `player_card` (partials `players/_card*.html.twig` + `PlayerCardActions`, shared with the rating card; opened only through Twig `player_card(id, hidden: …)`); directory `players_directory` sorted Active ranks by `?period=&kind=all|solo` (`GetMostActivePeople::columns()`, bare list = Month, server links), also under every country page. **Everything listed is precomputed** every 15 min by `myspeedpuzzling:recalculate-community-stats`: `community_player_stats` (per period and solo columns), `community_scope_stats`, `community_period_stats` (facts per scope × period, one bulk statement; "each result once": the world from the result rows incl. tracker-less imports, a country once per result when any registered person lives there; window stored in the row - labels never from the page's clock; until the first run Facts render only the switch), `player_moment`. A person-result = solo tracker + every registered pair/team member (`IS DISTINCT FROM`: claimed members of imported results too). **Privacy floor**: a country with < 5 people active in a period shows one line and no number for it (`CommunityPeriodFacts::isBelowPrivacyFloor()`, pinned by `CommunityFactsTest`). **Busiest day** = a result's own finished day, never converted (only a `tracked_at`-only result goes through the scope's zone); day-precision results only; Month's weekday over the last 28 full days. Window words: `community_period_window()` (plain string, visible line on every panel). Person lists are public-only for everybody, hidden players filtered inside each ranked list; Most active + People come from `CommunityPeopleLists` (Redis entries per list × scope of one cron run with 5 spare rows, rebuilt by the cron right after each run; every render passes a read-time guard by primary key - public, in scope, not hidden, identity of now, same run - else rebuilt or read live; a viewer who hides somebody always reads live; doc "Caching and rollout timing"). Home (`hub.html.twig`) is the feed alone since then. Guards: `PlayersPageCanaryTest`, `PlayersPageQueryBudgetTest` (guest 5, country page 6, sheet 1, signed in 9 + the suggestions frame 3; the cached lists' path too), `CommunityStatsCalculatorPeriodsTest`, `CommunityPeopleListsTest`. **Look** (2026-12-09, doc "Fixes and design pass" + "Round 2"): a section's header (title, window/status line, switches) stays on the page and only its content (list, board) is a white card with `$box-shadow-sm` from md up (mixins `players-surface` / `players-content-card`), flat on phones; country tiles are white shadowed cards at every width; nothing stretched to equal heights; fact cards are grey with a delta vs the previous window (`community_period_stats.prev_*`, `CommunityPeriodFacts::hasComparison()` - none below the privacy floor, now or before); moments are one quiet line (`_person.html.twig` `note`), never pills - a white card on white always has the shadow, never a card in a card; anything `position: absolute` (a `.visually-hidden` span) inside a sideways-scrolling box needs a positioned ancestor inside it, or it widens the page; Cup tabs = month names + Live, status line "December so far · N days to go" (`CountryCup::getDaysLeft()`)
- **Compare (line-ups)**: `docs/features/player-comparison.md` — replaces the old 1:1 `compare_players` page (old URLs 302 to a no-write `?with=` preview). **Persistent** per-player line-ups in `comparison_subject` (player = solo times, `puzzling_team` = exact pair/team), **like with like**: separate Solo · Pairs · Teams line-ups, never mixed. Cap per kind `ComparisonLimits` (members 10 incl. yourself; free Solo = you + 1, Pairs/Teams 2; at the cap free users get a swap). Page `comparison` (`/{_locale}/compare`, Live component `Comparison`, URL is the filter state via `ComparisonCriteria::fromUserInput()` - members-only values (which try, custom range, brand, difficulty, difficulty sort) stripped server-side); 2 subjects = head-to-head + side-by-side rows, 3+ = league table + Table (default)/Cards views (`player.comparison_view`; one switch Table · Cards · Charts, with 2 subjects Puzzles · Charts, `comparison/_view_switch.html.twig`; the Duel view was removed 2026-10-03), the A/B pair picker only above the charts and next to a lead/lag sort; "Show more" paging belongs to a list (`Comparison::$pagedList`) - never reset paging in a prop's `onUpdated` hook, Live re-sends `<select data-model>` values whose option differs from the prop (`""` vs null) with every request; "Clear" = `ClearComparisonLineUp` (Solo keeps you); members: charts (`ComparisonCharts`) and "Someone at your speed" (`FindSimilarSpeedPuzzler`) - **never call it "rival"**. One aggregate statement for all subjects (`GetComparisonResults`), builder in PHP (`ComparisonBuilder`), query count constant in line-up size. Visibility re-checked on every read; handlers use explicit owner ids (`ComparisonSubjectVisibility`), only the viewer's own blocks hide. The viewer's line-up rides on the profile row (`PlayerProfile::$comparisonLineUp`) → header compare button (icon-only; Favorite becomes a star below 380 px when Message is shown - measured in 6 locales), ⋯ menu, team page button and the floating launcher pill cost 0 queries. The pill (doc "Launcher out of the way"): phones = avatars + count (label from 576 px), slips away on scroll down (`comparison_launcher_controller.js`), chevron puts it aside as an edge tab - cookie `ComparisonLineUp::LAUNCHER_ASIDE_COOKIE` (written by the script, set again by POST `comparison_launcher_aside`: Safari caps script cookies at 7 days) read by the server (no blip), out in full right after an add; Android app (`is-android-app`) keeps no room for `env(safe-area-inset-bottom)` (the WebView reports the nav bar under the native tab bar). Add/remove from other pages = POST + stateless CSRF (`comparison_add`/`comparison_remove`), PRG
- **Player blocklist**: `docs/features/player-blocklist.md` — site-wide "stop seeing this player" (safety feature: the blocked side must never be able to tell). One `user_block` row = *blocker must not see blocked*; `source = self` (profile menu, listed + removable in edit-profile) vs `source = admin` (SQL-only, protects the blocked player, never shown to nor removable by the blocker — runbook in the doc). Read side has no chokepoint: **every `src/Query` statement returning other players' identity embeds `HiddenPlayers::sqlExclude()` / `sqlExcludeTeam()`** (empty string when the viewer blocks nobody → SQL and plans unchanged; filter *inside* ranked subqueries so positions close up; group times survive when the viewer took part). `GetPlayerProfile::byId()` 404s hidden players for all profile pages + `/api/v1/players/{id}`. Guests, cron, async handlers and `/admin` see everyone; async notification handlers check `GetUserBlocks::blockersOf()` instead. Aggregates and bilateral history (lending, sales, ratings) are deliberately unfiltered. "Block this player" from a gallery or a Community event photo (`block_by_content`, galleries.md G3 / E3) blocks its owner / uploader, and from another player's comment on a result (`result_comment`, by comment id, a masked author too - phase-4-comments.md) its author; a lounge chat line of an online competition blocks its writer (`compete_lounge_block`, venue-parts.md §4). **Comments' shadow rule**: a comment by somebody any registered owner of the result blocks is accepted and shown to its author only, and notifies nobody (the blocked side must not be able to tell); the blocklist page shows a private player masked for the blocker as "Hidden Puzzler" only - no code - and unblocks by the block's own id, never the player's (galleries.md "As built (E3)"). Guards: `BlocklistCanaryTest` (add every new player-listing page) + `BlocklistQueryCoverageTest` (allowlist with reasons)
- **Report (profiles, a result's caption, other players' comments on results, marketplace listings)**: `docs/features/content-reports.md` — `report_content`
  (`/{_locale}/report/{player|result|result_comment|listing|gallery|event_photo}/{id}`, signed in; `result` = the owner's
  own caption, `result_comment` = another player's comment by its id (shown to the reporter - a Hidden Puzzler's too, its
  author the report's subject; own / unseen / shadowed = 404, phase-4-comments.md), form in `modal-frame` or a full page; a
  gallery only with its `?proof=` - galleries.md G3; an event photo by `GetEventPhotos::seenBy()` - E3) → `ReportContent`
  → a `content_report` row holding a plain-text copy of what was reported (no FK to the subject - listings get
  sold), one pending per reporter + subject, ≤ 20 a day, an e-mail to `SupportContact::EMAIL` per report;
  never on your own content (404). Admins: section under the chat reports on `/admin/moderation` (`GetContentReports`,
  `ResolveContentReport`, the existing warn / mute / marketplace ban / remove listing). Entry points: the player ⋯
  menu (next to Block), under somebody else's result comment, the marketplace and seller-list cards. Account
  deletion **keeps** the reports about the player (only the player link becomes null; no FK cascades a report away).
  Chats keep `ConversationReport` (first section of the dashboard, listed with either side deleted), e-mailed by
  `ReportConversationHandler` with the same template - the reporter's words, never the messages; every report stored,
  no e-mail while the same reporter's report of the chat from the last 24 h waits or once they have 20 stored chat
  reports in 24 h; resolving one closes the reporter's other pending ones of that chat; feature-request comment
  reports still have no queue
- **Private profile allow list**: `docs/features/private-profile-allow-list.md` — a private player lets chosen players see them (`private_profile_viewer`, owner → viewer, managed at `/en/who-can-see-my-profile`; after a membership has ended the page still opens, to remove people only). **`PrivateProfileAccess` is the only code that may unmask a private player**: queries select `sqlIsPrivate('alias')` (or `sqlIsPublic()` in personal lists) instead of raw `is_private`, so `isPrivate` on every result/template/API means *hidden from this viewer* and anything unconverted keeps hiding. Costs no query: ids ride on the viewer's own profile (`revealedPrivatePlayerIds`), API tokens share the blocklist's lookup (`ApiViewerRelations`); bare column = byte-identical SQL for everyone else. Guests/cron/client-credentials reveal nobody; a block in either direction outranks the list; global rankings stay closed to private players for everybody. The public share image follows the player's *own* setting, never the viewer. Guards: `PrivateProfileCanaryTest` (add every new player-listing page), `PrivateProfileQueryCoverageTest` (raw `is_private` needs a listed reason)
- **Taking a person off a list** (favourites, Compare, "Who can see …"): at once with Undo, which passes every gate adding passes (`PeopleWhoComeBack`), names from `PeopleWords`; no Undo where it would be refused. `docs/features/undo.md` "People", `PeopleUndoTest`.
- **Player's time zone**: `docs/features/player-timezone.md` — `player.timezone` (IANA, null = unknown; only what `Value\TimezoneIdentifier` lists - PHP **and** ICU know it -, browser aliases like `Asia/Calcutta` mapped), private (`GetPlayerProfile::byUserId()` only, never `byId()`/API v1). Detected at sign-up by a hidden field (`timezone_detect_controller.js`: `/register`, `/register/social`; `/welcome` posts it once while empty), `DetectPlayerTimezone` only fills an empty value, no writes on GET; settings field `edit_profile#timezone` (grouped, ICU names, TomSelect, browser zone preselected but saved only on Save); "Add your time zone" notice (`HintType::ProfileCompletion`) on the own profile, which has one notice at a time (`WhatStandsAboveTheContent::onOwnProfile()`). The country field next to it (edit profile + `finish_profile`, both asked up front there) is a flag TomSelect (`_country_field.html.twig`, option values = codes) preselecting "We think you're from …" while empty: the time zone's country (`TimezoneIdentifier::countryCodes()`, saved zone else the browser's), else the browser language - no IP geolocation (doc "The country guess"). `tracked_at` is UTC → convert with the player's zone, fall back to the country's main zone, then UTC
- **Player's year of birth**: `docs/features/player-birth-year.md` — optional `player.birth_year` (SMALLINT) in Edit profile, a native select of the years `Value\BirthYear` allows (1920 … this year − 13: nobody under 13 has an account - COPPA / Art. 8 GDPR / Google Play Families), not asked at sign-up (`finish_profile` builds the form with `birth_year: false`, the stored year rides along). **Never shown nor shared**: only `GetPlayerProfile::byUserId()` selects it (own row + own data download `about.birth_year`); purpose = future age-group filters/statistics, filling it in is the opt-in - derive the group in SQL, never select the year. Guard `BirthYearPrivacyCoverageTest` (every file mentioning it listed with a reason). Privacy policy section 23
- **Getting started (newcomer onboarding)**: `docs/features/getting-started-guide.md` — name asked at registration; `/welcome` = one question + big buttons (native *and* social sign-up land there); slim `finish_profile` page reusing `EditProfileFormType`/`EditProfile`; "Getting started" card on the Hub + the player's own profile = 5 steps **derived from data** (`GetGettingStartedProgress`, nothing stored), newcomers only (14 days), hidden via `HintType::GettingStartedChecklist`, auto-dismissed by `HubController` when complete, on the Hub open until the first puzzle, on the profile folded; public guide `getting_started` in **all 6 locales** (no screenshots, anchors pinned by test, linked from footer/user menu/FAQ). Deliberately no tour/modal — research in the doc
- **Statistics page**: `docs/features/player-statistics.md` (redesign 2026-12-11) — raw data counted, charted and filtered (Insights = interpretation; owner cross-link). Live component `PlayerStatistics` + `PlayerStatisticsReportBuilder` (one load of solo + group results, counted in PHP). Period Month · Year · All time + stepper + picker (year chips, month grid with dots from `countSolvesPerMonth()`), members' own dates; scope chips All/Solo/Pair/Team; members-only: deltas on the volume tiles (a running month/year against the same days of the one before, `StatisticsPeriod::comparison()`), activity chart (`statistics_activity_controller.js`), every size with times, every brand, personal bests, "How the puzzles were solved" (rows filter), records, filters sheet. Free viewers: tiles, streak, top 3 sizes/brands, lock lines and a **made-up** blurred teaser - never their data behind a blur; members-only URL values stripped and reflected. One-of chips are buttons + LiveActions (a radio's `""` never matches a null prop). Relax solves count for every size (`docs/features/relax-solves.md`); unfinished = pieces/time only, suspicious nowhere; day buckets only day precision. "New" badge until `NewPageBadgeTwigExtension::NEW_UNTIL` (Insights links too: `insights_page_is_new()`)
- **Notifications**: `docs/features/notifications.md` — no bell for guests; the bell's number = news about the reader only, new finishes alone = a dot (`BellCount`, `bellForPlayer()`); **two lists** (`NotificationList`): news about the reader (a partner's `TimeAddedWithYou` too) = the bell's, followed puzzlers' times = one line in it → `/notifications/times`; dropdown (8 rows, `notifications_dropdown_controller.js` loads `<turbo-frame id="notifications-dropdown">` at every opening, the answer marks everything read; new = unread or read at this look, `NotificationsSeen` / `?since=`, the page: `NotificationsSitting`; a push over the open list offers "Show new", never drops a load) + "Show all, N more new"; **headings** (`NotificationLook::sectionOf()` = `firstOfTheLook()` in SQL: news new or of today / new finishes → Today / This week / Earlier) and **folding** (one puzzler's ≥ 3 finishes of a day, never a Hidden Puzzler's nor a secret puzzle, `NotificationListBuilder`); 30 at a time with "Show more" frames (`?offset=`); `GetNotifications::forPlayer()` picks the page first (`MATERIALIZED` CTE `page`, the hidden-player rule `notHidden()`) and every UNION branch reads `FROM page notification` - never `FROM notification` (a new `target_*` column has no statistics for weeks: #286/#288 scanned all 4.55M rows). Daily `myspeedpuzzling:prune-read-notifications` deletes read `SubscribedPlayerAddedTime` older than 90 days in 50k batches. **Rows** (doc "The rows", 2026-12-17): `<li class="ntf-row">` - `_finish.html.twig` (name + when · puzzle name + pieces · time, pills, applause + comments) or `_event.html.twig` (one sentence per type: `who`, `text`, `quote`, `actions`, `image`); the row opens its subject (`row-link`), a Hidden Puzzler's or secret puzzle's opens nothing and names nothing (`puzzle_is_secret`); container queries, `_notifications.scss`. **Live badge** (doc "Live badge"): private topic `/notifications-count/<id>` (a base topic of `MercureTopicCollector`); `PublishNotificationCountsMiddleware` (outside the transaction) publishes after the outermost commit the readers `NotificationCountChanges` collected (entity listener + the repository's bulk writes - a new bulk writer notes its readers too), counted by `bellForReader()` (the reader's own blocks, never the viewer's), > 10 readers via the worker; the stream replaces `#notifications-unread-count` + the apps' `native-nav-badge-notifications`, numbers only. **The page is for the notifications** (2026-12-12): no status banner; the apps' one-time "Get notified on this phone" offer only while undetermined, "Not now" per installation (push-notifications.md). **Notification settings** (`push_notification_settings`, `/en/notification-settings`, old push URL 301; ⚙ + Edit profile): In the app (bell always on + switches) · On this phone (state row + categories + phones) · E-mail, each form autosaved (`X-Settings-Autosave` → JSON) through the same `EditMessagingSettings` / `EditPushSettings` (`MessagingSettingsForms`, form sections); Edit profile keeps only who may message you; iOS inset grouped / Android M3 / web (`_notification-settings.scss`) - doc "Settings"
- **Live activity feed (Hub + Recent activity)**: `docs/features/live-activity-feed.md` — the `RecentActivity` component has **no `data-poll`** (a bare `setInterval`: 91 % of its refreshes came from desktop tabs open for hours). With `autoRefresh` (Hub, `/recent-activity`) `live_refresh_controller.js` sits on its root: re-render every 60 s (±5 s jitter) only while the component is shown, the page visible and somebody interacted in the last 30 min; back on screen = refresh at once if due; failed refresh = 60/120/300 s backoff, never the error modal (also clears the request Live Component leaves stuck after a rejected `fetch`). The status line "Auto-update in 42 seconds ◯" (`_live_refresh_status.html.twig`, rendered by the component as `data-live-ignore` so no morph touches it; on the Hub on the "Show more" row, on `/recent-activity` in the gap above the table) counts down and is the WCAG 2.2.2 pause/resume button (pause/play icon in the ring, a pause is page-wide); its ring fills smoothly through two Web Animations of `transform` only (compositor, never a stroke animation - that repaints every frame; steps under reduced motion). Its texts come from `browser_translation()` = raw message + the locale of the catalogue that defines it, so `assets/translation_choice.js` picks the plural form like PHP's fallback does (English rules on a page not yet translated). "… ago" labels count up everywhere the feed renders (`relative_time_controller.js` + `assets/relative_time.js`, one page-wide timer `page_ticker.js`): `<time datetime data-relative-time>`, raw `time` catalogue strings via `relative_time_messages()`, server clock offset, < 28 days only; **wording parity with Twig `|ago` is pinned by `RelativeTimeParityTest` (node)**. JS writes label text only, never attributes (Live Component re-applies JS-changed attributes after a re-render). Rows carry ids (`activity-{all|favorites|player}-{id}`) so a new row is inserted, and "Show more" is a class on `.ra-list`, kept across refreshes. Mercure deliberately not used: the feed is personal (blocklist, private profiles), see the doc for the competition-scale plan
- **Hint Dismissing**: `docs/features/hint-dismissing.md` — Dismissable hint banners with `dismiss-hint` Stimulus controller, `HintType` enum, per-user persistence
- **Announcement modals**: `docs/features/announcement-modals.md` — modals the site opens by itself, **once per player ever**: `AnnouncementModal` enum + a template per case that stays in the code + one `AnnouncementModalRule` service each (no queries in rules - they run on every page view), picked by `ResolveAnnouncementModal` (full-page GET only, quiet routes, no `?return=`, web only except `showsInApps()` = the Christmas greeting, 14-day pause between modals, `ignoresCooldown()` for the XP reveal and Christmas 2026). **Never twice, never used up unseen**: a page carries only a marker (`announcement_modal()`, `base.html.twig` its only caller); after 2 s visible and quiet `announcement_modal_controller.js` asks `ClaimAnnouncementModalController`, which claims (`INSERT .. ON CONFLICT DO NOTHING` into `player_modal_impression`) and hands the HTML to the one winner. The browser's `seen_at` report is for counting only, never a reason to show it again. `player.modal_displayed` is dead and gets dropped one release later (blue-green)
- **Opt-Out Features**: `docs/features/opt-out.md` — Streak and ranking opt-out for players
- **Karma**: `docs/features/karma.md` — 1 karma per accepted contribution to the puzzle database (approved change/merge request or box, approved puzzle with an EAN - earliest copy of merged duplicates only, each moderator decision (boxes too), direct edit and time verification - an import decided by its card = 1; own proposal decided = 1 in total), no caps, admins count too (since 2026-10-12), never negative, no XP. Kudos: `KARMA_INFINITE_PLAYER_IDS` (prod env only) shows "∞ karma" golden - display only (`InfiniteKarma`). **Derived, no ledger**: `KarmaDerivation::itemsCte()` is the one rule, `player.karma` its cache (`KarmaRecalculator`, set-based UPDATE; `RecalculateKarma` async from the deciding handlers, `myspeedpuzzling:recalculate-karma` daily). History `karma_history`, explainer `karma_explainer`, list = `xp_leaderboard?tab=karma`, header chip, proposer track record in the review queues. Launches with XP behind `XpFeatureGate`
- **XP / Levels / Achievements**: `docs/features/xp-levels/` — XP ledger + level curve (1–50), tiered achievements with Achievement Points (21 since 2026-10-29) + the single-tier Early Adopter and **Santa Claus** (secret: a gift voucher bought in December, buyer's zone, once for ever; texts only hint - docs/features/badges.md "Santa Claus"; single-tier ones count in their holders' total only, `BadgeType::singleTier()`), weekly content digest, launch runbook. **New achievements come in monthly drops**: an `AchievementDrops` entry per drop ("New" tag 30 days, digest block, reveal invite in digest + Hub - no modal), released by `recalculate-badges --sync` then `date-achievements-from-history --earned-since` (runbook in docs/features/badges.md "Achievement drops"). No feature flag: the launch switch `xp_settings.launch_ready_at` (set by `myspeedpuzzling:xp-backfill` only after it verified the history) keeps it admin-only until then; achievements grant AP only, never XP; formula cutoff = the deploy moment (`xp_settings.full_formula_from`); the launch reveal is an announcement modal + `/my/xp-reveal`; living doc in `docs/features/xp-levels/README.md`, decisions in `launch-2026-10.md`. UX polish design of record (every decision with its reason): `docs/features/xp-levels/ux-polish/design-spec.md` - achievements shelf (`_achievements_layout`/`_achievement_cell`), the detail sheet (`_achievement_info_modal`, holo medal `holo_medal_controller.js` with masks precomputed by `tools/badge-art`, medal serial `GetAchievementMedal`, tiers still carrying the launch backfill's stamp = "Held at launch", `HeldAtLaunch` = the window deploy..switch; every other tier got the date its requirement was first met from `myspeedpuzzling:date-achievements-from-history`, 2026-10-12, docs/features/badges.md "Real dates"), breadcrumbs + back `_page_crumbs.html.twig`, every leaderboard's "where am I" `Value\LeaderboardWindow::board()` (a gap longer than 50 rows opens from both ends: down from the top rows, up from the viewer's rows - `revealGapAbove()`, design-spec §8.4)
- **Player code history**: `player_code_change` (previous/new code, when) - written by `EditPlayerCodeHandler` on every real change, cascades with the player. Read only by the short profile link (an old code follows its player until somebody takes it); a personal code is a member feature a free trial hands out too
- **Short profile link `/@code`**: `docs/features/profile-link.md` — 302 to the profile for people and search engines, a page of meta tags for chat apps' preview fetchers (so never publicly cacheable); preview card `ProfileCardRenderer` (puzzles, pieces, median 500 only with > 5 timed solo solves - never the best time nor a rank), follows the player's own privacy setting; share button + QR modal through `ProfileLinkUrl` / `profile_link_url()`; freed codes are never blocked, not a referral link
- **Feedback screenshots**: `docs/features/feedback-screenshots.md` — up to 3 pictures in "Send feedback" (pick, paste, drop), uploaded in the background into the player's `PhotoStash` like the add-time form's photos; `CollectUserFeedbackHandler` re-encodes each (`ImageOptimizer::toJpeg()`, 2000 px - no EXIF/GPS, decoding = the type check) and attaches the bytes inline to the e-mail - nothing stored, no links; an unreadable picture is left out with a note, the message always goes; rate limit `feedback` 10/h per player
- **Feature request e-mails**: `docs/features/feature-requests.md` — completed/declined → author, upvoters and players following every request (`player.feature_request_emails`: `upvoted` default / `all` / `none` = not even own requests), one-click unsubscribe on each; `feature_request.completed_at` + sort "Recently completed"
- **Site footer**: `docs/features/site-footer.md` — dark `$gray-900` footer, the same columns for everyone (Discover / Track / Learn / MySpeedPuzzling, no "New" badges since 2026-11-11, straight top edge — Jan's calls 2026-10-02); guests also get the newsletter band + grouped "Popular searches" (`<details>`, open from md up via `::details-content`); players only get a quiet "Turn it on" line when the newsletter is off (unticked box at registration since 2026-10-12, earlier players count as opted in); `_language_menu.html.twig` shared with the topbar
