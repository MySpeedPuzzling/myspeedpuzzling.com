# Karma

Credit for the people who keep the puzzle database right: **1 karma per accepted contribution**, public, free for
everyone, nothing to spend, no XP (decisions: `docs/features/xp-levels/launch-2026-10.md` §Karma, Jan 2026-10-10).
Launches together with XP behind the same switch (`XpFeatureGate` / `xp_system_visible()`) - before the launch only
admins see the karma surfaces; the review queues and admin pages show it always.

## The rule

1 karma each - no caps, no weights, no square roots:

| Contribution | Who | Source |
|---|---|---|
| An approved change request (an EAN linked by a scan approves itself - counts too) | proposer | `puzzle_change_request.status = 'approved'`, dated `reviewed_at` |
| An approved merge request | reporter | `puzzle_merge_request.status = 'approved'`; not a puzzle they had just added and joined themselves (audit `decision_source = 'just_added'`, puzzles-needing-improvement.md "Joined at once") |
| An approved puzzle with an EAN | whoever added the **earliest** copy | `puzzle` + `puzzle_merge_audit`, dated `added_at` |
| A moderator decision: change request approve/reject, merge request approve/reject, puzzle approval | decider | `puzzle_moderation_decision`, `source = 'admin_ui'` |
| A moderator's direct edit (`puzzle_edited`) | editor | same |
| A moderator's decision in the time verification queue (since 2026-12-15): needs verification, looks fine, unmark, keep marked; "a hard puzzle" (slow threshold) once per moderator and puzzle; an import decided by its card = 1 per moderator | decider | `suspicious_time_decision` |
| A suggested box with several puzzles that a moderator confirmed (since 2026-12-28) | the **first** person who suggested it | `puzzle_box_suggestion.status = 'one_box'` + its earliest voice, dated `decided_at` |
| An approved change of such a box (since 2026-12-29) | whoever suggested it, once per box and only without the row above for that box | `puzzle_box_change_request.status = 'approved'`, dated `decided_at` |
| A moderator's answer about a box: confirmed, edited, split, "separate boxes" (since 2026-12-28) | decider | `puzzle_moderation_decision` `box_*`, `boxes_separate` |
| A moderator deciding their own proposal, puzzle or box | - | **1 in total**: the proposal when it counts (approved), else the decision |

Nothing for: pending, rejected or **outdated** requests (outdated = something else did it, nobody accepted it), brands
(added, approved, merged), events, the application's own closings (`source = automatic`, no decider), internal-API
decisions. **Admins earn karma like everybody** (Jan 2026-10-12, before: none at all) - the proposals the internal API
files in its reviewer's name (`INTERNAL_API_REVIEWER_PLAYER_ID`) included, by Jan's choice: on production the change
introduced ~1,100 for the reviewer and ~3,350 (mostly moderation decisions) for the other admin. Declined work never
subtracts; there is no negative karma.

**Time verifications** (`KarmaKind::TimeDecision`, group Moderation): Jan asked for karma on time decisions (2026-12-15); the limits here
are the implementation's. An import card logs a row per result (up to 200 a press) - its rows carry the import in
`snapshot.import_card` and count once per moderator and import, both directions and every press together. Nothing for a moderator's own
time, for what the app or SQL did (no decider) and for the internal API (`snapshot.via_internal_api`). Both keys exist
since 2026-12-15: earlier decisions count one by one, an admin's five included, though some came through the API (the log cannot tell).

### Boxes

`KarmaKind::BoxSuggestion` (group Fixes) and `KarmaKind::BoxDecision` (group Moderation), Jan 2026-12-28: work on a box earns
like the same work on a puzzle, backwards too - everything is read from the suggestions and the decision log.

- **Only a person's suggestion counts** (voices `player` and `duplicate_report`): nothing for what the nightly job found, for a
  card made of puzzles left out of another box, and for an answer other than "one box". Several people suggested it: the
  first one.
- **A suggested change counts once per person and box** (2026-12-29): the first approved one, and only for somebody without karma
  for suggesting that box - stricter than for puzzles, where every accepted suggestion counts. Every confirmed box suggestion
  counts as before, also two that ended in one box; one confirmed after a change takes the place of the change.
- **What a suggested change leaves** (`puzzle_box_change_request`): approved it is the `box_edited` it led to, whose
  `details.changeRequestId` names it - never guessed from the time. Declined it is `box_change_declined`, a decision like any
  other. Done already, taken back or the box gone: nothing for anybody.
