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
  ends keeps that round until they answer the pieces, get a result, a Reset
  happens, 15 min pass, or a round of theirs goes live (always wins, `firstEntered()`). State `round.heldForEnd`,
  only then: polled every 5 s, light cache 5 s.
- **After a round the page stays with it** (README §5.4 "After a round", `OnlineAccess::roundToStayOn()`) until the person
  taps "Get ready for …" or a host "Bring everyone to this round" (`NextRoundTaps`, redis-state), 20 min before their next
  start, 6 h, or its countdown (writes the host's moment too). State `nextRound` / `earlierRounds`, only then; panels
  `next_round`, `earlier_rounds` (the link's own entries only); messages of both rounds; hosts see `staying`.
- Simple-timer rounds (`camera_mode` none): control room and review get `camera=false` and show nothing of a camera; nor
  does the links page's intro (`*.intro_simple` while no round of the event films; the control room has none).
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
  `tests/fixtures/online-finish-cases.json` (a tap after its finish was taken back = a finish of its own). **"Recorded" is the official result's word, never the online
  entry's**: confirmed without an official result = a host removed it (`OnlineReviewAssessment::isWithoutResult()`, state
  `entry.noResult`, board row `no_result` for the server only, venue.md §4) - but a finish that arrived after the removal
  waits for a host (`isFinishAfterRemoval()`; never read `reviewStatus` alone), and a value a host typed reaches the profile
  only with the publishing (`OnlineResultConfirmation::isConfirmedResult()`). The finish rule is used by the assessment, automatic confirmation (waits for the group's last
  undo window), `OnlineAccess` open ends and the state (`entry.finish/runTaps/devices`; `taps` unchanged). Review flags:
  paired devices are one unit for `takeover`, a paired device's hidden/offline is left out while another paired one films,
  `several_taps` counts finishes, new `earlier_tap_elsewhere` + `no_camera` (holds the automatic result; a Done button
  cannot be ready before another device films - `cameraMissing()`). The camera moving between paired devices = a calm
  note (`OnlineReviewNote`), never a flag. Private signal topic `/online-entry/{key}` while paired or in a team (key
  = team id; a partner's phone follows: `followsTeam()`) + a 15 s poll. A paired camera device keeps 60 s of frames (16 MB cap)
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
- **Online venue - address and check-in** (venue.md §3 "As built: A" - **read it, the full summary is there**):
  `online_venue` (one per organisation, `/play/{slug}` → `online_venue_page`, passcode, `is_open`), `CheckInToVenue` (event
  lock; wrong passcode = closed venue = one 422 `door`; in at once only by a **proven** link or the one free exact name -
  `VenueNameMatcher`; else `online_check_in_request` pending), hosts' `online_venue_attendance` +
  `AnswerVenueCheckInRequest` (`VenueSubstitution`) / `TakeBackVenueCheckIn`; cookies `msp_venue` / `msp_venue_wait`
  (redacted); a double tap = same `form_key` → same outcome; nothing moves under a host's finger (`HeldList`,
  `FreshControls`). In the Draft and HtmlEscaping canaries.
- **The puzzle at GO** (§3.5): `round.puzzle` / `round.puzzleReveal` in the state via `OnlineRoundPuzzle` over
  `RoundPuzzlesVisibleNow` - nothing of a held-back puzzle reaches a phone; the state hash folds in what is held back
  and a fingerprint of the shown puzzle (so a swap refetches), `online.puzzle` push on the stopwatch topic.
- **Starting the round** = `manage_round_stopwatch`, reached by **"Start timer"** (`online_round_tools()`: the event page,
  Online timing, the compete page's waiting screen - join-link.md "As built: Start timer where…").
- **Wizard** (§3.6): the Extras step's "Online timing" row (off by default; Simple timer / Camera;
  join link on) inside `SaveEventWizardExtras`; "Get ready" rows `JoinLinkItem`, `OnlineTestRunTip`, `StartTimerTip`.
- **Set-up with a venue** (venue.md §3): wizard = season page = `OnlineRoundSettingsFormData::proposed()` (camera, live video); `VenueAddressItem`
  (passcode only with `ORGANIZATION_EDIT`); waiting count `GetVenueCheckInsWaiting`, live by `online_venue_waiting`, no poll.
- **A season** (venue-parts.md §10): `series_online_timing`, `OnlineRoundSetUp`, `OnlineRound::copyTo()`.
- Control room `online_control_room`, accuracy report `online_accuracy`. **Live video is Cloudflare RealtimeKit, the venue's
  files go to Cloudflare R2** (plan: `docs/features/online-competitions/venue.md`, read it before any work on the venue;
  servers: `live-video-operations.md`). One provider: `src/Services/LiveVideo/`, on when all three
  `REALTIMEKIT_*` are set (`LiveVideoSettings`), else the site works without video. Every key goes through `LiveVideoKeys` (a `LiveVideoBan` refuses it,
  `video_banned` 403) and its answer names its `provider`; pages import `assets/online/live_session.js` only, never an
  adapter (`realtimekit_session.js`, the SDK its own lazy chunk; another carrier = a case of `LiveVideoProvider` + an adapter). Hall per event
  day + studio per round (`LiveVideoScope`, `live_video_room`), one participant per person and room
  (`live_video_member`), keys always
  expire, who may be heard = `voices` (`LiveVideoVoices`), nobody queues behind a slow API (`LiveVideoLocks`, `RealtimeKitPause` → 503, pages
  retry), our own camera reaches an SDK as a clone only and its copies go before the lens does (`track_copies.js`), roles from `LiveVideoRoles` by
  `myspeedpuzzling:live-video:roles`, no webhooks (studio key = on air, "Thank you" deletes the participant; a guest with no page for 62 s - never by our own silence, `OnlineEventSigns`: judge any silence by it - is ended by whoever
  looks next - `LostStudioGuests`, venue.md §2.6). **RealtimeKit never
  gets a name, code, e-mail or id of ours** - everybody is `Guest` with a random number
  (`RealtimeKitRequestsCarryNothingOfOursTest`); who is who, for every page, is `OnlinePeople`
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
  /api/compete/{token}/board` = `OnlineBoard` (ids only, never a name or puzzle; one answer per round, Redis 2 s - every
  answer shared by an event's pages goes through `SharedAnswers`, read its rule first; states official / just_now / waiting / unfinished; `OnlineWaitsForHost` is the one waits-for-host rule).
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
- **Lounge F1: voices, chat, moderation** (venue-parts.md §4 "As built: F1" - read it first): one per event day
  (`LoungeDays`, hall scope, `LoungeLock`); who gets in = `LoungeAccess` only (closed / taken_out / still_solving).
  **The server decides voices** (`AskToSpeak`, ≤ 12 then hands; `…/venue` `heard`: `LoungeAccess::countingAmong()`, off for good at a round's GO →
  `setVoices()`; own Microphone and Let speak = one rule `LiveVideoKeys::hallIdentityOf()`). Chat =
  `online_message` channel `lounge` (≤ 500, paced), blocked writers left out by `GetLoungeMessages::forViewer()`, names
  only from `people`; Reports → `content_report`; Block = `compete_lounge_block`. Panel `lounge_panel.js` (textContent,
  non-modal `<dialog>`), `lounge_talk_panel.js` ("Hear the talk" while solving, key `hearTalk`).
  Hosts: `online_moderation` (+ `/list`, `/act`; forms post `act`, never `action`; redraw: `formControlKeyOf()`), take out / ban. Hosts hear it by `heard` ≤ 15 s old: `lounge_sound.js`.
- **Lounge F2: cameras** (venue-parts.md §4 "As built: F2"): the server decides as for voices (`ShowLoungeCamera`, venue `cameras` / `seen`), shown only while its person may be in the lounge NOW (read rule, `stillSolvingAmong()`, scheduled ≤ 60 s counts);
  the answer drives tiles (`video` refs), the strip only `people.strip`; camera device only, as the connection its heartbeat reports (unknown = not shown), Off kept on the server; page-enforced, not by RealtimeKit.
- **The round's screens** (venue-parts.md §2 "As built: screens"): switches in `round_settings.js` only (`localStorage`
  `msp:compete:<name>`, Live results = the board's key; Hear the talk wired by F1 (`hearTheTalk()`); Beeps gate the
  countdown via `startBeepsHere()`), panels `settings` (Get ready + lobby, never on a camera-only device - context
  `device()` = `deviceLook()`), `lobby` (ready count from the board answer, 20 s; +1 for this phone only right after its "I'm ready" tap on this page), `practice` (browser only:
  `practiceStep/Board/Undone()`, closes by `practiceEndsNow()`), `result` (the window after Done: status only from
  context `result()` = `paintFinish()`; lends the `board` + `timelapse_video` elements, never copies; `<dialog>` + iOS
  `leave-guard` while open). Screens and panels stand in `.compete-main`. Harness `online-round-screens-harness.mjs`.
- **The result to the profile + player cards**: read venue-parts.md §1 "As built: B" first (`AddOnlineResultToProfileHandler`
  decides alone; never answered = on; follows only while `OnlineProfileFingerprint` matches; card = `OnlinePeople::cardFor()`).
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
- **Giveaways** (venue-parts.md §6 "As built: I"): `OnlineGiveawayPoolRule` = who may win, draw/choice/replace under the
  participants lock, each winner row stores its pool + pick; in the four canaries (`OnlineGiveawaysScene`).
- **Stage and studio** (venue-parts.md §3 "As built: E" - read it first): `online_stage` per event day (typed source
  refs), `stage_layout.js` pure, read `/api/compete/{token}/stage`, hosts' `online_stage` tab. Live:
  `wall` = `LoungeWall` per viewer, not in `OnlineStageView`. Host's microphone
  is the stage's or a call (`h:…call`, always heard): `host_voices.js` decides. Never style `.compete-stage` (the
  page's layout) - the card is `.compete-live-stage`; a page back under a new peer id must rejoin.
  A guest goes on air only by a tap (a reload = "Go back to the studio", `LeaveStudio` stored, told after a reload too, without live
  video as well: `LeftStudios`); a host's change of the own
  result reaches the page through the board (`boardDiffers()`), never touching the player's own Done.
- **Solved in advance** (venue-parts.md §7 "As built" - read it first): own page `compete_advance`, hosts' `online_advance_runs`,
  rows `online_advance_run` / `_event`, pictures = `online_entry_media.advance_run_id`. **Nobody but the hosts may notice it
  before the round's end**: every reader of an entry, its media or videos decides about runs (`OnlineEntryMediaReadersTest`), every
  page stays the same with and without one (`AdvanceRunSecrecyTest`). Official only through `AdvanceRunRelease`; retention counts
  from the round's end. What a host must look at is the server's list (`AdvanceRunEvidence`), never the phone's. Phone writes lock
  the run only, everything else the event first, then the run (`OnlineAdvanceRunLock`). A new live reader asks for runs only where
  `advanceEverAllowed`. Lounge: filming one = solving, in every event; solved = not solving (`LoungeAccess`). **Their camera is
  off in the venue until that round has ended, whoever looks; others see somebody whose camera is off** - a new place that lists
  cameras asks `AdvanceCamera` (RealtimeKit refuses no viewer: our answers and pages are the rule), a new way into a line-up sends
  `SignalOnlineEventPeopleChanged` (`AdvanceCameraOff`); after the end only their own tap turns it on. Nobody is taken out of a
  running solve (`AdvanceRunGoing`); another try counts from its code on.
