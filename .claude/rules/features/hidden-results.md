---
paths:
  - "src/**/*HiddenResult*"
  - "src/**/*HiddenUntil*"
  - "src/**/*HiddenReleaseMoment*"
  - "templates/hidden_results/**"
  - "assets/controllers/hidden_until_controller.js"
  - "tests/HiddenResults/**"
  - "docs/features/hidden-results.md"
---

# Hidden results ("Don't show this result yet")

Design of record: `docs/features/hidden-results.md` (§15 = as built P1, §16 = as built P2, §8 = as built P3, §17 = as
built P4). P1 (web) built 2026-12-11, P2 (API v1), P3 (secret puzzles) and P4 (owner polish) 2026-12-12.

- **The model:** a hidden result is **no result** until its moment - a `hidden_result` row (versioned JSON payload
  `Value\HiddenResultPayload`, `v: 1`; id = the add form's `time_id` = the future result's id), its photos in
  `private/hidden-results/<playerId>/<id>/<n>`. Every read path stays untouched. **Only the files listed in
  `HiddenResultCoverageTest` may read the table** (owner block, export, due ids, profile EXISTS, notifications,
  deletion count, `IsPuzzleInUse`); `HiddenResultCanaryTest` renders the public surfaces - a new surface listing results
  goes there.
- **Never touch the add path for it:** `AddPuzzleSolvingTime` / `AddUnfinishedPuzzleSolvingTime` / `AddPuzzleTracking`,
  their handlers and `PuzzleAddFormType` are unchanged; the release dispatches them as they are. A new field of an add
  message must go into the payload (`HiddenResultPayloadParityTest` fails until it does - think about `VERSION`).
- **Save (form):** plain `hidden_until[…]` inputs (`_add_form_field.html.twig` + `hidden_until_controller.js`), checked
  by `AddFormHiddenUntil::check()` **before any dispatch** (moment ≤ 90 days and ≥ 1 min ahead, a pickable round via
  `GetHiddenUntilRounds`, ≤ 20 waiting rows, one waiting first try per puzzle, PPM < 100) - refusal = 422, nothing saved,
  no new puzzle. **Fails closed** (`could_not_check`). Collection mode ignores it. "When an event starts" = a Tom Select
  of the event picker's cards (`CompetitionChoicesBuilder::roundOption()`, endpoint `options`/`optgroups`, plain select
  as the fallback; §15 "The round picker looks like the event picker"). `SaveHiddenResultHandler` checks it
  all again, copies photos (one of 2-5 that cannot be read is left out, counted and told), finishes a stopwatch now, queues the release.
- **Release:** `ReleaseHiddenResultWhenDue` (async + `DelayStamp`, queued on save / Change time / not-first-try) = the
  precision path - follows a round moved later, drops stale messages; `myspeedpuzzling:release-hidden-results` every
  15 min (lily `4-59/15`) = the safety net (worst case 15 min late). `ReleaseHiddenResult` (sync, outside the transaction):
  the normal add with the stored id, `SolvingTimeAlreadySaved` = success, extras replayed (custom values, photos 2-5,
  "Show to others"), row + objects gone, bell `HiddenResultShown`. Secret puzzle → keeps waiting (P3 below); first try taken →
  `needs_attention` + `HiddenResultNeedsAttention` (one tap "Show it as not a first try"); a final refusal listed in
  `PERMANENT_REFUSALS` → `needs_attention`; anything else → waits (warning). Before the add: unreadable payload →
  `needs_attention`; the id in `solving_time_graveyard` (deleted since) → row goes, nothing re-added; a kept photo that
  can not be read → waits (never shown without it); only copies handed over are deleted.
- **Owner:** "Hidden for now" on the own profile (`#hidden-results`, loaded only when `PlayerProfile::$hasHiddenResults`),
  badge "Hidden until …" (`hidden_until_moment()`), Show now / Change time / Delete (tracker only, POST + stateless
  CSRF `hidden_results`, 303 back to `?return=` or the block; others 404; Show now + Delete confirm); registered co-puzzlers read-only (a puzzle kept secret from them = no
  name, brand or picture). Own stats count from the release.
- **Words:** "Don't show this result yet", "Hidden until …" - never "delayed", never "suspicious". All 6 locales
  (`hidden_results.*`).
- **Lifecycle:** player deletion cascades + `DeletePlayerStoredFilesHandler` lists the prefix; data download section
  `hidden_results`; puzzle merge moves rows (`hiddenResults` in the audit, revert moves back).
- **Kill switch** `HIDDEN_RESULTS` (feature_flags.md): 0 = no field (a stale page asking to hide = 422, never a public
  save); the block, actions and both release paths keep working.
