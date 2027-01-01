# Pairs & teams

**Status: LIVE since 2026-09-20** (phases 1–4 of [`implementation-plan.md`](implementation-plan.md), history backfilled on production, all 6 locales). The add-form picker is the only way to say who solved it: its switch and the old co-puzzler rows were removed 2026-12-27 (`docs/features/feature_flags.md`).

Turns the people a time was solved with into a first-class thing: every pair / team result belongs to a
`puzzling_team` row, the add-time form gets a fast picker built on it, players get a "Pairs & teams" page,
and results can be filtered by pair / team.

## Why

- The co-puzzler UI is a stack of rows, each a text input + a native `<select>` that lists **favorites only**,
  unsorted, unsearchable. Anyone else is typed by hand as `#code`; guests are retyped (and mistyped) every time.
- Groups are frequent and repetitive, yet the site has no memory of them.

Production, 2026-09-20: 70,865 group times of 517k (14 %) · ~11,600 distinct compositions (6,663 pairs,
4,972 teams, max 11 people) · **65 % of compositions contain a guest without an account** · ~60 % of
compositions were used once · per tracker: median 2 compositions, p95 15, max 163 (645 group times).
So: guests are the main case, one-offs dominate the long tail, and per-player volumes are small enough
that everything per-player is computed live off an index (no counters, no materialisation, no cron).

## Decisions (settled with Jan)

| # | Decision |
|---|---|
| D1 | **A team is the exact set of people.** Same people = same team, member order irrelevant; different people = different team. No rosters. A team never changes members — editing a time's members moves the time to another team. |
| D2 | **Pair** = me + 1, **team** = me + 2 or more. One entity, category derived from size. The word is "Pair" everywhere (the puzzle-page tab "Duo" is renamed). |
| D3 | The name is **optional**, for pairs and teams alike. Unnamed is the normal case and must be fully convenient. |
| D4 | The name is **shared and public** free text, **max 50 characters**; any *registered* member may set / change / clear it; the other registered members are notified. Team pages and names follow the private-profile and blocklist rules. **No report button and no admin rename for now** — `named_by` / `named_at` record who set it; an abusive name is fixed by SQL if it ever happens. |
| D5 | **All history is converted**: every existing group time gets its (unnamed) team. |
| D6 | **A team with results cannot be deleted** — only named. Only a team with zero times (prepared ahead, never used) can be deleted. Deleting never touches results. |
| D7 | Free for everyone: creating, picking, naming, editing, the manage page, filters. **Members-only: stats and charts** on the team page. |
| D8 | The add form uses a **Solo · Pair · Team switch**, Solo pre-selected, one line at 320 px. It is a shortcut, never a constraint, and **always switchable** — a mis-tap must be recoverable with one tap and lose nothing. |
| D9 | Choosing co-puzzlers **must never disturb the add form**: no submit, no re-render, no navigation, no lost field values. |
| D10 | Performance is a requirement: a solo add-form render costs **zero** additional queries; existing pages do not get slower. |
| D11 | **Archive** (added 2026-09-21): one member keeps a pair/team out of *their own* shortcuts (picker + top of the manage page; for a pair the person too). Nothing else changes - results, team page, name, other members - and puzzling with the same people again brings it back on its own, inside the resolver's lookup (no extra query). It is the answer to "how do I delete this team" for a team that has results. |
| D12 | **Guests** (added 2026-09-21): a guest's name can be fixed (typo teams merge), and a guest can become a registered player - **only with that player's consent** (`GuestLinkRequest`: asked → notification → page → accept/decline). Results never land in somebody's history without their yes; a player who blocks the asker is never asked, and the asker cannot tell. **Since 2026-12-20 the player can start it too** ("Find results with you", the member whose results they are confirms; one copy per solve both saved): [guest-claims.md](guest-claims.md). |

### Why exact-set and not rosters (D1)

