# Photos of an import

Built 2026-12-21. Puzzle Tracker's export has a `Photos` column with a link per solve. Some links lead to a photo the
player uploaded there, some to the app's own catalogue picture. The player's own photos can come here.

## What the player does

A card "Your photos" on the import's page and on the page of a finished "Add" (`data_import/_photos_card.html.twig`) says
how many of the player's photos are not here yet, and has one button, "Bring my photos". Nothing is fetched before
that press. The card then says how many are still on their way, how many came, how many Puzzle Tracker no longer has, and
offers "Try again" for those that did not come through. Pressed once, it holds for the import: the photos of rows added later come by themselves.

It works for imports made before this was built too - the links were always stored with the rows. No new file is needed.

## Which photos

- **Only the player's own uploads** (`PuzzleTrackerPhoto`): one host, one bucket, one kind of path. The catalogue pictures
  are Puzzle Tracker's, not the player's - never fetched.
- **For a result that is on the profile** - made by the row, or one the row was recognised as (`already yours`). A waiting
  row's result is a hint of the pairing (same day, time and piece count), maybe another puzzle's: it counts only when the
  puzzle is the very one or it came from an earlier import - somebody who typed everything by hand gets the photos too.
- **For a puzzle the player only owns**, as a photo of their copy (`AddCopyPhoto`) - of the item in the main collection,
  also one that came there when an unlisted puzzle was matched.
- **Also of a row added before the link was read**: a row something was made of is never parsed again, so after a re-read its
  link is in `cells` only. The query takes `parsed.pictureUrl`, else the cell that holds an own upload; the row is not touched.
- **Not for a puzzle kept as unlisted**: it has no place for a photo; the card says how many wait and links to the list. The link stays with the row, and once the puzzle is
  matched with one of the catalogue the photo comes by itself. Not for an event's imported result either (nobody but the
  organiser changes it).
- **Never where a photo is already** (`has_photo`) - asked right before each photo and again when it is stored
  (`onlyWithoutPhoto`), so a photo the player adds in that moment wins.
- **Once per row** (`data_import_row.photo`: `trying`, `added`, `has_photo`, `gone`, `failed`; null = not tried). A photo the player
  removes later does not come back. Undo of the row clears it, so the photo comes again with a new "Add".

## How it is stored

Every photo goes through `AddPhotoToResult`, the way a photo added by hand goes: checked to be a picture, scaled, its
metadata (the GPS position included) removed. **It is private**, also when the player shows new photos to others: years of
old photos are not published at once (Settings has "show older photos" for that). A registered partner of a shared result
sees its photo, as always. The token is the md5 of the link, so the same photo is never stored twice on a result.

Nobody is told anything: no notification, no feed event. `achievementsLater` keeps the achievements from being
recalculated per photo; `FetchImportPhotosHandler` asks for them once per person at the end.

## The work

`BringImportPhotos` (the press) stamps `data_import.photos_asked_for_at` and queues `FetchImportPhotos` on `imports`: at most
20 photos or 8 seconds a turn, then the message sends itself again, so other players' imports take their turns in
between. `FinishImportBatch` queues it for later rows; `ReadWaitingImports` (every 5 minutes) queues it again when photos
wait and nothing moved for a quarter of an hour (`photos_alive_at`, stamped by `QueueImportPhotosAgain`). With nothing left
the import is settled (`photos_settled_at`) and the safety net does not look at it, until an Add or a matched puzzle makes
a new place. If photos wait on a settled import all the same, the card shows the button again, never "on their way".

A row is marked `trying` before its photo is fetched. A later turn that finds the mark knows its turn died with that photo
(a picture too large for the worker) and gives it up as `failed`, so one photo never holds up the rest. ImageMagick may use
256 MB in this handler and works on the disk beyond that. `gone` = can't be brought: 403, 404, 410, over 15 MB, not a
picture; any other answer is `failed`
and can be tried again.

## Safety

- `ImportPhotoFile` requests one known host over https, follows no redirect, refuses a private address and pins the
  checked one, stops at 15 MB and after 20 seconds.
- **The link is the key to the photo** (it carries a token). It is never shown, logged or put into an exception: the
  fetcher answers with an outcome instead of throwing, its HTTP client is one of its own (no request log, no HTTP span),
  a failure is logged with the row's id and the exception's class only, and parameters that carry the link are
  `#[\SensitiveParameter]` - code below logs whole exceptions (a storage failover), and Sentry keeps the arguments of frames.
