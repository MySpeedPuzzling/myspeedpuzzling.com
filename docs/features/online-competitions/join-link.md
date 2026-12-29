# Join link, simple timer, pairs & teams online, the puzzle at GO

**Status:** contract, 2026-12-09 - binding for every stream below. Plan page with the screens: the private artifact
"Online Join Link Plan". Asked for by an organiser of national virtual events (one shared link, guests or MSP accounts,
solo / pair / team of up to four, one remote clock, a tap records the time, export, the puzzle hidden until GO).

**The hard rule:** nothing that exists changes behaviour unless an organiser switches the new setting on. Additive
migration only, defaults reproduce today, characterisation tests pin today first (stream F) and stay unchanged.

## 1. Jan's decisions (2026-12-09)

| # | Decision |
|---|---|
| D1 | **No feature flag, everyone from day 1.** `ONLINE_ROUNDS_FOR_ORGANISERS`, `OnlineRoundsFeature` and the flag half of `ONLINE_ROUNDS_MANAGE` go: managing online timing = `COMPETITION_EDIT` (the voter may stay as a thin alias or go - stream F decides by the smaller diff). Scheduled start ("Start in 10 s", "Start at") for every organiser. `feature_flags.md` entry removed and listed under "Retired". |
| D2 | **Wizard:** an online event's Extras step gets an "Online timing" row (off by default; switched on: how people take part, anyone with the link can join). The "Get ready" checklist gets a join link row and a test-run tip. In-person events unchanged. |
| D3 | **Default mode for a newly enabled round = simple timer** (`camera_mode = none`). Camera mode stays one tap away, marked **beta** with one line on what it needs (a phone stand, light). Rounds enabled before this ship keep `required`. |
| D4 | **Times recorded automatically:** on by default when the camera is not used, off by default with the camera. A Finished tap becomes the official result once its 10 s undo window has passed. The organiser can correct any time. |
| D5 | **Teammates - both ways:** typed names (each guest member gets a claim link to share), and a signed-in joiner may pick partners from their co-puzzlers - the pick only **sends a request**; the member stays a plain name until the picked player accepts. Nobody is linked without saying yes (the consent rule of `GuestLinkRequest`). |
| D6 | **Joining closes when the round's stopwatch starts**; the organiser can switch it to "until the round ends". Opens again after the round only for solving it offline (venue-parts.md §7 "Also after the round"). |
| D7 | **E-mail optional** on the join form; stored in the organiser-private `CompetitionParticipant.email`; if given, the personal link is mailed. |
| D8 | **Camera mode with a pair/team:** the person holding the phone consents for everyone at the table; the text says so. The simple timer needs no photo consent. |

UI bar (Jan): modern, clean, compact, great UX on a phone first; three platforms (web, iOS app, Android app) per
CLAUDE.md. Online page styles stay in their own Encore entries (`compete`, `online_rounds`, a new one for the join page
if needed - never `app.scss`).

## 2. Data model (one generated migration, additive)

| Table | Column | Type / default | Meaning |
|---|---|---|---|
| `competition` | `online_join_token` | varchar, nullable, unique | the shareable secret (`OnlineToken` format); null = no join link |
| `competition` | `online_join_token_created_at` | timestamp, nullable | |
| `online_round` | `join_open` | bool, default false | the join page offers this round |
| `online_round` | `join_closes` | varchar enum `at_start` / `round_end`, default `at_start` | D6 |
| `online_round` | `camera_mode` | varchar enum `required` / `none`, default `required` | `none` = simple timer (D3: new enables write `none`) |
| `online_round` | `confirmation` | varchar enum `review` / `automatic`, default `review` | D4 |
| `competition_team` | `online_captain_round_id` | FK `competition_participant_round`, nullable, ON DELETE SET NULL | the member row that holds the team's `online_entry` |
| `online_entry` | `auto_confirmed_at` | timestamp, nullable | the review shows "recorded automatically" |
| `competition_join_invite` (new) | id, participant_round (member row), invited_player, invited_by_player, created_at, answered_at, answer (`accepted`/`declined`) | | D5 co-puzzler picks |

Enum values added to string columns (no DB change): `ParticipantSource::JoinLink` (`join_link`),
`ParticipantLinkMethod::JoinLink` (`join_link`, the joiner) and `::JoinInvite` (`join_invite`, an accepted pick).

## 3. Behaviour

### 3.1 Simple timer (`camera_mode = none`)
- No camera step, no frame grabber, no periodic photos, no finish burst, no media uploads, detection forced `off`,
  video/see-each-other/studio forced off and hidden in the settings form. `readiness()`: `canBeReady = clockOk`.
- The welcome screen keeps a short consent-free intro (what happens, keep the page open); no photo consent.
- Finished + the existing 10 s "I tapped by mistake" undo + time-up pieces question unchanged.
- `OnlineParticipantSettings` gains `camera` and `autoConfirm`; `settingsHash` covers them (open pages update live via
  the existing `online.settings` push). The mode is locked once the clock leaves `waiting` (like detection).

### 3.2 Automatic confirmation (`confirmation = automatic`)
- **Not when it came late** (2026-12-17): a Done or the time-up pieces that reached the server more than 15 s after their
  own moment wait for a host - [venue.md](venue.md) §4 "A late Done".
- `RecordOnlineEntryEventsHandler`, on a newly stored `finish.button` or `timeup.pieces`, dispatches
  `AutoConfirmOnlineFinish {entryId}` with a `DelayStamp` of 30 s (widened from 12 s after review: undo on bad Wi-Fi) on the async transport (verify the transport supports
  delay - doctrine/redis both do).
- Its handler (under `CompetitionParticipantsLock`) re-reads: round still `automatic`; the entry has no confirmed
  result; the round entry (participant round or team) has **no result at all** (an organiser's result always wins);
  the last tap is not undone. Then the same code path as `ConfirmOnlineResultHandler` (source `button`, the tapped
  moment; for time-up the reported pieces), sets `online_entry.auto_confirmed_at`. Idempotent.
- Safety net: when the round's clock ends (stop or time limit passed), pending taps are confirmed the same way
  (`AutoConfirmOnlineRound {roundId}` dispatched by the stop handler and by a time-limit sweep - stream A picks the
  cheapest reliable trigger).
- Participant page: "Your time is recorded" (not "being verified") once confirmed; live results of the round are the
  existing round results page.
- Review page: auto rows marked; correcting = the existing confirm of another moment / editing the result.

### 3.3 Pairs and teams online
- `OnlineTimingAvailability`: `NotSolo` removed (`InPersonEvent`, `PickFormat` stay).
- One `online_entry` per team, keyed by the captain's member row (`online_captain_round_id`: the joiner; for teams the
  organiser added, the first member who opens a link). Every member's personal link resolves to the team's entry; one
  device at a time through the existing `activeDeviceId` takeover.
- `ConfirmOnlineResultHandler` (and auto confirm) write `RoundEntryRef team:<id>` in duo/team rounds.
- State JSON gains `team {id, name, members[{name}]}|null`; the top bar shows the team's display name
  (`RoundResultEntry::displayName()` rules); control room, review, accuracy rows are per team.
- Camera consent text for a team (D8). Members' privacy: a member linked to a private/blocked player is shown like
  everywhere else (`PrivateProfileAccess`, `HiddenPlayers`) on every new surface.

### 3.4 The join link
- **Organiser:** "Join link" card on the Online timing page and the Overview (and the wizard row): switch "Anyone with the link can
  join" (creates the token on first use), copy, QR, regenerate (old link dead at once), per round `join_open` and
  `join_closes`. Joiners appear live on the participants sheet as normal rows (source `join_link`).
- **Routes:** `GET /join/{token}` (locale-free, 302 like `compete_link`) → `online_join_page`
  `/{_locale}/join/{token}` (translated paths) GET + POST. `noindex`, `no-store`, token redacted in logs/Sentry like
  `compete_*`, own rate limiters (per IP, per event), Turnstile (`TurnstileVerifier`) for guests only. Works for draft
  events (the token is the right, as with personal links); the public event page never shows the join link.
- **Form (one screen):** round chooser when several rounds are open (each labelled Solo / Pair / Team of N); signed in
  = "You" chip (no name field); guest = name; partners: name fields (pair 1, team `teamSize - 1`, the last ones
  optional down to 2 people) with a co-puzzler picker for signed-in joiners (D5, `GetCoPuzzlers`, blocked players
  never offered); optional team name; country (prefilled from the player / Accept-Language); optional e-mail (D7);
  Turnstile.