A roster ("Family" = 4 people, any subset counts) cannot be derived from history, is ambiguous when two
rosters fit one time, mixes head-counts in one ranking, and needs rules for members joining / leaving.
Exact-set has none of these problems and converts history without a single judgement call. Its cost —
"Family without Eva" is another team — is softened in the UI: the picker's identity line shows what the
current selection *is*, and the team page lists related teams (sub/supersets). A read-only "combined view"
can be layered on exact-set later; the reverse is impossible.

## Model

```
puzzling_team          id · composition_key (unique) · size · name NULL · created_at
                       · prepared_by_id NULL (set when created ahead on the manage page)
                       · named_by_id NULL · named_at NULL
puzzling_team_member   team_id · member_key · player_id NULL (RESTRICT) · guest_name NULL · position
                       index (player_id) · unique (team_id, member_key)
puzzle_solving_time    + puzzling_team_id NULL → puzzling_team (RESTRICT, indexed)
notification           + target_puzzling_team_id NULL (CASCADE) - PuzzlingTeamRenamed
```

- **`composition_key`** = sha1 of the sorted member keys joined by `|`. Member key = player uuid, or
  `g:` + normalised guest name (trim, collapse whitespace, lowercase, strip diacritics); two guests of the
  same name in one group are two people (`g:jana`, `g:jana#2`). One PHP implementation
  (`Value\TeamComposition`), used by live writes *and* the backfill. The picker's JS mirrors the guest
  normalisation only to match suggestions - the server is always the authority.
- The key is global, not per tracker: it always contains ≥ 1 registered id, so two families' "Eva" only
  collide when the registered members are identical too.
- **The JSON `team` column stays** as the display snapshot — the ~15 read queries built on it are untouched.
  `puzzling_team_id` is additive. Queries that selected `team ->> 'team_id'` (never populated in production)
  now select the column under the same `team_id` alias, so every result DTO carries the team id.
- **Resolution** (`PuzzlingTeamResolver`): lookup by key; a new team and its members are created in **one**
  `INSERT … ON CONFLICT DO NOTHING` statement outside the unit of work - two members saving the first time
  of a brand new team at once cannot fail each other. Cost per group time: 1 query (existing team) or 2 (new).
- Relax trackings are `puzzle_solving_time` rows too (`seconds_to_solve IS NULL`) — covered by the same column.
- Guest typos ("Grandma" / "Granma") make two teams. The picker suggests past guest names, which stops new
  drift; merging old ones is the later "rename guest / link guest to account" tooling (plan, phase 6).

## The add-form picker (UX spec)

```
┌──────────┬──────────┬──────────┐      320 px → 3 × 96 px, icon over label,
│    ◯     │   ◯◯     │   ◯◯◯    │      `ci-user` glyphs as on the puzzle-page tabs
│   Solo   │   Pair   │   Team   │      role=radiogroup, Solo checked server-side
└──────────┴──────────┴──────────┘
```

