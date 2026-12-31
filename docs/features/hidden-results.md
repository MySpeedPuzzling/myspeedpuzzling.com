# Hidden results (a result hidden until a set time)

Status: **P1 built** (web, 2026-12-11; branch `feature/hidden-results`), **P2 built** (API v1, 2026-12-12; branch
`feature/hidden-results-api`), **P3 built** (secret puzzles, 2026-12-12; branch `feature/hidden-results-secret` - §8 is
its as-built record), **P4 built** (owner polish, 2026-12-12; branch `feature/hidden-results-polish`). Jan decided D1-D7
on 2026-12-11, all as recommended. §1-§14 are the plan; **§15 "As built (P1)", §16 "As built (P2)" and §17 "As built
(P4)" are the record where they differ** (timing, sweep, first try, names, the API's wire names and scope, the "My
attempts" row). In code the feature is called **hidden
result** (`hidden_result` table, `HiddenResult*` classes), never "delayed" in anything a person reads.

## 1. Goal and motivation

An organiser tests the competition puzzle days before the event. They want to track that solve like any other, but a
visible time is a spoiler: other players see which puzzle they solved and how hard it is, and can guess it is the
competition puzzle. So they skip tracking, or add the result by hand after the start.

**Goal:** the add form (and API v1) can save a result that **only its owner sees** until a moment the owner picks:
- **a time they choose**: date + time + time zone, or
- **when an event starts**: the start of a competition round.

At that moment the result appears everywhere as if it had just been added: leaderboards, feed, followers, badges, XP,
stats. Until then nobody else can tell it exists. The owner sees it with a badge "Hidden until Sat 14 Dec, 10:00".

**Optional:** the field is off by default. Leaving it off saves the result exactly as today, through the same code.

## 2. The model: the result does not exist until it is released

### Two ways to build it

| | A: `hidden_until` column on `puzzle_solving_time` | **B: a waiting row in its own table, saved at release** |
|---|---|---|
| Read side | 257 files read `puzzle_solving_time`. Each needs a filter or a written reason (like `SuspiciousTimeQueryCoverageTest` today) | **No change.** The result is not in the table until release |
| Leak risk | Any missed statement, snapshot, cache or derived table leaks it | None by construction. Only owner surfaces read the new table, guarded by a coverage test |
| Derived data | `PuzzleSolved` fires in the entity constructor: feed_event, follower push, notifications, stats, intelligence, badges, XP, wishlist. Each must skip at save and catch up at release | **Free.** Release runs the normal `AddPuzzleSolvingTime`, so every side effect happens at release |
| Performance | An extra condition in ~250 statements, partial indexes rebuilt | Zero on read paths. One tiny statement a minute for the sweep |
| Add-form handlers | `AddPuzzleSolvingTimeHandler` + unfinished twin + edit handlers change | **Untouched** (the "add form must never break" rule) |
| Owner experience | The result sits in their own lists and stats with a badge | Shown in a "Hidden for now" block (+ "My attempts" later). Counts in their stats only from release |
| Costs | | Photos need a durable private home. Release can fail (first try taken meanwhile), and the owner must be told |

**Recommendation: B.** The suspicious-times precedent does not fit: a result that needs verification is still shown
to others on the owner's profile, and a delayed one must not be. The `SecretPuzzleAccess` docblock already sets the
precedent for B: a stopwatch on a secret puzzle is "the organiser's own, no stored record anybody else sees, and its time
is saved only after the reveal". A delayed result is the same idea.

Only one thing would flip it to A: wanting the hidden result in the owner's own stats, personal best and "solved"
status before release (decision D1).

### Table `hidden_result`

| Column | Meaning |
|---|---|
| `id` uuid | **The future `puzzle_solving_time.id`** (the form's hidden `time_id`, UUIDv7). Release saves with it, so a resend or a retry answers `SolvingTimeAlreadySaved` |
| `player_id` FK player, cascade | The tracker: the only one who manages it |
| `puzzle_id` FK puzzle | A real FK. A merge repoints it (line in `PuzzleMergeForeignKeyCoverageTest`). `IsPuzzleInUse` counts it, so a puzzle with a waiting result is not deleted |
| `member_player_ids` jsonb | Registered co-puzzlers, for their read-only view (D2). GIN index, or a tiny side table |
| `kind` | `finished` / `unfinished` / `relax` |
| `payload` jsonb, **versioned** (`v: 1`) | Explicit fields of the add message: seconds, `finished_at` (day), first try, unboxed, comment, group players, team name, competition/round/series link, `firstTryResolution`, `duplicateConfirmed`, `paceConfirmedExpectedSeconds`, pieces placed, time limit, photo metadata, custom field values, photo keys, "show photos to others". **Never a serialised PHP message**: it must survive weeks of deploys |
| `release_at` timestamptz | The chosen instant (UTC), or the round's start when it was picked (a fallback if the round is deleted) |
| `release_round_id` FK competition_round, `ON DELETE SET NULL` | "When an event starts". **Live:** the sweep joins `starts_at`, so moving the round moves the release |
| `timezone` | The zone the time was typed in (display + Change time form). Null for a round anchor |
| `status` | `waiting` / `needs_attention` (release refused, the owner was told) |
| `failure` | The reason code of the last refusal |
| `created_at` | |

Partial index `(release_at) WHERE status = 'waiting'` plus `(player_id)`. The table stays small: tens of rows, at most a
few hundred.

## 3. Saving a hidden result (web form)

`PuzzleAddController` keeps every check it runs today, in the same order: unfinished rules, first try, duplicate, pace
check, secret puzzle, a new puzzle created in Step 1. **Only the dispatch differs.** With the toggle on, it dispatches
`SaveHiddenResult` instead of `AddPuzzleSolvingTime` / `AddUnfinishedPuzzleSolvingTime`. The relax path is the same.

`SaveHiddenResultHandler`:
- **Checks the release time:** a set time at least 1 minute ahead and at most the maximum delay (D4). A round must start
  in the future and be one the player may see (`IsCompetitionPubliclyVisible`, or an organiser's own draft through
  `GetCompetitionPermissions`).
- **Idempotent:** a resent form with the same `time_id` answers the waiting row ("already saved").
- **Photos:** copies the cover and photos 2-5 from the PhotoStash (expires after 24 h) to a durable owner-only key
  `private/hidden-results/<player>/<id>/<n>.jpg`. Same convention as `private/copies/`: never a public URL, the owner
  previews through a presigned GET like `CopyPhotoUrls`. Every file pruner and `GetStoredFileReferences` learns the
  prefix so the files are not deleted as orphans. One of photos 2-5 that cannot be read is left out, and the player is
  told (`hidden_results.flash.photos_not_saved`).
- **Stopwatch:** a stopwatch save finishes the stopwatch **now**, not at release.
- **Custom fields and photos 2-5:** the controller's "after the result, never throws" steps (`AddFormCustomFields`,
  `ResultPhotosForm`) are stored into the payload instead of written, and replayed at release (§5).
- Redirects to the own profile with the flash "Saved. Only you can see it until Sat 14 Dec, 10:00 (Prague time)."

Checks that must also see waiting rows (the player's own or their group's data, so nothing leaks):
- **First try:** `GetFirstTryTimes` / `FirstTryAssessor` count a waiting first try as held. Otherwise two first tries
  are saved and the second fails at release. The "people hidden from the player" rule still applies.
- **Duplicates ("saved twice"):** the same time on the same day as a waiting row gets the existing confirm.

**Out of scope for good:** hiding a result that is already public. Its feed row, push and notifications are already out,
so hiding it would un-spoil nothing. The edit form gets no toggle. The way to do it is delete and add again.

## 4. API v1 (requested)

**As built: §16** - the wire names are snake_case (`hidden_until`, `hidden_until_round_id`, `release_now`) like every
other field of API v1, and the write scope is the existing `solving-times:write` (there is no `results:write`).

