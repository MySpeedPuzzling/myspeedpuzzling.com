# "Not sure" - moderators pass a review to the team (escalation)

Some proposals are hard to judge: two boxes that might be one puzzle in two editions, a picture that may or may not be
the right one, a time that could be real. A moderator who is not sure presses **Not sure** instead of guessing; the item
goes to the team (Simona, Jan - the admins), who look at it with more effort. Internally the process is called
*escalation*; moderators never read that word.

Jan, 2026-11-30: not hidden from the moderators - a hidden item would make the queue counts in the key menu disagree
with what the queues show - but **only an admin can decide it** while it is with the team.

## Where

Every review a moderator decides (everything moderators reach, `community-moderators.md`):

| Review | Subject (`EscalationSubject`) | "Not sure" |
|---|---|---|
| Change requests (`/admin/puzzle-change-requests/{id}`) | `change_request` | next to Approve / Reject |
| Picture review (`/admin/puzzle-change-requests/pictures`) | `change_request` | "Not sure - pass it to the team" under each card |
| Merge requests (`/admin/puzzle-merge-requests/{id}`) | `merge_request` | next to Approve / Reject |
| New puzzles (`/admin/puzzle-approvals/{puzzleId}`) | `puzzle_approval` (the puzzle id) | next to Approve |
| Change of a box (`/admin/puzzle-boxes/change/{id}`) | `puzzle_box_change` | next to Save the box / Decline |
| Time verification (`/admin/time-verification`) | `time_case` | on a **pending** card (Too fast / Too slow), next to Needs verification / Looks fine; on a **"Player replied"** card, under Looks fine - unmark / Keep it marked |

Not on: box-text mismatches (made by the image pipeline, admins-only while experimental), the direct puzzle edit (not a
review), puzzle cards' threshold and import cards' "all" decisions (they leave a case that is with the team out, below).
A marked case without an open reply has nothing to decide, so nothing to pass on.

Admins have no "Not sure" (nobody to pass it to - `EscalateModerationItemHandler` refuses).

## What happens

1. **Not sure** opens a modal: "Pass this to the team?" + an optional note "What makes it unclear?" (≤ 1,000
   characters) → `EscalateModerationItem` (one route under each queue's own path -
   `EscalateModerationItemController`: `/admin/puzzle-change-requests/{id}/not-sure`, `/admin/puzzle-merge-requests/…`,
   `/admin/puzzle-approvals/…`, `/admin/time-verification/…` - so the access_control rule that opens the queue to
   moderators opens this too). Refused when the item no longer waits, is with the team already, or is kept secret by a
   competition (answered like an unknown one).
2. The item **stays in its queue**, marked **With the team** (dark badge) and sorted to the end of the page
   (`WithTheTeamLast` - stable, per page). The queue counts in the key menu are unchanged.
3. For a moderator its page is **read-only**: the review form in a `<fieldset disabled>` (change requests, new puzzles),
   or the reported puzzles without the form (merge requests); no Approve / Reject / Merge; a banner says who passed it on,
   when, and their note. A picture card has its buttons disabled (`data-status="with_the_team"` - the keyboard skips it),
   a time card has no decision bar.
4. **Every deciding handler refuses a moderator** - `ModerationEscalationGuard::assertDecidable()` (throws
   `ModerationItemWithTheTeam`, a 409 that reaches the controller as itself): `ApprovePuzzleChangeRequest`,
   `RejectPuzzleChangeRequest`, `ApprovePuzzleMergeRequest` (also for every unapproved puzzle of the merge that is with
   the team as a new puzzle), `RejectPuzzleMergeRequest`, `ApprovePuzzle`, `MarkSolvingTimeSuspicious`,
   `TrustSolvingTime`, `KeepSolvingTimeSuspicious`. `MergeUnapprovedPuzzleController` refuses a moderator too (merging a new
   puzzle decides it), and `DecideImportTimeCases` leaves a case that is with the team out for a moderator (counted with
   the "changed meanwhile" ones). The controllers answer with a flash and the page again. An **admin**, and the
   **internal API** (`MergeDecisionSource::InternalApi` - admin by its token, whoever its reviewer player is), decide
   as usual.
5. An admin either **decides** it as usual on its page - nothing else to do - or **hands it back** ("Back to
   moderators", a required note → `ReturnEscalationToModerators`, admins only). Handed back, the moderators see
   **Back from the team** with the note on the item, can decide it, and may press "Not sure" again (a new row).
6. **The player who proposed it is never told** - for them it simply still waits. No notifications either way (Jan's
   default: the "Passed to the team" page is enough; revisit if moderators miss answers).

**A player's reply passed on** (a marked case on "Player replied": "The time is correct" without an answer, or an entry
that changed): the reply stays open - the player is neither answered nor told - and the time stays marked. The team sees
the reply and the moderator's note on the case; its answer (Looks fine - unmark / Keep it marked) reaches the player as
always. The case is locked for moderators on "Needs verification" too, where it is listed as well.

## "Passed to the team" - `/admin/escalations`

Key menu, for admins and moderators (own access_control rule `^/admin/escalations$` above `^/admin`; handing back,
`/admin/escalations/{id}/return`, stays admin-only). Two tabs:

