# Who has it open - two moderators on one item

With several moderators working the queues at once, two of them can open the same change request, merge request or
new puzzle and both work on it. Jan, 2026-12-04, before inviting the moderators: **first inform, then refuse** - show
who else has the item open, and refuse the later of two decisions with a clear message. No claims, no locks (a claimed
item nobody releases blocks everyone), no Mercure (a one-minute heartbeat is enough for a handful of moderators).

## What a reviewer sees

- **On the item's page**, above the review: *"Anna has this open right now - they may be deciding it."* (several
  names: "Anna and Petr have this open right now - one of them may be deciding it."). The line refreshes every minute
  with the heartbeat, so somebody opening the item after you shows up too.
- **In the queue**, on the item's row: a light badge with an eye icon and the name(s) (the title says the full sentence).
- **When somebody decides the item while your page is open**, the next heartbeat replaces the line with *"Anna
  approved this 2 minutes ago. Reload"* and stops.
- **When you decide it anyway**, after somebody else did, nothing of yours is saved and you land on the item's page
  with *"Anna rejected this 3 minutes ago. Your rejection was not saved."* (or "You approved this …" when it was you, in
  another tab; "This was closed as already done …" for an outdated request; "This puzzle is no longer in the queue -
  merged into another puzzle or removed." for a new puzzle). English only, like the review pages.

Covered: change requests, merge requests, new puzzles - their pages (`/admin/puzzle-change-requests/{id}`,
`/admin/puzzle-merge-requests/{id}`, `/admin/puzzle-approvals/{puzzleId}`,
`/admin/puzzle-boxes/change/{id}`) and their queues. Not covered on purpose: the
picture review grid and time verification - one-click cards, many on a page; opening the page says nothing about one
item. Their decisions are refused the same way when somebody was first (the picture card says who; a time card
"changed meanwhile").

## How it works

- `moderation_presence_controller.js` on the item's page (`templates/admin/_moderation_presence.html.twig`, only while
  the item waits) posts a heartbeat 1 s after the page opens and then every minute to
  `POST …/{subjectId}/presence` (`ModerationPresenceController` - one route under each queue's own path, so the
  access_control rule that opens the queue to moderators opens this too; session CSRF token `moderation-presence`).
  The answer is the line itself - the controller replaces its content. A hidden tab keeps beating (a merge review means
  puzzle pages in other tabs); a page with no pointer, key, input, scroll or visibility change for 15 minutes stops
  beating until it is used again. Leaving the page (Turbo navigation = `disconnect()`, or `pagehide`) sends
  `leave=1` by `sendBeacon` → `LeaveModerationItem` deletes the row.
- The heartbeat first reads where the item stands (`GetModerationItemDecision` - one statement, secrecy as on the
  pages: an item the reviewer cannot open answers 404). Still waiting → `RecordModerationPresence` (upsert of the one row
  per item and reviewer) and the others' names (`GetModerationPresence::othersOn()`); decided → the reviewer is removed
  and the answer is the "decided" line with `data-final`.
- `moderation_presence` (`ModerationPresence`): `subject` (`EscalationSubject` - the same list of reviews as "Not sure"),
  `subject_id`, `player_id` (FK, `ON DELETE CASCADE`), `last_seen_at`; unique per subject, item and player. A reviewer
  counts as present while `last_seen_at` is within `GetModerationPresence::ACTIVE_SECONDS` (180 s - one missed beat of a
  throttled hidden tab is fine). Rows a page could not remove (a closed laptop) are deleted by their reviewer's next
  heartbeat once older than a day (`RecordModerationPresenceHandler`) - no cron. Both messages are `SerializedByLock` on
  the player (two tabs never insert the row twice).
- The queues read every row's names in one statement (`othersOnEach()`); the item pages one more statement.

## Refusing the later decision

Every decide handler checks that the item still waits, under a lock that keeps two decisions of one item apart:

| Item | Check | Lock | Refusal |
|---|---|---|---|
| Change request (approve, reject, picture card) | `status = pending` | the puzzle (`PuzzleRecordVersion::lockKey()`) | `PuzzleChangeRequestAlreadyReviewed` (409) |
| Merge request (approve, reject) | `status = pending` | the merge request (`ApprovePuzzleMergeRequest::requestLockKey()`) - approval also the survivor | `PuzzleMergeRequestAlreadyReviewed` (409) |
| New puzzle | `approved = false` | the puzzle | `PuzzleAlreadyApproved` |
| Puzzle record (any save) | `PuzzleRecordVersion` the form was loaded with | the puzzle | `PuzzleChangedMeanwhile` (422) |

Until 2026-12-04 a merge request's **rejection** had neither the check nor a lock - a late "Reject" overwrote an approved
merge's status (and told the reporter) - and two approvals choosing different survivors locked different puzzles. Both
fixed here; the internal API answers 409 for a merge request already decided (approve: was 422).

The controllers turn a refusal into the sentence of `DecidedMeanwhile` (from `GetModerationItemDecision`) plus "Your …
was not saved." and redirect to the item's page (the approval queue for a new puzzle), which shows the decision. The same happens when the item was decided before the late form even reached the handler: the item pages answer a POST to a decided item with that redirect (before 2026-12-04 they rendered the decided page with 200, which Turbo drops - the reviewer saw nothing happen; found in the browser walk).

## Code

`ModerationPresence` + `ModerationPresenceRepository`, `RecordModerationPresence` / `LeaveModerationItem` (+ handlers),
`GetModerationPresence`, `GetModerationItemDecision` + `ModerationItemDecision`, `DecidedMeanwhile`,
`ModerationPresenceController`, `templates/admin/_moderation_presence.html.twig` (page line),
`templates/admin/_moderation_presence_badge.html.twig` (queue badge), `assets/controllers/moderation_presence_controller.js`.
Moderator guide: "Day to day", "Working at the same time as others".

## Tests

`tests/MessageHandler/ModerationPresenceTest.php` (one row per reviewer, others by name without the viewer, leave,
the active window, stale rows deleted by the next heartbeat, a late merge rejection/approval refused, the shared lock
key), `tests/Controller/Admin/ModerationPresenceControllerTest.php` (the line and the queue badge, leaving, an open page
learning who decided, a late merge rejection naming the decider, the new-puzzle page, 404 and CSRF).
