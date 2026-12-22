# "That guest was me": finding results saved with you as a guest

Part of [Pairs & teams](README.md). Jan's decisions 2026-12-20, from a player whose partner had saved their pairs with
them as a plain name (a guest) while the player had saved some of the same solves as their own.

## The two ways a guest becomes a player

A guest is a name without an account in somebody's pairs and teams (`puzzling_team_member` with `player_id` NULL,
member key `g:<folded name>`). It becomes a registered player through `GuestLinkRequest`, and only with a yes from
whoever did not ask (`GuestLinkRequest::answerer()`):

| `asked_by` | who asks | from where | who answers |
|---|---|---|---|
| `member` | a member of the pairs/teams | Guests tab, "They have an account now" | the player |
| `guest` | the player themselves | "Find results with you" | the member, because the results are theirs |

`requester` is always the member whose pairs/teams hold the guest and `target` the player, whoever asked. A yes runs
the same conversion (`PuzzlingTeamMemberConversion::guestToPlayer()`), XP and achievements follow.

**Never the asker answers.** `AnswerGuestLinkHandler` and `GetGuestLinkRequests::forAnswerer()` both go by the
direction: a claimant opening their own claim gets a 404.

## The page: Find results with you

`guest_claims` (`/{_locale}/pairs-and-teams/find-me`, signed in, noindex), `GetGuestClaims`:

- **Whose names.** The player's profile name and the names they are linked under at events
  (`competition_participant.name`), plus up to three names typed on the page (`?name=`, kept in the address only,
  never stored). `GuestNameFit` folds them like a guest's member key and cuts nicknames into words (camel case and
  digits split: "PuzzlingDocKatie" gives "puzzling", "doc", "katie"). A guest fits when their whole name is one of the
  names, or their first word is one of the words (3 letters or more). A fit only decides what is shown; the other
  person always confirms.
- **Whose results.** Never everybody's. The people the player puzzled with as registered players, their favourites,
  one person picked by code (`?person=`), and **whoever saved a pair/team result with a guest that is a solve the
  player saved too**. That last source matters most: a partner who only ever saved the player as a guest is in neither
  list. On production (2026-12-20), co-members and favourites reached 21 of the 39 cases where a guest's name fit and
  the player had the same solve.
- **"The same solve"**: same puzzle, same day (`COALESCE(finished_at, tracked_at)`), both timed, at most 10 seconds
  apart (`GetGuestClaims::SAME_SOLVE_MAX_GAP_SECONDS`, two people's clocks).
- **Left out:** a person blocked either way or private to the player (the whole person, so "nothing found" tells
  nothing), secret puzzles (`hide_until`), results waiting for verification (they are not the player's yet), teams
  the player is in already, and a guest whose member said no to the player's claim before. The player's own "no" to a
  member's question does not stop them claiming later.
- Candidates are sorted by "solves you saved too", then by count. Waiting claims are listed on top with "Message X".

`guest_claim_preview` (`/find-me/{partnerId}?guest=g:…`) shows the results, the solves both saved and the button.
**If the member already asked the player about this guest, it redirects to that question** instead (two questions
waiting for each other would never be answered; the handler refuses a crossed claim too).

## "X has to confirm"

The page says it plainly and suggests telling them in person: "X has to confirm it, because the results are theirs.
We'll send them a notification and a push on their phone. It's quicker if you tell them yourself too."

- `ClaimGuestPlace` → `ClaimGuestPlaceHandler`: the guest must be in the member's teams and the player not in them
  already; a block either way, or an earlier "no" to this claim, is a silent no-op (the claimant sees a claim waiting,
  as with a question to somebody who blocks the asker); at most 20 claims waiting per player.
- The controller runs `GetGuestClaims::preview()` first: a blocked or private person is a 404, the same as a guest
  who does not exist.
- Notifications `GuestClaimRequested` (to the member, push category Together, opens the answer page) and
  `GuestClaimAccepted` (to the player). No e-mail yet: the unread digest covers chat only (build order, step 2).

## One solve, one result

Both people often saved the same solve: the member as a pair with the guest, the player as their own result. Jan:
keep exactly one. **The member's result stays** (it names both people once the guest is the player) and **the
player's own copy goes** (`GuestClaimDoubles`, `SolvingTimeDeletedVia::GuestLinkKeptPartnersResult`):

- Only a copy the player saw listed: for a claim the copies that existed when the player asked (`tracked_at <=
  requested_at`; the member may answer weeks later), for a member's question the ones listed on the page where the
  player says yes.
- Only a copy that carries nothing of its own: no comment, no photo (cover or `result_photo`), no event, round or
  series pick, no comment or applause from others (`result_comment`, `result_reaction`), no first try or unboxed mark
  the kept result does not carry, no other registered person in it, tracked by the player (`canBeDeletedBy()`).
  Anything else stays and the page says so ("has something of its own, like…"); the player can delete it on "Review
  your results".
- A block either way made after the question leaves it unanswerable (`AnswerGuestLinkHandler`, the same 404 the page
  and the hidden notification give).
- The player's private field values and album entries move to the kept result first (`CustomValuesOfRemovedCopy`,
  `GalleryEntriesOfRemovedCopy`, as for a duplicate). Each copy's XP is compensated and achievements recalculated.
- Everything is read before the first change: the plan before `guestToPlayer()`, which rewrites the kept result by SQL.

A yes also removes every other open question about the same guest, either way. A question about a guest that is
already somebody gets a 404.

## Where it is found

An entry point is a link and adds no statement to the page:

- **Pairs & teams**, a card above the tabs ("Find results with you").
- **Review your results**, a line at the bottom.
- **The data import**, a line under "I'm done with this import": an import cannot know pairs a partner saved.
- The notification and its push, for the member.

Many own solo results into a pair at once: built 2026-12-21 in My data (`docs/features/my-data.md` "Many at once: who
solved them").

## Not built yet (build order of the proposal)

1. An e-mail plus one reminder for questions and claims nobody answered (48 of 54 open questions on 2026-12-20 were
   older than 14 days).
2. "Your guest may be X" on the Guests tab (the member's side of the same matching).
3. The import calling the player back with these candidates.
4. Names at events on one screen.
5. Widening the teammates' duplicate detection to near copies (1-10 s apart).