- **Create** (`CreateSolvingTimeInput` / `CreateSolvingTimeProcessor`): two optional fields.
  - `hiddenUntil`: ISO 8601 **with an offset** (`2026-12-14T10:00:00+01:00`). Without an offset it is a 422: the API
    never guesses a zone.
  - `hiddenUntilRoundId`: an alternative anchor. Giving both is a 422.
  - Absent = saved at once, exactly as today.
  - With either field: 201, the same `SolvingTimeResponse` plus `hiddenUntil` / `hiddenUntilRoundId` (additive, camelCase).
    The `id` is the id the result will have.
  - All the API's checks (first try → `FirstTryConflictResponse`, unfinished, ids 404/422) run before the row is saved,
    as for the form.
- **Manage** (scope `results:write`; the list also accepts `results:read`):
  - `GET /api/v1/me/hidden-results`: the owner's waiting rows (status, reason, release time)
  - `PATCH /api/v1/me/hidden-results/{id}`: change `hiddenUntil` / `hiddenUntilRoundId`, or `{"releaseNow": true}`
  - `DELETE /api/v1/me/hidden-results/{id}`
- **Sync:** a waiting row is not a result, so it is not in `my results` and its deletion writes no tombstone. At
  release it appears in `my results` with the id the client already knows.
- Updated: OpenAPI descriptions, `.claude/rules/api.md`, API usage statistics (new operations).

## 5. Release

**As built (§15):** a delayed message per row is the precision path; `myspeedpuzzling:release-hidden-results` is the
safety net **every 15 minutes** (not every minute as first planned). The cron goes into the lily.srv repo
(`apps/myspeedpuzzling/cron.d`). One statement:

```sql
SELECT d.id FROM hidden_result d LEFT JOIN competition_round r ON r.id = d.release_round_id
WHERE d.status = 'waiting' AND COALESCE(r.starts_at, d.release_at) <= now()
```

Each due row → `ReleaseHiddenResult(id)`. "Show now" sends the same message straight away.

`ReleaseHiddenResultHandler` (`HandledOutsideTransaction`: it only reads, then dispatches messages that each have their
own transaction):
1. Rebuilds `AddPuzzleSolvingTime` / `AddUnfinishedPuzzleSolvingTime` from the payload (cover photo = a temp
   `UploadedFile` read from the private key, as `copyOf()` does) and dispatches it with the stored id. The handler
   takes the player from `userId` and `trackedAt` from the clock (checked), so no session is needed.
2. `SolvingTimeAlreadySaved` = **success**: a retry, or "Show now" racing the sweep.
3. Replays the extras: custom field values, photos 2-5 (`StoreResultPhotos` → `ArrangeResultPhotos`, deterministic
   paths, so a replay is safe), the "show photos to others" switch.
4. Deletes the row and its private objects.

Refusals at release:

| Refused because | What happens |
|---|---|
| Puzzle still secret (`PuzzleNotRevealedYet`) | **Wait** (§8 as built: checked before the add, shown right after the reveal) |
| First try already held (`FirstTryAlreadyTaken`) | `needs_attention` + bell notification. One tap: "Show it as not a first try" |
| Co-puzzler no longer possible, puzzle gone, a link refused | `needs_attention` + notification: "Change" or "Delete" |
| A transient error (DB, storage) | Stays `waiting`, logged as warning. The next minute retries |
| The linked event round was deleted | Released without that link, as the add handler already drops an unresolvable link |

**Side effects at release** (all `PuzzleSolved` listeners, unchanged): follower push, notifications to group members,
`feed_event`, puzzle statistics, puzzle intelligence, wishlist removal, duplicate detection, badges, XP, and the
time-verification scan the next time it runs. **`tracked_at` = release time**, so "recently added", the Home feed, Times
board snapshot freshness and caches treat it as new without any change. `finished_at` stays the solve day. A result
"solved 1 Dec" appearing on 14 Dec is honest.

The owner gets a bell notification "Your result for X is now shown" (D5).

## 6. What the owner sees

- **Own profile, results section:** a "Hidden for now" block at the top, only for the viewer themselves. Each row looks
  like a result row (puzzle, time, day, pair/team), with the badge **"Hidden until Sat 14 Dec, 10:00"** (or "…until
  Prague Open starts, Sat 14 Dec, 10:00") in the viewer's own zone. Actions: **Show now** as the row's
  one button (a refused first try: "Show it as not a first try"), **Change time**, **Edit** and **Delete** in its ⋯.
  A `needs_attention` row says why and offers the fix.
- **Co-puzzlers** (D2): the same row in their own block, read-only, "Added by Jan, hidden until …".
- **An event's published results:** the viewer's own row says "Hidden for now" and leads to the block, in the place of
  "Add to my profile" - adding the time there would save the same solve twice (official-results.md "Add to my profile").
- **Not counted yet:** a line in the block says "It counts in your stats from then." (D1)
- **Later phase (built in P4, §17):** "My attempts" on the puzzle page as a row of its own (like `relax` /
  `unfinished`), so the organiser sees where the time would stand. Editing a waiting result's values.

**Gate, so nobody else pays a statement:** the signed-in player's profile row (`GetPlayerProfile::byUserId()`, already
loaded per request) gets an `EXISTS` over the `player_id` index. The block (and later the puzzle-page row) is read only
when it is true. A page with a `*QueryBudgetTest` stays at its pinned count for everyone without a waiting row.

## 7. The form field

Placed after the date, collapsed by default:

> ☐ **Don't show this result yet**
> *Only you see it until then. Handy when you test a competition puzzle before the event.*

On:
- A two-way choice: **When an event starts** | **At a set time**.
  - Preselected: **"At a set time"**, always, with the date empty; Save with the chosen mode's field empty is stopped with "Choose when to show it" under it (Jan
    2026-12-12: switching on must never pick a mode or a round for the player - the first build preselected an
    organiser's first upcoming round).
- **When an event starts:** a native `<select>` of upcoming rounds within the maximum delay, with an `<optgroup>` per
  event. Each option shows the start in the event's zone: "Prague Open · Round 1 · Sat 14 Dec, 10:00 (Prague)". It
  lists public events plus the player's own organised drafts. It is **not** linked to the event: the organiser did not
  compete. That stays the form's separate event field.
- **At a set time:** a flatpickr date + time picker like the form's "Date completed" (`date-picker`, `enableTime`,
  24 h, `minDate` today, `maxDate` = the maximum delay; the native `datetime-local` picker was poor on desktop - Jan
  2026-12-12; the posted value keeps the `Y-m-d\TH:i` format) and a time zone, defaulting
  to `player.timezone`, else the browser's (`browser_timezone.js`). It is shown as a quiet "Time zone: Prague ·
  change" link that opens a select of `TimezoneIdentifier` zones. When the chosen zone differs from the browser's, it
  adds "= 04:00 your time". The server turns local time + zone into UTC. DST gaps or overlaps use PHP's rule and are
  shown back in the flash.
- Off, or hidden by the kill switch: the inputs are disabled, nothing is sent, and the save is the same as today.

**Time zones:** round starts are stored as UTC instants with the round's zone (`RoundTimezone`): all 846 production
rounds have one. So the round option has no zone question. Only the set time needs the zone input.

**Per platform** (field-level, no new screens):
- **Web:** flatpickr (as every date field of the site, `disableMobile`), a plain select.
- **iOS app:** flatpickr like the form's other date field; the `<select>`s open the native menu in WKWebView (HIG: native
  pickers). The waiting row's actions use the shell's existing result-row action sheet.
- **Android app:** flatpickr like the form's other date field, the select dialog from the WebView (Material 3). System
  Back closes the select first. The row's actions use the existing bottom sheet.
- **All platforms:** after release the block must not show from a cached page. The own profile is dynamic, so check
  `.claude/rules/service-worker.md` and the shells' snapshot cache when building.

## 8. Secret competition puzzles (P3, built 2026-12-12)

Before P3 a secret round puzzle refused every time until its reveal, organisers included (`SecretPuzzleAccess`;
`timesAfterReveal` notice on the form). That is exactly the organiser-testing case, and B fits it.

