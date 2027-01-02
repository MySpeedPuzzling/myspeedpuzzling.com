# Result photos: up to 5 photos, "Show to others", a YouTube video

Design of record for more than one finished-puzzle photo per result, for showing them to other people, and for one
YouTube video per result. Jan decided everything below on 2026-12-06. The visual proposal is the design canvas
"Result photos: up to 5, public toggle" (claude.ai artifact `c79dd7d5-ff36-495e-b329-79c7abee77b0`; its artboards are
also in the delivering session's scratchpad as `*.dc.html`).

Status: **phase 1 built** (2026-12-06, "As built: phase 1" below), **phase 2 built** (2026-12-07, "As built: phase 2"
below), **phase 3 built** (2026-12-07, "As built: phase 3"); phase 4 (video) to do. Today, before this, a result has one photo (`puzzle_solving_time.finished_puzzle_photo`)
and only whoever may edit the time sees it (`_player_solvings.html.twig` `is_owner`, `puzzle_result/_body.html.twig`
`isEditableBy`).

## 1. Decisions (Jan, 2026-12-06)

| Topic | Decision |
|---|---|
| Photos per result | **Up to 5, for everybody** (not members-only - no membership benefit, no new binary) |
| Phone form | **Layout A**: one row of 64 px square thumbnails + an "Add" tile (camera icon); the first is the **cover**; progress / Waiting / Retry per tile; the Add tile goes at 5/5; × removes; tapping a photo makes it the cover |
| Desktop form | the dropzone while there is no photo, multi-file; from the first photo on the thumbnails (96 px) with the Add tile stand in its place - one way to add at a time, and photos are dropped anywhere on the row; drag to reorder; more than 5 dropped = the first 5 kept + a line saying how many were left out |
| "Show to others" switch | one switch per result covering its photos **and** its video; shown only once a photo or video is in (smart forms); **starts off on every new result** unless the player set their own default in Edit profile ("Show new photos to others", default off) |
| Older photos (~69k, uploaded owner-only) | stay private; Edit profile offers one opt-in button "Show all N older photos to others" |
| Switch look | web: the site's Bootstrap switch (coral); **iOS app**: the iOS switch shape (51 x 31) right of its label, brand coral; **Android app**: Material 3 switch (52 x 32, check in the thumb), brand colour - `is_ios()` / `is_android()` |
| Puzzle page | a small camera with the count on leaderboard rows (opens that result with its photos) **plus** a quiet "📷 N player photos" link under the puzzle's box to the "See all" grid, only when public photos exist. **Changed 2026-12-07 (Jan)**: the first build's row of miniatures at the top of the leaderboard column was "too disturbing - it should not be the first thing users see"; the puzzle comes first, the photos are one tap away |
| Profile | a visitor sees the camera with the number of photos on each result row (`result-row.md`) and the row "Photos · N · See all" (Jan 2026-12-07: the profile keeps its row, only the puzzle page has a link) |
| Viewer | the site's lightGallery (zoom); iOS app: swipe down / round × closes; Android app: system Back closes it first (existing `overlay` bridge component); a "⋯" / "⋮" menu with **Open the result** and **Report photo** (no Share). Zoom waits for the photo: none while it loads or when it failed (`assets/viewer_zoom.js`) |
| Video | **YouTube only, one per result**; any YouTube address (watch, youtu.be, Shorts, start time) - we keep only the 11-character video id; an extra tile in the same row (not one of the 5 photos), play badge; collapsed behind "Add a YouTube video" |
| Video playback | web: youtube-nocookie player in the viewer, loaded **only on tap**; **both apps: a tap opens YouTube outside our WebView** (no Google player inside the app - the store privacy answers stay as they are). Note: with today's binaries an off-site link opens Hotwire's in-app browser (iOS SFSafariViewController, Android Custom Tab), not necessarily the YouTube app itself - confirm what the shells do before building it and ask Jan if a true app hand-off needs a new binary |
| Video thumbnail | fetched **once, server-side, when saved** (`https://i.ytimg.com/vi/<id>/hqdefault.jpg`) and stored in our bucket - served like any other picture, so a visitor's browser never calls Google by opening a page and the image proxy needs no change |
| Moderators | whoever reviews a time (time verification case card) sees its photos **and video even when the switch is off** |
| Legal | the privacy policy's "Photos you upload" (V2 text, in force since 2026-12-03) gets lines for public photos (by the switch, revocable), the YouTube player loading on tap, moderators seeing a time's video - 6 locales; the feature does not wait for them |
| Rollout | phases ship to production as soon as each is ready; feature flags are not required (the separate save step keeps a kill switch) |

## 2. Data model - new tables only

`puzzle_solving_time` (a hot table, ~520k rows) gets **no new column**, and `AddPuzzleSolvingTime`,
`AddPuzzleTracking`, `EditPuzzleSolvingTime` and their handlers stay unchanged (the add form must never break).

- **Photo 1 = the cover** = `puzzle_solving_time.finished_puzzle_photo`, through the unchanged form field
  `finishedPuzzlesPhoto` and the unchanged handlers. The image pipeline, the photographer badge, the share card, the
  duplicate merge and the time verification keep reading it as today.
- **`result_photo`** (new): id (uuid7), `puzzle_solving_time_id` (FK, `ON DELETE CASCADE`), `path`, `position` (2-5),
  `upload_metadata` jsonb (the same privacy-safe summary as the cover, `UploadedImageMetadata`), `created_at`.
- **`result_media`** (new, one row per result that has any of it): `puzzle_solving_time_id` (PK + FK cascade),
  `photos_public` bool, `youtube_video_id` nullable, `youtube_thumbnail_path` nullable, `updated_at`.
- **Player default**: one boolean on the player ("show new photos to others", default false) - a new column on
  `player` with a constant default is a metadata-only change in Postgres; or its own small table if simpler.
- Migrations are generated with `doctrine:migrations:diff` **against a `_migcheck` scratch DB built from the committed
  migrations** (never the dev DB - `project_migration_diff_local_drift`), read line by line, purely additive
  (blue-green deploy: the old version runs against the new schema for a while).

## 3. Write path

- Every photo uploads in the background exactly as the cover does today (`docs/features/photo-uploads/README.md`:
  presigned PUT into the PhotoStash, `photo_stash[<field>]` tokens, stall watchdog, retries). Photos 2-5 come **only**
  through the background upload; if it cannot work the form falls back to today's single photo (the cover) and Save
  still works - the plain form is the floor. Never a multipart fallback for photos 2-5.
- The client decides which token is the cover before submitting (reorder needs no server swap at add time).
- **Photos 2-5, the switch and the video are saved in a separate step after the result was saved** - its own message
  + handler (fail-open: it logs with `'exception' => $e` and tells the player on the next page, it never makes the save
  fail), idempotent on the form's automatic resend (same result id → same rows), with a kill switch env var (default on).
  A 422 of the form restores **all** kept photos (cover + extras) like `FormPhotoStash` does for the cover.
- Photos 2-5 go through the **same optimise-and-strip path** as the cover (`ImageOptimizer`, metadata summary) - a
  public photo must never carry GPS or serials.
- `PhotoStash::MAX_PER_PLAYER` 20 → 50 (5 photos x several results kept for 24 h).
- Edit-time modal: the same row and switch (an existing cover can be replaced or removed; "make cover" on an existing
  result may use one named method on `PuzzleSolvingTime` from the separate handler - never from the form's handlers).
- Multiscan quick-add keeps one photo (the cover) in v1.
- Data export carries all photos and the video link.

## 4. Who sees what (read side - `.claude/rules/queries.md`)

- Public = the result's switch on **and** the viewer may see the result unmasked:
  - blocked either way (`HiddenPlayers`) → nothing;
  - private profile (`PrivateProfileAccess`) → only people on the allow list; masked rows carry no photo, no photo URL,
    no player id (`project_masked_rows_leak_ids`);
  - pair/team: one row, the player who added it owns the switch; shown only where the whole result shows unmasked
    (no member hidden from the viewer);
  - secret / unrevealed competition puzzles, placeholder puzzles → never;
  - a result of an **online round without the box picture** (Unboxed, the round or one puzzle of it) → nobody but the
    result's own people until that round is over for everybody, the extra time included (2026-12-29, below);
  - a result that needs verification (suspicious time) keeps its photos on the result itself but is left out of the
    photo grids (puzzle, profile) until the case is settled;
  - imported results have no photos.
- Only stripped renditions (imgproxy presets, square crops for miniatures), never the uploaded original (older originals
  may carry EXIF/GPS).
- New surfaces go into `BlocklistCanaryTest`, `PrivateProfileCanaryTest`, `DraftCanaryTest` (and the canary greps the
  player id on masked rows).
- The owner and moderators reviewing a time always see everything.

## 5. Reports and removal (Apple 1.2, Google Play UGC)

- "Report photo" (and the video) in the viewer opens the existing report form (`docs/features/content-reports.md`)
  against the result, with the reason "Inappropriate picture" (today offered only for profiles) and the photo's id.
- Admin "Remove photo" / "Remove video" on `/admin/moderation` next to the report: removes the row **and deletes the
  stored object**; the doc must say what happens to URLs already served (`img.` is behind Cloudflare and the images
  cache - purge or accept the cache lifetime, and say which).
- `content-reports.md` and `docs/features/mobile-apps/store/privacy-answers.md` (P3 row) are updated: finish photos are
  a report surface now.

## 6. Pages

- Puzzle page: a quiet "N player photos" link under the puzzle's box, rendered only when a cheap count says there are
  public photos; it opens the "See all" grid page (paginated; newest results first, each result's cover first, each
  miniature with its player's avatar). Leaderboard rows: a camera (and a video mark) with the count, opening the result
  detail with its photos. (The first build had a lazy row of miniatures at the top of the leaderboard column - replaced
  by the link on 2026-12-07, Jan: the gallery must not be the first thing people see.)
- In the apps the puzzle page and the profile are class B (`NativeSnapshotPolicy::REFRESH_ROUTES`): the link is plain
  page markup, so the refresh's morph keeps its count current (no frame to reload). Never stale data (Jan's rule).
- Profile: the camera with the number on each result row, the photo row "Photos · N · See all", "See all" grid.
- Result detail: all photos + the video.
- Time verification case card: photos + video for moderators.

## 7. Platforms

- Phone form: `accept="image/*"` + `multiple` on the photo input. iOS shows its own menu (Photo Library allows several,
  Take Photo, Choose File); Android: Hotwire 1.4.1's `FileChooserDelegate` reads `multiple` and offers the camera (the
  system Photo Picker = the skipped R2-9 change, not part of this). This is the R2-9 option A change the add form
  needed a phone walk for: walk the full add flow in the iOS Simulator and the Android emulator (`msp_pixel`,
  `docs/features/mobile-apps/development.md`) - photo, several photos, camera, a 422, a resend, a slow network.
- No new app binary for photos.

## 8. Phases

1. **Up to 5 photos, private** (owner-only display, as today): tables, upload of 5, form rows (phone + desktop), edit
   modal, separate save step, 422 restore, stash cap, owner's profile rows / result detail show all, export.
2. **Show to others**: the switch (+ player default, + bulk button for older photos), visitor display on the profile and
   the result detail, the viewer, per-photo report + admin remove, privacy lines, canaries, moderators' case card.
3. **Puzzle page**: miniature row + "See all" grids (puzzle + player), leaderboard camera marks, the class B refresh change.
4. **Video**: the YouTube field, id parsing, thumbnail fetch, tile + viewer + apps hand-off, report/remove, moderators.

Then: `LEGAL_TEXTS_V2` flag cleanup (`docs/features/feature_flags.md`), separately.

## As built: phase 1 (2026-12-06)

Up to 5 photos per result, still seen only by whoever may edit the result. Nothing of `puzzle_solving_time`, the form
types, `AddPuzzleSolvingTime` / `AddPuzzleTracking` / `EditPuzzleSolvingTime` or their handlers changed; without
JavaScript (or with the switch off) the form is the single photo field it was.

- **Table** `result_photo` (`ResultPhoto`, `ResultPhotoRepository`; migration `Version20261207000910`, additive): photos
  2-5 with `position` 2..5, the privacy-safe `upload_metadata` summary, FK `ON DELETE CASCADE`. `result_media` is not
  built yet (it carries the switch and the video - phases 2 and 4). The `photo` → path rule: a stored photo 2-5 is
  `players/<tracker>/<timeId>-<token>.<ext>` - deterministic, so the form's resend finds what it stored and stores
  nothing twice (no token column needed).
- **Form row** `templates/result_photos/_form_row.html.twig` + `assets/controllers/result_photos_controller.js`, included
  by `_solving_time_form.html.twig` (add page, edit page, edit modal) whenever `ResultPhotosForm::forForm()` gives a
  state. The form's own `finishedPuzzlesPhoto` input stays the picker (`multiple`, hidden behind the Add tile;
  `accept="image/*"` + a camera icon on iOS, `accept="image/*"` on the web, **no `accept` in the Android app** - see
  "Platforms as walked"), with a **"Take photo" tile** before the Add tile on Android (Chrome and the app's newer
  binaries - "Camera on Android" below); tiles 64 px on touch screens, 96 px + drag to reorder on pointer devices
  (`(pointer: fine)`), where a dropzone stands in place of the Add tile while there is no photo (`render()`); tap a tile = make it the cover, × removes, a failed tile with a retry taps to resume. Each
  photo uploads in the background like the cover always did (`assets/photo_upload.js`, field `resultPhotos` for the
  telemetry); more than 5 picked = the first ones that fit + a line saying how many were left out. Photos are shrunk
  **one at a time** (a promise queue in the controller; each is decoded whole into a canvas, and five 24 MP photos at
  once can make a phone's web view kill the page and the typed form with it) - the later tiles show "Preparing" and
  Save waits for them. A photo picked here can be **cropped / turned** (a crop button in the tile's corner, the page's
  `image_editor_controller.js` through its `image-editor:edit` event - file in, edited file out, uploaded instead; the
  cropped photo keeps what its original's EXIF said; one opened window gives one photo, only to the field that opened it:
  `ImageEditorScriptTest`) - where the single photo field had it: the add and edit pages, not
  the edit modal (no modal on a modal), and not for photos already stored or kept from a refused submit (no file in the
  browser). The tile body is a `div role="button"` (Enter/Space work), not a `<button>`: Firefox starts no drag on a
  button.
- **Wire format** (plain inputs next to the Symfony form, written by the controller right before the request -
  `ResultPhotoRef`): `result_photos_present=1`, `result_photos[]` in order = `form` (only first: the photo of the form's
  own field), `upload:<token>`, `stored:<path>`; `result_photos_left_out=N` (photos that could not be uploaded). On the
  add form the cover still travels as `photo_stash[finishedPuzzlesPhoto]` (or as the file) and is stored by the
  unchanged handler. `submit_prevention_controller.js` asks the row for its uploads (`result-photos:collect`) and lets it
  write its inputs (`result-photos:commit`) - Save waits for every photo, as for the cover.
- **Separate save step** `ResultPhotosForm::saveSubmitted()` - the controllers' last step after the result is saved (also
  in the "already saved" branch of a resend); never throws (logs `'exception' => $e`, flashes
  `result_photos.flash.save_failed` / `.not_saved`). `StoreResultPhotos` (`HandledOutsideTransaction`: restores each
  stash token, checks it with `FinishedPuzzlePhoto::constraint()`, strips it with `ImageOptimizer` + the
  `UploadedImageMetadata` summary, writes it) → `ArrangeResultPhotos` (`SerializedByLock` per result: the first photo
  is the cover through `PuzzleSolvingTime::coverPhotoArranged()`, the others become rows 2..n, the rest is deleted;
  photographer badges recalculated when the cover appears/disappears) → the removed objects go through
  `DeleteUnreferencedStoredFiles` (`GetStoredFileReferences` knows `result_photo`). Edit with the file fallback: the
  old cover can stay as photo 2 (`coverBeforeEdit()`).
