# Photos of an import

Built 2026-12-21. Puzzle Tracker's export has a `Photos` column with a link per solve. Some links lead to a photo the
player uploaded there, some to the app's own catalogue picture. The player's own photos can come to their results here.

## What the player does

A card "Your photos" on the import's page and on the page of a finished "Add" (`data_import/_photos_card.html.twig`) says
how many photos there are for results that have none, and has one button, "Bring my photos". Nothing is fetched before
that press. The card then says how many are still on their way, how many came, and offers "Try again" for those that
did not come through. Pressed once, it holds for the import: the photos of rows added later come by themselves.

It works for imports made before this was built too - the links were always stored with the rows. No new file is needed.

## Which photos

- **Only the player's own uploads** (`PuzzleTrackerPhoto`): one host, one bucket, one kind of path. The catalogue pictures
  are Puzzle Tracker's, not the player's - never fetched.
- **Only for a result that is on the profile** - made by the row, or one the row was recognised as (`already yours`). A
  photo of an owned-only row, or of a puzzle kept as unlisted, is not brought: there is no result to put it on.
- **Never where a photo is already.** The result keeps the player's own choice (`has_photo`).
- **Once per row** (`data_import_row.photo`: `added`, `has_photo`, `gone`, `failed`; null = not tried). A photo the player
  removes later does not come back. Undo of the row clears it, so the photo comes again with a new "Add".

## How it is stored

Every photo goes through `AddPhotoToResult`, the way a photo added by hand goes: checked to be a picture, scaled, its
metadata (the GPS position included) removed. Who sees it follows the player's own setting for new photos.
The token is the md5 of the link, so the same photo is never stored twice on a result.

Nobody is told anything: no notification, no feed event. `achievementsLater` keeps the achievements from being
recalculated per photo; `FetchImportPhotosHandler` asks for them once per person at the end.

## The work

`BringImportPhotos` (the press) stamps `data_import.photos_asked_for_at` and queues `FetchImportPhotos` on `imports`: at most
20 photos or 8 seconds a turn, then the message sends itself again, so other players' imports take their turns in
between. `FinishImportBatch` queues it for later rows; `ReadWaitingImports` (every 5 minutes) queues it again when photos
wait and nothing moved for a quarter of an hour (`photos_alive_at`).

## Safety

- `ImportPhotoFile` requests one known host over https, follows no redirect, refuses a private address and pins the
  checked one, stops at 15 MB and after 20 seconds.
- **The link is the key to the photo** (it carries a token). It is never shown, logged or put into an exception: the
  fetcher answers with an outcome instead of throwing, its HTTP client is one of its own (no request log, no HTTP span),
  and a failure is logged with the row's id and the exception's class only.