**Pair** — one list (for a pair, the team *is* the person), ordered by the times as a pair (see **Ordering**), counts are pair counts.
One tap → card collapses to `◉◉ Pair with Anna · 15 times together — Change`. Somebody else picked for a pair that has
Anna already is a question, never a quiet replacement: "Replace Anna, or make it a team?" (`askThird()`, a window with the look of
the site's questions, also in the apps). "Make it a team" = Anna and the new person, also when another team was put together before;
Cancel, Escape and Back change nothing.

**Team** — top teams (3+ people, one-offs never shown, "All ▾" expands in place), then people, then search.
After the first pick the team row narrows to teams containing *everyone selected*, phrased as what a tap adds
(`+ Grandma → Family · 42×`) — so a tap is always additive.

```
│ (◉ Anna ×) (◉ Petr ×)                             │
│ Team of 3 · 8 times together                      │ ← identity line, aria-live
│ COMPLETE A TEAM  [+ Grandma → Family · 42×]       │
│ PEOPLE  (👤 Grandma) (◉ Lena) (◉ Tom)             │
│ 🔍 Search a player or add a guest…                │
│ Name this team (optional)                         │ ← only when the team is unnamed
```

- **Search** is the one TomSelect control, single "add one" mode: answers typing only (the people worth offering
  unasked are the chips above it), local data first, remote all-player search from 2 characters, last option always `Add "…" as guest (no account)`. Chips are own markup
  (locked chip, avatar, guest icon). Local data = everybody the suggestions know (co-puzzlers incl. guests, favorites),
  added the moment they arrive - a guest is in no remote search, so this is the only way to type one beyond the
  visible row. They are listed before anybody from the remote search, in the order offered above; name, code and
  `#CODE` all match. `refreshThrottle: 0`: with TomSelect's default 300 ms a quick "Sarah⏎" met a closed dropdown and
  Enter added the typed text as a guest.
- **Identity line**: `Pair with Anna · 15 times together` → `Team "Family" · 42 times` → `New team — first time
  together`. Makes exact-set self-explanatory and tells which leaderboard the time lands in.
- **Ordering** everywhere (picker people + teams, Pairs & teams page): whoever the player puzzled with in the last
  `GetCoPuzzlers::RECENT_DAYS` (30) days first, latest first; everybody else by how often; the recency-weighted score
  (each shared time `1 / (1 + age_days / 60)`) only breaks ties. In Pair mode all three are the pair's own (last pair
  together, pair count, pair score) - a team last week does not make somebody your pair partner. The picker re-sorts
  in JS with the same window, handed over as `data-copuzzler-picker-recent-days-value`. Measured on production
  2026-10-05: the suggestions statement takes ~5 ms for the player with the most pairs/teams (161 teams, 428 rows),
  favorites ~1 ms for 97 of them; followers play no part.

### Never disturb the form (D9)

- Pure client state; **the hidden `group_players[]` inputs are the single source of truth** and the wire format
  is unchanged (`#CODE` or guest name) — handlers, API and `ppm_validator` keep working.
- Nothing is saved before the time is: the team name is one more field of the add form (`team_name`), applied
  by the handler in the same transaction.
- No Turbo frame, no Live Component, no modal route, no nested `<form>`. All controls `type="button"`.
  **Enter in the search never submits the add form.** Nothing in the card navigates ("Manage my teams" → new tab).
- Only two read-only `fetch` GETs (suggestions, remote search); failure degrades to a hint, typing `#code` and
  guests still work.
- Chips rebuild from the hidden inputs on `connect()` → 422 re-render, browser back and bfcache restore the
  group. Inputs are never `disabled` (the TomSelect restore race, fixed c6054122).

### One input = one person; nothing typed is lost (2026-10-08)

A player typed "Anna, Ben, Clara" and added it as one guest: the result was saved as a *pair* with a guest of
that name. Before that, she typed the names, tapped Save without adding them, and the time stayed solo without a
word - TomSelect empties its box when it loses focus, and the server never sees the mode, only the chips.

- **Commas split people everywhere.** `PuzzlersGrouping::splitInputs()` is the one reading of the co-puzzler
  inputs on the server (the group, the first-try rules, the pace check's head count, the picker's chips on a
  re-render); the picker splits the same way (`typedPeople()`): the search offers "Add 3 people: Anna, Ben,
  Clara", several people in Pair mode switch to Team, Undo removes them again.
