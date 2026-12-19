---
paths:
  - "src/**/*Online*"
  - "src/**/*Compete*"
  - "src/**/OnlineRounds/**"
  - "src/**/OnlineJoin/**"
  - "templates/compete/**"
  - "templates/online_rounds/**"
  - "templates/online_join/**"
  - "templates/online_venue/**"
  - "src/**/OnlineVenue/**"
  - "src/**/*OnlineVenue*"
  - "src/**/*VenueCheckIn*"
  - "src/**/*ToVenue*"
  - "src/**/GetVenue*"
  - "src/**/Venue*"
  - "tests/**/OnlineVenue/**"
  - "assets/controllers/compete_controller.js"
  - "assets/controllers/online_*"
  - "assets/styles/compete.scss"
  - "assets/styles/online_*.scss"
  - "docs/features/online-competitions/**"
  - "tests/OnlineCompetitions/**"
---

# Online competitions

Loaded when you read or edit online timing code (the round's Online timing page, personal links, the participant's
compete page, the join link, review, control room, video, detection). The design of record is
`docs/features/online-competitions/` (README = design + §13 Jan's decisions, `implementation-plan.md`, **`STATUS.md` =
the living progress record**, `contracts/phase-*.md`, `join-link.md` = the join link + simple timer contract and its
"As built" sections). Read the doc before changing behaviour; update both when behaviour changes.