- **No limit on edits**, like direct edits of a puzzle. An edit saved without a change writes no row, so it earns nothing.
- **One press = 1, though it can write two rows.** The picture sent with a box is saved right after it as a `box_edited` of
  its own (only `image` differs from `details.before`, the same person's row of the same box at most 30 seconds before); a
  duplicate report closed by the answer is a `merge_request_rejected` within 10 seconds that shares a puzzle with it. The
  rows carry no mark for it, so it is recognised by that.
- **Suggested and decided by the same person = 1**, like every own proposal. The suggestion belongs to the answer's row, never to
  the picture's, which may carry the same second (until 2026-12-29 such a box counted twice).
- **A box undone** (`box_deleted`): undoing earns nothing. Whoever suggested it or a change of it loses the point whoever undid it; the moderator
  who undid it loses all they earned on that box themselves (also for a split, when either of its two boxes goes); what
  another moderator decided about it stays - it was their work.
- A suggestion is tied to its box by the decision written in the same transaction. Confirmed onto a box that was there
  already without changing it, there is none: the suggester keeps the point even when that box is undone later.
- Approving a new puzzle and adding it to its box in one press are two answers, so both count.
- The history names the box (or the puzzles in separate boxes) and links none - it is about several.

**The image pipeline's proposals earn no proposer karma** (`puzzle_change_request.source = 'image_pipeline'`, orchestrator
2026-10-18 on the rule "1 karma per a person's accepted contribution"): a machine's proposal filed in the reviewer
player's name is nobody's contribution. A moderator deciding one in the web review earns the decision as for any request
(also the reviewer player - the "1 in total" rule does not apply, the proposal counts for nothing); decided through the
internal API, nobody earns anything (`KarmaDerivation::itemsCte()`).

**Kudos:** the players in `KARMA_INFINITE_PLAYER_IDS` (comma-separated, set in the lily.srv compose file - never in this
public repository) show "∞ karma", golden and glowing, under the profile's tabs, on the karma list and their own karma pages
(`InfiniteKarma`, Twig `karma_infinite()`). Display only - their karma is derived and ranked by the real number.

"Has an EAN" = the stored `ean` holds at least 8 digits in a row (`KarmaDerivation::HAS_EAN`) - catalogue numbers and
placeholders typed into the EAN field do not count.

### Duplicates: the earliest add keeps the credit

When puzzles are merged, only the person who added the earliest copy keeps the karma; the later copies are listed in
the adder's history in grey as "Merged into a puzzle added earlier - not counted" (`KarmaKind::DuplicatePuzzle`), so a
drop is explained. Merged-away puzzles are known from `puzzle_merge_audit.snapshot_before->mergedPuzzles[]`
(`addedByUserId`, `addedAt`, since 2026-09-16); the puzzle they live on in now is `puzzle_redirect` (kept one hop deep,
so merges of merges need no recursion), the audit's survivor until the merge's deletion wrote the redirect. Before the
audit existed the survivor's own adder keeps the credit (~90-100 historic credits sit with the "wrong" person and
cannot be corrected - small next to ~23,000). An unknown `added_at` counts as earliest. Change requests moved by a
merge (`merged_from_puzzle_id`) keep their credit and link to the survivor.

## Derivation, no ledger