- **`JoinOnlineRound`** {competitionId, roundId, joinToken, playerId|null, members[{name, country, pickedPlayerId|null}],
  teamName|null, email|null, knownParticipantToken|null} - handler under `CompetitionParticipantsLock`, every check
  before the first change (rolled-back-handler rule):
  1. token matches, event online, round has `join_open`, clock `waiting`/`scheduled` (or not ended with `round_end`);
  2. member count fits the category (pair = 2 incl. the joiner, team = 2..teamSize or 2..20 when unset); names
     non-empty, ≤ 255, trimmed; no picked player twice; a picked player not blocked either way;
  3. capacity / waitlist of a registration-managed event (existing `JoinCompetitionHandler` rules);
  4. signed in: `CompetitionSelfJoin::takeOwnRow()` (+ `ParticipantLinkMethod::JoinLink`); guest: the participant
     behind `knownParticipantToken` (same browser, same event) or a new `CompetitionParticipant` (source `join_link`);
     the joiner already entered in this round → refuse `already_joined` (the page shows their link instead);
  5. `CompetitionParticipantRound` rows, a `CompetitionTeam` (name, captain = the joiner's row) for duo/team,
     `onlineToken` for the joiner (`OnlinePersonalLinks`), `claimToken` for every guest member, a
     `competition_join_invite` + notification per picked player;
  6. e-mail stored and the link mailed after commit.
- **After joining:** "You're in" - the personal link (button + QR), saved in the browser (cookie scoped to the join
  path, holds the participant token for step 4), mailed if an e-mail was given; for each guest member a claim link
  with Copy/Share; for each pick "Request sent to X".
- **Accepting a pick:** notification → page → Accept links the picked player to that member row
  (`ParticipantLinkMethod::JoinInvite`, the player's other rows at this event released by `CompetitionSelfJoin`'s
  rules) / Decline leaves the name. Declined and unanswered invites change nothing.
- **Results to profiles:** unchanged - after publishing, linked members get the existing notification with
  "Add to my profile" pre-filled as a pair/team time.
- **The venue's door rules the link** (Jan, 2026-12-21; only events of an organisation with an online venue): accounts
  only = a guest is asked to sign in (`account_required`), only my list = nobody joins by it (`list_only`), Balanced and
  Most convenient = as above. `JoinOnlineRoundHandler` decides under the lock; venue.md §3 "As built: the door".

### 3.5 The puzzle at GO
- `OnlineRoundState` adds `puzzle {name, brand, pieces, imageUrl}|null`, filled **only** when `RoundPuzzlesVisibleNow`
  shows the round's single puzzle to the public; the piece-count rule of today stays. `stateHash()` includes whether
  the puzzle is shown, so phones refetch at the reveal (they already refetch right after the start; the stopwatch
  topic's `puzzlesRevealed` push triggers it too).
- Waiting screen: a hatched placeholder "Revealed at GO" when hidden, the picture when public. Running: name + picture
  above the clock, compact.
- `SecretPuzzleRoutesTest` / reveal tests cover the state endpoint: no name, image URL or code before the reveal.
- Since 2026-12-21 a hidden single puzzle gives its piece count, nothing else ("As built: the piece count of a hidden
  puzzle" below).

### 3.6 Wizard and checklist (D2)
- Extras row "Online timing" only for an online event with rounds: off by default; on → "How people take part"
  (Simple timer / Camera on the puzzle - beta), "Anyone with the link can join" (on by default once timing is on),
  written through `SaveEventWizardExtras` in its one transaction via `EnableOnlineRound` + the new settings / join
  messages. Already enabled → "added - Manage". In an organisation with an online venue the
  camera, automatic results and live video are proposed once the switch is on, and "Results" (automatic or by a host), "Live
  video" and "Participants see each other" are asked too (venue-parts.md "As built: season").
- Get ready: "Do a test run" tip. The "Join link - share it" row moved to the host's cards on the Overview (2026-12-29,
  organizer-pages.md "The host's two cards").

## 4. Streams (orchestrated, one worktree + agent each, `bin/worktree` gates, a read-only review per stream)

| Stream | Contents | Depends on |
|---|---|---|
| F | flag removal (D1); entity fields + enums + the generated migration; characterisation tests of today (state JSON per mode, solo confirm, stopwatch, link generation, availability) | - |
| A | simple timer + automatic confirmation (solo) | F |
| B | pairs & teams online (organiser-added teams) | F |
| D | puzzle at GO | F |
| C | join link + co-puzzler invites + e-mail | F, B |
| W | wizard Extras row + Get ready rows | A, C |
| T | texts in 6 locales (one translator agent per locale), plural tests | A-W |
| V | browser walk on dev, sandbox demo (3 phones), Jan's real-phone pass; docs (README, STATUS, rules, TODO) | all |

## 5. Guards every stream keeps
- Messages + handlers for every write, no flush in repositories, plain repositories, `Uuid::uuid7()`.
- New public surfaces (join page, state additions) into `DraftCanaryTest`, `ParticipantNamesCanaryTest`,
  `HtmlEscapingCanaryTest` (team and member names), `SecretPuzzleRoutesTest`, `BlocklistCanaryTest` /
  `PrivateProfileCanaryTest` where players are listed.
- Full-page POSTs redirect or answer 422; the join form is a full page (not the modal frame).
- Existing tests are never edited to make a change pass; F's characterisation tests stay unchanged to the end.

## As built: Stream A (simple timer + automatic confirmation, solo)

**Settings.** `OnlineRound::changeSettings()` takes `cameraMode` and `confirmation` as optional arguments (null = keep;
callers from before the join link pass neither). `camera_mode = none` forces detection `off` and video, see each other,
studio and recording off. `cameraModeLockedAt()` uses the detection lock's rule (from the clock leaving `waiting` until
a Reset) → `OnlineCameraModeLocked` (409, info). The confirmation is never locked. `EnableOnlineRound` creates new
rounds as `none` + `automatic` (D3). The same fields go through `UpdateOnlineRoundSettings`, the settings form, the
internal API `PUT …/online-timing` (`cameraMode`, `confirmation`) and `AdminOnlineTiming`.

The settings page shows two option cards, "Simple timer" and "Camera on the puzzle" with a Beta tag
(`online_round_settings_controller.js`). Choosing a card shows or hides the camera-only settings and suggests the
matching confirmation: `none` → automatic, `required` → review. Switching to automatic on a running round plans the
safety net (below).

**Phones.** `OnlineParticipantSettings` gained `camera` + `autoConfirm`. They are written into the state and the hash
only when the round is not `required` + review, so every older round keeps its JSON and its `settingsHash` (the pinned
tests and the characterisation tests stay as they were). The page treats a missing key as `required` / false
(`compete_flow.js` `cameraModeOf()` / `autoConfirmOf()`).

**Participant page (`none`).**
- `cameraIsWanted()`, periodic photos, stills, finish evidence, the camera banner and the status are all off, so there
  is no grabber, detector or video.
- `readiness(…, 'none')` = the synced clock alone.
- The welcome page shows a 3-step intro card with "Continue" instead of the photo consent. It is stored under
  `msp-compete-intro:`, never as consent, and no `consent.given` is recorded.
- The checklist drops the camera, upload and empty-mat rows and the set-up tips.
- The root carries `data-camera-mode`; `compete.scss` switches `[data-camera-only]` / `[data-timer-only]` by it, so
  `_texts.html.twig` is unchanged.
- With `autoConfirm`, once the server recorded the result (until then "Your time is saved", venue.md §4), the finished
  screen says "Your time is recorded" and the after screen says "Your result is recorded…" (`finishCaption()`). The camera page is unchanged.

**Automatic confirmation.**
- `RecordOnlineEntryEventsHandler` queues `AutoConfirmOnlineFinish` (async, `DelayStamp` 30 s, after the commit) for a
  newly stored `finish.button` / `timeup.pieces`, at most once per round per batch. `OnlineHostResultTakenBack` queues it
  again when a host took back a result a person had entered (the one queued by the tap came while it stood) - never for
  a recorded time they removed, nor on published results (venue.md §4).
- Its handler and the round-end `AutoConfirmOnlineRound` run under `CompetitionParticipantsLock` and call
  `OnlineAutoConfirmation::confirmSettled()`. Every check is made again there:
  - the round is still automatic;
  - the entry has no official result (an organiser's result always wins) and is not confirmed (idempotent);
  - the review's suggestion is a `button` tap whose 10 s undo window has passed (an undone tap is not a suggestion), or
    the time-up pieces.
- A detected raise of hands is never confirmed automatically.
- The write goes through the shared `OnlineResultConfirmation`, the reviewer's own path:
  - `entryRef(CompetitionParticipantRound)` is the one place that picks the entry ref (Stream B switches it for teams);
  - `decide(round, onlineEntry, momentMs, source, pieces, now)` does the checks;
  - `record(…, reviewer: null|Player)` → `RecordRoundResultsHandler`, then `OnlineEntry::confirm()` or
    `confirmAutomatically()`, which sets `auto_confirmed_at`. A reviewer's later decision clears it.
- The write goes through `online_round.enabled_by`, else the event's creator (they authorise it). Since 2026-12 the result's "entered by" stays empty (`RecordRoundResults::$enteredAutomatically`) and readers show "Automatic (online)" - see "As built: automatic results entered by nobody" below.
- Open pages are told after the commit: the handlers return the changed entry refs and the worker subscriber `OnlineAutoConfirmationsLiveUpdates` (on `WorkerMessageHandledEvent`) publishes them - no handler signals (`CompetitionDisplayLiveUpdatesTest`).
- The review shows "Recorded automatically" (`confirmed.automatic` in the JSON).

**Safety net.** `OnlineRoundEndSafetyNet::plan()` queues one delayed `AutoConfirmOnlineRound` for the end of the
round's clock + 30 s. It is called by the Start, Schedule and Stop stopwatch handlers and when a round is switched to
automatic. There is no cron: the end is known the moment the clock is set, and a stale or early run only confirms what
is settled.

**Known edges.**
- An undo that arrives more than about 20 s late (from an offline outbox) after an automatic confirmation is not
  reverted. The organiser corrects it in the review.
- Pairs and teams: covered by Stream B (below - the team's result, one confirmation per team).

**Tests.** `AutoConfirmOnlineFinishHandlerTest`, `OnlineTimingModeTest`, `OnlineTimingModeControllerTest`; harness
scenarios "the simple timer: …" / "automatic confirmation: …" in `tests/online-compete-harness.mjs`.

## As built: Stream B (pairs & teams online, teams the organiser created)

- **Availability:** `OnlineTimingAvailability::NotSolo` is gone (its `not_solo` texts in all 6 locales too) - any round of
  an online event that is not a pick-K-of-N round can use online timing. A round using it keeps its category
  (`EditCompetitionRoundHandler`, `OnlineTimingInUse::ROUND_CATEGORY` - any change of category, not only "away from
  solo"; the English text says so).
- **One rule for "which row holds the online entry":** `Value\OnlineEntryHolder` - solo: the person's row; pair/team:
  `CompetitionTeam::onlineEntryRow()` = `online_captain_round_id` **whatever has become of that row since** (its person
  taken out of the team, moved to another team, removed or waitlisted) - the team's evidence is never stranded (SQL twin:
  `Query\OnlineTeamEntrants`, whose `participant_id` / `entry_id` are a current going member so the organiser's actions
  still name the team); a member row of a pair/team round in no team is **not entered**. `OnlineAccess` puts it in
  `OnlineAccessContext::$entry` (+ `team`, `awaitsCaptain`), so the state, the heartbeat's cached lookup, the video
  token and `OnlineEntryResolver` all read the team's one entry whichever member's link it is.
- **The captain rule:** a team that needs a captain gets one on the **first write of a member's phone** - needs =
  none set, or the one set is no longer one of the team / going **and** nothing was recorded on their row
  (`CompetitionTeam::needsOnlineCaptain()`; a captain whose row holds the team's online entry stays its anchor for good,
  so no hand-over is ever needed). The participant API's events and media POSTs call `OnlineTeamCaptainClaim::claimFor()`
  for **every round the request names** (an offline phone flushing an earlier round's events after the next round became
  current - pinned by `testAnOfflinePhoneFlushesAnEarlierRoundsEventsAfterTheNextBecameCurrent`), which dispatches
  `ClaimOnlineTeamCaptain` (SerializedByLock, `CompetitionParticipantsLock` - a team write), whose handler re-reads under
  the lock and sets it only while the team needs one. **A row holds one online entry:** a member whose row already holds
  an online entry or anchors another team (moved over from a pair where they were the captain) never becomes captain -
  the next going member by name does, with a warning (`testAMemberWhoseRowHoldsAnotherPairsEntryNeverBecomesCaptain`);
  nobody eligible = no captain, a warning, `not_entered`. Two first contacts
  at once: the second finds it set and changes nothing - the message `RequiresFreshEntityManagerState`, because the
  request already holds the team as `OnlineAccess` read it (no captain); without a cleared manager Doctrine hands that
  stale object back and the second claim overwrote the first (pinned by
  `testAClaimReadsTheCaptainAnotherRequestCommittedMeanwhile`). A dissolved team (members out, team deleted): every
  member is not entered. A GET (page, state) never writes - before the claim the page
  shows the member's own row (nothing recorded). The resolver never writes a team: while the team needs a captain it
  refuses (`not_entered`) - never a new online entry on a row that is no longer the team's.
- **A captain who left** (taken out of the team, moved, removed or waitlisted) **after their phone recorded**: their row
  keeps anchoring the team's entry - the review, the control room, live.json, the teammates' pages (taps - no second
  Finished), the confirmation and the automatic one / safety net all still read it
  (`testACaptainTakenOutAfterFinishingStillAnchorsThePairsEvidence`); the person who left is not entered any more
  (taken out of the team) or reads their new team's entry (moved), so their link never opens the old team's. Left
  **before anything was recorded**: the next member's write claims the captaincy. A row deleted outright takes its online
  entry with it (`ON DELETE CASCADE`, as for solo; the team's captain becomes NULL).
- **One device at a time:** the existing `activeDeviceId` takeover; a takeover (or a claim) clears **every member's**
  cached heartbeat lookup (`GetOnlineTeamMembers::tokensOf()` → `OnlineAccessLight::forget()`), so the phone that lost
  the entry hears `takenOverBy` on its next beat. Presence is keyed by the team (`OnlineAccessLightContext::presenceKey()`
  = team id; a lookup cached by an older release means the participant). Media of any member's phone belong to the
  team's entry (`media.uploaded` and `previousFailure` checks accept the same online entry).
- **The entry-ref choice:** one place, Stream A's `OnlineResultConfirmation::entryOf($memberRound)` / `entryRef()` - the
  person's row in a solo round, the team (`team:<id>`) in a pair/team round (a member row in no team: `entry_not_found`);
  `record()` writes to it, so the review's confirm and the automatic one alike write the team (any member's participant
  id names the team; the team's online entry takes the decision). **Automatic confirmation of a pair/team:**
  `AutoConfirmOnlineFinish` is keyed by the participant of the entry's holder (its captain), whichever member's phone
  tapped - one confirmation per team; `OnlineReview::row()` / `assessed()` read one row per team, so a message naming any
  member and the round's safety net find the same entry, confirmed once
  (`testAnAutomaticRoundWritesThePairsResultOnceWhicheverPhoneTapped`).
- **State JSON:** `team {id, name, members[{name}]}|null` (after `entry`); `name` = the team's name else the going
  members' names joined by ", " in the organiser's order (`RoundResultEntry::displayName()`); organiser names only - never
  a teammate's player id, code or profile. Top bar = the team name (people icon, the person in the title); the welcome
  card lists the members as chips with the one-phone rule; camera consent adds D8's line for a team.
- **Organiser pages:** control room / live.json, review, accuracy report read one row per team (`OnlineTeamEntrants`:
  display name, the team's official result, the online entry on the captain's row; `participant_id` = the captain while
  still one of the team and going, else the first going member by name - any member's id names the team to the
  handlers). Links stay per person (every member gets
  one - `OnlinePersonalLinks` unchanged); the links page, QR sheet and CSV label each person with their teams' names
  (the CSV's "Team" column only when somebody is in a team - a solo event's CSV is unchanged).
- **Left as they were:** studio invitations stay per participant (the control room invites the row's participant - the
  captain; **known limitation:** when a teammate's phone holds the entry, the invitation waits on the captain's link,
  not on the phone at the table); a member who withdrew media consent takes no photos (`RegisterOnlineMedia` refuses for them), a teammate's
  phone may. Participant names on the participant's page are the organiser's full names (it is no public page).
- **For stream C (join link creating teams):** create the `CompetitionParticipantRound` rows, the `CompetitionTeam`, assign
  every member row to it, then call `$team->claimOnlineCaptain($joinersRow)` in the same handler (under
  `CompetitionParticipantsLock`) - the joiner is the captain from the start; give links via `OnlinePersonalLinks`. Nothing
  else: every read path above works from that.
- **Tests:** `tests/OnlineCompetitions/PairsAndTeams/` (pair + team of 4 end to end through the participant API, the
  takeover, confirm writes the team, the official results read it, the captain race (sequential + a stale identity
  map), a captain who left before / after recording, a row holding another pair's entry, an offline flush of an
  earlier round, the automatic confirmation of a pair, a dissolved pair, privacy of a private
  teammate in the state and live.json, links per person with team labels + CSV), `HtmlEscapingCanaryTest`
  (`testOnlineTeamAndMemberNames`). The characterisation tests are unchanged.

## As built: Stream D (the puzzle at GO)

- **State:** `round.puzzle` = `{name, brand, pieces, imageUrl}` | null and `round.puzzleReveal` =
  `{held: name|image, atMs, atGo}` | null, both from `OnlineRoundPuzzle` (`src/Services/OnlineRounds/`) - one
  `RoundPuzzlesVisibleNow` statement, so hide entirely / picture only, the puzzle's own embargo and unboxed pictures follow
  the public rule. `puzzle` only with exactly one round puzzle the public sees by name; `imageUrl` only once the picture
  is out, through the images proxy (`ImageThumbnailTwigExtension`, preset `puzzle_medium`). `puzzleReveal` carries
  nothing of the puzzle: what is still held back, the next moment (`atMs`, null for a manual reveal or a stopwatch reveal
  before its start - also the far-future stand-in `HIDDEN_UNTIL_REVEALED` of a puzzle created for the round is no
  moment) and `atGo` (the moment is the start, or a stopwatch reveal before any start - a start without "Reveal the
  puzzles" reveals nothing, so no "at GO" once started). `piecesTotal` unchanged. Both keys sit
  in `round` - the top-level key set is pinned (`ApiStateControllerTest`); `OnlineRoundStateTest`'s whole-state
  assertion gained the two keys.
- **Hash:** `OnlineRoundPuzzleNow::stateHash()` = the round clock's own hash while the page shows no puzzle and nothing
  is held back (several puzzles, none), else `sha1([clockHash, 'puzzle', held, shown?])` - `shown` = the shown puzzle's
  name, brand, pieces and image URL (all public at that moment; a held name has nothing shown to fold), so a reveal, a
  "hide entirely" → "picture only" switch and a swapped / added / removed puzzle or an unboxed round's picture out on
  publishing all change it and open phones refetch (security review of the first version: a swap stayed on the old
  puzzle until a reload). `RoundClock::stateHash()` is untouched
  (stopwatch payloads, time proposals). The heartbeat's cached round hashes (`OnlineAccessLight::hashes()`) use the same
  helper for online rounds - a link looked up anew costs one statement more (5, `ApiHeartbeatControllerTest`); a cached
  heartbeat still costs none.
- **Refetch at the reveal:** (1) `OfficialResultsLiveUpdates::puzzlesRevealed()` (every reveal write: stopwatch start
  with the tick, Reveal now, reveal settings, arranging, publishing unboxed results) calls
  `OnlineRoundPuzzleLiveUpdates`: online rounds only - forget the round's cached hashes, then a public
  `{type: "online.puzzle", roundId}` on the stopwatch topic (no puzzle, no `asOfMs`; other pages of the topic need
  `status` and let it pass); the page refetches within a second (`round_state.js` `PUZZLE_MESSAGE`,
  `needsStateFetch()`). (2) A known moment without a write (scheduled, automatic, a stopwatch reveal at a countdown's
  end): `nextStateCheckAt()` checks 1 s after `puzzleReveal.atMs`. (3) A missed push: the heartbeat's hash - a
  stopwatch push keeps the state's hash while `puzzle` or `puzzleReveal` is set (`adoptRoundClock()`), else the push's
  clock hash would hide a reveal or a swap from the heartbeat; the cost is one state fetch after each clock push in such
  a round (spread over the phones' heartbeats; at the start the page fetches anyway).
- **Page:** `templates/compete/_round_puzzle.html.twig` (rendered empty, filled by `paintPuzzle()` from
  `assets/online/round_puzzle.js` `puzzleCard()` as text; only an http(s) or site-path picture URL is loaded) - a card at
  the top of the waiting screen, a one-line row above the clock while running. Hidden: a hatched lock tile, "Secret
  puzzle", "Revealed at GO" / "Revealed at 14:05" / "Revealed by the organiser"; picture only: the name, brand · pieces ·
  "Picture at GO". The picture box has a fixed size, so the reveal moves nothing; with the row shown
  (`data-puzzle="1"`) the running screen tightens its gaps, and upright on a phone the camera preview (24vh), the clock
  and the Finished button (max(7.5rem, 21vh)) give back the row's height - checked at 360 × 640 with the camera and a
  banner: Finished whole, 24 px above the bottom. No camera-mode dependency (works with or without the
  camera box). Styles only in the `compete` entry; the card has the soft card shadow (a border in dark mode).
- **Texts (English only, `compete.puzzle.*`):** `secret`, `reveal_go`, `reveal_at`, `reveal_later`, `picture_go`,
  `picture_at`, `picture_later`, `pieces` - JS keys `puzzle_*` in `_texts.html.twig`.

## As built: the piece count of a hidden puzzle (2026-12-21, branch `online-get-ready-lobby-calm`)

Jan: "I would like to see the puzzle somewhere … with the least information configured (only 500 pieces, a placeholder
photo, the brand empty) - changed to the puzzle we are solving as soon as the reveal happens."

- **The rule changed from "nothing of a hidden puzzle" to "nothing but its piece count"** - for the round's one puzzle
  only (several puzzles still show nothing), and only while the round's own secret reveal hides it entirely: the slot's
  `RoundPuzzleSlot::$piecesWhileHidden` (`RoundPuzzlesVisibleNow`, read by `OnlineRoundPuzzle` alone - every other
  surface of the toolkit ignores it), `OnlineRoundPuzzleNow::$hiddenPieces`, state `round.puzzleReveal.pieces`
  (int | null; null for picture only - the puzzle's own `pieces` is out then - and for a puzzle under a site-wide embargo
  (`puzzle.hide_until`), whether the round's reveal is past or the round hides it too, unless that embargo is this
  row's own secret: `hides_everywhere`, a puzzle made for the round with its stand-in `hide_until` -
  `testASiteWideEmbargoGivesNoPieceCount`). `piecesTotal` (the pieces question) is unchanged - it still gives the count
  of a puzzle only an embargo hides (as before this change). The hash folds `['pieces', n]` in only when there is a count, so
  a round without one keeps its hash. `OnlinePuzzleAtGoTest` proves name, brand, picture file, preset URL, EAN, catalogue
  number, brand id, puzzle id and round puzzle id stay out of the state and the page in every hiding mode, and pins the
  exact `puzzleReveal`; the push stays data-free.
- **Card:** in the lobby right under the time to the start ("4:19 until the start · …"), a bigger picture box
  (4.5rem); the row above the running clock unchanged. Hidden: a calm placeholder (Lucide's puzzle piece on a quiet hatch,
  no lock), "Secret puzzle", "500 pieces · Revealed at GO" (or "Revealed at 17:34" / "Revealed by the host") - no brand
  and nothing standing in for it. Picture only: name, brand · pieces · "Picture at GO" with the placeholder. At the reveal
  the picture fades in where the placeholder stood once it has loaded (0.45 s, none with reduced motion), nothing moves;
  a picture that fails to load leaves the placeholder. The wording is `round_puzzle.js` `puzzleCardLines()`, the
  painting `paintPuzzleCard()` - the one place for every page that shows the card.
- **Pairs and teams (stream B):** the card is the round's, so every member's link shows the same one, and a secret one
  stays out of every member's state and page (`PairsAndTeams/OnlineTeamPuzzleAtGoTest`). The simple timer (stream A)
  has no camera box, so the running screen has more room. Both modes were checked at 360 × 640.
- **Tests:** `OnlinePuzzleAtGoTest` (public puzzle + clock hash, several puzzles, hide entirely / picture only until the
  stopwatch start, scheduled without a write, manual + the push, no push without online timing, a round's own secret
  puzzle with its stand-in hide dates, a start without the tick - state, page and heartbeat), `SecretPuzzleRoutesTest::testAnOnlineParticipantsStateNeverCarriesTheSecretBeforeTheReveal` (both hide
  modes), two scenarios in `tests/online-compete-harness.mjs` (the card, the refetch: push, hash, moment).

## As built: the puzzle card on the watch page (2026-12-22, branch `online-puzzle-card-everywhere`)

Jan: "definitely spectators must have it".

- **One wire shape:** `OnlineRoundPuzzleWire::puzzle()` / `reveal()` build `round.puzzle` / `round.puzzleReveal` for the
  participant's state (`OnlineRoundState`, byte-identical - the Characterisation tests pass untouched) and for the watch
  page, so a spectator never sees more of a secret puzzle than a puzzler (its piece count, nothing else). `piecesTotal`
  (the pieces question) is the participant's alone and never in the public answer.
- **The read:** `GET /{locale}/online-rounds/{roundId}/watch/puzzle` (`online_watch_puzzle`,
  `OnlineWatchPuzzleController`): the page's gate (`OnlineWatchGate`: anybody for a public event, its editors for a
  draft, 404 otherwise - JSON `not_found` / `round_not_online`), an IP limit of its own (`online_watch_puzzle_ip`, 2,000 a
  minute like the people read), `private, no-store`, noindex. Answer `{round: {puzzle, puzzleReveal, startedAtMs},
  serverNowMs}`. Not cached in `SharedAnswers`: one light read (`OnlineRoundPuzzle`), spread by the client.
- **The page:** `watch.html.twig` includes `compete/_round_puzzle.html.twig` (variant `card`) under the clock, not with
  `?obs=1`; texts are the compete page's `compete.puzzle.*` keys in `watch_texts.html.twig`. `assets/online/watch_puzzle.js`
  reads through `paced_reader.js`: at load, on the data-free `online.puzzle` push (intercepted in the controller's stream
  handler), on every open of the stream - the first one too: a reveal pushed while it was down never comes again -, on
  a change of the clock's status (a start reveals at GO), every 20 s without a stream, when the page is
  shown again, and right after the moment the answer names (`readDelayFor()`) - once per moment: an answer still
  holding it back after its moment never makes a read every 3 s. A failed read keeps what is shown. It paints with
  `puzzleCard()` / `puzzleCardLines()` / `paintPuzzleCard()`; times by `revealClock()` (the viewer's zone, the page's
  language, English as en-GB - 24 hours with two-digit hours, "06:22", like the planned start above it and
  `formatTime()` of the events pages). The planned start names the round's zone
  (`data-online-watch-zone-value`), so when the viewer's clock reads otherwise at that moment the reveal line names the
  viewer's zone like an event's "your time" (`visitorTime()`): "Revealed at 14:21 (Eastern Time)", written by
  `compete.puzzle.time_in_zone` (ja with full-width brackets); another calendar day for the viewer than the round's
  is said like the events page's "next day" (`time_in_zone_next_day` / `_previous_day`, `dayShift`: "Revealed at
  04:21 next day (Japan Time)"; `zoneWords()` hands the three over); the same wall clock
  = the time alone. The compete page uses `revealClock()` without a zone (its times are the puzzler's own): its card and
  the partner-silent line ("… since 14:21", `compete_controller.js`) read 24 hours in English too since this change -
  on purpose. After every paint the controller measures its stage again (`layout()`).
- **Styles:** the card is one partial `assets/styles/_round-puzzle-card.scss`, imported by `compete.scss` and
  `online_watch.scss` (there before the watch page's own rules, which win at the same specificity); the watch page sets
  the `--compete-*` properties to its own dark ones on `.online-watch-puzzle`. The card's second line may wrap once
  (the row keeps one line): "500 pieces · Revealed at 00:22 (Eastern Time)" stays whole on a 390 px phone (walked).
  Clock and card sit in `.online-watch-below`: stacked, and on a phone held sideways (landscape, ≤ 34rem high) side by
  side with the card as compact as the running row - at 844 × 390 the video kept 225 px instead of the 180 px minimum.
- **Walked** (2026-12-22, 390 px, 844 × 390 and 1440 px, real RealtimeKit video): a public puzzle; hidden entirely
  with a scheduled reveal ("Secret puzzle · 500 pieces · Revealed at …", then picture and name at the moment without a
  reload, the card not moving); revealed by the host ("Revealed by the host", the push read ~2 s after Reveal now);
  "Start in 10 s" with "Reveal the puzzle when the stopwatch starts" ("Revealed at GO" through the countdown, the puzzle
  at GO); a host on air in the studio (the card under the video in all three sizes, nothing scrolls).
- **Tests:** `OnlineWatchControllerTest` (the card, its URL and texts, none in OBS, the read's answer for a public and a
  secret puzzle, a site-wide embargo of the puzzle and of its picture, its own IP limit (429), the 404s),
  `SecretPuzzleRoutesTest::testAnOnlineParticipantsStateNeverCarriesTheSecretBeforeTheReveal` (page + read, both hide
  modes), `DraftCanaryTest::testTheWatchPageOfADraftIsNotThere`, `OnlineWatchTextsTest` (the card's words in all six
  locales), scenarios in `tests/online-watch-harness.mjs` (load, moment once, push, a reveal during a reconnect, no
  card, 24 hours, the viewer's zone named).
- **Not yet:** the studio page (Public broadcast tab) and the venue stage on the phones.

## As built: the puzzle card on the hosts' pages (2026-12-22, branch `online-puzzle-card-hosts`)

The hosts see what their puzzlers are solving next to the cameras: the same card, the same words, **by the public rule
only** - a host may share the page's screen, so the card never shows more than a puzzler's phone, even of a draft.

- **Where:** only on the video pages - the control room's camera view (the console card, `control_video.html.twig`,
  under its intro) and the stage tab (atop the side column beside the preview, only with live video - in the main
  column it pushed the scenes, Mute and Off air further down; on a phone the column follows the controls). Not on the control room without video,
  the studio page or the venue stage. Partial `online_rounds/_host_puzzle.html.twig` = the card
  (`compete/_round_puzzle.html.twig`, `card`) + its words (`online_rounds/_puzzle_texts.html.twig`, the watch page's
  `puzzle_*` keys) + the round's zone (the reveal line names the viewer's zone when it differs) on its element.
- **Control room:** reads `online_watch_puzzle` (its gate admits the event's editors on a draft - the same answer)
  through the watch page's reader (`assets/online/host_puzzle.js` → `createWatchPuzzle`): at once, on `online.puzzle`
  (the control room's stream already follows `/round-stopwatch/{roundId}`), on a clock change, on every stream open -
  the first one too (`OfficialResultsEvents` `refreshOnFirstOpen` + `onOpenAgain`: a reveal pushed between the render
  and the first stream is never lost) -, on "shown again", every 20 s without a live stream, right after a reveal moment.
- **Stage tab:** a day has several rounds, so the card comes with the state - `online_stage_state` `puzzle` =
  `{roundId, zone, round: OnlineRoundPuzzleWire::card(…)}` of `LoungeDay::roundNow()` (running, else the last started,
  else the first); `zone` = that round's (the day's rounds may be planned in different zones), the page's element has
  the same round's at render. Read only with live video (no card without it: `puzzle` null) and kept in no shared
  cache: nothing tells a cache of a reveal or a swap, and a scheduled reveal is a moment of the clock an answer kept a few
  seconds would outlive (one statement per state read per host). The state is read every 5 s and on every hosts'
  signal, so no reader of its own; every state paints the round now, another round's card replaces the last one whole.
  The stage tab's stream is the hosts' topic, not the round's stopwatch - a manual reveal shows within one state read.
- **Nothing moves:** the card has one height on the hosts' pages (`--host-puzzle-height`: two lines of name + two of
  meta), and while the round has its one puzzle (`count(roundPuzzles) === 1`, the control room's loaded already - no
  statement) the box is `online-host-puzzle--reserved`: its room, an empty white card, from the first paint until the
  first read paints it (Talk and the slides never jump down).
- **One shape:** `OnlineRoundPuzzleWire::card()` builds `{puzzle, puzzleReveal, startedAtMs}` for the watch read and
  the stage state; `watch_puzzle.js` `paintCardAnswer()` paints it for both pages.
- **Styles:** `online_rounds.scss` imports `_round-puzzle-card.scss` before its own rules and sets the compete page's
  light `--compete-*` colours on `.online-host-puzzle` (no gap while hidden). The card's dark look is the compete page's
  only now (`.compete .compete-puzzle`) - the hosts' pages stay light, the watch page sets its own.
- **Tests:** `OnlineControlRoomVideoTest` (the card in the console, its read and words, nothing of it without video),
  `OnlineStageEndpointsTest` (the card on the tab, the state's `puzzle` before and while the round runs, a round of
  another zone, nothing read without live video), `OnlineControlRoomScriptTest` (the read on the first open),
  `OnlineWatchControllerTest` (an organiser reads a draft's), `SecretPuzzleRoutesTest` (the stage state's card and the
  read as a host: no secret before the start, the name at it - the rest of those pages may name the puzzle to a host,
  e.g. the reveal list, so only the card's answers are checked), `OnlineWatchTextsTest` (the hosts' words = the watch
  page's in all six locales), two scenarios in `tests/online-watch-harness.mjs`.

## As built: the secret puzzles in the control room (2026-12-29, branch `control-room-secret`)

A row per secret puzzle above the start: what is out of it, what lets out the rest, and "Reveal now". Jan: "even at the
moment until fully revealed it should even in the control room stay hidden" - a host shares or films this page.

- **What a row says** (`online_rounds/_secret_puzzles.html.twig`): "Secret puzzle", or "Secret puzzle 2" where the round
  has more - its place among the round's secret puzzles, revealed ones counted, so a number never moves to another puzzle -
  then "Secret until GO · 500 pieces" / "until you reveal it" / "until 19:30". After the reveal its picture, its name and
  "Revealed at 19:02". Hidden by its picture only: the name (it is public) and "Picture secret until …". Unboxed: the name
  comes out, the picture waits for the results.
- **Where it comes from:** `RoundSecretPuzzles` - name, picture and pieces from the public rule alone
  (`RoundPuzzlesVisibleNow` slots), the round's own rows only say what lets out the rest. `RoundSecretPuzzle` has no puzzle
  id and nothing hidden, so no template can print it. The words follow the round as it stands, like the puzzlers' card
  (`OnlineRoundPuzzleWire::reveal()`): after a start without the tick a puzzle meant for GO waits for the host.
- **"Reveal now"** asks once in the site's question, then posts to `reveal_round_puzzle_now` (same message, right and push)
  and takes a JSON answer: a redirect would load the page again and drop the host's live video and microphone. No flash is
  left behind. Pressed by two hosts, the second one gets the rows as they are.
- **Another round keeps the puzzle secret too:** revealed here nobody sees it, on this event neither, until that round
  reveals it - the public rule follows the puzzle's own hide. The question says so before; after the yes the row says
  "Revealed here. Another round still keeps it secret.", never "Revealed at". The round's puzzles page says the same.
  A puzzle hidden by hand after it joined the round (`isKeptBySite`) blames no round: "Still secret on all of MySpeedPuzzling".
- **Read again** (`control_room_secret_puzzles`, `assets/online/secret_puzzles.js` over `paced_reader.js`): on
  `online.puzzle`, a clock change, a stream opened again, right after the next reveal's moment, every 20 s without a stream.
  An answer older than the rows shown is dropped, one that comes while a question is open waits for it.
- **The tick "Reveal … at GO"** takes its words, its question and the list's hash from the same answer, always together, and
  is never ticked or unticked by it: a box ticked again would turn a test start into a reveal nobody can take back.
  Nothing left for GO: the tick and "Test start" go.
- **Tests:** `ControlRoomSecretPuzzleCanaryTest` (name, picture address and puzzle id nowhere in the page, its reads, the
  Round Stopwatch page; each found after its reveal), `OnlineControlRoomScriptTest`, `OnlineRevealTickTextsTest`.

## As built: the puzzler's page in the background (2026-12-22, branch `online-puzzler-away`)

What the compete page does when the phone switches apps, is locked or the tab is hidden - the puzzler's half of the iOS
background research of 2026-12-22 (the hosts' half: venue-parts.md §3 "As built: the host stays on air", #1138). The
platforms: iOS mutes the camera of a hidden page (the others get black frames) and may suspend the page within seconds,
Safari keeps an open microphone capturing (the page then stays awake), Android releases the camera and freezes the page
after a minute. One module decides: `assets/online/puzzler_away.js` (`PuzzlerAway`, the controller is its host - no DOM,
timers and navigator injected); the controller only calls it.

- **Away at once:** on `visibilitychange` to hidden and on `pagehide` (once per hiding) the page sends one heartbeat
  with `visible: false` as a `keepalive` request, in that very task (the page may never run again before the person is
  back). Its body is the controller's `heartbeatBody()` - the same builder `beat()` uses, so the characterisation-pinned
  key set stays exactly as it was (no new key). It goes beside the one-beat-at-a-time guard and its answer is ignored.
  The control room shows "page hidden" from it at once, instead of "solving, camera ok" until the beats stop (45 s →
  offline, unchanged).
- **On a phone every open microphone stops** (`mobile_device.js` `isMobileDevice()`; the track stopped in that task,
  then unpublished - not a mute, so nothing of the pocket is heard and the phone may let the page sleep): the lounge's
  Microphone and the studio on air (`compete_video_runtime.js` `pageAway(…, {microphones})`). **A computer's hidden tab
  keeps its microphone**, as the hosts' pages and calls do (Jan, 2026-12-22). Back within `BACK_BY_ITSELF_MS` (50 s -
  iOS asks again for a capture idle over a minute, plus the 2 s recheck; the twin of host_away.js `AUTO_BACK_MS`) they
  open again by themselves as they were - a muted studio guest from the first moment muted; a microphone asked for
  while hidden, or arriving then, is thrown away and asked again on return (`studio.micHeld`), and one wanted again
  while its unpublish is still under way opens once that is done. Later one tap - **in our apps too** (nothing prompts
  there, but a microphone opening by itself in a pocket is worse than a tap): the lounge shows its Microphone off with
  "Your microphone turned off while you were in another app. Tap Microphone to talk again." (`compete.lounge.mic_held`;
  the tap opens it again without asking the server, `resumeLoungeMicrophone()`), the studio shows the guest muted (the
  hosts never see one who seems to talk) and Unmute asks for the microphone inside the tap. The server's rules are
  unchanged: a page silent for 62 s loses its lounge voice and camera place, a studio guest is ended - then the page
  shows what the server says, nothing is held for it. A video runtime made while the page is hidden on a phone starts
  away.
- **The camera back:** the 600 ms reopen of an `idle` / `ended` camera stays; new: a camera still `muted`
  `CAMERA_RECHECK_MS` (2 s) after the page shows is taken again (iOS regressions left it muted). For those 2 s the red
  camera banner waits while the camera was not tried again yet - `muted` (iOS mostly gives it back at once), `ended` /
  `idle` (Android let it go; reopened after 600 ms) - a red flash would only frighten; a reopen tried and failed is red
  at once, a camera still gone after the recheck too. Back after a long while (not in the apps, where nothing prompts and the camera comes back by itself) no
  camera is opened by itself (`ensureCamera()` waits for a tap - a prompt nobody tapped for is a surprise), and the
  existing camera banner says calmly **"Tap to turn your camera back on"** (`compete.screen.camera_back`, info colours,
  no pulse, no red frame); also while iOS still holds it after the recheck. A reopen that failed (refused, busy, gone,
  unavailable) is the red "The camera is off" as ever. Its tap is the banner's own (`restartCamera`), on Get ready the
  camera row's Try again. One banner, never two. A camera that unmutes by itself ends it all. The red frame is
  `.compete:has(banner):not(:has(calm variant))` - never a `:has()` inside a `:has()`, which browsers drop whole
  (`NestedHasSelectorTest`).
- **Sound back:** on return the beeps' context (`Beeps.resume()`, byte-identical with #1138's) and the voice context
  resume where the browser lets them without a tap (`suspended`, WebKit's `interrupted`); a context that never had its
  tap waits for "Tap here once" as ever; a countdown scheduled on a context that stood still is dropped and planned
  again from the server's clock once the context's resume has resolved (that render; `PuzzlerAway.countdown()` puts
  nothing on a context that is not running). For 1.5 s after the return the video's "Tap to hear"
  waits (`AUDIO_RESUME_GRACE_MS`: the resume is under way). While hidden **on a phone** (`mobile_device.js`
  `isMobileDevice()`, byte-identical with #1138's) the voice context is suspended - the lounge, the talk, the host's
  voice; behind a computer's tab they play on. The beeps keep their context: GO and time's up are heard from the pocket.
- **Silent switch (Jan, 2026-12-22): only around GO and time's up.** `navigator.audioSession.type = 'playback'` from
  `LOUD_BEFORE_MS` (2 s) before the countdown's first beep until `LOUD_AFTER_MS` (1.5 s) after GO's tone, and for the
  time's-up alarm (its tones + 1.5 s) - `PuzzlerAway.countdown()` / `alarm()`, which the controller calls instead of
  the beeps' own (practice too) - then the default (`auto`, what the site had) right after. Each window ends by itself
  (a cancelled countdown ends its own at once, never a sounding alarm's); hiding the page ends any window whose end has
  passed while its timer stood still. A countdown meeting a context stopped without a hiding (a call, Siri) asks it to
  run again and is planned by the render after. `play-and-record` only if a microphone is open during such a window
  (`AudioSessionHold`). The rest of the time the page follows the switch and mixes with the puzzler's own music: the
  hosts' voices, the lounge, the talk. Nothing where the browser has none (Chrome, Firefox, iOS before 16.4; the effect
  on the switch from iOS 17), nothing while the beeps are not unlocked. The Beeps switch stays.
- **After a microphone (2026-12-28).** An open microphone puts the iPhone on `play-and-record`: silent mode is ignored and
  the sound has the volume of a call. WebKit stays there after the microphone closed, as long as anything sounds
  (WebKit bugs 236219, 295889). So `AudioSessionHold.microphoneOpen(open, holder)` knows **every** microphone of the page -
  the video's (Lounge, studio, Stage), "Test my microphone" and the practice's (`mic_level.js`) - and after the last one
  the session is `playback` for `AFTER_MICROPHONE_MS` (1 s), then the default. Closed by hiding the page: on return.
  **Said before `getUserMedia()`:** WebKit refuses a microphone while the session is `playback` (`InvalidStateError`), so
  a microphone opened around GO or the alarm was refused before. From WebKit's source, not yet tried on a phone.
- **A finger starts sound where it is lifted (2026-12-28).** The HTML standard counts `pointerup` for a finger, `pointerdown`
  only for a mouse: `unlockSound()` runs at both ends of a tap, never for a scroll (`pointercancel`).
- **"Tap here to hear the host" before the first word (2026-12-28).** In the hall also while nobody speaks, once the voice
  context stood still for `AUDIO_STOPPED_MS` (1.5 s). Silent mode cannot be seen by a page: nothing is shown for it.
- <a id="host-voice-rules"></a>**The host's voice: two open rules** (`assets/online/host_sound.js`, one word each, both
  answers tested, **both off until decided**): `HOST_VOICE_COUNTS_AS_ALARM` - a talking host plays through silent mode, the
  person's own music stops meanwhile; `STAGE_HOSTS_ALWAYS_HEARD` - whoever puzzles hears the Stage's hosts without
  "Hear the stage", which then decides about the guests only. The second one costs: every puzzling page reads the stage
  and counts as watching it, and a simple timer's page joins the video hall while the Stage is on air.
- **Voice context helpers** moved to `assets/online/page_voice.js` (`createVoiceContext`, `unlockVoiceContext`,
  `resumeContext`) - `compete_controller.js` did not grow.
- **Only a real phone can tell:** whether iOS suspends at once or keeps the page awake, whether a muted camera counts as
  idle for the re-prompt, Control Center / App Switcher (probably no visibilitychange), whether `playback` set 2 s ahead
  really plays the beeps through the switch (and the music ducks only for those seconds), whether the switch of the
  category mid-page glitches a tone, Android Chrome's background microphone, the Android app's tab switch (no
  visibilitychange there - native-chrome.md). Checklist: the research's §"Real-iPhone checklist".
- **Tests:** `tests/online-compete-harness.mjs` (the module: one away beat with the pinned keys, the microphones told,
  a computer's kept, the voice paused on a phone only, the sound resumed and the countdown planned after it, the camera
  rechecked / held for a tap / in the apps by itself, a failed reopen red, the silent switch's windows),
  `tests/online-compete-page-harness.mjs` (the real controller, emulated visibility and track mute: the keepalive beat,
  the 2 s recheck, the calm banner and its tap), `tests/online-compete-video-harness.mjs` (the lounge's and the studio's
  microphones stopped at once, back by themselves or by a tap, an unpublish under way, a studio microphone asked or
  arriving while hidden, a computer's kept, a runtime made hidden, "Tap to hear" held for the resume),
  `tests/online-lounge-panel-harness.mjs` (the held microphone's line and tap), `NestedHasSelectorTest`. The lobby's "Planned start"
  reads two-digit hours (`plannedStartText()`, English in 24 hours: "06:28").

## As built: Stream C (the join link)

- **Organiser:** the "Join link" card on the Online timing page (`templates/online_rounds/_join_link_card.html.twig`,
  data from `OnlineRoundSettingsController::joinLinkCard()`), every button a POST to `online_join_link_settings`
  (`OnlineJoinLinkSettingsController`, `ONLINE_ROUNDS_MANAGE`, stateless CSRF, 303 back to `#online-join-link`):
  `EnableOnlineJoin` (a new token; only on the switch-on itself it offers every online round whose clock allows -
  resent while on = nothing changes), `DisableOnlineJoin` (the token is nulled: the link is dead at once, switching on
  again makes a **new** link - the confirm says so), `RegenerateOnlineJoinLink`, `ChangeOnlineRoundJoining` (this round's
  `join_open` + `join_closes`). The card shows the link, QR (`NameTagQrCode`), Copy, Share on phones and "N joined"
  (`CountOnlineJoiners`: live rows with `source = join_link` or `connected_via = join_link`).
  Since 2026-12-29 the event's Overview has the link too (`templates/online_rounds/_join_link.html.twig`, the same POSTs with a
  `return`): address, Copy, Share, QR code, New link, Turn on / off. Which rounds it offers stays on the Online timing page.
- **Routes:** `online_join_link` `/join/{token}` (locale-free, 302 to the visitor's language) and `online_join_page`
  (`/pripojit/{token}`, `/{en,es,ja,fr,de}/join/{token}`, GET + POST), `competition_join_invite`
  (`/pozvanka-do-tymu/{participantId}`, `/{xx}/team-invite/{participantId}`, signed in). All `no-store`, `noindex`;
  the join page also `Referrer-Policy: same-origin`. Works for a draft (the token is the right; `DraftCanaryTest`
  documents the exemption). A dead link = a 404 page naming nothing.
- **The page** (`OnlineJoinController`, `templates/online_join/`): round chooser = links (`?round=`), "You" for a signed-in
  player / a name for a guest, partner fields per `OnlineJoinPartnerSlots` (pair 1, team `teamSize - 1` with the first
  required, a team without a size 1 shown + "Add teammate" up to 19), a pick per partner from `OnlineJoinCoPuzzlers`
  (signed in only: `GetCoPuzzlers` people minus guests, hidden players and anybody blocked either way - TomSelect when it
  loads), optional pair/team name, country (the player's, else the browser language's region), optional e-mail. Order of
  checks: CSRF, name, e-mail shape, Turnstile (guests only, action `online_join`), then the limiters (`online_join_ip`
  30/10 min, `online_join_event` 1000/10 min, `online_join_email` 5/h) - a mistake never spends the Turnstile token.
  Success = 303 to `?joined=<round>`; a refusal of the form = 422 with the mistake by its field; a refusal of the state
  (link off, round closed, round over, registration closed) = 422 state page. Native: an ordinary page, in
  `NO_PULL_TO_REFRESH_EXACT_ROUTES`, no `#[NotInNativeApp]`.
- **The cookie:** `msp_join` (`OnlineJoinCookie`) = a **guest** joiner's personal-link token (never a signed-in player's:
  a shared computer must not hand their link to the next person), set only for the join page's path
  of this event in every language, Secure, HttpOnly, SameSite=Lax, 60 days. It makes a second round join the same
  participant (`JoinOnlineRound::$knownParticipantToken`, only a live row of the same event) and brings "You're in" back;
  "Not you?" forgets it. A cookie pointing at a row linked to a player (an older cookie, or the guest's row claimed
  later) is ignored by the page and by `JoinOnlineRound` and cleared on the next visit. `OnlineTokenRedactor` / `OnlineTokenSentryScrubber` redact the join token (paths `/join/`,
  `/pripojit/`, the `online_join*` routes) and the cookie's token.
- **`JoinOnlineRound`** (SerializedByLock, `CompetitionParticipantsLock`) checks the link, the round
  (`join_open` + `OnlineJoinWindow`: at start = waiting/scheduled, round end = not ended), the people, then writes:
  the joiner (a signed-in player's live row is reused, else `CompetitionSelfJoin::takeOwnRow(via: JoinLink)` =
  `source self_joined` + `connected_via join_link`; a guest = a new row with `source join_link`), the registration for
  a managed event (a pair/team holds spots or waits together; waitlisted = no link), the joiner's personal link, the
  entry; for a pair/team a `CompetitionTeam`, `claimOnlineCaptain($joinersRow)` (Stream B's rule - the joiner is the
  captain), a row + entry per partner: a typed partner gets a claim token, a pick gets a `CompetitionJoinInvite` +
  notification `CompetitionJoinInvited` + `SendCompetitionJoinInviteEmail` (only with the player's notification
  e-mails on). A pick that was not offered is refused (`pick_not_offered`) - the picker never shows a blocked player, so
  the joiner never learns of a block. An e-mail given = `SendOnlineJoinLinkEmail` after the commit (transactional,
  skipped for a suppressed address).
- **`ParticipantSource::JoinLink` vs `=== SelfJoined`:** a guest's row is `join_link`; every existing `=== SelfJoined`
  check is left as it was, so such a row behaves like an organiser's or imported row (a player who claims it later and
  leaves is unlinked, the row stays on the organiser's list). The sheet labels it "Joined via link";
  `linkedViaText()` names `join_link` ("join link") and `join_invite` ("accepted a team request").
- **Invites:** `AnswerCompetitionJoinInvite` (SerializedByLock): decline = the name stays; accept = refused neutrally
  (`not_available`) on a block either way or when the row is somebody else's meanwhile, else linked
  (`ParticipantLinkMethod::JoinInvite`) after `releaseOtherParticipants(keepRowsInUse: true)`. Security review: a pick
  already entered in the round is refused when joining (`pick_already_in`, by its field); accepting is refused with
  `CompetitionJoinInviteNotAvailable(alreadyInRound: true)` ("You are already in this round") while any other live row of
  the player is entered in the round or on a team at the event; and the release never removes a row entered in any
  round or holding a personal link - it is only unlinked (its entries, team and link stay). The bell row (`GetNotifications` participant-link branch: who picked = `actor`, named even when private, no
  picture, hidden by `notHidden()` when the reader blocks them) and the push (`PushCategory::Events`) lead to the
  invite page.
- **"You're in"** (`OnlineJoinedView`): the personal link (button, QR, Copy), "saved in this browser" (guests),
  "sent to your e-mail", the round's start in its zone + the visitor's own (`event-local-time`), a claim link per typed
  partner (Share/Copy), "Request sent to X" per pick (a declined or never-sent one reads the same), "Linked", and
  "Join another round".
- **Tests:** `JoinOnlineRoundHandlerTest` (switches, guest / signed-in solo, already in, pair with a typed partner +
  captain, pair sizes, team of 4 with a pick accepted, decline, pick not offered, blocked, a team without a size up to
  20, same browser second round, waitlist, closed at start, round end, closed round, regenerated / switched-off link,
  the form's mistakes, both e-mails), `OnlineJoinControllerTest` (redirect, dead link, guest + Turnstile + cookie +
  "You're in" + "Not you?", 422 by field, signed in, the per-address limit, organiser card, 403, invite page and the
  bell → accept), `OnlineTokenRedactorTest`, `OnlineTokenSentryScrubberTest`, `HtmlEscapingCanaryTest`
  (`testOnlineJoinPages` + both e-mails), `DraftCanaryTest` (`testAnOnlineDraftsJoinLinkWorksOnlyByItsToken`), `BlocklistCanaryTest`
  (`testTheJoinLinksPickListAndTeamRequestsKeepTheBlocklist`: the pick list either way, the bell row and the answer page
  after a block), `PrivateProfileCanaryTest` (`testATeamRequestOfAPrivatePlayerCarriesNoIdNorPicture`). The bundled
  path configurations of both shells are regenerated (`BundledPathConfigurationTest`).

## As built: Stream W (wizard Extras row + Get ready rows)

- **Extras row "Online timing"** (`templates/event_wizard/extras.html.twig`, `data-event-wizard-extra="online_timing"`):
  offered by `EventWizardExtrasState::onlineTimingOffered()` = an online event (`EventIsOnline`) with a round that can
  use it (`OnlineTimingAvailability`: not a pick round) and **no** round using it yet. Not a toolkit row (D1: managing
  online timing is `COMPETITION_EDIT`), so it sits above the toolkit heading. An event in person reads nothing more
  (the online rounds are queried only for an online event). Off by default; switched on: "How people take part" =
  `onlineCameraMode` (Simple timer default, Camera on the puzzle with a Beta badge and its one line - the Online timing
  page's `online_rounds.settings.camera_mode.*` words), one line on results (automatic with the simple timer, the review
  with the camera - no control, the Online timing page has it), "Anyone with the link can join" (`onlineJoin`, ticked).
  Already on → a line "Online timing on N rounds · <mode> · join link on" + "Manage" (`online_round_settings` of the
  first online round by start, `_online_timing_line.html.twig`, shared with Review) - never turned off from here.
- **Writes** inside `SaveEventWizardExtras` (step 5, before the displays so a later refusal rolls it back too):
  `$enableOnlineRounds` = `EnableOnlineRound` per offered round (D3/D4 defaults: `none` + `automatic`), with
  `$onlineCameraMode = required` the handler dispatches `UpdateOnlineRoundSettings` per round (`required` + `review`,
  every other setting as the new `OnlineRound` has it), then `$enableOnlineJoin` (`EnableOnlineJoin` opens every round
  whose clock allows - no `ChangeOnlineRoundJoining` needed). Locks: `EnableOnlineRound` takes the composite's own key
  (the participants lock), the other two take none - `moreLockKeys()` unchanged. A refusal (`OnlineTimingNotAvailable`,
  `OnlineCameraModeLocked`, `OnlineRoundNotFound`, `CompetitionRoundNotFound`) = `EventWizardExtraRefused('onlineTiming')`
  → 422 with `event_wizard.extras.online_timing_refused` on the row, nothing written.
- **Review:** `data-event-wizard-review-extra="online_timing"` with the same line.
- **Get ready** (the event's Overview): `OnlineTestRunTip` (order 82, `online_test_run`): the join link is on (a token exists only
  for an online event, an edition by its series - so `is_online` is not asked) and a round uses online timing, until the first online
  round's planned start → "Do a test run" + note (open your own join link on a phone, start "in 10 s", tap Finished, Reset),
  linking that round's stopwatch page (it has "Start in 10 s" and Reset).
  Facts stay **2 statements**: the event statement has `online_join_token`, the rounds statement `uses_online_timing`
  (`EXISTS online_round`).
  Since 2026-12-12 the online event's list drops the hall things (judges suggestion, name tags, stopwatch display) and shows
  one test run only (`StopwatchTestRunTip` yields to `OnlineTestRunTip::applies()`, whose note names "Reveal" for a
  secret puzzle) - creation-wizard.md "Get ready".
  The rows "Join link - share it" and "On the day: start the round in the Control room" are gone since 2026-12-29: the Overview's
  two cards say both (organizer-pages.md "The host's two cards"), "N joined" with them (`GetEventSetupFacts`).
- **Keys (English only, stream T translates):** `event_wizard.extras.online_timing`, `.online_timing_help`,
  `.online_join_help`, `.online_results`, `.online_timing_refused`, `.online_timing_added`, `.online_join_on`;
  `event_wizard.get_ready.online_test_run`, `.online_test_run_note`.
- **Tests:** `EventWizardOnlineTimingTest` (in person no row; off by default writes nothing; one round simple timer +
  join link + Review + "Manage" line; several rounds with the camera and no link, a pick round skipped; several rounds
  simple timer all offered; a refusal writes nothing - camera on a round whose clock runs; checklist rows, copy link,
  joined count, 2 statements; no link = no rows), `OnlineGetReadyItemsTest`. Existing wizard tests unchanged; click
  counts unchanged (the row is off by default).

## As built: loose ends (2026-12-10, after the release)

- **Claims never remove a row that competed online**: `CompetitionSelfJoin::releaseOtherParticipants()` only unlinks a
  row with an `online_entry` (its phone joined a round) in every flow - the claim link (`ClaimParticipantByToken`),
  the claim page (`ParticipantClaims`) and the team request. A plain duplicate self-joined row still goes on a claim
  ("Switch"), as before; the team request keeps its wider rule (entries or a personal link).
- **The compete page's team line** follows the links: the state's `team.everyoneHasLink` (every going member holds a
  personal link, `GetOnlineTeamMembers::members()`) picks "Any of you can open your own link" (`team_one_phone`) or,
  for a join-link team where only the captain has one, "this is your team's only link" (`team_one_phone_only_link`).
- **"When time is up" on the Online timing page** names no photo for the simple timer: the help is neutral, the camera's
  photo line (`unfinished.camera_photo`) is a camera-only row.

## As built: no links from a page view, automatic results entered by nobody (2026-12-12)

Found while writing the organiser's guide.

**No links from a page view.** Opening the Personal links page (also its CSV, its QR sheet and
`GET /internal-api/competitions/{id}/online-links`) used to dispatch `GenerateOnlineTokens` for everybody going without
a link - a GET that wrote, and it also handed links to the partners a joiner typed in, which turned the compete page's
team line from "this is your team's only link" to "any of you can open your own link". Now:
- The four readers use `GetOnlineLinks` directly (the `OnlineLinkList` service is gone) - they never write.
- Links are given **at the write that adds people**: `EnableOnlineRound` (as before), `ApplyParticipantSheetChanges`
  (the sheet and `POST /internal-api/competitions/{id}/participants`) and `ApplyParticipantImport`, through
  `OnlinePersonalLinks::giveMissingIfOnlineTimingIsUsed()` (online event with an online round only; the handler flushes
  first - the query reads the database).
- Promoting from the waitlist gives the links too (`PromoteParticipantFromWaitlistHandler`: the player's own row as
  before, otherwise `giveMissingIfOnlineTimingIsUsed()` after a flush).
- Anybody going still without a link (a new person typed in at the results desk) is counted on the page ("N people who are going have no personal link yet") with **"Create the missing
  links"** (`online_links_generate`, POST + the forms' stateless CSRF token → `GenerateOnlineTokens`, 303 back), next to
  each row's own "Create link".
- **Join-link partners never get a personal link** from `giveMissing()`: one rule `OnlineJoinLinkPartner` (a
  `join_link` row on a team as a member that is not the captain) - SQL in `GetOnlineLinks` (`OnlineLinkRow::$joinLinkPartner`,
  `lacksLink()` false, the row reads "Competes on the team captain's link"), DQL in
  `CompetitionParticipantRepository::goingWithoutOnlineToken()`. An organiser can still give one by hand ("Create link").
- Tests: `OnlineLinksControllerTest::testViewingTheLinksCreatesNoLink` (page, CSV, QR sheet, one card) +
  `testTheMissingLinksAreCreatedWhenTheOrganiserAsks`, `JoinOnlineRoundHandlerTest` (the typed partner keeps no link
  through `GenerateOnlineTokens` and `EnableOnlineRound`, team line unchanged), `OnlineTimingInternalApiTest` (links at
  the add, the GET only reads). Partners who already got a link this way on production keep it (docs/TODO.md).

**Automatic results are entered by nobody.** The results desk's "Entered" column (and the judge's "Saved … by",
the participants sheet, the export, the referees' activity) credited an automatic online result to the organiser who
turned online timing on - the player the write goes through. Now:
- At the source: `OnlineResultConfirmation::record()` sends `RecordRoundResults(enteredAutomatically: true)` for the
  automatic confirmation; `RecordRoundResultsHandler` stores `result_entered_by_id = NULL` (the acting player still
  authorises the write). A reviewer's confirmation and a desk correction are credited to that person, as before.
- Display, old rows included (no data rewrite): one rule `OnlineAutomaticResult` - `online_entry.auto_confirmed_at` set
  (a team's on its captain's row) and either `result_entered_by_id` empty (new rows; every person's write names them)
  or, for older rows, the old automatic actor (`COALESCE(online_round.enabled_by_id, competition.added_by_player_id)`)
  with `result_entered_at` within a minute after `auto_confirmed_at` (a round's sweep reads `now` once, each write
  later). Not a tight timestamp match: the review found the end-of-round sweep drifts past a few seconds. `GetRoundResultEntries`
  nulls `enteredBy` and adds `enteredAutomatically: true` to the entry JSON (only then - every other entry's JSON is
  unchanged); the desk and the judge page show **"Automatic (online)"** (`official_results.entered_automatically`), the
  export writes it, the participants sheet shows the time only, `GetCompetitionReferees` does not count it.
- Tests: `AutoConfirmOnlineFinishHandlerTest` (new row: no "entered by", `enteredAutomatically`; an old row credited to
  the organiser shows automatic until somebody else corrects it).

## As built: "Start timer" where organisers look (2026-12-11)

The first real organiser to try the join link (a national association, 2026-12-11) set up the event and had two phones
joined, then could not find how to start the clock: the stopwatch page was five steps away (⋯ → Online timing → its
"Personal links" page → the round's Settings → Round Stopwatch) and "Start" was written nowhere on the way. Now:

- **Event page** (`official_results/_organiser_round_links.html.twig`, organisers only): a round that uses online timing
  gets a primary **"Start timer"** button (`online_rounds.start_timer`) to `manage_round_stopwatch`, before Results desk
  · Live entry; a round that is over calls it "Round Stopwatch". Asked only on online events (`online` from the
  timeline) through `online_round_tools()` - no statement for guests or offline events, one per event for an organiser.
- **Online timing page** (`online_links`, the ⋯ menu's "Online timing"): each round with online timing has
  **"Start timer"** next to Settings.
- **The participant's page** (`compete_page`), waiting screen: a signed-in visitor who manages the event
  (`COMPETITION_EDIT`, `CompetePageController::organiserStartUrl()`; guests cost no statement) gets
  "You manage this event…" + **"Start timer"** - for an organiser who competes too, or tries their own link.

Same day, not online-specific: the web header's account menu (`.navbar-avatar-toggle + .dropdown-menu`) now scrolls inside itself when it is
taller than the screen - it hangs from the sticky header, so its last item, Log out, could not be reached on phones and
small laptops.

**Since 2026-12-29 "Start timer" opens the control room** (`OnlineRoundStartPage`) in all three places: two
pages could start the same round and only one has the cameras, and hosts could not find it. Opening it starts nothing. Still
the Round Stopwatch: a round that is over ("Round Stopwatch" on the event page) and the test run's tip (Reset). A round in a hall never had this button.

## As built: round ends, keep puzzling, simple-timer review (2026-12-12)

Found while writing the organiser's guide.

- **A round's open end holds the page** (`OnlineAccess::roundWithOpenEnd()`, `OnlineAccessContext::$heldForEnd`).
  Before this fix, "End now" on round 1 of a multi-round event (or round 1's time limit running out) sent a puzzler who
  was still solving straight to round 2. The page's round rule is "live, else the next round not run yet, else the most
  recent", so once round 1 ended, round 2 (waiting) became the page's round at the next state fetch: right away for the
  time limit (the state check 1 s after `endsAtMs`), within a heartbeat for End now (the heartbeat's cached view names
  the new round). The puzzler then saw "You are not entered in this round" and was never asked their pieces, and the
  organiser had to confirm them as unfinished by hand.
  - **When it holds.** No round the participant is entered in is live, another round ended less than `END_HOLD_SECONDS` (15 min) ago, and the
    participant's end there is open: entered (the team's captain row in a pair/team round), phone ready (`readyAt`), the
    round started, no counting Finished tap in the run (taps − undone − continued), no reported pieces, review still
    pending, no official result.
  - **What the page gets.** That round stays the page's round, and the state carries `round.heldForEnd: true` (only
    then, so every other state keeps its keys). The page asks the state again every 5 s (`HELD_POLL_MS`), and the
    heartbeat's cached view of a held link lives 5 s (`OnlineAccessLight::HELD_FOR_END_TTL_SECONDS`).
  - **What releases it.** The pieces answer, a result the organiser enters, a Reset, the 15 minutes passing, or the
    countdown or run of a round they are entered in: their next start is never missed. A live round of others (another
    division) does not release it - there is no start for them to miss (changed 2026-12-16, until then any live round did).
  - **Cost.** A statement or three, only in that window.
  - Tests: `OnlineRoundEndHoldTest`, harness scenario "a round held on its open end".
- **"Keep puzzling" is told to the server** (`finish.button.continued`, `{eventId}` of the tap). The tap stays as
  evidence; the review lists the event as "Not complete - kept puzzling", and its suggestion is unchanged.
  - **Before.** With automatic results the first tap was confirmed 30 s after it, and the puzzler's second tap was
    ignored (the confirmation guard saw the entry as confirmed).
  - **Now** (`OnlineAutoConfirmation`). A continued tap is never confirmed. An automatic confirmation of a tap that was
    later continued is withdrawn at once (2026-12-17, venue.md §4 "As built"); the next counting tap (always a later,
    slower time - nothing to gain) or, without one, the pieces reported at time-up are recorded when they may be.
  - **Never over a person.** This happens only while the official result is exactly what the automatic confirmation
    wrote (it is the `from` of the write, so an organiser's edit meanwhile is a conflict and is left alone) and no
    person confirmed.
  - **Older pages and second devices.** A page that sends no continued event keeps the first tap, as before.
  - Rounds with review confirmation: unchanged, the organiser picks the tap.
  - Tests: `AutoConfirmOnlineFinishHandlerTest` (keep-puzzling cases).
- **Simple-timer rounds show no camera-only UI to the organiser.** `camera` Stimulus value from
  `online_round.cameraMode` on `online-control` and `online-review`:
  - the control room drops the "camera off" count, the camera chip and the "No photo yet" photo box of every tile;
  - the review hides the evidence pane (frames + photo, "No frames were recorded…") and keeps the moment and Confirm.
- **Get ready "Do a test run"** now says that the test tap becomes a real result and gives the clean-up order:
  - first, on the results desk, set the test result to "No result";
  - then Reset the stopwatch;
  - then remove the test entry.

  Reset keeps refusing while the round has results (`RoundStopwatchRefusal::ResultsConfirmed`). It does not clear them
  itself, because one click on a real round would wipe every automatic result. The refusal already says where to clear
  them.

## As built: End now on every phone at once, earlier runs in the review, page polish (2026-12-12)

Found while screenshotting the organiser's guide.

- **"End now" reaches the phones by the push.** The control room's End now (JSON) publishes the ended clock on
  `/round-stopwatch/{roundId}` after the commit (`AbstractRoundStopwatchController` → `RoundStopwatchLiveUpdates`), the
  same topic every participant's state subscription lists, and the page stops the clock on it at once
  (`adoptRoundClock()` + `deriveView()`: any stop ends the round, even the rounded-up second the phone has not reached).
  - **Why the guide's phone was ~7 s late.** That phone had no live Mercure stream (the dev hub's `cors_origins` /
    public URL did not match the page's origin), so the end came the fallback way: the heartbeat's state hash every 15 s
    (the round hash cached ≤ 2 s), then a state fetch - 0-17 s, ~8 s on average. Production logged no failed publish.
  - *(2026-12-16: before a start every phone beats every 3 s and the answer carries the clock -
    [start-precision.md](start-precision.md).)*
  - **The fallback is now faster** (`round_state.js heartbeatEveryMs()`): while the round counts down or runs and the
    stream is not live (`OfficialResultsEvents.isLive()`), the page beats every 5 s instead of 15 s (light: Redis, no
    Postgres; 95 phones without a stream = ~19 heartbeats/s). With the stream up nothing changes. The heartbeat's key set
    is unchanged.
  - Tests: `RoundStopwatchActionsTest::testEndNowOfAnOnlineRoundIsPushedToEveryPhone`, harness scenarios "End now
    pushed…" and "the heartbeat beats every 5 s…" (`tests/online-round-state-harness.mjs`).
- **The review keeps earlier runs apart** (`OnlineEarlierRuns`). A Reset stores no moment, and the evidence stays (it is
  evidence), so the boundary comes from the events: `countdown.seen` / `start.seen` of another start, and run moments
  (taps, undo, keep puzzling, candidates, time's-up pieces) before the current start. Everything up to the last such
  moment is marked `earlierRun` on the detail's `events` and `media`; a countdown called off before GO marks only its own
  `countdown.seen` (the set-up before it stays this run's). Set-up done after it (a phone readied again after the
  Reset) is this run's. The timeline shows the earlier ones first in a closed group "Before a Reset or a called-off
  start: N moments", with clock times; the unfinished panel's reported pieces and end photo ignore them. Taps before the
  start were already listed as `before_start` and never count. Tests: `OnlineEarlierRunsTest`,
  `OnlineReviewControllerTest::testTheMomentsOfARunBeforeAResetAreMarkedApart`, review harness.
- **Camera words only with the camera.** The Online timing page's personal links intro (`online_rounds.links.intro_simple`
  unless a round of the event films the puzzle). The control room has no intro since 2026-12-21 (host quick wins:
  "Start in 10 s" on the first screen).
- **Back = the breadcrumb's parent**: Online timing → the event, Online timing settings → Online timing
  (`OnlineTimingMenusTest::testBackGoesToTheBreadcrumbsParent`).
- **"Start in 10 s" is green** (`btn-success`) on the Round Stopwatch as in the control room - every start button is.

## As built: every round of the event reaches every phone (2026-12-15)

An event with an individual round in the morning and a pairs round in the afternoon: a personal link's page shows **one**
round (`OnlineAccess`: live, else next, else the most recent) and used to follow only that round's stopwatch topic.

- **What was wrong.** A puzzler whose page was on another round than their own - "You are not entered in this round", or a
  round that had ended - was not told of their round's start. A page without an entry sends no heartbeat, so only the
  one-minute poll was left. Measured on the sandbox (Chromium as the phone, a pairs-only puzzler, the page on the solo
  round, "Start in 10 s" of the pairs round): the phone learned 31-51 s after the click, 21-41 s after GO.
- **Now.** The state's subscription lists the stopwatch topic of every round of the event with online timing, the shown
  round's first (`OfficialResultsSubscription::forOnlineParticipantOfEvent()`, the ids from `OnlineAccess` - no extra
  statement). An event with one round gets exactly what it got before.
  - All rounds, not only the entered ones: the page's round is picked by every round's clock, a person can be entered
    while their page is open, and the topics are public: a clock, and two messages saying only that
    settings or a puzzle changed.
  - A clock push of another round (start, schedule, cancel, End now, Reset) → the page fetches its state, spread over
    1 s; only a state read at the push or later counts (`round_state.js` `pushAction()`, `state_catch_up.js`), so a fetch
    already under way or a failed one is followed by another, with growing pauses.
  - The shown round is reset or called off, or ends while another round is already live (or on a page without an entry):
    the state is fetched too (`needsNewerState()`). Any other end leaves the page on its "recorded" screen with the undo.
  - The state is fetched once the first stream is open: a start pushed between the page's render and that moment counts.
  - Another round's `online.settings` / `online.puzzle` messages are ignored.
  - **One stream.** The topics stay the same when the page moves to another round, so the stream stays open
    (`sameTopics()`); only a round that got online timing meanwhile opens a new one.
- **The names follow.** The bar, the welcome screen (round, pair/team, its members) and "You are not entered in this round"
  are painted from the state (`compete_flow.js` `pageNames()`); they kept the round the page was loaded with. "Start timer"
  and the watch link follow too, the results link hides on another round, the pieces answer starts empty.
- **The photo notice is asked again for a pair/team round** (2026-12-16, camera rounds only). What a person agreed to for
  themselves in a solo round does not count for their table: the welcome screen comes back once per pair/team round, with
  "you agree for everyone at your table" and an unticked box (`compete_flow.js` `photosAgreed()`). The answer is kept
  with the round's set-up on the device (`teamConsent`, the team's id), so a reload does not ask twice; somebody moved
  to another pair in the round is asked for that table. The report of a photo already taken never waits for the welcome
  (`recordingAllowed()`): a solo round's photo may finish uploading while the pairs round asks. Agreeing for a team covers the
  person's own solo rounds. A device that was already ready in that round before this change is not asked mid-round. The
  simple timer takes no photos and still asks nothing.
- **Presence follows.** The heartbeat's cached view of a link (60 s) named the round before, so a phone that had moved was
  missing in the new round's control room for up to a minute and fetched its state with every beat. A state read with
  another round now drops that view (`OnlineAccessLight::roundIs()`).
- **Limits.** A page that was open before another round got online timing follows that round only after its next state
  fetch. Scheduling the next round of theirs releases a held "time's up" question (`isLive()` includes a scheduled
  start), now within a second instead of five.
- **Two rounds live at once** (2026-12-16, Jan): the page shows the one the person is entered in, whichever started first -
  a countdown of their own round beats a running round of others. Entered in both: the earlier start. Entered in neither:
  the earlier start, with "You are not entered in this round" - since 2026-12-17 only for who has no online round at the
  event at all (next points). In a pair/team round, entered means in a pair/team.
- **Their own next round comes first** (2026-12-17, the online venue): while nothing of theirs is live, the page is about
  the participant's own next round that has not run, also while a round of others runs or is next
  (`OnlineAccess::nextOfTheirs()`). So they can get ready for it any time, and who gave the morning round to a substitute
  reads "You are in Evening final, <time>" instead of "You are not entered in this round".
- **Then their own last round** (2026-12-17): with none of theirs live or still to come, the page stays about the
  participant's own most recent round - its end, its result -, also while a round of others runs, counts down or is next
  (`OnlineAccess::mostRecentOfTheirs()`). Who was only in the morning round is never told "You are not entered" in the
  evening one. Entered in a later round meanwhile: the next heartbeat names it and the page moves on. Only who is entered in no online round of the
  event sees the rounds of others, as before. "Watch the studio" is on the second screen only, which nobody saw
  while not entered (`compete_flow.js`), so nothing is lost there. The held "time's up" question works as before (`heldForEnd`, at most 15 min).
- **Not changed.** Without a live stream a page without an entry still asks once a minute.
- Tests: `OnlineAccessTest` and `OnlineRoundEndHoldTest` (which round), `OnlineEventRoundsPushTest`, `OfficialResultsSubscriptionTest`, `tests/online-round-state-harness.mjs`
  ("a push of another round…", "a fetch under way…", "the shown round ends…", "catching up…", "one stream while…").
