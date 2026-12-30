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

Live video and the venue's live parts (time-lapse, panels, live results, messages, lounge, screens, result to the
profile, unofficial results, giveaways, stage and studio, solved in advance): `.claude/rules/features/online-live.md`.

# Online competitions

Loaded when you read or edit online timing code (the round's Online timing page, personal links, the participant's
compete page, the join link, review, control room, venue check-in). The design of record is
`docs/features/online-competitions/` (README = design + §13 Jan's decisions, `implementation-plan.md`, **`STATUS.md` =
the living progress record**, `contracts/phase-*.md`, `join-link.md` = the join link + simple timer contract and its
"As built" sections). Read the doc first; update both when behaviour changes.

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
  "Start timer" leads is one line: `OnlineRoundStartPage` / `online_start_url()` = the control room; with nobody going the participants
  sheet is the solid button. A round of today with nobody in it says so (`OnlineTimingRound::$isEmpty`), as does the
  Round Stopwatch; starting stays possible. The join link is the Overview's card (`_join_link.html.twig`, `OnlineJoinLinks`).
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
- **Extra time** (`online_round.extra_minutes`, off by default, a line of the round's settings;
  `docs/features/online-competitions/extra-time.md` "As built" - read it first): `RoundClock` keeps ended = the limit,
  `extraEndsAtMs` / `finalEndsAtMs()` on top; the mark `result_in_extra_time` (field `extra_time`, never in the wire
  format) set by `OnlineExtraTime` (2-min grace for an explicit stop told in time - pieces are never a stop; its undo
  voids the pieces); every clock of an online round's run reads `extra_minutes` (`ofOnlineRound()`); four ranking groups in `OfficialResultsRanking` + JS twin; leagues
  strip the mark. A rule that waits for the round's end decides whether it is the limit or the extra time's end.
  The phone (extra-time.md "As built: PR 3"): `view.screen` stays `ended` at the limit - "still competing" also asks
  `view.inExtraTime`; the stop that stands = `pageStop()`; `extraEndsAtMs` / `runStops` only with extra time.
  Hosts' pages ("As built: PR 4"): the control room's phase `extraPhase()` beside `screen`; nobody still going gets a
  board row (every reader takes a row for done - `counts.stillGoing`); lounge clocks only via `LoungeDay::clockOf()`.
  Review pill + "Time limit" / "Extra time ended" on the timeline, the stopwatch pages' "Extra time m:ss · N still going"
  (`round_stopwatch_extra.js` over `extraPhase()`, N from `round_stopwatch_still_going`; the toolkit's displays the same
  through `render.js` / `runtime.js` - extra-time.md "As built: the displays"), kept-going tooltips
  (`placedPastTheLimit()`): "As built: the hosts' leftovers".
  The profile result of a kept-going unfinished entry keeps how long it solved (`kept_going_seconds`, from the entry on
  the server - `PublishedRoundResults::keptGoingSecondsOf()`, never posted; extra-time.md "As built: the profile keeps…").
