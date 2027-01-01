# Hidden names (one person's name off the public pages)

An organiser can hide one participant's name from the public. Every public page, venue screen, embed and API answer then says
"Hidden Puzzler" in place of the name. The time, the place and the round stay, so nobody else's rank changes. The organiser goes
on seeing the real name, marked "Hidden from public", and can show it again.

People do ask for this: official results are public, and a person may want their name out of them. Before, the only way was to
overwrite the name, and then the organiser lost it too.

## Jan's decisions (2026-12-31)

| Question | Decision |
|---|---|
| What the public sees | "Hidden Puzzler" (`secret_puzzler_name`, in all six languages) - the words the site already has for somebody who is not shown. "Name withheld" was turned down. |
| Who decides | The event's organisers and admins, for one person at a time. |
| The organiser's tables | Keep the real name. "It must always be there for them." |
| Names of everybody else | Stay in full. Short names only where the organiser chose them (`participant-names-privacy.md`). Short names for all by default were turned down. |
| Deleting a name for good | A second action, for admins only, on a formal request: the organiser does not see the name any more either. "Deleting a name" below. |

## The rule

**Wherever the event's short names would apply, a hidden name applies too - for that person, whatever the setting says.** So the
readers are the same ones, and an organiser, a judge, the check-in and one's own team mates go on reading the name.

- `competition_participant.name_hidden_at` (null = shown). Written through `CompetitionParticipant::hideName()` / `showName()`.
- `PublicNames::name($name, $isHidden)` is the one place that decides what stands there. The second argument is required, so a
  new reader cannot forget it. `GetPublicParticipantNames::sqlIsHidden()` is the column for the reader's own statement: no
  statement more anywhere.
- **Hidden from everybody**, friends and the person themself included. `linkedPlayerId` stays in PHP for "You" and the blocklist.
- **With the name goes** the profile (name, link, picture, code), the country and "This is me" / "Is this you?" / "Add to my
  profile" by name. A claim of a hidden name answers "ask the organiser"; the organiser's own link still connects the person.
- **A list ordered by name** puts hidden people last (`sqlOrder()`), or their place in the alphabet would tell the first letter.
- **Short names** are worked out without them, or "Ben St." would tell that there is another Ben.
- **A pair's or team's name**: "Team of <hidden name>" and a name with all words of the hidden name in it are left out, and the
  members stand there. Any other name is the team's own words and stays.
- **Rankings over several events**: hidden at one of the events = hidden in the ranking.
- A person who claims another name of the list, or joins under it, stays hidden there.

## The organiser's side

- Participants sheet: "Hide name from the public" / "Show name to the public again" in the row's ⋯ and in the person's panel (the
  only way on a phone), at once and with Undo. A mark beside the name, and the filter "Hidden from public" once somebody is.
- It is the sheet's field `nameHidden` (`'yes'` or null), so conflicts, Undo and the live update are those of every other field.
- Export: a column `hidden_from_public`, only when somebody is hidden. An import does not read it and leaves hidden people hidden.
- Cached standings, league tables and rankings over time start anew in the same request (`HiddenNamesLiveUpdates`), so the name is
  gone at once.

## Deleting a name

For a formal request (a person asks us, or a service writes for them) that hiding does not answer. **Admins only, cannot be
undone.** Time, place, rounds and team mates stay.

1. "Delete name…" in the row's ⋯ or the person's panel of the participants sheet. The page has the two addresses
   (`placesOfName`, `deleteName`) only for an admin, and both answer 403 to anybody else.
2. `GetPlacesOfName` looks through every event and everything else that keeps somebody's name, and lists what it found. All
   ticked; what belongs to a namesake is unticked. **A name of one word** ("Anna", "Anna K.") is many people's: only what is
   certainly theirs is ticked, the rest is listed unticked (`PlacesOfName::$isOneWord`). The person's own row and what is tied to it cannot be unticked. Below the
   list stands what only a person can deal with: a player account of that name, the event page's own text.
   The internal API starts from a name alone (`GetPlacesOfName::ofName()`): exactly the places asked for go, nothing by itself.
3. `DeletePersonName` (locks of every event and ranking among the places) looks again and deletes through `StoredNames`, one
   way per `NamePlaceKind`. It is not one of the sheet's changes: no receipt, no Undo.

**What stands there afterwards**: "Hidden Puzzler 4F2A". The four characters are made up for each deletion, so two deleted
people stay two people for a judge, a ranking and an import. The public pages of the event say "Hidden Puzzler"
(`name_hidden_at` is set too). Results the person had with other players, and results imported from a sheet, show it with
the characters. An External ID made of the name, or an address, goes too; a number or a code stays
(`PersonalExternalId`). The row is no longer linked to a player and has no country: the player's account itself is not touched.

