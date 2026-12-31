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
| Deleting a name for good | A second action, for admins only - not built yet (docs/TODO.md). |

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

## Not covered

- What a player shows themself: their own results on their profile, their offers and puzzles brought to an event.
- Results imported from a sheet (`event_imported_result`), names of partners typed by players, unofficial results typed by hand and
  not linked to the person: they are not the event's participants.
- Printed name tags, the video of a stream that already ran, search engines' copies.

## Guards

- `tests/HiddenNamesCoverageTest.php` - every statement that reads a participant's name asks who is hidden, or says why its
  readers may see it.
- `tests/ParticipantNamesCanaryTest.php` - `testAHiddenPerson…`: every public surface, a guest and somebody signed in, with
  full and with short names. **A new public surface goes in there.**
- `tests/Value/ParticipantNames/ShortenedNamesTest.php` - `PublicNames` with hidden people and team names.
- `ApplyParticipantSheetChangesHandlerTest`, `tests/participants-sheet-core/changes.mjs`, `tests/participants-sheet-people/view.mjs`.