**As built:**
- **Who:** a player who may see the puzzle before its reveal - whatever `SecretPuzzleAccess` says (admins, whoever added
  it, maintainers of a competition with the puzzle in a round). `SaveHiddenResultHandler` uses
  `assertPuzzleUsableBy()` instead of `assertPuzzleWritableBy()`: same scope, so anybody else still gets
  `PuzzleNotFound` and never learns the puzzle exists. The add handlers (`AddPuzzleSolvingTime` & co.) are untouched -
  the normal add still refuses everybody with `PuzzleNotRevealedYet`.
- **The form** (`PuzzleAddController`, also `/save-stopwatch/{id}`): with the kill switch on, the up-front notice is the
  offer (`secret_puzzle.save_hidden_until_reveal[_manual]`: "…you can save your result now with “Don't show this result
  yet”, and it's shown once the puzzle is revealed"). A submit **with** the switch on (not Collection) skips the puzzle
  field's refusal and goes to `handleHidden()`; without it the refusal is exactly as before (422, "…you can add it after
  the reveal", everything kept). The stopwatch page keeps its "save times after the reveal" notice (it has no switch).
  `hidden_until_controller.js` and `_add_form_field.html.twig` are untouched.
- **The moment - "no earlier than the reveal" is kept at the release, never stored:** any moment the form accepts (a set
  time, a round) is kept exactly as chosen; nothing is refused or rewritten because of the reveal. The row is shown at
  the **later** of its moment and the reveal, because the release's add refuses before the reveal. Why not refuse an
  earlier moment: "When <round> starts" for the puzzle's own round is always earlier than its automatic reveal (start +
  `reveal_delay_minutes`, 10 by default - 948 of 968 production reveals), so refusing would refuse the main use. Why not
  store a raised moment: reveals move (an automatic one follows its round, a scheduled one can be changed, "Reveal now",
  a stopwatch start or its withdrawal), a stored copy goes stale either way, and a round anchor reads the round, not
  `release_at`. The same rule holds for Change time and Show now, and for manual and stopwatch reveals, which have no
  moment at all. The form, `SaveHiddenResultHandler` and Change time agree because none of them looks at the reveal.
- **What the owner is told** - one rule, `HiddenUntil::waitsForReveal(releaseAt, revealsAt)` (true when the reveal is
  later or has no moment), the reveal read only from `SecretPuzzleAccess` (`pendingReveal()` / `secretStateAmongFor()`,
  i.e. `puzzle.hide_until`): the flash "Saved. Hidden until the puzzle is revealed (Sat 19 Oct, 14:10) - only you see it
  until then." (`hidden_results.flash.saved_reveal[_manual]`) and the block's badge "Hidden until the puzzle is revealed
  (…)" (`hidden_results.block.until_reveal[_manual]`, the moment in the round's zone); else the usual "Hidden until …".
- **Release** (`ReleaseHiddenResultHandler`): after the not-due and graveyard checks and **before** the photos are read
  back, `waitsForReveal()` asks `SecretPuzzleAccess::pendingReveal()` (no statement while `puzzle.hide_until` is not
  ahead) - the add's own rule asked up front, so a sweep never reads a waiting row's photos from storage or rolls back an
  add. Outcome `HiddenResultReleaseOutcome::WaitingForReveal` (new): status stays `waiting`, no notification, nothing
  logged. A `PuzzleNotRevealedYet` (or `PuzzleNotFound` with a pending reveal) from the add itself - a puzzle made
  secret in between - gives the same outcome. Show now / "Show it as not a first try" flash "This puzzle is still secret
  - your result is shown once it's revealed." (`hidden_results.flash.waiting_for_reveal`).
- **When it is shown after the reveal:**
  - a stored reveal moment (automatic, scheduled): `ReleaseHiddenResultWhenDueHandler` - only there, never in the sweep
    or Show now - queues one more `ReleaseHiddenResultWhenDue` for the reveal + 1 second when the release answered
    `WaitingForReveal` (each delayed message chains at most one more; a Change time or "not a first try" since starts
    its own - harmless, the later message finds the row gone). The message is due (the row's moment passed), so it
    releases; a reveal moved later meanwhile queues the next one; a Change time since makes it stale (dropped as any
    older message). **Shown within seconds of the reveal.**
  - a manual or stopwatch reveal (no moment): **the 15-minute sweep** (`GetDueHiddenResults` lists the row - its moment
    passed - and each run is one cheap reveal check). **Shown within 15 minutes of "Reveal now" / the stopwatch start.**
  - a reveal made earlier than stored ("Reveal now" on an automatic or scheduled one): the sweep, ≤ 15 minutes.
- **The owner's block:** `GetHiddenResults` reads `SecretPuzzleAccess::secretStateAmongFor()` (one statement, as
  `hiddenFromPlayerAmong()` was): hidden from the viewer = masked as in P1 ("A puzzle kept secret for now", no name,
  brand, picture - and no reveal moment, which would name the round); seen by the viewer = named, with the reveal badge.
  So the organiser-owner sees their row normally; a registered co-puzzler who may not see the puzzle sees it masked.