**A pair or team that waits for its places** (`competition_team_registration`) keeps the other names and the account that was picked as written; the person is
"Hidden Puzzler 4F2A" there, and under that name on the event's list once the team has its places.

**Somebody else's registration that is not confirmed yet** (`guest_registration.teams`, `own_answers`) is deleted after 24 hours, but a
confirmation before that takes the names in it along to the team and the answers. So the name goes there too, and the rest stays as
written.

**How a name is compared**: folded, words in any order ("Doe, Jane" = "JANE DOE"), alone, after "Team" / "Team of", or in a
list of people ("Jane Doe & Ann Bee"). A name inside any other text is not found, and "Jane Doe Junior" is somebody else.

**It never comes back.** `deleted_name_key` = a keyed hash of the name (`DeletedNameKey`), so an organiser's list that still has
the name is recognised, and nobody can read or guess the name from the database:

| The list again | What happens |
|---|---|
| Participants file | The row is the same person; only rounds and pairs/teams are taken. The preview says that the name was deleted, and an External ID made of the name is not taken. A row whose External ID or participant ID is somebody else's of the same name is left alone (`DeletedNamesInFile`). |
| Results sheet | The row is the same result, times are updated (`DeletedNamesInResultsSheet`, team key `deleted:<hash>`). |
| List of ranking points | The line stays exactly as it is (`RankingListDiff::$nameless`). |
| Participants sheet | Name, country, e-mail, phone, "show the name" and linking a profile are refused (`name_deleted`). Note and External ID stay open. |

Also deleted: the person's country, e-mail, phone, note, registration answers, links, the change trail of the sheet and the
link log, the organiser's stored read of the results sheet (read again by "Check sheet") and the problems it found in it, and the partner's name in kept copies
of results (`NamesInKeptCopies`) unless one of the partner places was unticked. In those copies only a guest loses the name: a
player with an account of the same name keeps theirs.

**Not deleted, on purpose**: a player account (its owner deletes it), what players keep for themselves (messages, imported
files, notes, whom they lent a puzzle to), and the organiser's own spreadsheet. Backups lose the name as they expire.

**Copies outside the database**: the guests' answers of standings and leagues start anew (`HiddenNamesLiveUpdates`,
`LeagueLiveUpdates`); every other cached answer ends by itself within the hour, an uploaded participants file and the memo
of an unconfirmed registration within 24 hours, a drawn share picture within 48.

## Answering a request

The internal API finds a name and hides or deletes it (`docs/features/internal-api.md` "A person's name"), the participants sheet does the
same for one person at a time. Every real one needs Jan's yes for the exact places.

- **Hide first** (Jan, 2027-01-01: the organiser should keep the names in their sheets). It takes the name off the public pages and can be
  undone. The organiser's list is their own record, which we only keep for them.
- **Delete** when the person asks for more than that, or answers that hiding is not enough. Also the only way for a place that cannot be hidden
  (a result from a sheet, a partner somebody typed, a list of ranking points).
- **The reply says what was really done.** After hiding, never "deleted", "we hold no other data" or "it goes from the backups":

  > We have removed your client's name from the public page: [address]. It now says "Hidden Puzzler" there, in every language. The page itself
  > stays online because it holds the results of other people. The event's organiser still has the name in their own list of
  > participants, which the public cannot see. If your client wants it deleted there too, tell us and we will do it.

- Tell the organiser, without saying who asked through whom, and that they still see the name (hidden) or do not (deleted).
- Answer within a month. A service sends one request per language of the page: each gets its own reply.

## Not covered

- What a player shows themself: their own results on their profile, their offers and puzzles brought to an event.
- Results imported from a sheet (`event_imported_result`), names of partners typed by players, unofficial results typed by hand and
  not linked to the person: they are not the event's participants.
- Printed name tags, the video of a stream that already ran, search engines' copies.

## Guards

- `tests/DeletePersonNameEverywhereTest.php` - writes a made-up person into every place, deletes the name and reads every text
  and JSON column of the database for it. **A new column with "name" in it, and every new JSON column, fails there until somebody decides about it.**

- `tests/HiddenNamesCoverageTest.php` - every statement that reads a participant's name asks who is hidden, or says why its
  readers may see it.
- `tests/ParticipantNamesCanaryTest.php` - `testAHiddenPerson…`: every public surface, a guest and somebody signed in, with
  full and with short names. **A new public surface goes in there.**
- `tests/Value/ParticipantNames/ShortenedNamesTest.php` - `PublicNames` with hidden people and team names.
- `ApplyParticipantSheetChangesHandlerTest`, `tests/participants-sheet-core/changes.mjs`, `tests/participants-sheet-people/view.mjs`.