- **422**: `forForm()` rebuilds the row from the refs - the cover from `FormPhotoStash`, photos 2-5 from their stash
  tokens (preview made on the spot); a photo whose token expired is counted and said.
- **Stash cap** `PhotoStash::MAX_PER_PLAYER` 20 → 50.
- **Time budget** of the save step (`StoreResultPhotos::TIME_BUDGET_SECONDS` = 20): it runs inside the Save request, so
  once 20 s are spent (slow object storage) no further new photo is started - the rest is counted as not saved (the
  same flash) and a warning is logged; the first new photo is always tried, and the automatic resend stores the rest.
- **A kept cover without the script**: the refused (422) add *and* edit form carry the kept first photo in the form's
  own `photo_stash[finishedPuzzlesPhoto]`, so a browser without JavaScript still saves it; with the script the row's
  commit replaces it (`upload:<token>` on the edit form).
- **Read side** (still owner-only): `ResultPhotoPaths::sqlColumn()` (photos 2-5 as JSON, only for a row with a cover)
  in `GetPlayerSolvedPuzzles` (profile rows: the camera with their number, all photos in the lightGallery, under the same
  `is_owner` as the cover) and `GetPuzzleResultDetail` (gated in SQL to the viewer who may edit the result: tracker or
  team member); `extraPhotos` on `SolvedPuzzle`, `SolvedPuzzleDetail`, `PuzzleResultAttempt`. Only imgproxy renditions
  (`thumbnail` filter) are shown.