- **A name has at most 250 characters** (`TeamComposition::LONGEST_GUEST_NAME`): the guest's key, "g:" + the name, is a column of 255.
  Longer was an error page; now every form that takes the inputs asks `PuzzlersGrouping::hasTooLongName()` and says it like any other
  mistake. Names nobody typed there (an organiser's list, a profile) are cut in the key and the pair's list, the result keeps them whole.
- **A submit is stopped** (`guardSubmit()`, a capture listener on the surrounding form - the one place the picker
  touches the form) while text typed into the search was not added (remembered from TomSelect's `type` event), or
  Pair/Team holds nobody. TomSelect empties its box on blur; the picker puts the text back so it stays visible,
  focuses the box itself when it is clicked (TomSelect never does for a box holding text) and reopens "Add …". The card shows the typed text
  with "Add …" (a part matching a known player's name is that player) and "Clear the text"; the player saves again.
- Guests saved combined before this: `myspeedpuzzling:split-combined-guests` (dry run unless `--write`) moves their
  results to the pair/team they really are; the emptied team goes with `cleanup-empty-puzzling-teams`.

### Always switchable (D8)

Each mode keeps an in-memory stash (pair partner · team selection · typed name); the hidden inputs mirror the
*active* mode only. Switching = showing the other stash, never clearing. The highlighted option is always the
mode the player chose; what the group *is* (a team mode with one person is a pair) is what the identity line
says - and what the server re-derives from the head-count on the next render.

| Tap | Result |
|---|---|
| Solo → Pair / Team | Card opens with that mode's previous state, or empty suggestions |
| Pair (Anna) → Team | Anna carried over as first chip |
| Team (A, P, E) → Pair | Pair list opens with A, P, E first ("Which one?"); team selection stays stashed |
| → Team again | A, P, E and the typed name are back |
| anything → Solo | Card collapses, inputs emptied, stash kept — Pair / Team restores it |

The switch is the undo. Inside the card: a removed chip reappears first in the people row; a multi-add (team
tap) shows an inline "Undo" on the identity line. No confirm dialogs. Limit: after a 422 re-render only the
active (submitted) selection survives.

Edit form by a non-tracker member: the tracker is a locked chip "(tracked it)"; switching to Solo shows the
quiet line "You'll no longer be part of this time" (existing rule, see `group-time-editing.md`).

### Performance (D10)

Solo is pre-selected and the card closed → **no suggestion query on page render**. Suggestions load from
`GET /{_locale}/my-co-puzzlers.json` on the first Pair / Team tap (prefetch on `pointerenter` / `touchstart`);
the card opens instantly with skeleton chips. Edit form, 422 re-render and `?team=` deep link fetch on connect.

## Pages

- **Profile → "Pairs & teams"** (`/en/pairs-and-teams`): tabs Pairs / Teams; card = avatars, name or member
  names, count, last together; inline rename; "Add time" (`?team=<id>` deep link); "Results"; "New team"
  (same picker, optional name); one-offs collapsed under "N groups you puzzled with only once"; search when long.
- **Team page** (`/en/teams/{id}`): members, times, puzzles solved together, related teams; stats / charts
  members-only. Every group row on the site links here.
- **Filters**: profile solved-puzzles lists get a "with…" select (`?team=<id>`); puzzle detail pair / team tabs
  get a "My pairs / teams only" switch.
  - The "with…" select narrows the Pair and Team tabs only - the Solo tab keeps every solo result (a member's
    profile opened from a team page used to look as if they had no solo results); "Reset" clears it too.
  - "Only first tries" / "Only unboxed" (members) work on every tab of the profile and the puzzle leaderboard and
    stay on across tabs (2026-10-08, asked by two players). A pair/team result's own `first_attempt` flag is the
    filter - it means everybody's first try (`first-try-integrity.md`). A row (puzzle + exact people on a profile,
    the people on a leaderboard) is kept when one attempt matches, and that attempt leads and places it, as on Solo;
    with both switches on it must be one attempt that is both (`PuzzlesSorter::filterGroupedByAttempt()`,
    `groupPuzzlesByTeam()`).

### A player added by mistake (2026-11-02)

A puzzler typed "Julia, Jennifer" meaning her friend Jennifer, a guest in two of her earlier teams; the result got a
stranger's account named "Jennifer" instead, who wrote to us. With several names typed at once, `typedPeople(input,
true)` → `knownByLabel()` turned a name into a registered player when it matched *exactly* - from the player's own
people **and from the search's hits of that session**, and never a known guest. Now `knownByLabel()` matches only
the player's own people (`this.known`: co-puzzlers, favorites, whoever they added in this form); anything else stays
a guest. Picking a search hit (tap, or Enter on the highlighted hit) still adds that account - a visible choice.
Fixing such a result: the internal API `POST /internal-api/solving-times/{timeId}/members/{playerId}/replace-with-guest`
(`ReplaceGroupMemberWithGuest`, [`internal-api.md`](../internal-api.md) "Pairs and teams") - the player becomes the
guest in that one result. The player can also leave by editing the result (any registered member may,
`group-time-editing.md`).

## Guests, archive, cleanup (2026-09-21)

- **`PuzzlingTeamMemberConversion`** is the one place that changes who a member *is*: `playerToGuest()` (account
  deletion), `renameGuest()`, `guestToPlayer()`. Each rewrites the member row, recomputes the composition key,
  **merges into the team that already has that key** (times move, the survivor inherits a name it lacks) and -
  for the two guest operations - rewrites the group snapshot of every affected result, so pages and the team
  agree. Scope is always "the pairs/teams the acting player is a member of": nobody edits another player's guests.
  One person is never in a team twice: a rename/link that would collapse two members of one team is skipped for
  that team.
- **Guests tab** (`/pairs-and-teams?show=guests`): rename, and "They have an account now" (player code) →
  `RequestGuestLink` → `GuestLinkRequested` notification → `/pairs-and-teams/guest-link/{id}` (GET only shows:
  who asks + the results it is about) → `AnswerGuestLink`. Asking again replaces the open question; only the
  asked player can open or answer it, once. The player is found **by name or by player code**
  (`guest_link_picker_controller.js`, added 2026-10-08 after a puzzler's feedback): TomSelect fills the same `code`
  field the plain input posts (no JS = type the code), started only when the section opens. Order = a name like
  the guest's (same name, then same first name, also searched on the server as soon as it opens), then favorites,
  then the other co-puzzlers (`my_co_puzzlers`, fetched once per page), then everybody from
  `player_search_autocomplete?format=co-puzzler`. Guests and the player themselves are never offered.
- **Cards show every member**: names on the manage page wrap (`text-break`), never `text-truncate` - a cut-off
  list hid who is in a big team. The unclaimed people of an imported event team have no name: "Anna, +2"
  (`event-results-import/README.md`, "Display").
- **Archive**: `puzzling_team_archive (team, player)`; `GetCoPuzzlers` flags `archived` per viewer, the
  manage page folds them under "Archived". `PuzzlingTeamResolver::resolve(..., usedByPlayerId:)` deletes the
  archive row inside the lookup statement.
  - **The picker leaves archived things out of what it offers, never out of what it knows** (2026-10-08): the
    `my_co_puzzlers` payload keeps every team, archived ones flagged `archived`, and every person. Before, an archived
    pair took its person out of the payload altogether - a puzzler's favorite vanished from the shortcuts, from the
    search's local results and from the names of her other teams (and tapping such a team added it without her).
    Now an archived team is not offered but still recognised when put together by hand, every team names all its
    members, the search finds everybody, and the person of an archived pair is not offered in Pair mode, nor in
    Team mode - **unless a favorite** (the rule lives in `copuzzler_picker_controller.js`, so a × applies at once).
    `pickTeam()` adds all of a team or nobody.
  - **× on what the picker offers**: on each team (Team mode) and on each person whose pair with the player exists
    (Pair mode) - archives that pair/team for the player right in the form, `ArchiveCoPuzzlerTeamController`
    (`POST /{_locale}/my-co-puzzlers/archive`, stateless CSRF `copuzzler_archive`, JSON only, `archive=0` = Undo),
    "“…” is hidden from your suggestions (Pairs & teams → Archived). Undo". It comes back by itself the next time the
    player adds or edits a time with exactly those people (the resolver's `usedByPlayerId`) - a teammate adding the
    time does not bring it back for them.
  - Counts read "Name (20)", never "20×": next to a × the count must not look like another one. Favorites carry a
    star in the people row and in the search's options.
- **Put together ahead only with people the player may see** (2027-01-01, `PreparePuzzlingTeamHandler`): nobody private to them
  (`PrivateProfileAccess`'s rule: the allow list, no block either way) and nobody they blocked themselves. The answer is one
  sentence for every reason and names nobody. Somebody who blocked the player, or a block an admin made, is **not** refused - the
  refusal would give the block away; the pair is saved and gets no time anywhere. A pair/team with results is found and named
  as ever, and the add form takes everybody as before.
- **Cleanup**: `myspeedpuzzling:cleanup-empty-puzzling-teams` removes teams with no result, no name, no preparer,
  older than a day. Manual; nothing depends on it.
- **API**: result rows carry `team_id` + `team_name` (nullable, read-only, appended). Nothing renamed.

## Predictions for pair and team results (2026-10-27; shown since 2026-12-12)

The solo columns of a pair/team result stay empty (`puzzle_solving_time.predictable` NULL); its shown prediction is the
`group_shown` row ([`docs/features/pair-team-predictions/README.md`](../pair-team-predictions/README.md)). Next to it the
model's daily rows, never shown themselves: predictors `group` and `group_baseline` of `solving_time_prediction`
([`docs/features/puzzle-intelligence/README.md`](../puzzle-intelligence/README.md) "Pair and team predictions",
storage: [`prediction-history.md`](../puzzle-intelligence/prediction-history.md) "Pair and team predictions"). What it
takes from this feature:

- **The pair/team is the `puzzling_team`** (D1, the exact set of people): its synergy - how much faster or slower these
  people are together than their solo paces combined - is learned from that team's earlier results only, as of each
  result. Another set of people (one more guest, one fewer member) is another team with its own synergy; what the
  registered members showed in their other pairs/teams (results where everybody is known) is the new team's starting
  point.
- **Guests have no pace**: a guest - and a registered member without a pace at the puzzle's size before the solve - is
  "unknown" and counts with the known members' mean rate; a pair/team with unknown members has its own coordination
  constant and a lighter shrinkage of its synergy, which then carries the unknown member's pace (measured as of each
  solve: the synergy of pairs/teams with an unknown member spreads twice as wide - SD 0.17 vs 0.08 log - and is more
  reliable, split-half 0.89 vs 0.78). A result whose members are all unknown is not predicted.
- **Merges and renames** (guest rename/link, player deletion): a time that moves to another team is predicted again
  (the stored rows carry what they were made for - `group_prediction_input`), and the replay learns the merged
  team's synergy from all its results.
- **Repeats** after the same pair/team's own earlier time on the puzzle start from that time.
- These daily rows are read by no page; the add stores the shown one itself. They are
  written by a daily command of their own (`myspeedpuzzling:fit-group-prediction-model`, switch
  `PREDICTION_GROUP_ROWS`).

## Rules that touch existing features

- **Blocklist**: every new query returning other players embeds `HiddenPlayers::sqlExclude()` /
  `sqlExcludeTeam()` and is registered in `BlocklistQueryCoverageTest`; new pages go into `BlocklistCanaryTest`.
- **Private profiles**: `PrivateProfileAccess::sqlIsPrivate()` instead of raw `is_private`; new pages go into
  `PrivateProfileCanaryTest`, queries into `PrivateProfileQueryCoverageTest`.
- **Group time editing**: any member edit re-resolves the team; the group is still assembled around the tracker.
- **Player deletion**: the deleted member becomes a guest *inside the team* (member row converted, key
  recomputed, merge on collision) — the same primitive the later guest tools use.
- **Puzzle merges**: times move with their `team_id`; nothing to do.
