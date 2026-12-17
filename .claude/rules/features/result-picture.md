---
paths:
  - "src/Controller/ResultPicture/**"
  - "src/Services/ResultPicture/**"
  - "src/Message/AddPhotoToResult.php"
  - "src/MessageHandler/AddPhotoToResultHandler.php"
  - "src/Message/AppendResultPhoto.php"
  - "src/Message/KeepSharedPicture.php"
  - "src/MessageHandler/KeepSharedPictureHandler.php"
  - "src/MessageHandler/AppendResultPhotoHandler.php"
  - "templates/result_picture/**"
  - "assets/result_picture/**"
  - "assets/controllers/result_picture_controller.js"
  - "assets/styles/_result-picture.scss"
  - "tests/Controller/ResultPicture/**"
  - "tests/result-picture-harness.mjs"
  - "docs/features/result-picture.md"
---

# "Share your result" (result picture editor, shipped 2026-12-16 as "Create your picture")

Design of record: `docs/features/result-picture.md`. Opened from the result page's main button; the share sheet
(`result_social_share`) stays as it is and is the way on when anything here breaks.

- Free for everybody; only the prediction is for members (locked chip, its numbers never in a free player's page; nothing
  about it in an app that sells no membership: `sells_membership()`).
- Drawn in the browser (`assets/result_picture/engine.js`). **The script has no words of its own**: every text comes from
  `ResultPictureFacts` (`result_picture.draw.*`) or the template's `texts`, in 6 languages. Data goes into `textContent` or
  the canvas, never into `innerHTML`.
- Pictures are loaded from `result_picture_source` (this site) - never from the image host: the canvas would be locked.
- An app from 1.2.0 (`picture-share`) takes the picture from the page (`assets/native_pictures.js`,
  `docs/features/mobile-apps/share-studio.md`). The older ones - **keep their way working** - share only a path of this site without cookies: the finished picture goes to `result_picture_share` and
  comes back from a signed 30-minute address (`SharedPictures`, only a redrawn JPEG/PNG 1080 wide; the address ends in
  `.jpg`/`.png`).
- A new photo joins the result through `AddPhotoToResult` → `AppendResultPhoto` (append only, at most
  `ResultPhoto::MAX_PHOTOS`) **after** the picture is out. Never use `ArrangeResultPhotos` for it: it deletes what is not in
  its list.
- Several photos at once ("Add photo" has `multiple`): made smaller one after another, never side by side (phone memory); at most
  as many as the result still holds, one always; a tick on the tile (its own button) = joins the result, every ticked photo is sent, one by one in
  the order picked. The style never changes by itself. The line over the button (`tellJoining()`) says how many join and who sees
  them; Undo takes the ticks off; saved and gone to another page = the rest is still sent. In the apps the photos join only when the
  shell answers `save` with `saved`; left before the answer, or none for 30 s = handed over; `share` gets no answer (Android, older iOS apps), there they
  join once the picture was handed over; iOS from 1.2.0 tells, and `cancelled` joins nothing.
- Words never lie on the puzzle: `emptyFoot()` counts only what is surely the table (seen on both sides, one straight edge, wood by its one-way grain); not
  sure = nothing is covered. Its made-up photos are `SCENES` in the harness.
- `result_picture` is in `QUIET_ROUTES` (no announcement windows). The apps open it full screen
  (`FULL_SCREEN_STORY_ROUTES` and both bundled path configurations) and only with the `share` bridge. A photo that
  joined tells the result page under it (`assets/result_picture/joined.js`).
- Names and places go to the world: the place is the public one (`GetResultStoryFacts`), a private teammate - also the one who
  saved the result - is never named, a private player's own name starts switched off.
- The competition and its round (`GetResultEventName`) are named only while everybody may see the event; on from the start,
  each with its own switch. The stamp shows one fact, never the event's long name first.
- A new style: draw it in `assets/result_picture/styles.js`, put it into `LABELS` or `POSTERS` (the controller), its name into
  the template's `texts` and all 6 languages; `results.places` in the harness takes it by itself. **The picture starts whole in
  every style** (a label has `whole: true`, a frame takes the picture's shape), no text lies on it, the time is one line;
  `ResultPictureScriptTest` measures that for every shape of picture and the longest texts. Give `block()`/`fit()`/`font()` the
  family `HEAD` for the time and the puzzle's name, none for the rest, another only where the style has letters of its own.
- Long texts wrap or stay out, they are never squeezed over the edge: `pills()`, `within()`, `shorten()`.
- The other photos of a result are fetched only when "All my photos" is chosen; one that failed is asked for again by the next
  tap. `makeFile()` stops when the style changed while it waited - never save or share another style than the one tapped on.
- The player's short address (`/@code`) stands behind the site's name only together with their name (`addressOf()`); the foot of a
  style is drawn with `signature()`, which leaves the address out where the name would get too small.