- **Export**: results column `more_photo_urls` (space-separated URLs of photos 2-5, the last column).
- **Kill switch** `RESULT_PHOTOS` (default 1, `docs/features/feature_flags.md`); also off while `DIRECT_PHOTO_UPLOADS`
  is off (photos 2-5 travel only as tokens).
- Tests: `tests/Controller/ResultPhotos/ResultPhotosFormTest.php` (add + resend, EXIF stripped, left-out flash, 422,
  edit arrange/remove, no-script edit, kill switch, who sees the photos), `ResultPhotoRefTest`,
  `StoreResultPhotosHandlerTest`; the readers are classified in the coverage tests.
- Loose ends: `docs/TODO.md` "Result photos".

### Platforms as walked (2026-12-06)

Walked against an isolated copy of the dev data (`php -S` on the branch, a `_test` clone of the dev DB):

- **Web in Chrome, a 606 px window and a 1280 px frame** (a mouse, so both in the pointer layout - the touch layout A
  was walked on the Android emulator only): several photos picked at once, tap = cover, × removes,
  drag to reorder (pointer devices), a 422 (no time) restores all three in their order, Save while uploads run waits
  ("Uploading photos… N %") and saves all of them, a store that cannot be reached = the cover goes with the form and
  photo 2 is marked "Not uploaded" - Save then stores the result with the cover from the file and says on the next page
  that a photo was not uploaded; the edit page and the edit modal arrange, add and remove; the owner's profile row
  shows "+N" and the gallery all photos, the result detail all photos.
- **Android app** (emulator `msp_pixel`, debug build of this branch pointed at the walk server): with
  `accept="image/*"` Hotwire 1.4.1's `FileChooserDelegate` offers **Camera** + Photos, but the camera fails silently:
  `ACTION_IMAGE_CAPTURE` is refused ("Permission Denial") while the app has not been granted the `CAMERA` permission
  its manifest declares (online competitions) - most players never granted it - and the shell never asks for it here.
  With the permission granted the camera works, `multiple` included (a fresh page; a page where the capture had just
  been refused took a second try). The Photo Picker returned 3 photos fine. So the Android app keeps
  the picker it always had (no `accept` = the Files picker, no camera), with `multiple`: 3 photos picked at once, cover
  changed, a 422 restored all three, Save stored cover + 2. Making the camera work is a shell change (TODO).
- **iOS**: the branch's Debug build was built and launched in the iOS Simulator (iPhone 17, iOS 27.2) against the walk
  server, but this Mac has no Simulator app window (headless `simctl` only) and no tap tool, so nothing could be
  tapped (no XCUITest attempted); the flows were walked in Chrome with the iOS app's user agent instead (606 px
  window, mouse = pointer layout; `accept="image/*"` +
  `multiple`, camera Add tile, app markup): 3 photos, tap = cover, a 422 restored all three in order, Save stored
  cover + 2 in that order. The Simulator has no camera anyway - Take Photo with `multiple` needs a real iPhone (TODO).
- **Resend**: the exact request of a saved add form sent twice more (one answered with the redirect, one followed) -
  both answered with the saved result, still cover + 2, no other result.
- A puzzle picked by hand stays chosen after a 422; puzzles set by script (`tomselect.setValue()` before the brand's
  puzzles had loaded) came back empty - an artifact of the scripted walk, the same with `RESULT_PHOTOS=0`.

### Review round walk (2026-12-07)

After the review fixes (one photo shrunk at a time, crop / turn in the row, `div` tile body, the kept cover on the edit
form, the time budget), against the isolated copy again:

- **iOS app in the Simulator** (iPhone 17, iOS 27.2, the branch's Debug build pointed at the walk server, driven by a
  local XCUITest - not committed, site-gated walks like `SignOutWalkTests`): the Add tile opens the system menu
  **Photo Library / Take Photo / Choose Files** (`multiple` + `accept="image/*"`); three **HEIC** photos picked at once in
  the system photo picker came in as JPEG tiles, uploaded in the background, crop buttons on each, touch layout ("Tap a
  photo to make it the cover"); tap = cover; Save with a brand and a puzzle but no time = the server's 422 ("Please
  enter the time") with all three photos kept in order. The last step (typing the time and saving in the app) was not
  finished: the Mac was under heavy load from other work (load average ~80, the walk server answering in 5-13 s) and the
  scripted typing into the number field misfired; saving itself was walked in Chrome and on Android before. Not
  verified: Take Photo (the Simulator has no camera) and a real iPhone's memory limits (the Simulator does not enforce
  them) - TODO.
- **Web in Chrome** (pointer layout): 6 large photos (4000×3000, 3.9 MB) dropped on the picker at once - 5 tiles, "Only
  5 photos fit - 1 was left out", at most **one** photo decoded at a time (instrumented); crop + turn of photo 2 in the
  image editor replaced and re-uploaded it; drag to reorder, tap = cover, Enter on a focused tile = cover; a 422 kept
  all four in order and Save stored cover + 3; the edit page: a new photo made the cover, a 422, then Save - the new
  cover stored, the old cover and the other three kept as photos 2-5; **Save right after picking 5 photos** (three still
  waiting to be shrunk): the button showed "Uploading photos…", waited for all of them and stored cover + 4.