- **Waiting for the team** - open escalations whose item still waits, oldest first; for admins "Decide" (the item's
  page; a time case opens on its own via `/admin/time-verification?case=<id>` - one with a player's reply as on
  "Player replied", with both answers) and "Back to moderators".
- **Answered** - decided or handed back, newest first, with what came of it: the item's own state (approved, rejected,
  already done, needs verification, looks fine, no longer in the queue …), who decided it and their note (a rejection
  reason, a time decision's note - of a time case what was decided last since it was passed on, from its decision log), or
  the admin's note when handed back. The moderators' way to learn the hard cases.

The admins' key-menu badge counts what waits (`AdminQueueCounts::$escalations`, a second statement of
`GetAdminQueueCounts`, admins only).

## Data model

`moderation_escalation` (`ModerationEscalation`): `subject` + `subject_id` (indexed together; no FK - four kinds of
item), `escalated_by_id` (SET NULL), `escalated_at`, `note`, `returned_at` / `returned_by_id` (SET NULL) /
`return_note`. Rows are kept.

**Open = not handed back. Nothing is written when the item is decided**: every reader checks that the item still waits
(`GetModerationEscalations` - change/merge request `pending`, new puzzle unapproved, time case `pending` or marked with
the reply it was made on still open), so a decision,
an outdated request, a merged or deleted puzzle all end an escalation without a write, and no decide handler had to
change beyond the guard. The guard itself runs only where the item still waits (the handlers check that first). At most
one open escalation per item (`EscalateModerationItem` is `SerializedByLock` on the item).

Not a `puzzle_moderation_decision` - passing something on is not a decision; the puzzle history does not show it.

**A time case the scan raises again** after it had ended (`SuspiciousTimeCase::reopen()` - pending again with a new
`detected_at`, nothing of the earlier decision carries over) leaves its earlier escalation behind: an escalation of a
time case counts only while `escalated_at >= detected_at` (`ModerationEscalationRepository::findOpen()`,
`GetModerationEscalations`; "Answered" says "Raised again since - new work").

**A marked time case** is with the team only for **the reply it was made on**: an open "The time is correct" of the mark
in force with `responded_at <= escalated_at`, or `player_edited_at <= escalated_at`
(`GetModerationEscalations::sqlReplyWithTheTeam()`, the same in `ModerationEscalationRepository::findOpen()`). An
escalation from the time the case was pending, or one whose reply is answered, is `settled`: it locks nothing and shows no
banner.

**The player replies again meanwhile**: "The time is correct" is sent once per mark, a second one changes nothing; another
person of the pair/team who replies too is shown on the card - in both cases the team keeps it. The player **fixes** the
time: the label goes and the case with it ("Corrected by the player"), a new detection is new work. Only an entry changed
outside the edit form after the passed-on one brings a marked case back to everybody ("Raised again since - new work").

**One case on its own** (`/admin/time-verification?case=<id>`) reads the case by its id, without the queue's filters -
so a moderator gets it only for a case passed to the team (escalations are never made for a secret puzzle); admins for
any case.

## Known ways around the lock (accepted)

- A moderator's **direct edit** of the puzzle (`/admin/puzzles/{id}/edit`) can give it every value an escalated change
  request proposes - the request then closes as "Already done" (`OutdatedPuzzleRequests`) and leaves the team's list.
  Direct edits are not reviews; blocking them would block every edit of a puzzle with a request waiting.
- The **internal API** decides escalated items without seeing the flag (it is admin by its token; its work lists do not
  say "with the team" yet).
- The internal API's **mark a time directly** (`MarkSolvingTimeSuspiciousDirectly`) marks a time whatever its case -
  admin only as well. The same message from a result's window is a moderator's and does respect the flag.

## Code

`EscalationSubject`, `ModerationEscalation` + `ModerationEscalationRepository`, `ModerationEscalationGuard`,
`EscalateModerationItem` / `ReturnEscalationToModerators` (+ handlers), `GetModerationEscalations` (`latestFor()` for the
queues and pages - one statement, `countWaitingForTeam()`, `waitingForTeam()`, `answered()`),
`ModerationEscalationOverview` / `ModerationEscalationListItem`, `WithTheTeamLast`, controllers in
`src/Controller/Admin/Escalations/`, the partial `templates/admin/_escalation.html.twig` (banner, button, modal) and
`templates/admin/escalations.html.twig`. Moderator guide: section 12 "When you are not sure" (+ a line in sections 3,
4, 5, 6 and 9).

## Tests

`tests/MessageHandler/ModerationEscalationTest.php` (escalate once, not by an admin, not a decided item; a player's reply passed on, answered by the team, handed back; every decide
message refused for a moderator; admin decides; internal API; hand back), `tests/Controller/Admin/ModerationEscalationControllerTest.php`
(the pages: change request, merge request + hand back, new puzzle + merge refused, time card + single case view, no
"Not sure" for admins, moderators cannot hand back), `TimeVerificationImportCardsTest` (an import card leaves the case
with the team out), `ModeratorAccessTest` (`/admin/escalations`), `GetAdminQueueCountsTest` (the badge).