- **Limit (as planned, closed by P5 - §18):** a puzzle typed as new on the form was created publicly at once (Step 1, waiting for approval),
  which is a spoiler in itself. The help under the switch says so in all 6 locales
  (`hidden_results.form.help`: "A puzzle you add here as new is visible to everybody at once - for a secret competition
  puzzle, add it to your round first."); it also shows on the Change time page, where it is harmless.
- **API v1:** the same as the website. `ApiHiddenResultCheck::assertSavable()` asks `assertPuzzleUsableBy()` (the
  check `SaveHiddenResultHandler` makes), so a create with `hidden_until` / `hidden_until_round_id` of a secret puzzle
  is saved for whoever may see it (its organisers) and is a 404 for anybody else; without the fields it stays the
  shown save's 409. The 201's `hidden_until` is the moment chosen; `GET /me/hidden-results` adds `waits_for_reveal`
  (true when the reveal comes after it, or has no moment yet) and `reveals_at` (UTC, null for a manual reveal) - never
  on a `secret_puzzle` row, whose masking P2 already did. PATCH `release_now` answers `waiting` until the reveal.
  `HiddenResultSecretPuzzleTest::testTheApiSavesItHiddenForTheOrganiserAndTellsItWaitsForTheReveal`.
- **Tests:** `HiddenResultSecretPuzzleTest` (organiser saves hidden with a stored reveal and an earlier moment → waits
  quietly, chained message, sweep does not chain, Show now waits, released with the stored id + bell after the reveal;
  manual reveal → sweep after "Reveal now"; a moment after the reveal keeps its own badge; another player refused
  (`PuzzleNotFound`, nothing saved, no form - 404) and the normal add still `PuzzleNotRevealedYet`; owner named with the
  reveal badge, co-puzzler masked without moment / id / picture; the add form's offer, the refusal without the switch
  and the save with a round), `HiddenResultReleaseSafetyTest` (the race fallback), `ReleaseHiddenResultHandlerTest`,
  `SecretPuzzleWritesHttpTest` (the notices).

## 9. Performance

- Read paths: **0** changed statements. The signed-in profile row gets one `EXISTS` over an index (microseconds).
- Owner pages: +1 statement, only for a player with a waiting row.
- Release: a delayed message per row; the safety net is one statement every 15 minutes over a table of a few rows.
- The add form: no new statement when the toggle is off. The round list loads only when "When an event starts" is
  opened (`ADD_FORM_LISTS_AFTER_PAGE` style), so `PuzzleAddPageQueryBudgetTest` stays pinned.

## 10. Lifecycle and privacy

- **Account deletion:** rows cascade, private photo objects deleted, a line in `GetAccountDeletionSummary`.
- **Data download:** a `hidden_results` section (the owner's own data).
- **Puzzle merge:** the FK is repointed. **Puzzle delete:** blocked by `IsPuzzleInUse`.
- **Moderation, time verification, duplicates:** they never see a waiting row. They see the result after release, like
  any new result. The pace answer typed in the form travels in the payload.
- **Only the owner surfaces, the sweep and the lifecycle code read `hidden_result`:** `HiddenResultCoverageTest`
  allowlists the files, like `CopyPhotosCoverageTest`.

## 11. Tests

- `SaveHiddenResultHandlerTest`: release-time rules, resend, stopwatch finished, photos copied, first try held by a
  waiting row
- `ReleaseHiddenResultHandlerTest`:
  - due / not due
  - round moved later and earlier
  - round deleted
  - `SolvingTimeAlreadySaved` = success
  - first try conflict → `needs_attention` + notification
  - secret puzzle → waits
  - extras replayed
- **`HiddenResultCanaryTest`:** a waiting result with a unique time on a fixture puzzle. As a guest, another player
  and a co-puzzler (per D2), render the puzzle page, leaderboards, Records, profile, Home feed, recent activity,
  result detail, API answers and the e-mail digest. Assert it is absent. After release it is present.
- `HiddenResultPayloadParityTest`: every constructor parameter of the add messages is either in the payload or listed
  with a reason, so a new add-form field cannot be dropped silently at release.
- `HiddenResultCoverageTest` (§10), and a line in `PuzzleMergeForeignKeyCoverageTest`.
- API: create with/without offset, past time, both anchors, list/patch/delete, scopes.
- A browser walk of the add form (both anchors, with photos, stopwatch save, refused submit keeps everything) on web and
  the app user agents, because of the add-form rule.

## 12. Phases

1. **P1 - core on the web:**
   - table and migration (generated)
   - `SaveHiddenResult` / `ReleaseHiddenResult`
   - the sweep and the lily cron
   - the form field with both anchors
   - the own-profile block with Show now / Change time / Delete
   - the failure notice
   - the canary and coverage tests
   - kill switch `HIDDEN_RESULTS` (field + API; the sweep always runs, so nothing waiting gets stuck), in
     `feature_flags.md`
   - 6 locales
   - this doc as built
   - a new rule file `.claude/rules/features/hidden-results.md`, because `results.md` is at its budget
   - a row in the CLAUDE.md table
2. **P2 - API v1:** §4 (right after P1, a separate PR for review size). **Done 2026-12-12 (§16).**
3. **P3 - secret puzzles:** §8 - **built 2026-12-12** (§8 is the as-built record).
4. **P4 - owner polish:** a "My attempts" row on the puzzle page, editing a waiting result's values. **Done 2026-12-12
   (§17)** - the API's PATCH changes the moment only (TODO).

Membership: if D3 = members-only, P1 also updates `templates/membership/_benefits.html.twig` and its texts.

## 13. Decisions for Jan (✅ = decided 2026-12-11, as recommended)

| # | Decision | Recommendation | Why |
|---|---|---|---|
| D1 ✅ | Does a hidden result count in the owner's own stats, personal best and "solved" before release? | **No**: the "Hidden for now" block + badge, counted from release | It keeps model B (zero read-path risk). Counting it needs the column model and the 257-reader audit |
| D2 ✅ | Do co-puzzlers of a hidden pair/team result see it before release? | **Yes, read-only** in their own block | They solved it too. Otherwise they add it again (duplicate), and first-try checks must see it anyway |
| D3 ✅ | Free or members-only? | **Free** | Rare, used mostly by organisers who bring events. Members-only adds benefits-list work and an API split |
| D4 ✅ | Maximum delay | **90 days** | Organisers test weeks ahead. Production: 79 upcoming rounds across 30 events |
| D5 ✅ | Release: normal (follower push, bell to members, feed) or quiet? Plus a bell to the owner "now shown"? | **Normal + owner bell** | It is the moment the result becomes public. A quiet path would be a second behaviour to keep |
| D6 ✅ | Wording of the field and badge | Field "Don't show this result yet", badge "Hidden until …" | "Delayed" reads like the result is late or slow. "Hidden until" says what it is and when it ends |
| D7 ✅ | Modes | Speed (finished + unfinished) and Relax; not Collection | Same machinery. Collection adds no result |

## 14. Evidence (production, read-only, 2026-12-11)

- `competition_round`: 846 rounds, every one with a stored zone, none at local midnight. 79 future rounds in 30 events.
  Their starts are real times (18:30 ×30, the rest spread out).
- 239 past rounds at exactly 12:00 local are results imports with an unknown start
  (`SarahDoesPuzzlesFormat::UNKNOWN_START_TIME`). This does not concern future rounds, but the picker shows the start
  time, so a placeholder start would be visible.
- `competition_round_puzzle.reveal_mode`: automatic 948, scheduled 19, manual 1.

## 15. As built (P1)

The add form's write path is untouched: `AddPuzzleSolvingTime`, `AddUnfinishedPuzzleSolvingTime`, `AddPuzzleTracking`,
their handlers and `PuzzleAddFormType` are **not changed**; the release dispatches them as they are.

### Saving (the add form)
- **Plain fields beside the Symfony form**: `hidden_until[on]` (a hidden `0` + the checkbox `1`), `[mode]` = `time` |
  `round`, `[at]` (`Y-m-d\TH:i`, flatpickr), `[timezone]` (IANA), `[round]` (round id), `[round_label]` (the picked option's
  words, only to show the pick again on a refused submit - the flash names the round from the round id,
  `AddFormHiddenUntil::savedMessage()`, never from posted words). Partial `templates/hidden_results/_add_form_field.html.twig`, included at the end of the
  unboxed section of `_solving_time_form.html.twig` **only while `hidden_until` is not null** - kill switch off = the
  form's bytes as before. `hidden_until_controller.js` toggles the panel (disabled while off - nothing is posted),
  fills the full zone list on first focus (`Intl.supportedValuesOf`; the page carries one option: the player's zone,
  else UTC - then the browser's zone replaces it), loads the rounds on demand from `hidden_until_rounds`
  (`/{_locale}/hidden-until-rounds.json`, signed in, `private, no-cache`) only once "When an event starts" is chosen,
  never picks a mode or a round, and stops a submit while the chosen mode's field is empty (a capture `submit`
  listener with the server's `nothing_chosen` words + the picker opened - not `required`: flatpickr's shown input is
  read-only, which the browser's check skips). The form page pays **no statement** for it (`PuzzleAddPageQueryBudgetTest` unchanged).
- **The round picker looks like the event picker** (Allison, 2026-12-12: the list said only "Teams 1000 – Teams", the
  "Competition / event" picker said "Canadian Speed Puzzlers - Virtual Competitions" with the logo and flag). The
  endpoint answers `options` + `optgroups` besides the old `events` (kept for a page still on the select-only script):
  each round is `CompetitionChoicesBuilder::roundOption()` = the event picker's own card (the event's logo, else its
  series'; the round's name + start in the round's zone; the event, its series, flag + place or "Online"), escaped on
  the server, grouped under its event (`roundOptgroup()`, logo in the header), searchable by round, event, series,
  shortcuts and place; `label` = the plain words kept in `hidden_until[round_label]`. `hidden_until_controller.js`
  builds a Tom Select on the round `<select>` when they arrive (soonest first, `lockOptgroupOrder`); a refused
  submit's round not in the list stays as escaped words; the empty-field stop marks Tom Select's control; no cards or
  Tom Select failing = the plain select with the words as before; `disconnect()` destroys it (Turbo cache). No-match
  text `hidden_results.form.rounds_no_match`. Guards: `HiddenUntilRoundsEndpointTest`, `HiddenUntilScriptTest`
  (jsdom harness `tests/hidden-until-harness.mjs`).
- **`Services\HiddenResults\AddFormHiddenUntil`** (param `hiddenResults`): `isRequested()` (switch on + POST),
  `moment()` (the moment alone - also "Change time"), `check()` = moment + the 20-row cap + a waiting first try of the
  same puzzle + PPM ≥ 100 (`too_fast`), **before any dispatch**: a refusal is a `FormError` → 422 with every field kept,
  and no new puzzle is created (Step 1 never runs). It **fails closed**: anything unexpected = `could_not_check` +
  a warning, never a public save the player asked to hide. `forForm()` = the view state (`Results\HiddenUntilFormState`).
- **`PuzzleAddController`**: Speed (finished + unfinished) and Relax with a moment go to `handleHidden()` → one
  `SaveHiddenResult` with a `HiddenResultPayload`; the custom field values (`AddFormCustomFields::submittedForLater()`),
  photos 2-5 refs and the "Show to others" switch are captured into it instead of written. Collection mode ignores the
  field. A resend of a saved hidden form (same `time_id`) is answered "already saved" → the profile block.
  Flash: "Saved. Hidden until Sat 14 Dec, 10:00 - only you see it until then." (or "…until <round> starts").
- **`SaveHiddenResultHandler`** (`SerializedByLock` on the row id), in order: the id already a row (own = "already
  saved", other player's = `SolvingTimeIdTaken`) or a result (same); the stopwatch (own, started); the puzzle
  (`SecretPuzzleAccess::assertPuzzleWritableBy` in P1; since P3 `assertPuzzleUsableBy` - a secret puzzle for a player who sees it, §8); the moment again
  (`HiddenReleaseMoment::confirm()`, authoritative - a round must still be pickable); the cap; a second waiting first
  try. Then copies the cover and every `upload:<token>` ref to `private/hidden-results/<playerId>/<id>/<n>`
  (`HiddenResultPhotoStorage`, `HiddenResultLimits`), saves the row (registered co-puzzlers in `member_player_ids`),
  finishes a stopwatch **now**, and queues the release. A failure after a copy deletes the copies.
- **Payload** = `Value\HiddenResultPayload` (`v: 1`, snake_case keys; `fromArray()` refuses an unknown version) - never a
  serialised message. `HiddenResultPayloadParityTest` pins it against the three add messages.

### Release - when
- **The precision path:** `ReleaseHiddenResultWhenDue(id, dueAt)`, routed `async` with a `DelayStamp` (ms until `dueAt`,
  ≥ 0; `HiddenResultReleaseQueue`), queued on save, on Change time and on "Show it as not a first try". Its handler:
  row gone or not waiting → nothing; due (round `starts_at`, else `release_at`, ≤ now) → `ReleaseHiddenResult`; not due
  and `dueAt` = the stored `release_at` (the row's live message) → `FollowRoundOfHiddenResult` stores the round's new
  start as `release_at` and queues a new message; any other (an older message) → dropped.
- **The safety net:** `myspeedpuzzling:release-hidden-results` **every 15 minutes** (lily cron `4-59/15 * * * *`, added
  after deploy - it lives in the lily.srv repo): one statement (`GetDueHiddenResults`: waiting and
  `COALESCE(round.starts_at, release_at) <= now`), each id → `ReleaseHiddenResult`, one failure never stops the others.
  **Worst case 15 minutes late** - a round moved earlier (its live message still waits for the old start) or a lost
  message.
- No partial index on `release_at`: the table holds tens of rows; the safety net reads it whole.

### Release - what (`ReleaseHiddenResult`, sync, `HandledOutsideTransaction` + `SerializedByLock`)
1. Not waiting / not due (unless "Show now": `evenIfNotDue`) → nothing / still waiting. The payload is read inside the
   guard: one it can not read (an unknown version) = `needs_attention` / `refused` + warning, never an exception (the
   delayed message would end in the failed transport). Such a row never blocks anything else: the form's checks and
   `SaveHiddenResultHandler` read `HiddenResult::readablePayload()` (null = not a waiting first try), Delete still
   deletes it (its photos stay, warning), the block reads its keys in SQL (a missing key = empty, never a throw).
2. A result with the row's id in `solving_time_graveyard` (`SolvingTimeGraveyardRepository::holds()`: shown before, the
   release broke off before the row went, and its owner deleted it since) → the row and its objects go, **nothing is
   added again**.
3. **Every kept photo is read back first** (cover + photos 2-5, `HiddenResultPhotoStorage::restore()`); one that can not
   be read now (a storage hiccup) → stays **waiting** with a warning, nothing dispatched - a result is never shown
   without a photo it had (its copy would go with the row).
4. Rebuilds the add message by kind (the restored cover as a temp `UploadedFile`, `stopwatchId` null) and
   dispatches it with the row id. The add takes the player from `userId` and `tracked_at` from the clock: **own stats
   count from the release** (D1).
5. `SolvingTimeAlreadySaved` = success (a retry, Show now racing the delayed message).
6. Only for the result with the row's id: replays the custom field values (`CustomValuesOfAddedResult::save()` - the add form's own save step, extracted so
   `AddFormCustomFields` keeps taking no player id) and the
   photos (`ResultPhotosForm::saveSubmittedValues()` - photos 2-5 put back into the player's `PhotoStash` for fresh
   `upload:` tokens; `ArrangeResultPhotos` sets exactly the listed photos, so a replay never duplicates). Their warnings
   are logged (info), the owner is not told (open question).
7. `FinishHiddenResultRelease` deletes the row and writes `HiddenResultShown` (`target_solving_time_id` = the result);
   `DeleteHiddenResultObjects` (async) deletes **only the copies handed over** (the cover given to the add, photos 2-5
   once the photo row saved them without a word - any warning of the row keeps all their copies, a photo might sit only
   in the 24-hour stash); any other stays in storage with a warning (a twin saved by the add's safety net keeps
   its own photos, so its copies stay too).

Refusals (the add's exception, unwrapped; the entity manager is cleared or reset before anything else is written):

| Refusal | Outcome |
|---|---|
| `PuzzleNotRevealedYet`, or `PuzzleNotFound` while a competition keeps the puzzle secret (asked before the photos since P3, §8) | stays **waiting**, `WaitingForReveal`, quietly - shown right after a stored reveal (chained delayed message) or by the sweep |
| `FirstTryAlreadyTaken` | `needs_attention` / `first_try_taken` + `HiddenResultNeedsAttention` bell; "Show it as not a first try" drops the tag and releases |
| `SolvingTimeIdReused` (a different result of the same player holds the id) | the row is dropped with a warning and the "shown" bell (rare; open question) |
| `ReleaseHiddenResultHandler::PERMANENT_REFUSALS` - the add path's final refusals: `CanNotAssembleEmptyGroup`, `PlayerNotFound`, `PuzzleNotFound` (no reveal pending), `CompetitionRoundNotFound`, `SuspiciousPpm`, `SolvingTimeIdTaken`, the unfinished-result refusals (`InvalidPiecesPlaced`, `UnfinishedTotalTimeWithinLimit`, `UnfinishedResultNeedsTimeLimit`, `UnfinishedResultNeedsTypedTimeLimit`, `UnfinishedResultRoundNotIdentified`); also a tracker without an account | `needs_attention` / `refused` + bell: Change time or Delete |
| anything else (DB, storage, a refusal not known to be final - `CouldNotGenerateUniqueCode`, stopwatch ones…) | stays **waiting**, warning - retried every 15 minutes |

A `needs_attention` row is never tried again by itself (only "Show now" / the not-first-try button).

### What the owner sees
- **Own profile** (`player_profile.html.twig` under the review banner, `#hidden-results`): `GetHiddenResults::forPlayer()`
  - read only when the owner's own profile row says so (`PlayerProfile::$hasHiddenResults`, an `EXISTS` in
  `GetPlayerProfile::byUserId()`), so nobody else pays a statement. Rows: puzzle, time / pieces / Relax, 1st try, the
  badge **"Hidden until Sat 14 Dec, 10:00"** (`hidden_until_moment()` = `HiddenUntilLabel`, in the zone it was typed in;
  a round: "Hidden until <event> starts (…)"), the needs-attention note. The tracker's rows: **Show now**, **Change
  time** (a page of its own, `hidden_result_change_time`, the same field partial with `standalone`), **Delete**
  (confirm), **Show it as not a first try** after a first-try refusal. A registered co-puzzler's rows are read-only
  ("Added by …", "a private player" when the tracker is private to them; a blocked tracker's rows are left out;
  a round of the tracker's draft event is shown to them as the moment only, without the event's name; a puzzle a
  competition keeps secret from the viewer now - `SecretPuzzleAccess::hiddenFromPlayerAmong(…, alsoWhileImageHidden:
  true)`, one statement more only for a player with rows - shows as "A puzzle kept secret for now", no brand, no
  picture).
- Owner actions: POST + stateless CSRF id `hidden_results`, always a 303 back to `my_profile#hidden-results`; somebody
  else's row = 404 (`HiddenResultNotFound`); a refused new time = 422.
- **Notifications** (`NotificationType::HiddenResultShown`, `::HiddenResultNeedsAttention`, push category `events`):
  their own row in `notifications/_event.html.twig`; "shown" rides on the solving-time branch of `GetNotifications`,
  "needs attention" has its own branch (`FROM page notification JOIN hidden_result`), its notification goes with the
  row (`notification.target_hidden_result_id`, `ON DELETE CASCADE`, partial index
  `custom_notification_fk_target_hidden_result_id`).

### Lifecycle
- Account deletion: rows cascade with the player, `DeletePlayerStoredFilesHandler` lists
  `private/hidden-results/<playerId>/`, the last-chance page names the count (`AccountDeletionSummary::$hiddenResultsCount`).
- Data download (puzzle library): section `hidden_results` (`GetHiddenResults::exportableOf()`, the tracker's rows).
- Puzzle merge: `HiddenResult::puzzleMergedInto()`, recorded as `hiddenResults` in the audit, the revert moves them back
  (`PuzzleMergeForeignKeyCoverageTest`); `IsPuzzleInUse` counts a waiting row.
- Sentry: the payload's `customValues` is withheld by `GenericObjectSerializer` (the name is in its global list), the
  entity's stored `payload` by `SENSITIVE_PROPERTIES_OF[HiddenResult::class]`; `CustomValuesOfAddedResult`'s frames by
  `OwnFieldsSentryScrubber`'s class pattern.
- `HiddenResultCoverageTest` lists every file naming `hidden_result`; `HiddenResultCanaryTest` renders the public
  surfaces.

### Kill switch
`HIDDEN_RESULTS` (default 1, `docs/features/feature_flags.md`): 0 = no field, the form as before; the profile block, the
owner actions and both release paths keep working (nothing waiting may get stuck). A page rendered before the switch
went off that still asks to hide its result gets a 422 ("nothing was saved"), never a public save; the form comes back
without the field.

### Open questions / later
- The release refuses a first try held by a teammate who is hidden from nobody at the worker (no viewer) - stricter
  than the form; the owner gets the not-first-try button.
- Extras that could not be replayed are logged only.
- `SolvingTimeIdReused` at release drops the row (the id belongs to another entry of the same player).

## 16. As built (P2: API v1)

Wire names follow API v1 (snake_case through the name converter; the camelCase spelling of §4 is read too, because the
converter maps both). Scope: there is no `results:write` - writes take the existing `solving-times:write` (or a PAT), the
list also `results:read`. No new scope, so no app has to ask its users again.

### Create (`POST /api/v1/me/solving-times`)
- Two optional fields on `CreateSolvingTimeInput`: `hidden_until` (ISO 8601 **with its offset** or `Z` -
  `Value\ApiHiddenUntil::instantOf()`, strict: no offset, a day alone or a day that does not exist = 422; PHP would
  read a bare date-time in the server's zone) and `hidden_until_round_id` (a round `GetHiddenUntilRounds::pickable()`
  gives - the form's list: public events plus the player's own drafts, a start ahead, ≤ 90 days). Both = 422. The
  window is `HiddenUntil`'s (≥ 1 minute, ≤ 90 days), never repeated.
- **A misspelled hide field is refused, never dropped** (review of #768): the serializer silently drops unknown keys, so
  a client sending `hidden_unil` would have had its result published at once. `CreateSolvingTimeProcessor::refuseMisspelledHideFields()`
  reads the body's keys: one that folds (lowercase, letters and digits) to something starting with `hid` and is not
  exactly `hidden_until` / `hiddenUntil` / `hidden_until_round_id` / `hiddenUntilRoundId` = 422 naming it, nothing
  saved (`Hidden_Until` too - it folds the same but the serializer is case-sensitive).
- **No `finished_at` = the day it was saved** (review of #768): a hidden create gets today in the owner's zone (else UTC),
  stored at midnight UTC like `ApiFinishDay`, so the payload, the 201 and the released result agree. Since 2026-12-28 a
  public one does too, except a result of an event; a hidden result of an event gets the day all the same, because without
  one it would be dated by its release.
- **The zone kept with a set time** (`hidden_result.timezone`, shown by the badge and the Change time page): the owner's
  own `player.timezone`, else `UTC` - an offset is no zone.
- **Without the fields nothing changed**: the add message is built as before (now in a variable), dispatched as before,
  the answer has not a key more (a hidden create answers the subclass `HiddenSolvingTimeResponse`, so the two new keys
  exist only there - a property-level `skip_null_values` context is not honoured by API Platform's serializer here;
  `HiddenResultsApiTest::testAShownResultIsAnsweredExactlyAsBefore` pins the key list). One addition on that
  path: a request with an `Idempotency-Key` whose id is a waiting row is `422 idempotency_key_reused` (one `find()` by
  primary key, only with a key) - otherwise the add would publish a result under the waiting row's id.
- **With a field** (`CreateSolvingTimeProcessor::createHidden()`): kill switch off → 422 on the field ("switched off",
  nothing saved). Then `ApiHiddenResultCheck::moment()`, then `ApiHiddenResultCheck::assertSavable()` - the refusals of the
  public save, read-only, from the same parts the add handlers use (puzzle 404, `SecretPuzzleAccess` 409, unknown
  co-puzzler 404 / only yourself 422, the unfinished rules via `UnfinishedResultRound::forNewResult()` +
  `UnfinishedResult::fromInput()`, `FirstTryAssessor` → the same `FirstTryConflictResponse`, PPM ≥ 100 → the same
  violation on `time`). The event ids are checked before either path (`SolvingTimeEventLinkResolver`). Then
  `SaveHiddenResult` with `HiddenResultPayload::fromAddMessage()` - the very add message the public save would have
  dispatched, so the release dispatches it again (`HiddenResultPayloadParityTest::testTheApisAddMessageIsReleasedAsItWas`,
  `created_via = api`). The handler's own refusals (20 waiting, a waiting first try of the puzzle, a round no longer
  pickable) are 422s on the field (`Api\V1\HiddenResultViolation`, info level, never Sentry).
- **201** = `HiddenSolvingTimeResponse` (the `SolvingTimeResponse` fields + two) built from the stored row (so a retry
  gets the same bytes): `hidden_until` (the moment, UTC), `hidden_until_round_id` (the round, else null), `prediction` null, the event link as
  sent (a series pick's edition is found at the release), no `time_limit_seconds` / finish estimate for an unfinished
  one (the round's limit is read at the release), `time_id` = the id it will have.
- **Idempotency-Key**: the same hidden create again = the same answer from the row; the key for another entry (puzzle,
  time, day, pieces) = `422 idempotency_key_reused`; a key that made a shown result, now with `hidden_until` = the shown
  result's answer (no `hidden_until` - it is shown) when it is the same entry, else 422; a key of a waiting row without
  `hidden_until` = 422 (above).
- Not covered, **on purpose** (Jan, 2026-12-12): two hidden creates **without** a key are two rows (the add's 10-second
  twin net reads results only). A client sending twice without a key is the client's mistake; both rows stay private
  to the owner, show in the list and can be deleted - a twin net over waiting rows is not worth its read.

### Manage (`/api/v1/me/hidden-results`)
- `GET` (PAT, `results:read` or `solving-times:write`) = `GetHiddenResults::forPlayer()` - the website's block, its read
  rules, no new query - as `HiddenResultResponse`: `id`, `is_owner`, `tracker_name` (co-puzzler rows only, null for a
  private tracker), `secret_puzzle` (then no `puzzle_id`, name, brand or pieces), `kind`, `time_seconds`,
  `pieces_placed`, `first_attempt`, `group_size`, `hidden_until`, `timezone`, `hidden_until_round_id`, `round_name`,
  `competition_name`, `status`, `failure`. **Co-puzzler rows are listed read-only (`is_owner: false`)**, as the website
  shows them; a blocked tracker's rows are left out, a draft event is not named. Never a tracker id, custom value or photo.
- `PATCH /{id}` (PAT or `solving-times:write`; `application/json` or `application/merge-patch+json` - the API's first
  PATCH) - exactly one of `hidden_until`, `hidden_until_round_id`, `release_now: true` (else 422): `ChangeHiddenResultRelease`
  / `ReleaseHiddenResult(evenIfNotDue: true)` - the website's messages. Answer: the row as it is then, `status` `released`
  (a result now, with this id), `needs_attention` or `waiting` (e.g. a secret puzzle).
- `DELETE /{id}` (PAT or `solving-times:write`) = `DeleteHiddenResult`, 204; it never was a result, so no tombstone.
- The tracker only: a co-puzzler's or a stranger's id = 404 (`HiddenResultRepository::getTrackedBy()`), never "not yours".
  All three work while the kill switch is off.
- API usage statistics count the three operations by themselves (`ApiUsageOperation` reads the API Platform operation's
  URI template, e.g. `PATCH /api/v1/me/hidden-results/{hiddenResultId}`); the "For developers" table lists them.

### Sync
- A waiting row is in none of `/me/results`, the lookup (`missing`) or `/me/solving-times/deleted`; at its moment it is
  saved with the known id and appears in `/me/results` (`HiddenResultsApiTest`).

### Sentry
- Nothing new to withhold: the P1 scrubbers keep custom values out (the API sends none - `fromAddMessage()` leaves them
  empty, and `GenericObjectSerializer` withholds `customValues` of any object anyway). The JSON body of a hidden create
  carries only what a shown create's body carries already plus the moment.


### Privacy and docs
- `GET /me/hidden-results` reads through `GetHiddenResults::forPlayer()`, so the website block's rules hold: a blocked
  tracker's row is left out, a private tracker has no name, code or id (`tracker_name` null) unless the reader is on
  the allow list, a draft event's round and name are null, a puzzle kept secret has no id, name, brand or pieces.
  Guarded by `HiddenResultApiPrivacyTest` and thin cases in `BlocklistCanaryTest`, `PrivateProfileCanaryTest` and
  `DraftCanaryTest` (`HiddenResultApiCanary` saves the row the way a client does), plus `HiddenResultCanaryTest` (nobody
  else lists it).
- OpenAPI: the create's 201 schema stays `SolvingTimeResponse`; `hidden_until` / `hidden_until_round_id` of the answer
  are described in the operation's text (the input schema has both fields). The three manage operations have their own
  schemas (`MyHiddenResults`, `HiddenResultResponse`, `UpdateHiddenResult`).

## 17. As built (P4: owner polish)

### "My attempts" on the puzzle page
- **Where:** `PuzzleTimes` (the puzzle page's Live component) → `$myHiddenAttempts`, rendered by
  `templates/hidden_results/_attempt_row.html.twig` at the top of the "My attempts" block (`.lb-mine`), **on every tab**
  and outside the attempts count: it is no attempt yet (D1), never in `$myAttempts`, the best, a new PB or the chart. Every
  tab, because a waiting pair/team result must be reachable while the Pair/Team tab has no public row (a tab without
  results is disabled). The block now shows with only waiting rows too (the summary line and the history stay as they
  were for the other kinds).
- **Statements:** read only when the viewer's own profile row says something waits (`PlayerProfile::$hasHiddenResults`,
  the EXISTS P1 added) - **nobody else pays a statement**; with it, exactly **one**: `GetHiddenResults::ofPuzzleFor()`
  (`hidden.puzzle_id = :puzzleId` over the puzzle_id index + tracker-or-member, the block's read rules:
  `HiddenPlayers::sqlExclude()` on the tracker, `PrivateProfileAccess::sqlIsPrivate()` for the name, a draft event not
  named). Pinned by `PuzzleDetailQueryBudgetTest::testAWaitingResultCostsOneStatementOnlyForItsOwner` (the owner's own
  count + 1, another player unchanged; the five pinned cases are everybody without a waiting row). Live re-renders (tab,
  filters) read it again - still only for that viewer.
- **A puzzle kept secret now gives no row, for anybody** (`PuzzleSecrecy::sqlNotSecret('puzzle')` in the same statement):
  the page names the puzzle (an image-only hide still opens the page), so a row would tell a co-puzzler that their
  tracker tested it. The "Hidden for now" block keeps showing it, unnamed. Simpler than asking `SecretPuzzleAccess` per
  viewer (a second statement) - so the organisers of a secret round puzzle (P3, §8) see their waiting result only in the
  block (with its reveal badge) until the reveal, not on the puzzle page - **kept so on purpose** (Jan, 2026-12-12):
  the block already shows it with the reveal badge.
- **Row:** the time (`HiddenResultRow::seconds()` + `puzzlingTime`) / "N / M pcs" / Relax, the solve day, the 1st try and
  pair/team pills (`_result_pill.html.twig`), the badge "Hidden until …" (`hidden_until_moment()`, the profile block's
  words), the needs-attention note. The tracker's row: **Show now** as a button, **Change time**, **Edit** and **Delete**
  behind the ⋯ - the block's own actions (`hidden_results/_actions.html.twig`), every one comes back to the puzzle page (Jan, 2026-12-12: where the person started). Show now and Delete are plain POST
  forms to the block's routes (stateless CSRF `hidden_results`, Turbo Drive - no live action, so the Live component
  never sees them), all four carry `?return=<puzzle page>` (`path('puzzle_detail')` handed in by `PuzzleTimes`, never
  `app.request.uri` - a Live re-render's URL), read by `Services\HiddenResults\HiddenResultReturn` (`ReturnUrl`
  validated on every exit, the refused-token one too; none or another site = the block). Edit and Change time keep it in
  their form's action and back link.
- **Every destructive or one-way action asks first, on the web and in the shells** (Jan, 2026-12-12): Delete
  (`data-turbo-confirm` "…It will never be shown.", `data-native-confirm-style="destructive"` + the verb) and Show now
  ("Show this result to everybody now? It can't be hidden again." - a mis-tap leaks a result hidden on purpose), both in
  the row and in the block. A registered co-puzzler's row is read-only
  ("Added by …", "a private player" for a private tracker not allowing them; no tracker id in the markup).
- **"Would be #12 of 340"** (finished results only, `PuzzleTimes::$hiddenAttemptStandings`): computed in PHP from the
  rows the page already loaded (`GetPuzzleSolvers::solo/duo/teamByPuzzleId()` - the whole leaderboard of its kind), **no
  statement**: each player or pair/team led by its fastest time, private rows left out as the table leaves them out,
  **before the viewer's own filters** (country, favourites, first tries); rank = 1 + rows strictly faster, total = rows +
  1. Solo: the viewer's own row is left out (the faster of the two would stand), and a time slower than their best shown
  now says **"Your best time stays faster"** instead. Pair/team: a line-up can not be matched to a row from the stored
  names, so every row counts (the total is one too high when the same line-up already has a row). Nobody else has a time: no
  place ("#1 of 1" stood over "Nobody has a time yet"), and the empty list says to them alone "Nobody else has a time yet." - the puzzle's card too (puzzle-card.md).
- Guards: `HiddenResultMyAttemptsTest` (owner: badge, "Would be #1 of N", the links, no form; "Your best time stays
  faster"; co-puzzler read-only on the default tab; guest / other players / a private player see nothing; a secret
  puzzle shows no row while the block keeps it), `HiddenResultCanaryTest` (the owner's puzzle page names the id in the
  row only), `BlocklistCanaryTest::testMyAttemptsLeaveOutTheWaitingResultOfABlockedTracker`,
  `PrivateProfileCanaryTest::testMyAttemptsUnnameAPrivateTracker`; `HiddenResultCoverageTest`'s reason for
  `GetHiddenResults` names the puzzle page (no new file reads the table).

### Edit a waiting result's values (web)
- **Page:** `hidden_result_edit` (`/{_locale}/hidden-results/{id}/edit`, GET + POST, `EditHiddenResultController`), from
  "Hidden for now" (Edit button) and the "My attempts" row. A plain page (the same in the browser and the iOS / Android
  shells, the shell's own back; no modal) with an explicit `action`. **The tracker only**: anybody else, a co-puzzler
  included, 404 (`HiddenResultRepository::getTrackedBy()`); a payload it can not read = 404.
- **Form:** `EditHiddenResultFormType` / `EditHiddenResultFormData` - **not** the add form (`PuzzleAddFormType` and the
  add messages are untouched). Fields by kind: finished = the time (h:m:s), unfinished = pieces placed + the optional
  total, both = first try + unboxed; every kind = the day (flatpickr like the add form) and the comment. The page says
  "To change who puzzled or the photos, delete it and add it again." The form asks a finished time / the pieces placed
  itself (as the add form); the rest is the handler's.
- **Message:** `EditHiddenResult` (`SerializedByLock` on `SaveHiddenResult::lockKeyOf()` - an edit never races the
  release; `RequiresFreshEntityManagerState` too, as `ChangeHiddenResultRelease` now: the page loaded the row before the
  lock, so a release that committed meanwhile is read as gone (404), never edited in a stale copy - review of #790,
  `testARowShownWhileThePageWasOpenIsGoneNeverEditedInAStaleCopy`) → `EditHiddenResultHandler`: the new payload by `HiddenResultPayload::withValues()`, rebuilt into the add
  message the release would send (`ReleaseHiddenResultHandler::addMessage()`) and checked by
  **`ApiHiddenResultCheck::assertSavable()`** - the public save's refusals (puzzle, people, the unfinished rules,
  `FirstTryAssessor`, PPM < 100), relax skipped (day + comment only) - then a waiting first try of the same puzzle among
  the tracker's **other** rows. Written through `HiddenResult::changeValues()`; nothing written on a refusal.
- **What changes with it:** a changed time drops the pace confirmation (`paceConfirmedExpectedSeconds`), a changed time or
  day drops "saved twice on purpose" (`duplicateConfirmed`), unticking first try drops its resolution - an answer given
  for the old values is no answer for the new ones (the release would record them). Who puzzled, the event link, photos,
  custom values, the moment and the **status stay**: a row needing attention keeps its note until Change time, Show now
  or "not a first try" (the fixes that try the release again). `HiddenResultPayload::VERSION` stays 1 (the shape did not
  change).
- **Answers:** saved = 303 to `my_profile#hidden-results` + flash "Saved. It stays hidden until its moment."; refused =
  the page again with **422** and everything typed: first try held by a shown result ("untick first try"), a waiting
  first try (the save's words), too fast (the save's words), the unfinished refusals on their fields, a secret puzzle
  the tracker may not see (`PuzzleNotFound` from P3's `assertPuzzleUsableBy` - "after the reveal"; its organisers edit
  it like any other, the page's badge then says it waits for the reveal), the other final refusals of the save as one line; anything else is
  not dressed up as a refusal (it is thrown). Every POST that does not redirect answers 422.
- Guards: `EditHiddenResultHandlerTest` (values changed and nothing else, pace kept for the same time, tracker only, too
  fast, a second waiting first try but not its own, a first try held by a shown result, first-try resolution dropped,
  unfinished rules, relax, needs-attention kept), `HiddenResultEditPageTest` (owner form filled, co-puzzler + stranger
  404 on GET and POST, 422 for too fast / waiting first try / no time, 303 + payload + the block's Edit link).
- **API v1:** `PATCH /me/hidden-results/{id}` still changes the moment only - TODO.

## 18. A new puzzle stays secret with its result (P5, Jan 2026-12-12)

Until P5 a puzzle typed as new on the add form with "Don't show this result yet" was created publicly at once (§8 "Limit"):
in search, by EAN, in lists and on its page - a spoiler of a competition puzzle before the competition. Jan: it must
never be revealed before its time. Decisions (as recommended): the puzzle goes public **together with the result**;
deleting the waiting result keeps it **secret to its date**; a new **brand** stays public (known limit).

**The gate is the one competitions use** (`PuzzleSecrecy`): an unapproved puzzle with `hide_until` /
`hide_image_until` ahead is secret on the whole site - search, EAN lookups, brand lists, puzzle pages, moderators and
approvals - and only its adder (and admins) see it (`SecretPuzzleAccess`). No new read-side rule.

**As built** (each point answers a way it could leak or get stuck):
1. **Created secret in the same transaction.** `AddPuzzle::$keepSecret` (the add form sends it when the switch is on):
   the handler stores the picture under `PuzzleImageNamer::secretFilename()` and sets both hide dates on the new row -
   there is no moment when it is public. Its dates at creation: `HiddenUntil::latestAllowed(now)` + 1 day - an orphan
   (the save refused after the puzzle was made) comes out by itself after that date, never earlier. Every new puzzle
   is created unapproved and its creation dispatches nothing (no feed, no moderator bell).
2. **Ownership is stored, never inferred:** `hidden_result.keeps_puzzle_secret`. A competition puzzle removed from its
   round looks the same (unapproved, hidden, no round row) - only the flag says a row may reveal it. The save
   (`SaveHiddenResult::$keepsPuzzleSecret`) sets it and moves the puzzle's dates to the far future
   (`CompetitionRoundPuzzle::HIDDEN_UNTIL_REVEALED`): while a row owns it, no date passes before the result - Change
   time, a round moved later, a release that needs attention. A sentinel gives `pendingReveal()->revealsAt = null`, so
   no delayed message is ever queued for it. **Fails closed:** a save asked to keep the puzzle secret that can not
   (not the player's, approved, not hidden, in a round) is refused - `HiddenResultRefused::PUZZLE_NOT_SECRET`, 422.
3. **The release reveals it first, then adds** (`ReleaseHiddenResultHandler`, after the graveyard check and after the
   photos are read back): `RevealPuzzleOfHiddenResult` clears only the dates it set (still the far future) and
   re-syncs any round keeping the puzzle secret meanwhile (`SecretPuzzleHides`); the row **keeps its flag until it is
   deleted**, so a release retried after a crash still knows the puzzle is its own. Then the usual `waitsForReveal()` -
   a round's secrecy still wins. **Any outcome but `Released` hides it again** (`KeepPuzzleOfHiddenResultSecret`: the
   far future + the flag): a first try taken, a permanent refusal, waiting for a round, photos unreadable, an exception.
   The graveyard path (shown once, deleted since) reveals it too.
4. **More waiting rows of the adder on the same puzzle:** whichever is shown first reveals it - the reveal moves the
   flag to the row being shown (`HiddenResultRepository::puzzleSecrecyKeptBy()`). The owner block never reads the
   row's own secrecy as "waits for the puzzle's reveal" (`GetHiddenResults::forPlayer()`:
   `puzzle_kept_by_hidden_result`), so each row shows its own moment - true.
5. **Deleting the owning row** hands the ownership to the player's earliest other waiting row of that puzzle; with none
   the puzzle stays secret to its date (`HiddenResult::letGoOfPuzzleSecrecy()`): the later of the row's moment and its
   creation + 90 days, then a normal unapproved puzzle. **Account deletion** does the same before the rows cascade
   (`DeletePlayerHandler`).
6. **A refused save, then the corrected form** (`AddPuzzleHandler`, the puzzle's id travels in the form): the player's
   own unapproved puzzle that no round and no waiting row keeps, unused - switch still on: corrected under a secret
   name again, secret for latestAllowed + 1 day; switch off: corrected, public name, the hide dates cleared - the normal
   new puzzle the form now asks for (otherwise the normal add would refuse the player's own secret puzzle).
7. **The help** under the switch says a new puzzle stays hidden too (6 locales), and so does the message after
   saving (`flashes.new_puzzle_secret`): a moderator checks it only once it is shown, the approvals never list it before.
8. **Guards:** `HiddenResultNewPuzzleSecretTest` (the form, search by name and EAN, the page for others, Show now, a
   refused release re-hides, delete), `HiddenResultNewPuzzleSecretFlowsTest` (delayed message, sweep, a second row
   first, heir, account deletion, both corrected resubmits). Every query listing unapproved puzzles already goes
   through `PuzzleSecrecy` (checked 2026-12-12).