- **API v1 (P2, §16):** `hidden_until` (ISO 8601 with an offset - `Value\ApiHiddenUntil`, strict) or
  `hidden_until_round_id` on `POST /me/solving-times`; without them the create is untouched (answer keys pinned). With
  one: `ApiHiddenResultCheck` (moment + the public save's refusals, read-only, same parts as the add handlers) **before**
  `SaveHiddenResult` with `HiddenResultPayload::fromAddMessage()` = the add message the public save would send (parity
  test round-trips it through `ReleaseHiddenResultHandler::addMessage()`); zone kept = the owner's own, else UTC; 201
  built from the row. `GET/PATCH/DELETE /api/v1/me/hidden-results[/{id}]` reuse `GetHiddenResults::forPlayer()` and the
  P1 messages (co-puzzler rows read-only, `is_owner: false`; PATCH/DELETE tracker only, others 404). Scope =
  `solving-times:write` (no `results:write`); the list also `results:read`. Kill switch off = the create's fields 422,
  management keeps working. A secret puzzle: saved hidden for its organisers like the website (`assertPuzzleUsableBy`,
  404 for others); the list's `waits_for_reveal` / `reveals_at` never on a masked row.
- **Secret round puzzles (P3, §8):** a player who sees the puzzle before its reveal (`SecretPuzzleAccess`: admins, its
  adder, the competition's maintainers) saves it hidden - the add form's notice is the offer
  (`secret_puzzle.save_hidden_until_reveal`), a submit with the switch skips the puzzle refusal, `SaveHiddenResultHandler`
  uses `assertPuzzleUsableBy()` (anybody else `PuzzleNotFound`); the add handlers still refuse everybody. An online round's result
  to the profile (`AddOnlineResultToProfileHandler`) is the second way in: `SaveHiddenResult::$onlineRoundId` makes the
  handler skip that check only when `GetOnlineProfileFacts::hasConfirmedOnlineResult()` finds the player's confirmed
  online result with that puzzle in that round (online-competitions.md). **Any valid
  moment is kept as chosen - shown at the later of it and the reveal**, enforced only at the release (never refused,
  never stored raised: reveals move, a round's start is before its automatic reveal). Owner told by one rule,
  `HiddenUntil::waitsForReveal()` + `SecretPuzzleAccess` (flash `saved_reveal`, badge `until_reveal`, never computed
  elsewhere). Release: `waitsForReveal()` before the photos are read → `WaitingForReveal` (quiet: no bell, no log);
  `ReleaseHiddenResultWhenDueHandler` alone chains one message per delayed message for a stored reveal + 1 s; manual / stopwatch / an
  earlier "Reveal now" = the sweep (≤ 15 min). Block: `secretStateAmongFor()` - seen = named + reveal badge, hidden from
  the viewer = masked without the reveal moment. A puzzle typed as new stays secret with its result (P5 below).
- **P4 (§17):** "My attempts" on the puzzle page - `PuzzleTimes::$myHiddenAttempts` (`_attempt_row.html.twig`, every
  tab, outside the attempts count), read only when `PlayerProfile::$hasHiddenResults`, then one statement
  `GetHiddenResults::ofPuzzleFor()` (puzzle_id index; no row while the puzzle is secret - `PuzzleSecrecy`, also for its organisers: P3 rows wait in the block);
  "Would be #N of M" / "Your best time stays faster" from the leaderboard rows already loaded (before the viewer's
  filters, no statement); tracker = Edit, Change time, Show now, Delete - all back to the puzzle page (`?return=`,
  `HiddenResultReturn`, `ReturnUrl`-validated, else the block), co-puzzler read-only. **Delete and Show now always ask
  first** (`data-turbo-confirm`, Delete with `data-native-confirm-style="destructive"`), row and block alike. **Edit** = page
  `hidden_result_edit` (own small form, tracker only, others 404) → `EditHiddenResult` (locked like the save) →
  `ApiHiddenResultCheck::assertSavable()` on the rebuilt add message + a waiting first try among the other rows →
  `HiddenResult::changeValues()` (a secret puzzle: `assertPuzzleUsableBy` like the save); stale pace / duplicate / first-try answers dropped, moment + status kept; 422 on a
  refusal, 303 to the block. API PATCH = moment only (TODO).
- **P5 (§18) - a new puzzle stays secret with its result:** the add form sends `AddPuzzle::$keepSecret` with the switch
  on (secret file name + both hide dates in the insert = `PuzzleSecrecy`, only its adder sees it; orphan date = 90 days
  + 1); `SaveHiddenResult::$keepsPuzzleSecret` → `hidden_result.keeps_puzzle_secret` (ownership stored, never inferred)
  + the far-future dates; can't = 422 `puzzle_not_secret`. Release: photos read → `RevealPuzzleOfHiddenResult` (only its
  own dates, round re-sync, the flag stays until the row goes; a second row of the adder shown first takes it over) →
  add; any outcome but shown or an exception → `KeepPuzzleOfHiddenResultSecret`. Delete / account deletion: heir = the
  player's earliest other waiting row, else `letGoOfPuzzleSecrecy()` = max(moment, created + 90 d). A corrected resend
  keeps it secret (switch on) or makes it public (switch off). Owner block / API never read it as "waits for the
  reveal". Brands stay public. Guards: `HiddenResultNewPuzzleSecretTest`, `…FlowsTest`.