- **Finished / Done counts a completed tap, at its touch** (`FinishTap`, compete_flow.js; round, practice and advance pages):
  pointerdown only keeps its moment, the click records the finish at it (within `FINISH_TAP_MS`), pointercancel (a scroll
  begun on the button) drops it; a click alone (keyboard) = now. Never a finish on pointerdown (a tester's scroll did, 2026-12-22).
- **A round's open end holds the page** (`OnlineAccess::roundWithOpenEnd()`). A participant still solving when a round
  ends keeps that round until they answer the pieces, get a result, a Reset
  happens, 15 min pass, or a round of theirs goes live (always wins, `firstEntered()`). State `round.heldForEnd`,
  only then: polled every 5 s, light cache 5 s.
- **After a round the page stays with it** (README §5.4 "After a round", `OnlineAccess::roundToStayOn()`) until the person
  taps "Get ready for …" or a host "Bring everyone to this round" (`NextRoundTaps`, redis-state), 20 min before their next
  start, 6 h, or its countdown (writes the host's moment too). State `nextRound` / `earlierRounds`, only then; panels
  `next_round`, `earlier_rounds` (the link's own entries only); messages of both rounds; hosts see `staying`.
- Simple-timer rounds (`camera_mode` none): control room and review get `camera=false` and show nothing of a camera; nor
  does the links page's intro (`*.intro_simple` while no round of the event films).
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
  (`planVideo` input `secondScreen`).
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
  `online_join_page` (no-store, noindex, `Referrer-Policy: same-origin`, a draft too - the token is the right; dead
  link = neutral 404; a venue's door rules it (venue.md): accounts only = sign in, list only = off)
  `JoinOnlineRound` (event lock, every check before the first write): a guest
  (`ParticipantSource::JoinLink`, Turnstile + rate limits per IP / event / address) or a signed-in player
  (`SelfJoined` + `connected_via=join_link`); pairs/teams: the joiner is captain, the only one with a personal link,
  partners typed by name get a claim link, partners picked from co-puzzlers get a request (`competition_join_invite`,
  bell + push + e-mail; `AnswerCompetitionJoinInvite` refuses an invitee already in that round or on a team there,
  its release only unlinks a row holding entries or a link, never soft-deletes; every release, the claim flows' too,
  only unlinks a row whose phone joined an online round, an `online_entry`). Optional e-mail (D7, organiser-private)
  mails the personal link. Joining closes at the start (`join_closes`: `at_start` / `round_end`).
  Cookie `msp_join` = a **guest's** personal-link token only (join paths, HttpOnly, Secure, Lax, ~60 days; ignored +
  cleared on a player's row). Join pages: Draft / Blocklist / PrivateProfile / HtmlEscaping canaries.
- **Online venue - address and check-in** (venue.md §3 "As built: A" - **read it, the full summary is there**):
  `online_venue` (one per organisation, `/play/{slug}` → `online_venue_page`, passcode, `is_open`), `CheckInToVenue` (event
  lock; wrong passcode = closed venue = one 422 `door`; in at once only by a **proven** link or the one free exact name -
  `VenueNameMatcher`; else `online_check_in_request` pending), hosts' `online_venue_attendance` +
  `AnswerVenueCheckInRequest` (`VenueSubstitution`) / `TakeBackVenueCheckIn`; cookies `msp_venue` / `msp_venue_wait`
  (redacted); a double tap = same `form_key` → same outcome; nothing moves under a host's finger (`HeldList`,
  `FreshControls`). In the Draft and HtmlEscaping canaries.
- **The puzzle at GO** (§3.5): `round.puzzle` / `round.puzzleReveal` (`OnlineRoundPuzzleWire`: state, watch read
  `online_watch_puzzle`, hosts' card `host_puzzle.js`) via `OnlineRoundPuzzle` over `RoundPuzzlesVisibleNow` - held
  back = only its pieces; the hash folds in what is held back + the shown puzzle, `online.puzzle` push.
- **Secret puzzles on the hosts' pages** (join-link.md "As built: the secret puzzles in the control room"): the control room
  and the Round Stopwatch page never hold a hidden puzzle's name, picture address or puzzle id, not in an attribute or a
  JSON answer either - only through `RoundSecretPuzzles`; "Reveal now" answers JSON, no reload. A new part or read of these
  pages goes into `ControlRoomSecretPuzzleCanaryTest`.
- **Starting the round** = the control room by **"Start timer"** (`online_round_tools()`, join-link.md "As built: Start
  timer where…"); a round in a hall = its Round Stopwatch. "Control room" of an event (Overview, More, ⋯) = `OnlineRoundToRun`: the running round first, then today's with its start set.
- **Wizard** (§3.6): the Extras step's "Online timing" row (off by default; Simple timer / Camera;
  join link on) inside `SaveEventWizardExtras`; "Get ready" row `OnlineTestRunTip`. Control room + join link = the Overview's two cards (`OnlineEventHostCards`, organizer-pages.md).
- **Set-up with a venue** (venue.md §3): wizard = season page = `OnlineRoundSettingsFormData::proposed()` (camera, live video); `VenueAddressItem`
  (passcode only with `ORGANIZATION_EDIT`); waiting count `GetVenueCheckInsWaiting`, live by `online_venue_waiting`, no poll.
- **A season** (venue-parts.md §10): `series_online_timing`, `OnlineRoundSetUp`, `OnlineRound::copyTo()`. "Duplicate" also copies the event's door and the lounge's
  switches (`LoungeDay::wasClosedBeforehand()`). A new setting of an event: copied or named on the page before duplicating, `DuplicatedEventDecisionsTest`.
- Online page styles are their own Encore entries (`compete`, `online_rounds`, `online_join`, `online_watch`) through
  `{% block page_stylesheets %}` - never `app.scss`; a new entry needs `docker compose restart js-watch`. Plurals of
  `compete` / `online_rounds` / `online_join`: every count, every locale (`OnlinePluralMessagesTest`). A display utility (`d-block`…) on an element with `hidden` beats it -
  `HiddenAttributeDisplayUtilityTest`.