- **Retry tap and a slow network** (Chrome, the Android app's user agent - no `accept`, the `+` Add tile): PUTs made
  to fail after 2 s - both tiles "Waiting" with "The connection dropped - trying again…", then "Tap to try again";
  the store back, a tap on the tile body = the upload resumed and finished. Every PUT held 8 s: Save on the edit page
  right after adding a photo showed "Uploading photos…", waited and stored it as photo 5.
- **Crop while saving**: the crop button hides and the edit is refused while the form is being saved (a crop then would
  abort the upload Save waits for and the photo would go without file or token) - checked in Chrome.
- Not finished in the Simulator: the cover going with the form as its file when the store cannot be reached (the
  presigned endpoint could not be pointed away for the PhotoStash in the time box) - walked on the web before.
- Without the script, the edit form's 422 + resubmit is covered by
  `ResultPhotosFormTest::testAnEditWithoutTheRowKeepsTheNewCoverOfARefusedSubmit`, the time budget by
  `testThePhotosStepStopsStartingNewPhotosOnceItsTimeIsSpent`.
- Not re-walked this round: the Android emulator (the review changes are platform-agnostic JS; the host was overloaded)
  and Firefox (not installed - the drag from a `div` tile body is the documented way for Firefox).

### Camera on Android (2026-12-12)

Tester report, confirmed by Jan on his phone: "Add photo" offered no camera any more, in Chrome on Android and in the
Android app. What the pickers do (sources read, not guessed):

- **Chrome on Android** (`ui/android/.../SelectFileDialog.java`, Chromium main): an `accept` made only of `image/` (or
  `video/`) types goes to the photo picker (`shouldUsePhotoPicker()` → `isSupportedPhotoPickerTypes()`), on Android 13+
  the system's own media picker (`preferAndroidMediaPicker()`), which has **no camera**; `multiple` only becomes
  `EXTRA_ALLOW_MULTIPLE`. An input without `accept` gets the old chooser with the Camera intent; `capture` on an image
  input opens the camera at once (`captureImage()`). Before phase 1 the photo field had no `accept` (Camera + Files);
  phase 1 (#640, 23d9dc9d4) gave the web `accept="image/*"` - so the camera went. Android below 13 gets Chrome's own
  picker instead.
- **The Android app** (Hotwire Native Android 1.4.1, `CameraCaptureDelegate.allowsCameraCapture()`): a Camera entry
  only for `image/*` / `image/jpeg` (or `capture` with nothing accepted), always inside a chooser, never at once. The
  field has never had `accept` in the app, so the app never offered a camera here (same rule in 1.2.4); with
  `accept` its camera failed silently while the app had not been granted `CAMERA` (above).
- **iOS** (WKWebView / Safari): `accept="image/*"` shows Photo Library / Take Photo / Choose File, `multiple` included.

Fix, per platform:

- **Web**: the gallery stays `accept="image/*"` + `multiple` (on Android 13+ the system photo picker - several photos
  at once), and a **"Take photo"** tile (`bi-camera`, `result_photos.take_photo`) before the Add tile opens a second
  input `accept="image/*" capture="environment"` without a name (the camera at once; its photo joins the row through
  `addFiles()` like a picked one and is never sent itself). The tile is in the web markup always and shown by the
  controller only on Android (`/Android/i` in the user agent) - iOS and computers keep one Add tile. Without the
  script it stays hidden (the plain field, as before).
- **Android app**: the shell's `PhotoCamera.kt` (`MspWebChromeClient` on every web screen): an image input with
  `capture` opens the camera at once (`TakePicture` into Hotwire's file provider), any picker Hotwire would give a
  Camera asks for the `CAMERA` permission first (as Chrome does), refused = the picker without the Camera entry (all
  files). It advertises `photo-camera`; only then does the form show "Take photo" in the app - older binaries keep the
  file picker without a camera (the field stays without `accept` in the app either way, so the gallery tile never
  asks for the camera). Rules unit-tested in `FileChooserCameraTest`. Needs the next binary.
- **Android app, the fields that take one photo** (2027-01-02: the box of a new puzzle or of a round's puzzle, a profile's
  or an artist's picture): their words say "Take a photo or pick one from your device", yet without `accept` the app
  opened only its files. They have no "Take photo" tile, so here the app's own chooser offers the
  camera: `photo_field_attributes()` (`PlatformTwigExtension`) gives `accept="image/*"` to an app with `photo-camera`
  and nothing to anybody else - an older app's camera fails without a word, Chrome's picker for `image/*` has none.
  What a field accepts by itself stays (a logo, a suggested change: `image/jpeg` in it offers the camera too). The organisers' forms of an online event (`as_before`) follow after
  28 February 2027 (docs/TODO.md). `PhotoFieldCameraTest`.
- **iOS**: unchanged - one Add tile with the system menu (Take Photo is in it).

The shell change is app-wide: every image input in the app (copy photos, event photos, admin pictures) asks for
CAMERA the first time its picker opens, multiscan's `capture` button opens the camera at once instead of a chooser,
and a player who refused gets the all-files picker there. Refused for good ("don't ask again"), "Take photo" opens
that picker - pointing to the app's settings (`app-settings`) would be a follow-up.

Verified: `ResultPhotosFormTest` (markup per platform), `ResultPhotosCameraScriptTest` (the real controller in jsdom
on the form rendered for Android Chrome, the app with and without `photo-camera`, iPhone Safari, the iOS app and a
computer: where the tile shows; a taken photo becomes a tile with its upload, the form hears no change, five photos
hide both tiles, the commit sends it as the cover's token), `NativeContractTest` (`photo-camera` on the web and in the
shell), the Android workflow (build, `FileChooserCameraTest`, lint). Not walked on a phone yet - the shell's glue
(`WebPhotoCamera`, `MspWebChromeClient`, `PickerWithoutCamera`) has no test of its own (docs/TODO.md).

## As built: phase 2 (2026-12-07)

"Show to others": a result's photos can be seen by other people. Still nothing of `puzzle_solving_time`, the form types,
`AddPuzzleSolvingTime` / `AddPuzzleTracking` / `EditPuzzleSolvingTime` or their handlers changed.

- **Tables** (migration `Version20261207032617`, additive): `result_media` (`ResultMedia`, `ResultMediaRepository`) =
  `puzzle_solving_time_id` (PK + FK `ON DELETE CASCADE`), `photos_public`, `updated_at` (the video columns come with
  phase 4); `player.show_new_result_photos` (bool, default false - metadata-only in Postgres); `content_report.photo_path`.
- **The switch** (`_form_row.html.twig`): plain inputs next to the Symfony form (a hidden `result_photos_public=0`, then
  the checkbox `=1`), shown only to the result's tracker (`ResultPhotosFormState::$public` null for anybody else - a
  teammate's edit form neither shows nor changes it) and only once a photo is in (the row's controller shows / hides
  it). It opens as stored, or - on a new result / a result without a row - as the player's default; a 422 keeps what
  was submitted. Each platform its own look: the site's Bootstrap switch (web), the iOS switch 51 x 31 right of its
  label (`is_ios()`), the Material 3 switch 52 x 32 with a check in the thumb (`is_android()`) - `_forms.scss`
  `.result-photos-public-*`. Saved by the separate step: `ResultPhotosForm::saveSubmitted()` → `SetResultPhotosPublic`
  (tracker only; "off" is saved **before** the slow photos so a photo the player hid is hidden whatever happens to
  them, "on" after them; a row is written only for a result that has a cover; never throws - a switch that could not
  be saved is told, `result_photos.flash.switch_failed`). No row = private, whatever the default says. An older result
  (photos, no row) opens off because nobody decided: saving its edit form with the switch untouched writes nothing
  (`SetResultPhotosPublic::$offLeavesUndecided`), so "Show all older photos" still covers it - only "on", and "off"
  after that, are decisions. **No photo, no row**: the row goes when the last photo goes (the form, a moderator's
  removal), and a duplicate merge that hands a copy's cover to the kept result hands over the copy's decision too
  (`KeepDuplicateCopyHandler::takeOverShowToOthers()` - a copy without a row leaves the kept one without a row).
- **Settings → Privacy** (until 2026-12-17 Edit profile), "Photos of your results" (`#result-photos`): "Show new photos to others" (`ChangeResultPhotosDefault`,
  `ResultPhotosDefaultController`; the switch submits itself - Turbo gets a toast and the page stays where it is, without
  the script a Save button and a redirect) and, while any result of theirs has photos without a row, "Show all N older
  photos to others" (`GetOlderPrivateResultPhotos::countFor()` = cover + photos 2-5 of those results;
  `ShowOlderResultPhotosToOthers` = one `INSERT … SELECT … ON CONFLICT DO NOTHING` over the player's own results as
  tracker with a cover, never imported ones - a genuine bulk operation, the comment says why; a result switched off by
  hand keeps its "off" row; Turbo confirm first).
- **Who sees them** (`ResultPhotosVisibility`, the one SQL fragment): `sqlShownToOthers()` = a `result_media` row with
  `photos_public`, not an imported result (`created_via = 'event_import'`), the puzzle not hidden (`hide_until` /
  `hide_image_until` in the future - raw dates, so approved placeholders count too), its online round without the box
  picture over (next bullet) and nobody of the result masked
  for the viewer (tracker and every registered member checked with `PrivateProfileAccess::sqlIsPrivate()`); blocked
  players are left out by the calling query (`HiddenPlayers`). `sqlVisibleToViewer()` = whoever may edit the result
  (`sqlEditableBy()`: tracker or team member, the signed-in player inlined as a checked uuid) OR shown to others - used
  by `GetPlayerSolvedPuzzles` (profile rows: the camera with their number) and `GetPuzzleResultDetail` (every photo). A result that
  needs verification keeps its photos there (it is shown on the profile and the result detail anyway). Only imgproxy
  renditions are put in the page, never the original.
- **An online round without the box picture** (`UnboxedRoundPhotosHold::sqlHeld()`, one more condition of the same
  fragment, 2026-12-29): an online result is on the profile seconds after Done, with its photo, while others of the round
  still solve without the picture that photo shows. So the photos of a result whose round is online, Unboxed (the round's
  switch or one puzzle's) and not over are shown to nobody but the result's own people - on the profile, the result, the
  leaderboard's camera, the puzzle's and the player's photos, the Home feed, albums and their cards, others' share card.
  "Not over" is `RoundClock` in SQL: from the moment a start is set until the limit plus the extra time, read at `:now` -
  nothing is stored, no job runs; a lengthened round holds them longer, an ended one lets them go at once
  (`UnboxedRoundPhotosHoldTest` compares both). They show from the same moment as the tables in the lounge and on the
  Stage (`LoungeAccess::roundsKeepingCameras()`; the tables are kept from a minute before the start only). "Show to others" can be switched on meanwhile and works from the end. Kept
  cards are versioned by the picture they show, so none stays from before. The own people's cards for sharing (the square
  one behind `?e=`, the signed story) keep the photo - sending it out is their own act. A round with the box picture and
  a round at a venue: nothing changes; the event's own Photos page keeps its longer hold (galleries.md §3.3). Only the
  finish photos wait: the box picture of a puzzle that was public in the catalogue before the round stays on its page,
  the profiles and the share card, as for every secret or Unboxed round (left so on purpose, 2026-12-29). Measured
  read-only on production 2026-12-29 (53 statements of every place, before and after): the same rows in all of them and
  times within noise, except the event's own Photos page (list and count): 6 → 21 ms with fewer blocks read, so another
  plan, its reason not looked into
- **Viewer** (`templates/result_photos/_viewer.html.twig` + `photo_viewer_controller.js`): the site's lightGallery with
  zoom, one instance per element (a modal's content or a Live re-render works too - a gallery built for other photos or
  another result than the element now shows is built again), loaded on the first tap; the links open the large
  rendition without the script, and so does a tap when the viewer's chunk cannot load (offline, gone after a deploy). A menu ("⋯" web/iOS, "⋮" Android) with **Open the result** (not on the
  result itself) and **Report photo** (signed in, somebody else's result; `?photo=N` = the place of the photo being
  shown). iOS app: swipe down or the round buttons (frosted, 36 px; `.msp-photo-viewer-ios .lg-toolbar .lg-icon` -
  lightGallery's own CSS loads later, so every selector names `.lg-toolbar`); Android app: system Back closes the viewer
  first - `native_overlay_controller.js` counts `html.lg-on` as an open overlay (watching the root's class) and sends
  `msp:close-viewer` (cancelable; the controller answers with `preventDefault()`, else Back is released) to the open viewer; `pwa_lifecycle_controller.js` starts no pull-to-refresh over it and
  `native_page_cache.js` keeps no page copy while it is open. A `lg-on` no shown viewer owns (its page went while it
  was open) is taken off on every render (`assets/viewer_lock.js`) and never counts as open (crash-reporting.md
  "Page does not scroll"). While it closes (0.4 s) it takes no new pull and never turns dark again, and a second tap still
  presses nothing under it (`_gallery.scss`, `ViewerClosingScriptTest`). On touch this viewer and a page's pictures (`gallery_controller.js`)
  draw the same buttons, the ✕ among them (`viewer_settings.js`), and the focus goes back to the picture (`viewer_focus.js`, `ViewerWordsScriptTest`).
  What the buttons are called stands on `<body>` (`viewer_words.js`). Over the result detail's Bootstrap modal it stands above
  it (z-index 1070/1075) and pauses the modal's focus trap; Esc closes the viewer only (`dynamic_modal_controller.js`
  leaves Esc alone while `html.lg-on`, the viewer's capturing `escape()` takes it wherever the focus is) and the focus
  goes back to the modal.
- **Report photo** (`docs/features/content-reports.md`): the report form of the result with the reason
  "Inappropriate picture" (now offered for results too, preselected), title "Report this photo"; `ReportContentHandler`
  resolves the place to the stored path (`content_report.photo_path`) and writes "Reported photo: #N of M" + every
  photo's path into the copy. Guests cannot report (as every report). A second report of the same result by the same
  player while the first waits is dropped (the existing rule, per result - not per photo).
- **Remove photo** (`/admin/moderation`, `AdminRemoveResultPhotoController`, admins): every photo of a reported result
  is shown on the report card (the reported one marked), each with "Remove photo" → `RemoveResultPhoto`
  (`HandledOutsideTransaction`) → `TakeResultPhotoOff` (`SerializedByLock` on the result, like `ArrangeResultPhotos`):
  the cover removed = photo 2 becomes the cover (`PuzzleSolvingTime::coverPhotoRemovedByModerators()`, a named method -
  photographer badges recalculated when the cover goes), the rest renumbered, a `moderation_action`
  (`result_photo_removed`) written; then the object is deleted through `DeleteUnreferencedStoredFiles` (only when
  nothing else refers to it). The report itself is resolved as before.
- **Cached copies after a removal**: the stored object is gone at once, but renditions already served stay cached -
  the images cache on lily.srv keeps a 200 for 365 days (`proxy_cache_valid 200 365d`, `inactive=365d`, LRU when full;
  `apps/myspeedpuzzling/nginx-imgproxy.conf`) and answers `Cache-Control: public, max-age=31536000, immutable`, so
  Cloudflare and browsers may keep it for up to a year. The page stops linking it at once (nobody finds it any more),
  but somebody holding the exact URL can still open it. **Not purged yet** - a purge (Cloudflare by URL + the cache
  key on lily) is an open point for Jan (`docs/TODO.md`).
- **Share card** (`/result-image/{timeId}`, public, no sign-in): two fixed variants (`ResultCardPhoto`). Whoever may edit
  the result gets it over the cover as before - their pages (the recap and the result's share sheet,
  `ResultShareSheetController`, since 2026-12-11 the only places that mint it) link it with `?e=<key>` (an HMAC of the
  time id with the kernel secret, `ResultCardPhoto::editorKey()`), because the apps' share sheet downloads the card
  without the web view's cookies. Everybody else (crawlers, a link passed on, a wrong key) gets the
  cover only while `ResultPhotosVisibility::sqlShownToEveryone()` holds (switched on, not imported, the puzzle not
  hidden, nobody of the result private - the allow list does not count, the card is the same for whoever asks), else
  the box. `ResultImageVersion::of()` hashes the picture drawn, so the two variants are kept apart on the server and
  the editors' version did not change. The response stays `private`; a browser that fetched the card while the photos
  were shown may keep it up to an hour (`max-age` 3600) after the switch goes off.
- **Moderators**: the time verification case card shows every photo of the result (`GetSuspiciousTimeCaseDetail` +
  `ResultPhotoPaths::sqlColumn()`, `SuspiciousTimeCaseCard::$extraPhotos`), switched on or not.
- **Account deletion**: a result handed to another member (`DeletePlayerHandler`) has its switch turned off
  (`ResultMedia::hideAfterOwnershipTransfer()`) - the new owner decides again.
- **Privacy policy** (content V2, 6 locales): a paragraph after the GPS one - photos private until "Show to others", the
  default and the older-photos button, private profiles stay private, switch off any time, removed photos deleted,
  moderators see a result's photos when they check a time or a report.
- **Canaries**: `PrivateProfileCanaryTest` (a private pair's photos for the friend only, no paths and no id for
  strangers), `BlocklistCanaryTest` (a blocked player's photos nowhere for the blocker), `DraftCanaryTest` (photos of a
  hidden puzzle on no public surface until the reveal), `TimeVerificationControllerTest` (the case card shows every
  photo); the readers are classified in `SolvingTimeReadersAreClassifiedTest`, `SuspiciousTimeQueryCoverageTest`,
  `TrackerlessTimeQueryCoverageTest`. Feature test: `tests/Controller/ResultPhotos/ResultPhotosShowToOthersTest.php`.
- Kill switch: `RESULT_PHOTOS=0` also hides the switch (`docs/features/feature_flags.md`).

### Phase 2 as walked (2026-12-07)

Against an isolated copy of the dev data (`php -S` on the branch, a `_test` clone of the dev DB, the local Garage bucket):

- **Web in Chrome (500 px window, mouse)**: add form with three photos - the web switch appears under the tiles, a
  Save without a time = 422 with the three photos and the switch on kept, then saved: cover + 2 and
  `photos_public = true`. As a guest (curl) the result detail carries the three photos, no Report; as another signed-in
  player the profile row shows the cover with "+2", the viewer opens (1/3, arrows, zoom, ⋯, ×), the menu offers Open
  the result + Report photo; Report on photo 2 closed the viewer and opened "Report this photo" with "Inappropriate
  picture" chosen, sent = a report with photo #2's path. The result detail's strip opens the viewer, Esc closes it
  (`html.lg-on` set and cleared). Admin dashboard: the three photos with photo 2 marked, "Remove photo" on it = the
  row gone, photo 3 renumbered to 2, the object deleted from the bucket, a `result_photo_removed` action, the card
  then says the reported photo is no longer on the result. Edit profile: the default switch saved, "Show all 384 older
  photos" (the copied data) made 384 results public.
- **Android app** (emulator `msp_pixel`, the shell's debug build pointed at the walk server through
  `adb reverse`): the profile row's cover + "+1", the viewer with "⋮", **system Back closed the viewer and stayed on the
  profile**; "⋮" → Open the result opened the result detail sheet; a photo there opened the viewer above the sheet,
  Back closed only the viewer. Edit profile: the Material 3 switch (check in the thumb), toggled in place with a toast;
  the edit-time form: the Material 3 "Show to others" switch, turned off and saved (`photos_public = false`).
- **iOS app in the Simulator** (iPhone 17, iOS 27.2, the shell's Debug build pointed at the walk server, driven by a
  local XCUITest - not committed): the profile row's cover + "+1", the viewer with round frosted zoom / ⋯ / ×, the ⋯
  menu (Open the result, Report photo), **swipe down closed it**, × closed it; Edit profile: the iOS switch (coral,
  right of its label) toggled in place. The iOS look of the form's own "Show to others" switch is the same component
  (`.result-photos-public-ios`) and was not opened in the Simulator.
- **Web in Chrome, 1280 px**: the profile row's cover + "+1", the viewer and its menu, Esc; the result detail opened as
  the modal from the row, a photo there opened the viewer above it, **Esc closed only the viewer** (focus back in the
  modal), a second Esc closed the modal; the Edit profile card.
- **Review fixes, walked again** (same set-up): an older result (photos, no row) edited in Chrome with only its comment
  changed = no `result_media` row written; the share card of a private result - a guest and a forged `?e=` got the box,
  the owner's recap card (`?e=`) the cover; in the **Android app** the ☰ → Share of that result downloaded (no cookies)
  the cover card, byte-identical to the owner's; the viewer there opened with "⋮" and system Back closed it first.
  Web, 1280 px: the viewer's chunk made unreachable → a tap on the photo opened the picture itself; a row's viewer
  whose photos and result changed in place after it had been opened (the Live morph, re-created by changing the
  element's attributes) showed the new photo and reported the new result, one viewer container, one menu, Esc once.
  iOS: the Simulator walk was not redone (its driver, a local XCUITest of the first walk, is not in the repo); instead,
  with the iOS app's user agent, the owner's signed-in profile rendered the Share link with `?e=` and the viewer as
  `ios`, and a cookie-less GET of that link (what `ShareComponent.swift` does) returned the cover card, byte-identical
  to the owner's. The iOS-only parts of the viewer (round buttons, swipe down) did not change.
- Fixed during the walk: the iOS round buttons lost to lightGallery's own CSS (loaded later; now `.lg-toolbar` in the
  selectors); the Edit profile switch jumped to the top of the long page after each toggle (now a Turbo Stream toast);
  Esc over the viewer above the result detail modal closed the modal too (the dynamic modal's own document Esc
  listener).
- Not walked: the Turbo confirms of "Show all N older photos" and admin "Remove photo" (both submitted by script to
  avoid the browser dialog), "Report photo" tapped through inside the apps (the menu was seen in both), the form's own
  switch in the iOS app and on a new result in the Android app (the edit-time form was walked there). The app shells
  were debug builds of the shells as they are on `main` (no shell change in this PR).
- Seen, not changed here: after a 422 the puzzle picked by a click came back empty (brand kept) - the same with
  `RESULT_PHOTOS=0` on the same server, so it is the add form's puzzle picker on this data, not this feature (phase 1
  recorded that a hand-picked puzzle stays; worth a look - `docs/TODO.md`).

## As built: phase 3 (2026-12-07)

The puzzle page's "N player photos" link, the profile's "N photos" link, their "See all" grids and the leaderboard's
camera. No new table, no migration; nothing of the add form, `puzzle_solving_time` or the form handlers changed.

- **Read model** `GetSharedResultPhotos` (one statement for a count, one for a page): the photos of the results
  whose photos are **shown to others** for this viewer (`ResultPhotosVisibility::sqlShownToOthers()` - switched on, not
  imported, the puzzle not hidden, nobody of the result masked), never a result that **needs verification**
  (`suspicious`), never one without a tracker, and nobody of it blocked either way (`HiddenPlayers::sqlExclude()` on the
  tracker + `sqlExcludeTeam()` on a pair/team). A puzzle's list starts from the puzzle's results with a cover (the FK
  index on `puzzle_id`); a player's from the results they tracked (`custom_pst_player_tracked_at`) UNION the pairs/teams
  they are in (`custom_pst_team_puzzlers_gin`, containment form). Order: newest result first (`finished_at`, else
  `tracked_at`), each result's cover first, then photos 2-5. One tile = one photo; N = photos.
  - The grids are what others are shown, also for whoever may edit a result: a photo they keep private is not "from
    players" (they see it on their result). So a **private player's** photos are listed for their allow list only -
    their own view of their profile has no row (no statement is spent on it), they find them on their results.
- **Puzzle page: a link** (Jan 2026-12-07: the first build's row of miniatures at the top of the leaderboard column was
  "too disturbing" - the puzzle comes first, the photos are one tap away): rendered only when the count is above 0 (one
  statement, `PuzzleDetailQueryBudgetTest` + 1). **Since 2026-12-23 it is the chip "N photos"** between Insights and
  the tips (`docs/features/puzzle-page.md`; the old words are its title). Before that `bi-camera` + "N player photos"
  (`result_photos.link.puzzle`), 13 px grey underlined text (a link that looks like one - never a button competing with the chips under it),
  drawn twice, one shown per width: under the box on desktop (`-aside`, lg+);
  on phones and tablets the last line of the text, under difficulty, XP and offers (`-info`, Jan 2026-12-07), left-aligned with the text - the box is a 112 px
  thumbnail there and "372 player photos" wrapped centred under it (Jan 2026-12-07, "looks weird").
- **Profile: the photo row** (unmasked, under the rankings - the skill / MSP Rating cards and the rating history -
  right above the activity tabs; Jan 2026-12-07: the profile keeps its row, but small and not that high on the page) -
  `result_photos/_strip.html.twig`: "Photos · N" + "See all", then the tiles: a phone's row is one line of 96 px squares
  scrolling sideways (snapping) and ending with "See all N"; from md one line of small squares, as many as it holds
  (6 / 8 from lg / 10 from xl, ~110 px each - the first build's five big squares were "way too big"), the last one it
  holds "+N" to the grid (`rp-beyond-*` / `rp-more-*` per width). Drawn **with the page**, no lazy frame: `GetSharedResultPhotos::stripOfPlayer()` takes the first 12
  (`SharedResultPhotosPage::STRIP_LIMIT`) and the count (`COUNT(*) OVER ()`, before the limit) in one statement, in
  place of the count alone - `PlayerProfileQueryBudgetTest` + 1 as before, masked profiles 0. Images are lazy.
  - Why no frame: the profile is class B in the apps; the refresh morphs `<main>` and never reloads a loaded frame (the
    first build needed a stamped frame URL + a `native_page_refresh.js` change for that). Page content morphs like the
    rest of the page.
- The same markup in the apps for both: plain page content, so the class B refresh's morph updates them.
- **Tiles** (`result_photos/_tiles.html.twig`): square miniatures of stripped renditions (`puzzle_small` 200 w /
  `puzzle_medium` 400 w by `srcset`, cropped by CSS `object-fit` - never the original), lazy images; on the puzzle's
  tiles the tracker's avatar (`_player_avatar.html.twig`: picture, else the flag / initials - the name through
  `player_display_name()`); one `photo-viewer` per result (the phase 2 viewer with Open the result / Report photo) on
  **all** of that result's photos - a result cut by the page keeps its other photos as hidden items. Same markup in
  the apps (the viewer brings each platform's own close/Back - phase 2); nothing branches per platform here.
- **"See all" grids**: `puzzle_photos` (`/en/puzzle/{id}/photos`, all 6 locales) and `player_photos`
  (`/en/player-profile/{id}/photos`): 30 photos a page (`SharedResultPhotosPage`, a page beyond the last = the last),
  3 / 5 / 6 columns, each photo with its player (puzzle grid) or its puzzle (player grid) and the date, the viewer on a
  tap, Back button with a fallback. `noindex, follow`: the photos are the players' own and may be switched off any
  time - the puzzle page and the profile are what search engines get. Apps' top bar: "Photos" (`NativeTitlesTest`).
- **Leaderboard camera** (solo, pairs, teams): the three `GetPuzzleSolvers` statements only say whether a row has a
  cover (`has_cover` → `PuzzleSolver::$hasCover` / `PuzzleSolversGroup::$hasCover`, a column they already read); after
  the table picks the rows it shows, `PuzzleTimes` asks `GetResultPhotoCounts::visibleTo()` for the best times of the
  shown rows with a cover - one statement by primary key, **none** when no shown row has a cover (every puzzle without
  photos, all fixtures, so the page budgets did not move) - the count the result detail shows the viewer
  (`sqlVisibleToViewer()`: cover + photos 2-5, for whoever may edit the result also when private). A grey pill with a
  camera in the row's badges (`_leaderboard_time_badges.html.twig` `photos`), no thumbnail - the row itself opens the
  result detail. Rows keep their ids and widths. The relax rows ("Solved in relax mode") get the same pill for the
  result the row opens (its newest solve; `PuzzleTimes::$relaxPhotoCounts`, the same one statement, none when no row's
  newest solve has a cover) - their old camera showed for any cover, also a private one. Unfinished rows have none.
  - Why not inside the leaderboard statements (the first build): the visibility subqueries were costed for every
    result of the puzzle, and the biggest puzzle's solo statement passed Postgres' JIT threshold - 28 → 58 ms, pairs
    36 → 50 ms, teams 2.6 → 5.9 ms on the measuring copy.
- **Performance** (measured on a clone of the dev data with 24,868 seeded `result_media` rows, 40 % shown, and 24,834
  `result_photo` rows; best of 7): the leaderboard statements as on `main` (solo 5,048 rows 27.5 → 28.9 ms, pairs
  37.6 → 36.4, teams 2.0 → 2.0 - noise); the camera statement for 100 shown rows with a cover 0.7-0.9 ms. Count (with
  the first build's md5 stamp, now a plain `COUNT(*)` - no slower) + a page of photos for the puzzle with the most
  results (5,623 results, 288 photos) 6.9 + 12.8 ms, of the puzzle with the most covers 7.4 + 9.3 ms; the heaviest
  tracker's profile 9.7 + 10.6 ms, the heaviest team member 1.7 ms. Plans: the FK
  index on `puzzle_id`, `idx` on `player_id`, `custom_pst_team_puzzlers_gin`, `result_photo`'s index on its result;
  `result_media` is one hashed scan (~2 ms at this size, its primary key is used for single results; re-check when
  it grows, `docs/TODO.md`). No `custom_*` index added.
- **Apps** (class B pages): the grids are class B (`NativeSnapshotPolicy::REFRESH_ROUTES`: links and viewers only).
  The first build's row came in a lazy frame whose URL carried a stamp of what it showed, with a change to
  `native_page_refresh.js` to reload a kept frame whose `src` changed; both went with the row (2026-12-07).
- **Walk** (2026-12-07, first build with the row, the branch served on its own on a clone of the dev data, photos from
  the measuring seed): the grids (web desktop + 390 px phone, Android emulator, iOS Simulator), the viewer with Open the
  result / Report photo, the leaderboard camera, and the add form (one photo + a 422 with the cover kept, then saved) -
  phases 1 and 2 walked several photos, the camera and the apps' add form. The link that replaced the row: walked on
  the web, desktop and phone width.
- **Canaries**: `BlocklistCanaryTest` (the puzzle page and its grid for the blocker; the player grid 404),
  `PrivateProfileCanaryTest` (the puzzle's and the partner's grids carry neither the photos nor their id for strangers;
  the friend sees them; their own grid 404 for strangers), `DraftCanaryTest` (grids of a hidden puzzle),
  `TrackerlessTimeCanaryTest` (an imported result is in no count nor grid and has no camera). Feature test:
  `tests/Controller/ResultPhotos/ResultPhotosGridTest.php`. Reader classified in `SolvingTimeReadersAreClassifiedTest`.

## As built: "Hide from my profile" (2026-12-17)

Why: a pair/team result shows its photos on the profile of **every** registered member once the player who added it
switches "Show to others" on - a member had no say (a player found 20 of her partner's photos on her profile after he
showed his older photos in bulk; 73 players had photos on their profile only through a partner, 70 of them never shared
one of their own). Jan's call (2026-12-17): the member hides them from their own profile with one tap; they stay
visible to the member, clearly marked as hidden for everybody else.

- **Data**: `profile_hidden_result_photos` (`ProfileHiddenResultPhotos`: player CASCADE, result CASCADE, `hidden_at`,
  unique player + result). Written only by `HideResultPhotosFromMyProfile` / `ShowResultPhotosOnMyProfileAgain`
  (`SerializedByLock` `profile-hidden-photos-<player>`, idempotent). **Rule** `ProfileHiddenResultPhotosRule`: a
  registered member of the result's pair/team who is not its tracker, never an imported result
  (`NotATeammatesResult` = 404). Showing again needs no rule (own row only).
- **Read**: `GetSharedResultPhotos::sqlPlayerResults()` carries `hidden_from_profile` (the team branch only; a result the
  player tracked is never hidden). `playerListing()` (profile row, its "See all" grid, the counts) keeps a hidden result
  only for the people in it (`ResultPhotosVisibility::sqlEditableByViewer()`, the viewer inlined as a checked uuid; false
  for guests / API / cron) and marks it (`SharedResultPhoto::$hiddenFromProfile`). `PhotoWallSource` (the owner's photo
  link) leaves it out always - the link is the guest's view. Untouched on purpose: the tracker's profile, the result
  detail, the puzzle's grid, an event's Community photos, albums (hand-picked by their owner), the gallery picker.
- **UI** (`result_photos/_tiles.html.twig` `profile_owner_id`, passed by the profile row and the player grid): on the
  owner's own view a partner's result has a round eye button on each of its tiles (top right, 28 px, always visible -
  touch has no hover; a plain POST form, `data-turbo-action="replace"`, `return` = the page) - `profile_result_photos_hide`
  / `_show` (`/en/photos-on-my-profile/{resultId}/hide|show`, session CSRF `profile-hidden-result-photos`, guest 404, back
  via `ReturnUrl`, else the profile). A hidden result's tiles are dimmed with a "Hidden" pill for whoever still sees them
  (the member and the others in the result; the tracker gets no button there). `_profile_hide_note.html.twig` under the
  owner's row / grid, only when a partner's photo is listed: what the eye does, or - once one is hidden - who still sees
  it ("only you and the others in that result"; the result itself and the tracker's profile keep showing it). Same
  markup in the apps (plain page content of class B pages).
- **Default**: shown, as before - the photos stay on the result and the tracker's profile anyway, so hiding them by
  default would only make profiles emptier without making the photos private (proposed to Jan 2026-12-17, open; the
  reporting player is asked what she would expect).
- **The setting for all of them at once** (2026-12-22): Settings → Privacy → Photos of your results, "Show my partners'
  photos on my profile" (`#partners-photos`), **on by default** = everything above as it was. Off = every pair/team result
  somebody else added counts as hidden with the eye: same places (profile row, its grid, the counts, the photo link), same
  people who still see it, marked (the player and the others in that result), new results included.
  `player.show_partners_photos_on_profile`, `ChangePartnersPhotosOnProfile`, route `profile_partners_photos`.
- **One condition, `ProfileHiddenResultPhotosRule::sqlHidden()`** (the eye or the setting), asked by every list of a
  profile that draws a result's photo: `sqlPlayerResults()` (photo row, grid, counts, photo link + its card) and - missing
  until 2026-12-22 - the pairs and teams of **Solved puzzles** (`GetPlayerSolvedPuzzles::groupsByPlayerId()` through
  `ResultPhotosVisibility::sqlVisibleOnProfile()`; no pill there, the people of the result just keep the photo). A new list
  of a player's pair/team results that draws photos goes through it. Not asked: the result itself (also opened from the
  profile), the profile of the one who added it, puzzle and event grids, the feed (they show the result, not this
  profile), albums (hand-picked, also one shown on the profile - the switch's text says so), the owner's own month recap. API v0 / v1 carry no photo of a result.
- **The setting and the eye**: the switch wins while it is off. It writes no `profile_hidden_result_photos` rows and deletes none -
  a result hidden with the eye is hidden again once the switch is back on. While it is off the tiles have no eye button
  (it would change nothing: there is no "show just this one") and the note under them says why, with a link to the
  switch; while it is on, the note's link offers it ("Hide all of them in Settings").
- Guard: `tests/Controller/ResultPhotos/ProfileHiddenResultPhotosTest.php` (who sees it where, counts + photo link,
  refusals, idempotent hide, unsafe return, the setting with and without a result hidden by the eye).

## The photo of the box (2026-12-30)

Beside "Finished puzzle" the add and the edit form can show a second field, **"The box"**, "For the puzzle database". It goes
to the puzzle, not to the result: the same suggestion as "Picture of the box" of "Suggest a change"
([puzzle-pictures.md](puzzle-pictures.md) "What players do"), checked by a moderator. Nothing new is stored.
**The form says who sees it**: everybody, once a moderator has checked it - "Show to others" right above it is about the result's
photos only. For the same reason "Up to 5 photos" says "of the finished puzzle" while both fields stand there.

- **Asked only while the puzzle has no picture of its box** (`ResultBoxPhoto::isAskedFor()`), and not while one waits for a
  moderator. A puzzle with one has today's field alone. A new puzzle keeps its own photo further up in the form.
  The question is one statement (`IsBoxPhotoMissing`), a second only for a puzzle in a box with others that has a photo;
  `BoxPictureToSuggest::now()` gives the picture itself to "Suggest a change", and a test holds the two together.
- **A puzzle chosen later**: the page asks `box_photo_asked` (`BoxPhotoAskedController`), one yes or no. "No" gives no reason: a
  secret puzzle, one that does not exist and one with a picture answer the same, and no answer at all looks like "no" too.
- **A hidden result** ("Don't show this result yet") sends no photo of the box: the suggestion has the player's name, a
  moderator would learn of the result. The form says so, the server refuses it as well.
- **A photo picked before the puzzle was changed** stays. It goes when the new puzzle has no picture of its box either, else
  one line says that it is not sent.
- **It can never stop a save.** The field is no part of the Symfony form and its file inputs have no name: only the token of the
  background upload travels (`box_photo[token]`, `box_photo[id]`, or `box_photo[left_out]`). `ResultBoxPhoto::saveSubmitted()`
  is the last step after the result, never throws, and tells the player on the next page when the photo did not go.
- **The same form sent twice** files one suggestion: its id is made with the form (`SubmitPuzzleChangeRequest::$boxChangeRequestId`).
- **A photo in another format** (HEIC that the browser could not shrink) becomes a JPEG on the server first, because a
  suggestion takes only JPEG, PNG and WebP.

`result_photos/_photo_pair.html.twig` puts the two together, `box_photo_controller.js` extends the row's controller for one
photo. The class `has-box` on `.photo-pair` shows both; without it the row is what it was. Both fields are columns of one grid,
so their names, their photos and the empty fields start on the same lines. Empty, a field is one wide tile with its name in it; where "Take photo" has a tile of
its own (Android) the name stands above both tiles. `holdStill()` keeps the page still when the second field comes or goes.
What an upload says ("Uploading the photo… 40%", for the box "Uploading the photo of the box… 40%", the slow, the dropped and the missing connection, "The photo of the box was not
uploaded…") stands **in the place of the help** under the photos (`.photo-words`). From the choice of a photo on that place is as high
as the longest of these texts (`keepRoom()` puts them there unseen, in the page's language and letters), so Save and everything
below stay where they are until the photo is taken out - also when it fails. A new text for this place joins `wordsToCome()`.
Words that stand on a photo ("Not uploaded", "Tap to try again") have it for themselves: the crop button and "Cover" hide meanwhile.
They stand on the photo's lower edge, clear of the × in its corner. A tile is 64 px wide on a phone: a text for it takes three lines
at most, and its longest word is no longer than "formulario", in every language.
The tile grows with the letters (`--letters` in the apps, rem in a browser).

Kill switch `BOX_PHOTO_IN_ADD_FORM` ([feature_flags.md](feature_flags.md)). Tests: `ResultBoxPhotoTest`,
`ResultPhotosCameraScriptTest`.