`Services\Karma\KarmaDerivation::itemsCte(scoped)` is the one place of the rule: a CTE `karma_items` (player_id, kind,
at, puzzle_id, puzzle_name, action, counted) built by UNION over the source tables. Scoped = only the players in
`:karmaPlayerIds` (a player's history, the recalculation after a decision); unscoped = everybody. Every reader joins
`player pl ON KarmaDerivation::ELIGIBLE_PLAYER` (everybody, admins too).

Traps it handles:
- **Backfilled scanned-EAN decisions.** The 2026-09-25 decision-log backfill turned every approved change request into a
  `change_request_approved` row, including EANs linked by a scan (approved by their own reporter) - they look like
  moderator decisions by ordinary players. A decision on one's own approved request is dropped, which covers them.
- **The window between a merge's commit and its deletion** (`DeleteMergedPuzzlesOnMergeApproved`): a puzzle named in an
  audit as merged never counts as its own puzzle, and the redirect falls back to the audit's survivor.
- **JIT.** Correlated `EXISTS` against the CTE and a recursive merge chain pushed the estimated cost over
  `jit_above_cost`: Postgres spent 610 ms compiling a 70 ms query. The self-decision checks are anti-joins and the
  chain is `puzzle_redirect` - keep it that way.
- **Boxes** are joined through their puzzle ids unnested (an equality to hash on); comparing the id lists pair by pair made
  the statement of a moderator with hundreds of box decisions 10x slower. The log's JSON is cast once per row (`OFFSET 0`).

Readers:
- `Query\GetPlayerKarma` - `breakdown()` (counts per kind, = paging total) and `items()` (newest first, undated last).
- `Services\Karma\KarmaRecalculator` - stores the totals on `player.karma` (int, default 0, indexed) with one
  set-based `UPDATE … FROM (aggregate)` that only touches rows that change (a documented bulk operation - CLAUDE.md);
  `recalculateAll()` / `recalculateFor(ids)`. Idempotent.
- `Query\GetXpLeaderboard::karma()` - the public list (below).
- `Query\GetProposerTrackRecords` - the review queues (below).

## Keeping `player.karma` right

- `RecalculateKarma(playerIds)` (routed **async**) is dispatched by every handler deciding something karma counts, for
  everybody the decision concerns: `ApprovePuzzleChangeRequestHandler` (proposer, moderator, the puzzle's adder - an EAN
  may have come), `RejectPuzzleChangeRequestHandler`, `RejectPuzzleMergeRequestHandler` (proposer, moderator),
  `ApprovePuzzleMergeRequestHandler` (reporter, moderator, the adders of every merged puzzle), `ApprovePuzzleHandler`
  (adder, moderator), `EditPuzzleHandler` (editor, adder), `LinkEanToPuzzleHandler` (scanner, adder),
  `TrustSolvingTimeHandler`, `MarkSolvingTimeSuspiciousHandler`, `KeepSolvingTimeSuspiciousHandler`,
  `SetPuzzleSlowThresholdHandler` (moderator), `PuzzleBoxDecisionLog` (the moderator, for every answer about a box),
  `ConfirmPuzzleBoxSuggestionHandler` and `DeletePuzzleBoxHandler` (whoever suggested it). Guarded by `KarmaWiringTest`, boxes by `PuzzleBoxKarmaTest`.
- `myspeedpuzzling:recalculate-karma [--player=UUID]` - backfill and daily safety net; dispatches `RecalculateKarma(null)`
  with a `sync` transport stamp, so it runs in the command's process. Dev copy (41k puzzles, 2,952 holders): **137 ms**
  for the first fill, 74 ms for a re-run that changes nothing; a scoped run ~6 ms.
- What the handlers cannot see is healed by the daily run: a deleted player's requests (cascade), SQL changes.

lily.srv cron row (add to `apps/myspeedpuzzling/cron.d/myspeedpuzzling`):

```
41 3 * * * root lily-cron-run myspeedpuzzling recalculate-karma -- docker compose --file /srv/myspeedpuzzling/compose.yaml run --rm --no-deps messenger-consumer sentry-cli monitors run --schedule "41 3 * * *" --timezone "Europe/Prague" recalculate-karma -- bin/console myspeedpuzzling:recalculate-karma >> /var/log/lily/myspeedpuzzling-cron.log 2>&1
```

Launch: run the command once before the XP readiness marker flips (`docs/features/xp-levels/launch-runbook.md` §1b).

## Hide my karma (opt-out)

`player.karma_opted_out` (Jan, 2026-10-11) - its own switch in Settings → Features ("Karma", off = hidden,
`EditFeaturesOptions::$karmaOptedOut`, shown with the other progression switches once XP is launched), independent of
the XP opt-out and the ranking opt-out (karma ignores both). Opted out: no karma on the profile for anybody (the
owner included), left out of the karma list under every filter (`GetXpLeaderboard::karma()`). Kept as before: the
derivation and `player.karma` (recalculated as usual - switching it back shows everything again), the owner's history
page (with a "hidden from others" note), the hub/digest lines about the owner's own week, the review queues and admin
pages (moderation context, not public).

## Surfaces

| Where | What |
|---|---|
| `karma_history` (`/en/my/karma`, owner only, `KarmaHistoryController`) | "What did I get my karma for?": total, breakdown by kind, every item newest first (50 per page) linking its puzzle, merged-away copies in grey as not counted. PlayerHeader compact strip. 2 derivation statements (scoped) |
| `karma_explainer` (`/en/how-karma-works`, public) | The "For everyone" deep page of the "How it works" hub: what counts, duplicates, "declined work never takes karma away", "karma buys nothing and gives no XP"; signed in: own karma (from the profile row, no query) + history link |
| `xp_leaderboard?tab=karma` | The karma list: everybody free; filter by kind (All / New puzzles / Fixes & merges / Moderation = `KarmaGroup`) and period (all time / last 12 months = `KarmaPeriod`). Default = `player.karma` (~4 ms); a kind or period = one aggregate over the derivation (~110 ms on the dev copy). The viewer's own row comes in the same statement (pinned below, within the filters). Never private profiles (global rankings stay closed to them, allow list included), admins listed like everybody, `HiddenPlayers` applied so places close up. Opt-outs of XP or rankings do not apply - karma is neither |
| Profile | "Karma" and the number in the line under the tabs when > 0 (`components/PlayerStanding.html.twig`): own → history, others → the karma list. `karma` rides on the `GetPlayerProfile` row - no query |
| Review queues (`/admin/puzzle-change-requests`, `/admin/puzzle-merge-requests`, `/admin/puzzle-approvals`) | Next to each request: the proposer's karma and acceptance rate (`admin/_proposer_track_record.html.twig`), one statement per page. Rate = approved / (approved + rejected) change + merge requests, self-decided and outdated left out. Nobody decided yet = "First suggestion" (approval queue: "First contribution", only without karma), never a low number |
| Admin | Karma on `/admin/moderation/history/{playerId}` and a column on `/admin/moderators` |

## Tests

`tests/Services/Karma/KarmaDerivationTest.php` (every rule: outdated, EAN, earliest copy both ways, decisions and edits,
nobody's decisions, self-review = 1, scanned EAN + backfill row, admins earn it like everybody, kudos display, idempotence, history order),
`tests/Services/Karma/PuzzleBoxKarmaTest.php` (boxes, through the handlers), `tests/MessageHandler/KarmaWiringTest.php`, `tests/Controller/KarmaPagesTest.php` (gate, owner, list privacy, filters,
statement budgets, queues).

## Not in v1

See `docs/TODO.md` §Karma: events, trusted contributors, moderators' accept/decline split for admins.