- **Online timing per round** (`online_round`; voter `ONLINE_ROUNDS_MANAGE` = `COMPETITION_EDIT` - **for every organiser
  since 2026-12-09, no flag**; the old `ONLINE_ROUNDS_FOR_ORGANISERS` is retired, `feature_flags.md`). Characterisation
  tests in `tests/OnlineCompetitions/Characterisation/` pin the behaviour existing rounds had before the join link
  (subsets of keys; the heartbeat's key set exactly) - never edit them to make a change pass.
- **One name per page** (organizer-guide naming pass, 2026-12-12 - keep it): the event's `online_links` page is
  **"Online timing"** everywhere (`online_rounds.links.title`: ⋯ menu, round tools, control room, settings page,
  toolkit card; sections "Rounds" + "Personal links"); a round's `online_round_settings` is **"Online timing settings"**
  (`online_rounds.settings.title`, breadcrumb under the event's Online timing); `manage_round_stopwatch` is **"Round
  Stopwatch"** (`competition.stopwatch.title`: title, h1, every link - "Start timer" stays the action button);
  the big clock `round_stopwatch` is **"Stopwatch screen"** (`competition.stopwatch.screen`) - the toolkit's hall display
  is another thing, **"Stopwatch display (hall TV)"** (`event_wizard.extras.timer_screen`, since 2026-12-15). Link to a page with its
  own title key, never a separate menu key. `OnlineTimingMenusTest::testEachPageHasOneNameWhereverItIsLinked`.
- **The organiser's online pages stand in the event's frame** (`docs/features/organizer-pages.md` "The online pages"; only
  the studio keeps its own head): the event's name is the h1, the page's name a section title. Control room without video
  = a row per person (`assets/online/control_rows.js`: `urgencyOf()`, `freshness()`), with video the console's cards;
  review = `checkFirst()`, `initialFilter()`, `mainConfirmation()` (drawing only). Online timing: one row per round with the one thing to do now - `OnlineRoundPhase` decides it, `OnlineTimingRounds`
  which single row holds the solid button (start buttons coral, the control room's too), `GetOnlineRoundsWaiting` counts what waits
  for a review and who is not entered (the tap / undo / run-start rule of `GetOnlineLiveParticipants` - change both). Where
  "Start timer" leads is one line: `OnlineRoundStartPage` / `online_start_url()`; with nobody going the participants
  sheet is the solid button. A round of today with nobody in it says so (`OnlineTimingRound::$isEmpty`), as does the
  Round Stopwatch; starting stays possible. The join link is a row above Personal links, changed in a round's settings.
  Settings: one form, a line each; a refused camera change takes its suggested confirmation back. Round Stopwatch before
  the start: "146 of 150 ready" (`online_ready_controller.js` on the `online_live` answer, every 10 s) in a line that keeps
  its height, so "Start in 10 s" never moves. Time zones of a list of rounds: `rounds_zone()`.
- **Personal links** (`competition_participant.online_token`, page `compete_page`, stateless `/api/compete/{token}/…`
  state/heartbeat/events/media - the heartbeat never touches Postgres, presence lives in redis-state). One round clock =
  the round stopwatch with a `scheduled` status (start in 10 s / at a moment, Mercure published after the commit,
  `RoundClock::stateHash()`). **Viewing never gives a link** (links page, CSV, QR sheet, internal API GET = reads,
  `GetOnlineLinks`): links come with `EnableOnlineRound` and the writes that add people (`ApplyParticipantSheetChanges`,
  `ApplyParticipantImport` → `OnlinePersonalLinks::giveMissingIfOnlineTimingIsUsed()`), the rest by the page's POST
  "Create the N links" (`online_links_generate`). Join-link partners never get one from these
  (`OnlineJoinLinkPartner`) - join-link.md "As built: no links from a page view" (2026-12-12).
- **How people take part** (`online_round.camera_mode`, join-link.md §3.1): **Simple timer** (`none`, the default for
  newly enabled rounds: one clock, a Finished button, no camera, the camera's settings forced off) or **Camera on the
  puzzle** (`required`, tagged Beta: evidence straight to S3 by presigned PUT - `OnlineMediaStorage`, optional second
  store + circuit breaker, daily `myspeedpuzzling:prune-online-media`). Locked from the round's start until a Reset.
- **Results** (`online_round.confirmation`, §3.2): `automatic` (default without camera) - a Finished tap becomes the
  official result once its 10-second undo has passed (`OnlineAutoConfirmTiming`: `AutoConfirmOnlineFinish` delayed
  30 s, safety net `AutoConfirmOnlineRound` at the round's end, `OnlineResultConfirmation` = the one write path through
  `RecordRoundResultsHandler`, `online_entry.auto_confirmed_at`; entered by nobody - `RecordRoundResults::$enteredAutomatically`,
  readers show "Automatic (online)" by the `OnlineAutomaticResult` rule, old rows too) or `review` (default with camera) - the organiser
  confirms in `online_review` (`ConfirmOnlineResult`, a result entered meanwhile is a 409). Any result stays correctable.
  **More than 15 s late = a host decides** (`OnlineLateReport`, `MAX_LATE_MS`: the server's first receipt minus the claimed
  moment; Done and time-up pieces, simple timer too; review box, control room chip, state `entry.waitsForHost` -
  venue.md §4 "A late Done").
  "Keep puzzling" sends `finish.button.continued` (`{eventId}`). A continued tap is never auto-confirmed, and an
  automatic result of it is **withdrawn** at once - official result cleared, entry pending again, so every page is right
  without knowing the case. The one rule: `OnlineReviewAssessment::automaticResultTakenBack()`, only while the result is
  still exactly what the automatic confirmation wrote and nobody touched it. Its other half, `decidedByPerson()` (confirmed, typed, qualified, published), also feeds the state's `entry.decidedByPerson`: the page shows that result as final, no "Keep puzzling" (`personDecision()`) - never a JS copy of the rule; no push carries it, the page asks every 60 s for 2 h after a finish (`DECISION_POLL_MS`). A typed same value over an automatic result is sent and becomes the organiser's - desk and participants sheet (`PendingChanges.set(…, adopt)`, `enteredAutomatically` in both states). Publishing takes the participants lock (venue.md §4). Never add "confirmed, but…"
  conditions to single pages. The puzzler's page says "recorded" only once the state does (`finishCaption()`), never by time.
- **A round's open end holds the page** (`OnlineAccess::roundWithOpenEnd()`). A participant still solving when a round
  ends (End now or the time limit) keeps that round on their page while another round is next, until they answer the
  pieces question, get a result, a Reset happens, 15 min pass, or a round they are entered in goes live.
  - Two rounds live at once: the one the person is entered in wins, then their own next / last round, then the earlier start (`OnlineAccess::firstEntered()`).
  - State: `round.heldForEnd: true`, only then.
  - Polling: the page polls the state every 5 s; the heartbeat's light cache for a held link lives 5 s.
  - Without this, round 2 (waiting) swallowed round 1's end ("You are not entered in this round").
- Simple-timer rounds (`camera_mode` none): the control room and the review get `camera=false` and show no camera
  chips, photo boxes or frame panes; the control room's and the personal links' intros say nothing of a camera
  (`*.intro_simple`; the links page while no round of the event films).
- **A phone follows the stopwatch of every online round of its event** (`forOnlineParticipantOfEvent()`, one stream, the
  shown round's topic first): another round's clock push makes it fetch its state (`round_state.js` `pushAction()`,
  `state_catch_up.js`), another round's settings/puzzle push nothing - join-link.md "As built: every round of the event…".
- **End now / any clock change reaches phones by the push** on `/round-stopwatch/{roundId}`; a running round's page
  beats every 15 s, without a live stream every 5 s (`heartbeatEveryMs()`). **The review marks
  earlier runs** (`OnlineEarlierRuns` → `earlierRun` on events/media, shown apart) - join-link.md "As built: End now on
  every phone at once…". "Back to …" on online timing pages only with `?return`.
- **Everybody starts at the same instant** (`docs/features/online-competitions/start-precision.md`; measured there):
  - While a start may come (`waitsForStart()`) the page beats every 3 s **whatever the stream looks like**, and the answer
    carries the round's `clock`. After a clock's commit `OnlineAccessLight::roundClockChanged()` empties the caches.
  - Any new way to start an online round schedules it ≥ `ScheduledRoundStart::MINIMUM_LEAD_SECONDS` (8 s) ahead, through
    `ScheduleRoundStart` with its `ScheduledStartKind`. No immediate Start on the website (API v1's stays, documented).
    Beat interval, beat timeout and lead belong together (`ScheduledRoundStartTest`).
  - `clicked_at` = the press on the page's server clock, believed within 5 s (`ClickMoment`).
  - Control room: "N of M phones reporting back have the start"; review flags `start_late`, `clock_ahead` (never auto-confirmed),
    `clock_unsure`.
- **Pairs and teams** (§3.3): a team competes on one phone - the **captain row** (`competition_team.online_captain_round_id`,
  `ClaimOnlineTeamCaptain` on a member's first events/media POST, per round) holds the team's entry; a new captain only
  when there is none or the old one recorded nothing. The phone holder consents for the table (D8) - asked once per
  pair/team round, a solo consent does not count there (`compete_flow.js` `photosAgreed()`). State JSON `team`
  (`everyoneHasLink` false for a join-link team: its welcome text says this link is the team's only one).
- **Two devices of one entry** (venue.md §4, "As built"): one films, the other has the clock and Done, or one does
  both; a pair's partner phone is a device like any other. Mode per device in localStorage (`both` alone / `camera` /
  `controls`; `#paired` from `/pair` = controls), sent with every `device.ready` (`roles`). **The server decides who is
  paired** (`online_pairing_code` keeps both devices → `OnlineDevicePairs`, state `entry.pairs`), never the page's
  `paired`; a device not paired by code = a takeover as ever, its saved mode falls back to `both`. Rows
  `online_entry_device` only for paired devices (one camera, one sound; `activeDeviceId` stays the camera device - a
  controls-only ready never takes it). **Finish rule** `OnlineFinishRule` + twin `compete_flow.js finishOf()`, pinned by
  `tests/fixtures/online-finish-cases.json` (a tap after its finish was taken back = a finish of its own) - used by the assessment, automatic confirmation (waits for the group's last
  undo window), `OnlineAccess` open ends and the state (`entry.finish/runTaps/devices`; `taps` unchanged). Review flags:
  paired devices are one unit for `takeover`, a paired device's hidden/offline is left out while another paired one films,
  `several_taps` counts finishes, new `earlier_tap_elsewhere` + `no_camera` (holds the automatic result; a Done button
  cannot be ready before another device films - `cameraMissing()`). The camera moving between paired devices = a calm
  note (`OnlineReviewNote`), never a flag. Private signal topic `/online-entry/{entryId}` only while paired (the
  characterisation test pins one device's topics) + a 15 s poll. A paired camera device keeps 60 s of frames (16 MB cap)
  and takes the other device's Done photo/burst from them; button/burst of a Done accepted 10 min after confirmation.
  Pairing code (`online_pairing_code`, hash only, 6 chars, 10 min, once, locked row, `/pair`, limits `online_pair_ip`
  20/10 min + `online_pair_site`, failed codes only, redacted by `OnlineTokenRedactor`). Controls device asks video as `screen`
  (`planVideo` input `secondScreen`). Control room still shows the last tap not undone by its own id (TODO).
  **Finished is on every device always** (`deviceLook()`: smaller on the filming one while the other answers; a round
  without a camera never speaks of filming). Other device silent (state `entry.devices[].lastSeenMs`, redis): 20 s =
  full-size Finished, 45 s = said, with "Film with this device". `deviceLook()` is the only place that decides it (`partner`,
  `silentSinceMs`, `gone` = the one warning that fits); warning, panel line and Finished's size read it, never their own rule. "Use only this device" = event `device.unpaired` (codes
  deleted); a `device.ready` with `paired` from a device no code pairs never takes the entry, whatever its roles (only a ready
  with `takeover` - the person's choice). Consent to the photos mid-round = a panel under Finished, never the welcome over it.
- **Automatic confirmation in a camera round needs pictures around the finish** (`OnlineFinishPictures`, one device too):
  a verified photo/burst of its tap or a periodic one ≤ 90 s before it; else flag `no_finish_pictures` + `waitsForPictures`,
  re-asked when a picture is verified (`OnlineFinishPictureArrived`) and at the round's end. A test that expects an
  automatic result in a camera round must seed `evidence(…, verified: true)`.
- **Join link** (§3.4, `competition.online_join_token`, organiser card on the Online timing page, `EnableOnlineJoin` /
  `DisableOnlineJoin` (deletes the token) / `RegenerateOnlineJoinLink` / `ChangeOnlineRoundJoining`): `/join/{token}` →
  `online_join_page` (no-store, noindex, `Referrer-Policy: same-origin`, works for a draft - the token is the right; a
  dead link = a neutral 404). `JoinOnlineRound` (event lock, every check before the first write): a guest
  (`ParticipantSource::JoinLink`, Turnstile + rate limits per IP / event / address) or a signed-in player
  (`SelfJoined` + `connected_via=join_link`); pairs/teams: the joiner is captain and the only one with a personal link,
  partners typed by name get a claim link, partners picked from co-puzzlers get a request (`competition_join_invite`,
  bell + push + e-mail; `AnswerCompetitionJoinInvite` refuses when the invitee is already in that round or on a team
  there, and its release only unlinks a row holding entries or a link - never soft-deletes it; every release, the claim
  flows' too, only unlinks a row whose phone joined an online round, an `online_entry`). Optional e-mail (D7,
  organiser-private) mails the personal link. Joining closes at the start (`join_closes = at_start`, option `round_end`).
  Cookie `msp_join` = a **guest's** personal-link token only (scoped to the join paths, HttpOnly, Secure, Lax, ~60 days;
  ignored + cleared when it points at a player's row). Join pages are in the Draft / Blocklist / PrivateProfile /
  HtmlEscaping canaries.
- **Online venue - address and check-in** (venue.md §3 "As built: A", 2026-12-17): `online_venue` (one per organisation,
  `slug` 3-20 `[a-z0-9-]`, `passcode` compared without case/spaces, `is_open`; set up closed by `SetUpOnlineVenue`, page
  `online_venue_settings` = ORGANIZATION_EDIT, linked from the edit organisation page). `/play/{slug}` → 302 to
  `online_venue_page` (`/en/play/{slug}`, cs `/hrat/{slug}`). Events = the organisation's **public** online events with
  an online round, from 3 h before the first online round to 6 h after the last one ends (`GetVenueEvents`; finished ones
  last, never preselected).
  `CheckInToVenue` (event lock, every check first): a wrong passcode and a closed venue = one refusal (`door`) and one
  422 page; a signed-in player linked to a going row is in at once only when the link is **proven**
  (`CompetitionParticipant::isProvenToBeThePlayers()` - a name merely picked with "This is me" (`claim`) never hands out a link); a guest's name (ParticipantNameKey, first/last
  swapped - `VenueNameMatcher`) is in at once **only** as the one free exact match (not linked, not used = no check-in,
  confirmed link, online entry, taken-back/declined check-in; no similar name beside it); anything else that matches,
  "I'm playing instead of …", or nobody while the join link takes nobody = `online_check_in_request` `pending`. No match
  + join link on + a solo round open = `JoinOnlineRoundHandler` called in the same transaction. Hosts = ONLINE_ROUNDS_MANAGE:
  `online_venue_attendance` (waiting / arrived / not on the list / missing, live by the data-free Mercure topic
  `/online-venue/attendance/{competitionId}` + 20 s poll), `AnswerVenueCheckInRequest` (a guest never onto an account's
  row; a substitute takes over the rounds the host ticked, as far as they may still go under the lock - `VenueSubstitution`,
  the one rule for the view and the handler - onto a new row or their own proven one; the original's link changes only with
  no round left; or `asNewPerson`), `TakeBackVenueCheckIn` (new link, `checkedInAt` empty, the name needs a host next time,
  an account link made by the yes or since the check-in is undone, an older one loses its confirmation, a linked player's
  next tap is a request). A yes opens the link from the wait cookie until the first round's clock starts (at least 60 min),
  while the row is unchanged and, for a player's request, only with that player signed in; a guest who signs in while
  waiting gets the one-tap form. Limits = `OnlineVenueAttempts` (wrong passcodes strict per address, right ones wide, the
  venue's count refuses nobody). Everything typed is withheld from Sentry (`OnlineVenueSentryScrubber`); "Start over" = `WithdrawVenueCheckIn`. Cookies `msp_venue` (a guest's
  link; venue paths and `/play/{slug}` only) and `msp_venue_wait` (the waiting secret, never in a URL) - both redacted on
  `online_venue*` routes. `/play/{slug}/results` = latest public online round with official results. Venue pages are in
  the Draft and HtmlEscaping canaries. **The same form twice** (a double tap): the form carries a random `form_key` (the
  record's future `wait_token`, only in the page, redacted from logs); under the lock the same key, event and typed name
  within `VenueCheckInRepeat::FRESH_MINUTES` (5) give the same outcome (the link and cookie again while the row is still
  what it gave, or the same request); the passcode is checked first, a guest's repeat waits for the first request
  (`lockOfForm()`) and only skips Turnstile (single use) when it finds that record. **Collisions:** a new person of a name
  the event has (exact or swapped) needs a told-apart `shownName` (`VenueAnswerRefusal::NameTaken`). Host answers go by
  fetch (JSON `{level, message, card}`, `AnswersTheHost`), the list is swapped only when its text changed (typed names, open
  questions, focus, ticks and the place on the screen stay). **Nothing moves under a host's finger:** an answered row stays
  in its place as "X is in" + Undo (`_answered.html.twig`), every swap waits for 3 s without a touch (`HeldList`), a button
  that appeared or moved < 700 ms ago takes no tap (`FreshControls`), answers to different people run side by side.
  `OnlineAccess`: own live round, own next (`nextOfTheirs()`), own last (`mostRecentOfTheirs()`), only then the rounds of
  others. Who gave every round away (`GetVenueReplacement`) is a host's decision at the next check-in.
- **The puzzle at GO** (§3.5): `round.puzzle` / `round.puzzleReveal` in the state via `OnlineRoundPuzzle` over
  `RoundPuzzlesVisibleNow` - nothing of a held-back puzzle reaches a phone; the state hash folds in what is held back
  and a fingerprint of the shown puzzle (so a swap refetches), `online.puzzle` push on the stopwatch topic.
- **Starting the round** = the round stopwatch page `manage_round_stopwatch`; organisers reach it by **"Start timer"**
  (`online_rounds.start_timer`) on the event page's round row (`_organiser_round_links.html.twig`, `online` events,
  `online_round_tools()`), on the Online timing page per round, and on the compete page's waiting screen for a viewer
  with `COMPETITION_EDIT` (join-link.md "As built: Start timer where organisers look").
- **Wizard** (§3.6): the Extras step's "Online timing" row for an online event (off by default; Simple timer / Camera;
  join link on) inside `SaveEventWizardExtras`; "Get ready" rows `JoinLinkItem` + `OnlineTestRunTip` (the only test
  run - `StopwatchTestRunTip` yields) + `StartTimerTip`; no judges tip, name tags or stopwatch display for an online event.
- Control room `online_control_room`, accuracy report `online_accuracy`. **Live video moves to Cloudflare RealtimeKit, the venue's
  files to Cloudflare R2** (Jan, 2026-12-17 - replaces "open source + self-hosted only" for these two; plan:
  `docs/features/online-competitions/venue.md`, read it before any work on the venue). `LIVE_VIDEO_PROVIDER`
  (`LiveVideoSettings`) picks who carries it: `livekit` (default, our own LiveKit: `src/Services/LiveKit/`, empty
  `LIVEKIT_*` = video off, dev server in compose profile `video`) or `realtimekit` (`src/Services/LiveVideo/`, empty
  `REALTIMEKIT_*` = off; venue.md §2 "As built"). Every key goes through `LiveVideoKeys` (a `LiveVideoBan` refuses it,
  `video_banned` 403) and its answer names its `provider`; pages import `assets/online/live_session.js` only, never an
  adapter (`livekit_session.js` / `realtimekit_session.js`, each SDK its own lazy chunk). RealtimeKit: hall per event
  day + studio per round (`LiveVideoScope`, `live_video_room`), one participant per person and room
  (`live_video_member`), keys always
  expire, who may be heard = `voices` (`LiveVideoVoices`), nobody queues behind a slow API (`LiveVideoLocks`, `RealtimeKitPause` → 503, pages
  retry), our own camera reaches an SDK as a clone only and its copies go before the lens does (`track_copies.js`), roles from `LiveVideoRoles` by
  `myspeedpuzzling:live-video:roles`, no webhooks (studio key = on air, "Thank you" deletes the participant). **RealtimeKit never
  gets a name, code, e-mail or id of ours** - everybody is `Guest` with a random number
  (`RealtimeKitRequestsCarryNothingOfOursTest`); who is who, for every page and both providers, is `OnlinePeople`
  (`…/people`, decided per viewer: private masked, blocked missing, a participant only whom they may meet; host pages keep
  unnamed cameras (`showUnnamed`); `assets/online/people.js`, venue.md §2.7) - never show a
  name from a video room, extend that answer instead; a private player has the organiser's name there (Jan, 2026-12-17).
  The SDK also gets a `navigator` without device names (`assets/build/realtimekit-navigator-loader.js`); a new SDK version
  fails `OnlineRealtimeKitSdkScriptTest` until it is read again. Daily `myspeedpuzzling:prune-live-video-people` deletes the people at
  RealtimeKit 7 days after the event, deleted events by `DeleteLiveVideoPeopleOfDeletedEvent` (§2.8). The switch
  "Participants see each other" only decides what our pages show (`live_video.*` texts). `StudioInvite`; after
  `UNREACHABLE_AFTER` failed joins in a row every video page says "Can't reach the video server" + Try again and keeps
  trying - `assets/online/video_reach.js`), on-device MediaPipe hands-up detection (Phase 2), OpenCV completeness advisory (Phase 3:
  CV worker `tools/online-cv/`, compose profile `cv`, `ONLINE_CV_URL` empty = off, `CheckOnlineFinishPhoto` →
  `online_media_check`, `myspeedpuzzling:online-cv:check-round <roundId> [--force]`; nothing decides by it).
- Online page styles are their own Encore entries (`compete`, `online_rounds`, `online_join`, `online_watch`) through
  `{% block page_stylesheets %}` - never `app.scss`; a new entry needs `docker compose restart js-watch`. Every plural
  text under `compete` / `online_rounds` / `online_join` renders for every count in every locale
  (`OnlinePluralMessagesTest`). A display utility (`d-block`…) on an element with `hidden` beats it -
  `HiddenAttributeDisplayUtilityTest`.
- **Time-lapse + the venue's own bucket** (venue.md §5 / §6 "As built", part G PR 1, 2026-12-18; **behind
  `ONLINE_TIMELAPSE`, off** - `OnlineTimelapseSettings`, the one reader, on only with the own bucket configured in
  full: off = no panel/texts, state `participant.timelapseOffered`/`timelapse` false, the phone drops its chunks
  (`dropTimelapse()`), switch API 404, chunks refused; the own bucket set only in part = critical log once, evidence to
  `primary`; rows of an unconfigured store are kept and logged as errors - its config stays while rows exist): "Make my time-lapse"
  = `competition_participant.online_timelapse_consent_at` (off by default, `wantsOnlineTimelapse()` = on and the media
  consent not withdrawn; `ChangeOnlineTimelapseConsent` over `POST /api/compete/{token}/timelapse`, state
  `participant.timelapse`, off again = its chunks deleted - `DeleteOnlineMediaOfParticipant(timelapseOnly)`), switch =
  panel `timelapse_panel.js` (Get ready + lobby, camera rounds). `timelapse.js` takes 1280×720 every 3 s on the filming
  device while `running`, 20 = one chunk (`timelapse_chunk`, concatenated JPEGs `.mjpeg` + manifest, its run =
  `run_started_at_ms`; a Reset drops the frames). Server: camera round, the run on the clock, until 30 min after the
  end, also after confirmation; own limits in `OnlineEntryQuota`; out of the review; pruned after 7 days; account
  deletion takes the chunks of kept entries. Outbox: chunks are their own lane behind all evidence (evidence aborts a
  chunk upload; a chunk's trouble never pauses evidence nor feeds the breaker; given up first for room, never thinning
  evidence; not in `pendingCount()`). Storage: `OnlineMediaStore::Dedicated` = `ONLINE_MEDIA_PRIMARY_*` (R2), where new
  uploads go while configured (`OnlineMediaStores::uploadStore()`); `primary` stays the site's `S3_*` bucket, so rows
  never move. **Videos** (PR 2, venue.md §5 "As built: G, pull request 2"): `RenderOnlineTimelapse` on its own
  transport **`timelapse`** (never `async`; consumer on lily, ffmpeg in the image), one `online_timelapse_video` per
  entry + run (claim under a row lock, made once, a failure recorded and tried once more - `MAX_ATTEMPTS`, `too_large`
  never; a claim older than 60 min retaken, a stuck one by the daily prune or failed `stuck`). **Every claim has its own
  `claim_token`** (work directory, object key; only the current token records - a stale attempt's upload is deleted).
  **A chunk is hostile until read**: manifest slices follow one another inside the signed size (refused on report,
  skipped in the composer), pictures ≤ 1920 px / 2.1 Mpx and the run's most common size, `frames.mjpeg` ≤ 600 MB,
  ffmpeg `-max_alloc` 256 MB, dead attempts' work directories swept by age; event logo ≤ 2 MB / 4096 px (venue.md §5 "Limits of a hostile chunk"). MP4 = media kind `timelapse_video` in the own bucket, 30 days. Triggers: Done/time-up + 3 min,
  the last short chunk after the undo window, round end + 3 min; a chunk after its video is ignored. The handler is
  `HandledOutsideTransaction`, clears the EntityManager after the claim, and the record re-reads under a lock (a
  withdrawal mid-render deletes the MP4). Ready = panel `timelapse_video_panel.js` + bell/push (`OnlineTimelapseReady`,
  proven links only). Watching only through `OnlineTimelapseViewer` / `GetOnlineTimelapseVideos` (15-min presigned links,
  `no-store`; others: shared by the owner - off by default -, results published, public event, not private, no block
  either way; download = owner only); results page partial `round_results/_timelapse_videos.html.twig`. In the Blocklist,
  PrivateProfile and Draft canaries (`OnlineTimelapseScene`).
- **Panels on the compete page** (venue-parts.md §0 "As built: the seam"): a new screen part (stage, board, result
  window, lounge, messages, winner, advance) is `assets/online/<name>_panel.js` calling `panels.js` `register()` + its
  mount element in `templates/compete/_panels.html.twig` (its texts: `compete/panels/_<name>_texts.html.twig` on that
  element, `CompeteTextsTest`) - never an edit of `compete_controller.js` or `_texts.html.twig`; every panel call is
  caught (`OnlinePanelsScriptTest`); heavy parts load by `import()` in `mount()`. A panel that reads goes through
  `paced_reader.js` (spread, ≥ 3 s apart, 20 s without a stream, a failed read again 3/6/12… ≤ 20 s) and reads again in
  `resumed()` (page shown / online again).
- **Live results and publishing by itself** (venue-parts.md §2 "As built: live results and publishing"): `GET
  /api/compete/{token}/board` = `OnlineBoard` (ids only, never a name or puzzle; one answer per round, Redis 2 s with a
  generation; states official / just_now / waiting / unfinished; `OnlineWaitsForHost` is the one waits-for-host rule).
  Names = `people`, which also lists the link's round with `video: null, boardOnly: true` - never meet anybody by that.
  Every write that moves the board sends `online.board` after the commit (`OnlineBoardSignal`: events controller,
  `OfficialResultsLiveUpdates`, the sheet). Panel `board_panel.js` (switch on the board, `localStorage`, default on).
  `online_round.publishes_itself` (on for a venue's new rounds, a settings switch, automatic results only) →
  `PublishOnlineRoundWhenDone` from 5 min after the end: publishes once nothing waits for a host, at 30 min regardless; never after an unpublish or in review mode.
- **Messages** (venue-parts.md §2 "As built: messages"): `online_message` (`to_hosts` / `to_all`, ≤ 300 characters, the
  tap's `claimed_ms` + the server's `received_at`; never a result). Phone: panel `messages_panel.js` → `POST/GET
  /api/compete/{token}/messages` (refusals answer 200; reads personal, paced like the board, cursor = `seq` taken under
  the round's lock; the sheet a `<dialog>` Back closes, brought into view on opening; the notice = newest + "+N more",
  bounded; OK answers all up to the newest shown, kept per device; only news
  since the device's first read alerts; sound only where `devicePlan().sound`; not on the connection line). Hosts: the control-room partial `_messages.html.twig` (topic
  `/online-round/messages/{round}` + 20 s poll), "Use this time" = review `?moment=` or desk `?time=`, nothing saved.
- **Lounge F1: voices, chat, moderation** (venue-parts.md §4 "As built: F1" - read it first): one lounge per event day
  (`LoungeDays`, hall scope, `LoungeLock`); who gets in = `LoungeAccess` only (closed / taken_out / still_solving).
  **The server decides voices** (`AskToSpeak`, ≤ 12 then hands; `LiveVideoVoices::of()` → `…/venue` `heard` →
  `setVoices()` on both adapters; own Microphone and Let speak = one rule `LiveVideoKeys::hallIdentityOf()`). Chat =
  `online_message` channel `lounge` (≤ 500, paced), blocked writers left out by `GetLoungeMessages::forViewer()`, names
  only from `people`; Reports → `content_report`; Block = `compete_lounge_block`. Panel `lounge_panel.js` (textContent,
  non-modal `<dialog>`, refused = no Send box), `lounge_talk_panel.js` ("Hear the talk" while solving, key `hearTalk`).
  Hosts: `online_moderation` (+ `/list`, `/act`; forms post `act`, never `action`; buttons matched across a redraw by
  `formControlKeyOf()`), take out / ban by person (`TakePersonOutOfVenue`).
- **The round's screens** (venue-parts.md §2 "As built: screens"): switches in `round_settings.js` only (`localStorage`
  `msp:compete:<name>`, Live results = the board's key; Hear the talk wired by F1 (`hearTheTalk()`); Beeps gate the
  countdown via `startBeepsHere()`), panels `settings` (Get ready + lobby, never on a camera-only device - context
  `device()` = `deviceLook()`), `lobby` (ready count from the board answer, 20 s; +1 for this phone only right after its "I'm ready" tap on this page), `practice` (browser only:
  `practiceStep/Board/Undone()`, closes by `practiceEndsNow()`), `result` (the window after Done: status only from
  context `result()` = `paintFinish()`; lends the `board` + `timelapse_video` elements, never copies; `<dialog>` + iOS
  `leave-guard` while open). Screens and panels stand in `.compete-main`. Harness `online-round-screens-harness.mjs`.
- **Unofficial results** (venue-parts.md §5 "As built", 2026-12-18): who missed the live round sends a time afterwards.
  `round_unofficial_result` (own table - no reader of official results sees it), window = `UnofficialResultWindow` (the
  round's end + `online_round.unofficial_days`, default 0 = off, 14 for a round of an organisation with a venue, a settings
  row). `SendUnofficialResult` (outside a transaction: the photo is checked + stored first, then `RecordUnofficialResult`
  under the participants lock; venue page `online_venue_send_time` `/play/{slug}/send-your-time`: passcode, names, time or
  pieces, optional photo `private/unofficial-results/…` (`isAcceptable()`: site types/size, ≤ 210 Mpx by header), note; one
  per person - equal name keys / same account / same browser key `msp_unofficial` (hash stored), refused rows hold none;
  nobody with a result or a Finished tap; changed until accepted),
  `AddUnofficialResult` (host, accepted at once, typed names never link an account), `AnswerUnofficialResult` (Accept /
  Refuse / Correct, notifies a signed-in sender; Accept re-checks names + official results; Refuse drops the photo),
  `RemoveUnofficialResult`. Daily `myspeedpuzzling:prune-unofficial-results`: 90 days after the window closed + photos no
  row holds. Public: `round_results/_unofficial.html.twig`,
  accepted rows of a published round, no places, `HiddenPlayers` + `PrivateProfileAccess` (masked: a host's row keeps the
  organiser's name like official results, a sent row shows "Hidden Puzzler"), zero statements without any (`has_unofficial_results` on `GetEditionRounds`). Desk section + export
  (XLSX second sheet, CSV rows at the end + "Unofficial" column, only when there are some). Account deletion: sent rows
  deleted, host rows unlinked. In the Blocklist / PrivateProfile / Draft / HtmlEscaping canaries (`UnofficialResultsScene`).
